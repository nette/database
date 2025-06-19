<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Connection charset known to both PDO and the server.
 * @dataProvider? databases.ini  mysql
 */

use Nette\Database\Connection;
use Nette\Database\Drivers\Engines\MySQLEngine;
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
	foreach (['big5', 'cp932', 'gbk', 'sjis'] as $charset) {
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


test('gb18030 is refused in PHP that does not escape it safely', function () {
	$args = Tester\Environment::loadData();
	$pdo = new PDO($args['dsn'] . ';charset=gb18030', $args['username'], $args['password']);
	$value = "\x81' OR 1=1 -- ";
	try {
		$isSafe = $pdo->query('SELECT ' . $pdo->quote($value))->fetchColumn() === $value;
	} catch (PDOException) {
		$isSafe = false;
	}

	foreach ([
		fn() => connect(options: ['charset' => 'gb18030']),
		fn() => connect(options: ['charset' => 'GB18030', 'sqlmode' => '']),
		fn() => connect(';charset=gb18030', ['charset' => '']),
	] as $connect) {
		if ($isSafe) {
			Assert::same(strtoupper(bin2hex($value)), $connect()->fetchField('SELECT HEX(?)', $value));
		} else {
			Assert::exception(
				fn() => $connect()->connect(),
				Nette\NotSupportedException::class,
				'PHP %a% does not escape strings safely in charset gb18030, update it or use utf8mb4.',
			);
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
		MySQLEngine::setDsnCharset('mysql:charset=utf8;host=localhost;dbname=test', ['charset' => 'gbk']),
	);
	Assert::same('mysql:charset=utf8mb4;', MySQLEngine::setDsnCharset('mysql:', []));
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
	$driver = new class extends Nette\Database\Drivers\Engines\ODBCEngine {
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
