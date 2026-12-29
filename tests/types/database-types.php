<?php declare(strict_types=1);

/**
 * PHPStan type tests for Database.
 * Run: vendor/bin/phpstan analyse tests/types
 */

use Nette\Database\{Helpers, ResultSet, Row};
use Nette\Database\Table\{ActiveRow, GroupedSelection, Selection};
use function PHPStan\Testing\assertType;


function testResultSetIterator(ResultSet $resultSet): void
{
	foreach ($resultSet as $key => $row) {
		assertType('int', $key);
		assertType(Row::class, $row);
	}
}


function testActiveRowIterator(ActiveRow $activeRow): void
{
	foreach ($activeRow as $key => $value) {
		assertType('string', $key);
		assertType('mixed', $value);
	}
}


/**
 * @param Selection<ActiveRow> $selection
 */
function testSelectionIterator(Selection $selection): void
{
	foreach ($selection as $key => $row) {
		assertType('int|string', $key);
		assertType(ActiveRow::class, $row);
	}
}


/**
 * @param Selection<ActiveRow> $selection
 */
function testSelectionArrayAccess(Selection $selection): void
{
	$row = $selection['key'];
	assertType(ActiveRow::class . '|null', $row);
}


/**
 * @param Selection<ActiveRow> $selection
 */
function testSelectionFluentMethods(Selection $selection): void
{
	$result = $selection->where('id', 1);
	assertType('Nette\Database\Table\Selection<Nette\Database\Table\ActiveRow>', $result);

	$result = $selection->limit(10);
	assertType('Nette\Database\Table\Selection<Nette\Database\Table\ActiveRow>', $result);

	$result = $selection->page(1, 10);
	assertType('Nette\Database\Table\Selection<Nette\Database\Table\ActiveRow>', $result);
}


function testParseColumnType(): void
{
	$result = Helpers::parseColumnType('varchar(255)');
	assertType('array{type: string|null, size: int|null, scale: int|null, parameters: string|null}', $result);
}


/** @param Selection<ActiveRow> $selection */
function testSelectionFetch(Selection $selection): void
{
	$result = $selection->fetch();
	assertType(ActiveRow::class . '|null', $result);
}


/** @param Selection<ActiveRow> $selection */
function testSelectionGet(Selection $selection): void
{
	$result = $selection->get(1);
	assertType(ActiveRow::class . '|null', $result);
}


/** @param Selection<ActiveRow> $selection */
function testSelectionFetchAll(Selection $selection): void
{
	$result = $selection->fetchAll();
	assertType('array<Nette\Database\Table\ActiveRow>', $result);
}


function testReflectionGetTables(Nette\Database\Reflection $reflection): void
{
	assertType('list<Nette\Database\Reflection\Table>', $reflection->getTables());
}


function testResultSetFetchAll(ResultSet $resultSet): void
{
	assertType('list<Nette\Database\Row>', $resultSet->fetchAll());
}


function testResultSetFetchPairs(ResultSet $resultSet): void
{
	assertType('array<mixed>', $resultSet->fetchPairs());
}


/** @param Selection<ActiveRow> $selection */
function testSelectionInsertSingleRow(Selection $selection): void
{
	// Single associative array -> inserted ActiveRow (or null when the row can't be identified)
	$result = $selection->insert(['name' => 'Alice']);
	assertType('Nette\Database\Table\ActiveRow|null', $result);
}


/** @param Selection<ActiveRow> $selection */
function testSelectionInsertBulk(Selection $selection): void
{
	// List of rows -> bulk insert -> number of affected rows
	$result = $selection->insert([
		['name' => 'Alice'],
		['name' => 'Bob'],
	]);
	assertType('int', $result);
}


/**
 * @param Selection<ActiveRow> $selection
 * @param Selection<ActiveRow> $source
 */
function testSelectionInsertFromSelection(Selection $selection, Selection $source): void
{
	// Insert from another Selection -> bulk insert -> number of affected rows
	$result = $selection->insert($source);
	assertType('int', $result);
}


/**
 * @param Selection<ActiveRow> $selection
 * @param Selection<ActiveRow> $source
 */
function testSelectionInsertMany(Selection $selection, Selection $source): void
{
	// insertMany() always returns the number of affected rows
	assertType('int', $selection->insertMany([['name' => 'Alice'], ['name' => 'Bob']]));
	assertType('int', $selection->insertMany($source));
}


class BookRow extends ActiveRow
{
}


/**
 * @param Selection<ActiveRow> $selection
 * @param GroupedSelection<ActiveRow> $grouped
 * @param Selection<BookRow> $source
 */
function testInsertFromSelectionOfMappedTable(
	Selection $selection,
	GroupedSelection $grouped,
	Selection $source,
): void
{
	// rows of any class can be the source
	assertType('int', $selection->insert($source));
	assertType('int', $selection->insertMany($source));
	assertType('int', $grouped->insert($source));
	assertType('int', $grouped->insertMany($source));
}
