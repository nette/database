<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database;

use Nette;
use function array_key_exists, count, in_array, is_array, is_bool, is_float, is_int, is_resource, is_scalar, is_string;


/**
 * Processes SQL queries with parameter substitution.
 * Supports named parameters, array expansions and other SQL preprocessing features.
 */
class SqlPreprocessor
{
	private const
		ModeAnd = 'and',       // (key [operator] value) AND ...
		ModeOr = 'or',         // (key [operator] value) OR ...
		ModeSet = 'set',       // key=value, key=value, ...
		ModeValues = 'values', // (key, key, ...) VALUES (value, value, ...)
		ModeOrder = 'order',   // key, key DESC, ...
		ModeList = 'list',     // value, value, ...  |  (tuple), (tuple), ...
		ModeName = 'name';     // `name`

	private const CommandToMode = [
		'INSERT' => self::ModeValues,
		'REPLACE' => self::ModeValues,
		'KEY UPDATE' => self::ModeSet,
		'SET' => self::ModeSet,
		'WHERE' => self::ModeAnd,
		'HAVING' => self::ModeAnd,
		'AND' => self::ModeAnd,
		'OR' => self::ModeAnd,
		',' => self::ModeSet,
		'ORDER BY' => self::ModeOrder,
		'GROUP BY' => self::ModeOrder,
	];

	private const ParametricCommands = [
		'SELECT' => 1,
		'INSERT' => 1,
		'UPDATE' => 1,
		'DELETE' => 1,
		'REPLACE' => 1,
		'EXPLAIN' => 1,
		'WITH' => 1,
	];

	private readonly Drivers\Connection $connection;
	private readonly Drivers\Engine $engine;

	/** @var list<mixed> */
	private array $params;

	/** @var list<mixed> */
	private array $remaining;
	private int $counter;
	private bool $useParams;

	/** values|set|and|or|order|list|name; only for the placeholder right after the command */
	private ?string $arrayMode;
	private bool $afterBetween;


	public function __construct(Connection $connection)
	{
		$this->connection = $connection->getConnection();
		$this->engine = $connection->getDatabaseEngine();
	}


	/**
	 * Processes SQL query with parameter substitution.
	 * @param  list<mixed>  $params
	 * @param  bool  $useParams  when true, scalar values are kept as bound parameters instead of being inlined
	 * @return array{string, list<mixed>}
	 */
	public function process(array $params, bool $useParams = false): array
	{
		$this->params = $params;
		$this->counter = 0;
		$prev = -1;
		$this->remaining = [];
		$this->arrayMode = null;
		$this->afterBetween = false;
		$this->useParams = $useParams;
		$res = [];

		while ($this->counter < count($params)) {
			$param = $params[$this->counter++];

			if (($this->counter === 2 && count($params) === 2) || !is_scalar($param)) {
				$res[] = $this->formatParameter($param);

			} elseif (is_string($param) && $this->counter > $prev + 1) {
				$prev = $this->counter;
				$this->arrayMode = null;
				$res[] = Nette\Utils\Strings::replace(
					$param,
					<<<'X'
						~
							'[^']*+'
							|"[^"]*+"
							|`[^`]*+`
							|-?\?[a-z]*
							|^(?:\s|/\*.*?\*/|--[^\n]*+)*+\K(?:\(?\s*SELECT|INSERT|UPDATE|DELETE|REPLACE|EXPLAIN|WITH)\b
							|\b(?:SET|WHERE|HAVING|AND|OR|ORDER\ BY|GROUP\ BY|KEY\ UPDATE)(?=\s*$|\s*\?(?!\s*(?:[-=<>!+*/%|&^]|(?:IS|NOT|IN|LIKE|BETWEEN)\b)))
							|\bBETWEEN\b|\bAND\s
							|,(?=\s*$)
							|\bIN\s+(?:\?|\(\?\))
							|/\*.*?\*/
							|--[^\n]*
						~Dsix
						X,
					$this->parsePart(...),
				);
			} else {
				throw new Nette\InvalidArgumentException('There are more parameters than placeholders.');
			}
		}

		return [implode(' ', $res), $this->remaining];
	}


	/**
	 * Processes a regex match from the SQL scan: skips string literals and comments,
	 * detects SQL command keywords to set array mode, and replaces ? placeholders.
	 * @param  string[]  $match
	 */
	private function parsePart(array $match): string
	{
		$match = $match[0];
		if (str_starts_with($match, '-?')) { // the space prevents a negative number from starting a comment
			return '- ' . $this->parsePart([substr($match, 1)]);

		} elseif (in_array($match[0], ["'", '"', '`', '/', '-'], true)) { // string, identifier or comment
			return $match;

		} elseif (!str_contains($match, '?')) { // command
			$command = ltrim(strtoupper($match), "\t\n\r (");
			$this->arrayMode = $this->afterBetween ? null : self::CommandToMode[$command] ?? null;
			$this->afterBetween = $command === 'BETWEEN'; // its AND does not join conditions
			$this->useParams = isset(self::ParametricCommands[$command]) || $this->useParams;
			return $match;

		} elseif ($this->counter >= count($this->params)) {
			throw new Nette\InvalidArgumentException('There are more placeholders than passed parameters.');
		}

