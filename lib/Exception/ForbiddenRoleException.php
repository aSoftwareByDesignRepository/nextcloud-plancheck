<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Exception;

/**
 * Actor HAS a role on the board but it is insufficient for the mutation
 * (PBQ-7 reading of §11.2: 404 when no role at all, 403 only then).
 */
class ForbiddenRoleException extends \Exception
{
	public function __construct(string $message = 'Insufficient board role.')
	{
		parent::__construct($message, 403);
	}
}
