<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Tools\EntityGenerator: update of existing classes.
 */

use Nette\Database\Connection;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';

const AuthorComment = "/**\n * @property-read int \$id\n * @property-read string \$name\n */\n";


function createLibrary(): Connection
{
	return createDatabase(
		'CREATE TABLE author (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
		'CREATE TABLE book (
			id INTEGER PRIMARY KEY,
			title TEXT NOT NULL,
			subtitle TEXT,
			price REAL NOT NULL,
			printed_at DATETIME,
			author_id INTEGER NOT NULL REFERENCES author (id),
			reviewer_id INTEGER REFERENCES author (id)
		)',
	);
}


test('missing lines are added in the order of the columns, everything else stays', function () {
	$code = <<<'XX'
		<?php declare(strict_types=1);

		namespace App;

		use Nette\Database\Table;


		/**
		 * Book in the library.
		 *
		 * @property-read string $title  as printed on the cover
		 * @property-read ?\DateTimeImmutable $printed_at
		 * @property-read ?Table\ActiveRow $reviewer
		 *
		 * @method string getTitle()
		 */
		final class BookRow extends Table\ActiveRow
		{
			/** @return string */
			public function getName() { return   $this->title; }
		}
		XX;

	checkUpdate(createLibrary(), $code, [
		' * @property-read string $title ' => " * @property-read int \$id\n * @property-read string \$title ",
		' * @property-read ?\DateTimeImmutable' => " * @property-read ?string \$subtitle\n * @property-read float \$price\n"
			. ' * @property-read ?\DateTimeImmutable',
		" * @property-read ?Table\\ActiveRow \$reviewer\n" => " * @property-read int \$author_id\n * @property-read ?int \$reviewer_id\n"
			. " * @property-read ?Table\\ActiveRow \$reviewer\n * @property-read Table\\ActiveRow \$author\n",
	]);
});


test('comment without properties gets them at the end', function () {
	$code = <<<'XX'
		<?php
		namespace App;

		/**
		 * Writer.
		 */
		class AuthorRow extends \Nette\Database\Table\ActiveRow {}
		XX;

	checkUpdate(createLibrary(), $code, [
		"Writer.\n" => "Writer.\n * @property-read int \$id\n * @property-read string \$name\n",
	]);
});


test('text next to the delimiters of the comment moves only when it is in the way', function () {
	$comments = [
		'/** Writer. */' => "/**\n * Writer.\n * @property-read int \$id\n * @property-read string \$name\n */",
		'/** */' => "/**\n * @property-read int \$id\n * @property-read string \$name\n */",
		"/** @property-read string \$name */" => "/**\n * @property-read int \$id\n * @property-read string \$name\n */",
		"/** @property-read int \$id */" => "/**\n * @property-read int \$id\n * @property-read string \$name\n */",
		"/** Writer.\n */" => "/** Writer.\n * @property-read int \$id\n * @property-read string \$name\n */",
		"/** Writer.\n * @property-read int \$id */" => "/** Writer.\n * @property-read int \$id\n * @property-read string \$name */",
		"/** @property-read string \$name\n * Writer. */" => "/**\n * @property-read int \$id\n * @property-read string \$name\n * Writer. */",
		"/** @property-read int \$id\n * @property-read int \$name */" => "/** @property-read int \$id\n * @property-read string \$name */",
		"/** @property-read int \$age\n * @property-read int \$id\n * @property-read string \$name */"
			=> "/**\n * @property-read int \$id\n * @property-read string \$name */",
	];

	foreach ($comments as $old => $new) {
		$code = "<?php\nnamespace App;\n$old\nclass AuthorRow extends \\Nette\\Database\\Table\\ActiveRow {}\n";
		checkUpdate(createLibrary(), $code, [$old => $new]);
	}
});


test('type changes in place even in a comment on a single line', function () {
	checkUpdate(
		createDatabase('CREATE TABLE tag (name TEXT NOT NULL)'),
		"<?php\nnamespace App;\n/** @property-read int \$name */\nclass TagRow extends \\Nette\\Database\\Table\\ActiveRow {}\n",
		['int' => 'string'],
	);
});


