<?php declare(strict_types=1);

/**
 * Test: Nette\Database\Connection preprocess.
 * @dataProvider? databases.ini
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';

$connection = connectToDB()->getConnection();

Assert::same(['SELECT name FROM author', []], $connection->preprocess('SELECT name FROM author'));

Assert::same(['SELECT ?', ['string']], $connection->preprocess('SELECT ?', 'string'));


test('query run while the parameters are formatted does not affect the outer one', function () {
	$connection = connectToDB()->getConnection();
	$lazy = new class ($connection) {
		public function __construct(
			private Nette\Database\Connection $connection,
		) {
		}


		public function __toString(): string
		{
			return $this->connection->fetchField('SELECT UPPER(?)', 'inner');
		}
	};

	Assert::same(
		['INSERT INTO author VALUES (?, ?, ?)', ['a', 'INNER', 'b']],
		$connection->preprocess('INSERT INTO author VALUES (?, ?, ?)', 'a', $lazy, 'b'),
	);
});
