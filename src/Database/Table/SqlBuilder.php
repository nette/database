<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Table;

use Nette;
use Nette\Database\{Conventions, EntityMapping, Explorer, SqlLiteral, Structure};
use Nette\Database\Drivers\Engine;
use function count, is_array, strlen;


/**
 * Builds SQL queries for the Explorer layer.
 */
class SqlBuilder
{
	/** makes a pattern skip quoted strings and identifiers */
	private const SkipQuoted = '(?:\'[^\']*+\'|"[^"]*+"|`[^`]*+`)(*SKIP)(*FAIL)|';

	protected readonly Conventions $conventions;
	protected readonly string $delimitedTable;

	/** @var string[] */
	protected array $select = [];

	/** @var string[] */
	protected array $where = [];

	/** @var array<string, string[]> table chain => conditions */
	protected array $joinCondition = [];

	/** @var array<string, string|string[]> condition hash => condition */
	protected array $conditions = [];

	/** @var array<string, array<mixed>> */
	protected array $parameters = [
		'select' => [],
		'joinCondition' => [],
		'where' => [],
		'group' => [],
		'having' => [],
		'order' => [],
	];

	/** @var string[] */
	protected array $order = [];
	protected ?int $limit = null;
	protected ?int $offset = null;
	protected string $group = '';
	protected string $having = '';

	/** @var array<string, string> table name => chain */
	protected array $reservedTableNames = [];

	/** @var array<string, string> alias => chain */
	protected array $aliases = [];
	protected string $currentAlias = '';

	/** distinguishes WHERE vs JOIN conditions in the dedup hash; a subclass calling addCondition() directly gets the WHERE scope */
	private string $conditionScope = '';
	private readonly Engine $engine;
	private readonly Structure $structure;
	private readonly ?EntityMapping $entityMapping;

	/** @var array<string, int> table fullName => exists */
	private array $cacheTableList = [];

	/** @var array<string, true> tables being expanded (cycle detection) */
	private array $expandingJoins = [];


	public function __construct(
		protected readonly string $tableName,
		Explorer $explorer,
	) {
		$this->engine = $explorer->getDatabaseEngine();
		$this->conventions = $explorer->getConventions();
		$this->structure = $explorer->getStructure();
		$this->entityMapping = $explorer->getEntityMapping();
		$tableNameParts = explode('.', $tableName);
		$this->delimitedTable = implode('.', array_map($this->engine->delimite(...), $tableNameParts));
		$this->checkUniqueTableName(end($tableNameParts), $tableName);
	}


	public function getTableName(): string
	{
		return $this->tableName;
	}


	public function buildInsertQuery(): string
	{
		return "INSERT INTO {$this->delimitedTable}";
	}


	public function buildUpdateQuery(): string
	{
		$this->checkNotGrouped();
		$query = "UPDATE {$this->delimitedTable} SET ?set" . $this->tryDelimite($this->buildConditions());

		if ($this->order !== []) {
			$query .= $this->tryDelimite(' ORDER BY ' . implode(', ', $this->order));
		}

		if ($this->limit !== null || $this->offset) {
			$query = $this->engine->applyLimit($query, $this->limit, $this->offset);
		}

		return $query;
	}


	public function buildDeleteQuery(): string
	{
		$this->checkNotGrouped();
		$query = "DELETE FROM {$this->delimitedTable}" . $this->tryDelimite($this->buildConditions());
		if ($this->limit !== null || $this->offset) { // the order does not matter without a limit
			$query .= $this->order ? $this->tryDelimite(' ORDER BY ' . implode(', ', $this->order)) : '';
			$query = $this->engine->applyLimit($query, $this->limit, $this->offset);
		}

		return $query;
	}


	/**
	 * UPDATE and DELETE do not know groups, leaving them out would affect more rows.
	 */
	private function checkNotGrouped(): void
	{
		if ($this->group !== '' || $this->having !== '') {
			throw new Nette\InvalidStateException('Selection with GROUP BY or HAVING cannot be updated or deleted.');
		}
	}