test('class without a comment gets one before its attributes and modifiers', function () {
	$code = <<<'XX'
		<?php
		namespace App {
			// used by the class
			#[\Attribute]
			class Flag { public function __construct(array $flags) {} }

			$name = Flag::class;

			// the author
			#[Flag(['a' => [1, 2]])] #[\AllowDynamicProperties]
			// and its modifiers
			abstract class AuthorRow extends \Nette\Database\Table\ActiveRow
			{
			}
		}
		XX;

	checkUpdate(createLibrary(), $code, [
		"\t// the author\n" => "\t// the author\n\t/**\n\t * @property-read int \$id\n\t * @property-read string \$name\n\t */\n",
	]);
});


test('comment of the class is found among other comments', function () {
	$code = <<<'XX'
		<?php
		/** File */
		namespace App;
		/** Constant */
		const Id = 1;

		/** Other class */
		#[\Deprecated] function foo() {}
		/**
		 * Writer.
		 */
		#[\AllowDynamicProperties]
		final /* class AuthorRow */ class AuthorRow extends \Nette\Database\Table\ActiveRow
		{
			/** @property-read int $foo */
			const Bar = 1;
		}
		XX;

	checkUpdate(createLibrary(), $code, [
		"Writer.\n" => "Writer.\n * @property-read int \$id\n * @property-read string \$name\n",
	]);
});


test('line endings, indentation, white space and encoding are preserved', function () {
	$code = "<?php\r\nnamespace App {\r\n    /**\r\n     * \xE8e\xB9tina  \r\n     * @property-read  int\t\$id \t\r\n     */  \r\n"
		. "    class AuthorRow extends \\Nette\\Database\\Table\\ActiveRow {}\n\n}\r\n\r\n\t";

	Assert::same(
		str_replace("\$id \t\r\n", "\$id \t\r\n     * @property-read string \$name\r\n", $code),
		updateFile(createLibrary(), $code),
	);
});


test('line that is neither a column nor a relation is removed including its continuation', function () {
	$code = <<<'XX'
		<?php
		namespace App;

		/**
		 * @property-read int $id
		 * @property-read ?string $nick  was used
		 *    for signing
		 * @property-read value-of<Status> $status
		 *
		 * Writer.
		 * @property-read string $name  full
		 *    name
		 * @property $email
		 */
		class AuthorRow extends \Nette\Database\Table\ActiveRow {}
		XX;

	checkUpdate(createLibrary(), $code, [
		" * @property-read ?string \$nick  was used\n *    for signing\n * @property-read value-of<Status> \$status\n" => '',
		" * @property \$email\n" => '',
	]);
});


test('new lines take the place of the old ones even when none of them remains', function () {
	$code = <<<'XX'
		<?php
		namespace App;

		/**
		 * Tag.
		 * @property-read int $id
		 * @property-read string $title
		 *
		 * @deprecated
		 */
		class TagRow extends \Nette\Database\Table\ActiveRow {}
		XX;

	checkUpdate(createDatabase('CREATE TABLE tag (name TEXT NOT NULL)'), $code, [
		" * @property-read int \$id\n * @property-read string \$title\n" => " * @property-read string \$name\n",
	]);
});


test('unknown lines stay in a class with its own __get()', function () {
	$code = <<<'XX'
		<?php
		namespace App;

		class BaseRow extends \Nette\Database\Table\ActiveRow
		{
			public function &__get(string $key): mixed { return parent::__get($key); }
		}

		/**
		 * @property-read int $id
		 * @property-read string $name
		 * @property-read string $initials
		 */
		class AuthorRow extends BaseRow {}
		XX;

	checkUpdate(createLibrary(), $code, []);
});


test('relation found by the conventions under another name stays, a dropped column does not turn into it', function () {
	$code = <<<'XX'
		<?php
		namespace App;

		class AuthorRow extends \Nette\Database\Table\ActiveRow {}

		/**
		 * @property-read int $id
		 * @property-read string $title
		 * @property-read ?string $subtitle
		 * @property-read float $price
		 * @property-read ?\DateTimeImmutable $printed_at
		 * @property-read int $author_id
		 * @property-read ?int $reviewer_id
		 * @property-read AuthorRow $review
		 * @property-read Reviewer&Critic $reviewe
		 * @property-read string $auth
		 * @property-read AuthorRow $author
		 * @property-read ?AuthorRow $reviewer
		 */
		class BookRow extends \Nette\Database\Table\ActiveRow {}
		XX;

	checkUpdate(createLibrary(), $code, [
		'class AuthorRow' => AuthorComment . 'class AuthorRow',
		"AuthorRow \$review\n" => "?AuthorRow \$review\n",
		'Reviewer&Critic' => '(Reviewer&Critic)|null',
		" * @property-read string \$auth\n" => '',
	]);
});


