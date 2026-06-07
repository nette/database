<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Table: tryDelimit.
 * @dataProvider? ../databases.ini
 */

use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$explorer = connectToDB();

$sqlBuilder = new Nette\Database\Table\SqlBuilder('book', $explorer);
$tryDelimit = new ReflectionClass($sqlBuilder)->getMethod('tryDelimit');

Assert::same(reformat('[hello]'), $tryDelimit->invoke($sqlBuilder, 'hello'));
Assert::same(reformat(' [hello] '), $tryDelimit->invoke($sqlBuilder, ' hello '));
Assert::same(reformat('HELLO'), $tryDelimit->invoke($sqlBuilder, 'HELLO'));
Assert::same(reformat('[HellO]'), $tryDelimit->invoke($sqlBuilder, 'HellO'));
Assert::same(reformat('[hello].[world]'), $tryDelimit->invoke($sqlBuilder, 'hello.world'));
Assert::same(reformat('[hello] [world]'), $tryDelimit->invoke($sqlBuilder, 'hello world'));
Assert::same(reformat('HELLO([world])'), $tryDelimit->invoke($sqlBuilder, 'HELLO(world)'));
Assert::same(reformat('hello([world])'), $tryDelimit->invoke($sqlBuilder, 'hello(world)'));
Assert::same('[hello]', $tryDelimit->invoke($sqlBuilder, '[hello]'));
Assert::same(reformat('::int'), $tryDelimit->invoke($sqlBuilder, '::int'));

// string literals stay untouched
Assert::same(reformat("[name] = 'abc'"), $tryDelimit->invoke($sqlBuilder, "name = 'abc'"));
Assert::same(reformat("[name] = 'It''s'"), $tryDelimit->invoke($sqlBuilder, "name = 'It''s'"));
Assert::same(reformat("[name] = ''"), $tryDelimit->invoke($sqlBuilder, "name = ''"));
Assert::same(reformat("[type] IN ('a', 'b') AND [note] = 'x y'"), $tryDelimit->invoke($sqlBuilder, "type IN ('a', 'b') AND note = 'x y'"));
Assert::same(reformat("COALESCE([name], 'a.b(c)')"), $tryDelimit->invoke($sqlBuilder, "COALESCE(name, 'a.b(c)')"));

// and so does anything else quoted
Assert::same(
	reformat('[name] = "it\'s" AND [other] = "that\'s"'),
	$tryDelimit->invoke($sqlBuilder, 'name = "it\'s" AND other = "that\'s"'),
);
Assert::same(reformat('"a b c".[name]'), $tryDelimit->invoke($sqlBuilder, '"a b c".name'));
Assert::same(reformat('`a b c` = [name]'), $tryDelimit->invoke($sqlBuilder, '`a b c` = name'));

// an unterminated literal is not a literal
Assert::same(reformat("[name] = '[abc]"), $tryDelimit->invoke($sqlBuilder, "name = 'abc"));

// pathological inputs
foreach (["'", "''", "'a", "a'", "'a' ", "',.", '"', '"a', '`a` ', '\'"`'] as $fragment) {
	Assert::type('string', $tryDelimit->invoke($sqlBuilder, str_repeat($fragment, 10_000)));
}
