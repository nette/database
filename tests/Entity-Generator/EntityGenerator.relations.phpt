<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Tools\EntityGenerator: relations are written only when they can be read.
 * @dataProvider? ../Database/databases.ini
 */

use Nette\Database\Connection;
use Nette\Database\Conventions\StaticConventions;
use Nette\Database\Tools\EntityGenerator;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';

const Mapping = [
	'gen_author' => 'App\AuthorRow',
	'gen_book' => 'App\BookRow',
	'gen_edition' => 'App\EditionRow',
	'gen_review' => 'App\ReviewRow',
];


/** @return array<string, string> */
function findRelations(Nette\Database\Explorer $explorer, string $class): array
{
	foreach (new EntityGenerator($explorer, getTempDir())->findChanges() as $entity) {
		if (basename($entity->file) === "$class.php") {
			return array_filter($entity->added, fn(string $type) => str_ends_with($type, 'Row'));
		}
	}
}


function dropAll(Connection $connection): void
{
	foreach (['letter', 'note', 'review', 'edition', 'book', 'publisher', 'author'] as $table) {
		$connection->query('DROP TABLE IF EXISTS ?name', "gen_$table");
	}
}


$connection = connectToDB()->getConnection();
dropAll($connection);

foreach ([
	'CREATE TABLE gen_author (id INT NOT NULL PRIMARY KEY, code INT NOT NULL UNIQUE)',
	'CREATE TABLE gen_publisher (id INT NOT NULL PRIMARY KEY)',
	'CREATE TABLE gen_book (
		id INT NOT NULL PRIMARY KEY,
		translator_id INT,
		author_id INT NOT NULL,
		coauthor_id INT,
		written_by INT NOT NULL,
		code_id INT NOT NULL,
		publisher_id INT NOT NULL,
		owner VARCHAR(10),
		owner_id INT NOT NULL,
		plain_id INT NOT NULL,
		FOREIGN KEY (translator_id) REFERENCES gen_author (id),
		FOREIGN KEY (author_id) REFERENCES gen_author (id),
		FOREIGN KEY (coauthor_id) REFERENCES gen_author (id),
		FOREIGN KEY (written_by) REFERENCES gen_author (id),
		FOREIGN KEY (code_id) REFERENCES gen_author (code),
		FOREIGN KEY (publisher_id) REFERENCES gen_publisher (id),
		FOREIGN KEY (owner_id) REFERENCES gen_author (id)
	)',
	'CREATE TABLE gen_edition (
		book_id INT NOT NULL,
		number_id INT NOT NULL,
		PRIMARY KEY (book_id, number_id),
		FOREIGN KEY (book_id) REFERENCES gen_book (id)
	)',
	'CREATE TABLE gen_review (
		id INT NOT NULL PRIMARY KEY,
		edition_id INT NOT NULL,
		number_id INT NOT NULL,
		parent_id INT,
		FOREIGN KEY (edition_id, number_id) REFERENCES gen_edition (book_id, number_id),
		FOREIGN KEY (parent_id) REFERENCES gen_review (id)
	)',
] as $query) {
	$connection->query($query);
}


test('foreign key of one column to a primary key gives a relation', function () use ($connection) {
	$explorer = createExplorer($connection, Mapping);
	Assert::same([
		'translator' => '?AuthorRow',
		'author' => 'AuthorRow',
		'coauthor' => '?AuthorRow',
		'publisher' => 'ActiveRow', // the table has no class
	], findRelations($explorer, 'BookRow'));
	Assert::same(['book' => 'BookRow'], findRelations($explorer, 'EditionRow'));
	Assert::same(['parent' => '?ReviewRow'], findRelations($explorer, 'ReviewRow'));
});


test('relation that is written can be read', function () use ($connection) {
	$connection->query('INSERT INTO gen_author (id, code) VALUES (1, 10), (2, 20)');
	$connection->query('INSERT INTO gen_publisher (id) VALUES (1)');
	$connection->query('INSERT INTO gen_book VALUES (1, 2, 1, NULL, 2, 10, 1, NULL, 2, 5)');

	$explorer = createExplorer($connection, Mapping);
	$book = $explorer->table('gen_book')->get(1);
	Assert::same([
		'translator' => 2,
		'author' => 1,
		'coauthor' => null,
		'publisher' => 1,
	], array_map(fn(string $name) => $book->$name?->id, array_combine($names = array_keys(findRelations($explorer, 'BookRow')), $names)));
});


test('name leading through another column is left out', function () use ($connection) {
	$explorer = createExplorer($connection, ['gen_note' => 'App\NoteRow', 'gen_letter' => 'App\LetterRow'] + Mapping);
	$connection->query('CREATE TABLE gen_note (
		author_id INT NOT NULL,
		by_other_author INT NOT NULL,
		FOREIGN KEY (author_id) REFERENCES gen_author (id),
		FOREIGN KEY (by_other_author) REFERENCES gen_author (id)
	)');
	Assert::same(['author' => 'AuthorRow'], findRelations($explorer, 'NoteRow'));

	$connection->query('CREATE TABLE gen_letter (
		author_id INT NOT NULL,
		author INT NOT NULL,
		b_id INT NOT NULL,
		xb INT NOT NULL,
		FOREIGN KEY (author_id) REFERENCES gen_author (id),
		FOREIGN KEY (b_id) REFERENCES gen_author (id),
		FOREIGN KEY (xb) REFERENCES gen_book (id)
	)');
	Assert::same([], findRelations($explorer, 'LetterRow')); // $author is a column, $b leads to a book
});


test('static conventions', function () use ($connection) {
	$explorer = createExplorer($connection, Mapping, conventions: new StaticConventions(table: 'gen_%s'));
	Assert::same([
		'author' => 'AuthorRow',
		'publisher' => 'ActiveRow',
	], findRelations($explorer, 'BookRow'));
});


dropAll($connection);
