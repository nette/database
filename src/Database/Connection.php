<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database;

use JetBrains\PhpStorm\Language;
use Nette;
use Nette\Utils\{Arrays, DateTime};
use PDO;
use PDOException;
use function func_get_args;


/**
 * Manages database connection and executes SQL queries.
 */
class Connection
{
	private const Drivers = [
		'pdo-mssql' => Drivers\Engines\MSSQLEngine::class,
		'pdo-mysql' => Drivers\Engines\MySQLEngine::class,
		'pdo-oci' => Drivers\Engines\OracleEngine::class,
		'pdo-odbc' => Drivers\Engines\ODBCEngine::class,
		'pdo-pgsql' => Drivers\Engines\PostgreSQLEngine::class,
		'pdo-sqlite' => Drivers\Engines\SQLiteEngine::class,
		'pdo-sqlsrv' => Drivers\Engines\SQLServerEngine::class,
	];

	/** @var array<callable(static): void>  Occurs after connection is established */
	public array $onConnect = [];

	/** @var array<callable(static, Result|DriverException): void>  Occurs after query is executed */
	public array $onQuery = [];

	/** @var array<callable(static, int, RetryableException): void>  Occurs before a transaction() retry */
	public array $onRetry = [];
	private Drivers\Engine $engine;
	private SqlPreprocessor $preprocessor;
	private ?PDO $pdo = null;

	/** @var ?\Closure(array<string, mixed>, Result): array<string, mixed> */
	private ?\Closure $rowNormalizer;
	private ?string $sql = null;
	private int $transactionDepth = 0;


	public function __construct(
		private readonly string $dsn,
		#[\SensitiveParameter]
		private readonly ?string $user = null,
		#[\SensitiveParameter]
		private readonly ?string $password = null,
		/** @var array<mixed> */
		private readonly array $options = [],
	) {
		$this->rowNormalizer = ($options['newDateTime'] ?? null) === false
			? fn(array $row, ResultSet $resultSet): array => Helpers::normalizeRow($row, $resultSet, DateTime::class)
			: Helpers::normalizeRow(...);
	}


