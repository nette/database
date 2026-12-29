<?php declare(strict_types=1);

/**
 * Test: bin/database-entities: arguments, output and exit codes.
 */

use Tester\Assert;

require __DIR__ . '/bootstrap.php';


/**
 * Runs the tool in the directory.
 * @return array{int, string, string}  exit code, output, error output
 */
function run(string $dir, string ...$args): array
{
	$ini = php_ini_loaded_file();
	$process = proc_open(
		[PHP_BINARY, ...($ini ? ['-c', $ini] : []), dirname(__DIR__, 2) . '/bin/database-entities', ...$args],
		[1 => ['file', "$dir/stdout", 'w'], 2 => ['file', "$dir/stderr", 'w']],
		$pipes,
		$dir,
	);
	$code = proc_close($process);
	return [$code, file_get_contents("$dir/stdout"), file_get_contents("$dir/stderr")];
}


$dir = createDirectory();
mkdir("$dir/app");
file_put_contents("$dir/explorer.php", strtr(
	<<<'XX'
		<?php
		require '%root%/vendor/autoload.php';
		spl_autoload_register(function (string $class): void {
			if (is_file($file = __DIR__ . '/app/' . basename(strtr($class, '\\', '/')) . '.php')) {
				require $file;
			}
		});

		$connection = new Nette\Database\Connection('sqlite::memory:');
		$connection->query('CREATE TABLE author (id INTEGER PRIMARY KEY, name TEXT NOT NULL, born DATE)');
		$connection->query('CREATE TABLE tag (id INTEGER PRIMARY KEY)');
		$structure = new Nette\Database\Structure($connection, new Nette\Caching\Storages\MemoryStorage);
		return new Nette\Database\Explorer(
			$connection,
			$structure,
			new Nette\Database\Conventions\DiscoveredConventions($structure),
			entityMapping: new Nette\Database\DefaultEntityMapping(['*' => 'App\*Row']),
		);
		XX,
	['%root%' => strtr(dirname(__DIR__, 2), '\\', '/')],
));


test('wrong arguments print the usage', function () use ($dir) {
	foreach ([[], ['--check'], ['explorer.php', 'app', 'other'], ['explorer.php', '--chek']] as $args) {
		[$code, $output, $error] = run($dir, ...$args);
		Assert::same(2, $code);
		Assert::same('', $output);
		Assert::match("Usage: database-entities <explorer> [<directory>] [--check]\n\n%A%", $error);
	}
});


test('--help prints the usage and it is not an error', function () use ($dir) {
	[$code, $output, $error] = run($dir, '--help');
	Assert::same([0, ''], [$code, $error]);
	Assert::match("Usage: database-entities <explorer> [<directory>] [--check]\n\n%A%", $output);
});


test('file that is of no use is an error', function () use ($dir) {
	Assert::same([2, '', "Error: File 'missing.php' does not exist.\n"], run($dir, 'missing.php'));

	foreach (['$connection = null;' => 'does not return anything', 'return new stdClass;' => 'returned stdClass'] as $code => $reason) {
		file_put_contents("$dir/none.php", "<?php $code");
		Assert::same(
			[2, '', "Error: File 'none.php' must return Nette\\Database\\Explorer or Nette\\DI\\Container, but it $reason.\n"],
			run($dir, 'none.php'),
		);
	}

	file_put_contents("$dir/failing.php", "<?php\nthrow new Exception('Cannot connect');");
	[$code, $output, $error] = run($dir, 'failing.php');
	Assert::same([2, ''], [$code, $output]);
	Assert::match('Error: Cannot connect in %a%failing.php:2', $error);
});


test('missing mapping is an error with an advice', function () use ($dir) {
	file_put_contents("$dir/unmapped.php", str_replace("['*' => 'App\\*Row']", '[]', file_get_contents("$dir/explorer.php")));
	[$code, $output, $error] = run($dir, 'unmapped.php');
	Assert::same([2, ''], [$code, $output]);
	Assert::match("Error: The application does not say %a%\n\ndatabase:\n\tmapping:\n\t\ttables: App\\Entity\\*Row\n", $error);
});


test('without a directory only existing classes are updated', function () use ($dir) {
	Assert::same([
		0,
		"All classes match the database.\nTables without a class: 2. Add a directory to the command to create them.\n",
		'',
	], run($dir, 'explorer.php'));

	$code = <<<'XX'
		<?php
		namespace App;

		/**
		 * @property-read ?int $name
		 * @property-read string $nick
		 * @property-read 'a'
		 *    |'b' $kind
		 * @property-read $age
		 */
		class AuthorRow extends \Nette\Database\Table\ActiveRow
		{
		}
		XX;
	file_put_contents("$dir/app/AuthorRow.php", $code);

	Assert::same([
		1,
		"Outdated app/AuthorRow.php: add int \$id, ?\\Nette\\Utils\\DateTime \$born; remove string \$nick, 'a' |'b' \$kind, \$age; change \$name from ?int to string\n"
		. "Outdated: 1, missing: 0. Run the command without --check to write the changes.\n"
		. "Tables without a class: 1. Add a directory to the command to create them.\n",
		'',
	], run($dir, 'explorer.php', '--check'));
	Assert::same($code, file_get_contents("$dir/app/AuthorRow.php"));

	Assert::same([
		0,
		"Updated app/AuthorRow.php: added int \$id, ?\\Nette\\Utils\\DateTime \$born; removed string \$nick, 'a' |'b' \$kind, \$age; changed \$name from ?int to string\n"
		. "Updated: 1, created: 0.\n"
		. "Tables without a class: 1. Add a directory to the command to create them.\n",
		'',
	], run($dir, 'explorer.php'));
});


test('directory is for new classes', function () use ($dir) {
	Assert::same([
		1,
		"Missing app/TagRow.php\nOutdated: 0, missing: 1. Run the command without --check to write the changes.\n",
		'',
	], run($dir, '--check', 'explorer.php', 'app'));
	Assert::false(is_file("$dir/app/TagRow.php"));

	Assert::same([0, "Created app/TagRow.php\nUpdated: 0, created: 1.\n", ''], run($dir, 'explorer.php', 'app'));
	Assert::true(is_file("$dir/app/TagRow.php"));

	Assert::same([0, "All classes match the database.\n", ''], run($dir, 'explorer.php', 'app', '--check'));
});


test('file may return a container', function () use ($dir) {
	file_put_contents("$dir/container.php", <<<'XX'
		<?php
		$explorer = require __DIR__ . '/explorer.php';
		$container = new class extends Nette\DI\Container {
			protected array $wiring = ['Nette\Database\Explorer' => [['explorer']]];
		};
		$container->addService('explorer', $explorer);
		return $container;
		XX);
	Assert::same([0, "All classes match the database.\n", ''], run($dir, 'container.php', 'app'));
});
