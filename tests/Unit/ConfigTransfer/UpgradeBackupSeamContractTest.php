<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\ConfigTransfer;

use OCA\PlanCheck\Service\UpgradeBackupService;
use PHPUnit\Framework\TestCase;

/**
 * App-owned seam pin (NOT pack-synced).
 *
 * The synced config-transfer engine (TransferService / TransferApplyJob)
 * locks against `Service\UpgradeBackupService::LOCK_KEY`. PlanCheck
 * shipped without that class: the first live transfer apply fatals with
 * "Class ... not found" inside TransferApplyJob::run() and the apply
 * silently never happens (job errored, value unchanged, status stuck
 * at "queued"). Homecheck precedent: a lock-contract stub suffices —
 * PlanCheck has no snapshot/restore facility (createSafetySnapshot
 * returns null per contract). Pin both directions so neither the seam
 * nor its consumers can drift apart again.
 */
final class UpgradeBackupSeamContractTest extends TestCase
{
	public function testLockKeySeamExists(): void
	{
		self::assertTrue(class_exists(UpgradeBackupService::class));
		self::assertSame('plancheck-upgrade-backup', UpgradeBackupService::LOCK_KEY);
	}

	public function testSyncedEngineConsumesTheSeam(): void
	{
		foreach (['lib/BackgroundJob/TransferApplyJob.php', 'lib/ConfigTransfer/TransferService.php'] as $file) {
			$source = file_get_contents(__DIR__ . '/../../../' . $file);
			self::assertIsString($source, $file);
			self::assertStringContainsString('UpgradeBackupService::LOCK_KEY', $source, $file);
		}
	}
}
