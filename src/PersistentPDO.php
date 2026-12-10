<?php

declare(strict_types=1);

namespace MazeDEV\DatabaseConnector;


use PDO;
use PDOStatement;
use RuntimeException;

class PersistentPDO
{


	public $sqlList = [];

	private PDO $pdo;
	private string $quoteString = "";

	private $showSqlLog = false;

	public function __construct(PDO $pdo, bool $showSqlLog)
	{
		$this->pdo = $pdo;
		$this->showSqlLog = $showSqlLog;
		$driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
		$this->quoteString = ($driver === 'pgsql') ? '"' : '`';
	}

	public function getPDO() : PDO
	{
		return $this->pdo;
	}

	/**
	 * Fetches data from the database based on specified conditions.
	 *
	 * This function constructs and executes a SQL query to retrieve data from the database.
	 *
	 * @param string $field - The field in which to search for the $identifier.
	 * @param string $table - The table in which to search.
	 * @param array|string $conditions - An array oe string of conditions to filter the results.
	 * @param array $joins - An array that defines which tables should be used for certain columns.
	 * @param array $groupDetails - An array that defines how multiple row values can be grouped.
	 *
	 * conditions are getting appended after "WHERE" don't include it.
	 *
	 * The first condition should not include a 'logicalOperator' key, as there is no preceding condition to combine with, also it won't get used.
	 *   Example:
	 *   $conditions = [
	 *      'name' => [
	 *          'logicalOperator' => 'AND' // The logical operator to combine conditions: 'AND' or 'OR'
	 *          'operator' => 'LIKE',  // The operation that this condition must match.
	 *          'queue' => 'admin',    // The value to look for in the 'name' field.
	 *          'wildcard' => 'both'   // The mode for character matching: before | after | both | none .
	 *      ]
	 *   ];
	 * $conditions could be a @param string aswell, example: "name = 'test'"
	 * @return string|null - The result of the query.
	 */
	public function get(string $field, $table, array|string $conditions = [], array $joins = [], $groupDetails = [], $debug = false) : string|object|null
	{
		//Generate sql and check if any condition is given
		$sql;
		$joins = $this->generateSQLJoins($joins);
		$finalConditionString = $this->generateConditionString($table, $conditions);
		$groups = "";

		if(!empty($groupDetails))
		{
			$groups = ",". $this->generateGroupingString($groupDetails['groups']);
		}


		$sql = "SELECT $table.*" . $groups . " FROM " . $table . $joins . $finalConditionString . ($groups != "" ? ' GROUP BY ' . $groupDetails['identifier'] . ' ' : ' ') . ';';

		if($this->showSqlLog === true){
			$this->sqlList[] = $sql;
		}

		if($debug)
		{
			var_dump($sql);
			exit;
		}

		$stmt = $this->pdo->prepare($sql);
		if (false === $stmt)
		{
			throw new RuntimeException("PDO error: SQL statement couldn't be prepared.");
		}

		if (!$stmt->execute())
		{
			return null;
		}
		$result = $stmt->fetchObject();

		if (! $result)
		{
			return null;
		}

		if($field == '*')
		{
			return $result;
		}

		return strval($result->{$field});
	}

	/**
	 * For further details, see $this->get(); as this method uses the same syntax.
	 * This function will always return an array with all fields that got found with given conditions.
	 *
	 * @return array|null - The result array of the query.
	 */
	public function getAll($table, array|string $conditions = [], array $joins = [], $groupDetails = [], $orderBy = "", array $cols = [], int|string|null $limit = null, $debug = false)
	{
		$sql;
		$joins = $this->generateSQLJoins($joins);
		$finalConditionString = $this->generateConditionString($table, $conditions);
		$groups = "";
		$orderString = "";

		if($orderBy != "")
		{
			$orderString = ' ORDER BY ' . $orderBy;
		}

		if(!empty($groupDetails))
		{
			$groups = ",". $this->generateGroupingString($groupDetails['groups']);
		}

		$select = "";

		if(!empty($cols))
		{
			foreach($cols as $col)
			{
				$select .= "$col, ";
			}
		}
		else
		{
			$select = "$table.*" ;
		}

		$select = rtrim($select, ', ');

		$limitString = "";
		if ($limit !== null && $limit !== "")
		{
			$limitString = " LIMIT " . $limit;
		}
		$sql = "SELECT " . $select . $groups . " FROM " . $table . $joins . $finalConditionString . ($groups != "" ? ' GROUP BY ' . $groupDetails['identifier'] . ' ' : ' ') . $orderString . $limitString . ';';

		return $this->getAllBase($sql, $debug);
	}


