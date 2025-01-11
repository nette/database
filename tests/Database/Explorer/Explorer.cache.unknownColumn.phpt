<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Table: a column that does not exist is not cached.
 * @dataProvider? ../databases.ini
 */

use Nette\Caching\Cache;
use Nette\Caching\Storages\MemoryStorage;
use Nette\Database\Conventions\{DiscoveredConventions, StaticConventions};
use Nette\Database\{Explorer, Structure};
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$connection = connectToDB()->getConnection();
Nette\Database\Helpers::loadFromFile($connection, __DIR__ . "/../files/{$driverName}-nette_test1.sql");
$structure = new Structure($connection->getDatabaseEngine(), new Cache(new MemoryStorage));


foreach (['static' => new StaticConventions, 'discovered' => new DiscoveredConventions($structure)] as $name => $conventions) {
	test("$name conventions", function () use ($connection, $structure, $conventions) {
		$explorer = new Explorer($connection, $structure, $conventions, new Cache(new MemoryStorage));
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