		$param = $this->params[$this->counter++];
		if ($match[0] === '?') { // ?[mode]
			return $this->formatParameter($param, substr($match, 1) ?: null);
		} else { // IN (?)
			return 'IN (' . (is_array($param) ? $this->formatList($param) : $this->formatValue($param)) . ')';
		}
	}


	/**
	 * Formats a value for use in SQL at a ? placeholder.
	 * For arrays, the mode is taken from $mode or from the SQL keyword right before the placeholder. An array anywhere
	 * else may have come from a request in place of a string and its keys would become part of the SQL.
	 */
	private function formatParameter(mixed $value, ?string $mode = null): string
	{
		if ($value instanceof \Traversable && !$value instanceof \Stringable) {
			$value = iterator_to_array($value);
		}

		$arrayMode = $this->arrayMode;
		if ($mode !== self::ModeName || $arrayMode !== self::ModeValues) { // INSERT INTO ?name ?
			$this->arrayMode = null;
		}

		if ($mode === null && is_array($value)) {
			$mode = $arrayMode ?? self::ModeSet; // the default is for lists of values
			if (!$arrayMode && array_filter(array_keys($value), is_string(...))) {
				throw new Nette\InvalidArgumentException('Array with string keys is expected only right after a keyword such as WHERE, AND or SET, use ?and, ?set or other mode if it is intended here.');
			}
		}

		$check = fn($value, $type) => "is_$type"($value)
			? $value
			: throw new Nette\InvalidArgumentException("Placeholder ?$mode expects $type, " . get_debug_type($value) . ' given.');

		return match ($mode) {
			null => $this->formatValue($value),
			self::ModeValues => array_key_exists(0, $check($value, 'iterable'))
				? $this->formatMultiInsert($value)
				: $this->formatInsert($value),
			self::ModeSet => $this->formatSet($check($value, 'iterable')),
			self::ModeList => $this->formatList($check($value, 'iterable')),
			self::ModeAnd, self::ModeOr => $this->formatWhere($check($value, 'iterable'), $mode),
			self::ModeOrder => $this->formatOrderBy($check($value, 'iterable')),
			self::ModeName => $this->delimit($check($value, 'string')),
			default => throw new Nette\InvalidArgumentException("Unknown placeholder ?$mode."),
		};
	}


	/**
	 * Formats a single value for use in SQL query.
	 */
	private function formatValue(mixed $value): string
	{
		if ($this->useParams && (is_scalar($value) || is_resource($value))) {
			$this->remaining[] = $value;
			return '?';
		}

		return match (true) {
			is_int($value) => (string) $value,
			is_bool($value) => (string) (int) $value,
			is_float($value) => Helpers::formatFloat($value),
			is_resource($value) => $this->connection->quote(stream_get_contents($value)),
			is_string($value) => $this->connection->quote($value),
			$value === null => 'NULL',
			$value instanceof SqlLiteral => $this->formatLiteral($value),
			$value instanceof Table\ActiveRow => $this->formatValue($value->getPrimary()),
			$value instanceof \DateTimeInterface => $this->engine->formatDateTime($value),
			$value instanceof \DateInterval => $this->engine->formatDateInterval($value),
			$value instanceof \BackedEnum => $this->formatValue($value->value),
			$value instanceof \Stringable => $this->formatValue((string) $value),
			default => throw new Nette\InvalidArgumentException('Unexpected type of parameter: ' . get_debug_type($value)),
		};
	}


	/**
	 * Output: value, value, ... | (tuple), (tuple), ...
	 * @param  mixed[]  $values
	 */
	private function formatList(array $values): string
	{
		$res = [];
		foreach ($values as $v) {
			$res[] = match (true) {
				is_array($v) => '(' . $this->formatList($v) . ')',
				is_int($v) => (string) $v,
				default => $this->formatValue($v),
			};
		}

		return implode(', ', $res);
	}


	/**
	 * Output format: (key, key, ...) VALUES (value, value, ...)
	 * @param  array<string, mixed>  $items
	 */
	private function formatInsert(array $items): string
	{
		if (!$items) {
			return $this->engine->isSupported(Drivers\Engine::SupportDefaultValues)
				? 'DEFAULT VALUES'
				: '() VALUES ()';
		}

		$cols = $vals = [];
		foreach ($items as $k => $v) {
			$cols[] = $this->delimit($k);
			$vals[] = $this->formatValue($v);
		}

		return '(' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
	}


	/**
	 * Output format: (key, key, ...) VALUES (value, value, ...), (value, value, ...), ...
	 * @param  list<array<string, mixed>|Row>  $groups
	 */
	private function formatMultiInsert(array $groups): string
	{
		if (!is_array($groups[0]) && !$groups[0] instanceof Row) {
			throw new Nette\InvalidArgumentException("Automatically detected multi-insert, but values aren't array. Use an explicit ?mode placeholder if needed.");
		}

		$cols = array_keys(iterator_to_array($groups[0]));
		$vals = [];
		foreach ($groups as $i => $group) {
			$group = is_array($group) ? $group : iterator_to_array($group);
			$rowVals = [];
			foreach ($cols as $k) {
				if (!array_key_exists($k, $group)) { // the column would be silently filled with NULL
					trigger_error("Missing value for column '$k' in multi-insert row #$i.", E_USER_WARNING);
				}

				$rowVals[] = $this->formatValue($group[$k] ?? null);
			}

			if ($extra = array_diff_key($group, array_flip($cols))) { // the column is taken from the first row only
				trigger_error("Unexpected column '" . array_key_first($extra) . "' in multi-insert row #$i.", E_USER_WARNING);
			}

			$vals[] = implode(', ', $rowVals);
		}

		$useSelect = $this->engine->isSupported(Drivers\Engine::SupportMultiInsertAsSelect);
		return '(' . implode(', ', array_map($this->delimit(...), $cols))
			. ($useSelect ? ') SELECT ' : ') VALUES (')
			. implode($useSelect ? ' UNION ALL SELECT ' : '), (', $vals)
			. ($useSelect ? '' : ')');
	}


	/**
	 * Output format: key=value, key=value, ...
	 * @param  mixed[]  $items
	 */
	private function formatSet(array $items): string
	{
		$res = [];
		foreach ($items as $k => $v) {
			if (is_int($k)) { // value, value, ...
				$res[] = $this->formatValue($v);
			} elseif (preg_match('~[-+*/%&|^]=$~D', $k)) { // key+=value, key-=value, ...
				$col = $this->delimit(substr($k, 0, -2));
				$res[] = $col . '=' . $col . ' ' . substr($k, -2, 1) . ' ' . $this->formatValue($v);
			} else { // key=value, key=value, ...
				$res[] = $this->delimit($k) . '=' . $this->formatValue($v);
			}
		}

		return implode(', ', $res);
	}


	/**
	 * Output format: (key [operator] value) AND/OR ...
	 * @param  mixed[]  $items
	 */
	private function formatWhere(array $items, string $mode): string
	{
		if (!$items && $mode === self::ModeOr) { // it would be met by all rows
			throw new Nette\InvalidArgumentException('Placeholder ?or expects at least one condition, empty array given.');
		}

		$default = '1=1';
		$res = [];
		$begin = count($this->remaining);
		foreach ($items as $k => $v) {
			if (is_int($k)) {
				$res[] = $this->formatValue($v);
				continue;
			}

			[$k, $operator] = explode(' ', $k, 2) + [1 => ''];
			$k = $this->delimit($k);
			if (is_array($v)) {
				$kind = ['' => true, 'IN' => true, 'NOT' => false, 'NOT IN' => false][$operator] ?? null;
				if ($v || $kind === null) {
					$res[] = $k
						. ' '
						. ($kind === null ? $operator : ($kind ? 'IN' : 'NOT IN'))
						. ' ('
						. $this->formatList(array_values($v))
						. ')';

				} else {
					$default = $kind ? '1=0' : '1=1';
					if ($kind === ($mode === self::ModeAnd)) {
						$this->remaining = array_slice($this->remaining, 0, $begin); // drops params of discarded conditions
						return "($default)";
					}
				}

			} else {
				$v = $this->formatValue($v);
				$operator = ['' => ['=', 'IS'], 'NOT' => ['!=', 'IS NOT']][$operator][$v === 'NULL'] ?? $operator;
				$res[] = $k . ' ' . $operator . ' ' . $v;
			}
		}

		return count($res) > 1
			? '((' . implode(') ' . strtoupper($mode) . ' (', $res) . '))'
			: '(' . ($res[0] ?? $default) . ')';
	}


	/**
	 * Output format: key, key DESC, ...
	 * @param  array<string, int>  $items  column => direction (positive = ASC, negative = DESC)
	 */
	private function formatOrderBy(array $items): string
	{
		$res = [];
		foreach ($items as $k => $v) {
			$res[] = $this->delimit($k) . ($v > 0 ? '' : ' DESC');
		}

		return implode(', ', $res);
	}


	/**
	 * Incorporates literal into SQL query.
	 */
	private function formatLiteral(SqlLiteral $value): string
	{
		[$res, $params] = (clone $this)->process([$value->getSql(), ...array_values($value->getParameters())], $this->useParams);
		$this->remaining = [...$this->remaining, ...$params];
		return $res;
	}


	/**
	 * Escapes and delimits identifier for use in SQL query.
	 */
	private function delimit(string $name): string
	{
		return implode('.', array_map($this->engine->delimite(...), explode('.', $name)));
	}
}
