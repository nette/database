<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Drivers;

use Nette;


/**
 * Supplemental SQL Server 2005 and later database driver.
 */
class SqlsrvDriver implements Nette\Database\Driver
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
		/** @see https://msdn.microsoft.com/en-us/library/ms176027.aspx */
		return '[' . str_replace(']', ']]', $name) . ']';
	}


	public function formatDateTime(\DateTimeInterface $value): string
	{
		/** @see https://msdn.microsoft.com/en-us/library/ms187819.aspx */
		return $value->format("'Y-m-d\\TH:i:s'");
	}


	public function formatDateInterval(\DateInterval $value): string
	{
		throw new Nette\NotSupportedException;
	}


	public function formatLike(string $value, int $pos): string
	{
		/** @see https://msdn.microsoft.com/en-us/library/ms179859.aspx */
		$value = strtr($value, ["'" => "''", '%' => '[%]', '_' => '[_]', '[' => '[[]']);
		return ($pos <= 0 ? "N'%" : "N'") . $value . ($pos >= 0 ? "%'" : "'");
	}


	public function applyLimit(string &$sql, ?int $limit, ?int $offset): void
	{
		if ($limit < 0 || $offset < 0) {
			throw new Nette\InvalidArgumentException('Negative offset or limit.');

		} elseif ($limit === 0) { // FETCH NEXT 0 is rejected by the server
			$sql = preg_replace('#^\s*(SELECT(\s+DISTINCT|\s+ALL)?)#i', '$0 TOP 0', $sql, 1, $count);
			if (!$count) {
				throw new Nette\InvalidArgumentException('SQL query must begin with SELECT command.');
			}
		} elseif ($limit !== null || $offset) {
			// requires ORDER BY, see https://technet.microsoft.com/en-us/library/gg699618(v=sql.110).aspx
			$sql .= ' OFFSET ' . (int) $offset . ' ROWS'
				. ($limit !== null ? " FETCH NEXT $limit ROWS ONLY" : '');
		}
	}


	/********************* reflection ****************d*g**/


	public function getTables(): array
	{
		$tables = [];
		$rows = $this->connection->query(<<<'X'
			SELECT
				o.name,
				CASE o.type
					WHEN 'U' THEN 0
					WHEN 'V' THEN 1
				END AS [view],
				CAST(p.value AS VARCHAR(255)) AS comment
			FROM
				sys.objects o
			LEFT JOIN
				sys.extended_properties p ON p.major_id = o.object_id
				AND p.minor_id = 0
				AND p.name = 'MS_Description'
			WHERE
				o.type IN ('U', 'V')
			X);

		while ($row = $rows->fetch()) {
			$tables[] = [
				'name' => (string) $row['name'],
				'view' => (bool) $row['view'],
				'comment' => (string) ($row['comment'] ?? ''),
			];
		}

		return $tables;
	}


	public function getColumns(string $table): array
	{
		$columns = [];
		$rows = $this->connection->query(<<<'X'
			SELECT
				c.name AS name,
				o.name AS [table],
				UPPER(t.name) AS nativetype,
				CASE
					WHEN c.precision <> 0 THEN c.precision
					WHEN c.max_length <> -1 THEN c.max_length
					ELSE NULL
				END AS size,
				CASE
					WHEN TYPE_NAME(c.system_type_id) IN ('decimal', 'numeric', 'money', 'smallmoney') THEN c.scale
					ELSE NULL
				END AS scale,
				c.is_nullable AS nullable,
				OBJECT_DEFINITION(c.default_object_id) AS [default],
				c.is_identity AS autoincrement,
				CASE WHEN i.index_id IS NULL
					THEN 0
					ELSE 1
				END AS [primary],
				CAST(ep.value AS VARCHAR(255)) AS comment
			FROM
				sys.columns c
				JOIN sys.objects o ON c.object_id = o.object_id
				LEFT JOIN sys.types t ON c.user_type_id = t.user_type_id
				LEFT JOIN sys.key_constraints k ON o.object_id = k.parent_object_id AND k.type = 'PK'
				LEFT JOIN sys.index_columns i ON k.parent_object_id = i.object_id AND i.index_id = k.unique_index_id AND i.column_id = c.column_id
				LEFT JOIN sys.extended_properties ep ON
					ep.major_id = c.object_id AND
					ep.minor_id = c.column_id AND
					ep.name = 'MS_Description'
			WHERE
				o.type IN ('U', 'V')
				AND o.name = ?
			X, $table);

		while ($row = $rows->fetch()) {
			$columns[] = [
				'name' => (string) $row['name'],
				'table' => (string) $row['table'],
				'nativetype' => (string) $row['nativetype'],
				'size' => $row['size'] !== null ? (int) $row['size'] : null,
				'scale' => $row['scale'] !== null ? (int) $row['scale'] : null,
				'nullable' => (bool) $row['nullable'],
				'default' => $row['default'],
				'autoincrement' => (bool) $row['autoincrement'],
				'primary' => (bool) $row['primary'],
				'comment' => (string) ($row['comment'] ?? ''),
				'vendor' => (array) $row,
			];
		}

		return $columns;
	}


	public function getIndexes(string $table): array
	{
		$indexes = [];
		$rows = $this->connection->query(<<<'X'
			SELECT
				i.name AS name,
				CASE WHEN i.is_unique = 1 OR i.is_unique_constraint = 1
					THEN 1
					ELSE 0
				END AS [unique],
				i.is_primary_key AS [primary],
				c.name AS [column]
			FROM
				sys.indexes i
				JOIN sys.index_columns ic ON i.object_id = ic.object_id AND i.index_id = ic.index_id
				JOIN sys.columns c ON ic.object_id = c.object_id AND ic.column_id = c.column_id
				JOIN sys.tables t ON i.object_id = t.object_id
			WHERE
				t.name = ?
			ORDER BY
				i.index_id,
				ic.index_column_id
			X, $table);

		while ($row = $rows->fetch()) {
			$id = (string) $row['name'];
			$indexes[$id] ??= [
				'name' => $id,
				'unique' => (bool) $row['unique'],
				'primary' => (bool) $row['primary'],
				'columns' => [],
			];
			$indexes[$id]['columns'][] = (string) $row['column'];
		}

		return array_values($indexes);
	}


	public function getForeignKeys(string $table): array
	{
		$keys = [];
		$rows = $this->connection->query(<<<'X'
			SELECT
				fk.name AS name,
				cl.name AS local,
				tf.name AS [table],
				cf.name AS [foreign]
			FROM
				sys.foreign_keys fk
				JOIN sys.foreign_key_columns fkc ON fk.object_id = fkc.constraint_object_id
				JOIN sys.tables tl ON fkc.parent_object_id = tl.object_id
				JOIN sys.columns cl ON fkc.parent_object_id = cl.object_id AND fkc.parent_column_id = cl.column_id
				JOIN sys.tables tf ON fkc.referenced_object_id = tf.object_id
				JOIN sys.columns cf ON fkc.referenced_object_id = cf.object_id AND fkc.referenced_column_id = cf.column_id
			WHERE
				tl.name = ?
			ORDER BY
				fk.name, fkc.constraint_column_id
			X, $table);

		while ($row = $rows->fetch()) {
			$keys[] = [
				'name' => (string) $row['name'],
				'local' => (string) $row['local'],
				'table' => (string) $row['table'],
				'foreign' => (string) $row['foreign'],
			];
		}

		return $keys;
	}


	public function getColumnTypes(\PDOStatement $statement): array
	{
		$types = [];
		$count = $statement->columnCount();
		for ($col = 0; $col < $count; $col++) {
			$meta = $statement->getColumnMeta($col);
			if (
				isset($meta['sqlsrv:decl_type'])
				&& $meta['sqlsrv:decl_type'] !== 'timestamp'
			) { // timestamp does not mean time in sqlsrv
				$types[$meta['name']] = Nette\Database\Helpers::detectType($meta['sqlsrv:decl_type']);
			} elseif (isset($meta['native_type'])) {
				$types[$meta['name']] = Nette\Database\Helpers::detectType($meta['native_type']);
			}
		}

		return $types;
	}
}
