<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database;

use JetBrains\PhpStorm\Language;
use Nette;
use Nette\Caching\Cache;
use Nette\Utils\Arrays;
use function count, func_get_args, is_array, is_int, is_string;


/**
 * Manages database connection and executes SQL queries.
 */
class Explorer
{
	private const Drivers = [
		'pdo-mssql' => Drivers\PDO\MSSQL\Driver::class,
		'pdo-mysql' => Drivers\PDO\MySQL\Driver::class,
		'pdo-oci' => Drivers\PDO\OCI\Driver::class,
		'pdo-odbc' => Drivers\PDO\ODBC\Driver::class,
		'pdo-pgsql' => Drivers\PDO\PgSQL\Driver::class,
		'pdo-sqlite' => Drivers\PDO\SQLite\Driver::class,
		'pdo-sqlsrv' => Drivers\PDO\SQLSrv\Driver::class,
	];
	private const TypeConverterOptions = ['convertBoolean', 'convertDateTime', 'convertDecimal', 'newDateTime'];

	/** @var array<callable(static): void>  Occurs after connection is established */
	public array $onConnect = [];

	/** @var array<callable(static, Result|DriverException): void>  Occurs after query is executed */
	public array $onQuery = [];

	/** @var array<callable(static, int, RetryableException): void>  Occurs before a transaction() retry */
	public array $onRetry = [];
	private Drivers\Driver $driver;
	private ?Drivers\Connection $connection = null;
	private Drivers\Engine $engine;
	private SqlPreprocessor $preprocessor;
	private TypeConverter $typeConverter;
	private ?SqlLiteral $lastQuery = null;
	private int $transactionDepth = 0;
	private bool $autoCommit = true;
	private ?Cache $cache = null;
	private ?Conventions $conventions = null;
	private ?Structure $structure = null;
	private ?EntityMapping $entityMapping = null;


	public static function createFromParameters(
		#[\SensitiveParameter]
		...$params,
	): self
	{
		$params = count($params) === 1 && is_array($params[0] ?? null) ? $params[0] : $params;

		if ($class = $params['driverClass'] ?? null) {
			if (!is_subclass_of($class, Drivers\Driver::class)) {
				throw new \LogicException("Driver class '$class' is not subclass of " . Drivers\Driver::class);
			}
			unset($params['driverClass']);

		} elseif ($driver = $params['driver'] ?? null) {
			$class = self::Drivers[$driver] ?? throw new \LogicException("Unknown driver '$driver'.");
			unset($params['driver']);

		} elseif ($dsn = $params['dsn'] ?? null) {
			$driver = explode(':', $dsn)[0];
			$class = self::Drivers['pdo-' . $driver] ?? throw new \LogicException("Unknown PDO driver '$driver'.");

		} else {
			throw new \LogicException("Missing options 'driver', 'driverClass' or 'dsn'.");
		}

		$args = array_diff_key($params, array_flip(self::TypeConverterOptions));
		$explorer = new self(new $class(...$args));
		array_map(fn($opt) => isset($params[$opt]) && ($explorer->typeConverter->$opt = (bool) $params[$opt]), self::TypeConverterOptions);
		$explorer->autoCommit = (bool) ($params['autoCommit'] ?? true);
		return $explorer;
	}


	public static function createFromDsn(
		string $dsn,
		?string $username = null,
		#[\SensitiveParameter]
		?string $password = null,
		array $options = [],
	): self
	{
		$params = compact('dsn', 'username', 'password', 'options');
		foreach ($options as $key => $value) {
			if (!is_int($key) && $value !== null) {
				$params[$key] = $value;
				unset($params['options'][$key]);
			}
		}
		unset($params['lazy']);
		return self::createFromParameters($params);
	}


	public function __construct(
		Drivers\Driver|string $driver,
	) {
		if (is_string($driver)) { // back compatibility with version 3.x
			$explorer = self::createFromDsn(...func_get_args());
			[$this->driver, $this->typeConverter] = [$explorer->driver, $explorer->typeConverter];
		} else {
			$this->driver = $driver;
			$this->typeConverter = new TypeConverter;
		}
	}