	/**
	 * Connects to the database server if not already connected.
	 * @throws ConnectionException
	 */
	public function connect(): void
	{
		if ($this->pdo) {
			return;
		}

		$dsn = $this->dsn;
		$driverClass = ($this->options['driverClass'] ?? null) ?: Drivers\Engines\MySQLEngine::class;
		if (str_starts_with($dsn, 'mysql:') && is_a($driverClass, Drivers\Engines\MySQLEngine::class, allow_string: true)) {
			$dsn = Drivers\Engines\MySQLEngine::setDsnCharset($dsn, $this->options);
		}

		try {
			$pdo = new PDO($dsn, $this->user, $this->password, $this->options);
		} catch (PDOException $e) {
			throw ConnectionException::from($e);
		}

		$driver = explode(':', $this->dsn)[0];
		$class = empty($this->options['driverClass'])
			? (self::Drivers['pdo-' . $driver] ?? throw new \LogicException("Unknown PDO driver '$driver'."))
			: $this->options['driverClass'];
		if (!class_exists($class)) {
			throw new Nette\InvalidStateException(empty($this->options['driverClass'])
				? "Driver class '$class' not found, specify it using the 'driverClass' option."
				: "Driver class '$class' not found.");
		}
		$this->engine = new $class;
		if (!$this->engine instanceof Drivers\Engine) {
			throw new Nette\InvalidStateException("Driver class '$class' does not implement " . Drivers\Engine::class . '.');
		}
		$this->pdo = $pdo;

		$this->preprocessor = new SqlPreprocessor($this);
		try {
			$this->engine->initialize($this, $this->options);
		} catch (\Throwable $e) {
			$this->pdo = null; // the next query must not run on a connection that is only half set up
			throw $e;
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
		$this->pdo = null;
	}


	public function getDsn(): string
	{
		return $this->dsn;
	}


	public function getPdo(): PDO
	{
		$this->connect();
		return $this->pdo ?? throw new Nette\ShouldNotHappenException;
	}


	#[\Deprecated('use getDatabaseEngine()')]
	public function getSupplementalDriver(): Drivers\Engine
	{
		$this->connect();
		return $this->engine;
	}


	public function getDatabaseEngine(): Drivers\Engine
	{
		$this->connect();
		return $this->engine;
	}


	public function getReflection(): Reflection
	{
		return new Reflection($this->getDatabaseEngine());
	}


	/**
	 * Sets a callback for normalizing each result row (e.g., type conversion). Pass null to disable.
	 * @param ?(callable(array<mixed>, ResultSet): array<mixed>) $normalizer
	 */
	public function setRowNormalizer(?callable $normalizer): static
	{
		$this->rowNormalizer = $normalizer ? $normalizer(...) : null;
		return $this;
	}


	/**
	 * Returns the ID of the last inserted row, or the last value from a sequence.
	 */
	public function getInsertId(?string $sequence = null): string
	{
		$pdo = $this->getPdo(); // ConnectionException is a PDOException, the catch below must not see it
		try {
			$res = $pdo->lastInsertId($sequence);
			return $res === false ? '0' : $res;
		} catch (PDOException $e) {
			throw $this->engine->convertException($e);
		}
	}


	/**
	 * Quotes string for use in SQL.
	 */
	public function quote(string $string, int $type = PDO::PARAM_STR): string
	{
		$pdo = $this->getPdo(); // ConnectionException is a PDOException, the catch below must not see it
		try {
			$res = $pdo->quote($string, $type);
			if ($res === false) {
				throw new PDOException('String is not valid in the charset of the connection.');
			}

			return $type === PDO::PARAM_STR && str_contains($res, "\\'") // SqlPreprocessor takes \' for the end of the string
				? "'" . implode("''", array_map(fn($part) => substr($pdo->quote($part), 1, -1), explode("'", $string))) . "'"
				: $res;

		} catch (PDOException $e) {
			throw $this->engine->convertException($e);
		}
	}


	/**
	 * Starts a transaction.
	 * @throws \LogicException  when called inside a transaction
	 */
	public function beginTransaction(): void
	{
		if ($this->transactionDepth !== 0) {
			throw new \LogicException(__METHOD__ . '() call is forbidden inside a transaction() callback');
		}

		$this->query('::beginTransaction');
	}


	/**
	 * Commits current transaction.
	 * @throws \LogicException  when called inside a transaction
	 */
	public function commit(): void
	{
		if ($this->transactionDepth !== 0) {
			throw new \LogicException(__METHOD__ . '() call is forbidden inside a transaction() callback');
		}

		$this->query('::commit');
	}


	/**
	 * Rolls back current transaction.
	 * @throws \LogicException  when called inside a transaction
	 * @throws DriverException
	 */
	public function rollBack(): void
	{
		if ($this->transactionDepth !== 0) {
			throw new \LogicException(__METHOD__ . '() call is forbidden inside a transaction() callback');
		}

		$this->query('::rollBack');
	}


	/**
	 * Checks whether a transaction is active, either via transaction() or manual beginTransaction().
	 */
	public function isInTransaction(): bool
	{
		return $this->transactionDepth > 0 || ($this->pdo?->inTransaction() ?? false);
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

		for ($attempt = 1;; $attempt++) {
			$phase = 'begin';
			try {
				if ($this->transactionDepth === 0) {
					$this->beginTransaction();
				}

				$this->transactionDepth++;
				$phase = 'body';
				$res = $callback($this);
				$this->transactionDepth--;
				$phase = 'commit';
				if ($this->transactionDepth === 0) {
					$this->commit();
				}

				return $res;

			} catch (\Throwable $e) {
				if ($phase === 'body') {
					$this->transactionDepth--;
				}

				if ($this->transactionDepth === 0 && $phase !== 'begin') {
					try {
						$this->rollBack();
					} catch (\Throwable) {
						// server may have already rolled back (deadlock) or the
						// connection may be gone; the original $e is what matters
					}
				}

				if ($this->transactionDepth === 0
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


	/**
	 * Generates and executes SQL query.
	 * @param  literal-string  $sql
	 */
	public function query(#[Language('SQL')] string $sql, #[Language('GenericSQL')] mixed ...$params): Result
	{
		[$this->sql, $params] = $this->preprocess($sql, ...$params);
		try {
			$result = new Result($this, $this->sql, $params, $this->rowNormalizer);
		} catch (PDOException $e) {
			Arrays::invoke($this->onQuery, $this, $e);
			throw $e;
		}

		Arrays::invoke($this->onQuery, $this, $result);
		return $result;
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
		return $params
			? (clone $this->preprocessor)->process(func_get_args()) // a parameter may run a query when converted to string
			: [$sql, []];
	}


	public function getLastQueryString(): ?string
	{
		return $this->sql;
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
}
