<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Structure::$onRebuild
 */

use Nette\Caching\Cache;
use Nette\Caching\Storages\MemoryStorage;
use Nette\Database\{Connection, Structure};
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


$connection = new Connection('sqlite::memory:');
$connection->query('CREATE TABLE item (id INTEGER PRIMARY KEY)');


test('the handler sees the structure and is called only when it is built', function () use ($connection) {
	$storage = new Cache(new MemoryStorage);
	$log = [];
	$handler = function (Structure $structure) use (&$log) {
		$log[] = $structure->getPrimaryKey('item');
	};

	$structure = new Structure($connection->getDatabaseEngine(), $storage);
	$structure->onRebuild[] = $handler;
	$structure->getTables();
	$structure->getTables();
	Assert::same(['id'], $log);

	$cached = new Structure($connection->getDatabaseEngine(), $storage);
	$cached->onRebuild[] = $handler;
	$cached->getTables();
	Assert::same(['id'], $log);

	$cached->rebuild();
	Assert::same(['id', 'id'], $log);
});


test('a structure refused by the handler is neither cached nor used later', function () use ($connection) {
	$structure = new Structure($connection->getDatabaseEngine(), new Cache(new MemoryStorage));
	$refuse = true;
	$structure->onRebuild[] = function () use (&$refuse) {
		if ($refuse) {
			throw new RuntimeException('refused');
		}
	};

	Assert::exception(fn() => $structure->getTables(), RuntimeException::class, 'refused');
	Assert::exception(fn() => $structure->getTables(), RuntimeException::class, 'refused');
	Assert::exception(fn() => $structure->rebuild(), RuntimeException::class, 'refused');
	Assert::exception(fn() => $structure->getTables(), RuntimeException::class, 'refused');

	$refuse = false;
	Assert::same('item', $structure->getTables()[0]['name']);
});
