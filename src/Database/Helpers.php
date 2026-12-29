<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database;

use Nette;
use Nette\Bridges\DatabaseTracy\ConnectionPanel;
use Tracy;
use function count, is_array, is_bool, is_int, is_resource, is_string, strlen;


/**
 * Database utility functions.
 */
class Helpers
{
	use Nette\StaticClass;

	/** maximum SQL length */
	public static int $maxLength = 100;

	/** @var array<string, string> */
	public static array $typePatterns = [
		'^_' => IStructure::FIELD_TEXT, // PostgreSQL arrays
		'((TINY|SMALL|SHORT|MEDIUM|BIG|LONG)(INT)?|INT(EGER|\d+)?)( UNSIGNED| IDENTITY)?|(SMALL|BIG|)SERIAL\d*|COUNTER|YEAR|BYTE|LONGLONG|UNSIGNED BIG INT' => IStructure::FIELD_INTEGER,
		'(NEW)?DEC(IMAL)?(\(.*)?|NUMERIC(\(\) IDENTITY)?|(SMALL)?MONEY|CURRENCY|NUMBER' => IStructure::FIELD_DECIMAL,
		'(REAL|DOUBLE( PRECISION)?|FLOAT\d*)( UNSIGNED)?' => IStructure::FIELD_FLOAT,
		'BOOL(EAN)?' => IStructure::FIELD_BOOL,
		'TIME' => IStructure::FIELD_TIME,
		'DATE' => IStructure::FIELD_DATE,
		'(SMALL)?DATETIME(OFFSET)?\d*|TIME(STAMP.*)?' => IStructure::FIELD_DATETIME,
		'BYTEA|(TINY|MEDIUM|LONG|)BLOB|(LONG )?(VAR)?BINARY|IMAGE' => IStructure::FIELD_BINARY,
	];


	/**
	 * Displays result set as HTML table.
	 */
	public static function dumpResult(ResultSet $result): void
	{
		echo "\n<table class=\"dump\">\n<caption>" . htmlspecialchars($result->getQueryString(), ENT_IGNORE, 'UTF-8') . "</caption>\n";
		if (!$result->getColumnCount()) {
			echo "\t<tr>\n\t\t<th>Affected rows:</th>\n\t\t<td>", $result->getRowCount(), "</td>\n\t</tr>\n</table>\n";
			return;
		}

		$i = 0;
		foreach ($result as $row) {
			if ($i === 0) {
				echo "<thead>\n\t<tr>\n\t\t<th>#row</th>\n";
				foreach ($row as $col => $foo) {
					echo "\t\t<th>" . htmlspecialchars($col, ENT_NOQUOTES, 'UTF-8') . "</th>\n";
				}

				echo "\t</tr>\n</thead>\n<tbody>\n";
			}

			echo "\t<tr>\n\t\t<th>", $i, "</th>\n";
			foreach ($row as $col) {
				if (is_bool($col)) {
					$s = $col ? 'TRUE' : 'FALSE';
				} elseif ($col === null) {
					$s = 'NULL';
				} else {
					$s = (string) $col;
				}

				echo "\t\t<td>", htmlspecialchars($s, ENT_NOQUOTES, 'UTF-8'), "</td>\n";
			}

			echo "\t</tr>\n";
			$i++;
		}

		if ($i === 0) {
			echo "\t<tr>\n\t\t<td><em>empty result set</em></td>\n\t</tr>\n</table>\n";
		} else {
			echo "</tbody>\n</table>\n";
		}
	}