	/**
	 * Returns select query hash for caching.
	 * @param  string[]|null  $columns
	 */
	public function getSelectQueryHash(?array $columns = null): string
	{
		$parts = [
			'delimitedTable' => $this->delimitedTable,
			'queryCondition' => $this->buildConditions(),
			'queryEnd' => $this->buildQueryEnd(),
			'joinCondition' => $this->joinCondition,
			$this->aliases,
			$this->limit, $this->offset,
		];
		if ($this->select) {
			$parts[] = $this->select;
		} elseif ($columns) {
			$parts[] = [$this->delimitedTable, $columns];
		} elseif ($this->isRestrictedToGroupColumns()) {
			$parts[] = [$this->group];
		} else {
			$parts[] = "{$this->delimitedTable}.*";
		}

		return $this->getConditionHash(serialize($parts), [
			$this->parameters['select'],
			$this->parameters['joinCondition'],
			$this->parameters['where'],
			$this->parameters['group'],
			$this->parameters['having'],
			$this->parameters['order'],
		]);
	}


	/**
	 * Returns SQL query.
	 * @param  list<string>|null  $columns
	 */
	public function buildSelectQuery(?array $columns = null): string
	{
		$order = $this->order;
		if (!$this->order && ($this->limit !== null || $this->offset)) {
			$this->order = array_map(
				fn($col) => "$this->tableName.$col",
				(array) $this->conventions->getPrimary($this->tableName),
			);
		}

		try {
			return $this->doBuildSelectQuery($columns);
		} finally {
			$this->order = $order; // the implicit ORDER BY must not persist in the builder state
		}
	}


	/** @param  list<string>|null  $columns */
	private function doBuildSelectQuery(?array $columns): string
	{
		$queryJoinConditions = $this->buildJoinConditions();
		$queryCondition = $this->buildConditions();
		$queryEnd = $this->buildQueryEnd();

		$joins = [];
		$finalJoinConditions = $this->parseJoinConditions($joins, $queryJoinConditions);
		$this->parseJoins($joins, $queryCondition);
		$this->parseJoins($joins, $queryEnd);

		if ($this->select) {
			$querySelect = $this->buildSelect($this->select);
			$this->parseJoins($joins, $querySelect);

		} elseif ($columns) {
			$prefix = $joins ? "{$this->delimitedTable}." : '';
			$querySelect = $this->buildSelect(array_map(fn($col) => $prefix . $col, $columns));

		} elseif ($this->isRestrictedToGroupColumns()) {
			$querySelect = $this->buildSelect([$this->group]);
			$this->parseJoins($joins, $querySelect);

		} else {
			$prefix = $joins ? "{$this->delimitedTable}." : '';
			$querySelect = $this->buildSelect([$prefix . '*']);
		}

		$queryJoins = $this->buildQueryJoins($joins, $finalJoinConditions);
		$query = "{$querySelect} FROM {$this->delimitedTable}{$queryJoins}{$queryCondition}{$queryEnd}";

		$query = $this->engine->applyLimit($query, $this->limit, $this->offset);

		return $this->tryDelimite($query);
	}


	/**
	 * Some engines can only select the columns listed in GROUP BY.
	 */
	private function isRestrictedToGroupColumns(): bool
	{
		return (bool) $this->group && !$this->engine->isSupported(Engine::SupportSelectUngroupedColumns);
	}


	/** @return list<mixed> */
	public function getParameters(): array
	{
		if (!isset($this->parameters['joinConditionSorted'])) {
			if ($this->joinCondition) {
				$this->buildSelectQuery();
			} else {
				$this->parameters['joinConditionSorted'] = [];
			}
		}

		return array_values([
			...$this->parameters['select'],
			...$this->parameters['joinConditionSorted'] ? array_merge(...array_values($this->parameters['joinConditionSorted'])) : [],
			...$this->parameters['where'],
			...$this->parameters['group'],
			...$this->parameters['having'],
			...$this->parameters['order'],
		]);
	}


	/** @return list<mixed> */
	public function getUpdateParameters(): array
	{
		return array_values([...$this->parameters['where'], ...$this->parameters['order']]);
	}


	/** @return list<mixed> */
	public function getDeleteParameters(): array
	{
		return $this->limit !== null || $this->offset
			? $this->getUpdateParameters()
			: array_values($this->parameters['where']);
	}


