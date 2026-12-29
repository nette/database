<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Tools;


/**
 * Property of a row class: a column, or a relation leading through the column to another table.
 */
final readonly class Property
{
	public function __construct(
		public string $name,
		/** built-in type or the full name of a class */
		public string $type,
		public bool $nullable,
		public string $column,
		public bool $relation = false,
	) {
	}
}
