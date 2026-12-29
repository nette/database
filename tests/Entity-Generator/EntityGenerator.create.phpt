<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Tools\EntityGenerator: creation of classes and errors.
 */

use Nette\Database\Connection;
use Nette\Database\Tools\EntityGenerator;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';

const LibrarySql = [
	'CREATE TABLE author (id INTEGER PRIMARY KEY, name TEXT NOT NULL, born DATE)',
	'CREATE TABLE book (id INTEGER PRIMARY KEY, author_id INTEGER NOT NULL REFERENCES author (id), editor_id INTEGER REFERENCES author (id))',
];

$dir = createDirectory();
spl_autoload_register(function (string $class) use ($dir): void {
	if (is_file($file = $dir . '/' . strtr($class, '\\', '/') . '.php')) {
		require $file;
	}
});


/** @return list<string> */
function getFiles(array $changes): array
{
	return array_map(fn($entity) => strtr($entity->file, '\\', '/'), $changes);
}


test('new classes describe columns and relations, also to each other', function () use ($dir) {
	$generator = new EntityGenerator(createExplorer(createDatabase(...LibrarySql), ['*' => 'One\*Row']), "$dir/One/");
	Assert::same(['One\AuthorRow', 'One\BookRow'], $generator->findMissingClasses());

	$changes = $generator->findChanges();
	Assert::same(["$dir/One/AuthorRow.php", "$dir/One/BookRow.php"], array_column($changes, 'file'));
	Assert::same([true, true], array_column($changes, 'new'));
	Assert::false(is_dir("$dir/One")); // nothing is written yet
	foreach ($changes as $entity) {
		$entity->save();
	}

	Assert::same(
		str_replace("\r\n", "\n", <<<'XX'
			<?php declare(strict_types=1);

			namespace One;

			use Nette\Database\Table\ActiveRow;


			/**
			 * @property-read int $id
			 * @property-read string $name
			 * @property-read ?\DateTimeImmutable $born
			 */
			final class AuthorRow extends ActiveRow
			{
			}

			XX),
		file_get_contents("$dir/One/AuthorRow.php"),
	);
	Assert::match(
		<<<'XX'
			<?php declare(strict_types=1);

			namespace One;

			use Nette\Database\Table\ActiveRow;


			/**
			 * @property-read int $id
			 * @property-read int $author_id
			 * @property-read ?int $editor_id
			 * @property-read AuthorRow $author
			 * @property-read ?AuthorRow $editor
			 */
			final class BookRow extends ActiveRow
			{
			}

			XX,
		file_get_contents("$dir/One/BookRow.php"),
	);

	Assert::same([], $generator->findMissingClasses());
	Assert::same([], $generator->findChanges());
});


test('without a directory missing classes are left out and relations lead to ActiveRow', function () use ($dir) {
	mkdir("$dir/Two");
	file_put_contents("$dir/Two/BookRow.php", "<?php\nnamespace Two;\nclass BookRow extends \\Nette\\Database\\Table\\ActiveRow {}\n");
	$generator = new EntityGenerator(createExplorer(createDatabase(...LibrarySql), ['*' => 'Two\*Row']));
	$changes = $generator->findChanges();
	Assert::same([false], array_column($changes, 'new'));
	Assert::same([
		'id' => 'int',
		'author_id' => 'int',
		'editor_id' => '?int',
		'author' => '\Nette\Database\Table\ActiveRow',
		'editor' => '?\Nette\Database\Table\ActiveRow',
	], $changes[0]->added);
	Assert::same(['Two\AuthorRow'], $generator->findMissingClasses());
});


test('new class goes next to other classes of its namespace', function () use ($dir) {
	mkdir("$dir/Three/Forum", recursive: true);
	file_put_contents(
		"$dir/Three/Forum/AuthorRow.php",
		"<?php\nnamespace Three\\Forum;\nclass AuthorRow extends \\Nette\\Database\\Table\\ActiveRow {}\n",
	);
	$mapping = ['forum_*' => 'Three\Forum\*Row', '*' => 'Three\*Row'];
	$explorer = createExplorer(
		createDatabase('CREATE TABLE forum_author (id INT)', 'CREATE TABLE forum_post (id INT)', 'CREATE TABLE post (id INT)'),
		$mapping,
	);
	Assert::same(
		["$dir/Three/Forum/AuthorRow.php", "$dir/Three/Forum/PostRow.php", "$dir/Three/PostRow.php"],
		getFiles(new EntityGenerator($explorer, "$dir/Three")->findChanges()),
	);
});


test('new class goes to the given directory when at least one class of its namespace is there', function () use ($dir) {
	mkdir("$dir/Seven/Other", recursive: true);
	foreach (['Other/AuthorRow', 'PostRow'] as $name) {
		$code = 'namespace Seven; class ' . basename($name) . ' extends \Nette\Database\Table\ActiveRow {}';
		file_put_contents("$dir/Seven/$name.php", "<?php\n$code\n");
		require "$dir/Seven/$name.php";
	}

	$explorer = createExplorer(
		createDatabase('CREATE TABLE author (id INT)', 'CREATE TABLE post (id INT)', 'CREATE TABLE topic (id INT)'),
		['*' => 'Seven\*Row'],
	);
	foreach (["$dir/Seven" => "$dir/Seven", "$dir/Seven/Other" => "$dir/Seven/Other", $dir => "$dir/Seven/Other"] as $given => $expected) {
		Assert::same("$expected/TopicRow.php", getFiles(new EntityGenerator($explorer, $given)->findChanges())[2]);
	}
});


