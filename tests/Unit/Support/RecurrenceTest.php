<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Support;

use OCA\PlanCheck\Support\Recurrence;
use PHPUnit\Framework\TestCase;

/** S8 (FM-DP-03): the RRULE subset and its date math. */
final class RecurrenceTest extends TestCase
{
	public function testAbsentRuleIsNull(): void
	{
		self::assertNull(Recurrence::parse(null));
		self::assertNull(Recurrence::parse(''));
		self::assertNull(Recurrence::canonical(''));
	}

	public function testCanonicalFormIsUppercaseAndOrdered(): void
	{
		self::assertSame('FREQ=WEEKLY;INTERVAL=2;UNTIL=20261231', Recurrence::canonical('until=20261231;interval=2;freq=weekly'));
		self::assertSame('FREQ=DAILY;INTERVAL=1', Recurrence::canonical('FREQ=DAILY'));
	}

	public function testInvalidRulesAreRejected(): void
	{
		foreach (['FREQ=YEARLY', 'FREQ=DAILY;INTERVAL=0', 'FREQ=DAILY;INTERVAL=31', 'FREQ=DAILY;COUNT=3', 'INTERVAL=1', 'FREQ=DAILY;UNTIL=20261332', 'FREQ=DAILY;FREQ=WEEKLY', str_repeat('F', 256)] as $bad) {
			try {
				Recurrence::parse($bad);
				self::fail('accepted invalid rule: ' . $bad);
			} catch (\InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	public function testMonthlyClampsToTheMonthLastDay(): void
	{
		self::assertSame('2026-02-28 00:00:00', Recurrence::add('2026-01-31 00:00:00', 'MONTHLY', 1));
		self::assertSame('2028-02-29 09:30:00', Recurrence::add('2028-01-31 09:30:00', 'MONTHLY', 1));
		self::assertSame('2026-04-30 00:00:00', Recurrence::add('2026-01-31 00:00:00', 'MONTHLY', 3));
		self::assertSame('2026-12-25 00:00:00', Recurrence::add('2026-12-21 00:00:00', 'DAILY', 4));
		self::assertSame('2027-01-04 00:00:00', Recurrence::add('2026-12-21 00:00:00', 'WEEKLY', 2));
	}

	public function testNextDueFollowsTheRuleAndStopsAtUntilInclusive(): void
	{
		$weekly = Recurrence::parse('FREQ=WEEKLY');
		self::assertSame('2026-12-28 00:00:00', Recurrence::nextDue($weekly, '2026-12-21 00:00:00', '2026-12-22 10:00:00'));
		$until = Recurrence::parse('FREQ=WEEKLY;UNTIL=20261231');
		self::assertSame('2026-12-31 00:00:00', Recurrence::nextDue($until, '2026-12-24 00:00:00', '2026-12-24 10:00:00'));
		self::assertNull(Recurrence::nextDue($until, '2026-12-28 00:00:00', '2026-12-28 10:00:00'));
	}

	public function testNoDueDateCountsFromNow(): void
	{
		$daily = Recurrence::parse('FREQ=DAILY;INTERVAL=2');
		self::assertSame('2026-12-24 10:00:00', Recurrence::nextDue($daily, null, '2026-12-22 10:00:00'));
	}

	public function testStartShiftsByTheSameDelta(): void
	{
		$weekly = Recurrence::parse('FREQ=WEEKLY');
		self::assertSame('2026-12-27 00:00:00', Recurrence::shiftStart('2026-12-20 00:00:00', '2026-12-21 00:00:00', '2026-12-28 00:00:00', $weekly));
		self::assertSame('2026-12-29 00:00:00', Recurrence::shiftStart('2026-12-22 00:00:00', null, '2026-12-29 00:00:00', $weekly));
		self::assertNull(Recurrence::shiftStart(null, '2026-12-21 00:00:00', '2026-12-28 00:00:00', $weekly));
	}
}
