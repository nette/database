<?php

/**
 * Test: Nette\Database\Connection::quote() and placeholders.
 * @dataProvider? databases.ini  mysql
 */

declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/connect.inc.php';


test('quoted text next to a placeholder stays a text', function () {
	$args = Tester\Environment::loadData();
	foreach ([[], ['charset' => 'gbk']] as $options) {
		$connection = new Nette\Database\Connection($args['dsn'], $args['user'], $args['password'], $options);
		foreach (["it's ?", "x' ?name", "a\\' ? ' ?name", "a\\\\' ?", "\\' ?", "'", "''", "\0'?"] as $text) {
			$sql = 'SELECT ' . $connection->quote($text) . ', ?';
			Assert::same([$sql, ['x']], $connection->preprocess($sql, 'x'));
			Assert::same($text, $connection->fetchField('SELECT ' . $connection->quote($text)));
		}
	}
});


test('apostrophe after a character ending with a backslash', function () {
	$args = Tester\Environment::loadData();
	$connection = new Nette\Database\Connection($args['dsn'], $args['user'], $args['password'], ['charset' => 'gbk']);
	foreach (["\x81\x5C'", "\x81\x5C\\'", "\x81'", "\x81\\'"] as $text) {
		Assert::same(strtoupper(bin2hex($text)), $connection->fetchField('SELECT HEX(' . $connection->quote($text) . ')'));
	}
});
