<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Service\RateLimitService;
use OCP\ICacheFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;

/** Spec sec.12: import is 1-concurrent per user (slot acquire/release, fail-open on outage). */
final class RateLimitImportSlotTest extends TestCase {
	private function svc(ILockingProvider $locking): RateLimitService {
		return new RateLimitService($this->createMock(ICacheFactory::class), $locking);
	}

	public function testSlotBlocksSecondConcurrentAndReleaseFrees(): void {
		$held = [];
		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('acquireLock')->willReturnCallback(function ($k) use (&$held) {
			if (isset($held[$k])) throw new LockedException($k);
			$held[$k] = true;
		});
		$locking->method('releaseLock')->willReturnCallback(function ($k) use (&$held) { unset($held[$k]); });
		$svc = $this->svc($locking);
		$this->assertTrue($svc->acquireImportSlot('alice'));
		$this->assertFalse($svc->acquireImportSlot('alice'), 'second concurrent import must be refused');
		$this->assertTrue($svc->acquireImportSlot('bob'), 'slot is per-user');
		$svc->releaseImportSlot('alice');
		$this->assertTrue($svc->acquireImportSlot('alice'), 'release frees the slot');
	}

	public function testSlotFailsOpenOnProviderOutage(): void {
		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('acquireLock')->willThrowException(new \Exception('lock provider down'));
		$locking->method('releaseLock')->willThrowException(new \Exception('lock provider down'));
		$svc = $this->svc($locking);
		$this->assertTrue($svc->acquireImportSlot('alice'));
		$svc->releaseImportSlot('alice'); // must not throw
		$this->addToAssertionCount(1);
	}
}
