<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Exception;

/** Whole-app access door denied (spec §3.2). API surfaces serialize as uniform-404. */
class AppAccessDeniedException extends \Exception
{
	public function __construct(string $message = 'app_access_denied')
	{
		parent::__construct($message, 403);
	}
}
