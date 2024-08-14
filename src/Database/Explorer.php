<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database;

use JetBrains\PhpStorm\Language;
use Nette;
use Nette\Database\Conventions\StaticConventions;


/**
 * Provides high-level database layer with ActiveRow pattern.
 */
class Explorer
{
	private readonly Conventions $conventions;


	public function __construct(
		private readonly Connection $connection,
		private readonly IStructure $structure,
		?Conventions $conventions = null,
		private readonly ?Nette\Caching\Storage $cacheStorage = null,
		private readonly ?EntityMapping $entityMapping = null,
	) {
		$this->conventions = $conventions ?: new StaticConventions;
		if ($entityMapping && $structure instanceof Structure) {
			$structure->onRebuild[] = fn() => $this->validateEntityMapping();
		}
	}


	public function beginTransaction(): void
	{
		$this->connection->beginTransaction();
	}


	public function commit(): void
	{
		$this->connection->commit();
	}


	public function rollBack(): void
	{
		$this->connection->rollBack();
	}


	/**
	 * Checks whether a transaction is active, either via transaction() or manual beginTransaction().
	 */
	public function isInTransaction(): bool
	{
		return $this->connection->isInTransaction();
	}


	/**
	 * Executes callback inside a transaction. Supports nesting.
	 * When $attempts > 1, a RetryableException raised during begin, commit
	 * or inside the callback on the outermost transaction triggers a retry
	 * of the whole callback. Callbacks must be idempotent. Subscribe to
	 * Connection::$onRetry to plug in backoff between attempts.
	 * @param  callable(static): mixed  $callback
	 */
	public function transaction(callable $callback, int $attempts = 1): mixed
	{
		return $this->connection->transaction(fn() => $callback($this), $attempts);
	}


	public function getInsertId(?string $sequence = null): int|string
	{
		return $this->connection->getInsertId($sequence);
	}


	/**
	 * Generates and executes SQL query.
	 * @param  literal-string  $sql
	 */
	public function query(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): Result
	{
		return $this->connection->query($sql, ...$params);
	}


	/**
	 * @param  literal-string  $sql
	 * @param  array<mixed>  $params
	 */
	#[\Deprecated('use query()')]
	public function queryArgs(string $sql, array $params): Result
	{
		return $this->connection->query($sql, ...$params);
	}


	/**
	 * Returns table selection.
	 * @return Table\Selection<Table\ActiveRow>
	 */
	public function table(string $table): Table\Selection
	{
		return new Table\Selection($this, $this->conventions, $table, $this->cacheStorage);
	}


	public function getConnection(): Connection
	{
		return $this->connection;
	}


	public function getDatabaseEngine(): Drivers\Engine
	{
		return $this->connection->getDatabaseEngine();
	}


	public function getStructure(): IStructure
	{
		return $this->structure;
	}


	public function getConventions(): Conventions
	{
		return $this->conventions;
	}


	public function getEntityMapping(): ?EntityMapping
	{
		return $this->entityMapping;
	}


	/**
	 * Checks that entity-mapping name translation is invertible over the actual columns
	 * of every table, so that each column stays addressable: a column whose property name
	 * translates back to a different column (e.g. a camelCase column under camelCase
	 * mapping, or two columns sharing one property name) would be silently unreachable
	 * and toArray() would list a key that cannot be read. A column name has to translate to
	 * itself, otherwise it would lead to another column. Attached to Structure::$onRebuild,
	 * so it runs only when the structure cache is being (re)built; a failure prevents
	 * caching, so every subsequent request repeats the rebuild and fails loudly again.
	 * @internal
	 */
	public function validateEntityMapping(): void
	{
		if (!$this->entityMapping) {
			return;
		}

		foreach ($this->structure->getTables() as $tableInfo) {
			$table = $tableInfo['name'];
			foreach ($this->structure->getColumns($table) as $column) {
				$property = $this->entityMapping->getPropertyName($column['name']);
				$back = $this->entityMapping->getColumnName($property);
				if ($back !== $column['name']) {
					$hint = preg_match('#_\d#', $column['name'])
						? "An underscore directly before a digit has no camelCase form; map the column explicitly via the mapping's except option, or rename it."
						: 'Rename the column or adjust the mapping.';
					throw new Nette\InvalidStateException("Column '$table.{$column['name']}' cannot be addressed through entity mapping: its property name '$property' translates back to column '$back'. $hint");
				}

				$other = $this->entityMapping->getColumnName($column['name']);
				if ($other !== $column['name']) {
					throw new Nette\InvalidStateException("Column '$table.{$column['name']}' cannot be addressed through entity mapping: its name is taken for a property name and translates to column '$other'. Rename the property in the mapping.");
				}
			}
		}
	}


