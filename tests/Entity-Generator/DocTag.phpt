<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Tools\DocTag: reading and changing the type of an annotated property.
 */

use Nette\Database\Tools\DocTag;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


test('property is recognized with any type', function () {
	$types = [
		'int',
		'?string',
		'int|null',
		'int | null',
		'\DateTimeImmutable',
		'Table\ActiveRow',
		'value-of<OrderStatus>',
		'?value-of<OrderStatus>',
		'key-of<OrderStatus::Names>',
		'Status::*',
		'Status::Active|Status::Hidden',
		"'a'|'b c'|'\$x'|'it\\'s'",
		'"a|b"|null',
		'array{id: int, name?: string}',
		'array<int, array<string, int|null>>',
		'(A&B)|null',
		'A & B',
		'callable(int $a)',
		'int[]',
		'int<0, max>',
		"array{\n *     id: int,\n * }",
		"'a'\n *    |'b'",
		'',
	];

	foreach ($types as $type) {
		foreach (['@property-read ', '@property ', "@property-read\t  "] as $prefix) {
			$text = $prefix . $type . ($type === '' ? '' : '  ') . '$name  description of $other';
			$tag = new DocTag("\n * ", $text);
			Assert::same($type, $tag->type);
			Assert::same('name', $tag->name);
			Assert::same("\n * $text", (string) $tag);
		}
	}
});


test('other tags and texts are not properties', function () {
	$texts = [
		'',
		'Row of the table.',
		'@property-write int $name',
		'@phpstan-property-read int $name',
		'@propertyread int $name',
		'@property-read int',
		'@property-read int name see $other',
		'@property-read array<int $name',
		'@method int getName($name)',
		'@var int $name',
	];

	foreach ($texts as $text) {
		$tag = new DocTag(' ', $text);
		Assert::null($tag->name);
		Assert::same('', $tag->type);
		Assert::same(' ' . $text, (string) $tag);
	}
});


test('single type is the only one apart from null', function () {
	$types = [
		'int' => 'int',
		'?int' => 'int',
		'int|null' => 'int',
		'NULL | int' => 'int',
		'value-of<A|B>|null' => 'value-of<A|B>',
		'' => '',
		'null' => '',
		'int|string' => null,
		'?int|string' => null,
	];

	foreach ($types as $type => $expected) {
		Assert::same($expected, new DocTag('', "@property-read $type \$name")->getSingleType());
	}
});


test('replaced type keeps the notation of null', function () {
	$types = [
		'int' => 'float',
		'?int' => '?float',
		'int|null' => 'float|null',
		'null|int' => 'null|float',
		'int | null' => 'float | null',
		'' => 'float',
	];

	foreach ($types as $type => $expected) {
		$tag = new DocTag('', '@property-read ' . ($type === '' ? '' : "$type ") . '$name');
		$tag->setSingleType('float');
		Assert::same("@property-read $expected \$name", (string) $tag);
	}
});


test('null is added and removed in the notation of the type', function () {
	$types = [
		// not null => [nullable, more nullable forms]
		['int', '?int', 'int|null', 'null|int', 'int | null'],
		['value-of<Status>', '?value-of<Status>', 'value-of<Status>|null'],
		['array<int|null>', '?array<int|null>'],
		["'a'|'b'", "'a'|'b'|null", "'a'|null|'b'", "?'a'|'b'"],
		['(A&B)', '?(A&B)', '(A&B)|null'],
	];

	foreach ($types as [$notNull, $nullable]) {
		$tag = new DocTag('', "@property-read $notNull \$name");
		$tag->setNullable(false);
		Assert::same($notNull, $tag->type);
		$tag->setNullable(true);
		Assert::same($nullable, $tag->type);
	}

	foreach ($types as $forms) {
		foreach (array_slice($forms, 1) as $form) {
			$tag = new DocTag('', "@property-read $form \$name");
			$tag->setNullable(true);
			Assert::same($form, $tag->type);
			$tag->setNullable(false);
			Assert::same($forms[0], $tag->type);
		}
	}

	$tag = new DocTag('', '@property-read A&B $name');
	$tag->setNullable(true);
	Assert::same('(A&B)|null', $tag->type);
});


test('long type is read whole', function () {
	foreach (["|'a'", '|a', "|\n * a", "\n * |a", '(a)', '<a,b>', '\a'] as $fragment) {
		$type = 'a' . str_repeat($fragment, 10_000);
		$tag = new DocTag('', "@property-read $type \$name");
		Assert::same($type, $tag->type);
		$tag->setNullable(true);
		$tag->setNullable(false);
		Assert::same($type, $tag->type);
	}
});


test('malformed type leaves the tag as it is', function () {
	foreach (["'", '(', '<a,', 'a ', '| ', "'\\", ')'] as $fragment) {
		$text = '@property-read ' . str_repeat($fragment, 1001) . ' $name';
		$tag = new DocTag('', $text);
		Assert::null($tag->name);
		Assert::same($text, (string) $tag);
	}
});
