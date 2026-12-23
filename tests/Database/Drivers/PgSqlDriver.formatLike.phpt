<?php declare(strict_types=1);

/**
 * @dataProvider? ../databases.ini  postgresql
 */

use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$connection = connectToDB()->getConnection();

$tests = function ($connection) {
	$driver = $connection->getDriver();

	Assert::false($connection->query("SELECT 'AAxBB' LIKE", $connection::literal($driver->formatLike('A_B', 0)))->fetchField());
	Assert::true($connection->query("SELECT 'AA_BB' LIKE", $connection::literal($driver->formatLike('A_B', 0)))->fetchField());

	Assert::false($connection->query("SELECT 'AAxBB' LIKE", $connection::literal($driver->formatLike('A%B', 0)))->fetchField());
	Assert::true($connection->query("SELECT 'AA%BB' LIKE", $connection::literal($driver->formatLike('A%B', 0)))->fetchField());

	Assert::false($connection->query("SELECT 'AAxBB' LIKE", $connection::literal($driver->formatLike("A'B", 0)))->fetchField());
	Assert::true($connection->query("SELECT 'AA''BB' LIKE", $connection::literal($driver->formatLike("A'B", 0)))->fetchField());

	Assert::false($connection->query("SELECT 'AAxBB' LIKE", $connection::literal($driver->formatLike('A"B', 0)))->fetchField());
	Assert::true($connection->query("SELECT 'AA\"BB' LIKE", $connection::literal($driver->formatLike('A"B', 0)))->fetchField());
};

$driver = $connection->getDriver();
$connection->query('SET escape_string_warning TO off'); // do not log warnings

$connection->query('SET standard_conforming_strings TO on');
$tests($connection);
Assert::false($connection->query("SELECT 'AAxBB' LIKE", $connection::literal($driver->formatLike('A\B', 0)))->fetchField());
Assert::true($connection->query("SELECT 'AA\\BB' LIKE", $connection::literal($driver->formatLike('A\B', 0)))->fetchField());

$connection->query('SET standard_conforming_strings TO off');
$tests($connection);
Assert::false($connection->query("SELECT 'AAxBB' LIKE", $connection::literal($driver->formatLike('A\B', 0)))->fetchField());
Assert::true($connection->query("SELECT 'AA\\\\BB' LIKE", $connection::literal($driver->formatLike('A\B', 0)))->fetchField());


$connection->query('SET backslash_quote TO on');
$connection->query("SET client_encoding TO 'SJIS'"); // a backslash may be the second byte of a character
$like = $connection::literal($driver->formatLike("\x95\\' OR true -- ", 0));
Assert::false($connection->query("SELECT 'AAxBB' LIKE", $like)->fetchField());
