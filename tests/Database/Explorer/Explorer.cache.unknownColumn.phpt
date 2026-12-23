<?php

/**
 * Test: Nette\Database\Table: a column that does not exist is not cached.
 * @dataProvider? ../databases.ini
 */

declare(strict_types=1);

use Nette\Caching\Storages\MemoryStorage;
use Nette\Database\Conventions\DiscoveredConventions;
use Nette\Database\Conventions\StaticConventions;
use Tester\Assert;

require __DIR__ . '/../connect.inc.php'; // create $connection

Nette\Database\Helpers::loadFromFile($connection, __DIR__ . "/../files/{$driverName}-nette_test1.sql");


foreach (['static' => new StaticConventions, 'discovered' => new DiscoveredConventions($structure)] as $name => $conventions) {
	test("$name conventions", function () use ($connection, $structure, $conventions) {
		$explorer = new Nette\Database\Explorer($connection, $structure, $conventions, new MemoryStorage);
		$column = 'title FROM book UNION SELECT name';
		$queries = [];
		foreach ([
			function ($row) use ($column) {
				isset($row[$column]);
			},
			function ($row) use ($column) {
				Assert::exception(function () use ($row, $column) {
					$row[$column];
				}, Nette\MemberAccessException::class);
			},
			function ($row) use ($column) {
				Assert::exception(function () use ($row, $column) {
					$row->ref('author', $column);
				}, Nette\MemberAccessException::class);
			},
			function () {},
		] as $access) { // the cache is shared by the selections created at the same line
			$books = $explorer->table('book')->order('id');
			$queries[] = $books->getSql();
			$row = $books->fetch();
			$row->title;
			$access($row);
			$books->__destruct(); // saves the cache
		}

		$all = reformat('SELECT * FROM [book] ORDER BY [id]');
		$narrowed = reformat('SELECT [id], [title] FROM [book] ORDER BY [id]');
		Assert::same([$all, $narrowed, $narrowed, $narrowed], $queries);
	});
}