	/**
	 * Returns syntax-highlighted SQL query as an HTML string.
	 * @param ?array<mixed> $params
	 */
	public static function dumpSql(string $sql, ?array $params = null, ?Connection $connection = null): string
	{
		$keywords1 = 'SELECT|(?:ON\s+DUPLICATE\s+KEY)?UPDATE|INSERT(?:\s+INTO)?|REPLACE(?:\s+INTO)?|DELETE|CALL|UNION|FROM|WHERE|HAVING|GROUP\s+BY|ORDER\s+BY|LIMIT|OFFSET|SET|VALUES|LEFT\s+JOIN|INNER\s+JOIN|TRUNCATE';
		$keywords2 = 'ALL|DISTINCT|DISTINCTROW|IGNORE|AS|USING|ON|AND|OR|IN|IS|NOT|NULL|[RI]?LIKE|REGEXP|TRUE|FALSE';

		// insert new lines
		$sql = " $sql ";
		$sql = preg_replace("#(?<=[\\s,(])($keywords1)(?=[\\s,)])#i", "\n\$1", $sql);

		// reduce spaces
		$sql = preg_replace('#[ \t]{2,}#', ' ', $sql);

		$sql = wordwrap($sql, 100);
		$sql = preg_replace('#[ \t]*\r?\n[ \t\r\n]*\n#', "\n", $sql);

		// syntax highlight
		$sql = htmlspecialchars($sql, ENT_IGNORE, 'UTF-8');
		$sql = preg_replace_callback(
			"#(/\\*(?:[^*]++|\\*+(?!/))*+(?:\\*/|\\z))|(?<=[\\s,(])($keywords1)(?=[\\s,)])|(?<=[\\s,(=])($keywords2)(?=[\\s,)=])#is",
			function (array $matches) {
				if (!empty($matches[1])) { // comment
					return '<em style="color:gray">' . $matches[1] . '</em>';

				} elseif (!empty($matches[2])) { // most important keywords
					return '<strong style="color:blue">' . $matches[2] . '</strong>';

				} elseif (!empty($matches[3])) { // other keywords
					return '<strong style="color:green">' . $matches[3] . '</strong>';
				}
			},
			$sql,
		);

		// parameters
		$sql = preg_replace_callback('#\?#', function () use ($params, $connection): string {
			static $i = 0;
			if (!isset($params[$i])) {
				return '?';
			}

			$param = $params[$i++];
			if (
				is_string($param)
				&& (
					preg_match('#[^\x09\x0A\x0D\x20-\x7E\xA0-\x{10FFFF}]#u', $param)
					|| preg_last_error()
				)
			) {
				return '<i title="Length ' . strlen($param) . ' bytes">&lt;binary&gt;</i>';

			} elseif (is_string($param)) {
				$length = Nette\Utils\Strings::length($param);
				$truncated = Nette\Utils\Strings::truncate($param, self::$maxLength);
				$text = htmlspecialchars($connection ? $connection->quote($truncated) : '\'' . $truncated . '\'', ENT_NOQUOTES, 'UTF-8');
				return '<span title="Length ' . $length . ' characters">' . $text . '</span>';

			} elseif (is_resource($param)) {
				$type = get_resource_type($param);
				if ($type === 'stream') {
					$info = stream_get_meta_data($param);
				}

				return '<i' . (isset($info['uri']) ? ' title="' . htmlspecialchars($info['uri'], ENT_QUOTES, 'UTF-8') . '"' : null)
					. '>&lt;' . htmlspecialchars($type, ENT_NOQUOTES, 'UTF-8') . ' resource&gt;</i> ';

			} elseif (is_bool($param)) {
				return (string) (int) $param;

			} else {
				return htmlspecialchars((string) $param, ENT_NOQUOTES, 'UTF-8');
			}
		}, $sql);

		return '<pre class="dump">' . trim($sql) . "</pre>\n";
	}


	/**
	 * Detects column types from a PDO statement using column metadata.
	 * @return array<string, string>  column name => IStructure::FIELD_* type
	 */
	public static function detectTypes(\PDOStatement $statement): array
	{
		$types = [];
		$count = $statement->columnCount(); // driver must be meta-aware, see PHP bugs #53782, #54695
		for ($col = 0; $col < $count; $col++) {
			$meta = $statement->getColumnMeta($col);
			if (isset($meta['native_type'])) {
				$types[$meta['name']] = self::detectType($meta['native_type']);
			}
		}

		return $types;
	}


	/**
	 * Formats a float as a string without losing precision. INF and NAN are passed through,
	 * it is up to the engine whether it accepts them.
	 * @internal
	 */
	public static function formatFloat(float $value): string
	{
		$res = (string) $value; // locale-independent, but honours the precision ini and may round the value
		return is_finite($value) && (float) $res !== $value
			? str_replace(',', '.', sprintf('%.17G', $value)) // 17 digits always survive the round-trip, but %G is locale-aware
			: $res;
	}


	/**
	 * Maps a native column type string to an IStructure::FIELD_* constant.
	 * @internal
	 */
	public static function detectType(string $type): string
	{
		static $cache;
		if (!isset($cache[$type])) {
			$cache[$type] = 'string';
			foreach (self::$typePatterns as $s => $val) {
				if (preg_match("#^($s)$#i", $type)) {
					return $cache[$type] = $val;
				}
			}
		}

		return $cache[$type];
	}


