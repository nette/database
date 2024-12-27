<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Drivers;

use Nette;
use function in_array;


/**
 * Supplemental SQLite3 database driver.
 */
class SqliteDriver implements Nette\Database\Driver
{
	private Nette\Database\Connection $connection;
	private string $fmtDateTime;


	public function initialize(Nette\Database\Connection $connection, array $options): void
	{
		$this->connection = $connection;
		$this->fmtDateTime = $options['formatDateTime'] ?? 'U';
	}


	public function isSupported(string $feature): bool
	{
		return $feature === self::SupportMultiInsertAsSelect
			|| $feature === self::SupportMultiColumnAsOrCondition
			|| $feature === self::SupportDefaultValues;
	}


	public function convertException(\PDOException $e): Nette\Database\DriverException
	{
		$code = $e->errorInfo[1] ?? null;
		$msg = $e->getMessage();
		if ($code !== 19) {
			return Nette\Database\DriverException::from($e);

		} elseif (
			str_contains($msg, 'must be unique')
			|| str_contains($msg, 'is not unique')
			|| str_contains($msg, 'UNIQUE constraint failed')
		) {
			return Nette\Database\UniqueConstraintViolationException::from($e);

		} elseif (
			str_contains($msg, 'may not be NULL')
			|| str_contains($msg, 'NOT NULL constraint failed')
		) {
			return Nette\Database\NotNullConstraintViolationException::from($e);

		} elseif (
			str_contains($msg, 'foreign key constraint failed')
			|| str_contains($msg, 'FOREIGN KEY constraint failed')
		) {
			return Nette\Database\ForeignKeyConstraintViolationException::from($e);

		} elseif (str_contains($msg, 'CHECK constraint failed')) {
			return Nette\Database\CheckConstraintViolationException::from($e);

		} else {
			return Nette\Database\ConstraintViolationException::from($e);
		}
	}


	/********************* SQL ****************d*g**/


	public function delimite(string $name): string
	{
		return str_contains($name, ']') // there is no escape for ] inside [...]
			? '"' . str_replace('"', '""', $name) . '"'
			: "[$name]";
	}


	public function formatDateTime(\DateTimeInterface $value): string
	{
		return $value->format($this->fmtDateTime);
	}


	public function formatDateInterval(\DateInterval $value): string
	{
		throw new Nette\NotSupportedException;
	}


	public function formatLike(string $value, int $pos): string
	{
		$value = addcslashes(substr($this->connection->quote($value), 1, -1), '%_\\');
		return ($pos <= 0 ? "'%" : "'") . $value . ($pos >= 0 ? "%'" : "'") . " ESCAPE '\\'";
	}


	public function applyLimit(string &$sql, ?int $limit, ?int $offset): void
	{
		if ($limit < 0 || $offset < 0) {
			throw new Nette\InvalidArgumentException('Negative offset or limit.');

		} elseif ($limit !== null || $offset) {
			$sql .= ' LIMIT ' . ($limit ?? '-1')
				. ($offset ? ' OFFSET ' . $offset : '');
		}
	}


	/********************* reflection ****************d*g**/


	public function getTables(): array
	{
		$tables = [];
		$rows = $this->connection->query(<<<'X'
			SELECT name, type = 'view' as view
			FROM sqlite_master
			WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%'
			UNION ALL
			SELECT name, type = 'view' as view
			FROM sqlite_temp_master
			WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%'
			ORDER BY name
			X);

		while ($row = $rows->fetch()) {
			$tables[] = [
				'name' => (string) $row['name'],
				'view' => (bool) $row['view'],
				'comment' => null,
			];
		}

		return $tables;
	}


	public function getColumns(string $table): array
	{
		$createSql = $this->connection->query(<<<'X'
			SELECT sql
			FROM sqlite_master
			WHERE type = 'table' AND name = ?
			UNION ALL
			SELECT sql
			FROM sqlite_temp_master
			WHERE type = 'table' AND name = ?
			X, $table, $table)->fetch();

		$columns = [];
		$pragma = version_compare($this->connection->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION), '3.26', '>=')
			? 'table_xinfo' // lists generated columns too
			: 'table_info';
		$rows = $this->connection->query("PRAGMA $pragma(?name)", $table);
		while ($row = $rows->fetch()) {
			if (($row['hidden'] ?? 0) === 1) { // hidden column of a virtual table
				continue;
			}

			$column = $row['name'];
			$q = preg_quote($column, '/');
			$pattern = "/(\"$q\"|`$q`|\\[$q]|\\b$q)\\s+[^,]+\\s+PRIMARY\\s+KEY\\s+AUTOINCREMENT/Ui";
			$type = preg_replace('# GENERATED ALWAYS$#iD', '', $row['type']); // older SQLite counts it to the type
			$typeInfo = Nette\Database\Helpers::parseColumnType($type);
			$columns[] = [
				'name' => $column,
				'table' => $table,
				'nativetype' => strtoupper($typeInfo['type'] ?? 'BLOB'),
				'size' => $typeInfo['size'],
				'scale' => $typeInfo['scale'],
				'nullable' => $row['notnull'] === 0,
				'default' => $row['dflt_value'],
				'autoincrement' => $createSql && preg_match($pattern, $createSql['sql']),
				'primary' => $row['pk'] > 0,
				'comment' => null,
				'vendor' => (array) $row,
			];
		}

		return $columns;
	}


	public function getIndexes(string $table): array
	{
		$indexes = [];
		$rows = $this->connection->query('PRAGMA index_list(?name)', $table);
		while ($row = $rows->fetch()) {
			$id = (string) $row['name'];
			$columns = [];
			$res = $this->connection->query('PRAGMA index_info(?name)', $id);
			while ($info = $res->fetch()) {
				$columns[] = (string) $info['name'];
			}

			$indexes[$id] = [
				'name' => $id,
				'unique' => (bool) $row['unique'],
				'primary' => ($row['origin'] ?? null) === 'pk',
				'columns' => $columns,
			];
		}

		if (!$indexes) { // @see http://www.sqlite.org/lang_createtable.html#rowid
			foreach ($this->getColumns($table) as $column) {
				if ($column['vendor']['pk']) {
					$indexes[] = [
						'name' => 'ROWID',
						'unique' => true,
						'primary' => true,
						'columns' => [$column['name']],
					];
					break;
				}
			}
		}

		return array_values($indexes);
	}


	public function getForeignKeys(string $table): array
	{
		$keys = [];
		$rows = $this->connection->query('PRAGMA foreign_key_list(?name)', $table);
		while ($row = $rows->fetch()) {
			if ($row['to'] === null) { // omitted columns mean the primary key
				$primary = array_column(array_column($this->getColumns($row['table']), 'vendor'), 'name', 'pk');
				$row['to'] = $primary[$row['seq'] + 1] ?? null;
			}

			$keys[] = [
				'name' => (string) $row['id'], // SQLite does not expose FK names via PRAGMA, synthetic id is used
				'local' => (string) $row['from'],
				'table' => (string) $row['table'],
				'foreign' => (string) $row['to'],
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
			if (isset($meta['sqlite:decl_type'])) {
				$types[$meta['name']] = $this->fmtDateTime === 'U' && in_array($meta['sqlite:decl_type'], ['DATE', 'DATETIME'], true)
					? Nette\Database\IStructure::FIELD_UNIX_TIMESTAMP
					: Nette\Database\Helpers::detectType($meta['sqlite:decl_type']);
			} elseif (isset($meta['native_type'])) {
				$types[$meta['name']] = Nette\Database\Helpers::detectType($meta['native_type']);
			}
		}

		return $types;
	}
}
