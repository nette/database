<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Table;

use Nette;
use Nette\Database\Explorer;
use function count;


/**
 * Represents filtered table grouped by referencing table.
 * GroupedSelection is based on the great library NotORM http://www.notorm.com written by Jakub Vrana.
 * @template T of ActiveRow
 * @extends Selection<T>
 */
class GroupedSelection extends Selection
{
	/** current assigned referencing array */
	protected mixed $refCacheCurrent;

	/** primary key */
	protected int|string $active;


	/**
	 * Creates filtered and grouped table representation.
	 */
	public function __construct(
		Explorer $explorer,
		string $tableName,
		/** grouping column name */
		protected readonly string $column,
		/** @var Selection<ActiveRow> referenced table */
		protected readonly Selection $refTable,
	) {
		parent::__construct($explorer, $tableName);
	}


	/**
	 * Sets active group.
	 * @internal
	 * @param  int|string  $active  primary key of grouped rows
	 */
	public function setActive(int|string $active): static
	{
		$this->active = $active;
		return $this;
	}


	/**
	 * Adds a SELECT clause. Automatically prepends the grouping column if no select exists yet.
	 */
	public function select(string $columns, mixed ...$params): static
	{
		if (!$this->sqlBuilder->getSelect()) {
			$this->sqlBuilder->addSelect("$this->name.$this->column");
		}

		return parent::select($columns, ...$params);
	}


	/**
	 * Adds an ORDER BY clause. Automatically prepends the grouping column (matching direction) to improve index utilization.
	 */
	public function order(string $columns, mixed ...$params): static
	{
		if (!$this->sqlBuilder->getOrder()) {
			// improve index utilization
			$this->sqlBuilder->addOrder("$this->name.$this->column" . (preg_match('~\bDESC\z~i', $columns) ? ' DESC' : ''));
		}

		return parent::order($columns, ...$params);
	}


	/**
	 * Invalidates cached data and forces reload on next access.
	 */
	public function refreshData(): void
	{
		unset($this->refCache['referencing'][$this->getGeneralCacheKey()][$this->getSpecificCacheKey()]);
		$this->data = $this->rows = null;
	}


	public function group($columns)
	{
		$this->emptyResultSet();
		$columns .= ", $this->name.$this->column";
		$this->sqlBuilder->setGroup($columns);
		return $this;
	}


	/********************* aggregations ****************d*g**/


	/**
	 * Calculates aggregation for this group.
	 */
	public function aggregation(string $function, ?string $groupFunction = null): mixed
	{
		$aggregations = &$this->getRefTable($refPath)->aggregation;
		$key = $refPath . $function . $this->sqlBuilder->getSelectQueryHash($this->getPreviousAccessedColumns());
		$aggregation = &$aggregations[$key];

		if (!isset($aggregations[$key])) {
			$aggregation = [];

			$selection = $this->explorer->table($this->name);
			$selection->getSqlBuilder()->importConditions($this->getSqlBuilder());

			if ($groupFunction && $selection->getSqlBuilder()->importGroupConditions($this->getSqlBuilder())) {
				$selection->select("$function AS aggregate, $this->name.$this->column AS groupname");
				$selection->group($selection->getSqlBuilder()->getGroup() . ", $this->name.$this->column");
				$query = "SELECT $groupFunction(aggregate) AS groupaggregate, groupname FROM ("
					. $selection->getSql()
					. ') AS aggregates GROUP BY groupname';
				foreach ($this->explorer->query($query, ...$selection->getSqlBuilder()->getParameters()) as $row) {
					$aggregation[$row->groupname] = $row;
				}
			} else {
				$selection->select($function);
				$selection->select("$this->name.$this->column");
				$selection->group("$this->name.$this->column");
				foreach ($selection as $row) {
					$aggregation[$row[$this->column]] = $row;
				}
			}
		}

		if (isset($aggregation[$this->active])) {
			foreach ($aggregation[$this->active] as $val) {
				return $val;
			}
		}

		return null; // the group has no rows, which is what the aggregate function would return for them
	}


	/********************* internal ****************d*g**/


