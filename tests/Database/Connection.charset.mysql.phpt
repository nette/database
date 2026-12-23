<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Connection charset known to both PDO and the server.
 * @dataProvider? databases.ini  mysql
 */

use Nette\Database\Connection;
use Nette\Database\Drivers\MySqlDriver;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


function connect(string $dsnSuffix = '', array $options = []): Connection
{
	$args = Tester\Environment::loadData();
	return new Connection($args['dsn'] . $dsnSuffix, $args['username'], $args['password'], $options);
}


function getCharset(Connection $connection): string
{
	return $connection->fetchField('SELECT @@character_set_client');
}


connectToDB(); // acquires the lock


test('string does not leave its quotes in charsets with a backslash as the second byte', function () {
	foreach (['big5', 'cp932', 'gbk', 'sjis'] as $charset) { // gb18030 is escaped wrong by older PHP
		foreach ([
			'option' => connect(options: ['charset' => $charset]),
			'DSN' => connect(";charset=$charset"),
			'both' => connect(";charset=$charset", ['charset' => $charset]),
		] as $source => $connection) {
			foreach (["\xE0'", "\xE0\\'"] as $value) { // \xE0 is a lead byte in all of them
				$expected = strtoupper(bin2hex($value));
				Assert::same($expected, $connection->fetchField('SELECT HEX(?)', $value), "bound, $charset in $source");
				Assert::same(
					$expected,
					$connection->fetchField('SELECT HEX(' . $connection->quote($value) . ')'),
					"quoted, $charset in $source",
				);
			}
		}
	}
});


test('option takes precedence over DSN', function () {
	Assert::same('utf8mb4', getCharset(connect(';charset=latin2')));
	Assert::same('cp1250', getCharset(connect(';charset=latin2', ['charset' => 'cp1250'])));
});


test('empty option leaves the charset to DSN', function () {
	Assert::same('latin2', getCharset(connect(';charset=latin2', ['charset' => ''])));
});


test('charset reaches PDO whatever DSN looks like', function () {
	foreach ([';', '; ', ";\n", ';foo', '; # main', ';charset=big5;foo', '; charset=big5; '] as $end) {
		Assert::same('E027', connect($end, ['charset' => 'gbk'])->fetchField('SELECT HEX(?)', "\xE0'"), $end);
	}

	Assert::same(
		'mysql:charset=gbk;host=localhost;dbname=test',
		MySqlDriver::setDsnCharset('mysql:charset=utf8;host=localhost;dbname=test', ['charset' => 'gbk']),
	);
	Assert::same('mysql:charset=utf8mb4;', MySqlDriver::setDsnCharset('mysql:', []));
});


test('utf8mb3 is accepted', function () {
	Assert::match('#^utf8(mb3)?$#', getCharset(connect(options: ['charset' => 'utf8mb3'])));
	Assert::match('#^utf8(mb3)?$#', getCharset(connect(options: ['charset' => 'UTF8MB3'])));
});


test('collation is the default one of the server', function () {
	$args = Tester\Environment::loadData();
	$pdo = new PDO($args['dsn'], $args['username'], $args['password']);
	$pdo->exec("SET NAMES 'utf8mb4'");
	Assert::same(
		$pdo->query('SELECT @@collation_connection')->fetchColumn(),
		connect()->fetchField('SELECT @@collation_connection'),
	);
});


test('foreign driver keeps the charset of DSN', function () {
	$driver = new class extends Nette\Database\Drivers\OdbcDriver {
		public function initialize(Connection $connection, array $options): void
		{
		}


		public function getColumnTypes(PDOStatement $statement): array
		{
			return [];
		}
	};
	Assert::same('latin2', getCharset(connect(';charset=latin2', ['driverClass' => $driver::class])));
});
