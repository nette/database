<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database;

use Nette;
use Nette\Utils\Arrays;
use PDO;
use function count, gettype, is_float, is_int;


/**
 * Represents a database result set.
 * @implements \Iterator<int, Row>
 */
class Result implements \Iterator
{
	private ?\PDOStatement $pdoStatement = null;
	private Row|false|null $lastRow = null;
	private int $lastRowKey = -1;
	private bool $duplicatesChecked = false;

	/** @var list<Row> */
	private array $rows;
	private float $time;

	/** @var array<string, string> column name => type */
	private array $types;


	public function __construct(
		private readonly Connection $connection,
		private readonly string $queryString,
		/** @var  mixed[] */
		private readonly array $params,
		/** @var ?\Closure(array<string, mixed>, self): array<string, mixed> */
		private readonly ?\Closure $normalizer = null,
	) {
		$time = microtime(as_float: true);
		$types = ['boolean' => PDO::PARAM_BOOL, 'integer' => PDO::PARAM_INT, 'resource' => PDO::PARAM_LOB, 'NULL' => PDO::PARAM_NULL];

		try {
			if (str_starts_with($queryString, '::')) {
				$connection->getPdo()->{substr($queryString, 2)}();
			} else {
				$this->pdoStatement = $connection->getPdo()->prepare($queryString);
				foreach ($params as $key => $value) {
					if (is_float($value)) { // PDO has no float type and would stringify the value with the precision ini
						$value = Helpers::formatFloat($value);
					}

					$this->pdoStatement->bindValue(is_int($key) ? $key + 1 : $key, $value, $types[gettype($value)] ?? PDO::PARAM_STR);
				}

				$this->pdoStatement->setFetchMode(PDO::FETCH_ASSOC);
				$this->pdoStatement->execute();
			}
		} catch (\PDOException $e) {
			throw $this->convertException($e);
		}

		$this->time = microtime(as_float: true) - $time;
	}


	#[\Deprecated(since: '3.1.4')]
	public function getConnection(): Connection
	{
		return $this->connection;
	}


	/** @internal */
	public function getPdoStatement(): ?\PDOStatement
	{
		return $this->pdoStatement;
	}


	public function getQueryString(): string
	{
		return $this->queryString;
	}


	/** @return mixed[] */
	public function getParameters(): array
	{
		return $this->params;
	}


	public function getColumnCount(): ?int
	{
		return $this->pdoStatement ? $this->pdoStatement->columnCount() : null;
	}


	public function getRowCount(): ?int
	{
		return $this->pdoStatement ? $this->pdoStatement->rowCount() : null;
	}


	/** @return array<string, string> */
	public function getColumnTypes(): array
	{
		if ($this->pdoStatement === null) {
			return [];
		}

		$this->types ??= $this->connection->getDatabaseEngine()->getColumnTypes($this->pdoStatement);
		return $this->types;
	}


	public function getTime(): float
	{
		return $this->time;
	}


	/**
	 * @internal
	 * @param array<mixed> $row
	 * @return array<mixed>
	 */
	public function normalizeRow(array $row): array
	{
		return $this->normalizer
			? ($this->normalizer)($row, $this)
			: $row;
	}


	/********************* misc tools ****************d*g**/


	/**
	 * Displays result set as HTML table.
	 */
	public function dump(): void
	{
		Helpers::dumpResult($this);
	}


	/********************* interface Iterator ****************d*g**/


	public function rewind(): void
	{
		if ($this->lastRow === false) {
			throw new Nette\InvalidStateException(self::class . ' implements only one way iterator.');
		}
	}


	public function current(): Row|false|null
	{
		return $this->lastRow;
	}


	public function key(): int
	{
		return $this->lastRowKey;
	}


	public function next(): void
	{
		$this->lastRow = false;
	}


	public function valid(): bool
	{
		if ($this->lastRow) {
			return true;
		}

		// only a row fetched here belongs to the iterator, one taken by the caller's fetch() is gone;
		// assigning the result directly would turn the false left by next() into null and lose the rewind guard
		$row = $this->fetch();
		if ($row === null) {
			return false;
		}

		$this->lastRow = $row;
		return true;
	}


	/********************* fetch ****************d*g**/


	/**
	 * Returns the next row as an associative array, or null if there are no more rows.
	 * When $path is given, fetches all rows and restructures them using Arrays::associate().
	 * @return ?array<mixed>
	 */
	public function fetchAssoc(?string $path = null): ?array
	{
		if ($path !== null) {
			return Arrays::associate($this->fetchAll(), $path);
		}

		try {
			$data = $this->pdoStatement?->fetch();
		} catch (\PDOException $e) { // the database computes some rows only when they are read
			throw $this->convertException($e);
		}

		if (!$data) {
			$this->pdoStatement?->closeCursor();
			return null;

		} elseif (!$this->duplicatesChecked) {
			$this->duplicatesChecked = true;
			if (count($data) !== $this->pdoStatement->columnCount()) {
				$duplicates = Helpers::findDuplicates($this->pdoStatement);
				trigger_error("Found duplicate columns in database result set: $duplicates.");
			}
		}

		return $this->normalizeRow($data);
	}


	/**
	 * Returns the next row as a Row object or null if there are no more rows.
	 */
	public function fetch(): ?Row
	{
		$data = $this->fetchAssoc();
		if ($data === null) {
			return null;
		}

		$this->lastRowKey++;
		return Arrays::toObject($data, new Row);
	}


	/**
	 * Returns the first field of the next row or null if there are no more rows.
	 */
	public function fetchField(): mixed
	{
		$row = $this->fetchAssoc();
		return $row ? reset($row) : null;
	}


	/**
	 * Returns the next row as indexed array or null if there are no more rows.
	 * @return ?list<mixed>
	 */
	public function fetchList(): ?array
	{
		$row = $this->fetchAssoc();
		return $row ? array_values($row) : null;
	}


	/**
	 * Alias for fetchList().
	 * @return ?list<mixed>
	 */
	public function fetchFields(): ?array
	{
		return $this->fetchList();
	}


	/**
	 * Returns all rows as associative array, where first argument specifies key column and second value column.
	 * For duplicate keys, the last value is used. When using null as key, array is indexed from zero.
	 * Alternatively accepts callback returning value or key-value pairs.
	 * @param  string|int|(\Closure(Row): array{0: mixed, 1?: mixed})|null  $keyOrCallback
	 * @return array<mixed, mixed>
	 */
	public function fetchPairs(string|int|\Closure|null $keyOrCallback = null, string|int|null $value = null): array
	{
		return Helpers::toPairs($this->fetchAll(), $keyOrCallback, $value);
	}


	/**
	 * Returns all remaining rows as array of Row objects.
	 * @return list<Row>
	 */
	public function fetchAll(): array
	{
		$this->rows ??= iterator_to_array($this, preserve_keys: false);
		return $this->rows;
	}


	private function convertException(\PDOException $e): DriverException
	{
		$e = $this->connection->getDatabaseEngine()->convertException($e);
		$e->queryString = $this->queryString;
		$e->params = $this->params;
		return $e;
	}
}


class_exists(ResultSet::class);