test('type written by the generator is replaced in the notation of the line', function () {
	$code = <<<'XX'
		<?php
		namespace App;

		use DateInterval as Interval;
		use Nette\Database\Table\ActiveRow;
		use Nette\Utils;

		class AuthorRow extends ActiveRow {}

		/**
		 * @property-read null|string $id
		 * @property-read mixed $title  text
		 * @property-read Interval|null $subtitle
		 * @property-read INT $price
		 * @property-read Utils\DateTime | null $printed_at
		 * @property $author_id
		 * @property-read bool $reviewer_id
		 * @property-read \Nette\Database\Table\ActiveRow|null $author
		 * @property-read string $reviewer
		 */
		class BookRow extends ActiveRow {}
		XX;

	checkUpdate(createLibrary(), $code, [
		'class AuthorRow' => AuthorComment . 'class AuthorRow',
		'null|string $id' => 'int $id',
		'mixed $title' => 'string $title',
		'Interval|null' => 'string|null',
		'INT $price' => 'float $price',
		'Utils\DateTime | null' => '\DateTimeImmutable | null',
		'@property $author_id' => '@property int $author_id',
		'bool $reviewer_id' => '?int $reviewer_id',
		'\Nette\Database\Table\ActiveRow|null' => 'AuthorRow',
		'string $reviewer' => '?AuthorRow $reviewer',
	]);
});


test('type equal to that of the database stays as it is written', function () {
	$code = <<<'XX'
		<?php
		namespace App;

		use DateTimeImmutable;
		use Nette\Database\Table;

		/**
		 * @property-read int $id
		 * @property-read String $title
		 * @property-read null|string $subtitle
		 * @property-read float $price
		 * @property-read DateTimeImmutable|null $printed_at
		 * @property-read int $author_id
		 * @property-read ?int $reviewer_id
		 * @property-read \Nette\Database\Table\ActiveRow $author
		 * @property-read Table\ActiveRow|null $reviewer
		 */
		class BookRow extends Table\ActiveRow {}
		XX;

	checkUpdate(createLibrary(), $code, []);
});


test('only nullability changes in a type chosen by a person', function () {
	$code = <<<'XX'
		<?php
		namespace App;

		/**
		 * @property-read positive-int|null $id
		 * @property-read ?value-of<Title> $title
		 * @property-read Subtitle::* $subtitle
		 * @property-read 1.5|null|2.5 $price
		 * @property-read \DateTimeInterface $printed_at
		 * @property-read int<1, max> $author_id
		 * @property-read 1|2 $reviewer_id
		 * @property-read ?object{name: string|null} $author
		 * @property-read Reviewer $reviewer
		 */
		class BookRow extends \Nette\Database\Table\ActiveRow {}
		XX;

	checkUpdate(createLibrary(), $code, [
		'positive-int|null' => 'positive-int',
		'?value-of<Title>' => 'value-of<Title>',
		'Subtitle::*' => '?Subtitle::*',
		'1.5|null|2.5' => '1.5|2.5',
		'\DateTimeInterface' => '?\DateTimeInterface',
		'1|2' => '1|2|null',
		'?object{' => 'object{',
		'Reviewer $reviewer' => '?Reviewer $reviewer',
	]);
});


test('class of the same name in another namespace is not mistaken for the one in the database', function () {
	$code = <<<'XX'
		<?php
		namespace App;

		use App\Other\AuthorRow;
		use Nette\Database\Table\ActiveRow;

		/**
		 * @property-read int $id
		 * @property-read string $title
		 * @property-read ?string $subtitle
		 * @property-read float $price
		 * @property-read ?DateTimeImmutable $printed_at
		 * @property-read int $author_id
		 * @property-read ?int $reviewer_id
		 * @property-read AuthorRow $author
		 */
		class BookRow extends ActiveRow {}

		namespace App\Other;

		/** @property-read string $secret */
		class AuthorRow extends \Nette\Database\Table\ActiveRow {}

		XX;

	checkUpdate(createLibrary(), $code, [
		" * @property-read AuthorRow \$author\n" => " * @property-read ActiveRow \$author\n * @property-read ?ActiveRow \$reviewer\n",
	]);

	checkUpdate(
		createDatabase(
			'CREATE TABLE writer (id INTEGER PRIMARY KEY)',
			'CREATE TABLE letter (writer_id INTEGER NOT NULL REFERENCES writer (id))',
		),
		<<<'XX'
			<?php
			namespace App;
			use App\Other\WriterRow;
			class LetterRow extends \Nette\Database\Table\ActiveRow {}

			namespace App;
			/** @property-read int $id */
			class WriterRow extends \Nette\Database\Table\ActiveRow {}
			XX,
		[
			'class LetterRow' => "/**\n * @property-read int \$writer_id\n * @property-read \\App\\WriterRow \$writer\n */\nclass LetterRow",
		],
	);
});


