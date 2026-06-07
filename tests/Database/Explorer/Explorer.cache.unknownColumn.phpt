<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Table: a column that does not exist is not cached.
 * @dataProvider? ../databases.ini
 */

use Nette\Database\Conventions\StaticConventions;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';


foreach (['static' => new StaticConventions, 'discovered' => null] as $name => $conventions) {
	test("$name conventions", function () use ($conventions) {
		$explorer = connectToDB();
		Nette\Database\Helpers::loadFromFile($explorer, __DIR__ . "/../files/{$GLOBALS['driverName']}-nette_test1.sql");
		if ($conventions) {
			$explorer->setConventions($conventions);
		}

		$column = 'title FROM book UNION SELECT name';
		$queries = [];
		foreach ([
			fn($row) => isset($row[$column]),
			fn($row) => Assert::exception(fn() => $row[$column], Nette\MemberAccessException::class),
			fn($row) => Assert::exception(fn() => $row->ref('author', $column), Nette\MemberAccessException::class),
			fn($row) => null,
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
