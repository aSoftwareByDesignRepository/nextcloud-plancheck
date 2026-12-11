<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Exception\ValidationException;
use OCP\ICacheFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Fixed-window rate limits (spec §12): mutations 60/min/user, card-create
 * 120/min/user, comments 30/min/actor (also enforced in CommentService
 * against the DB), import 1 concurrent + 10/day/user.
 *
 * Buckets live in the distributed cache; a cache outage fails open for
 * reads of the budget (never a hard outage) but the DB-backed comment
 * limit still applies.
 */
class RateLimitService
{
	public function __construct(private readonly ICacheFactory $cacheFactory, private readonly ILockingProvider $locking)
	{
	}

	/** @throws ValidationException code=rate_limited (serialized 429) */
	public function assertWithin(string $bucket, string $actorUid, int $limit, int $windowSeconds): void
	{
		if (!$this->consume($bucket, $actorUid, $limit, $windowSeconds)) {
			throw new ValidationException(['rate' => 'rate_limited'], 'rate_limited');
		}
	}

	public function consume(string $bucket, string $actorUid, int $limit, int $windowSeconds): bool
	{
		try {
			$cache = $this->cacheFactory->createDistributed('plancheck_ratelimit');
			$window = intdiv(time(), max(1, $windowSeconds));
			$key = hash('sha256', $bucket . '|' . $actorUid . '|' . $windowSeconds . '|' . $window);
			$count = (int)($cache->get($key) ?? 0);
			if ($count >= $limit) {
				return false;
			}
			$cache->set($key, $count + 1, $windowSeconds);
			return true;
		} catch (\Throwable) {
			return true;
		}
	}

	public function mutations(string $uid): void
	{
		$this->assertWithin('mutations', $uid, 60, 60);
	}

	public function cardCreates(string $uid): void
	{
		$this->assertWithin('card_create', $uid, 120, 60);
	}

	/** Import slot (spec sec.12: 1 concurrent import per user). Implemented on the DB locking provider: its acquire is non-blocking (throws LockedException when held), which is exactly slot semantics. (ICache has no atomic add() in NC35 - a cache-based version silently failed open.) Fails open on provider outage, like consume(). */
	public function acquireImportSlot(string $uid): bool
	{
		try {
			$this->locking->acquireLock(hash('sha256', 'import-concurrent|' . $uid), ILockingProvider::LOCK_EXCLUSIVE);
			return true;
		} catch (LockedException) {
			return false;
		} catch (\Throwable) {
			return true;
		}
	}

	public function releaseImportSlot(string $uid): void
	{
		try {
			$this->locking->releaseLock(hash('sha256', 'import-concurrent|' . $uid), ILockingProvider::LOCK_EXCLUSIVE);
		} catch (\Throwable) {
		}
	}
}
