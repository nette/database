<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Helpers::detectType()
 */

use Nette\Database\{Helpers, IStructure};
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('unsigned numbers of MySQL are numbers', function () {
	foreach (['TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'BIGINT'] as $type) {
		Assert::same(IStructure::FIELD_INTEGER, Helpers::detectType($type));
		Assert::same(IStructure::FIELD_INTEGER, Helpers::detectType("$type UNSIGNED"));
	}

	foreach (['FLOAT', 'DOUBLE'] as $type) {
		Assert::same(IStructure::FIELD_FLOAT, Helpers::detectType($type));
		Assert::same(IStructure::FIELD_FLOAT, Helpers::detectType("$type UNSIGNED"));
	}
});
