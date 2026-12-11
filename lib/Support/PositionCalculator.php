<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Support;

/**
 * Integer-spaced card positions (spec §7): step 1024, midpoint inserts,
 * rebalance when the gap is exhausted (gap < 8). Pure logic — unit-tested
 * without a database.
 */
final class PositionCalculator
{
	public const STEP = 1024;
	public const MIN_GAP = 8;

	/** Position for a card appended at the end of a column. */
	public static function endPosition(int $maxPosition): int
	{
		return $maxPosition <= 0 ? self::STEP : $maxPosition + self::STEP;
	}

	/**
	 * Midpoint between two neighbours. Returns null when the gap cannot
	 * hold an integer strictly between them (caller must rebalance).
	 */
	public static function between(int $before, int $after): ?int
	{
		if ($after - $before < 2) {
			return null;
		}
		return $before + intdiv($after - $before, 2);
	}

	public static function needsRebalance(int $before, int $after): bool
	{
		return ($after - $before) < self::MIN_GAP;
	}

	/**
	 * Renumber an ordered list of positions to STEP multiples.
	 *
	 * @param list<int> $idsInOrder
	 * @return array<int,int> id => new position
	 */
	public static function rebalanced(array $idsInOrder): array
	{
		$out = [];
		$i = 1;
		foreach ($idsInOrder as $id) {
			$out[$id] = $i * self::STEP;
			$i++;
		}
		return $out;
	}
}
