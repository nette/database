<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Helpers::dumpSql() and long SQL.
 */

use Nette\Database\Helpers;
use Nette\Database\SqlLiteral;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('a lot of empty lines', function () {
	foreach (["\n", "\r\n", " \n", "\t\r\n"] as $line) {
		Assert::same(
			"<pre class=\"dump\"><strong style=\"color:blue\">SELECT</strong> 'a\nb'</pre>\n",
			Helpers::dumpSql(new SqlLiteral("SELECT 'a" . str_repeat($line, 1_000_000) . "b'")),
		);
	}
});
