<?php

/**
 * Test: Nette\Database\Connection that could not be set up is not used.
 * @dataProvider? databases.ini  mysql
 */

declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/connect.inc.php';


$args = Tester\Environment::loadData();
$connection = new Nette\Database\Connection($args['dsn'], $args['user'], $args['password'], ['lazy' => true, 'sqlmode' => 'FOO']);
for ($i = 0; $i < 2; $i++) {
	Assert::exception(function () use ($connection) {
		$connection->query('SELECT 1');
	}, Nette\Database\DriverException::class, "%a%Variable 'sql_mode' can't be set to the value of 'FOO'");
}

$connection = new Nette\Database\Connection($args['dsn'], $args['user'], $args['password'], ['lazy' => true, 'driverClass' => 'MissingDriver']);
for ($i = 0; $i < 2; $i++) {
	Assert::exception(function () use ($connection) {
		$connection->getPdo();
	}, Error::class, '%a%MissingDriver%a%');
}
