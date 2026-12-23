<?php

/**
 * Test: Nette\Database\Helpers::loadFromFile() and DELIMITER.
 * @dataProvider? databases.ini
 */

declare(strict_types=1);

use Nette\Database\Helpers;
use Tester\Assert;

require __DIR__ . '/connect.inc.php'; // create $connection

$connection->query('DROP TABLE IF EXISTS delimiter_test');
$connection->query('CREATE TABLE delimiter_test (id INT, txt VARCHAR(200))');


function load(Nette\Database\Connection $connection, string $sql): array
{
	$connection->query('DELETE FROM delimiter_test');
	Helpers::loadFromFile($connection, Tester\FileMock::create($sql));
	return $connection->fetchPairs('SELECT id, txt FROM delimiter_test ORDER BY id');
}


test('DELIMITER inside a string is a text', function () use ($connection) {
	$rows = [
		1 => "nice\nDELIMITER foo",
		2 => '); DELETE FROM delimiter_test; -- ',
		3 => "a\ndelimiter is a comma",
	];
	$sql = '';
	foreach ($rows as $id => $text) {
		$sql .= "INSERT INTO delimiter_test VALUES ($id, '$text');\n";
	}
	Assert::same($rows, load($connection, $sql));
});


test('DELIMITER between statements is a command', function () use ($connection) {
	Assert::same([1 => 'a;', 2 => 'b', 3 => 'c'], load($connection, implode("\n", [
		"-- it's a comment",
		'/* and',
		"'another */",
		'DELIMITER //',
		"INSERT INTO delimiter_test VALUES (1, 'a;')//",
		'INSERT INTO delimiter_test',
		"	VALUES (2, 'b')//",
		'delimiter ;',
		"INSERT INTO delimiter_test VALUES (3, 'c');",
	])));
});


$connection->query('DROP TABLE delimiter_test');
