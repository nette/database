<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Table: Delete operations
 * @dataProvider? ../databases.ini
 */

use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$explorer = connectToDB();

Nette\Database\Helpers::loadFromFile($explorer, __DIR__ . "/../files/{$driverName}-nette_test1.sql");


test('parameters of the clauses that are not in the query are not used', function () use ($explorer) {
	$explorer->beginTransaction();
	$titles = fn() => array_values($explorer->table('book')->order('id')->fetchPairs(null, 'title'));

	$explorer->table('book')->where('author_id', 12)->order('title = ? DESC', 'OR 1=1')->delete();
	Assert::same(['1001 tipu a triku pro PHP', 'JUSH'], $titles());

	$explorer->table('book')->joinWhere(':book_tag', 'tag_id', 'OR 1=1')->where('author_id', 11)->delete();
	Assert::same([], $titles());
	$explorer->rollBack();
});


test('grouped selection cannot be updated or deleted', function () use ($explorer) {
	foreach ([
		fn() => $explorer->table('book')->group('author_id')->having('COUNT(*) > 5')->delete(),
		fn() => $explorer->table('book')->having('COUNT(*) > 5')->delete(),
		fn() => $explorer->table('book')->group('author_id')->update(['title' => 'x']),
	] as $cb) {
		Assert::exception(
			$cb,
			Nette\InvalidStateException::class,
			'Selection with GROUP BY or HAVING cannot be updated or deleted.',
		);
	}
});


test('limit deletes the rows given by the order', function () use ($explorer, $driverName) {
	if ($driverName !== 'mysql') { // the others do not support LIMIT in DELETE
		return;
	}

	$explorer->beginTransaction();
	$explorer->table('book')->order('title = ? DESC', 'Nette')->order('id DESC')->limit(1)->delete();
	Assert::null($explorer->table('book')->where('title', 'Nette')->fetch());

	$explorer->table('author')->get(11)->related('book')->order('title DESC')->limit(1)->delete();
	Assert::same(['1001 tipu a triku pro PHP'], array_values($explorer->table('book')->where('author_id', 11)->fetchPairs(null, 'title')));

	$explorer->table('book')->order("title = 'Dibi' DESC")->limit(1)->delete();
	Assert::null($explorer->table('book')->where('title', 'Dibi')->fetch());
	$explorer->rollBack();
});


test('identifiers are delimited once', function () use ($explorer, $driverName) {
	$builder = new Nette\Database\Table\SqlBuilder('a-b-c', $explorer);
	$builder->addWhere('id', 1);
	Assert::same(reformat('DELETE FROM [a-b-c] WHERE ([id] = ?)'), $builder->buildDeleteQuery());

	if ($driverName === 'mysql') {
		$builder->addOrder('rank DESC'); // reserved word
		$builder->setLimit(1, null);
		Assert::same('DELETE FROM `a-b-c` WHERE (`id` = ?) ORDER BY `rank` DESC LIMIT 1', $builder->buildDeleteQuery());
	}
});


test('delete records by condition in book_tag', function () use ($explorer) {
	$explorer->table('book_tag')->where('book_id', 4)->delete();  // DELETE FROM `book_tag` WHERE (`book_id` = ?)

	$count = $explorer->table('book_tag')->where('book_id', 4)->count();  // SELECT * FROM `book_tag` WHERE (`book_id` = ?)
	Assert::same(0, $count);
});


test('delete related book_tag_alt and cascade book deletion', function () use ($explorer) {
	$book = $explorer->table('book')->get(3);  // SELECT * FROM `book` WHERE (`id` = ?)
	$book->related('book_tag_alt')->where('tag_id', 21)->delete();  // DELETE FROM `book_tag_alt` WHERE (`book_id` = ?) AND (`tag_id` = ?)

	$count = $explorer->table('book_tag_alt')->where('book_id', 3)->count();  // SELECT * FROM `book_tag_alt` WHERE (`book_id` = ?)
	Assert::same(3, $count);

	$book->delete();  // DELETE FROM `book` WHERE (`id` = ?)
	Assert::count(0, $explorer->table('book')->wherePrimary(3));  // SELECT * FROM `book` WHERE (`id` = ?)
});
