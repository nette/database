<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Table: tryDelimite.
 * @dataProvider? ../databases.ini
 */

use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$explorer = connectToDB();

$sqlBuilder = new Nette\Database\Table\SqlBuilder('book', $explorer);
$tryDelimite = (new ReflectionClass($sqlBuilder))->getMethod('tryDelimite');

Assert::same(reformat('[hello]'), $tryDelimite->invoke($sqlBuilder, 'hello'));
Assert::same(reformat(' [hello] '), $tryDelimite->invoke($sqlBuilder, ' hello '));
Assert::same(reformat('HELLO'), $tryDelimite->invoke($sqlBuilder, 'HELLO'));
Assert::same(reformat('[HellO]'), $tryDelimite->invoke($sqlBuilder, 'HellO'));
Assert::same(reformat('[hello].[world]'), $tryDelimite->invoke($sqlBuilder, 'hello.world'));
Assert::same(reformat('[hello] [world]'), $tryDelimite->invoke($sqlBuilder, 'hello world'));
Assert::same(reformat('HELLO([world])'), $tryDelimite->invoke($sqlBuilder, 'HELLO(world)'));
Assert::same(reformat('hello([world])'), $tryDelimite->invoke($sqlBuilder, 'hello(world)'));
Assert::same('[hello]', $tryDelimite->invoke($sqlBuilder, '[hello]'));
Assert::same(reformat('::int'), $tryDelimite->invoke($sqlBuilder, '::int'));

// string literals stay untouched
Assert::same(reformat("[name] = 'abc'"), $tryDelimite->invoke($sqlBuilder, "name = 'abc'"));
Assert::same(reformat("[name] = 'It''s'"), $tryDelimite->invoke($sqlBuilder, "name = 'It''s'"));
Assert::same(reformat("[name] = ''"), $tryDelimite->invoke($sqlBuilder, "name = ''"));
Assert::same(reformat("[type] IN ('a', 'b') AND [note] = 'x y'"), $tryDelimite->invoke($sqlBuilder, "type IN ('a', 'b') AND note = 'x y'"));
Assert::same(reformat("COALESCE([name], 'a.b(c)')"), $tryDelimite->invoke($sqlBuilder, "COALESCE(name, 'a.b(c)')"));

// and so does anything else quoted
Assert::same(
	reformat('[name] = "it\'s" AND [other] = "that\'s"'),
	$tryDelimite->invoke($sqlBuilder, 'name = "it\'s" AND other = "that\'s"'),
);
Assert::same(reformat('"a b c".[name]'), $tryDelimite->invoke($sqlBuilder, '"a b c".name'));
Assert::same(reformat('`a b c` = [name]'), $tryDelimite->invoke($sqlBuilder, '`a b c` = name'));

// an unterminated literal is not a literal
Assert::same(reformat("[name] = '[abc]"), $tryDelimite->invoke($sqlBuilder, "name = 'abc"));

// pathological inputs
foreach (["'", "''", "'a", "a'", "'a' ", "',.", '"', '"a', '`a` ', '\'"`'] as $fragment) {
	Assert::type('string', $tryDelimite->invoke($sqlBuilder, str_repeat($fragment, 10_000)));
}
