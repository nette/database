<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Connection::quote() and placeholders.
 * @dataProvider? databases.ini  mysql
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('quoted text next to a placeholder stays a text', function () {
	foreach ([[], ['sqlmode' => 'NO_BACKSLASH_ESCAPES'], ['charset' => 'gbk']] as $options) {
		$connection = connectToDB($options)->getConnection();
		foreach (["it's ?", "x' ?name", "a\\' ? ' ?name", "a\\\\' ?", "\\' ?", "'", "''", "\0'?"] as $text) {
			$sql = 'SELECT ' . $connection->quote($text) . ', ?';
			Assert::same([$sql, ['x']], $connection->preprocess($sql, 'x'));
			Assert::same($text, $connection->fetchField('SELECT ' . $connection->quote($text)));
		}
	}
});


test('apostrophe after a character ending with a backslash', function () {
	$connection = connectToDB(['charset' => 'gbk'])->getConnection();
	foreach (["\x81\x5C'", "\x81\x5C\\'", "\x81'", "\x81\\'"] as $text) {
		Assert::same(strtoupper(bin2hex($text)), $connection->fetchField('SELECT HEX(' . $connection->quote($text) . ')'));
	}
});
