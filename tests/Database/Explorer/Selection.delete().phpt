<?php

/**
 * Test: Nette\Database\Table: Delete operations
 * @dataProvider? ../databases.ini
 */

declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/../connect.inc.php'; // create $connection

Nette\Database\Helpers::loadFromFile($connection, __DIR__ . "/../files/{$driverName}-nette_test1.sql");


test('parameters of the clauses that are not in the query are not used', function () use ($explorer, $connection) {
	$connection->beginTransaction();
	$titles = function () use ($explorer) {
		return array_values($explorer->table('book')->order('id')->fetchPairs(null, 'title'));
	};

	$explorer->table('book')->where('author_id', 12)->order('title = ? DESC', 'OR 1=1')->delete();
	Assert::same(['1001 tipu a triku pro PHP', 'JUSH'], $titles());

	$explorer->table('book')->where('author_id', 11)->having('COUNT(*) > ?', 'OR 1=1')->update(['title' => 'x']);
	Assert::same(['x', 'x'], $titles());

	$explorer->table('book')->joinWhere(':book_tag', 'tag_id', 'OR 1=1')->where('author_id', 11)->delete();
	Assert::same([], $titles());
	$connection->rollBack();
});


test('', function () use ($explorer) {
	$explorer->table('book_tag')->where('book_id', 4)->delete();  // DELETE FROM `book_tag` WHERE (`book_id` = ?)

	$count = $explorer->table('book_tag')->where('book_id', 4)->count();  // SELECT * FROM `book_tag` WHERE (`book_id` = ?)
	Assert::same(0, $count);
});


test('', function () use ($explorer) {
	$book = $explorer->table('book')->get(3);  // SELECT * FROM `book` WHERE (`id` = ?)
	$book->related('book_tag_alt')->where('tag_id', 21)->delete();  // DELETE FROM `book_tag_alt` WHERE (`book_id` = ?) AND (`tag_id` = ?)

	$count = $explorer->table('book_tag_alt')->where('book_id', 3)->count();  // SELECT * FROM `book_tag_alt` WHERE (`book_id` = ?)
	Assert::same(3, $count);

	$book->delete();  // DELETE FROM `book` WHERE (`id` = ?)
	Assert::count(0, $explorer->table('book')->wherePrimary(3));  // SELECT * FROM `book` WHERE (`id` = ?)
});
