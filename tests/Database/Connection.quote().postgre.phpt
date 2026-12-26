<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Connection::quote() and a string not valid in the charset.
 * @dataProvider? databases.ini  postgresql
 */

use Nette\Database\DriverException;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';

$connection = connectToDB()->getConnection();
Assert::same("'it''s'", $connection->quote("it's"));
Assert::exception(
	fn() => $connection->quote("a\xC5"),
	DriverException::class,
	'String is not valid in the charset of the connection.',
);
