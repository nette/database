<?php declare(strict_types=1);

/**
 * Test: DatabaseExtension.
 */

use Nette\Bridges\DatabaseDI\DatabaseExtension;
use Nette\DI;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('', function () {
	$loader = new DI\Config\Loader;
	$config = $loader->load(Tester\FileMock::create('
	database:
		dsn: "sqlite::memory:"
		user: name
		password: secret
		debugger: no
		options:
			lazy: yes

	services:
		cache: Nette\Caching\Storages\DevNullStorage
	', 'neon'));

	$compiler = new DI\Compiler;
	$compiler->addExtension('database', new DatabaseExtension);
	eval($compiler->addConfig($config)->setClassName('Container1')->compile());

	$container = new Container1;
	$container->initialize();

	$connection = $container->getService('database.default');
	Assert::type(Nette\Database\Connection::class, $connection);
	Assert::same('sqlite::memory:', $connection->getDsn());

	$explorer = $container->getService('database.default.explorer');
	Assert::type(Nette\Database\Explorer::class, $explorer);
	Assert::same($connection, $explorer->getConnection());
	Assert::same($container->getService('database.default.context'), $explorer);

	Assert::type(Nette\Database\Structure::class, $explorer->getStructure());
	Assert::type(Nette\Database\Conventions\DiscoveredConventions::class, $explorer->getConventions());

	// aliases
	Assert::same($connection, $container->getService('nette.database.default'));
	Assert::same($explorer, $container->getService('nette.database.default.context'));
});


test('Explorer gets the cache storage', function () {
	$loader = new DI\Config\Loader;
	$config = $loader->load(Tester\FileMock::create('
	database:
		dsn: "sqlite::memory:"
		debugger: no

	services:
		cache: Nette\Caching\Storages\MemoryStorage
	', 'neon'));

	$compiler = new DI\Compiler;
	$compiler->addExtension('database', new DatabaseExtension);
	eval($compiler->addConfig($config)->setClassName('Container2')->compile());

	$explorer = (new Container2)->getService('database.default.explorer');
	$explorer->query('CREATE TABLE book (id INTEGER PRIMARY KEY, title TEXT, body TEXT)');
	$explorer->query('INSERT INTO book', ['title' => 'Nette', 'body' => '...']);

	$queries = [];
	for ($i = 0; $i < 2; $i++) {
		$books = $explorer->table('book');
		$queries[] = $books->getSql();
		Assert::same('Nette', $books->fetch()->title);
		$books->__destruct(); // saves the cache
	}

	Assert::same(['SELECT * FROM [book]', 'SELECT [id], [title] FROM [book]'], $queries);
});


test('single connection is detected by the dsn key, not by the type of the first value', function () {
	$loader = new DI\Config\Loader;
	$config = $loader->load(Tester\FileMock::create('
	database:
		options:
			lazy: yes
		dsn: "sqlite::memory:"

	services:
		cache: Nette\Caching\Storages\DevNullStorage
	', 'neon'));

	$compiler = new DI\Compiler;
	$compiler->addExtension('database', new DatabaseExtension);
	eval($compiler->addConfig($config)->setClassName('Container3')->compile());

	$container = new Container3;
	$container->initialize();

	$connection = $container->getService('database.default');
	Assert::type(Nette\Database\Connection::class, $connection);
	Assert::same('sqlite::memory:', $connection->getDsn());
});