test('declared property is skipped, whether it has a line or not', function () {
	$code = <<<'XX'
		<?php
		namespace App;

		trait Named { public string $name { get => $this->column('name'); } }

		/**
		 * @property-read string $id
		 */
		class AuthorRow extends \Nette\Database\Table\ActiveRow
		{
			use Named;

			public int $id { get => $this->column('id'); }
		}
		XX;

	checkUpdate(createLibrary(), $code, []);
});


test('column of the same name as a private property of ActiveRow is not skipped', function () {
	checkUpdate(
		createDatabase('CREATE TABLE file (data TEXT, [table] TEXT)'),
		"<?php\nnamespace App;\nclass FileRow extends \\Nette\\Database\\Table\\ActiveRow {}\n",
		['class' => "/**\n * @property-read ?string \$data\n * @property-read ?string \$table\n */\nclass"],
	);
});


test('column with a name that is not valid in PHP is left out', function () {
	checkUpdate(
		createDatabase('CREATE TABLE file ([2fa] TEXT, [first name] TEXT, [jméno] TEXT, [a-b] TEXT, [1] TEXT)'),
		"<?php\nnamespace App;\nclass FileRow extends \\Nette\\Database\\Table\\ActiveRow {}\n",
		['class' => "/**\n * @property-read ?string \$jméno\n */\nclass"],
	);
});


test('type chosen for a column whose type is unknown stays', function () {
	checkUpdate(
		createDatabase(
			'CREATE TABLE book (price REAL)',
			'CREATE VIEW stats AS SELECT count(*) AS books, sum(price) AS price FROM book',
		),
		<<<'XX'
			<?php
			namespace App;

			/**
			 * @property-read int $books
			 */
			class StatsRow extends \Nette\Database\Table\ActiveRow {}
			XX,
		["\$books\n" => "\$books\n * @property-read mixed \$price\n"],
	);
});


test('with camelCase a line in either spelling belongs to the column', function () {
	checkUpdate(
		createDatabase(
			'CREATE TABLE author (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
			'CREATE TABLE visit (
				author_id INTEGER NOT NULL REFERENCES author (id),
				traffic_source_id INTEGER REFERENCES author (id),
				first_name TEXT,
				created_at DATETIME NOT NULL
			)',
		),
		<<<'XX'
			<?php
			namespace App;

			class AuthorRow extends \Nette\Database\Table\ActiveRow {}

			/**
			 * @property-read int $authorId
			 * @property-read value-of<Source> $traffic_source_id
			 * @property-read AuthorRow $author
			 * @property-read ?string $lastName
			 */
			class VisitRow extends \Nette\Database\Table\ActiveRow
			{
				public ?string $firstName { get => $this->column('first_name'); }
			}
			XX,
		[
			'class AuthorRow' => AuthorComment . 'class AuthorRow',
			'value-of<Source> $traffic_source_id' => "?value-of<Source> \$traffic_source_id\n * @property-read \\DateTimeImmutable \$createdAt",
			"AuthorRow \$author\n" => "AuthorRow \$author\n * @property-read ?AuthorRow \$trafficSource\n",
			" * @property-read ?string \$lastName\n" => '',
		],
		camelCase: true,
	);
});


test('two classes in one file are both updated', function () {
	checkUpdate(
		createDatabase('CREATE TABLE a (x INT)', 'CREATE TABLE b (y TEXT)'),
		<<<'XX'
			<?php
			namespace App;

			class BRow extends \Nette\Database\Table\ActiveRow {}
			class ARow extends \Nette\Database\Table\ActiveRow {}
			XX,
		[
			'class ARow' => "/**\n * @property-read ?int \$x\n */\nclass ARow",
			'class BRow' => "/**\n * @property-read ?string \$y\n */\nclass BRow",
		],
	);
});
