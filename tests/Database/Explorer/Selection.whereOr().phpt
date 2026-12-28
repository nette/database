<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Table: WhereOr operations
 * @dataProvider? ../databases.ini
 */

use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$explorer = connectToDB();
$connection = $explorer->getConnection();

Nette\Database\Helpers::loadFromFile($connection, __DIR__ . "/../files/{$driverName}-nette_test1.sql");

test('without question mark', function () use ($explorer) {
	$count = $explorer->table('book')->whereOr([
		'author_id' => 12,
		'title' => 'JUSH',
	])->count();
	Assert::same(3, $count);
});


test('full condition', function () use ($explorer) {
	$count = $explorer->table('book')->whereOr([
		'translator_id IS NULL',
		'title' => 'Dibi',
	])->count();
	Assert::same(2, $count);
});


test('with question mark', function () use ($explorer) {
	$count = $explorer->table('book')->whereOr([
		'id > ?' => 3,
		'translator_id' => 11,
	])->count();
	Assert::same(2, $count);
});


test('just one condition', function () use ($explorer) {
	$count = $explorer->table('book')->whereOr([
		'id > ?' => 3,
	])->count();
	Assert::same(1, $count);
});


test('with question mark', function () use ($explorer) {
	$count = $explorer->table('book')->whereOr([
		'id ?' => [3, 4],
		'translator_id' => 11,
	])->count();
	Assert::same(3, $count);
});


test('multiple values for one key', function () use ($explorer) {
	$count = $explorer->table('author')->whereOr([
		'id > ?' => 12,
		'ROUND(id, ?) = ?' => [5, 3],
	])->count();
	Assert::same(1, $count);
});


test('multiple values with string keys', function () use ($explorer) {
	$books = $explorer->table('book')->whereOr([
		'id > ? AND id < ?' => ['from' => 1, 'to' => 3],
		'id = ? OR id = ?' => ['from' => 3, 'to' => 4],
	]);
	Assert::same([2, 3, 4], array_keys($books->order('id')->fetchAll()));
});


test('nested condition', function () use ($explorer) {
	$books = $explorer->table('book')->whereOr([
		'id = ?' => 4,
		'author_id = ? AND translator_id ?' => [11, null],
	]);
	Assert::same(2, $books->count());
});


test('invalid param count', function () use ($explorer) {
	$f = function () use ($explorer) {
		$explorer->table('author')->whereOr([
			'id > ?' => 3,
			'ROUND(id, ?) = ?' => [5],
		])->count();
	};
	Assert::throws($f, Nette\InvalidArgumentException::class, 'Argument count does not match placeholder count.');
});


test('invalid param count', function () use ($explorer) {
	$f = function () use ($explorer) {
		$explorer->table('author')->whereOr([
			'id > ?' => 3,
			'ROUND(id, ?) = ?' => 5,
		])->count();
	};
	Assert::throws($f, Nette\InvalidArgumentException::class, 'Argument count does not match placeholder count.');
});


test('number of values does not matter', function () use ($explorer, $driverName) {
	$ids = fn(array $conditions) => array_keys($explorer->table('book')->whereOr($conditions)->order('id')->fetchAll());

	Assert::same([1, 2, 3, 4], $ids(['author_id = 11', 'author_id = 12']));
	Assert::same([2, 3], $ids(['id = 2', 'title' => 'Nette']));
	Assert::same([1, 2], $ids(['id = 1', 'translator_id' => null]));
	Assert::same([1, 3, 4], $ids(['id = 1', 'id' => [3, 4]]));
	Assert::same([1, 4], $ids(['id = 1', 'id > ?' => 3]));
	Assert::same([1, 3], $ids(['id = 1', 'id > ? AND id < ?' => [2, 4]]));
	Assert::same([1, 2, 4], $ids(['id = 1', 'id NOT' => 3]));
	Assert::same([1, 3, 4], $ids(['author_id NOT' => 11, 'title NOT' => 'JUSH']));
	if ($driverName !== 'sqlsrv') { // SQL generated for an empty array is not supported on SQL Server
		Assert::same([1], $ids(['id = 1', 'id' => []]));
	}
});


test('no condition is refused', function () use ($explorer) {
	Assert::exception(
		fn() => $explorer->table('book')->whereOr([])->delete(),
		Nette\InvalidArgumentException::class,
		'At least one condition is expected, empty array given.',
	);
	Assert::same(4, $explorer->table('book')->count('*'));
});
