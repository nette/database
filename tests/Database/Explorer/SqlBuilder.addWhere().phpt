<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Table\SqlBuilder: addWhere() and placeholders.
 * @dataProvider? ../databases.ini
 */

use Nette\Database\Drivers\Engine;
use Nette\Database\SqlLiteral;
use Nette\Database\Table\SqlBuilder;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$explorer = connectToDB();
$connection = $explorer->getConnection();

Nette\Database\Helpers::loadFromFile($connection, __DIR__ . "/../files/{$driverName}-nette_test1.sql");


test('combine duplicate where conditions, ignoring repetition', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id ? OR id ?', [1, null]);
	$sqlBuilder->addWhere('id ? OR id ?', [1, null]); // duplicit condition
	Assert::same(reformat('SELECT * FROM [book] WHERE ([id] = ? OR [id] IS NULL)'), $sqlBuilder->buildSelectQuery());
});


test('conditions differing only in binary parameters are not deduplicated', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	Assert::true($sqlBuilder->addWhere('title > ?', "\xC0\x01")); // non-UTF-8 values, json_encode() fails on them
	Assert::true($sqlBuilder->addWhere('title > ?', "\xC0\x02"));
	Assert::same(reformat('SELECT * FROM [book] WHERE ([title] > ?) AND ([title] > ?)'), $sqlBuilder->buildSelectQuery());
	Assert::count(2, $sqlBuilder->getParameters());
});


test('identical WHERE and JOIN conditions are deduplicated independently', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('author', $explorer);
	Assert::true($sqlBuilder->addJoinCondition(':book(translator)', ':book(translator).title ?', 'X'));
	Assert::true($sqlBuilder->addWhere(':book(translator).title ?', 'X')); // same condition in WHERE must still be added
	Assert::false($sqlBuilder->addWhere(':book(translator).title ?', 'X')); // duplicate WHERE
	Assert::false($sqlBuilder->addJoinCondition(':book(translator)', ':book(translator).title ?', 'X')); // duplicate JOIN
	Assert::count(2, $sqlBuilder->getParameters());
});


test('handle named placeholders with mixed conditions', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('?name ?', 'id', 3);
	$sqlBuilder->addWhere('?name = ?', 'number', 4);
	$sqlBuilder->addWhere('?name ?', 'number', null);
	Assert::same(reformat('SELECT * FROM [book] WHERE (?name = ?) AND (?name = ?) AND (?name IS NULL)'), $sqlBuilder->buildSelectQuery());
});


test('apply where condition with subquery selection', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id', $explorer->table('book'));
	Assert::same(reformat('SELECT * FROM [book] WHERE ([id] IN (SELECT [id] FROM [book]))'), $sqlBuilder->buildSelectQuery());
});


test('apply multiple subquery conditions in where clause', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id', $explorer->table('book'));
	$sqlBuilder->addWhere('id', $explorer->table('book_tag')->select('book_id'));
	Assert::same(
		reformat('SELECT * FROM [book] WHERE ([id] IN (SELECT [id] FROM [book])) AND ([id] IN (SELECT [book_id] FROM [book_tag]))'),
		$sqlBuilder->buildSelectQuery(),
	);
});


test('complex where with subqueries and AND operator', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id ? AND id ?', $explorer->table('book')->where('id', 2), $explorer->table('book_tag')->select('book_id'));
	Assert::same(
		reformat('SELECT * FROM [book] WHERE ([id] IN (SELECT [id] FROM [book] WHERE ([id] = ?)) AND [id] IN (SELECT [book_id] FROM [book_tag]))'),
		$sqlBuilder->buildSelectQuery(),
	);
});


test('build where condition with direct values from selection', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$books = $explorer->table('book')->where('id', [1, 2])->fetchPairs('id');
	$sqlBuilder->addWhere('id ?', $books[1]);
	$sqlBuilder->addWhere('id ?', $books[2]);
	Assert::same(reformat([
		'SELECT * FROM [book] WHERE ([id] = ?) AND ([id] = ?)',
	]), $sqlBuilder->buildSelectQuery());
});


