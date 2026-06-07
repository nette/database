<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Drivers\Engines;

use Nette;
use Nette\Database\{DateTime, TypeConverter};
use Nette\Database\Drivers\{Connection, Engine};
use function in_array, is_int;


/**
 * SQLite database platform.
 */
class SQLiteEngine implements Engine
{
	public string $formatDateTime = 'U';


	public function __construct(
		private readonly Connection $connection,
	) {
	}


	public function isSupported(string $feature): bool
	{
		return $feature === self::SupportMultiInsertAsSelect
			|| $feature === self::SupportMultiColumnAsOrCondition
			|| $feature === self::SupportDefaultValues;
	}


	public function classifyException(Nette\Database\DriverException $e): ?string
	{
		$message = $e->getMessage();
		if ($e->getCode() !== 19) {
			return null;

		} elseif (
			str_contains($message, 'must be unique')
			|| str_contains($message, 'is not unique')
			|| str_contains($message, 'UNIQUE constraint failed')
		) {
			return Nette\Database\UniqueConstraintViolationException::class;

		} elseif (
			str_contains($message, 'may not be NULL')
			|| str_contains($message, 'NOT NULL constraint failed')
		) {
			return Nette\Database\NotNullConstraintViolationException::class;

		} elseif (
			str_contains($message, 'foreign key constraint failed')
			|| str_contains($message, 'FOREIGN KEY constraint failed')
		) {
			return Nette\Database\ForeignKeyConstraintViolationException::class;

		} elseif (str_contains($message, 'CHECK constraint failed')) {
			return Nette\Database\CheckConstraintViolationException::class;

		} else {
			return Nette\Database\ConstraintViolationException::class;
		}
	}


	/********************* SQL ****************d*g**/


	public function delimit(string $name): string
	{
		return str_contains($name, ']') // there is no escape for ] inside [...]
			? '"' . str_replace('"', '""', $name) . '"'
			: "[$name]";
	}


	public function formatDateTime(\DateTimeInterface $value): string
	{
		return $value->format($this->formatDateTime);
	}


	public function formatDateInterval(\DateInterval $value): string
	{
		throw new Nette\NotSupportedException;
	}


	public function applyLimit(string $sql, ?int $limit, ?int $offset): string
	{
		if ($limit < 0 || $offset < 0) {
			throw new Nette\InvalidArgumentException('Negative offset or limit.');

		} elseif ($limit !== null || $offset) {
			$sql .= ' LIMIT ' . ($limit ?? '-1')
				. ($offset ? ' OFFSET ' . $offset : '');
		}

		return $sql;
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
		$columns = [];
		$pragma = version_compare($this->connection->getServerVersion(), '3.26', '>=')
			? 'table_xinfo' // lists generated columns too
			: 'table_info';
		// a primary key without an index of its own is an alias of rowid, which the database fills in
		$rowid = true;
		$indexes = $this->connection->query("PRAGMA index_list({$this->delimit($table)})");
		while ($index = $indexes->fetch()) {
			$rowid = $rowid && ($index['origin'] ?? null) !== 'pk';
		}

		$rows = $this->connection->query("PRAGMA $pragma({$this->delimit($table)})");
		while ($row = $rows->fetch()) {
			if (($row['hidden'] ?? 0) === 1) { // hidden column of a virtual table
				continue;
			}

			$type = preg_replace('# GENERATED ALWAYS$#iD', '', $row['type']); // older SQLite counts it to the type
			$typeInfo = Nette\Database\Helpers::parseColumnType($type);
			$columns[] = [
				'name' => $row['name'],
				'table' => $table,
				'nativeType' => strtoupper($typeInfo['type'] ?? 'BLOB'),
				'size' => $typeInfo['size'],
				'scale' => $typeInfo['scale'],
				'nullable' => $row['notnull'] === 0,
				'default' => $row['dflt_value'],
				'autoIncrement' => $rowid && $row['pk'] > 0,
				'primary' => $row['pk'] > 0,
				'comment' => null,
				'vendor' => $row,
			];
		}

		return $columns;
	}


	public function getIndexes(string $table): array
	{
		$indexes = [];
		$rows = $this->connection->query("PRAGMA index_list({$this->delimit($table)})");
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
		$rows = $this->connection->query("PRAGMA foreign_key_list({$this->delimit($table)})");
		while ($row = $rows->fetch()) {
			if ($row['to'] === null) { // omitted columns mean the primary key
				$primary = array_column(array_column($this->getColumns($row['table']), 'vendor'), 'name', 'pk');
				$row['to'] = $primary[$row['seq'] + 1] ?? null;
			}

			$id = $row['id'];
			$keys[$id]['name'] = $id;
			$keys[$id]['local'][] = $row['from'];
			$keys[$id]['table'] = $row['table'];
			$keys[$id]['foreign'][] = $row['to'];
			if ($keys[$id]['foreign'][0] == null) { // intentionally ==, matches null and empty string
				$keys[$id]['foreign'] = [];
			}
		}

		return array_values($keys);
	}


	public function convertToPhp(mixed $value, array $meta, TypeConverter $converter): mixed
	{
		return $converter->convertDateTime && in_array($meta['nativeType'], ['DATE', 'DATETIME'], true)
			? (is_int($value) ? (new DateTime)->setTimestamp($value) : $converter->toDateTime($value))
			: $converter->convertToPhp($value, $meta);
	}
}
