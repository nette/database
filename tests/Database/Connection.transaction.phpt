<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Connection transaction methods.
 * @dataProvider? databases.ini
 */

use Nette\Database\Explorer;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';

$connection = connectToDB();
Nette\Database\Helpers::loadFromFile($connection, __DIR__ . "/files/{$driverName}-nette_test1.sql");


test('rolls back transaction after manual control', function () use ($connection) {
	$connection->beginTransaction();
	$connection->query('DELETE FROM book');
	$connection->rollBack();

	Assert::same(3, $connection->fetchField('SELECT id FROM book WHERE id = ', 3));
});


test('rolls back transaction on exception', function () use ($connection) {
	Assert::exception(
		fn() => $connection->transaction(function (Explorer $connection) {
			$connection->query('DELETE FROM book');
			throw new Exception('my exception');
		}),
		Throwable::class,
		'my exception',
	);

	Assert::same(3, $connection->fetchField('SELECT id FROM book WHERE id = ', 3));
});


test('commits transaction successfully', function () use ($connection) {
	$connection->beginTransaction();
	$connection->query('DELETE FROM book');
	$connection->commit();

	Assert::null($connection->fetchField('SELECT id FROM book WHERE id = ', 3));
});


test('failed commit() does not keep the next transaction from starting', function () use ($connection) {
	$base = $connection->fetchField('SELECT COUNT(*) FROM author');

	$connection->beginTransaction();
	try {
		$connection->query('ROLLBACK'); // ends the server-side transaction behind the wrapper's back
	} catch (Nette\Database\DriverException) {
		// some drivers (sqlsrv) complain right away, the transaction is gone either way
	}
	Assert::exception(
		fn() => $connection->commit(),
		Nette\Database\DriverException::class,
	);

	$connection->beginTransaction();
	$connection->query('INSERT INTO author', [
		'name' => 'A',
		'web' => '',
	]);
	$connection->rollBack();

	Assert::same($base, $connection->fetchField('SELECT COUNT(*) FROM author'));
});


test('nested transaction() call fail', function () use ($connection) {
	$base = (int) $connection->query('SELECT COUNT(*) AS cnt FROM author')->fetchField();

	Assert::exception(
		fn() => $connection->transaction(function (Explorer $connection) {
			$connection->query('INSERT INTO author', [
				'name' => 'A',
				'web' => '',
			]);

			$connection->transaction(function (Explorer $connection2) {
				$connection2->query('INSERT INTO author', [
					'name' => 'B',
					'web' => '',
				]);
				throw new Exception('my exception');
			});
		}),
		Throwable::class,
		'my exception',
	);

	Assert::same(0, $connection->query('SELECT COUNT(*) AS cnt FROM author')->fetchField() - $base);
});


test('nested transaction() call success', function () use ($connection) {
	$base = (int) $connection->query('SELECT COUNT(*) AS cnt FROM author')->fetchField();

	$connection->transaction(function (Explorer $connection) {
		$connection->query('INSERT INTO author', [
			'name' => 'A',
			'web' => '',
		]);

		$connection->transaction(fn() => $connection->query('INSERT INTO author', [
			'name' => 'B',
			'web' => '',
		]));
	});

	Assert::same(2, $connection->query('SELECT COUNT(*) AS cnt FROM author')->fetchField() - $base);
});


test('beginTransaction(), commit() & rollBack() calls are forbidden in transaction()', function () use ($connection) {
	Assert::exception(
		fn() => $connection->transaction(fn() => $connection->beginTransaction()),
		LogicException::class,
		Explorer::class . '::beginTransaction() call is forbidden inside a transaction() callback',
	);

	Assert::exception(
		fn() => $connection->transaction(fn() => $connection->commit()),
		LogicException::class,
		Explorer::class . '::commit() call is forbidden inside a transaction() callback',
	);

	Assert::exception(
		fn() => $connection->transaction(fn() => $connection->rollBack()),
		LogicException::class,
		Explorer::class . '::rollBack() call is forbidden inside a transaction() callback',
	);
});


test('failed COMMIT rolls the transaction back', function () {
	$connection = new Connection('sqlite::memory:');
	$connection->query('PRAGMA foreign_keys = ON');
	$connection->query('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
	$connection->query('CREATE TABLE child (parent_id INTEGER REFERENCES parent(id) DEFERRABLE INITIALLY DEFERRED)');

	Assert::exception(
		fn() => $connection->transaction(fn() => $connection->query('INSERT INTO child VALUES (1)')),
		Nette\Database\ForeignKeyConstraintViolationException::class,
		'%a%FOREIGN KEY constraint failed',
	);
	Assert::false($connection->getPdo()->inTransaction());
	Assert::same(0, $connection->fetchField('SELECT COUNT(*) FROM child'));
});


test('failed ROLLBACK does not mask the original exception', function () use ($connection) {
	Assert::exception(
		fn() => $connection->transaction(function (Connection $connection) {
			try {
				$connection->query('ROLLBACK'); // ends the server-side transaction behind the wrapper's back
			} catch (Nette\Database\DriverException) {
				// some drivers (sqlsrv) complain right away, the transaction is gone either way
			}

			throw new RuntimeException('original exception');
		}),
		RuntimeException::class,
		'original exception',
	);
});


test('isInTransaction() reflects both transaction() and manual control', function () use ($connection) {
	Assert::false($connection->isInTransaction());

	$connection->transaction(function (Connection $connection) {
		Assert::true($connection->isInTransaction());
		$connection->transaction(
			fn() => Assert::true($connection->isInTransaction()), // nested
		);
	});
	Assert::false($connection->isInTransaction());

	$connection->beginTransaction();
	Assert::true($connection->isInTransaction());
	$connection->rollBack();
	Assert::false($connection->isInTransaction());
});
