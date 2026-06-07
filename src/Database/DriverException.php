<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Database;


/**
 * Base class for all errors in the driver or SQL server.
 */
class DriverException extends \Exception
{
	public static function from(self $e): static
	{
		return new static($e->getMessage(), $e->sqlState, $e->getCode(), $e->query, $e);
	}


	public function __construct(
		string $message,
		private readonly ?string $sqlState = null,
		int $code = 0,
		private readonly ?SqlLiteral $query = null,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, $code, $previous);
	}


	/** @deprecated use getCode() */
	public function getDriverCode(): int
	{
		return $this->getCode();
	}


	/**
	 * Returns the SQLSTATE error code, or null if not available.
	 */
	public function getSqlState(): ?string
	{
		return $this->sqlState;
	}


	public function getQuery(): ?SqlLiteral
	{
		return $this->query;
	}


	/** @deprecated use getQuery()->getSql() */
	public function getQueryString(): ?string
	{
		return $this->query?->getSql();
	}


	#[\Deprecated('use getQuery()->getParameters()', since: '4.0')]
	public function getParameters(): ?array
	{
		return $this->query?->getParameters();
	}
}
