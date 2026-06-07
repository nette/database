<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Helpers::dumpSql() and comments.
 */

use Nette\Database\Helpers;
use Nette\Database\SqlLiteral;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('nothing is highlighted in a comment', function () {
	Assert::same(
		'<pre class="dump"><em style="color:gray">/* A AND B */</em> 1 <em style="color:gray">/**/</em> <strong style="color:green">AND</strong> <em style="color:gray">/** a **/</em> 2</pre>' . "\n",
		Helpers::dumpSql(new SqlLiteral('/* A AND B */ 1 /**/ AND /** a **/ 2')),
	);
});


test('a comment without an end reaches to the end of the query', function () {
	Assert::same(
		'<pre class="dump">1 <em style="color:gray">/* A AND B </em></pre>' . "\n",
		Helpers::dumpSql(new SqlLiteral('1 /* A AND B')),
	);
});


test('a long comment', function () {
	foreach (['a', '*'] as $char) {
		$comment = '/* ' . str_repeat($char, 1_500_000) . '*/';
		Assert::same(
			md5("<pre class=\"dump\">1 <em style=\"color:gray\">/*\n" . substr($comment, 3) . "</em></pre>\n"),
			md5(Helpers::dumpSql(new SqlLiteral("1 $comment"))),
		);
	}
});


test('many comments without an end', function () {
	$start = hrtime(true);
	Assert::same(1, substr_count(Helpers::dumpSql(new SqlLiteral('1 ' . str_repeat('/* ', 100_000))), '<em '));
	Assert::true((hrtime(true) - $start) / 1e9 < 2);
});