	/**
	 * Creates an ActiveRow instance. Override in a subclass to map tables to custom row classes.
	 * @param  array<string, mixed>  $data
	 * @param  Table\Selection<Table\ActiveRow>  $selection
	 */
	public function createActiveRow(array $data, Table\Selection $selection): Table\ActiveRow
	{
		$class = $this->entityMapping?->getClassName($selection->getName());
		$class = $class && class_exists($class) ? $class : Table\ActiveRow::class;
		return new $class($data, $selection);
	}


	/**
	 * @internal
	 * @param Table\Selection<Table\ActiveRow> $refSelection
	 * @return Table\GroupedSelection<Table\ActiveRow>
	 */
	public function createGroupedSelection(
		Table\Selection $refSelection,
		string $table,
		string $column,
	): Table\GroupedSelection
	{
		return new Table\GroupedSelection($this, $this->conventions, $table, $column, $refSelection, $this->cacheStorage);
	}


	/********************* shortcuts ****************d*g**/


	/**
	 * Executes SQL query and returns the first row, or null if no rows were returned.
	 * @param  literal-string  $sql
	 */
	public function fetch(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): ?Row
	{
		return $this->connection->query($sql, ...$params)->fetch();
	}


	/**
	 * Executes SQL query and returns the first row as an associative array, or null.
	 * @param  literal-string  $sql
	 * @return ?array<mixed>
	 */
	public function fetchAssoc(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): ?array
	{
		return $this->connection->query($sql, ...$params)->fetchAssoc();
	}


	/**
	 * Executes SQL query and returns the first field of the first row, or null.
	 * @param  literal-string  $sql
	 */
	public function fetchField(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): mixed
	{
		return $this->connection->query($sql, ...$params)->fetchField();
	}


	/**
	 * Executes SQL query and returns the first row as an indexed array, or null.
	 * @param  literal-string  $sql
	 * @return ?list<mixed>
	 */
	public function fetchList(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): ?array
	{
		return $this->connection->query($sql, ...$params)->fetchList();
	}


	/**
	 * Executes SQL query and returns the first row as an indexed array, or null.
	 * @param  literal-string  $sql
	 * @return ?list<mixed>
	 */
	public function fetchFields(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): ?array
	{
		return $this->connection->query($sql, ...$params)->fetchList();
	}


	/**
	 * Executes SQL query and returns rows as key-value pairs.
	 * @param  literal-string  $sql
	 * @return array<mixed, mixed>
	 */
	public function fetchPairs(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): array
	{
		return $this->connection->query($sql, ...$params)->fetchPairs();
	}


	/**
	 * Executes SQL query and returns all rows as an array of Row objects.
	 * @param  literal-string  $sql
	 * @return list<Row>
	 */
	public function fetchAll(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): array
	{
		return $this->connection->query($sql, ...$params)->fetchAll();
	}


	/**
	 * Creates SQL literal value.
	 */
	public static function literal(string $value, mixed ...$params): SqlLiteral
	{
		return new SqlLiteral($value, $params);
	}
}


class_exists(Context::class);
