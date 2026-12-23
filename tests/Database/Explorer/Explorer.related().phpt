<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Table: Related().
 * @dataProvider? ../databases.ini
 */

use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$explorer = connectToDB();
$connection = $explorer->getConnection();

Nette\Database\Helpers::loadFromFile($connection, __DIR__ . "/../files/{$driverName}-nette_test1.sql");


test('various related method usages', function () use ($explorer) {
	$books1 = $books2 = $books3 = [];

	foreach ($explorer->table('author') as $author) {  // SELECT * FROM `author`
		foreach ($author->related('book', 'translator_id') as $book) {  // SELECT * FROM `book` WHERE (`book`.`translator_id` IN (11, 12, 13))
			$books1[$book->title] = $author->name;
		}

		foreach ($author->related('book.author_id') as $book) {  // SELECT * FROM `book` WHERE (`book`.`author_id` IN (11, 12, 13))
			$books2[$book->title] = $author->name;
		}

		foreach ($author->related('book') as $book) {  // SELECT * FROM `book` WHERE (`book`.`author_id` IN (11, 12, 13))
			$books3[$book->title] = $author->name;
		}
	}

	Assert::same([
		'1001 tipu a triku pro PHP' => 'Jakub Vrana',
		'Nette' => 'David Grudl',
		'Dibi' => 'David Grudl',
	], $books1);

	$expectBooks = [
		'1001 tipu a triku pro PHP' => 'Jakub Vrana',
		'JUSH' => 'Jakub Vrana',
		'Nette' => 'David Grudl',
		'Dibi' => 'David Grudl',
	];

	Assert::same($expectBooks, $books2);
	Assert::same($expectBooks, $books3);
});


test('group by multiple columns in relation', function () use ($explorer) {
	$tagsAuthors = [];
	foreach ($explorer->table('tag') as $tag) {
		$bookTags = $tag->related('book_tag')
			->group('book_tag.tag_id, book.author_id, book.author.name')
			->select('book.author_id')
			->order('book.author.name');
		foreach ($bookTags as $bookTag) {
			$tagsAuthors[$tag->name][] = $bookTag->ref('author', 'author_id')->name;
		}
	}

	Assert::same([
		'PHP' => [
			'David Grudl',
			'Jakub Vrana',
		],
		'MySQL' => [
			'David Grudl',
			'Jakub Vrana',
		],
		'JavaScript' => [
			'Jakub Vrana',
		],
	], $tagsAuthors);
});


test('related entry counts with conditions', function () use ($explorer) {
	$counts1 = $counts2 = [];
	foreach ($explorer->table('author')->order('id') as $author) {
		$counts1[] = $author->related('book.author_id')->count('id');
		$counts2[] = $author->related('book.author_id')->where('translator_id', null)->count('id');
	}

	Assert::same([2, 2, 0], $counts1);
	Assert::same([1, 0, 0], $counts2);
});


test('conditional related entry fetching', function () use ($explorer) {
	$author = $explorer->table('author')->get(11);
	$books = $author->related('book')->where('translator_id', 11);
	Assert::same('1001 tipu a triku pro PHP', $books->fetch()->title);
	Assert::null($books->fetch());

	Assert::same('1001 tipu a triku pro PHP', $author->related('book')->fetch()->title);

	Assert::same('JUSH', $author->related('book')->where('translator_id', null)->fetch()->title);
});


test('related() with limit and offset applies the offset for every parent row', function () use ($explorer) {
	$titles = [];
	foreach ($explorer->table('author')->where('id', [11, 12]) as $author) {
		foreach ($author->related('book')->order('book.id')->limit(1, 1) as $book) {
			$titles[] = $book->title;
		}
	}

	Assert::same(['JUSH', 'Dibi'], $titles);
});


test('related() with limit and offset, single parent row', function () use ($explorer) {
	$author = $explorer->table('author')->get(11);
	$books = $author->related('book')->order('book.id')->limit(1, 1);
	Assert::same(['JUSH'], array_values($books->fetchPairs(null, 'title')));
});


test('selection changed after loading does not keep the original rows', function () use ($explorer) {
	$related = function (Closure $cb) use ($explorer): array {
		$res = [];
		foreach ($explorer->table('author')->where('id', [11, 12])->order('id') as $author) {
			$books = $author->related('book');
			Assert::count(2, $books);
			$res[$author->id] = $cb($books);
		}

		return $res;
	};
	$titles = fn($books) => array_values($books->fetchPairs(null, 'title'));

	Assert::same([11 => ['JUSH'], 12 => []], $related(fn($books) => $titles($books->where('title', 'JUSH'))));
	Assert::same([11 => 'JUSH', 12 => null], $related(fn($books) => $books->get(2)?->title));

	$related(function ($books) use ($titles) {
		$original = $titles($books);
		$books->get(3);
		(clone $books)->where('title', 'JUSH')->fetchAll();
		Assert::same($original, $titles($books));
	});
});
