<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Exception;

/** Field-map validation failure (ticketcheck taxonomy): field => code. */
class ValidationException extends \Exception
{
	/** @param array<string,string> $errors */
	public function __construct(private readonly array $errors, string $errorCode = 'validation_failed')
	{
		parent::__construct($errorCode, 400);
		$this->errorCode = $errorCode;
	}

	private readonly string $errorCode;

	/** @return array<string,string> */
	public function getErrors(): array
	{
		return $this->errors;
	}

	public function getErrorCode(): string
	{
		return $this->errorCode;
	}
}