	/**
	 * fetchSql() expects a sql string as first argument and prepares, executes and returns just that.
	 * This function will always return an array with all fields that got found with given conditions or NULL.
	 *
	 * @param string $sql - The SQL Statement that should be executed
	 * @param array $params - params that might be used within the sql
	 * @param bool $debug - Wether or not the functiion should dump the current sql for debugging.
	 *
	 * @return array|null - The result array of the query.
	 */
	public function fetchSql($sql, $params = [], $debug = false)
	{
		if ($debug) {
			var_dump($sql, $params);
			exit;
		}

		if ($this->showSqlLog === true) {
			$this->sqlList[] = $sql;
		}

		$stmt = $this->pdo->prepare($sql);
		if ($stmt === false) {
			throw new \RuntimeException("PDO error: SQL Statement couldn't be prepared.");
		}

		if (!$stmt->execute($params)) {
			return null;
		}
		$results = $stmt->fetchAll(PDO::FETCH_ASSOC);

		if (empty($results)) {
			return null;
		}

		return $results;
	}

	/**
	 * Read plain rows with bound parameters; an empty result is not a failure.
	 * Use this for new reads that must not treat a failed query as missing data.
	 */
	public function fetchSqlStrict(string $sql, array $params = []): array
	{
		$stmt = $this->executePreparedSql($sql, $params);
		if ($stmt === false) {
			throw new RuntimeException('PDO error: SQL statement failed.');
		}

		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	/**
	 * Run a parameterized write without starting or finalizing a transaction.
	 * Returns the affected-row count (including 0), or false in silent PDO mode.
	 */
	public function executeSql(string $sql, array $params = []): int|false
	{
		$stmt = $this->executePreparedSql($sql, $params);

		return $stmt === false ? false : $stmt->rowCount();
	}

	private function executePreparedSql(string $sql, array $params): PDOStatement|false
	{
		if ($this->showSqlLog === true) {
			$this->sqlList[] = $sql;
		}

		$stmt = $this->pdo->prepare($sql);

		return $stmt !== false && $stmt->execute($params) ? $stmt : false;
	}

	/**
	 * getAllBase() expects a sql string as first argument and prepares, executes it and returns it as edited array.
	 * This function will always return an array with all fields that got found with given conditions or NULL.
	 *
	 * @param string $sql - The SQL Statement that should be executed
	 * @param bool $debug - Wether or not the functiion should dump the current sql for debugging.
	 * @param array $params - params that might be used within the sql
	 *
	 * @return array|null - The result array of the query.
	 */
	public function getAllBase($sql, $debug = false, $params = [])
	{
		if ($debug) {
			var_dump($sql, $params);
			exit;
		}

		if ($this->showSqlLog === true) {
			$this->sqlList[] = $sql;
		}

		$stmt = $this->pdo->prepare($sql);
		if ($stmt === false) {
			throw new \RuntimeException("PDO error: SQL Statement couldn't be prepared.");
		}

		if (!$stmt->execute($params)) {
			return null;
		}
		$results = $stmt->fetchAll(PDO::FETCH_OBJ);

		if (empty($results)) {
			return null;
		}

		$output = [];
		$columnNames = array_keys(get_object_vars($results[0]));

		foreach ($results as $result) {
			$keyCol = '';
			foreach ($columnNames as $columnName) {
				// Erste Spalte mit "Id" als Key nehmen
				if ($keyCol === '' && strpos($columnName, 'Id') !== false) {
					$keyCol = $columnName;
				}

				// Falls noch nicht gesetzt → initialer Wert
				if (!isset($output[$result->{$keyCol}][$columnName])) {
					$output[$result->{$keyCol}][$columnName] = strval($result->{$columnName});
					continue;
				}

				$current = explode(',', $output[$result->{$keyCol}][$columnName]);
				if (!in_array(strval($result->{$columnName}), $current, true)) {
					$output[$result->{$keyCol}][$columnName] .= ',' . $result->{$columnName};
				}
			}
		}

		return $output;
	}

    public function getAllWithSubArrays(string $sql, bool $debug = false, array $params = [], string $delimiter = ','): ?array
    {
        $results = $this->getAllBase($sql, $debug, $params);
        if ($results === null) {
            return null;
        }

        foreach ($results as &$row) {
            foreach ($row as $key => $value) {
                // Falls es ein GROUP_CONCAT Feld ist (erkennbar an enthaltenem Komma)
                if (is_string($value) && str_contains($value, $delimiter)) {
                    $row[$key] = array_values(array_filter(array_map('trim', explode($delimiter, $value))));
                }
            }
        }
        return $results;
    }



	/**
	 * Updates data in the database based on specific conditions
	 *
	 * @param array $updates - An array with fields and the new values.
	 * For further details, see $this->get(); as this method uses the same syntax for conditions.
	 */
	public function update($table, array $updates, array|string $conditions = [], bool $debug = false) : bool
	{
		$sql = "UPDATE " . $table . " SET " . $this->generateUpdateSQLString($updates) . (($conditions === [] || $conditions === null) ? '' :  $this->generateConditionString($table, $conditions));

		if($this->showSqlLog === true){
			$this->sqlList[] = $sql;
		}

		if($debug)
		{
			var_dump($sql);
			exit;
		}

		$stmt = $this->pdo->prepare($sql);

		return $stmt !== false && $stmt->execute();
	}

	/**
	 * Inserts data in the database based on specific conditions
	 *
	 * @param string $table - The table in which this entry should be added
	 * @param array $inserts - An array with fields and values.
	 * @return id of inserted row or false, if our statement ran into an issue.
	 * Example:
	 * $inserts = [
	 *
	 *   'field' => 'value'
	 *
	 * ]
	 */
	public function insert($table, array $inserts, $debug = false) : int|bool
	{
		$ownsTransaction = !$this->pdo->inTransaction();
		if ($ownsTransaction && !$this->pdo->beginTransaction())
		{
			return false;
		}

		try
		{
			$sql = "INSERT INTO " . $table . " " . $this->generateInsertString($inserts);

			if($this->showSqlLog === true){
				$this->sqlList[] = $sql;
			}

			if ($debug)
			{
				var_dump($sql);
				exit;
			}

			$stmt = $this->pdo->prepare($sql);

			if ($stmt === false || !$stmt->execute())
			{
				return false;
			}

			$lastInsertId = (int) $this->pdo->lastInsertId();
			if ($ownsTransaction && !$this->pdo->commit())
			{
				return false;
			}

			return $lastInsertId;
		}
		finally
		{
			if ($ownsTransaction && $this->pdo->inTransaction())
			{
				$this->pdo->rollBack();
			}
		}
	}

	/**
	 * Deletes data in the database based on specific conditions
	 * For further details about conditions, see get(); as this method uses syntax.
	 */
	public function delete($table, array|string $conditions, $debug = false) : bool
	{
		$sql;
		$finalConditionString = $this->generateConditionString($table, $conditions);

		$sql = "DELETE FROM " . $table . $finalConditionString;

		if($this->showSqlLog === true){
			$this->sqlList[] = $sql;
		}

		if($debug)
		{
			var_dump($sql);
			exit;
		}

		$stmt = $this->pdo->prepare($sql);
		return $stmt !== false && $stmt->execute();
	}


	#
	#
	#
	# Functions below this comment may be moved into a seperate utility class.
	#
	#
	#
	private function generateGroupingString($groups)
	{
		$groupedString = "";
		foreach($groups as $group)
		{
			if($groupedString === "")
			{
				$groupedString .= " GROUP_CONCAT(DISTINCT ".$group['for'].") AS " . $group['as'];
				continue;
			}
			$groupedString .= ", GROUP_CONCAT(DISTINCT ".$group['for'].") AS " . $group['as'];
		}
		return $groupedString;
	}

	private function generateInsertString(array $inserts): string
	{
		$columns = [];
		$values  = [];

		foreach ($inserts as $key => $value) {
			if ($value !== '' && $value !== null) {
				$columns[] = $this->qi($key);
				$values[]  = $this->pdo->quote((string)$value);
			}
		}

		return "(" . implode(", ", $columns) . ") VALUES (" . implode(", ", $values) . ")";
	}



	private function generateUpdateSQLString(array $updates): string
	{
		$updateParts = [];

		foreach ($updates as $field => $value) {
			if ($value === "") {
				$value = null;
			}

			$safeField = $this->qi($field);

			$escapedValue = ($value === null)
				? "NULL"
				: $this->pdo->quote((string)$value);

			$updateParts[] = $safeField . " = " . $escapedValue;
		}

		return implode(", ", $updateParts);
	}

	/**
	 *
	 * Appends all conditions, handles each of them as configured
	 * @param string $table,
	 * @param string|array $conditions,
	 * @return string
	 */
	public function generateConditionString($table, $conditions): string
	{
		$bondConditions = "";

		if (!is_array($conditions)) {
			if ($conditions !== null && $conditions !== "") {
				return " WHERE " . $table . "." . $conditions;
			}
			return "";
		}

		if ($conditions === []) {
			return "";
		}

		foreach ($conditions as $data) {
			if (isset($data['type']) && $data['type'] === 'conditionalFallback') {
				$logicOperator = $data['logicalOperator'] ?? '';

				$if = $data['if'];
				$ifField    = $if['field'];
				$ifOperator = $if['operator'] ?? 'IS NOT';
				$ifValue    = $if['queue'] ?? null;
				$ifTable    = $if['tableOverride'] ?? $table;

				$ifCondition =
					$this->qi($ifTable) . "." . $this->qi($ifField) . " " . $ifOperator . " " .
					($ifValue === null ? "NULL" : $this->pdo->quote($ifValue));

				$then = $data['then'];
				$thenTable    = $then['tableOverride'] ?? $table;
				$thenWildcard = $this->buildWildcardValue($then['queue'] ?? '', $then['wildcard'] ?? 'none');
				$thenOperator = $then['operator'] ?? 'LIKE';

				$thenCondition =
					$this->qi($thenTable) . "." . $this->qi($then['field']) . " " . $thenOperator . " " .
					$this->pdo->quote($thenWildcard);

				$else = $data['else'];
				$elseTable    = $else['tableOverride'] ?? $table;
				$elseWildcard = $this->buildWildcardValue($else['queue'] ?? '', $else['wildcard'] ?? 'none');
				$elseOperator = $else['operator'] ?? 'LIKE';

				$elseCondition =
					$this->qi($elseTable) . "." . $this->qi($else['field']) . " " . $elseOperator . " " .
					$this->pdo->quote($elseWildcard);

				$fullCondition = "(($ifCondition AND $thenCondition) OR (NOT($ifCondition) AND $elseCondition))";
				$bondConditions .= ($bondConditions === "" ? "" : " $logicOperator ") . $fullCondition;
				continue;
			}

			$field         = $data['field'];
			$logicOperator = $data['logicalOperator'] ?? '';
			$operator      = $data['operator'] ?? 'LIKE';
			$queue         = $data['queue'] ?? '';
			$wildcard      = (!isset($data['wildcard']) || $data['wildcard'] === "none") ? '' : $data['wildcard'];
			$tableOverride = (!isset($data['tableOverride']) || $data['tableOverride'] === "none") ? $table : $data['tableOverride'];

			if ($queue === null) {
				$queueString = "NULL";
			} else {
				$queue = $this->buildWildcardValue($queue, $wildcard);
				$queueString = $this->pdo->quote($queue);
			}

			$condition =
				$this->qi($tableOverride) . "." . $this->qi($field) . " " . $operator . " " . $queueString;

			$bondConditions .= ($bondConditions === "" ? "" : " $logicOperator ") . $condition;
		}

		return $bondConditions === "" ? "" : " WHERE " . $bondConditions;
	}

	private function qi(string $ident): string
	{
		$parts = explode('.', $ident);


		foreach ($parts as &$p) {
			$p = $this->quoteString . $p . $this->quoteString ;
		}

		return implode('.', $parts);
	}


	private function buildWildcardValue($value, $wildcard)
	{
		if ($value === null) return '';
		switch ($wildcard) {
			case 'both':
				return '%' . $value . '%';
			case 'before':
				return '%' . $value;
			case 'after':
				return $value . '%';
			default:
				return $value;
		}
	}

	private function generateSQLJoins(array $joins = [])
	{
		$joinString = "";

		foreach ($joins as $join)
		{
			if (isset($join['table']) && isset($join['on']))
			{
				$joinString .= " LEFT JOIN " . $join['table'] . " ON " . $join['on'];
			}
		}

		return $joinString;
	}

}
