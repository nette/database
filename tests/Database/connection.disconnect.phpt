<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Connection disconnect()
 * @dataProvider? databases.ini
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('a failed connection is reported by every method that forces it', function () {
	foreach ([fn($connection) => $connection->quote('x'), fn($connection) => $connection->getInsertId()] as $action) {
		$connection = new Nette\Database\Connection('dsn', 'user', 'password');
		Assert::exception(
			fn() => $action($connection),
			Nette\Database\DriverException::class,
			'%a%valid data source %a%',
		);
	}
});


test('isInTransaction() does not force a connect', function () {
	$connection = new Nette\Database\Connection('sqlite::memory:', 'user', 'password', ['lazy' => true]);
	Assert::false($connection->isInTransaction());
});


test('connect & disconnect', function () {
	$options = Tester\Environment::loadData() + ['username' => null, 'password' => null];
	if ($options['dsn'] !== 'sqlite::memory:') {
		// serializes with the other tests on this DSN, whose fixtures recreate the whole database
		Tester\Environment::lock($options['dsn'], getTempDir());
	}

	$connections = 1;

	$connection = new Nette\Database\Connection($options['dsn'], $options['username'], $options['password']);
	try {
		$connection->connect();
	} catch (Nette\Database\DriverException $e) {
		Tester\Environment::skip("Connection to '$options[dsn]' failed. Reason: " . $e->getMessage());
	}

	$connection->onConnect[] = function () use (&$connections) {
		$connections++;
	};

	// first connection
	$native = $connection->getConnection()->getNativeConnection();
	$driver = $connection->getConnection();
	Assert::same(1, $connections);

	// still first connection
	$connection->connect();
	Assert::same($native, $connection->getConnection()->getNativeConnection());
	Assert::same($driver, $connection->getConnection());
	Assert::same(1, $connections);

	// second connection
	$connection->reconnect();
	$native2 = $connection->getConnection()->getNativeConnection();
	$driver2 = $connection->getConnection();

	Assert::notSame($native, $native2);
	Assert::notSame($driver, $driver2);
	Assert::same(2, $connections);

	// third connection
	$connection->disconnect();
	Assert::notSame($native2, $connection->getConnection()->getNativeConnection());
	Assert::notSame($driver2, $connection->getConnection());
	Assert::same(3, $connections);
});