	/**
	 * Copies WHERE conditions and aliases from another builder.
	 */
	public function importConditions(self $builder): void
	{
		$this->where = $builder->where;
		$this->joinCondition = $builder->joinCondition;
		$this->parameters['where'] = $builder->parameters['where'];
		$this->parameters['joinCondition'] = $builder->parameters['joinCondition'];
		$this->conditions = $builder->conditions;
		$this->aliases = $builder->aliases;
		$this->reservedTableNames = $builder->reservedTableNames;
	}


	/**
	 * Copies GROUP BY and HAVING clauses from another builder. Returns true if HAVING was present.
	 */
	public function importGroupConditions(self $builder): bool
	{
		if ($builder->having) {
			$this->group = $builder->group;
			$this->having = $builder->having;
			$this->parameters['group'] = $builder->parameters['group'];
			$this->parameters['having'] = $builder->parameters['having'];
			return true;
		}

		return false;
	}


	/********************* SQL selectors ****************d*g**/


	/**
	 * Adds SELECT clause, more calls append to the end.
	 */
	public function addSelect(string $columns, mixed ...$params): void
	{
		$this->select[] = $this->addPlaceholder($columns, $params);
		$this->parameters['select'] = [...$this->parameters['select'], ...$params];
	}


	/** @return string[] */
	public function getSelect(): array
	{
		return $this->select;
	}


	public function resetSelect(): void
	{
		$this->select = [];
		$this->parameters['select'] = [];
	}


	/**
	 * Adds WHERE condition, more calls append with AND.
	 * @param  array<mixed>|string  $condition
	 */
	public function addWhere(string|array $condition, mixed ...$params): bool
	{
		return $this->addCondition($condition, $params, $this->where, $this->parameters['where']);
	}


	/**
	 * Adds JOIN condition.
	 * @param  array<mixed>|string  $condition
	 */
	public function addJoinCondition(string $tableChain, string|array $condition, mixed ...$params): bool
	{
		unset($this->parameters['joinConditionSorted']);
		if (!isset($this->joinCondition[$tableChain])) {
			$this->joinCondition[$tableChain] = $this->parameters['joinCondition'][$tableChain] = [];
		}

		$this->conditionScope = "join:$tableChain\x00";
		try {
			return $this->addCondition(
				$condition,
				$params,
				$this->joinCondition[$tableChain],
				$this->parameters['joinCondition'][$tableChain],
			);
		} finally {
			$this->conditionScope = '';
		}
	}


