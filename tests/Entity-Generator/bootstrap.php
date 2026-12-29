<?php declare(strict_types=1);

use Nette\Caching\Storages\MemoryStorage;
use Nette\Database\{Connection, Conventions, DefaultEntityMapping, Explorer, Structure};
use Nette\Database\Conventions\DiscoveredConventions;
use Nette\Database\Tools\EntityGenerator;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../tools/entity-generator/EntityGenerator.php';


/** Creates an empty directory for the running test. */
function createDirectory(): string
{
	$dir = strtr(getTempDir(), '\\', '/') . '/tools-' . getmypid();
	Tester\Helpers::purge($dir);
	register_shutdown_function(function () use ($dir): void {
		Tester\Helpers::purge($dir);
		rmdir($dir);
	});
	return $dir;
}


/** @param  array<string, string>  $tables */
function createExplorer(
	Connection $connection,
	array $tables,
	bool $camelCase = false,
	?Conventions $conventions = null,
): Explorer
{
	$storage = new MemoryStorage;
	$structure = new Structure($connection, $storage);
	return new Explorer(
		$connection,
		$structure,
		$conventions ?? new DiscoveredConventions($structure),
		$storage,
		new DefaultEntityMapping($tables, $camelCase),
	);
}


/** Creates a database in memory. */
function createDatabase(string ...$queries): Connection
{
	$connection = new Connection('sqlite::memory:', options: ['newDateTime' => true]);
	foreach ($queries as $query) {
		$connection->query($query);
	}

	return $connection;
}


/**
 * Checks that the update of the file with classes makes just the replacements.
 * @param  array<string, string>  $replacements
 */
function checkUpdate(Connection $connection, string $code, array $replacements, bool $camelCase = false): void
{
	$code = str_replace("\r\n", "\n", $code);
	foreach ($replacements as $old => $_) {
		Assert::contains($old, $code);
	}

	Assert::same(strtr($code, $replacements), updateFile($connection, $code, $camelCase));
}


/** Returns the file with classes after an update. The namespace App is unique for every call, a class can be loaded only once. */
function updateFile(Connection $connection, string $code, bool $camelCase = false): string
{
	static $dir, $counter = 0;
	$dir ??= createDirectory();
	$namespace = 'App' . ++$counter;
	$file = "$dir/$namespace.php";
	file_put_contents($file, str_replace('App', $namespace, $code));
	require $file;

	$explorer = createExplorer($connection, ['*' => $namespace . '\*Row'], $camelCase);
	foreach (new EntityGenerator($explorer)->findChanges() as $entity) {
		$entity->save();
	}

	Assert::same([], new EntityGenerator($explorer)->findChanges(), 'second run changes nothing');
	return str_replace($namespace, 'App', file_get_contents($file));
}
