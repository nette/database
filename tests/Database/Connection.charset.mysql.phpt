<?php

/**
 * Test: Nette\Database\Connection charset known to both PDO and the server.
 * @dataProvider? databases.ini  mysql
 */

declare(strict_types=1);

use Nette\Database\Connection;
use Nette\Database\Drivers\MySqlDriver;
use Tester\Assert;

require __DIR__ . '/connect.inc.php'; // acquires the lock


function connect(string $dsnSuffix = '', array $options = []): Connection
{
	$args = Tester\Environment::loadData();
	return new Connection($args['dsn'] . $dsnSuffix, $args['user'], $args['password'], $options);
}


function getCharset(Connection $connection): string
{
	return $connection->fetchField('SELECT @@character_set_client');
}


test('string does not leave its quotes in charsets with a backslash as the second byte', function () {
	$isBig5Safe = PHP_VERSION_ID >= 80108 || (PHP_VERSION_ID >= 80021 && PHP_VERSION_ID < 80100);
	foreach ($isBig5Safe ? ['big5', 'cp932', 'gbk', 'sjis'] : ['cp932', 'gbk', 'sjis'] as $charset) {
		foreach ([
			'option' => connect('', ['charset' => $charset]),
			'DSN' => connect(";charset=$charset"),
			'both' => connect(";charset=$charset", ['charset' => $charset]),
		] as $source => $connection) {
			foreach (["\xE0'", "\xE0\\'"] as $value) { // \xE0 is a lead byte in all of them
				$expected = strtoupper(bin2hex($value));
				Assert::same($expected, $connection->fetchField('SELECT HEX(?)', $value), "bound, $charset in $source");
				Assert::same(
					$expected,
					$connection->fetchField('SELECT HEX(' . $connection->quote($value) . ')'),
					"quoted, $charset in $source"
				);
			}
		}
	}
});


test('charset is refused in PHP that does not escape it safely', function () {
	$args = Tester\Environment::loadData();
	foreach (['gb18030' => "\x81' OR 1=1 -- ", 'big5' => "\xE0' OR 1=1 -- "] as $charset => $value) {
		$pdo = new PDO($args['dsn'] . ";charset=$charset", $args['user'], $args['password']);
		try {
			$res = $pdo->query('SELECT ' . $pdo->quote($value));
			$isSafe = $res && $res->fetchColumn() === $value;
		} catch (PDOException $e) {
			$isSafe = false;
		}

		foreach ([
			['', ['charset' => $charset]],
			['', ['charset' => strtoupper($charset), 'sqlmode' => '']],
			[";charset=$charset", ['charset' => '']],
		] as $params) {
			if ($isSafe) {
				Assert::same(strtoupper(bin2hex($value)), connect(...$params)->fetchField('SELECT HEX(?)', $value));
			} else {
				Assert::exception(function () use ($params) {
					connect(...$params);
				}, Nette\NotSupportedException::class, "PHP %a% does not escape strings safely in charset $charset, update it or use utf8mb4.");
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
		MySqlDriver::setDsnCharset('mysql:charset=utf8;host=localhost;dbname=test', ['charset' => 'gbk'])
	);
	Assert::same('mysql:charset=utf8mb4;', MySqlDriver::setDsnCharset('mysql:', []));
});


test('utf8mb3 is accepted', function () {
	Assert::match('#^utf8(mb3)?$#', getCharset(connect('', ['charset' => 'utf8mb3'])));
	Assert::match('#^utf8(mb3)?$#', getCharset(connect('', ['charset' => 'UTF8MB3'])));
});


test('collation is the default one of the server', function () {
	$args = Tester\Environment::loadData();
	$pdo = new PDO($args['dsn'], $args['user'], $args['password']);
	$pdo->exec("SET NAMES 'utf8mb4'");
	Assert::same(
		$pdo->query('SELECT @@collation_connection')->fetchColumn(),
		connect()->fetchField('SELECT @@collation_connection')
	);
});
