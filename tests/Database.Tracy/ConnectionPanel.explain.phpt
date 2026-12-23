<?php declare(strict_types=1);

/**
 * Test: ConnectionPanel and EXPLAIN.
 * @dataProvider? ../Database/databases.ini  mysql
 */

use Nette\Bridges\DatabaseTracy\ConnectionPanel;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('EXPLAIN does not run the second statement again', function () {
	$connection = connectToDB()->getConnection();
	$connection->query('DROP TABLE IF EXISTS explain_test');
	$connection->query('CREATE TABLE explain_test (id INT)');
	$panel = ConnectionPanel::initialize($connection, addBarPanel: true);

	$connection->query('SELECT 1; INSERT INTO explain_test VALUES (1)')->getPdoStatement()->closeCursor();
	Assert::notContains('nette-DbConnectionPanel-explain"', $panel->getPanel());

	$connection->query('SELECT id FROM explain_test;');
	Assert::contains('nette-DbConnectionPanel-explain"', $panel->getPanel());

	$connection = connectToDB()->getConnection();
	Assert::same(1, $connection->fetchField('SELECT COUNT(*) FROM explain_test'));
	$connection->query('DROP TABLE explain_test');
});