test('class unknown to the autoloader is found in the directory', function () use ($dir) {
	$explorer = createExplorer(createDatabase('CREATE TABLE author (id INTEGER PRIMARY KEY)'), ['*' => 'Eight\*Row']);
	new EntityGenerator($explorer, "$dir/Elsewhere")->findChanges()[0]->save();
	Assert::false(class_exists('Eight\AuthorRow'));

	$explorer->query('ALTER TABLE author ADD name TEXT');
	[$entity] = new EntityGenerator($explorer, "$dir/Elsewhere")->findChanges();
	Assert::false($entity->new);
	Assert::same(['name' => '?string'], $entity->added);
});


test('file that is already taken is never overwritten', function () use ($dir) {
	mkdir("$dir/Four");
	file_put_contents("$dir/Four/AuthorRow.php", '<?php // something else');
	$explorer = createExplorer(createDatabase('CREATE TABLE author (id INT)'), ['*' => 'Unknown\*Row']);
	Assert::exception(
		fn() => new EntityGenerator($explorer, "$dir/Four")->findChanges(),
		Nette\InvalidStateException::class,
		"File '$dir/Four/AuthorRow.php' for class Unknown\\AuthorRow is already taken and the class is not in it."
		. ' Check that the directory belongs to the namespace of the class.',
	);

	$explorer = createExplorer(
		createDatabase('CREATE TABLE a_post (id INT)', 'CREATE TABLE b_post (id INT)'),
		['a_*' => 'A\*Row', 'b_*' => 'B\*Row'],
	);
	Assert::exception(
		fn() => new EntityGenerator($explorer, "$dir/Four")->findChanges(),
		Nette\InvalidStateException::class,
		"File '$dir/Four/PostRow.php' for class B\\PostRow is already taken%a%",
	);
});


test('table without a class of its own is left out', function () use ($dir) {
	$explorer = createExplorer(
		createDatabase(
			'CREATE TABLE author (id INT)',
			'CREATE TABLE migrations (id INT)',
			'CREATE TABLE log_a (id INT)',
			'CREATE TABLE log_b (id INT)',
			'CREATE TABLE [x-y] (id INT)',
			'CREATE TABLE unmapped (id INT)',
		),
		[
			'migrations' => Nette\Database\Table\ActiveRow::class,
			'log_*' => 'Five\LogRow',
			'author' => '\Five\AuthorRow',
			'x-*' => 'Five\x-*Row',
		],
	);
	Assert::same(['Five\AuthorRow'], new EntityGenerator($explorer, $dir)->findMissingClasses());
	Assert::same(['Five\LogRow'], new EntityGenerator($explorer, $dir)->sharedClasses);
	Assert::same(["$dir/AuthorRow.php"], array_column(new EntityGenerator($explorer, $dir)->findChanges(), 'file'));
});


test('class in the global namespace', function () use ($dir) {
	$explorer = createExplorer(createDatabase(...LibrarySql), ['*' => 'Library*Row']);
	[$author, $book] = new EntityGenerator($explorer, $dir)->findChanges();
	Assert::same(['id' => 'int', 'name' => 'string', 'born' => '?DateTimeImmutable'], $author->added);
	Assert::same('LibraryAuthorRow', $book->added['author']);
	Assert::match("<?php declare(strict_types=1);\n\nuse Nette\\Database\\Table\\ActiveRow;\n\n\n/**%A%", $book->getCode());
});


test('structure cached before a migration is not used', function () use ($dir) {
	$explorer = createExplorer(createDatabase(...LibrarySql), ['*' => 'Six\*Row']);
	$explorer->getStructure()->getTables();
	$explorer->query('DROP TABLE book');
	$explorer->query('CREATE TABLE book (writer_id INTEGER REFERENCES author (id), author_id INTEGER)');
	Assert::same(
		['writer_id' => '?int', 'author_id' => '?int', 'writer' => '?AuthorRow'],
		new EntityGenerator($explorer, $dir)->findChanges()[1]->added,
	);
});


testException(
	'class mapped to a table must be a row',
	fn() => new EntityGenerator(createExplorer(createDatabase('CREATE TABLE author (id INT)'), ['*' => 'stdClass']))->findChanges(),
	Nette\InvalidStateException::class,
	"Class stdClass of table 'author' must extend Nette\\Database\\Table\\ActiveRow.",
);


test('mapping of tables is required', function () {
	$message = <<<'XX'
		The application does not say which class belongs to which table. Add a mapping to its configuration:

		database:
			mapping:
				tables: App\Entity\*Row
		XX;
	$connection = createDatabase(...LibrarySql);
	$structure = new Nette\Database\Structure($connection, new Nette\Caching\Storages\MemoryStorage);
	Assert::exception(
		fn() => new EntityGenerator(new Nette\Database\Explorer($connection, $structure)),
		Nette\InvalidStateException::class,
		$message,
	);
	Assert::exception(
		fn() => new EntityGenerator(createExplorer($connection, [], camelCase: true)),
		Nette\InvalidStateException::class,
		$message,
	);
	Assert::same([], new EntityGenerator(createExplorer(new Connection('sqlite::memory:'), ['*' => 'App\*Row']))->findChanges());
});


test('column that cannot be addressed through the mapping is reported', function () {
	Assert::exception(
		fn() => new EntityGenerator(createExplorer(
			createDatabase('CREATE TABLE author (address_2 TEXT)'),
			['*' => 'App\*Row'],
			camelCase: true,
		)),
		Nette\InvalidStateException::class,
		"Column 'author.address_2' cannot be addressed through entity mapping: %a%",
	);
});
