<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Tools;

use function count, strlen;


/**
 * Doc comment as a list of tags and lines of text. Put together again, they give the same comment byte for byte.
 */
final class DocComment
{
	/** @var list<DocTag> */
	private array $tags = [];

	/** line break and white space before the closing delimiter */
	private string $end;


	public function __construct(
		string $comment,
		/** line break, indentation and asterisk to start a new line with */
		private readonly string $newLine,
	) {
		$body = substr($comment, strlen('/**'), -strlen('*/'));
		$content = (string) preg_replace('~\r?\n$~D', '', rtrim($body, " \t"));
		$this->end = substr($body, strlen($content));
		$starts = $texts = [];
		foreach (preg_split('~(?<!\r)(?=\r?\n)~', $content) ?: [] as $line) {
			$text = (string) preg_replace('~^(?:\r?\n[ \t]*+\*?+)?+[ \t]*+~', '', $line);
			$last = count($texts) - 1;
			if ($last >= 0 && $text !== '' && $text[0] !== '@' && str_starts_with($texts[$last], '@')) { // continuation of the tag
				$texts[$last] .= $line;
			} else {
				$starts[] = substr($line, 0, strlen($line) - strlen($text));
				$texts[] = $text;
			}
		}

		$this->tags = array_map(fn(string $start, string $text) => new DocTag($start, $text), $starts, $texts);
	}


	/**
	 * Returns tags annotating a property.
	 * @return list<DocTag>
	 */
	public function getProperties(): array
	{
		return array_values(array_filter($this->tags, fn(DocTag $tag) => $tag->name !== null));
	}


	/**
	 * Adds a property after the given one, otherwise before all of them. In a comment without properties it is the last tag.
	 */
	public function addProperty(string $type, string $name, ?DocTag $after): DocTag
	{
		$neighbor = $after ?? $this->getProperties()[0] ?? null;
		$position = $neighbor
			? (int) array_search($neighbor, $this->tags, strict: true) + ($after ? 1 : 0)
			: count($this->tags);

		$isSingleLine = !str_contains((string) $this, "\n");
		if ($isSingleLine) {
			$this->end = substr($this->newLine, 0, -strlen('* '));
		}

		if (($isSingleLine || $position === 0) && (string) $this->tags[0] !== '') { // shares the line with the delimiter
			$this->tags[0]->start = $this->newLine;
		}

		$tag = new DocTag($this->newLine, "@property-read $type \$$name");
		array_splice($this->tags, $position, 0, [$tag]);
		return $tag;
	}


	public function remove(DocTag $tag): void
	{
		$this->tags = array_values(array_filter($this->tags, fn(DocTag $item) => $item !== $tag));
	}


	public function __toString(): string
	{
		return '/**' . implode('', $this->tags) . $this->end . '*/';
	}
}
