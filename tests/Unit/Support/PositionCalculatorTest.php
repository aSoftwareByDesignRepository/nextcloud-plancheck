<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Support;

use OCA\PlanCheck\Support\PositionCalculator;
use PHPUnit\Framework\TestCase;

final class PositionCalculatorTest extends TestCase
{
	public function testEndPositionOnEmptyColumnIsStep(): void
	{
		self::assertSame(1024, PositionCalculator::endPosition(0));
		self::assertSame(1024, PositionCalculator::endPosition(-5));
	}

	public function testEndPositionAppendsStepAfterMax(): void
	{
		self::assertSame(2048, PositionCalculator::endPosition(1024));
		self::assertSame(3072, PositionCalculator::endPosition(2048));
	}

	public function testBetweenReturnsStrictMidpoint(): void
	{
		self::assertSame(1536, PositionCalculator::between(1024, 2048));
		self::assertSame(1025, PositionCalculator::between(1024, 1026));
	}

	public function testBetweenReturnsNullWhenGapExhausted(): void
	{
		self::assertNull(PositionCalculator::between(1024, 1025));
		self::assertNull(PositionCalculator::between(1024, 1024));
	}

	public function testNeedsRebalanceBelowMinGap(): void
	{
		self::assertTrue(PositionCalculator::needsRebalance(1024, 1031));
		self::assertFalse(PositionCalculator::needsRebalance(1024, 1032));
		self::assertFalse(PositionCalculator::needsRebalance(1024, 2048));
	}

	public function testRebalancedRenumbersToStepMultiples(): void
	{
		self::assertSame(
			[10 => 1024, 20 => 2048, 30 => 3072],
			PositionCalculator::rebalanced([10, 20, 30])
		);
		self::assertSame([], PositionCalculator::rebalanced([]));
	}

	/** EC-02: repeated midpoint inserts eventually exhaust the gap and rebalance must produce a fresh strictly-increasing sequence. */
	public function testRepeatedMidpointInsertsExhaustThenRebalance(): void
	{
		$before = 1024;
		$after = 2048;
		$inserted = [];
		for ($i = 0; $i < 20; $i++) {
			$mid = PositionCalculator::between($before, $after);
			if ($mid === null) {
				break;
			}
			$inserted[] = $mid;
			$after = $mid;
		}
		self::assertNotSame([], $inserted);
		self::assertTrue(PositionCalculator::needsRebalance($before, $after));
		$renumbered = PositionCalculator::rebalanced($inserted);
		$values = array_values($renumbered);
		$sorted = $values;
		sort($sorted);
		self::assertSame($sorted, $values);
	}
}
