<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Tools;

use Nette;
use Nette\Database\{EntityMapping, Explorer, IStructure, Reflection};
use Nette\Database\Reflection\{Column, Table};
use Nette\Database\Table\ActiveRow;
use Nette\Utils\{Helpers, Validators};
use function count, dirname, in_array, is_resource, is_string, strlen;

require_once __DIR__ . '/DocTag.php';
require_once __DIR__ . '/DocComment.php';
require_once __DIR__ . '/EntityClass.php';
require_once __DIR__ . '/Property.php';


/**
 * Creates row classes and keeps the properties annotated in them in line with the database.
 */
final readonly class EntityGenerator
{
	/** values as PDO returns them, by the type of the column */
	private const SampleValues = [
		IStructure::FIELD_TEXT => '',
		IStructure::FIELD_BINARY => '',
		IStructure::FIELD_BOOL => 1,
		IStructure::FIELD_INTEGER => 1,
		IStructure::FIELD_FLOAT => 1.5,
		IStructure::FIELD_DECIMAL => '1.5',
		IStructure::FIELD_DATE => '2000-01-01',
		IStructure::FIELD_TIME => '12:00:00',
		IStructure::FIELD_DATETIME => '2000-01-01 12:00:00',
		IStructure::FIELD_UNIX_TIMESTAMP => 946_724_400,
		IStructure::FIELD_TIME_INTERVAL => '12:00:00',
	];

	private const MissingMapping = <<<'XX'
		The application does not say which class belongs to which table. Add a mapping to its configuration:

		database:
			mapping:
				tables: App\Entity\*Row
		XX;

	/** @var list<string>  classes of more tables; they are left alone, because they cannot describe any of them */
	public array $sharedClasses;

	/** @var array<string, Table>  class => table */
	private array $tables;
	private EntityMapping $mapping;
	private Reflection $reflection;


	public function __construct(
		private Explorer $explorer,
		/** where to create classes for tables that have none; null means to update only the existing ones */
		private ?string $directory = null,
	) {
		$this->mapping = $explorer->getEntityMapping() ?? throw new Nette\InvalidStateException(self::MissingMapping);
		$explorer->getStructure()->rebuild(); // the cached one may be older than the last migration
		$this->reflection = $explorer->getConnection()->getReflection();
		$classes = $this->findClasses();
		if (!$classes && $this->reflection->tables) {
			throw new Nette\InvalidStateException(self::MissingMapping);
		}

		$shared = array_filter($classes, fn(array $tables) => count($tables) > 1);
		$this->sharedClasses = array_keys($shared);
		$this->tables = array_map(fn(array $tables) => $tables[0], array_diff_key($classes, $shared));
		$this->loadNewClasses();
	}


	/**
	 * Finds classes the tables are mapped to.
	 * @return array<string, non-empty-list<Table>>  class => tables
	 */
	private function findClasses(): array
	{
		$classes = [];
		foreach ($this->reflection->tables as $table) {
			$class = ltrim((string) $this->mapping->getClassName($table->name), '\\');
			if ($class !== ActiveRow::class && Validators::isPhpIdentifier(Helpers::splitClassName($class)[1])) {
				$classes[$class][] = $table;
			}
		}

		ksort($classes);
		return $classes;
	}


	/**
	 * Loads the classes the autoloader does not find, although their files are in place. RobotLoader remembers classes
	 * it did not find, so it would miss those created by the previous run.
	 */
	private function loadNewClasses(): void
	{
		foreach ($this->directory === null ? [] : $this->findMissingClasses() as $class) {
			[$namespace, $name] = Helpers::splitClassName($class);
			$file = $this->findDirectory($namespace) . "/$name.php";
			if (is_file($file)) {
				require_once $file;
			}
		}
	}


	/**
	 * Returns the classes that belong to tables, but do not exist.
	 * @return list<string>
	 */
	public function findMissingClasses(): array
	{
		return array_values(array_filter(array_keys($this->tables), fn(string $class) => !class_exists($class)));
	}


	/**
	 * Compares the classes with the database and returns those that have to be changed or created. Nothing is written
	 * until EntityClass::save() is called on them, in the order they are returned.
	 * @return list<EntityClass>
	 */
	public function findChanges(): array
	{
		$changes = $codes = [];
		foreach ($this->tables as $class => $table) {
			$entity = match (true) {
				class_exists($class) => $this->updateClass($class, $table, $codes),
				$this->directory !== null => $this->createClass($class, $table, $codes),
				default => null,
			};
			if ($entity?->isChanged()) {
				$changes[] = $entity;
				$codes[$entity->file] = $entity->getCode();
			}
		}

		return $changes;
	}


	/**
	 * @param  class-string  $class
	 * @param  array<string, string>  $codes  files changed so far, because a file may contain more classes
	 */
	private function updateClass(string $class, Table $table, array $codes): EntityClass
	{
		if (!is_subclass_of($class, ActiveRow::class)) {
			throw new Nette\InvalidStateException("Class $class of table '$table->name' must extend " . ActiveRow::class . '.');
		}

		$entity = EntityClass::open($class, $codes);
		$reflection = new \ReflectionClass($class);
		$declared = [];
		foreach ($reflection->getProperties() as $property) {
			$declared[$this->mapping->getColumnName($property->name)] = true;
		}

		$properties = array_diff_key($this->describeTable($table), $declared);
		$tags = $obsolete = [];
		foreach ($entity->getProperties() as $tag) {
			$key = $this->mapping->getColumnName((string) $tag->name);
			if (isset($declared[$key])) {
				continue;
			}

			// a name with a type of a column belonged to a dropped one, even if the conventions find a relation for it
			$property = $properties[$key] ?? ($entity->hasColumnType($tag) ? null : $this->createRelation($table, $key));
			if ($property) {
				$entity->updateProperty($tag, $property);
				$tags[$key] ??= $tag;
			} else {
				$obsolete[] = $tag;
			}
		}

		$this->addProperties($entity, $properties, $tags);
		if ($reflection->getMethod('__get')->class === ActiveRow::class) {
			foreach ($obsolete as $tag) {
				$entity->removeProperty($tag);
			}
		}

		return $entity;
	}


	/** @param  array<string, string>  $codes  files changed so far */
	private function createClass(string $class, Table $table, array $codes): EntityClass
	{
		[$namespace, $name] = Helpers::splitClassName($class);
		$file = $this->findDirectory($namespace) . "/$name.php";
		if (is_file($file) || isset($codes[$file])) {
			throw new Nette\InvalidStateException(
				"File '$file' for class $class is already taken and the class is not in it. Check that the directory"
				. ' belongs to the namespace of the class.',
			);
		}

		$entity = EntityClass::create($class, $file);
		$this->addProperties($entity, $this->describeTable($table), []);
		return $entity;
	}


	/**
	 * Returns the directory for a new class, which is where the other classes of its namespace are.
	 */
	private function findDirectory(string $namespace): string
	{
		$directories = [];
		foreach (array_keys($this->tables) as $class) {
			if (class_exists($class) && Helpers::splitClassName($class)[0] === $namespace) {
				$directories[] = dirname((string) new \ReflectionClass($class)->getFileName());
			}
		}

		return !$directories || in_array(realpath((string) $this->directory), $directories, strict: true)
			? rtrim((string) $this->directory, '/\\')
			: $directories[0];
	}


	/**
	 * Adds properties that have no tag yet: a column after the previous one, a relation to the end.
	 * @param  array<string, Property>  $properties
	 * @param  array<string, DocTag>  $tags
	 */
	private function addProperties(EntityClass $entity, array $properties, array $tags): void
	{
		$previous = null;
		foreach ($properties as $key => $property) {
			if ($property->relation) {
				$previous = array_slice($entity->getProperties(), -1)[0] ?? null;
			}

			$previous = $tags[$key] ?? $entity->addProperty($property, $previous);
		}
	}


	/**
	 * Returns what can be read from a row of the table: columns and then relations.
	 * @return array<string, Property>  indexed by the name used in the database
	 */
	private function describeTable(Table $table): array
	{
		$references = $this->findReferences($table);
		$columns = $relations = [];
		foreach ($this->detectTypes($table) as $name => $type) {
			$name = (string) $name; // the name of a column can be a number
			$columns[$name] = new Property(
				$this->mapping->getPropertyName($name),
				$type,
				$type !== 'mixed' && self::isNullable($table->getColumn($name)),
				$name,
			);

			if (in_array($name, $references, strict: true) && str_ends_with($name, '_id')) {
				$key = substr($name, 0, -strlen('_id'));
				$relation = $this->createRelation($table, $key);
				if ($relation?->column === $name) { // the name could lead through another column
					$relations[$key] = $relation;
				}
			}
		}

		return array_filter(
			$columns + $relations, // a column takes precedence over the relation of the same name
			fn(Property $property) => Validators::isPhpIdentifier($property->name),
		);
	}


	/**
	 * Finds out the types of values in the rows from an empty query. Samples go through the same conversion as the rows,
	 * so the result reflects the options of the connection and its own normalizer.
	 * @return array<string, string>  column => built-in type or class
	 */
	private function detectTypes(Table $table): array
	{
		$result = $this->explorer->query('SELECT * FROM ?name WHERE 1 = 0', $table->name);
		$types = $result->getColumnTypes();
		$row = [];
		for ($i = 0; $i < $result->getColumnCount(); $i++) {
			$meta = $result->getPdoStatement()?->getColumnMeta($i) ?: throw new Nette\ShouldNotHappenException;
			$name = $meta['name'];
			$type = $types[$name] // PDO does not name all types of MySQL
				?? Nette\Database\Helpers::detectType($table->getColumn($name)->nativeType);
			$row[$name] = self::createSampleValue($meta, $type);
		}

		return array_map(fn(mixed $value) => match (true) {
			$value === null => 'mixed',
			is_resource($value) => 'resource',
			$value instanceof Nette\Database\DateTime => \DateTimeImmutable::class,
			default => get_debug_type($value),
		}, $result->normalizeRow($row));
	}


	/**
	 * Returns a value PDO could give for the column, or null when there is no telling.
	 * @param  array<string, mixed>  $meta
	 */
	private static function createSampleValue(array $meta, string $type): mixed
	{
		return match ($meta['sqlite:decl_type'] ?? $meta['native_type'] ?? '') {
			'null' => null, // expression or a column without a type in SQLite
			'bytea' => fopen('php://memory', 'r'), // PostgreSQL
			'BIT' => 1, // MySQL
			default => self::SampleValues[$type] ?? null,
		};
	}


	private static function isNullable(Column $column): bool
	{
		return $column->nullable && !$column->primary;
	}


	/**
	 * Returns columns with a foreign key to the primary key of another table, a relation cannot be read through any other.
	 * @return list<string>
	 */
	private function findReferences(Table $table): array
	{
		$keys = $this->explorer->getConnection()->getDriver()->getForeignKeys($table->name);
		return array_column(
			array_filter($keys, fn(array $key) => $this->findPrimaryKey($key['table']) === $key['foreign']),
			'local',
		);
	}


	/**
	 * Creates the relation ActiveRow finds under the name, null when there is none or it cannot be read.
	 */
	private function createRelation(Table $table, string $name): ?Property
	{
		[$target, $column] = $this->explorer->getConventions()->getBelongsToReference($table->name, $name) ?? [null, null];
		if ($target === null || !isset($table->columns[$column]) || $this->findPrimaryKey($target) === null) {
			return null;
		}

		$class = ltrim((string) $this->mapping->getClassName($target), '\\');
		$exists = class_exists($class) || ($this->directory !== null && isset($this->tables[$class]));
		return new Property(
			$this->mapping->getPropertyName($name),
			$exists ? $class : ActiveRow::class,
			self::isNullable($table->columns[$column]),
			$column,
			relation: true,
		);
	}


	/**
	 * Returns the primary key of the table, null when it consists of more columns or the table does not exist.
	 */
	private function findPrimaryKey(string $table): ?string
	{
		try {
			$primary = $this->explorer->getConventions()->getPrimary($table);
			return is_string($primary) && isset($this->reflection->getTable($table)->columns[$primary])
				? $primary
				: null;
		} catch (\InvalidArgumentException) { // a foreign key may lead to another database
			return null;
		}
	}
}
