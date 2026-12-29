<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Tools;

use Nette\Database\Table\ActiveRow;
use Nette\Utils\{DateTime, FileSystem, Helpers, Reflection, Validators};
use function in_array, strlen;


/**
 * Source code of a row class. Only the properties annotated in its doc comment can be changed,
 * the rest of the file stays byte for byte.
 */
final class EntityClass
{
	/** types written by the generator for columns; any other one was chosen by a person */
	private const ColumnTypes = [
		'int', 'float', 'string', 'bool', 'resource', 'mixed',
		\DateTimeImmutable::class, DateTime::class, \DateInterval::class,
	];

	/** @var array<string, string>  property => type */
	public private(set) array $added = [];

	/** @var array<string, string>  property => type */
	public private(set) array $removed = [];

	/** @var array<string, array{string, string}>  property => [old type, new type] */
	public private(set) array $changed = [];
	private readonly DocComment $comment;

	/** position of the doc comment in the code and its original text, empty when the class has none */
	private readonly int $position;
	private readonly string $original;

	/** line break and indentation of the class */
	private readonly string $newLine;


	private function __construct(
		public readonly string $file,
		public readonly bool $new,
		private readonly string $code,
		private readonly string $namespace,
		string $name,
		/** @var array<string, string>  alias => class or namespace */
		private readonly array $imports,
	) {
		[$this->position, $this->original] = self::findDocComment($code, $name);
		$before = substr($code, 0, $this->position);
		$line = substr($before, (int) strrpos("\n" . $before, "\n"));
		$this->newLine = (preg_match('~\r?\n~', $this->original . $code, $m) ? $m[0] : "\n")
			. substr($line, 0, strspn($line, " \t"));
		$this->comment = new DocComment($this->original ?: '/** */', "$this->newLine * ");
	}


	/**
	 * Opens an existing class.
	 * @param  class-string  $class
	 * @param  array<string, string>  $codes  content of files that differs from the one on the disk
	 */
	public static function open(string $class, array $codes = []): self
	{
		$reflection = new \ReflectionClass($class);
		$file = (string) $reflection->getFileName();
		return new self(
			$file,
			new: false,
			code: $codes[$file] ?? FileSystem::read($file),
			namespace: $reflection->getNamespaceName(),
			name: $reflection->getShortName(),
			imports: Reflection::getUseStatements($reflection),
		);
	}


	/**
	 * Creates a class without properties.
	 */
	public static function create(string $class, string $file): self
	{
		[$namespace, $name] = Helpers::splitClassName($class);
		return new self(
			$file,
			new: true,
			code: "<?php declare(strict_types=1);\n\n"
				. ($namespace === '' ? '' : "namespace $namespace;\n\n")
				. 'use ' . ActiveRow::class . ";\n\n\nfinal class $name extends ActiveRow\n{\n}\n",
			namespace: $namespace,
			name: $name,
			imports: ['ActiveRow' => ActiveRow::class],
		);
	}


	/**
	 * Finds the doc comment of the class, or the place for it before the attributes and modifiers.
	 * @return array{int, string}  position and text, empty when there is none
	 */
	private static function findDocComment(string $code, string $class): array
	{
		$tokens = array_values(array_filter(
			\PhpToken::tokenize($code, TOKEN_PARSE),
			fn(\PhpToken $token) => !$token->is([T_WHITESPACE, T_COMMENT]),
		));
		$i = 0;
		while (!$tokens[$i]->is(T_CLASS) || $tokens[$i + 1]->text !== $class) {
			$i++;
		}

		while ($tokens[$i - 1]->is([T_FINAL, T_ABSTRACT, T_READONLY, T_DOC_COMMENT, ']'])) {
			$token = $tokens[--$i];
			if ($token->is(T_DOC_COMMENT)) {
				return [$token->pos, $token->text];
			}

			$depth = $token->is(']') ? 1 : 0; // the end of attributes
			while ($depth > 0) {
				$depth += match ($tokens[--$i]->text) {
					']' => 1,
					'[', '#[' => -1,
					default => 0,
				};
			}
		}

		return [$tokens[$i]->pos, ''];
	}


