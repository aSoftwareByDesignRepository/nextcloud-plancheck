<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Support;

/**
 * ProjectTimeWriteFacade sourceKey factory (PBQ-3 decision).
 *
 * The spec's examples (`pc-<cardId>`, `plc-<cardId>-<seq>`) fail the
 * facade's ^[a-z0-9-]{8,64}$ rule for small card ids, so the key is
 * zero-padded and always ≥ 8 chars, at any card/seq magnitude:
 *   plc-card000042-0001  (18 chars)
 *
 * The facade treats the same sourceKey as an UPSERT, so the sequence is
 * allocated by TimeBridgeService inside the booking transaction and
 * persisted in plc_time_bookings before the facade call.
 */
final class SourceKeyFactory
{
	public static function forCard(int $cardId, int $seq): string
	{
		if ($cardId <= 0 || $seq <= 0) {
			throw new \InvalidArgumentException('cardId and seq must be positive');
		}
		$key = sprintf('plc-card%06d-%04d', $cardId, $seq);
		if (!preg_match('/^[a-z0-9-]{8,64}$/', $key)) {
			throw new \InvalidArgumentException('Generated sourceKey violates facade pattern: ' . $key);
		}
		return $key;
	}
}
