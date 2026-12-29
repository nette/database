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


test('identity columns of SQL Server are numbers', function () {
	foreach (['tinyint', 'smallint', 'int', 'bigint'] as $type) {
		Assert::same(IStructure::FIELD_INTEGER, Helpers::detectType($type));
		Assert::same(IStructure::FIELD_INTEGER, Helpers::detectType("$type identity"));
	}

	foreach (['numeric', 'decimal'] as $type) {
		Assert::same(IStructure::FIELD_DECIMAL, Helpers::detectType($type));
		Assert::same(IStructure::FIELD_DECIMAL, Helpers::detectType("$type() identity"));
	}
});
