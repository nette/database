<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Table;

use Nette;
use function array_key_exists, is_array, is_scalar, is_string, sprintf;


/**
 * Represents database row with support for relations.
 * ActiveRow is based on the great library NotORM http://www.notorm.com written by Jakub Vrana.
 * @implements \IteratorAggregate<string, mixed>
 */
class ActiveRow implements \IteratorAggregate, IRow
{
	private bool $dataRefreshed = false;
	private readonly ?Nette\Database\EntityMapping $entityMapping;

	/** @var ?Selection<ActiveRow> fetches the rest of a row that holds only its primary key; setTable() does not replace it */
	private ?Selection $deferredFetch = null;


	public function __construct(
		/** @var array<string, mixed> */
		private array $data,
		/** @var Selection<ActiveRow> */
		private Selection $table,
	) {
		$this->entityMapping = $table->getExplorer()->getEntityMapping();
	}


	/**
	 * Marks the row as holding only its primary key; the other columns are fetched on first access.
	 * @internal
	 */
	public function deferFetch(): void
	{
		$this->deferredFetch = $this->table;
	}


	/**
	 * @internal
	 * @param Selection<ActiveRow> $table
	 */
	public function setTable(Selection $table): void
	{
		$this->table = $table;
	}


	/**
	 * @internal
	 * @return Selection<ActiveRow>
	 */
	public function getTable(): Selection
	{
		return $this->table;
	}


	public function getExplorer(): Nette\Database\Explorer
	{
		return $this->table->getExplorer();
	}


	public function __toString(): string
	{
		return (string) $this->getPrimary();
	}


	/** @return array<string, mixed> */
	public function toArray(): array
	{
		$this->accessColumn(null);
		if (!$this->entityMapping) {
			return $this->data;
		}
		$result = [];
		foreach ($this->data as $key => $value) {
			$result[$this->entityMapping->getPropertyName($key)] = $value;
		}
		return $result;
	}


	/**
	 * Returns primary key value, or an array of values for composite primary keys.
	 * Composite key arrays are keyed by database column names (unlike toArray(),
	 * which uses property names) so the result can be passed directly to
	 * Selection::wherePrimary().
	 */
	public function getPrimary(bool $throw = true): mixed
	{
		$primary = $this->table->getPrimary($throw);
		if ($primary === null) {
			return null;

		} elseif (!is_array($primary)) {
			if (isset($this->data[$primary])) {
				return $this->data[$primary];
			} elseif ($throw) {
				throw new Nette\InvalidStateException("Row does not contain primary $primary column data.");
			} else {
				return null;
			}
		} else {
			$primaryVal = [];
			foreach ($primary as $key) {
				if (!isset($this->data[$key])) {
					if ($throw) {
						throw new Nette\InvalidStateException("Row does not contain primary $key column data.");
					} else {
						return null;
					}
				}

				$primaryVal[$key] = $this->data[$key];
			}

			return $primaryVal;
		}
	}


	/**
	 * Returns row signature (composition of primary keys).
	 */
	public function getSignature(bool $throw = true): string
	{
		return implode('|', (array) $this->getPrimary($throw));
	}


	/**
	 * Returns referenced row, or null if the row does not exist.
	 */
	public function ref(string $key, ?string $throughColumn = null): ?self
	{
		$row = $throughColumn
			? $this->table->getReferencedTable($this, $key, $this->entityMapping?->getColumnName($throughColumn) ?? $throughColumn)
			: $this->table->getReferencedTable($this, $this->entityMapping?->getColumnName($key) ?? $key);
		if ($row === false) {
			throw new Nette\MemberAccessException("No reference found for \${$this->table->getName()}->ref($key).");
		}

		return $row;
	}


	/**
	 * Returns referencing rows collection.
	 * @return GroupedSelection<ActiveRow>
	 */
	public function related(string $key, ?string $throughColumn = null): GroupedSelection
	{
		$primary = $this->table->getPrimary();
		if (!is_string($primary)) {
			throw new Nette\NotSupportedException('related() does not support tables with a composite primary key.');
		}

		$groupedSelection = $this->table->getReferencingTable($key, $throughColumn, $this->__get($primary));
		if (!$groupedSelection) {
			throw new Nette\MemberAccessException("No reference found for \${$this->table->getName()}->related($key).");
		}

		return $groupedSelection;
	}


	/**
	 * Updates row data and refreshes the instance from database. Returns true if the row was changed.
	 * @param  iterable<string, mixed>  $data
	 */
	public function update(iterable $data): bool
	{
		if ($this->deferredFetch) {
			$this->completeData();
		}

		$data = iterator_to_array($data);

		$primary = $this->getPrimary();
		if (!is_array($primary)) {
			$primary = [$this->table->getPrimary() => $primary];
		}

		$selection = $this->table->createSelectionInstance()
			->wherePrimary($primary);

		if ($selection->update($data)) {
			$columnData = $this->entityMapping
				? Nette\Database\Helpers::translateColumns($data, $this->entityMapping)
				: $data;
			if ($tmp = array_intersect_key($columnData, $primary)) {
				$selection = $this->table->createSelectionInstance()
					->wherePrimary($tmp + $primary);
			}

			$selection->select('*');
			if (($row = $selection->fetch()) === null) {
				throw new Nette\InvalidStateException('Database refetch failed; row does not exist!');
			}

			$this->data = $row->data;
			return true;
		} else {
			return false;
		}
	}


	/**
	 * Deletes the row from database.
	 * @return int  number of affected rows
	 */
	public function delete(): int
	{
		$res = $this->table->createSelectionInstance()
			->wherePrimary($this->getPrimary())
			->delete();

		if ($res > 0 && ($signature = $this->getSignature(throw: false))) {
			unset($this->table[$signature]);
		}

		return $res;
	}


