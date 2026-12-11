<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Exception;

/**
 * Uniform-404 domain signal (NN-02): thrown when an entity does not exist
 * OR the actor has no access to it. Serializes to ONE canonical payload
 * at the controller boundary — never distinguishable.
 */
class NotFoundException extends \Exception
{
	public function __construct(string $message = 'Not found.')
	{
		parent::__construct($message, 404);
	}
}
