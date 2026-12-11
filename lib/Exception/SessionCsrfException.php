<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Exception;

/** HTTP 412 — session-authenticated mutation without a valid requesttoken. */
class SessionCsrfException extends \RuntimeException
{
	public function __construct()
	{
		parent::__construct('CSRF_FAILED');
	}
}
