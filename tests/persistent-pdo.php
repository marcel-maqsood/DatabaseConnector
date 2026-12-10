<?php

declare(strict_types=1);

use MazeDEV\DatabaseConnector\PersistentPDO;

require __DIR__ . '/../src/PersistentPDO.php';

function assertSameValue(mixed $expected, mixed $actual, string $context): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($context . ' failed.');
    }
}

function assertRuntimeException(callable $run, string $expectedMessage): void
{
    try {
        $run();
    } catch (RuntimeException $error) {
        assertSameValue($expectedMessage, $error->getMessage(), 'Sanitized read error');
        return;
    }
    throw new RuntimeException('Expected a failed read to throw.');
}

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
assertSameValue(0, $pdo->exec('CREATE TABLE people (personId INTEGER PRIMARY KEY, label TEXT UNIQUE)'), 'Fixture');
$db = new PersistentPDO($pdo, true);

assertSameValue(1, $db->insert('people', ['label' => 'Beispiel']), 'Legacy insert returns its ID');
assertSameValue(false, $pdo->inTransaction(), 'Standalone insert releases its transaction');
assertSameValue('Beispiel', $db->get('label', 'people'), 'Legacy single row');
assertSameValue([1 => ['personId' => '1', 'label' => 'Beispiel,Alias']], $db->getAllBase(
    "SELECT personId, label FROM people UNION ALL SELECT 1, 'Alias'",
), 'Legacy aggregation and string values');
assertSameValue(null, $db->fetchSql('SELECT label FROM people WHERE personId = :id', ['id' => 7]), 'Legacy no rows');
assertSameValue(null, $db->getAllBase('SELECT label FROM people WHERE personId = :id', false, ['extra' => 7]), 'Legacy execution failure');
assertSameValue(null, $db->fetchSql('SELECT label FROM people WHERE personId = :id', ['extra' => 7]), 'Legacy plain execution failure');
assertRuntimeException(fn () => $db->get('label', 'missing_table'), "PDO error: SQL statement couldn't be prepared.");

assertSameValue(false, $db->update('missing_table', ['label' => 'abc']), 'Silent update prepare failure');
assertSameValue(false, $db->delete('missing_table', 'personId = 1'), 'Silent delete prepare failure');
assertSameValue(false, $db->insert('missing_table', ['label' => 'abc']), 'Silent insert prepare failure');
assertSameValue(false, $pdo->inTransaction(), 'Failed standalone insert releases its transaction');

$rowSql = 'SELECT label FROM people WHERE personId = :id';
assertSameValue([], $db->fetchSqlStrict($rowSql, ['id' => 7]), 'Strict successful empty result');
assertRuntimeException(fn () => $db->fetchSqlStrict($rowSql, ['extra' => 7]), 'PDO error: SQL statement failed.');
assertRuntimeException(fn () => $db->fetchSqlStrict('SELECT label FROM missing_table'), 'PDO error: SQL statement failed.');

$updateSql = 'UPDATE people SET label = :label WHERE personId = :id';
$label = "O'Connor";
assertSameValue(0, $db->executeSql($updateSql, ['label' => $label, 'id' => 7]), 'No rows affected');
assertSameValue(1, $db->executeSql($updateSql, ['label' => $label, 'id' => 1]), 'One row affected');
assertSameValue(false, $db->executeSql($updateSql, ['extra' => 7]), 'Parameterized execute failure');
assertSameValue(false, $db->executeSql('UPDATE missing_table SET label = :label', ['label' => $label]), 'Parameterized prepare failure');
assertSameValue([['label' => $label]], $db->fetchSqlStrict($rowSql, ['id' => 1]), 'Bound parameter value');
assertSameValue(false, in_array($label, $db->sqlList, true), 'Bound value is not logged separately');
assertSameValue($rowSql, end($db->sqlList), 'Strict query records only its SQL template');

assertSameValue(true, $pdo->beginTransaction(), 'Caller starts transaction');
assertSameValue(2, $db->insert('people', ['label' => 'Outer']), 'Legacy insert joins caller transaction');
assertSameValue(false, $db->insert('people', ['label' => 'Outer']), 'Unique constraint returns false');
assertSameValue(true, $pdo->inTransaction(), 'Failed legacy insert leaves the caller transaction alive');
assertSameValue(1, $db->executeSql($updateSql, ['label' => 'Updated', 'id' => 2]), 'Parameterized write joins caller transaction');
assertSameValue([['label' => 'Updated']], $db->fetchSqlStrict($rowSql, ['id' => 2]), 'Caller changes still visible');
assertSameValue(true, $pdo->rollBack(), 'Caller can roll everything back');
assertSameValue([], $db->fetchSqlStrict($rowSql, ['id' => 2]), 'No implicit commit');

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
assertSameValue(true, $pdo->beginTransaction(), 'Caller starts exception-mode transaction');
try {
    $db->insert('people', ['label' => $label]);
    throw new RuntimeException('Expected the driver exception.');
} catch (PDOException) {
    assertSameValue(true, $pdo->inTransaction(), 'Driver exception preserves the caller transaction');
}
$pdo->rollBack();

echo "PersistentPDO regression checks passed.\n";
