<?php declare(strict_types=1);

/**
 * Test: Nette\Database\ResultSet::normalizeRow() and dates PHP cannot represent.
 * @dataProvider? databases.ini
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';

$options = str_starts_with(Tester\Environment::loadData()['dsn'], 'mysql:')
	? ['sqlmode' => 'NO_ENGINE_SUBSTITUTION'] // not strict
	: [];

foreach ([false, true] as $newDateTime) {
	$connection = connectToDB(['newDateTime' => $newDateTime] + $options)->getConnection();
	$connection->query('DROP TABLE IF EXISTS date_test');
	$type = ['mysql' => 'DATE', 'sqlsrv' => 'DATETIME2'][$driverName] ?? 'TIMESTAMP';
	$connection->query("CREATE TABLE date_test (id INT, d $type)");

	$dates = match ($driverName) {
		'mysql' => ['2024-00-00', '2024-05-00'],
		'pgsql' => [
			'infinity', '-infinity', '10000-01-01 00:00:00', '20240-05-06 00:00:00', '294276-12-31 00:00:00', '0044-03-15 00:00:00 BC',
		],
		'sqlite' => ['', 'tomorrow'],
		'sqlsrv' => [],
	};
	foreach ($dates as $date) {
		$connection->query('DELETE FROM date_test');
		$connection->query('INSERT INTO date_test VALUES (1, ?)', $date);
		Assert::same($date, $connection->fetchField('SELECT d FROM date_test'));
	}

	$connection->query('DELETE FROM date_test');
	$connection->query('INSERT INTO date_test VALUES (1, ?)', '2024-01-01');
	Assert::type(DateTimeInterface::class, $connection->fetchField('SELECT d FROM date_test'));
	$connection->query('DROP TABLE date_test');
}


$resultSet = Mockery::mock(Nette\Database\ResultSet::class);
$resultSet->shouldReceive('getColumnTypes')->andReturn(['d' => Nette\Database\IStructure::FIELD_DATETIME]);
$normalize = fn(string $value) => Nette\Database\Helpers::normalizeRow(['d' => $value], $resultSet)['d'];

foreach (['', 'tomorrow', '+100 years'] as $value) {
	Assert::same($value, $normalize($value));
}

foreach ([
	'2024-01-31' => '2024-01-31',
	'31.01.2024 10:20:30' => '2024-01-31',
	'Jan 31 2024 10:20:30:000AM' => '2024-01-31',
	'20240131' => '2024-01-31',
	'2024-01-31 10:20:30+02' => '2024-01-31',
] as $value => $expected) {
	Assert::same($expected, $normalize((string) $value)->format('Y-m-d'));
}

Assert::null($normalize('0000-00-00 00:00:00'));
