<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database;

use Nette;
use function count, is_array, strlen;


/**
 * Provides database structure metadata with caching.
 */
class Structure implements IStructure
{
	/** @var array<callable(self): void>  Occurs after the structure is rebuilt, before it is cached; a failure prevents caching */
	public array $onRebuild = [];

	protected readonly Nette\Caching\Cache $cache;

	/** @var array{tables: list<array{name: string, fullName?: string, view: bool}>, columns: array<string, list<array<string, mixed>>>, primary: array<string, string|list<string>|null>, aliases: array<string, string>, hasMany: array<string, array<string, list<string>>>, belongsTo: array<string, array<string, string>>} */
	protected array $structure;
	protected bool $isRebuilt = false;


	public function __construct(
		protected readonly Connection $connection,
		Nette\Caching\Storage $cacheStorage,
	) {
		$this->cache = new Nette\Caching\Cache($cacheStorage, 'Nette.Database.Structure.' . hash('xxh128', $connection->getDsn()));
	}


	/** @return list<array{name: string, fullName?: string, view: bool}> */
	public function getTables(): array
	{
		$this->needStructure();
		return $this->structure['tables'];
	}


	public function getColumns(string $table): array
	{
		$this->needStructure();
		$table = $this->resolveFQTableName($table);

		return $this->structure['columns'][$table];
	}


	/**
	 * @return string|list<string>|null
	 */
	public function getPrimaryKey(string $table): string|array|null
	{
		$this->needStructure();
		$table = $this->resolveFQTableName($table);
		return $this->structure['primary'][$table] ?? null;
	}


	/**
	 * Returns the name of the autoincrement primary key column, or null if none exists.
	 */
	public function getPrimaryAutoincrementKey(string $table): ?string
	{
		$primaryKey = $this->getPrimaryKey($table);
		if (!$primaryKey) {
			return null;
		}

		// Search for autoIncrement key from multi primary key
		if (is_array($primaryKey)) {
			$keys = array_flip($primaryKey);
			foreach ($this->getColumns($table) as $column) {
				if (isset($keys[$column['name']]) && $column['autoIncrement']) {
					return $column['name'];
				}
			}

			return null;
		}

		// Search for auto-increment key from simple primary key
		foreach ($this->getColumns($table) as $column) {
			if ($column['name'] === $primaryKey) {
				return $column['autoIncrement'] ? $column['name'] : null;
			}
		}

		return null;
	}


	/**
	 * Returns the sequence name for the primary key column, or null if not applicable.
	 */
	public function getPrimaryKeySequence(string $table): ?string
	{
		$this->needStructure();
		$table = $this->resolveFQTableName($table);

		if (!$this->connection->getDatabaseEngine()->isSupported(Drivers\Engine::SupportSequence)) {
			return null;
		}

		$autoIncrementPrimaryKeyName = $this->getPrimaryAutoincrementKey($table);
		if (!$autoIncrementPrimaryKeyName) {
			return null;
		}

		// Search for sequence from simple primary key
		foreach ($this->structure['columns'][$table] as $columnMeta) {
			if ($columnMeta['name'] === $autoIncrementPrimaryKeyName) {
				return $columnMeta['vendor']['sequence'] ?? null;
			}
		}

		return null;
	}


	/** @return array<string, list<string>>  referencing table name => list of referencing columns */
	public function getHasManyReference(string $table): array
	{
		$this->needStructure();
		$table = $this->resolveFQTableName($table);
		return $this->structure['hasMany'][$table] ?? [];
	}


	/** @return array<string, string>  local column name => referenced table name */
	public function getBelongsToReference(string $table): array
	{
		$this->needStructure();
		$table = $this->resolveFQTableName($table);
		return $this->structure['belongsTo'][$table] ?? [];
	}


	/**
	 * Rebuilds structure cache.
	 */
	public function rebuild(): void
	{
		$this->cache->save('structure', $this->buildStructure());
	}


	/**
	 * Checks whether the structure has been rebuilt from the database during this request.
	 */
	public function isRebuilt(): bool
	{
		return $this->isRebuilt;
	}


