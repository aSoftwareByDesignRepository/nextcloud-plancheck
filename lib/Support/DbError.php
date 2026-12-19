<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Support;

/**
 * Classifies database errors so write surfaces can turn a UNIQUE-index race
 * (two requests past the same pre-check) into their friendly outcome instead
 * of an opaque 500. Mirrors the Check-family pattern (invoicecheck,
 * learncheck): inspect the throwable and its previous chain.
 */
final class DbError
{
	public static function isUniqueConstraint(\Throwable $e): bool
	{
		for ($p = $e; $p !== null; $p = $p->getPrevious()) {
			if ($p instanceof \OCP\DB\Exception
				&& $p->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return true;
			}
		}
		return false;
	}
}
