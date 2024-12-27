<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Drivers;

use Nette;


/**
 * Supplemental MS SQL database driver.
 */
class MsSqlDriver implements Nette\Database\Driver
{
	private Nette\Database\Connection $connection;


	public function initialize(Nette\Database\Connection $connection, array $options): void
	{
		$this->connection = $connection;
	}


	public function isSupported(string $feature): bool
	{
		return $feature === self::SupportDefaultValues;
	}


	public function convertException(\PDOException $e): Nette\Database\DriverException
	{
		$code = $e->errorInfo[1] ?? null;
		if ($code === 2627 || $code === 2601) {
			return Nette\Database\UniqueConstraintViolationException::from($e);

		} elseif ($code === 515) {
			return Nette\Database\NotNullConstraintViolationException::from($e);

		} elseif ($code === 547) {
			return match (true) {
				str_contains($e->getMessage(), 'CHECK constraint') => Nette\Database\CheckConstraintViolationException::from($e),
				str_contains($e->getMessage(), 'FOREIGN KEY constraint'),
				str_contains($e->getMessage(), 'REFERENCE constraint') => Nette\Database\ForeignKeyConstraintViolationException::from($e),
				// the message is localized per login language and cannot be classified further
				default => Nette\Database\ConstraintViolationException::from($e),
			};

		} elseif ($code === 1205) {
			return Nette\Database\DeadlockException::from($e);

		} elseif ($code === 1222) {
			return Nette\Database\LockTimeoutException::from($e);
		}

		return Nette\Database\DriverException::from($e);
	}


	/********************* SQL ****************d*g**/


	public function delimite(string $name): string
	{
		// @see https://msdn.microsoft.com/en-us/library/ms176027.aspx
		return '[' . str_replace(']', ']]', $name) . ']';
	}


	public function formatDateTime(\DateTimeInterface $value): string
	{
		return $value->format("'Y-m-d H:i:s'");
	}


	public function formatDateInterval(\DateInterval $value): string
	{
		throw new Nette\NotSupportedException;
	}


	public function formatLike(string $value, int $pos): string
	{
		$value = strtr($value, ["'" => "''", '%' => '[%]', '_' => '[_]', '[' => '[[]']);
		return ($pos <= 0 ? "N'%" : "N'") . $value . ($pos >= 0 ? "%'" : "'");
	}


	public function applyLimit(string &$sql, ?int $limit, ?int $offset): void
	{
		if ($offset) {
			throw new Nette\NotSupportedException('Offset is not supported by this database.');

		} elseif ($limit < 0) {
			throw new Nette\InvalidArgumentException('Negative offset or limit.');

		} elseif ($limit !== null) {
			$sql = preg_replace('#^\s*(SELECT(\s+DISTINCT|\s+ALL)?|UPDATE|DELETE)#i', '$0 TOP ' . $limit, $sql, 1, $count);
			if (!$count) {
				throw new Nette\InvalidArgumentException('SQL query must begin with SELECT, UPDATE or DELETE command.');
			}
		}
	}


	/********************* reflection ****************d*g**/


	public function getTables(): array
	{
		$tables = [];
		$rows = $this->connection->query(<<<'X'
			SELECT
				TABLE_SCHEMA,
				TABLE_NAME,
				TABLE_TYPE,
				CAST(ISNULL(p.value, '') AS VARCHAR(255)) AS comment
			FROM
				INFORMATION_SCHEMA.TABLES t
			LEFT JOIN
				sys.extended_properties p ON p.major_id = OBJECT_ID(TABLE_SCHEMA + '.' + TABLE_NAME)
				AND p.minor_id = 0
				AND p.name = 'MS_Description'
			X);

		while ($row = $rows->fetch()) {
			$tables[] = [
				'name' => $row['TABLE_SCHEMA'] . '.' . $row['TABLE_NAME'],
				'view' => ($row['TABLE_TYPE'] ?? null) === 'VIEW',
				'comment' => (string) ($row['comment'] ?? ''),
			];
		}

		return $tables;
	}


