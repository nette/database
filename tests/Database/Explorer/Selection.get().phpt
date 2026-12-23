<?php

/**
 * Test: Nette\Database\Table: Single row detail.
 * @dataProvider? ../databases.ini
 */

declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/../connect.inc.php'; // create $connection

Nette\Database\Helpers::loadFromFile($connection, __DIR__ . "/../files/{$driverName}-nette_test1.sql");


test('', function () use ($explorer) {
	$book = $explorer->table('book')->get(1);  // SELECT * FROM `book` WHERE (`id` = ?)

	Assert::same([
		'id' => 1,
		'author_id' => 11,
		'translator_id' => 11,
		'title' => '1001 tipu a triku pro PHP',
		'next_volume' => null,
	], $book->toArray());

	Assert::exception(function () use ($explorer) {
		$explorer->table('not_existing_table')->get(1);
	}, Nette\InvalidArgumentException::class, "Table 'not_existing_table' does not exist.");
});


test('associative array is accepted only with the columns of the primary key', function () use ($explorer) {
	Assert::same('1001 tipu a triku pro PHP', $explorer->table('book')->get(['id' => 1])->title);
	Assert::same(21, $explorer->table('book_tag')->get(['tag_id' => 21, 'book_id' => 1])->tag_id);

	$message = "Array passed as primary key of table 'book' must have exactly the keys id.";
	foreach ([
		[1 => '1=0) OR (1=1'],
		['id = 1) OR (1' => '1'],
		['title' => 'JUSH'],
		['id' => '1', 'title' => 'JUSH'],
	] as $key) {
		Assert::exception(function () use ($explorer, $key) {
			$explorer->table('book')->get($key);
		}, Nette\InvalidArgumentException::class, $message);

		Assert::exception(function () use ($explorer, $key) {
			$explorer->table('book')->wherePrimary($key);
		}, Nette\InvalidArgumentException::class, $message);
	}

	Assert::exception(function () use ($explorer) {
		$explorer->table('book_tag')->get(['book_id' => 1]);
	}, Nette\InvalidArgumentException::class, "Array passed as primary key of table 'book_tag' must have exactly the keys book_id, tag_id.");
});
