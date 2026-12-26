<?php declare(strict_types=1);

/**
 * Test: Nette\Database\ResultSet::fetch()
 * @dataProvider? databases.ini
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';

$connection = connectToDB()->getConnection();
Nette\Database\Helpers::loadFromFile($connection, __DIR__ . "/files/{$driverName}-nette_test1.sql");


test('detects duplicate column names in simple query', function () use ($connection, $driverName) {
	$res = $connection->query('SELECT name, name FROM author');
	$message = match ($driverName) {
		'mysql' => "Found duplicate columns in database result set: 'name' (from author).",
		'pgsql' => "Found duplicate columns in database result set: 'name'%a%",
		'sqlite' => "Found duplicate columns in database result set: 'name' (from author).",
		'sqlsrv' => "Found duplicate columns in database result set: 'name'.",
		default => Assert::fail("Unsupported driver $driverName"),
	};

	Assert::error(
		fn() => $res->fetch(),
		E_USER_NOTICE,
		$message,
	);

	$res->fetch();
});


test('handles cursor management in stored procedures', function () use ($connection, $driverName) {
	if ($driverName === 'mysql') {
		$connection->query('CREATE DEFINER = CURRENT_USER PROCEDURE `testProc`(IN param int(10) unsigned) BEGIN SELECT * FROM book WHERE id != param; END;;');
		$connection->getPdo()
			->setAttribute(PHP_VERSION_ID < 80500 ? PDO::MYSQL_ATTR_USE_BUFFERED_QUERY : Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);

		$res = $connection->query('CALL testProc(1)');
		foreach ($res as $row) {
		}

		$res = $connection->query('SELECT * FROM book');
		foreach ($res as $row) {
		}
	}
});


test('detects duplicate columns in JOINed tables', function () use ($connection, $driverName) {
	$res = $connection->query('SELECT book.id, author.id, author.name, translator.name FROM book JOIN author ON (author.id = book.author_id) JOIN author translator ON (translator.id = book.translator_id)');
	$message = match ($driverName) {
		'mysql' => "Found duplicate columns in database result set: 'id' (from book, author), 'name' (from author, translator).",
		'pgsql' => "Found duplicate columns in database result set: 'id'%a% 'name'%a%",
		'sqlite' => "Found duplicate columns in database result set: 'id' (from book, author), 'name' (from author).",
		'sqlsrv' => "Found duplicate columns in database result set: 'id', 'name'.",
		default => Assert::fail("Unsupported driver $driverName"),
	};

	Assert::error(
		fn() => $res->fetch(),
		E_USER_NOTICE,
		$message,
	);
});


test('returns null for empty result set', function () use ($connection, $driverName) {
	$res = $connection->query('SELECT id FROM author WHERE id = ?', 666);

	Assert::null($res->fetch());
});


test('error of a later row is reported like an error of the query', function () use ($driverName) {
	$options = $driverName === 'mysql'
		? [(PHP_VERSION_ID < 80500 ? PDO::MYSQL_ATTR_USE_BUFFERED_QUERY : Pdo\Mysql::ATTR_USE_BUFFERED_QUERY) => false]
		: [];
	$sql = match ($driverName) {
		'sqlite' => 'SELECT abs(n) FROM (SELECT ? AS n UNION ALL SELECT -9223372036854775808) AS t',
		'sqlsrv' => 'SELECT 1 / (n - 2) FROM (SELECT ? AS n UNION ALL SELECT 2) AS t',
		default => 'SELECT n * 9223372036854775807 FROM (SELECT ? AS n UNION ALL SELECT 2) AS t',
	};
	$connection = connectToDB($options)->getConnection();
	$e = Assert::exception(
		fn() => $connection->query($sql, 1)->fetchAll(),
		Nette\Database\DriverException::class,
	);
	Assert::same($sql, $e->getQueryString());
	Assert::same([1], $e->getParameters());
});