	/**
	 * Connects to the database server if not already connected.
	 * @throws ConnectionException
	 */
	public function connect(): void
	{
		if ($this->connection) {
			return;
		}

		try {
			$this->connection = $this->driver->connect();
		} catch (DriverException $e) {
			throw ConnectionException::from($e);
		}

		if (!$this->autoCommit) {
			$this->beginTransaction();
		}
		Arrays::invoke($this->onConnect, $this);
	}


	/**
	 * Disconnects and connects to database again.
	 */
	public function reconnect(): void
	{
		$this->disconnect();
		$this->connect();
	}


	/**
	 * Disconnects from database.
	 */
	public function disconnect(): void
	{
		$this->connection = null;
	}


	#[\Deprecated]
	public function getDsn(): string
	{
		throw new Nette\DeprecatedException(__METHOD__ . '() is deprecated.');
	}


	#[\Deprecated('use getConnection()->getNativeConnection()')]
	public function getPdo(): \PDO
	{
		return $this->getConnection()->getNativeConnection();
	}


	public function getConnection(): Drivers\Connection
	{
		$this->connect();
		return $this->connection;
	}


	#[\Deprecated('use getConnection()')]
	public function getSupplementalDriver(): Drivers\Connection
	{
		return $this->getConnection();
	}


	public function getDatabaseEngine(): Drivers\Engine
	{
		return $this->engine ??= $this->driver->createEngine(new Drivers\Accessory\LazyConnection($this->getConnection(...)));
	}


	public function getServerVersion(): string
	{
		return $this->getConnection()->getServerVersion();
	}


	public function getReflection(): Reflection
	{
		return new Reflection($this->getDatabaseEngine());
	}


	public function getTypeConverter(): TypeConverter
	{
		return $this->typeConverter;
	}


	#[\Deprecated]
	public function setRowNormalizer(?callable $normalizer): static
	{
		throw new Nette\DeprecatedException(__METHOD__ . "() is deprecated, configure 'convert*' options instead.");
	}


	/**
	 * Returns the ID of the last inserted row, or the last value from a sequence.
	 */
	public function getInsertId(?string $sequence = null): int|string
	{
		$connection = $this->getConnection(); // ConnectionException is a DriverException, the catch below must not see it
		try {
			return $connection->getInsertId($sequence);
		} catch (DriverException $e) {
			throw $this->convertException($e);
		}
	}


	/**
	 * Quotes string for use in SQL.
	 */
	public function quote(string $string): string
	{
		$connection = $this->getConnection(); // ConnectionException is a DriverException, the catch below must not see it
		try {
			return $connection->quote($string);
		} catch (DriverException $e) {
			throw $this->convertException($e);
		}
	}


	/**
	 * Starts a transaction.
	 * @throws \LogicException  when called inside a transaction
	 */
	public function beginTransaction(): void
	{
		if ($this->transactionDepth === 0) {
			$this->logOperation($this->getConnection()->beginTransaction(...), new SqlLiteral('BEGIN TRANSACTION'));
		} else {
			$this->createSavepoint($this->transactionDepth - 1);
		}

		$this->transactionDepth++;
	}


	/**
	 * Commits current transaction.
	 * @throws \LogicException  when called inside a transaction
	 */
	public function commit(): void
	{
		if ($this->transactionDepth === 0) {
			throw new \LogicException('No active transaction to commit.');

		} elseif (--$this->transactionDepth === 0) {
			$this->logOperation($this->getConnection()->commit(...), new SqlLiteral('COMMIT'));
			if (!$this->autoCommit) {
				$this->beginTransaction();
			}
		} else {
			$this->releaseSavepoint($this->transactionDepth);
		}
	}


	/**
	 * Rolls back current transaction.
	 * @throws \LogicException  when called inside a transaction
	 * @throws DriverException
	 */
	public function rollBack(): void
	{
		if ($this->transactionDepth === 0) {
			throw new \LogicException('No active transaction to roll back.');

		} elseif (--$this->transactionDepth === 0) {
			$this->logOperation($this->getConnection()->rollBack(...), new SqlLiteral('ROLLBACK'));
			if (!$this->autoCommit) {
				$this->beginTransaction();
			}
		} else {
			$this->rollbackToSavepoint($this->transactionDepth);
		}
	}


