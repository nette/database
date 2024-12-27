<?php declare(strict_types=1);

/**
 * Test: SqliteDriver::getForeignKeys() and omitted columns of the referenced table
 * @dataProvider? databases.ini  sqlite
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';

$connection = connectToDB()->getConnection();

$connection->query('CREATE TABLE simple (name TEXT, id INTEGER PRIMARY KEY)');
$connection->query('CREATE TABLE composite (a INTEGER, c TEXT, b INTEGER, PRIMARY KEY (b, a))');
$connection->query('CREATE TABLE child (
	x INTEGER,
	y INTEGER,
	simple_id INTEGER REFERENCES simple,
	explicit_id INTEGER REFERENCES simple (id),
	FOREIGN KEY (y, x) REFERENCES composite
)');


test('omitted columns are those of the primary key in its order', function () use ($connection) {
	$keys = array_map(
		fn($key) => [$key['local'], $key['table'], $key['foreign']],
		$connection->getDatabaseEngine()->getForeignKeys('child'),
	);
	sort($keys);
	Assert::same([
		['explicit_id', 'simple', 'id'],
		['simple_id', 'simple', 'id'],
		['x', 'composite', 'a'],
		['y', 'composite', 'b'],
	], $keys);
});


test('reflection', function () use ($connection) {
	$keys = [];
	foreach ($connection->getReflection()->getTable('child')->foreignKeys as $key) {
		$keys[$key->localColumns[0]->name] = array_column($key->foreignColumns, 'name');
	}

	ksort($keys);
	Assert::same(['explicit_id' => ['id'], 'simple_id' => ['id'], 'y' => ['b', 'a']], $keys);
});