	protected function execute(): void
	{
		if ($this->rows !== null) {
			$this->observeCache = $this;
			return;
		}

		$accessedColumns = $this->accessedColumns;
		$this->loadRefCache();

		if (!isset($this->refCacheCurrent['data'])) {
			// we have not fetched any data yet => init accessedColumns by cached accessedColumns
			$this->accessedColumns = $accessedColumns;

			$limit = $this->sqlBuilder->getLimit();
			$offset = $this->sqlBuilder->getOffset();
			$rows = count($this->refTable->rows ?? []);
			if ($limit && $rows > 1) {
				$this->sqlBuilder->setLimit(null, null);
			}

			try {
				parent::execute();
			} finally {
				$this->sqlBuilder->setLimit($limit, $offset);
			}

			$data = [];
			$skips = [];
			$this->accessColumn($this->column);
			foreach ((array) $this->rows as $key => $row) {
				$ref = &$data[$row[$this->column]];
				$skip = &$skips[$row[$this->column]];
				if (
					$limit === null
					|| $rows <= 1
					|| (count($ref ?? []) < $limit
						&& $skip >= $offset)
				) {
					$ref[$key] = $row;
				} else {
					unset($this->rows[$key]);
				}

				$skip++;
				unset($ref, $skip);
			}

			$this->refCacheCurrent['data'] = $data;
			$this->data = &$this->refCacheCurrent['data'][$this->active];
		}

		$this->observeCache = $this;
		if ($this->data === null) {
			$this->data = [];
		} else {
			foreach ($this->data as $row) {
				$row->setTable($this); // injects correct parent GroupedSelection
			}

			if ($this->data !== null) {
				reset($this->data);
			}
		}
	}


	/**
	 * @param-out string  $refPath
	 * @return Selection<ActiveRow>
	 */
	protected function getRefTable(mixed &$refPath): Selection
	{
		$refObj = $this->refTable;
		$refPath = $this->name . '.';
		while ($refObj instanceof self) {
			$refPath .= $refObj->name . '.';
			$refObj = $refObj->refTable;
		}

		return $refObj;
	}


	protected function loadRefCache(): void
	{
		$hash = $this->getSpecificCacheKey();
		$referencing = &$this->refCache['referencing'][$this->getGeneralCacheKey()];
		$this->observeCache = &$referencing['observeCache'];
		$this->refCacheCurrent = &$referencing[$hash];
		$this->accessedColumns = &$referencing[$hash]['accessed'];
		$this->rows = &$referencing[$hash]['rows'];

		if (isset($referencing[$hash]['data'][$this->active])) {
			$this->data = &$referencing[$hash]['data'][$this->active];
		}
	}


	protected function emptyResultSet(bool $clearCache = true, bool $deleteReferencedCache = true): void
	{
		parent::emptyResultSet($clearCache, deleteReferencedCache: false);
		$null = null;
		$this->data = &$null; // detached from the rows shared by the groups
	}


	/********************* manipulation ****************d*g**/


	/**
	 * @param  iterable<mixed>|Selection<ActiveRow>  $data
	 * @return ($data is non-empty-list<mixed>|Selection<ActiveRow> ? int : T|null)
	 */
	public function insert(iterable $data): ActiveRow|int|null
	{
		if (!$data instanceof Selection) {
			$data = Nette\Database\Helpers::materializeRows($data);
			if (!Nette\Database\Helpers::isRowList($data)) {
				$data[$this->column] = $this->active; // single row (an empty one too): assign to the referencing group
			}
		}

		// bulk (list / Selection) is routed to insertMany() by parent, which assigns the group per row
		return parent::insert($data);
	}


	/**
	 * @param  iterable<array<string, mixed>|Nette\Database\Row>|Selection<ActiveRow>  $data
	 */
	public function insertMany(iterable $data): int
	{
		if (!$data instanceof Selection) {
			$data = Nette\Database\Helpers::materializeRows($data);
			if (Nette\Database\Helpers::isRowList($data)) { // anything else is left to parent to reject
				foreach ($data as $key => $row) {
					$row = $row instanceof Nette\Database\Row ? clone $row : $row; // must not modify the caller's row
					$row[$this->column] = $this->active;
					$data[$key] = $row;
				}
			}
		}

		return parent::insertMany($data);
	}


	public function update(iterable $data): int
	{
		$builder = $this->sqlBuilder;

		$this->sqlBuilder = clone $this->sqlBuilder;
		$this->where($this->column, $this->active);
		$return = parent::update($data);

		$this->sqlBuilder = $builder;
		return $return;
	}


	public function delete(): int
	{
		$builder = $this->sqlBuilder;

		$this->sqlBuilder = clone $this->sqlBuilder;
		$this->where($this->column, $this->active);
		$return = parent::delete();

		$this->sqlBuilder = $builder;
		return $return;
	}
}
