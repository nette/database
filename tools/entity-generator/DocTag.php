<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Tools;

use function count;


/**
 * Tag of a doc comment including its continuation on the next lines, or a line of text outside the tags.
 */
final class DocTag
{
	private const Grammar = <<<'X'
		(?(DEFINE)
			(?<string> ' (?: [^'\\]++ | \\. )*+ ' | " (?: [^"\\]++ | \\. )*+ " )
			(?<nested> [(<{[] (?: [^'"()<>{}[\]]++ | (?&string) | (?&nested) )*+ [)>}\]] )
			(?<single> (?: [^\s$'"()<>{}[\]|&]++ | (?&string) | (?&nested) )++ )
			(?<gap> \s*+ (?: \*\s++ )?+ )
		)
		X;

	/** name of the annotated property, null in any other tag */
	public readonly ?string $name;

	/** type of the annotated property as written, empty when it is missing */
	public private(set) string $type = '';
	private string $before;
	private string $after = '';


	public function __construct(
		/** line break, indentation and asterisk before the text */
		public string $start,
		string $text,
	) {
		$isProperty = preg_match('~' . self::Grammar . '^
			(?<before> @property (?: -read )?+ (?= [\s$] ) (?&gap) )
			(?<type> (?: (?&single) (?: (?&gap) [|&] (?&gap) (?&single) )*+ )?+ )
			(?<after> (?&gap) \$ (?<name> [a-zA-Z_\x7f-\xff][\w\x7f-\xff]*+ ) .*+ )
			$~Dsx', $text, $m);
		if ($isProperty) {
			['before' => $this->before, 'type' => $this->type, 'after' => $this->after] = $m;
		} else {
			$this->before = $text;
		}

		$this->name = $m['name'] ?? null;
	}


	/**
	 * Returns the type without null, or null when it consists of more types.
	 */
	public function getSingleType(): ?string
	{
		$types = array_filter($this->splitUnion(), fn(string $type) => !self::isNull($type));
		return count($types) > 1
			? null
			: trim(implode('', $types));
	}


	/**
	 * Replaces the type returned by getSingleType(), null remains as it is written.
	 */
	public function setSingleType(string $type): void
	{
		if ($this->type === '') {
			$this->type = $type;
			$this->after = ' ' . $this->after;
			return;
		}

		$types = array_map(
			fn(string $old) => self::isNull($old) ? $old : str_replace(trim($old), $type, $old), // keeps the white space
			$this->splitUnion(),
		);
		$this->type = (str_starts_with($this->type, '?') ? '?' : '') . implode('|', $types);
	}


	/**
	 * Adds null to the type or removes it.
	 */
	public function setNullable(bool $nullable): void
	{
		$types = $this->splitUnion();
		$notNull = array_filter($types, fn(string $type) => !self::isNull($type));
		if ($nullable === (str_starts_with($this->type, '?') || count($notNull) < count($types))) {
			return;
		}

		$this->type = match (true) {
			!$nullable => trim(implode('|', $notNull)),
			count($types) > 1 => $this->type . '|null',
			(bool) preg_match('~^[^(<]*&~', $this->type) => "($this->type)|null", // intersection
			default => '?' . $this->type,
		};
	}


	/** @return list<string> */
	private function splitUnion(): array
	{
		preg_match_all('~' . self::Grammar . '(?: [^\'"()<>{}[\]|]++ | (?&string) | (?&nested) )++~sx', ltrim($this->type, '?'), $m);
		return $m[0];
	}


	private static function isNull(string $type): bool
	{
		return strtolower(trim($type, " \t\r\n*")) === 'null';
	}


	public function __toString(): string
	{
		return $this->start . $this->before . $this->type . $this->after;
	}
}
