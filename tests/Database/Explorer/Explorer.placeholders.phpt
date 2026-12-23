<?php

/**
 * Test: Nette\Database\Table\SqlBuilder: Escaping with SqlLiteral.
 * @dataProvider? ../databases.ini
 */

declare(strict_types=1);

use Nette\Database\SqlLiteral;
use Tester\Assert;

require __DIR__ . '/../connect.inc.php'; // create $connection

Nette\Database\Helpers::loadFromFile($connection, __DIR__ . "/../files/{$driverName}-nette_test1.sql");


test('Leave literals lower-cased, also not-delimiting them is tested.', function () use ($explorer, $driverName) {
	switch ($driverName) {
		case 'mysql':
			$literal = new SqlLiteral('year(now())');
			break;
		case 'pgsql':
			$literal = new SqlLiteral('extract(year from now())::int');
			break;
		case 'sqlite':
			$literal = new SqlLiteral("cast(strftime('%Y', date('now')) as integer)");
			break;
		case 'sqlsrv':
			$literal = new SqlLiteral('year(cast(current_timestamp as datetime))');
			break;
		default:
			Assert::fail("Unsupported driver $driverName");
	}

	$selection = $explorer
		->table('book')
		->select($driverName === 'pgsql' ? '?::text AS col1' : '? AS col1', 'hi there!')
		->select('? AS col2', $literal);

	$row = $selection->fetch();
	Assert::same('hi there!', $row['col1']);
	Assert::same((int) date('Y'), $row['col2']);
});


test('', function () use ($explorer) {
	$bookTagsCount = [];
	$books = $explorer
		->table('book')
		->select('book.title, COUNT(DISTINCT :book_tag.tag_id) AS tagsCount')
		->group('book.title')
		->having('COUNT(DISTINCT :book_tag.tag_id) < ?', 2)
		->order('book.title');

	foreach ($books as $book) {
		$bookTagsCount[$book->title] = $book->tagsCount;
	}

	Assert::same([
		'JUSH' => 1,
		'Nette' => 1,
	], $bookTagsCount);
});


test('', function () use ($explorer, $driverName) {
	if ($driverName === 'mysql') {
		$authors = [];
		$selection = $explorer->table('author')->order('FIELD(name, ?)', ['Jakub Vrana', 'David Grudl', 'Geek']);
		foreach ($selection as $author) {
			$authors[] = $author->name;
		}

		Assert::same(['Jakub Vrana', 'David Grudl', 'Geek'], $authors);
	}
});


test('Test placeholder for GroupedSelection', function () use ($explorer, $driverName) {
	if ($driverName === 'sqlsrv') { // This syntax is not supported on SQL Server
		return;
	}

	$books = $explorer->table('author')->get(11)->related('book')->order('title = ? DESC', 'Test');
	foreach ($books as $book) {
	}

	$books = $explorer->table('author')->get(11)->related('book')->select('SUBSTR(title, ?)', 3);
	foreach ($books as $book) {
	}
});


test('SqlLiteral as a clause', function () use ($explorer) {
	Assert::same(4, $explorer->table('book')->select(new SqlLiteral('COUNT(*) AS cnt'))->fetch()->cnt);
	Assert::same(5, $explorer->table('book')->select(new SqlLiteral('COUNT(*) + ? AS cnt'), 1)->fetch()->cnt);

	$books = $explorer->table('book')->select('id');
	$books->getSqlBuilder()->addOrder(new SqlLiteral('id DESC'));
	Assert::same([4, 3, 2, 1], array_values($books->fetchPairs(null, 'id')));
});


test('parameter without a placeholder never becomes SQL', function () use ($explorer) {
	$books = $explorer->table('book')->select('author_id')->group('author_id')->having('COUNT(*) >', 1);
	Assert::same([11, 12], array_values($books->order('author_id')->fetchPairs(null, 'author_id')));

	$evil = '9 UNION SELECT id FROM author';
	Assert::same(
		reformat('SELECT 1 = ? FROM [book] GROUP BY 2 = ? HAVING COUNT(*) > ? ORDER BY 3 = ?'),
		$explorer->table('book')->select('1 =', $evil)->group('2 =', $evil)->having('COUNT(*) >', $evil)->order('3 =', $evil)->getSql()
	);

	foreach (["'?' !=" => "'?' != ?", '"?" !=' => '"?" != ?', '1 /* ? */ !=' => '1 /* ? */ != ?', "1 -- ?\n !=" => "1 -- ?\n != ?"] as $having => $expected) {
		Assert::contains("HAVING $expected", $explorer->table('book')->select('1')->group('id')->having($having, $evil)->getSql());
	}
});


test('more parameters than placeholders are refused', function () use ($explorer) {
	foreach ([
		['select', 'id + ?', 1, 'evil'],
		['order', 'id +', 1, 'evil'],
		['group', 'id', 1, 'evil'],
		['having', 'COUNT(*) >', 1, 'OR 1=1'],
		['having', "'?' = ?", 1, 'OR 1=1'],
		['having', 'id > 1 -- comment', "\nOR 1=1"],
		['having', 'id > 1 /* comment', '*/ OR 1=1'],
		['where', 'id > 1 -- comment', "\n) OR (1=1"],
		['where', "id = ? -- ?\n", 1, 'OR 1=1'],
		['where', "'?' = title AND id", 'OR 1=1'],
	] as $args) {
		Assert::exception(function () use ($explorer, $args) {
			$explorer->table('book')->{array_shift($args)}(...$args);
		}, Nette\InvalidArgumentException::class, 'Argument count does not match placeholder count.');
	}
});


test('pathological inputs', function () use ($explorer) {
	foreach (["'", "'a", '"', '/*', '/* ', '--', "-- \n", '?', "'?", '/*?'] as $fragment) {
		$sql = str_repeat($fragment, 10000) . "*/\n";
		Assert::contains($sql, $explorer->table('book')->order($sql, 1)->getSqlBuilder()->getOrder()[0]);
	}
});
