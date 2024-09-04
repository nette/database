<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database\Drivers\PDO\MySQL;

use Nette;
use Nette\Database\Drivers;
use Nette\Database\Drivers\Engines\MySQLEngine;
use function strlen;
use const PHP_VERSION;


/**
 * PDO MySQL database driver.
 */
class Driver extends Drivers\PDO\Driver
{
	private const DefaultCharset = 'utf8mb4';


	public function __construct(
		string $dsn,
		?string $username = null,
		#[\SensitiveParameter]
		?string $password = null,
		array $options = [],
		protected readonly ?string $charset = self::DefaultCharset,
		protected readonly ?string $sqlmode = null,
		protected readonly ?bool $convertBoolean = null,
	) {
		if ($charset) { // PDO must escape for the same charset the server parses
			$params = preg_replace('#;\s*+charset=[^;]*+#i', '', ';' . substr($dsn, strlen('mysql:')));
			$dsn = 'mysql:charset=' . (strtolower($charset) === 'utf8mb3' ? 'utf8' : $charset) . $params; // PDO does not know utf8mb3
		}
		parent::__construct($dsn, $username, $password, $options);
	}


	public function connect(): Drivers\PDO\Connection
	{
		$connection = parent::connect();
		if ($this->charset) { // the charset in DSN selects a different collation and the server may ignore it
			$connection->execute('SET NAMES ' . $connection->quote($this->charset));
		}
		if ($this->sqlmode !== null) {
			$connection->execute('SET sql_mode=' . $connection->quote($this->sqlmode));
		}

		$pdo = $connection->getNativeConnection();
		if ($pdo->quote("'") === "''''") { // PDO always takes a backslash for an escape when looking for placeholders
			throw new Nette\NotSupportedException("PDO does not work safely in SQL mode NO_BACKSLASH_ESCAPES, set a different one by option 'sqlmode'.");
		}

		// \x81\ is a single character here, yet PDO puts such a backslash before an apostrophe (CVE-2026-151070)
		if ($pdo->quote("\x81\\") === "'\x81\\'" && $pdo->quote("\x81'") === "'\x81\\''") {
			throw new Nette\NotSupportedException('PHP ' . PHP_VERSION . ' does not escape strings safely in charset gb18030, update it or use utf8mb4.');
		}
		return $connection;
	}


	public function createEngine(Drivers\Connection $connection): MySQLEngine
	{
		$engine = new MySQLEngine($connection);
		$engine->convertBoolean = $this->convertBoolean ?? $engine->convertBoolean;
		return $engine;
	}
}