	/********************* typed column access for property hooks ****************d*g**/


	/**
	 * Returns a column value; intended for get-hook bodies of row subclasses:
	 * `public string $title { get => $this->column('title'); }`. The hook must not
	 * touch its backing value, so the property stays virtual and thus read-only.
	 * Reads flow through the same column-access tracking as magic access, so
	 * SELECT narrowing and refetching keep working.
	 */
	protected function column(string $name): mixed
	{
		if ($this->accessColumn($name)) {
			return $this->data[$name];
		}

		$this->removeAccessColumn($name);
		$hint = Nette\Utils\Helpers::getSuggestion(array_keys($this->data), $name);
		throw new Nette\MemberAccessException("Cannot read an undeclared column '$name'" . ($hint ? ", did you mean '$hint'?" : '.'));
	}


	/**
	 * Returns a column value converted to a backed enum; intended for get-hook bodies:
	 * `public ?Status $status { get => $this->enum(Status::class, 'status'); }`.
	 * NULL stays NULL; a value outside the enum reports the table and column.
	 * @template T of \BackedEnum
	 * @param  class-string<T>  $class
	 * @return ?T
	 */
	protected function enum(string $class, string $name): ?\BackedEnum
	{
		$value = $this->column($name);
		if ($value === null || $value instanceof $class) {
			return $value;
		}

		try {
			$case = $class::tryFrom($value);
		} catch (\TypeError) { // the enum is backed by the other type
			$case = null;
		}

		return $case ?? throw new Nette\InvalidStateException(sprintf(
			"Cannot convert value %s of column '%s.%s' to enum %s.",
			is_scalar($value) ? var_export($value, return: true) : get_debug_type($value),
			$this->table->getName(),
			$name,
			$class,
		));
	}


	/********************* interface IteratorAggregate ****************d*g**/


	/** @return \ArrayIterator<string, mixed> */
	public function getIterator(): \Iterator
	{
		return new \ArrayIterator($this->toArray());
	}


	/********************* interface ArrayAccess & magic accessors ****************d*g**/


	public function offsetSet($column, $value): void
	{
		$this->__set($column, $value);
	}


	public function offsetGet($column): mixed
	{
		return $this->__get($column);
	}


	public function offsetExists($column): bool
	{
		return $this->__isset($column);
	}


	public function offsetUnset($column): void
	{
		$this->__unset($column);
	}


	public function __set(string $column, mixed $value): void
	{
		throw new Nette\DeprecatedException('ActiveRow is read-only; use update() method instead.');
	}


	/**
	 * Returns column value, or a referenced row if the key matches a relationship.
	 * @return ActiveRow|mixed
	 * @throws Nette\MemberAccessException  if the column does not exist and no relationship is found
	 */
	public function &__get(string $key): mixed
	{
		$column = $this->entityMapping?->getColumnName($key) ?? $key;

		if ($this->accessColumn($column)) {
			return $this->data[$column];
		}

		$referenced = $this->table->getReferencedTable($this, $column);
		if ($referenced !== false) {
			$this->accessColumn($column, selectColumn: false);
			return $referenced;
		}

		$this->removeAccessColumn($column);
		$available = $this->entityMapping
			? array_map(fn(string $col) => $this->entityMapping->getPropertyName($col), array_keys($this->data))
			: array_keys($this->data);
		$hint = Nette\Utils\Helpers::getSuggestion($available, $key);
		throw new Nette\MemberAccessException("Cannot read an undeclared column '$key'" . ($hint ? ", did you mean '$hint'?" : '.'));
	}


	public function __isset(string $key): bool
	{
		$column = $this->entityMapping?->getColumnName($key) ?? $key;

		if ($this->accessColumn($column)) {
			return isset($this->data[$column]);
		}

		$referenced = $this->table->getReferencedTable($this, $column);
		if ($referenced !== false) {
			$this->accessColumn($column, selectColumn: false);
			return (bool) $referenced;
		}

		$this->removeAccessColumn($column);
		return false;
	}


	public function __unset(string $key): void
	{
		throw new Nette\DeprecatedException('ActiveRow is read-only.');
	}


	/** @internal */
	public function accessColumn(?string $key, bool $selectColumn = true): bool
	{
		if ($this->deferredFetch && ($key === null || !array_key_exists($key, $this->data))) {
			$this->completeData();
		}

		if ($this->table->accessColumn($key, $selectColumn) && !$this->dataRefreshed) {
			if (!isset($this->table[$this->getSignature()])) {
				throw new Nette\InvalidStateException("Database refetch failed; row with signature '{$this->getSignature()}' does not exist!");
			}

			$this->data = $this->table[$this->getSignature()]->data;
			$this->dataRefreshed = true;
		}

		$key ??= '';
		$exists = isset($this->data[$key]) || array_key_exists($key, $this->data);
		if (!$exists) {
			$this->removeAccessColumn($key); // must not get to the next SELECT
		}

		return $exists;
	}


	protected function removeAccessColumn(string $key): void
	{
		$this->table->removeAccessColumn($key);
	}


	/**
	 * Loads the full row by primary key. Used by rows returned from insert(), which initially
	 * hold only the primary key, to fetch the remaining columns on first access.
	 */
	private function completeData(): void
	{
		$signature = $this->getSignature();
		$full = $this->deferredFetch[$signature]
			?? throw new Nette\InvalidStateException("Database refetch failed; row with signature '$signature' does not exist!");
		$this->data = $full->data;

		// become the canonical row of the selection, so later table-level operations (e.g. referenced-table
		// resolution after update()) see this instance and its data instead of the just-fetched duplicate
		$this->table[$signature] = $this;
		$this->deferredFetch = null;
	}
}