	public function getColumns(string $table): array
	{
		[$tableSchema, $tableName] = $this->splitTableName($table);
		$columns = [];

		$rows = $this->connection->query(<<<'X'
			SELECT
				c.COLUMN_NAME,
				c.DATA_TYPE,
				c.CHARACTER_MAXIMUM_LENGTH,
				c.NUMERIC_PRECISION,
				CASE
					WHEN c.DATA_TYPE IN ('decimal', 'numeric', 'money', 'smallmoney') THEN c.NUMERIC_SCALE
					ELSE NULL
				END AS NUMERIC_SCALE,
				c.IS_NULLABLE,
				c.COLUMN_DEFAULT,
				COLUMNPROPERTY(OBJECT_ID(c.TABLE_SCHEMA + '.' + c.TABLE_NAME), c.COLUMN_NAME, 'IsIdentity') AS autoincrement,
				CASE WHEN pk.COLUMN_NAME IS NULL THEN 0 ELSE 1 END AS [primary],
				CAST(p.value AS NVARCHAR(4000)) AS comment
			FROM
				INFORMATION_SCHEMA.COLUMNS c
				LEFT JOIN (
					SELECT kcu.TABLE_SCHEMA, kcu.TABLE_NAME, kcu.COLUMN_NAME
					FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS tc
					JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE kcu ON
						tc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME AND
						tc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
					WHERE tc.CONSTRAINT_TYPE = 'PRIMARY KEY'
				) pk ON
					pk.TABLE_SCHEMA = c.TABLE_SCHEMA AND
					pk.TABLE_NAME = c.TABLE_NAME AND
					pk.COLUMN_NAME = c.COLUMN_NAME
				LEFT JOIN sys.extended_properties p ON
					p.major_id = OBJECT_ID(c.TABLE_SCHEMA + '.' + c.TABLE_NAME) AND
					p.minor_id = COLUMNPROPERTY(OBJECT_ID(c.TABLE_SCHEMA + '.' + c.TABLE_NAME), c.COLUMN_NAME, 'ColumnId') AND
					p.name = 'MS_Description'
			WHERE
				c.TABLE_SCHEMA = ?
				AND c.TABLE_NAME = ?
			X, $tableSchema, $tableName);

		while ($row = $rows->fetch()) {
			$columns[] = [
				'name' => $row['COLUMN_NAME'],
				'table' => $table,
				'nativetype' => strtoupper($row['DATA_TYPE']),
				'size' => $row['CHARACTER_MAXIMUM_LENGTH'] ?? $row['NUMERIC_PRECISION'],
				'scale' => $row['NUMERIC_SCALE'] !== null ? (int) $row['NUMERIC_SCALE'] : null,
				'nullable' => $row['IS_NULLABLE'] === 'YES',
				'default' => $row['COLUMN_DEFAULT'],
				// the query returns ints on purpose: pdo_dblib gives BIT as 'True'/'False' and (bool) 'False' is true
				'autoincrement' => (bool) $row['autoincrement'],
				'primary' => (bool) $row['primary'],
				'comment' => $row['comment'] ?? '',
				'vendor' => (array) $row,
			];
		}

		return $columns;
	}


	public function getIndexes(string $table): array
	{
		[, $tableName] = $this->splitTableName($table);
		$indexes = [];

		$rows = $this->connection->query(<<<'X'
			SELECT
				ind.name AS name,
				col.name AS [column],
				ind.is_unique,
				ind.is_primary_key
			FROM
				sys.indexes ind
				INNER JOIN sys.index_columns ic ON ind.object_id = ic.object_id AND ind.index_id = ic.index_id
				INNER JOIN sys.columns col ON ic.object_id = col.object_id AND ic.column_id = col.column_id
				INNER JOIN sys.tables t ON ind.object_id = t.object_id
			WHERE
				t.name = ?
			ORDER BY
				ind.name, ic.index_column_id
			X, $tableName);

		while ($row = $rows->fetch()) {
			$id = (string) $row['name'];
			$indexes[$id] ??= [
				'name' => $id,
				'unique' => $row['is_unique'] !== 'False',
				'primary' => $row['is_primary_key'] !== 'False',
				'columns' => [],
			];
			$indexes[$id]['columns'][] = (string) $row['column'];
		}

		return array_values($indexes);
	}


	public function getForeignKeys(string $table): array
	{
		[$tableSchema, $tableName] = $this->splitTableName($table);
		$keys = [];

		$rows = $this->connection->query(<<<'X'
			SELECT
				obj.name AS name,
				col1.name AS local,
				tab2.name AS [table],
				col2.name AS [foreign]
			FROM
				sys.foreign_key_columns fkc
				INNER JOIN sys.objects obj
					ON obj.object_id = fkc.constraint_object_id
				INNER JOIN sys.tables tab1
					ON tab1.object_id = fkc.parent_object_id
				INNER JOIN sys.schemas sch
					ON tab1.schema_id = sch.schema_id
				INNER JOIN sys.columns col1
					ON col1.column_id = parent_column_id AND col1.object_id = tab1.object_id
				INNER JOIN sys.tables tab2
					ON tab2.object_id = fkc.referenced_object_id
				INNER JOIN sys.columns col2
					ON col2.column_id = referenced_column_id AND col2.object_id = tab2.object_id
			WHERE
				tab1.name = ?
			X, $tableName);

		while ($row = $rows->fetch()) {
			$keys[] = [
				'name' => (string) $row['name'],
				'local' => (string) $row['local'],
				'table' => $tableSchema . '.' . $row['table'],
				'foreign' => (string) $row['foreign'],
			];
		}

		return $keys;
	}


	public function getColumnTypes(\PDOStatement $statement): array
	{
		return Nette\Database\Helpers::detectTypes($statement);
	}


	/** @return array{string, string} schema and table name */
	private function splitTableName(string $table): array
	{
		if (str_contains($table, '.')) {
			[$schema, $name] = explode('.', $table, 2);
			return [$schema, $name];
		}

		return [(string) $this->connection->query('SELECT SCHEMA_NAME()')->fetchField(), $table];
	}
}
