# Entity generator (`bin/database-entities`)

`bin/database-entities` keeps the `@property-read` lines of row classes in line with the
database. It ships with the package, so its command line, output and exit codes are a public
contract. The script is only the command line, the work is done in `tools/entity-generator/`:
`EntityGenerator` compares the classes with the database, `EntityClass` edits the source of one
class, `DocComment` and `DocTag` its doc comment.

**It must run in any application.** `tools/` is not in the Composer autoload: the files require
each other, and Nette classes exist only after the bootstrap of the application has been
loaded, so nothing that needs them may run earlier (even `new EntityGenerator(...)` evaluates
its constants). Only nette/utils may be used besides the library itself.

## Types come from the conversion, not from the schema

The annotation has to be the type a row really holds, and only the connection knows that
(`convertBoolean`, `newDateTime`, a custom row normalizer, MySQL returning `DECIMAL(10,0)` as
int). Therefore the generator runs an empty query over the table, makes a row of sample values
as PDO would return them and sends it through `ResultSet::normalizeRow()`; the types of what
comes out are the types of the properties. A table mapping native types to PHP types would be
wrong for some connection. The reflection supplies only what the query cannot say, nullability.

Where PDO itself departs from `getColumnTypes()`, the sample does too: `BYTEA` of PostgreSQL is
a stream, `BIT` of MySQL an int. An SQLite expression has no type without a value, hence
`mixed`, and then a type written by hand is not touched.

The query is `WHERE 1 = 0` and not `limit(0)`, since a limit adds ORDER BY the primary key of
the conventions, and `StaticConventions` claim one even for a table that has none.

## What may change in a class

- **A second run changes nothing.** Every rule has to keep this; the helper `updateFile()` in the
  tests checks it after each update.
- **A line belongs to a column by its database name** (`EntityMapping::getColumnName()`), because
  both spellings of a property are valid at run time. The same holds for declared properties.
- **A type is replaced only if the generator could have written it**: a single type of
  `EntityClass::ColumnTypes` or a row class. Any other was chosen by a person, so only its null
  is added or removed.
- **A line with a column type and no column is a dropped column**, even when the conventions
  resolve its name. `DiscoveredConventions` match by a substring, so a stale `int $id` would
  otherwise turn into a relation leading through `user_id`.
- Lines are added before the obsolete ones are removed, otherwise the place in the comment is lost
  when none of the old lines remains.
- A class missing for the autoloader is looked for in the directory before it is created. RobotLoader
  remembers what it did not find, so the second run would not see the classes from the first one.
- The structure is rebuilt first: the generator typically runs right after a migration, when the
  cached structure of the application is stale. It also validates the camelCase mapping.

## Relations

A relation is written only when reading it works: the conventions have to lead from the name to
the very column with the foreign key, and that key has to refer to the one-column primary key of
the target, because `Selection::getReferencedTable()` looks the row up by it. Its type is the
class of the target even if the class is only going to be created in the same run.

A table mapped directly to `ActiveRow` is left out, which is the way to exclude it from a wildcard.
A class shared by more tables is left alone, since the lines true for one table would be removed
for another.