test('where with HAVING subquery and parameter handling', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id', $explorer->table('book')->having('COUNT(:book_tag.tag_id) >', 1));
	$schemaSupported = $explorer->getDatabaseEngine()->isSupported(Engine::SupportSchema);
	Assert::same(
		reformat('SELECT * FROM [book] WHERE ([id] IN (SELECT [id] FROM [book] LEFT JOIN ' . ($schemaSupported ? '[public].[book_tag] ' : '') . '[book_tag] ON [book].[id] = [book_tag].[book_id] HAVING COUNT([book_tag].[tag_id]) > ?))'),
		$sqlBuilder->buildSelectQuery(),
	);
	Assert::count(1, $sqlBuilder->getParameters());
});


test('use subquery in IN clause within where condition', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id', $explorer->table('book')->select('id'));
	Assert::same(reformat('SELECT * FROM [book] WHERE ([id] IN (SELECT [id] FROM [book]))'), $sqlBuilder->buildSelectQuery());
});


test('handle null and subquery in OR condition', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id ? OR id ?', null, $explorer->table('book'));
	Assert::same(
		reformat('SELECT * FROM [book] WHERE ([id] IS NULL OR [id] IN (SELECT [id] FROM [book]))'),
		$sqlBuilder->buildSelectQuery(),
	);
});


test('where condition using SQL literal for IN clause', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id IN (?)', new SqlLiteral('1, 2, 3'));
	Assert::same(reformat('SELECT * FROM [book] WHERE ([id] IN (?))'), $sqlBuilder->buildSelectQuery());
});


test('where with mixed operators and array parameter', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id ? OR id ? OR id ?', 1, 'test', [1, 2]);
	Assert::same(reformat('SELECT * FROM [book] WHERE ([id] = ? OR [id] = ? OR [id] IN (?))'), $sqlBuilder->buildSelectQuery());
});



test('mix operators including LIKE and IN in where clause', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id = ? OR id ? OR id IN ? OR id LIKE ? OR id > ?', 1, 2, [1, 2], '%test', 3);
	$sqlBuilder->addWhere('name', 'var');
	$sqlBuilder->addWhere('MAIN', 0); // "IN" is not considered as the operator
	$sqlBuilder->addWhere('id IN (?)', [1, 2]);
	Assert::same(
		reformat('SELECT * FROM [book] WHERE ([id] = ? OR [id] = ? OR [id] IN (?) OR [id] LIKE ? OR [id] > ?) AND ([name] = ?) AND (MAIN = ?) AND ([id] IN (?))'),
		$sqlBuilder->buildSelectQuery(),
	);
});


test('support functions and arithmetic in where expressions', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('FOO(?)', 1);
	$sqlBuilder->addWhere('FOO(id, ?)', 1);
	$sqlBuilder->addWhere('id & ? = ?', 1, 1);
	$sqlBuilder->addWhere('?', 1);
	$sqlBuilder->addWhere('NOT ? OR ?', 1, 1);
	$sqlBuilder->addWhere('? + ? - ? / ? * ? % ?', 1, 1, 1, 1, 1, 1);
	Assert::same(
		reformat('SELECT * FROM [book] WHERE (FOO(?)) AND (FOO([id], ?)) AND ([id] & ? = ?) AND (?) AND (NOT ? OR ?) AND (? + ? - ? / ? * ? % ?)'),
		$sqlBuilder->buildSelectQuery(),
	);
});


test('preserve newline formatting in where clause', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere("\ncol1 ?\nOR col2 ?\n", 1, 1);
	Assert::same(reformat("SELECT * FROM [book] WHERE ([col1] = ?\nOR [col2] = ?)"), $sqlBuilder->buildSelectQuery());
});


