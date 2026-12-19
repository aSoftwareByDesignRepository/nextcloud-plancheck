<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Support;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Nextcloud locking providers are NON-blocking: acquireLock throws
 * LockedException immediately when the key is held. Short critical
 * sections (board mutation, book-time, chain append) must SERIALIZE
 * legitimate concurrent writers, not 500 — so poll with backoff
 * (up to ~5s, far longer than any of these sections run) and only
 * give up (rethrow) when the holder is genuinely stuck.
 */
final class ExclusiveLock {
	public static function acquireLock(ILockingProvider $provider, string $key): void {
		for ($i = 0; $i < 100; $i++) {
			try {
				$provider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
				return;
			} catch (LockedException) {
				usleep(50_000);
			}
		}
		$provider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
	}
}