	/**
	 * Ensures the structure is loaded, from cache or from the database.
	 */
	protected function needStructure(): void
	{
		if (isset($this->structure)) {
			return;
		}

		$this->structure = $this->cache->load('structure', $this->buildStructure(...));
	}


	/**
	 * Loads the structure and calls the onRebuild handlers. When any of them fails, the structure is neither
	 * cached nor kept for the next use.
	 * @return array<string, mixed>
	 */
	private function buildStructure(): array
	{
		$this->structure = $this->loadStructure();
		try {
			Nette\Utils\Arrays::invoke($this->onRebuild, $this);
		} catch (\Throwable $e) {
			unset($this->structure);
			throw $e;
		}

		return $this->structure;
	}


	/**
	 * Loads complete structure from database.
	 * @return array{tables: list<array{name: string, fullName?: string, view: bool}>, columns: array<string, list<array<string, mixed>>>, primary: array<string, string|list<string>|null>, aliases: array<string, string>, hasMany: array<string, array<string, list<string>>>, belongsTo: array<string, array<string, string>>}
	 */
	protected function loadStructure(): array
	{
		$engine = $this->connection->getDatabaseEngine();

		$structure = ['tables' => [], 'columns' => [], 'primary' => [], 'aliases' => [], 'hasMany' => [], 'belongsTo' => []];
		$structure['tables'] = $engine->getTables();

		foreach ($structure['tables'] as $tablePair) {
			if (isset($tablePair['fullName'])) {
				$table = $tablePair['fullName'];
				$structure['aliases'][strtolower($tablePair['name'])] = strtolower($table);
			} else {
				$table = $tablePair['name'];
			}

			$structure['columns'][strtolower($table)] = $columns = $engine->getColumns($table);

			if (!$tablePair['view']) {
				$structure['primary'][strtolower($table)] = $this->analyzePrimaryKey($columns);
				$this->analyzeForeignKeys($structure, $table);
			}
		}

		if (isset($structure['hasMany'])) {
			foreach ($structure['hasMany'] as &$table) {
				uksort($table, fn(string $a, string $b): int => strlen($a) <=> strlen($b));
			}
		}

		$this->isRebuilt = true;

		return $structure;
	}


	/**
	 * @param  list<array{name: string, primary: bool}>  $columns
	 * @return string|list<string>|null
	 */
	protected function analyzePrimaryKey(array $columns): string|array|null
	{
		$primary = [];
		foreach ($columns as $column) {
			if ($column['primary']) {
				$primary[] = $column['name'];
			}
		}

		if ($primary === []) {
			return null;
		} elseif (count($primary) === 1) {
			return reset($primary);
		} else {
			return $primary;
		}
	}


	/** @param array<string, mixed> $structure */
	protected function analyzeForeignKeys(array &$structure, string $table): void
	{
		$lowerTable = strtolower($table);

		$foreignKeys = $this->connection->getDatabaseEngine()->getForeignKeys($table);

		/** @var array<string, int> $fksColumnsCounts */
		$fksColumnsCounts = [];
		foreach ($foreignKeys as $foreignKey) {
			$tmp = &$fksColumnsCounts[$foreignKey['name']];
			$tmp++;
		}

		usort($foreignKeys, fn($a, $b): int => $fksColumnsCounts[$b['name']] <=> $fksColumnsCounts[$a['name']]);

		foreach ($foreignKeys as $row) {
			$structure['belongsTo'][$lowerTable][$row['local']] = $row['table'];
			$structure['hasMany'][strtolower($row['table'])][$table][] = $row['local'];
		}

		if (isset($structure['belongsTo'][$lowerTable])) {
			uksort($structure['belongsTo'][$lowerTable], fn(string $a, string $b): int => strlen($a) <=> strlen($b));
		}
	}


	/**
	 * Returns normalized table name.
	 */
	protected function resolveFQTableName(string $table): string
	{
		$name = strtolower($table);
		if (isset($this->structure['columns'][$name])) {
			return $name;
		}

		if (isset($this->structure['aliases'][$name])) {
			return $this->structure['aliases'][$name];
		}

		if (!$this->isRebuilt()) {
			$this->rebuild();
			return $this->resolveFQTableName($table);
		}

		throw new Nette\InvalidArgumentException("Table '$name' does not exist.");
	}
}