	/**
	 * Converts raw column values to PHP types based on column type metadata.
	 * @internal
	 * @param  array<mixed>  $row
	 * @param  class-string<\DateTime|\DateTimeImmutable>  $dateTimeClass
	 * @return array<mixed>
	 */
	public static function normalizeRow(
		array $row,
		ResultSet $resultSet,
		string $dateTimeClass = Nette\Utils\DateTime::class,
	): array
	{
		foreach ($resultSet->getColumnTypes() as $key => $type) {
			$value = $row[$key];
			if ($value === null || $value === false || $type === IStructure::FIELD_TEXT) {
				// do nothing
			} elseif ($type === IStructure::FIELD_INTEGER) {
				$row[$key] = is_numeric($value) && is_int($tmp = $value * 1) ? $tmp : $value; // SQLite may store a text there

			} elseif ($type === IStructure::FIELD_FLOAT || $type === IStructure::FIELD_DECIMAL) {
				$row[$key] = (float) $value;

			} elseif ($type === IStructure::FIELD_BOOL) {
				$row[$key] = $value && $value !== 'f' && $value !== 'F';

			} elseif ($type === IStructure::FIELD_DATETIME || $type === IStructure::FIELD_DATE) {
				$row[$key] = match (true) {
					str_starts_with($value, '0000-00') => null,
					// infinity, a relative or zero part of a date, year above 9999 or BC would fail or become a different date
					(bool) preg_match('#^(?:\D*$|\+|\d{4}-(?:00|\d\d-00)|\d{5,}-)|\sBC$#Di', $value) => $value,
					default => new $dateTimeClass($value),
				};

			} elseif ($type === IStructure::FIELD_TIME) {
				$row[$key] = new $dateTimeClass($value)->setDate(1, 1, 1);

			} elseif ($type === IStructure::FIELD_TIME_INTERVAL) {
				preg_match('#^(-?)(\d+)\D(\d+)\D(\d+)(\.\d+)?$#D', $value, $m);
				$row[$key] = new \DateInterval("PT$m[2]H$m[3]M$m[4]S");
				$row[$key]->f = isset($m[5]) ? (float) $m[5] : 0.0;
				$row[$key]->invert = (int) (bool) $m[1];

			} elseif ($type === IStructure::FIELD_UNIX_TIMESTAMP) {
				$row[$key] = (new $dateTimeClass)->setTimestamp($value);
			}
		}

		return $row;
	}


	/**
	 * Imports SQL dump from file.
	 * @param  ?(callable(int, ?float): void)  $onProgress  Called after each query
	 * @return int  Number of executed commands
	 * @throws Nette\FileNotFoundException
	 */
	public static function loadFromFile(Connection $connection, string $file, ?callable $onProgress = null): int
	{
		@set_time_limit(0); // @ function may be disabled

		$handle = @fopen($file, 'r'); // @ is escalated to exception
		if (!$handle) {
			throw new Nette\FileNotFoundException("Cannot open file '$file'.");
		}

		$stat = fstat($handle);
		$count = $size = 0;
		$delimiter = ';';
		$sql = '';
		$pdo = $connection->getPdo(); // native query without logging
		while (($s = fgets($handle)) !== false) {
			$size += strlen($s);
			if (
				!strncasecmp($s, 'DELIMITER ', 10)
				&& preg_match('~(?:\s++|(?:--|\#)[^\n]*+|/\*.*?\*/)*+\z~As', $sql) // only comments precede it, so it is not inside a string
			) {
				$delimiter = trim(substr($s, 10));

			} elseif (str_ends_with($ts = rtrim($s), $delimiter)) {
				$sql .= substr($ts, 0, -strlen($delimiter));
				$pdo->exec($sql);
				$sql = '';
				$count++;
				if ($onProgress) {
					$onProgress($count, empty($stat['size']) ? null : $size * 100 / $stat['size']);
				}
			} else {
				$sql .= $s;
			}
		}

		if (rtrim($sql) !== '') {
			$pdo->exec($sql);
			$count++;
			if ($onProgress) {
				$onProgress($count, empty($stat['size']) ? null : 100);
			}
		}

		fclose($handle);
		return $count;
	}


	#[\Deprecated('use Nette\Bridges\DatabaseTracy\ConnectionPanel::initialize()', since: '3.1.2')]
	public static function createDebugPanel(
		Connection $connection,
		bool $explain,
		string $name,
		Tracy\Bar $bar,
		Tracy\BlueScreen $blueScreen,
	): ?ConnectionPanel
	{
		return ConnectionPanel::initialize($connection, true, $name, $explain, $bar, $blueScreen);
	}


	#[\Deprecated('use Nette\Bridges\DatabaseTracy\ConnectionPanel::initialize()', since: '3.1.5')]
	public static function initializeTracy(
		Connection $connection,
		bool $addBarPanel = false,
		string $name = '',
		bool $explain = true,
		?Tracy\Bar $bar = null,
		?Tracy\BlueScreen $blueScreen = null,
	): ?ConnectionPanel
	{
		return ConnectionPanel::initialize($connection, $addBarPanel, $name, $explain, $bar, $blueScreen);
	}


