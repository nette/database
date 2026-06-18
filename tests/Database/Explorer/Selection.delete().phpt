<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Table: Delete operations
 * @dataProvider? ../databases.ini
 */

use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$explorer = connectToDB();
$connection = $explorer->getConnection();

Nette\Database\Helpers::loadFromFile($connection, __DIR__ . "/../files/{$driverName}-nette_test1.sql");


test('delete records by condition in book_tag', function () use ($explorer) {
	$explorer->table('book_tag')->where('book_id', 4)->delete();  // DELETE FROM `book_tag` WHERE (`book_id` = ?)

	$count = $explorer->table('book_tag')->where('book_id', 4)->count();  // SELECT * FROM `book_tag` WHERE (`book_id` = ?)
	Assert::same(0, $count);
});


test('delete a composite-key row by condition on referenced table', function () use ($explorer) {
	$deleted = $explorer->table('book_tag')->where('book_id', 1)->where('tag.name', 'PHP')->delete();

	Assert::same(1, $deleted);
	Assert::null($explorer->table('book_tag')->get([1, 21]));
	Assert::notNull($explorer->table('book_tag')->get([1, 22]));
	Assert::notNull($explorer->table('book_tag')->get([3, 21]));
});


test('delete records by condition on referenced table', function () use ($explorer) {
	$deleted = $explorer->table('book')->where('author.name', 'Jakub Vrana')->delete();

	Assert::same(2, $deleted);
	Assert::same(0, $explorer->table('book')->where('author.name', 'Jakub Vrana')->count());
});


test('delete related book_tag_alt and cascade book deletion', function () use ($explorer) {
	$book = $explorer->table('book')->get(3);  // SELECT * FROM `book` WHERE (`id` = ?)
	$book->related('book_tag_alt')->where('tag_id', 21)->delete();  // DELETE FROM `book_tag_alt` WHERE (`book_id` = ?) AND (`tag_id` = ?)

	$count = $explorer->table('book_tag_alt')->where('book_id', 3)->count();  // SELECT * FROM `book_tag_alt` WHERE (`book_id` = ?)
	Assert::same(3, $count);

	$book->delete();  // DELETE FROM `book` WHERE (`id` = ?)
	Assert::count(0, $explorer->table('book')->wherePrimary(3));  // SELECT * FROM `book` WHERE (`id` = ?)
});
