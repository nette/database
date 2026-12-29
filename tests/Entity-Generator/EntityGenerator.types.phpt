<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Tools\EntityGenerator: types of columns are the types of values in the rows.
 * @dataProvider? ../Database/databases.ini
 */

use Nette\Database\{Connection, Helpers, ResultSet};
use Nette\Database\Tools\EntityGenerator;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


class CustomDate extends DateTimeImmutable
{
}


const Columns = [
	'mysql' => [
		// column => [declaration, value, type]
		'id' => ['BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY', '1', 'int'],
		'c_int' => ['INT', '1', '?int'],
		'c_smallint' => ['SMALLINT UNSIGNED NOT NULL', '1', 'int'],
		'c_tinyint' => ['TINYINT NOT NULL', '1', 'int'],
		'c_bool' => ['TINYINT(1) NOT NULL', '1', 'bool'],
		'c_bit' => ['BIT(1) NOT NULL', '1', 'int'],
		'c_year' => ['YEAR NOT NULL', '2026', 'int'],
		'c_decimal_0' => ['DECIMAL(10,0) NOT NULL', '1', 'int'],
		'c_decimal' => ['DECIMAL(10,2) NOT NULL', '1.5', 'float'],
		'c_float' => ['FLOAT NOT NULL', '1.5', 'float'],
		'c_double' => ['DOUBLE', '1.5', '?float'],
		'c_date' => ['DATE NOT NULL', "'2026-12-29'", '\DateTimeImmutable'],
		'c_datetime' => ['DATETIME', "'2026-12-29 10:00:00'", '?\DateTimeImmutable'],
		'c_timestamp' => ['TIMESTAMP NULL', "'2026-12-29 10:00:00'", '?\DateTimeImmutable'],
		'c_time' => ['TIME NOT NULL', "'10:00:00'", '\DateInterval'],
		'c_char' => ['CHAR(1) NOT NULL', "'a'", 'string'],
		'c_text' => ['TEXT', "'a'", '?string'],
		'c_binary' => ['VARBINARY(10) NOT NULL', "'a'", 'string'],
		'c_blob' => ['BLOB', "'a'", '?string'],
		'c_enum' => ["ENUM('a', 'b') NOT NULL", "'a'", 'string'],
		'c_set' => ["SET('a', 'b')", "'a'", '?string'],
		'c_json' => ['JSON NOT NULL', "'{}'", 'string'],
	],
	'pgsql' => [
		'id' => ['BIGSERIAL PRIMARY KEY', '1', 'int'],
		'c_int' => ['INTEGER', '1', '?int'],
		'c_smallint' => ['SMALLINT NOT NULL', '1', 'int'],
		'c_bool' => ['BOOLEAN NOT NULL', 'TRUE', 'bool'],
		'c_numeric_0' => ['NUMERIC(10,0) NOT NULL', '1', 'float'],
		'c_numeric' => ['NUMERIC(10,2) NOT NULL', '1.5', 'float'],
		'c_real' => ['REAL', '1.5', '?float'],
		'c_double' => ['DOUBLE PRECISION NOT NULL', '1.5', 'float'],
		'c_date' => ['DATE NOT NULL', "'2026-12-29'", '\DateTimeImmutable'],
		'c_timestamp' => ['TIMESTAMP', "'2026-12-29 10:00:00'", '?\DateTimeImmutable'],
		'c_timestamptz' => ['TIMESTAMPTZ NOT NULL', "'2026-12-29 10:00:00'", '\DateTimeImmutable'],
		'c_time' => ['TIME NOT NULL', "'10:00:00'", '\DateTimeImmutable'],
		'c_interval' => ['INTERVAL NOT NULL', "'1 day'", 'string'],
		'c_text' => ['TEXT', "'a'", '?string'],
		'c_uuid' => ['UUID NOT NULL', "'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11'", 'string'],
		'c_json' => ['JSONB NOT NULL', "'{}'", 'string'],
		'c_array' => ['INTEGER[] NOT NULL', "'{1,2}'", 'string'],
		'c_bytea' => ['BYTEA NOT NULL', "'a'", 'resource'],
	],
	'sqlite' => [
		'id' => ['INTEGER PRIMARY KEY', '1', 'int'],
		'c_int' => ['INT', '1', '?int'],
		'c_bigint' => ['UNSIGNED BIG INT NOT NULL', '1', 'int'],
		'c_bool' => ['BOOLEAN NOT NULL', '1', 'bool'],
		'c_decimal' => ['DECIMAL(10,2) NOT NULL', '1', 'float'],
		'c_real' => ['REAL', '1.5', '?float'],
		'c_date' => ['DATE NOT NULL', '1798500000', '\DateTimeImmutable'],
		'c_datetime' => ['DATETIME', '1798500000', '?\DateTimeImmutable'],
		'c_text' => ['TEXT', "'a'", '?string'],
		'c_varchar' => ['VARCHAR(10) NOT NULL', "'a'", 'string'],
		'c_blob' => ['BLOB NOT NULL', "'a'", 'string'],
		'c_untyped' => ['', '1', 'mixed'],
	],
	'sqlsrv' => [
		'id' => ['BIGINT NOT NULL IDENTITY(1,1) PRIMARY KEY', null, 'int'],
		'c_int' => ['INT', '1', '?int'],
		'c_tinyint' => ['TINYINT NOT NULL', '1', 'int'],
		'c_bit' => ['BIT NOT NULL', '1', 'string'],
		'c_decimal' => ['DECIMAL(10,2) NOT NULL', '1.5', 'float'],
		'c_money' => ['MONEY', '1.5', '?float'],
		'c_float' => ['FLOAT NOT NULL', '1.5', 'float'],
		'c_date' => ['DATE NOT NULL', "'2026-12-29'", '\DateTimeImmutable'],
		'c_datetime2' => ['DATETIME2', "'2026-12-29 10:00:00'", '?\DateTimeImmutable'],
		'c_time' => ['TIME NOT NULL', "'10:00:00'", '\DateTimeImmutable'],
		'c_varchar' => ['VARCHAR(10)', "'a'", '?string'],
		'c_nvarchar' => ['NVARCHAR(MAX) NOT NULL', "'a'", 'string'],
		'c_uuid' => ['UNIQUEIDENTIFIER NOT NULL', 'NEWID()', 'string'],
		'c_varbinary' => ['VARBINARY(10) NOT NULL', '0x01', 'string'],
	],
];