test('handle NOT operator with IN and null conditions', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id NOT', [1, 2]);
	$sqlBuilder->addWhere('id NOT', null);
	$sqlBuilder->addWhere('id NOT', $explorer->table('book')->select('id'));
	$sqlBuilder->addWhere('id NOT', 3);
	Assert::same(
		reformat('SELECT * FROM [book] WHERE ([id] NOT IN (?)) AND ([id] IS NOT NULL) AND ([id] NOT IN (SELECT [id] FROM [book])) AND ([id] != ?)'),
		$sqlBuilder->buildSelectQuery(),
	);
});


test('apply composite column IN clause for multiple rows', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book_tag', $explorer);
	$sqlBuilder->addWhere(['book_id', 'tag_id'], [[1, 11], [2, 12]]);
	Assert::same(reformat([
		'sqlite' => 'SELECT * FROM [book_tag] WHERE (([book_id] = ? AND [tag_id] = ?) OR ([book_id] = ? AND [tag_id] = ?))',
		'mysql' => 'SELECT * FROM `book_tag` WHERE ((`book_id` = ? AND `tag_id` = ?) OR (`book_id` = ? AND `tag_id` = ?))',
		'SELECT * FROM [book_tag] WHERE (([book_id], [tag_id]) IN (?))',
	]), $sqlBuilder->buildSelectQuery());
});


test('condition with thousands of placeholders', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere(implode(' OR ', array_fill(0, 10_000, 'id ?')), range(1, 10_000));
	Assert::same(
		reformat('SELECT * FROM [book] WHERE (' . implode(' OR ', array_fill(0, 10_000, '[id] = ?')) . ')'),
		$sqlBuilder->buildSelectQuery(),
	);
	Assert::same(range(1, 10_000), $sqlBuilder->getParameters());
});


test('handle inequality and greater-than operators', function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id <> ? OR id >= ?', 1, 2);
	Assert::same(reformat('SELECT * FROM [book] WHERE ([id] <> ? OR [id] >= ?)'), $sqlBuilder->buildSelectQuery());
});


test('filter records using subquery in where clause', function () use ($explorer) {
	$books = $explorer->table('book')->where(
		'id',
		$explorer->table('book_tag')->select('book_id')->where('tag_id', 21),
	);
	Assert::same(3, $books->count());
});


Assert::exception(
	fn() => $explorer->table('book')->where(
		'id',
		$explorer->table('book_tag')->where('tag_id', 21),
	),
	Nette\InvalidArgumentException::class,
	'Selection argument must have defined a select column.',
);


Assert::exception(function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id ?');
}, Nette\InvalidArgumentException::class, 'Argument count does not match placeholder count.');


Assert::exception(function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id = ?', null);
}, Nette\InvalidArgumentException::class, 'Column operator does not accept null argument.');


Assert::exception(function () use ($explorer) {
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$sqlBuilder->addWhere('id = ?', [1, 2]);
}, Nette\InvalidArgumentException::class, 'Column operator does not accept array argument.');