	/**
	 * Checks whether a transaction is active, either via transaction() or manual beginTransaction().
	 */
	public function isInTransaction(): bool
	{
		return $this->connection && $this->transactionDepth > 0;
	}


	/**
	 * Executes callback inside a transaction. Supports nesting.
	 * When $attempts > 1, a RetryableException raised during begin, commit
	 * or inside the callback on the outermost transaction triggers a retry
	 * of the whole callback. Callbacks must be idempotent. The $onRetry
	 * event fires before each retry and is the place to apply backoff.
	 * @param  callable(static): mixed  $callback
	 */
	public function transaction(callable $callback, int $attempts = 1): mixed
	{
		if ($attempts < 1) {
			throw new Nette\InvalidArgumentException('Number of attempts must be at least 1.');
		}

		$depth = $this->transactionDepth;
		for ($attempt = 1;; $attempt++) {
			$begun = false;
			try {
				$this->beginTransaction();
				$begun = true;
				$res = $callback($this);
				$this->commit();
				return $res;

			} catch (\Throwable $e) {
				if ($begun) {
					$this->transactionDepth = $depth + 1; // a failed COMMIT is rolled back too
					try {
						$this->rollBack();
					} catch (\Throwable) {
						// server may have already rolled back (deadlock) or the
						// connection may be gone; the original $e is what matters
					}
				}

				if ($depth === 0
					&& $attempt < $attempts
					&& $e instanceof RetryableException
				) {
					Arrays::invoke($this->onRetry, $this, $attempt, $e);
					continue;
				}

				throw $e;
			}
		}
	}


	public function setAutoCommit(bool $state): void
	{
		if ($this->autoCommit === $state) {
			return;
		}

		while ($this->transactionDepth > 0) {
			if (--$this->transactionDepth === 0) {
				$this->query('::commit');
			} else {
				$this->releaseSavepoint($this->transactionDepth);
			}
		}

		$this->autoCommit = $state;
		if (!$state && $this->connection) {
			$this->beginTransaction();
		}
	}


	public function createSavepoint(int $level): void
	{
		$this->query('SAVEPOINT LEVEL' . $level); // TODO: to driver, logOperation
	}


	public function releaseSavepoint(int $level): void
	{
		$this->query('RELEASE SAVEPOINT LEVEL' . $level);
	}


	/**
	 * Generates and executes SQL query.
	 * @param  literal-string  $sql
	 */
	public function query(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): Result
	{
		[$sql, $params] = $this->preprocess($sql, ...$params);
		return $this->logOperation(
			fn() => $this->connection->query($sql, $params),
			$this->lastQuery = new SqlLiteral($sql, $params),
		);
	}


	/**
	 * @param  literal-string  $sql
	 * @param  array<mixed>  $params
	 */
	#[\Deprecated('use query()')]
	public function queryArgs(string $sql, array $params): Result
	{
		return $this->query($sql, ...$params);
	}


	/**
	 * Preprocesses SQL query with parameter substitution and returns the resulting SQL and bound parameters.
	 * @param  literal-string  $sql
	 * @return array{string, array<mixed>}
	 */
	public function preprocess(string $sql, mixed ...$params): array
	{
		$this->connect();
		$this->preprocessor ??= new SqlPreprocessor($this);
		return $params
			? (clone $this->preprocessor)->process(func_get_args()) // a parameter may run a query when converted to string
			: [$sql, []];
	}


	/** @param \Closure(): (Drivers\Result|void)  $callback */
	private function logOperation(\Closure $callback, SqlLiteral $query): Result
	{
		try {
			$time = microtime(as_float: true);
			$result = $callback();
			$time = microtime(as_float: true) - $time;
		} catch (DriverException $e) {
			$e = $this->convertException($e);
			Arrays::invoke($this->onQuery, $this, $e);
			throw $e;
		}

		$result = new Result($this, $query, $result, $time);
		Arrays::invoke($this->onQuery, $this, $result);
		return $result;
	}


	public function getLastQuery(): ?SqlLiteral
	{
		return $this->lastQuery;
	}


	#[\Deprecated('use getLastQuery()->getSql()')]
	public function getLastQueryString(): ?string
	{
		return $this->lastQuery?->getSql();
	}


	/** @internal */
	public function convertException(DriverException $e): DriverException
	{
		$class = $this->getDatabaseEngine()->classifyException($e);
		return $class ? $class::from($e) : $e;
	}