/** @return array<string, string> */
function describe(Connection $connection, string $table): array
{
	$explorer = createExplorer($connection, [$table => 'App\GenRow']);
	return new EntityGenerator($explorer, getTempDir())->findChanges()[0]->added;
}


function dropAll(Connection $connection): void
{
	foreach (['VIEW gen_view', 'TABLE gen_type', 'TABLE gen_nokey'] as $item) {
		$connection->query('DROP ?', Connection::literal(str_replace(' ', ' IF EXISTS ', $item)));
	}
}


$connection = connectToDB(['newDateTime' => true, 'convertBoolean' => true])->getConnection();
$columns = Columns[$driverName];

dropAll($connection);
$connection->query('CREATE TABLE gen_type (?)', Connection::literal(implode(', ', array_map(
	fn(string $name, array $column) => "$name $column[0]",
	array_keys($columns),
	$columns,
))));
$inserted = array_filter($columns, fn(array $column) => $column[1] !== null);
$connection->query('INSERT INTO gen_type (?) VALUES (?)', ...array_map(
	fn(array $items) => Connection::literal(implode(', ', $items)),
	[array_keys($inserted), array_column($inserted, 1)],
));


test('type of a column is that of its value in the row', function () use ($connection, $columns) {
	$types = array_map(fn(array $column) => $column[2], $columns);
	Assert::same($types, describe($connection, 'gen_type'));

	$row = createExplorer($connection, [])->table('gen_type')->fetch();
	foreach ($types as $name => $type) {
		Assert::true(match ($type = ltrim($type, '?')) {
			'mixed' => true,
			'resource' => is_resource($row[$name]),
			default => get_debug_type($row[$name]) === $type || is_a($row[$name], $type),
		}, "$name: " . get_debug_type($row[$name]) . " is not $type");
	}
});


test('table without a primary key', function () use ($connection) {
	$connection->query('CREATE TABLE gen_nokey (a INT NOT NULL, b DATE)');
	Assert::same(['a' => 'int', 'b' => '?\DateTimeImmutable'], describe($connection, 'gen_nokey'));
});


test('conventions that expect a primary key everywhere', function () use ($connection) {
	$conventions = new Nette\Database\Conventions\StaticConventions;
	$explorer = createExplorer($connection, ['gen_nokey' => 'App\GenRow'], conventions: $conventions);
	Assert::same(
		['a' => 'int', 'b' => '?\DateTimeImmutable'],
		new EntityGenerator($explorer, getTempDir())->findChanges()[0]->added,
	);
});


test('view', function () use ($connection, $driverName) {
	$connection->query('CREATE VIEW gen_view AS SELECT id, c_int, COUNT(*) AS total FROM gen_type GROUP BY id, c_int');
	$types = describe($connection, 'gen_view');
	Assert::same(['id', 'c_int', 'total'], array_keys($types));
	Assert::same(['int', '?int'], [ltrim($types['id'], '?'), $types['c_int']]);
	Assert::same($driverName === 'sqlite' ? 'mixed' : 'int', ltrim($types['total'], '?'));
});


test('options of the connection are respected', function () use ($driverName) {
	$connection = connectToDB(['newDateTime' => false, 'convertBoolean' => false])->getConnection();
	if ($driverName === 'sqlite') {
		$connection->query('CREATE TABLE gen_type (c_date DATE NOT NULL)');
	}

	$types = describe($connection, 'gen_type');
	Assert::same('\Nette\Utils\DateTime', $types['c_date']);
	Assert::same($driverName === 'mysql' ? 'int' : null, $driverName === 'mysql' ? $types['c_bool'] : null);
});


test('normalizer of the application is respected', function () use ($connection) {
	$connection->setRowNormalizer(fn(array $row, ResultSet $result) => Helpers::normalizeRow($row, $result, CustomDate::class));
	$types = describe($connection, 'gen_type');
	Assert::same('\CustomDate', $types['c_date']);
	Assert::same('int', $types['id']);
});


dropAll($connection);
