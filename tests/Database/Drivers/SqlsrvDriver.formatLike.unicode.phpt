<?php declare(strict_types=1);

/**
 * Test: SQL Server drivers and characters outside of the code page of the database in formatLike().
 */

use Nette\Database\Drivers;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';


foreach ([new Drivers\SqlsrvDriver, new Drivers\MsSqlDriver] as $driver) {
	Assert::same("N'%ť[%][_][[]''%'", $driver->formatLike("ť%_['", 0));
	Assert::same("N'ť%'", $driver->formatLike('ť', 1));
	Assert::same("N'%ť'", $driver->formatLike('ť', -1));
}