	/**
	 * Transforms rows into an associative array using the specified key and value columns.
	 * @template TRow of Row|Table\ActiveRow|array<string, mixed>
	 * @param  array<TRow>  $rows
	 * @param  string|int|(\Closure(TRow): array{0: mixed, 1?: mixed})|null  $key
	 * @return array<mixed, mixed>
	 */
	public static function toPairs(array $rows, string|int|\Closure|null $key, string|int|null $value): array
	{
		if ($key === null && $value === null) {
			if (!$rows) {
				return [];
			}
			$keys = array_keys((array) reset($rows));
			if ($keys === []) {
				throw new \LogicException('Result set does not contain any column.');
			}
			if (count($keys) === 1) {
				[$value] = $keys;
			} else {
				[$key, $value] = $keys;
			}
		}

		$return = [];
		if ($key === null) {
			foreach ($rows as $row) {
				$return[] = $row[$value];
			}
		} elseif ($key instanceof \Closure) {
			foreach ($rows as $row) {
				$tuple = $key($row);
				if (count($tuple) === 1) {
					$return[] = $tuple[0];
				} else {
					$return[$tuple[0]] = $tuple[1];
				}
			}
		} else {
			foreach ($rows as $row) {
				$return[(string) $row[$key]] = $value === null ? $row : $row[$value];
			}
		}

		return $return;
	}


	/**
	 * Returns a human-readable string listing duplicate column names in the result set.
	 */
	public static function findDuplicates(\PDOStatement $statement): string
	{
		$cols = [];
		for ($i = 0; $i < $statement->columnCount(); $i++) {
			$meta = $statement->getColumnMeta($i);
			if ($meta === false) {
				continue;
			}

			$cols[$meta['name']][] = $meta['table'] ?? '';
		}

		$duplicates = [];
		foreach ($cols as $name => $tables) {
			if (count($tables) > 1) {
				$tables = array_filter(array_unique($tables));
				$duplicates[] = "'$name'" . ($tables ? ' (from ' . implode(', ', $tables) . ')' : '');
			}
		}

		return implode(', ', $duplicates);
	}


	/**
	 * Materializes rows for insertion. A Traversable is drained by position, so that rows yielded
	 * under colliding keys (`yield from`) survive, while a single associative row stays inspectable.
	 * @param  iterable<mixed>  $data
	 * @return array<mixed>
	 * @internal
	 */
	public static function materializeRows(iterable $data): array
	{
		if (is_array($data)) {
			return $data;
		}

		$keys = $values = [];
		foreach ($data as $key => $value) {
			$keys[] = $key;
			$values[] = $value;
		}

		return $keys === array_filter($keys, 'is_int')
			? $values
			: array_combine($keys, $values);
	}


	/**
	 * Checks whether the data is a list of rows rather than a single row. Integer keys are never
	 * column names, so any all-integer keys mean a list, even with gaps left by e.g. array_filter().
	 * @param  array<mixed>  $data
	 * @internal
	 */
	public static function isRowList(array $data): bool
	{
		$keys = array_keys($data);
		return $keys !== [] && $keys === array_filter($keys, 'is_int');
	}


	/**
	 * Translates array keys from PHP property names to database column names via EntityMapping.
	 * Preserves integer keys and compound assignment operator suffixes (e.g. `firstName+=`).
	 * @param  array<int|string, mixed>  $data
	 * @return array<int|string, mixed>
	 * @internal
	 */
	public static function translateColumns(array $data, EntityMapping $mapping): array
	{
		$result = [];
		foreach ($data as $key => $value) {
			if (is_int($key)) {
				$result[$key] = $value;
			} elseif (preg_match('#^(.*)([-+*/%&|^]=)$#D', $key, $m)) {
				$result[$mapping->getColumnName($m[1]) . $m[2]] = $value;
			} else {
				$result[$mapping->getColumnName($key)] = $value;
			}
		}
		return $result;
	}


	/**
	 * Parses a SQL column type string into its components.
	 * @return array{type: ?string, size: ?int, scale: ?int, parameters: ?string}
	 */
	public static function parseColumnType(string $type): array
	{
		preg_match('/^([^(]+)(?:\((?:(\d+)(?:,\s*(\d+))?|([^)]+))\))?/', $type, $m, PREG_UNMATCHED_AS_NULL);
		return [
			'type' => $m[1] ?? null,
			'size' => isset($m[2]) ? (int) $m[2] : null,
			'scale' => isset($m[3]) ? (int) $m[3] : null,
			'parameters' => $m[4] ?? null,
		];
	}
}