	/**
	 * Normalizes and appends a condition with its parameters. Deduplicates identical conditions.
	 * Returns true if the condition was added, false if it was a duplicate.
	 * @param  array<mixed>|string  $condition
	 * @param  array<mixed>  $params
	 * @param  array<mixed>  $conditions
	 * @param  array<mixed>  $conditionsParameters
	 */
	protected function addCondition(
		string|array $condition,
		array $params,
		array &$conditions,
		array &$conditionsParameters,
	): bool
	{
		if (is_array($condition)) {
			if (empty($params[0]) || !is_array($params[0])) {
				throw new Nette\InvalidArgumentException('Array condition requires array of parameters.');
			}
			return $this->addConditionComposition($condition, $params[0], $conditions, $conditionsParameters);
		}

		$hash = $this->getConditionHash($this->conditionScope . $condition, $params);
		if (isset($this->conditions[$hash])) {
			return false;
		}

		$source = $condition;
		$accepted = []; // joined to the others at the end, a refused condition must leave nothing in the query
		$placeholderCount = substr_count($condition, '?');
		if ($placeholderCount > 1 && count($params) === 1 && is_array($params[0])) {
			$params = $params[0];
		}

		$condition = $this->addPlaceholder(trim($condition), $params);
		if (substr_count($condition, '?') !== count($params)) {
			throw new Nette\InvalidArgumentException('Argument count does not match placeholder count.');
		}

		$replace = null;
		$offset = 0; // where to look for the next placeholder
		$params = array_reverse($params); // taking from the end is faster
		while (count($params)) {
			$arg = array_pop($params);
			preg_match(
				'#
				(
					((?:
						(?:
							&|\||^|~|\+|-|\*|/|%|\(|,|<|>|=
							|
							(?<=\W|^)
							(?:REGEXP|ALL|AND|ANY|BETWEEN|EXISTS|IN|[IR]?LIKE|OR|NOT|SOME|INTERVAL)
						)
						\s*
					)?)
					(?:\(\?\)|\?)
				)
				#xs',
				$condition,
				$match,
				PREG_OFFSET_CAPTURE,
				$offset,
			) ?: throw new Nette\ShouldNotHappenException;
			$hasOperator = ($match[1][0] === '?' && $match[1][1] === 0) || !empty($match[2][0]);

			if ($arg === null) {
				$replace = 'IS NULL';
				if ($hasOperator) {
					if (trim($match[2][0]) === 'NOT') {
						$replace = 'IS NOT NULL';
					} else {
						throw new Nette\InvalidArgumentException('Column operator does not accept null argument.');
					}
				}
			} elseif (is_array($arg) || $arg instanceof Selection) {
				if ($hasOperator) {
					if (trim($match[2][0]) === 'NOT') {
						$match[2][0] = rtrim($match[2][0]) . ' IN ';
					} elseif (trim($match[2][0]) !== 'IN') {
						throw new Nette\InvalidArgumentException('Column operator does not accept array argument.');
					}
				} else {
					$match[2][0] = 'IN ';
				}

				if ($arg instanceof Selection) {
					$clone = clone $arg;
					if (!$clone->getSqlBuilder()->select) {
						try {
							$primary = $clone->getPrimary();
						} catch (\LogicException $e) {
							throw new Nette\InvalidArgumentException('Selection argument must have defined a select column.', 0, $e);
						}

						if (is_array($primary)) {
							throw new Nette\InvalidArgumentException('Selection argument must have defined a select column.');
						}

						$clone->select($primary);
					}

					$arg = null;
					$subSelectPlaceholderCount = substr_count($clone->getSql(), '?');
					$replace = $match[2][0]
						. '('
						. $clone->getSql()
						. (!$subSelectPlaceholderCount && count($clone->getSqlBuilder()->getParameters()) === 1 ? ' ?' : '')
						. ')';
					if (count($clone->getSqlBuilder()->getParameters())) {
						array_push($params, ...array_reverse($clone->getSqlBuilder()->getParameters()));
					}
				}

				if ($arg !== null) {
					if (!$arg) {
						$replace = str_contains($match[2][0], 'NOT')
							? 'IS NULL IS NOT NULL' // always true, binds tighter than AND, OR and NOT
							: 'IS NULL IS NULL'; // always false
						$arg = null;
					} else {
						$replace = $match[2][0] . '(?)';
						$accepted[] = $arg;
					}
				}
			} elseif ($arg instanceof SqlLiteral) {
				$accepted[] = $arg;
			} else {
				if (!$hasOperator) {
					$replace = '= ?';
				} elseif (trim($match[2][0]) === 'NOT' && preg_match('#[\w\]`")]\s*$#D', substr($condition, 0, $match[1][1]))) { // column NOT ?
					$replace = '!= ?';
				}

				$accepted[] = $arg;
			}

			if ($replace) {
				$condition = substr_replace($condition, $replace, $match[1][1], strlen($match[1][0]));
				$replace = null;
			}

			$offset = $match[1][1];
			if ($arg !== null) {
				$offset = strpos($condition, '?', $offset) + 1;
			}
		}

		$this->conditions[$hash] = $source;
		$conditions[] = $condition;
		array_push($conditionsParameters, ...$accepted);
		return true;
	}


	/** @return list<string|string[]> */
	public function getConditions(): array
	{
		return array_values($this->conditions);
	}


	/**
	 * Adds alias AS.
	 */
	public function addAlias(string $chain, string $alias): void
	{
		if (isset($chain[0]) && $chain[0] !== '.' && $chain[0] !== ':') {
			$chain = '.' . $chain; // unified chain format
		}

		$this->checkUniqueTableName($alias, $chain);
		$this->aliases[$alias] = $chain;
	}


	/**
	 * Ensures a table alias is not used for two different chains, throwing on conflict.
	 */
	protected function checkUniqueTableName(string $tableName, string $chain): void
	{
		if (isset($this->aliases[$tableName]) && ($chain === '.' . $tableName)) {
			$chain = $this->aliases[$tableName];
		}

		if (isset($this->reservedTableNames[$tableName])) {
			if ($this->reservedTableNames[$tableName] === $chain) {
				return;
			}

			throw new Nette\InvalidArgumentException("Table alias '$tableName' from chain '$chain' is already in use by chain '{$this->reservedTableNames[$tableName]}'. Please add/change alias for one of them.");
		}

		$this->reservedTableNames[$tableName] = $chain;
	}


	/**
	 * Adds ORDER BY clause, more calls append to the end.
	 */
	public function addOrder(string $columns, mixed ...$params): void
	{
		$this->order[] = $this->addPlaceholder($columns, $params);
		$this->parameters['order'] = [...$this->parameters['order'], ...$params];
	}


	/**
	 * @param  string[]  $columns
	 * @param  mixed[]  $parameters
	 */
	public function setOrder(array $columns, array $parameters): void
	{
		$this->order = $columns;
		$this->parameters['order'] = $parameters;
	}


	/** @return string[] */
	public function getOrder(): array
	{
		return $this->order;
	}


	/**
	 * Sets LIMIT/OFFSET clause.
	 */
	public function setLimit(?int $limit, ?int $offset): void
	{
		$this->limit = $limit;
		$this->offset = $offset;
	}


	public function getLimit(): ?int
	{
		return $this->limit;
	}


	public function getOffset(): ?int
	{
		return $this->offset;
	}


	/**
	 * Sets GROUP BY and HAVING clause.
	 */
	public function setGroup(string $columns, mixed ...$params): void
	{
		$this->group = $this->addPlaceholder($columns, $params);
		$this->parameters['group'] = $params;
	}


	public function getGroup(): string
	{
		return $this->group;
	}


	public function setHaving(string $having, mixed ...$params): void
	{
		$this->having = $this->addPlaceholder($having, $params);
		$this->parameters['having'] = $params;
	}


	public function getHaving(): string
	{
		return $this->having;
	}


	/**
	 * Adds a placeholder for a parameter without one, it would become part of the SQL.
	 * @param  mixed[]  $params
	 */
	private function addPlaceholder(string $sql, array $params): string
	{
		$placeholder = '#' . self::SkipQuoted . '(?:/\*.*?(?:\*/|\z)|--[^\n]*+)(*SKIP)(*FAIL)|\?#s';
		if ($params && !preg_match($placeholder, $sql)) {
			$sql .= ' ?';
		}

		if (count($params) > preg_match_all($placeholder, $sql)) {
			throw new Nette\InvalidArgumentException('Argument count does not match placeholder count.');
		}

		return $sql;
	}


	/********************* SQL building ****************d*g**/


	/** @param  string[]  $columns */
	protected function buildSelect(array $columns): string
	{
		return 'SELECT ' . implode(', ', $columns);
	}


	/**
	 * @param  array<mixed>  $joins
	 * @param  array<mixed>  $joinConditions
	 * @return array<mixed>
	 */
	protected function parseJoinConditions(array &$joins, array $joinConditions): array
	{
		$tableJoins = $leftJoinDependency = $finalJoinConditions = [];
		foreach ($joinConditions as $tableChain => $joinCondition) {
			$fooQuery = $tableChain . '.foo';
			$requiredJoins = [];
			$this->parseJoins($requiredJoins, $fooQuery);
			$tableAlias = substr($fooQuery, 0, -4);
			$tableJoins[$tableAlias] = $requiredJoins;
			$leftJoinDependency[$tableAlias] = [];
			$finalJoinConditions[$tableAlias] = preg_replace_callback(
				$this->getColumnChainsRegxp(),
				function (array $match) use ($tableAlias, &$tableJoins, &$leftJoinDependency): string {
					$requiredJoins = [];
					$query = $this->parseJoinsCb($requiredJoins, $match);
					$queryParts = explode('.', $query);
					$tableJoins[$queryParts[0]] = $requiredJoins;
					if ($queryParts[0] !== $tableAlias) {
						foreach (array_keys($requiredJoins) as $requiredTable) {
							$leftJoinDependency[$tableAlias][$requiredTable] = $requiredTable;
						}
					}

					return $query;
				},
				$joinCondition,
			);
		}

		$this->parameters['joinConditionSorted'] = [];
		if (count($joinConditions)) {
			while ($tableJoins) {
				$this->getSortedJoins(key($tableJoins), $leftJoinDependency, $tableJoins, $joins);
			}
		}

		return $finalJoinConditions;
	}


	/**
	 * @param  array<mixed>  $leftJoinDependency
	 * @param  array<mixed>  $tableJoins
	 * @param  array<mixed>  $finalJoins
	 */
	protected function getSortedJoins(
		string $table,
		array &$leftJoinDependency,
		array &$tableJoins,
		array &$finalJoins,
	): void
	{
		if (isset($this->expandingJoins[$table])) {
			$path = implode("' => '", array_map(
				fn(string $value): string => $this->reservedTableNames[$value],
				[...array_keys($this->expandingJoins), $table],
			));
			throw new Nette\InvalidArgumentException("Circular reference detected at left join conditions (tables '$path').");
		}

		if (isset($tableJoins[$table])) {
			$this->expandingJoins[$table] = true;
			if (isset($leftJoinDependency[$table])) {
				foreach ($leftJoinDependency[$table] as $requiredTable) {
					if ($requiredTable === $table) {
						continue;
					}

					$this->getSortedJoins($requiredTable, $leftJoinDependency, $tableJoins, $finalJoins);
				}
			}

			if ($tableJoins[$table]) {
				foreach ($tableJoins[$table] as $requiredTable => $tmp) {
					if ($requiredTable === $table) {
						continue;
					}

					$this->getSortedJoins($requiredTable, $leftJoinDependency, $tableJoins, $finalJoins);
				}
			}

			$finalJoins += $tableJoins[$table];
			$key = isset($this->aliases[$table])
				? $table
				: $this->reservedTableNames[$table];
			if ($key[0] === '.') {
				$key = substr($key, 1);
			}

			$this->parameters['joinConditionSorted'] += isset($this->parameters['joinCondition'][$key])
				? [$table => $this->parameters['joinCondition'][$key]]
				: [];
			unset($tableJoins[$table], $this->expandingJoins[$table]);
		}
	}


	/** @param  array<mixed>  $joins */
	protected function parseJoins(array &$joins, string &$query): void
	{
		$query = preg_replace_callback($this->getColumnChainsRegxp(), function (array $match) use (&$joins): string {
			return $this->parseJoinsCb($joins, $match);
		}, $query) ?? throw new Nette\InvalidStateException('Failed to parse table joins.');
	}


	private function getColumnChainsRegxp(): string
	{
		return '~
			(?P<chain> (?!\.) (?: [.:]? (?>[\w_]*[a-z][\w_]*) (\([\w_]*[a-z][\w_]*\))? ) *)  \. (?P<column> (?>[\w_]*[a-z][\w_]*) | \*  )
		~xi';
	}


	/**
	 * @param  array<mixed>  $joins
	 * @param  array<mixed>  $match
	 */
	public function parseJoinsCb(array &$joins, array $match): string
	{
		$chain = $match['chain'];
		if (!empty($chain[0]) && ($chain[0] !== '.' && $chain[0] !== ':')) {
			$chain = '.' . $chain;  // unified chain format
		}

		preg_match_all('~
			(?P<del> [.:])?(?P<key> [\w_]*[a-z][\w_]* )(\((?P<throughColumn> [\w_]*[a-z][\w_]* )\))?
		~xi', $chain, $keyMatches, PREG_SET_ORDER) ?: throw new Nette\InvalidArgumentException("Invalid column chain '{$match['chain']}'.");

		$parent = $this->tableName;
		$parentAlias = preg_replace('#^(.*\.)?(.*)$#', '$2', $this->tableName);

		// join schema keyMatch and table keyMatch to schema.table keyMatch
		if ($this->engine->isSupported(Engine::SupportSchema) && count($keyMatches) > 1) {
			$tables = $this->getCachedTableList();
			if (
				!isset($tables[$keyMatches[0]['key']])
				&& isset($tables[$keyMatches[0]['key'] . '.' . $keyMatches[1]['key']])
			) {
				$keyMatch = array_shift($keyMatches);
				$keyMatches[0] = [
					0 => $keyMatch[0] . $keyMatches[0][0],
					'del' => $keyMatch['del'],
					'key' => $keyMatch['key'] . '.' . $keyMatches[0]['key'],
				] + $keyMatches[0];
			}
		}

		// do not make a join when referencing to the current table column - inner conditions
		// check it only when not making backjoin on itself - outer condition
		if ($keyMatches[0]['del'] === '.') {
			if (
				count($keyMatches) > 1
				&& ($parent === $keyMatches[0]['key']
					|| $parentAlias === $keyMatches[0]['key'])
			) {
				throw new Nette\InvalidArgumentException("Do not prefix table chain with origin table name '{$keyMatches[0]['key']}'. If you want to make self reference, please add alias.");
			}

			if ($parent === $keyMatches[0]['key']) {
				return "{$parent}.{$match['column']}";
			} elseif ($parentAlias === $keyMatches[0]['key']) {
				return "{$parentAlias}.{$match['column']}";
			}
		}

		$tableChain = null;
		foreach ($keyMatches as $index => $keyMatch) {
			$isLast = !isset($keyMatches[$index + 1]);
			if (!$index && isset($this->aliases[$keyMatch['key']])) {
				if ($keyMatch['del'] === ':') {
					throw new Nette\InvalidArgumentException("You are using has many syntax with alias (':{$keyMatch['key']}'). You have to move it to alias definition.");
				}

				$previousAlias = $this->currentAlias;
				$this->currentAlias = $keyMatch['key'];
				$requiredJoins = [];
				$query = $this->aliases[$keyMatch['key']] . '.foo';
				$this->parseJoins($requiredJoins, $query);
				$aliasJoin = array_pop($requiredJoins);
				$joins += $requiredJoins;
				[$table, , $parentAlias, $column, $primary] = $aliasJoin;
				$this->currentAlias = $previousAlias;

			} elseif ($keyMatch['del'] === ':') {
				if (isset($keyMatch['throughColumn'])) {
					$table = $keyMatch['key'];
					$belongsTo = $this->conventions->getBelongsToReference($table, $keyMatch['throughColumn']);
					if (!$belongsTo) {
						throw new Nette\InvalidArgumentException("No reference found for \${$parent}->{$keyMatch['key']}.");
					}

					[, $primary] = $belongsTo;

				} else {
					$hasMany = $this->conventions->getHasManyReference($parent, $keyMatch['key']);
					if (!$hasMany) {
						throw new Nette\InvalidArgumentException("No reference found for \${$parent}->related({$keyMatch['key']}).");
					}

					[$table, $primary] = $hasMany;
				}

				$column = $this->conventions->getPrimary($parent);

			} else {
				$belongsTo = $this->conventions->getBelongsToReference($parent, $keyMatch['key']);
				if (!$belongsTo) {
					throw new Nette\InvalidArgumentException("No reference found for \${$parent}->{$keyMatch['key']}.");
				}

				[$table, $column] = $belongsTo;
				$primary = $this->conventions->getPrimary($table);
			}

			if ($this->currentAlias && $isLast) {
				$tableAlias = $this->currentAlias;
			} elseif ($parent === $table) {
				$tableAlias = $parentAlias . '_ref';
			} else {
				$tableAlias = $keyMatch['key'];
			}

			$tableChain .= $keyMatch[0];
			if (!$isLast || !$this->currentAlias) {
				$this->checkUniqueTableName($tableAlias, $tableChain);
			}

			$joins[$tableAlias] = [$table, $tableAlias, $parentAlias, $column, $primary];
			$parent = $table;
			$parentAlias = $tableAlias;
		}

		return $tableAlias . ".{$match['column']}";
	}


	/**
	 * @param  array<mixed>  $joins
	 * @param  array<mixed>  $leftJoinConditions
	 */
	protected function buildQueryJoins(array $joins, array $leftJoinConditions = []): string
	{
		$return = '';
		foreach ($joins as [$joinTable, $joinAlias, $table, $tableColumn, $joinColumn]) {
			$return .=
				" LEFT JOIN {$joinTable}" . ($joinTable !== $joinAlias ? " {$joinAlias}" : '')
				. " ON {$table}.{$tableColumn} = {$joinAlias}.{$joinColumn}"
				. (isset($leftJoinConditions[$joinAlias]) ? " {$leftJoinConditions[$joinAlias]}" : '');
		}

		return $return;
	}


	/**
	 * @return array<string, string>  table chain => condition SQL
	 */
	protected function buildJoinConditions(): array
	{
		$conditions = [];
		foreach ($this->joinCondition as $tableChain => $joinConditions) {
			$conditions[$tableChain] = 'AND (' . implode(') AND (', $joinConditions) . ')';
		}

		return $conditions;
	}


	protected function buildConditions(): string
	{
		return $this->where
			? ' WHERE (' . implode(') AND (', $this->where) . ')'
			: '';
	}


	protected function buildQueryEnd(): string
	{
		$return = '';
		if ($this->group) {
			$return .= ' GROUP BY ' . $this->group;
		}

		if ($this->having) {
			$return .= ' HAVING ' . $this->having;
		}

		if ($this->order) {
			$return .= ' ORDER BY ' . implode(', ', $this->order);
		}

		return $return;
	}


	/**
	 * Delimits lowercase identifiers in a SQL fragment while leaving uppercase keywords and anything quoted untouched.
	 * A quote escaped with a backslash (\') is not recognized.
	 */
	protected function tryDelimite(string $s): string
	{
		if (!$this->entityMapping) {
			return preg_replace_callback(
				'#' . self::SkipQuoted . '(?<=[^\w`"\[?:]|^)[a-z_][a-z0-9_]*(?=[^\w`"(\]]|$)#Di',
				fn(array $m): string => strtoupper($m[0]) === $m[0]
					? $m[0]
					: $this->engine->delimite($m[0]),
				$s,
			);
		}

		return preg_replace_callback(
			'#' . self::SkipQuoted . '(?<=[^\w`"\[?:]|^)[a-z_][a-z0-9_]*(?:\.[a-z_][a-z0-9_]*)*(?=[^\w`"(\]]|$)#Di',
			function (array $m): string {
				$parts = explode('.', $m[0]);
				$last = count($parts) - 1;
				foreach ($parts as $i => &$part) {
					if (strtoupper($part) !== $part) {
						if ($i === $last) {
							$part = $this->entityMapping->getColumnName($part);
						}
						$part = $this->engine->delimite($part);
					}
				}
				return implode('.', $parts);
			},
			$s,
		);
	}


	/**
	 * Adds a multi-column IN condition using OR expansion or tuple syntax depending on driver support.
	 * @param  string[]  $columns
	 * @param  array<mixed>  $parameters
	 * @param  array<mixed>  $conditions
	 * @param  mixed[]  $conditionsParameters
	 */
	protected function addConditionComposition(
		array $columns,
		array $parameters,
		array &$conditions,
		array &$conditionsParameters,
	): bool
	{
		if ($this->engine->isSupported(Engine::SupportMultiColumnAsOrCondition)) {
			$conditionFragment = '(' . implode(' = ? AND ', $columns) . ' = ?) OR ';
			$condition = substr(str_repeat($conditionFragment, count($parameters)), 0, -4);
			return $this->addCondition($condition, [Nette\Utils\Arrays::flatten($parameters)], $conditions, $conditionsParameters);
		} else {
			return $this->addCondition('(' . implode(', ', $columns) . ') IN', [$parameters], $conditions, $conditionsParameters);
		}
	}


	/** @param  mixed[]  $parameters */
	private function getConditionHash(string $condition, array $parameters): string
	{
		foreach ($parameters as $key => &$parameter) {
			if ($parameter instanceof Selection) {
				$parameter = [$this->getConditionHash($parameter->getSql(), $parameter->getSqlBuilder()->getParameters())];
			} elseif ($parameter instanceof SqlLiteral) {
				$parameter = [$this->getConditionHash($parameter->getSql(), $parameter->getParameters())];
			} elseif ($parameter instanceof \Stringable) {
				$parameter = $parameter->__toString();
			} elseif (is_array($parameter)) {
				$parameter = [$this->getConditionHash((string) $key, $parameter)]; // array differs from a string equal to the hash
			} elseif ($parameter instanceof \Traversable) {
				$parameter = [$this->getConditionHash((string) $key, iterator_to_array($parameter))];
			}
		}

		return hash('xxh128', $condition . serialize($parameters)); // serialize() unlike json_encode() does not fail on binary strings
	}


	/** @return array<string, int> */
	private function getCachedTableList(): array
	{
		if (!$this->cacheTableList) {
			$this->cacheTableList = array_flip(array_map(
				fn(array $pair): string => $pair['fullName'] ?? $pair['name'],
				$this->structure->getTables(),
			));
		}

		return $this->cacheTableList;
	}
}
