<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Support;

/**
 * S8 (FM-DP-03): the supported RRULE subset -
 * `FREQ=DAILY|WEEKLY|MONTHLY;INTERVAL=<1..30>[;UNTIL=<YYYYMMDD>]`,
 * canonical uppercase order. Dates are calendar days (a due date is a date,
 * not an instant); the time-of-day suffix is preserved. No background job
 * ever computes this - an occurrence is created only when a card completes.
 */
final class Recurrence
{
	public const FREQS = ['DAILY', 'WEEKLY', 'MONTHLY'];
	public const MAX_INTERVAL = 30;
	public const MAX_LENGTH = 255;

	/**
	 * @return array{freq:string,interval:int,until:?string}|null null for an absent rule
	 * @throws \InvalidArgumentException on anything outside the subset
	 */
	public static function parse(?string $rule): ?array
	{
		$rule = trim((string)$rule);
		if ($rule === '') {
			return null;
		}
		if (strlen($rule) > self::MAX_LENGTH) {
			throw new \InvalidArgumentException('recurrence_too_long');
		}
		$map = [];
		foreach (explode(';', $rule) as $part) {
			$kv = explode('=', $part, 2);
			if (count($kv) !== 2) {
				throw new \InvalidArgumentException('recurrence_invalid');
			}
			$key = strtoupper(trim($kv[0]));
			$value = strtoupper(trim($kv[1]));
			if ($key === '' || $value === '' || isset($map[$key])) {
				throw new \InvalidArgumentException('recurrence_invalid');
			}
			$map[$key] = $value;
		}
		if (array_diff(array_keys($map), ['FREQ', 'INTERVAL', 'UNTIL']) !== []
			|| !isset($map['FREQ']) || !in_array($map['FREQ'], self::FREQS, true)) {
			throw new \InvalidArgumentException('recurrence_invalid');
		}
		$interval = $map['INTERVAL'] ?? '1';
		if (preg_match('/^\d{1,2}$/', $interval) !== 1 || (int)$interval < 1 || (int)$interval > self::MAX_INTERVAL) {
			throw new \InvalidArgumentException('recurrence_invalid');
		}
		$until = $map['UNTIL'] ?? null;
		if ($until !== null) {
			$date = \DateTimeImmutable::createFromFormat('!Ymd', $until);
			if ($date === false || $date->format('Ymd') !== $until) {
				throw new \InvalidArgumentException('recurrence_invalid');
			}
		}
		return ['freq' => $map['FREQ'], 'interval' => (int)$interval, 'until' => $until];
	}

	/** Stored form: uppercase, fixed part order, INTERVAL always explicit. */
	public static function canonical(?string $rule): ?string
	{
		$parsed = self::parse($rule);
		if ($parsed === null) {
			return null;
		}
		$out = 'FREQ=' . $parsed['freq'] . ';INTERVAL=' . $parsed['interval'];
		if ($parsed['until'] !== null) {
			$out .= ';UNTIL=' . $parsed['until'];
		}
		return $out;
	}

	/**
	 * Next due date-time, or null when UNTIL (inclusive) stops the series.
	 *
	 * @param array{freq:string,interval:int,until:?string} $parsed
	 */
	public static function nextDue(array $parsed, ?string $previousDue, string $now): ?string
	{
		$base = ($previousDue !== null && trim($previousDue) !== '') ? substr(trim($previousDue), 0, 19) : $now;
		$next = self::add($base, $parsed['freq'], $parsed['interval']);
		if ($parsed['until'] !== null && substr($next, 0, 10) > self::untilYmd($parsed['until'])) {
			return null;
		}
		return $next;
	}

	/**
	 * Start shifted by the same day delta the due date moved (or by the rule's
	 * interval when the card had no due date).
	 *
	 * @param array{freq:string,interval:int,until:?string} $parsed
	 */
	public static function shiftStart(?string $start, ?string $previousDue, string $nextDue, array $parsed): ?string
	{
		if ($start === null || trim($start) === '') {
			return null;
		}
		$start = substr(trim($start), 0, 19);
		if ($previousDue !== null && trim($previousDue) !== '') {
			$delta = self::daysBetween(substr($previousDue, 0, 10), substr($nextDue, 0, 10));
			$day = (new \DateTimeImmutable(substr($start, 0, 10)))->modify(($delta >= 0 ? '+' : '') . $delta . ' days');
			return $day->format('Y-m-d') . substr($start, 10);
		}
		return self::add($start, $parsed['freq'], $parsed['interval']);
	}

	/** Add one interval to a `Y-m-d[ H:i:s]` value; monthly clamps to the month's last day. */
	public static function add(string $base, string $freq, int $interval): string
	{
		$date = substr($base, 0, 10);
		$time = substr($base, 10);
		$day = new \DateTimeImmutable($date);
		if ($freq === 'DAILY') {
			$day = $day->modify('+' . $interval . ' days');
		} elseif ($freq === 'WEEKLY') {
			$day = $day->modify('+' . (7 * $interval) . ' days');
		} else {
			$year = (int)$day->format('Y');
			$month = (int)$day->format('n');
			$dom = (int)$day->format('j');
			$total = $year * 12 + ($month - 1) + $interval;
			$newYear = intdiv($total, 12);
			$newMonth = $total % 12 + 1;
			$lastDay = (int)(new \DateTimeImmutable(sprintf('%04d-%02d-01', $newYear, $newMonth)))->format('t');
			$day = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $newYear, $newMonth, min($dom, $lastDay)));
		}
		return $day->format('Y-m-d') . $time;
	}

	public static function daysBetween(string $fromYmd, string $toYmd): int
	{
		$from = new \DateTimeImmutable($fromYmd);
		$to = new \DateTimeImmutable($toYmd);
		return (int)$from->diff($to)->format('%r%a');
	}

	private static function untilYmd(string $until): string
	{
		return substr($until, 0, 4) . '-' . substr($until, 4, 2) . '-' . substr($until, 6, 2);
	}
}
