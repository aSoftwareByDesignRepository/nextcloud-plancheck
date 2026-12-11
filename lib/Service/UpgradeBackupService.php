<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PlanCheck\Service;

/**
 * Shared upgrade-backup lock contract (family convention).
 *
 * PlanCheck has no snapshot/restore facility — TransferHooks::
 * createSafetySnapshot() returns null per contract (BackupBeforeUpdate
 * writes a diagnostic manifest only). This stub exists so the synced
 * config-transfer engine (TransferService / TransferApplyJob) can lock
 * against the same family key a backup restore would hold exclusively.
 * Live proof (2026-12-10): without this class the TransferApplyJob
 * fatals with "Class OCA\PlanCheck\Service\UpgradeBackupService not
 * found" and the apply never runs. If a real snapshot service lands
 * later it must keep this constant and take over the lock contract.
 */
final class UpgradeBackupService
{
	public const LOCK_KEY = 'plancheck-upgrade-backup';
}
