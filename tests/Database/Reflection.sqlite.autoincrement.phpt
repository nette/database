<?php declare(strict_types=1);

/**
 * Test: SQLiteEngine::getColumns() autoincrement detection
 * @dataProvider? databases.ini  sqlite
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';

$connection = connectToDB()->getConnection();
$driver = $connection->getDatabaseEngine();


test('a column whose name is a substring of the autoincrement column is not flagged', function () use ($connection, $driver) {
	$connection->query('CREATE TABLE ai_test (id INTEGER, paid INTEGER PRIMARY KEY AUTOINCREMENT)');

	$autoincrement = array_column($driver->getColumns('ai_test'), 'autoIncrement', 'name');
	Assert::false($autoincrement['id']);
	Assert::true($autoincrement['paid']);
});


test('a column name with regex meta-characters does not break the detection', function () use ($connection, $driver) {
	$connection->query('CREATE TABLE ai_test2 ("price(usd)" TEXT, id INTEGER PRIMARY KEY AUTOINCREMENT)');

	$autoincrement = array_column($driver->getColumns('ai_test2'), 'autoIncrement', 'name');
	Assert::false($autoincrement['price(usd)']);
	Assert::true($autoincrement['id']);
});


test('INTEGER PRIMARY KEY without AUTOINCREMENT is an alias of rowid', function () use ($connection, $driver) {
	$connection->query('CREATE TABLE ai_rowid (id integer PRIMARY KEY, name TEXT)');

	$autoincrement = array_column($driver->getColumns('ai_rowid'), 'autoIncrement', 'name');
	Assert::true($autoincrement['id']);
	Assert::false($autoincrement['name']);
});


test('primary keys that are no alias of rowid are not flagged', function () use ($connection, $driver) {
	$connection->query('CREATE TABLE ai_int (id INT PRIMARY KEY)');
	$connection->query('CREATE TABLE ai_without (id INTEGER PRIMARY KEY) WITHOUT ROWID');
	$connection->query('CREATE TABLE ai_composite (a INTEGER, b INTEGER, PRIMARY KEY (a, b))');
	$connection->query('CREATE TABLE ai_desc (id INTEGER PRIMARY KEY DESC)');

	Assert::false($driver->getColumns('ai_int')[0]['autoIncrement']);
	Assert::false($driver->getColumns('ai_desc')[0]['autoIncrement']);
	Assert::false($driver->getColumns('ai_without')[0]['autoIncrement']);
	Assert::same([false, false], array_column($driver->getColumns('ai_composite'), 'autoIncrement'));
});


test('insert() into a rowid table returns the inserted row', function () use ($connection) {
	$connection->query('CREATE TABLE ai_insert (id INTEGER PRIMARY KEY, name TEXT)');
	$connection->query('CREATE TABLE ai_insert_desc (id INTEGER PRIMARY KEY DESC, name TEXT)');
	$connection->query("INSERT INTO ai_insert_desc VALUES (2, 'old')");
	$storage = new Nette\Caching\Cache(new Nette\Caching\Storages\MemoryStorage);
	$structure = new Nette\Database\Structure($connection->getDatabaseEngine(), $storage);
	$explorer = new Nette\Database\Explorer(
		$connection,
		$structure,
		new Nette\Database\Conventions\DiscoveredConventions($structure),
		$storage,
	);

	$row = $explorer->table('ai_insert')->insert(['name' => 'first']);
	Assert::same(1, $row->id);
	Assert::same('first', $row->name);

	$row = $explorer->table('ai_insert_desc')->insert(['id' => 42, 'name' => 'new']); // its rowid is 2
	Assert::same(42, $row->id);
	Assert::same('new', $row->name);
});
