<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Connection options.
 * @dataProvider? databases.ini  mysql
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('default charset', function () {
	$connection = connectToDB(['charset' => null])->getConnection();
	$row = $connection->fetch("SHOW VARIABLES LIKE 'character_set_client'");
	Assert::same('utf8mb4', $row->Value);
});

test('custom charset', function () {
	$connection = connectToDB(['charset' => 'latin2'])->getConnection();
	$row = $connection->fetch("SHOW VARIABLES LIKE 'character_set_client'");
	Assert::same('latin2', $row->Value);
});


test('custom sqlmode', function () {
	$desiredMode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';
	$connection = connectToDB(['sqlmode' => $desiredMode])->getConnection();
	$field = $connection->fetchField('SELECT @@sql_mode');
	Assert::same($desiredMode, $field);
});


test('mode NO_BACKSLASH_ESCAPES is refused', function () {
	$args = Tester\Environment::loadData();
	$connect = fn(array $options) => new Nette\Database\Connection($args['dsn'], $args['username'], $args['password'], $options);
	$asServerDefault = [Pdo\Mysql::ATTR_INIT_COMMAND => "SET sql_mode='NO_BACKSLASH_ESCAPES'"];
	foreach ([
		['sqlmode' => 'NO_BACKSLASH_ESCAPES'],
		['sqlmode' => 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES', 'charset' => 'gbk'],
		$asServerDefault,
		$asServerDefault + ['charset' => ''],
	] as $options) {
		Assert::exception(
			fn() => $connect($options)->connect(),
			Nette\NotSupportedException::class,
			"PDO does not work safely in SQL mode NO_BACKSLASH_ESCAPES, set a different one by option 'sqlmode'.",
		);
	}

	Assert::same('', $connect($asServerDefault + ['sqlmode' => ''])->fetchField('SELECT @@sql_mode'));
});


test('connection that could not be set up is not used', function () {
	$args = Tester\Environment::loadData();
	$connection = new Nette\Database\Connection($args['dsn'], $args['username'], $args['password'], ['lazy' => true, 'sqlmode' => 'FOO']);
	for ($i = 0; $i < 2; $i++) {
		Assert::exception(
			fn() => $connection->query('SELECT 1'),
			Nette\Database\DriverException::class,
			"%a%Variable 'sql_mode' can't be set to the value of 'FOO'",
		);
	}
});


test('default convertBoolean', function () {
	$connection = connectToDB(['convertBoolean' => null])->getConnection();
	Nette\Database\Helpers::loadFromFile($connection, __DIR__ . '/files/mysql-nette_test3.sql');
	$row = $connection->fetch('SELECT * FROM types');
	Assert::same(true, $row->bool);
});

test('convertBoolean = true', function () {
	$connection = connectToDB(['convertBoolean' => true])->getConnection();
	Nette\Database\Helpers::loadFromFile($connection, __DIR__ . '/files/mysql-nette_test3.sql');
	$row = $connection->fetch('SELECT * FROM types');
	Assert::same(true, $row->bool);
});

test('convertBoolean = false', function () {
	$connection = connectToDB(['convertBoolean' => false])->getConnection();
	Nette\Database\Helpers::loadFromFile($connection, __DIR__ . '/files/mysql-nette_test3.sql');
	$row = $connection->fetch('SELECT * FROM types');
	Assert::same(1, $row->bool);
});


test('default newDateTime', function () {
	$connection = connectToDB(['newDateTime' => null])->getConnection();
	$field = $connection->fetchField('SELECT NOW()');
	Assert::type(Nette\Database\DateTime::class, $field);
});

test('newDateTime = false', function () {
	$connection = connectToDB(['newDateTime' => false])->getConnection();
	$field = $connection->fetchField('SELECT NOW()');
	Assert::type(Nette\Utils\DateTime::class, $field);
});

test('newDateTime = true', function () {
	$connection = connectToDB(['newDateTime' => true])->getConnection();
	$field = $connection->fetchField('SELECT NOW()');
	Assert::type(Nette\Database\DateTime::class, $field);
});


test('default convertDateTime', function () {
	$connection = connectToDB(['convertDateTime' => null])->getConnection();
	$field = $connection->fetchField('SELECT NOW()');
	Assert::type(Nette\Database\DateTime::class, $field);
});

test('convertDateTime = false', function () {
	$connection = connectToDB(['convertDateTime' => false])->getConnection();
	$field = $connection->fetchField('SELECT NOW()');
	Assert::type('string', $field);
});

test('convertDateTime = true', function () {
	$connection = connectToDB(['convertDateTime' => true])->getConnection();
	$field = $connection->fetchField('SELECT NOW()');
	Assert::type(Nette\Database\DateTime::class, $field);
});


test('default convertDecimal', function () {
	$connection = connectToDB(['convertDecimal' => null])->getConnection();
	Nette\Database\Helpers::loadFromFile($connection, __DIR__ . '/files/mysql-nette_test3.sql');
	$row = $connection->fetch('SELECT * FROM types');
	Assert::same(1, $row->decimal);
	Assert::same(1.1, $row->decimal2);

	$fields = $connection->fetchFields('SELECT 10, 10.5');
	Assert::same([10, 10.5], $fields);
});

test('convertDecimal = false', function () {
	$connection = connectToDB(['convertDecimal' => false])->getConnection();
	Nette\Database\Helpers::loadFromFile($connection, __DIR__ . '/files/mysql-nette_test3.sql');
	$row = $connection->fetch('SELECT * FROM types');
	Assert::same('1', $row->decimal);
	Assert::same('1.10', $row->decimal2);

	$fields = $connection->fetchFields('SELECT 10, 10.5');
	Assert::same([10, '10.5'], $fields);
});

test('convertDecimal = true', function () {
	$connection = connectToDB(['convertDecimal' => true])->getConnection();
	Nette\Database\Helpers::loadFromFile($connection, __DIR__ . '/files/mysql-nette_test3.sql');
	$row = $connection->fetch('SELECT * FROM types');
	Assert::same(1, $row->decimal);
	Assert::same(1.1, $row->decimal2);

	$fields = $connection->fetchFields('SELECT 10, 10.5');
	Assert::same([10, 10.5], $fields);
});