test('missing primary key triggers selection argument exception', function () use ($driverName, $explorer, $connection) {
	$structure = $explorer->getStructure();
	switch ($driverName) {
		case 'mysql':
			$explorer->query('CREATE INDEX book_tag_unique ON book_tag (book_id, tag_id)');
			$explorer->query('ALTER TABLE book_tag DROP PRIMARY KEY');
			break;
		case 'pgsql':
			$explorer->query('ALTER TABLE book_tag DROP CONSTRAINT "book_tag_pkey"');
			break;
		case 'sqlite':
			// dropping constraint or column is not supported
			$explorer->query('
				CREATE TABLE book_tag_temp (
					book_id INTEGER NOT NULL,
					tag_id INTEGER NOT NULL,
					CONSTRAINT book_tag_tag FOREIGN KEY (tag_id) REFERENCES tag (id),
					CONSTRAINT book_tag_book FOREIGN KEY (book_id) REFERENCES book (id) ON DELETE CASCADE
				)
			');
			$explorer->query('INSERT INTO book_tag_temp SELECT book_id, tag_id FROM book_tag');
			$explorer->query('DROP TABLE book_tag');
			$explorer->query('ALTER TABLE book_tag_temp RENAME TO book_tag');
			break;
		case 'sqlsrv':
			$explorer->query('ALTER TABLE book_tag DROP CONSTRAINT PK_book_tag');
			break;
		default:
			Assert::fail("Unsupported driver $driverName");
	}

	$structure->rebuild();

	$e = Assert::exception(function () use ($explorer) {
		$books = $explorer->table('book')->where(
			'id',
			$explorer->table('book_tag')->where('tag_id', 21),
		);
		$books->fetch();
	}, Nette\InvalidArgumentException::class, 'Selection argument must have defined a select column.');

	Assert::exception(
		fn() => throw $e->getPrevious(),
		LogicException::class,
		"Table 'book_tag' does not have a primary key.",
	);
});


test('empty array does not affect the conditions next to it', function () use ($explorer, $driverName) {
	if ($driverName === 'sqlsrv') { // the generated SQL is not supported on SQL Server
		return;
	}

	foreach ([ // books of the author 11 are 1 and 2
		[['id', []], []],
		[['id NOT', []], [1, 2, 3, 4]],
		[['NOT id', []], [1, 2, 3, 4]],
		[['NOT (id ?)', []], [1, 2, 3, 4]],
		[['TRUE AND id', []], []],
		[['author_id = ? AND id NOT (?)', 11, []], [1, 2]],
		[['id NOT ? AND author_id = ?', [], 11], [1, 2]],
		[['(LOWER(title) != ? AND author_id = ? AND id NOT (?))', 'x', 11, []], [1, 2]],
		[['author_id = ? AND LOWER(title) NOT (?)', 11, []], [1, 2]],
		[['author_id = ? AND NOT id IN (?)', 11, []], [1, 2]],
		[['author_id = ? OR id IN (?)', 11, []], [1, 2]],
		[['author_id = ? OR id NOT (?)', 11, []], [1, 2, 3, 4]],
		[['id IN (?) OR author_id = ? AND id NOT (?)', [4], 11, []], [1, 2, 4]],
	] as [$args, $expected]) {
		$books = $explorer->table('book')->where(...$args)->order('id');
		Assert::same($expected, array_keys($books->fetchPairs('id', 'title')), $books->getSql());
	}
});


test('string equal to the hash of an array is not a duplicate of it', function () use ($explorer) {
	$ids = [1, 2];
	$sqlBuilder = new SqlBuilder('book', $explorer);
	$hash = Assert::with($sqlBuilder, fn() => $this->getConditionHash('0', $ids));

	Assert::true($sqlBuilder->addWhere('author_id', $hash));
	Assert::true($sqlBuilder->addWhere('author_id', $ids));
	Assert::false($sqlBuilder->addWhere('author_id', $ids));
});


test('hash of the query differs by the text of joinWhere()', function () use ($explorer) {
	$getHash = function (string $condition) use ($explorer): string {
		$sqlBuilder = new SqlBuilder('author', $explorer);
		$sqlBuilder->addJoinCondition(':book', $condition, 1);
		return $sqlBuilder->getSelectQueryHash();
	};
	Assert::notSame($getHash(':book.id > ?'), $getHash(':book.id < ?'));
	Assert::same($getHash(':book.id > ?'), $getHash(':book.id > ?'));
});


test('refused condition leaves nothing in the query', function () use ($explorer) {
	$books = $explorer->table('book')->where('id > ?', 0);
	for ($i = 0; $i < 2; $i++) { // it is refused every time
		Assert::exception(
			fn() => $books->where('id BETWEEN ? AND ?', 'UNION SELECT 1', [2]),
			Nette\InvalidArgumentException::class,
			'Column operator does not accept array argument.',
		);
	}

	Assert::same(reformat('SELECT * FROM [book] WHERE ([id] > ?)'), $books->getSql());
	Assert::same([0], $books->getSqlBuilder()->getParameters());
});
