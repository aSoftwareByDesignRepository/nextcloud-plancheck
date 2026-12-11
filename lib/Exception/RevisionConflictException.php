<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Exception;

/** CAS revision mismatch (NN-10): carries the fresh card for the 409 body. */
class RevisionConflictException extends \Exception
{
	public function __construct(private readonly array $freshCard)
	{
		parent::__construct('revision_conflict', 409);
	}

	/** @return array<string,mixed> */
	public function getFreshCard(): array
	{
		return $this->freshCard;
	}
}