	/** @return list<DocTag> */
	public function getProperties(): array
	{
		return $this->comment->getProperties();
	}


	/**
	 * Adds a property after the given one, otherwise before all of them.
	 */
	public function addProperty(Property $property, ?DocTag $after): DocTag
	{
		$type = ($property->nullable ? '?' : '') . $this->shortenType($property->type);
		$this->added[$property->name] = $type;
		return $this->comment->addProperty($type, $property->name, $after);
	}


	public function removeProperty(DocTag $tag): void
	{
		$this->removed[(string) $tag->name] = $tag->type;
		$this->comment->remove($tag);
	}


	/**
	 * Brings the type in line with the database. A type chosen by a person stays, only its nullability may change.
	 */
	public function updateProperty(DocTag $tag, Property $property): void
	{
		$old = $tag->type;
		if ($property->type === 'mixed' && $old !== '') { // the person knows more than the database
			return;
		}

		$type = $this->getOwnType($tag);
		if ($old === '' || ($type !== null && $type !== $property->type)) {
			$tag->setSingleType($this->shortenType($property->type));
		}

		$tag->setNullable($property->nullable);
		if ($tag->type !== $old) {
			$this->changed[(string) $tag->name] = [$old, $tag->type];
		}
	}


	/**
	 * Checks whether the property has a type the generator writes for columns.
	 */
	public function hasColumnType(DocTag $tag): bool
	{
		return in_array($this->getOwnType($tag), self::ColumnTypes, strict: true);
	}


	/**
	 * Returns the type with the full name of the class and without null, if it is one the generator writes.
	 */
	private function getOwnType(DocTag $tag): ?string
	{
		$type = $tag->getSingleType() ?? '';
		if (in_array(strtolower($type), self::ColumnTypes, strict: true)) {
			return strtolower($type);
		} elseif (!preg_match('~^[\w\x7f-\xff\\\]+$~D', $type)) {
			return null;
		}

		$class = $this->expandClass($type);
		return in_array($class, self::ColumnTypes, strict: true) || is_a($class, ActiveRow::class, allow_string: true)
			? $class
			: null;
	}


	/**
	 * Returns the full name of the class as PHP would understand it in the file.
	 */
	private function expandClass(string $name): string
	{
		if ($name[0] === '\\') {
			return substr($name, 1);
		}

		$parts = explode('\\', $name, 2);
		$parts[0] = $this->imports[$parts[0]] ?? ltrim("$this->namespace\\$parts[0]", '\\');
		return implode('\\', $parts);
	}


	/**
	 * Replaces the full name of the class with the shortest one that can be used in the file.
	 */
	private function shortenType(string $type): string
	{
		if (Validators::isBuiltinType($type) || $type === 'resource') {
			return $type;
		}

		[$namespace, $name] = Helpers::splitClassName($type);
		$names = $namespace === $this->namespace && !isset($this->imports[$name])
			? [$name]
			: ['\\' . $type];
		foreach ($this->imports as $alias => $import) {
			if (str_starts_with("$type\\", "$import\\")) {
				$names[] = $alias . substr($type, strlen($import));
			}
		}

		usort($names, fn(string $a, string $b) => strlen($a) <=> strlen($b));
		return $names[0];
	}


	public function isChanged(): bool
	{
		return $this->new || $this->added || $this->removed || $this->changed;
	}


	public function getCode(): string
	{
		return substr_replace(
			$this->code,
			$this->comment . ($this->original === '' ? $this->newLine : ''),
			$this->position,
			strlen($this->original),
		);
	}


	public function save(): void
	{
		FileSystem::write($this->file, $this->getCode(), $this->new ? 0o666 : null);
	}
}