	/********************* shortcuts ****************d*g**/


	/**
	 * Executes SQL query and returns the first row, or null if no rows were returned.
	 * @param  literal-string  $sql
	 */
	public function fetch(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): ?Row
	{
		return $this->query($sql, ...$params)->fetch();
	}


	/**
	 * Executes SQL query and returns the first row as an associative array, or null.
	 * @param  literal-string  $sql
	 * @return ?array<mixed>
	 */
	public function fetchAssoc(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): ?array
	{
		return $this->query($sql, ...$params)->fetchAssoc();
	}


	/**
	 * Executes SQL query and returns the first field of the first row, or null.
	 * @param  literal-string  $sql
	 */
	public function fetchField(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): mixed
	{
		return $this->query($sql, ...$params)->fetchField();
	}


	/**
	 * Executes SQL query and returns the first row as an indexed array, or null.
	 * @param  literal-string  $sql
	 * @return ?list<mixed>
	 */
	public function fetchList(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): ?array
	{
		return $this->query($sql, ...$params)->fetchList();
	}


	/**
	 * Executes SQL query and returns the first row as an indexed array, or null.
	 * @param  literal-string  $sql
	 * @return ?list<mixed>
	 */
	public function fetchFields(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): ?array
	{
		return $this->query($sql, ...$params)->fetchList();
	}


	/**
	 * Executes SQL query and returns rows as key-value pairs.
	 * @param  literal-string  $sql
	 * @return array<mixed, mixed>
	 */
	public function fetchPairs(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): array
	{
		return $this->query($sql, ...$params)->fetchPairs();
	}


	/**
	 * Executes SQL query and returns all rows as an array of Row objects.
	 * @param  literal-string  $sql
	 * @return list<Row>
	 */
	public function fetchAll(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): array
	{
		return $this->query($sql, ...$params)->fetchAll();
	}


	/**
	 * Creates SQL literal value.
	 */
	public static function literal(string $value, mixed ...$params): SqlLiteral
	{
		return new SqlLiteral($value, $params);
	}


	/********************* active row ****************d*g**/


	public function table(string $table): Table\Selection
	{
		return new Table\Selection($this, $table);
	}


	public function setCache(Cache $cache): static
	{
		if (isset($this->structure)) {
			throw new \LogicException('Cannot set cache after structure is created.');
		}
		$this->cache = $cache;
		return $this;
	}


	/** @internal */
	public function getCache(): ?Cache
	{
		return $this->cache;
	}


	public function setConventions(Conventions $conventions): static
	{
		if (isset($this->conventions)) {
			throw new \LogicException('Conventions are already set.');
		}
		$this->conventions = $conventions;
		return $this;
	}


	/** @internal */
	public function getConventions(): Conventions
	{
		return $this->conventions ??= new Conventions\DiscoveredConventions($this->getStructure());
	}


	public function setEntityMapping(EntityMapping $mapping): static
	{
		if (isset($this->structure)) {
			throw new \LogicException('Cannot set entity mapping after structure is created.');
		}
		$this->entityMapping = $mapping;
		return $this;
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

		$structure = $this->getStructure();
		foreach ($structure->getTables() as $tableInfo) {
			$table = $tableInfo['name'];
			foreach ($structure->getColumns($table) as $column) {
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


	/** @internal */
	public function getStructure(): Structure
	{
		if (!$this->structure) {
			$this->structure = new Structure($this->getDatabaseEngine(), $this->getCache());
			if ($this->entityMapping) {
				$this->structure->onRebuild[] = fn() => $this->validateEntityMapping();
			}
		}

		return $this->structure;
	}


	/** @internal */
	public function createActiveRow(Table\Selection $selection, array $row): Table\ActiveRow
	{
		$class = $this->entityMapping?->getClassName($selection->getName());
		$class = $class && class_exists($class) ? $class : Table\ActiveRow::class;
		return new $class($row, $selection);
	}


	/** @internal */
	public function createGroupedSelectionInstance(
		Table\Selection $selection,
		string $table,
		string $column,
	): Table\GroupedSelection
	{
		return new Table\GroupedSelection($this, $table, $column, $selection);
	}
}


class_exists(Connection::class);
