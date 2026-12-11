<?php

declare(strict_types=1);

/**
 * PlanCheck wiring for the shared transfer engine. Access door lives in
 * app-local appconfig — there is no platform restriction mirror, so the
 * app has no mirrored keys (the door fails closed on empty scopes, hence
 * no cross-key invariant needs an atomic writer either; ticketcheck
 * precedent).
 *
 *  - requireTransferAdmin gates on the app's real door-admin role
 *    (PermissionService::isAppAdmin — NC system admins, configured
 *    app-admin group members and configured app-admin uids).
 *  - validateValue/normalizeValue run the SAME rules the settings write
 *    path applies (SettingsController::saveAccess: mode enum, JSON
 *    uid/gid lists with existence checks + trim/dedupe storage form,
 *    '1'/'0' flags, attachment size clamp 1..500).
 *  - securityRelevantKeys/settingsSectionForKey delegate to the manifest.
 *  - createSafetySnapshot: PlanCheck has no UpgradeBackupService-grade
 *    snapshot facility (BackupBeforeUpdate writes a diagnostic manifest
 *    only) — returns null per contract; replace mode is NC-admin-only +
 *    maintenance-mode + typed REPLACE regardless. The app-owned
 *    Service\UpgradeBackupService stub provides only the LOCK_KEY the
 *    synced engine locks against (homecheck precedent).
 *  - auditEvent writes to the app log — PlanCheck has no admin audit
 *    table (plc_activity is board-scoped product data, not admin audit).
 */

namespace OCA\PlanCheck\ConfigTransfer;

use OCA\PlanCheck\Exception\ForbiddenRoleException;
use OCA\PlanCheck\Service\PermissionService;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

final class TransferHooks implements ConfigTransferHooks
{
	/** JSON list-of-strings storage (uid lists). */
	private const UID_LIST_KEYS = [
		'access_allowed_users',
		'app_admin_users',
	];

	private const MAX_VALUE_LENGTH = 65536;

	public function __construct(
		private readonly PermissionService $permissions,
		private readonly TransferManifest $manifest,
		private readonly IUserManager $users,
		private readonly IGroupManager $groups,
		private readonly LoggerInterface $logger,
	) {
	}

	public function requireTransferAdmin(string $uid): void
	{
		if ($uid === '' || !$this->permissions->isAppAdmin($uid)) {
			throw new ForbiddenRoleException();
		}
	}

	public function validateValue(string $key, string $value): ?string
	{
		try {
			$this->normalize($key, $value);
			return null;
		} catch (\InvalidArgumentException $e) {
			return $e->getMessage() !== '' ? $e->getMessage() : 'INVALID_VALUE';
		} catch (\JsonException) {
			return 'INVALID_JSON';
		} catch (\Throwable) {
			return 'INVALID_VALUE';
		}
	}

	public function normalizeValue(string $key, string $value): string
	{
		try {
			return $this->normalize($key, $value);
		} catch (\Throwable) {
			return $value; // validateValue already rejected bad input
		}
	}

	/**
	 * Dry-run validation of the mirrored key set. PlanCheck declares no
	 * mirrored keys — the door fails closed on empty scopes, and the
	 * settings API imposes no cross-key invariant (parity wins).
	 *
	 * @param array<string,string> $keyValues
	 */
	public function validateMirrored(array $keyValues): ?string
	{
		return null;
	}

	/**
	 * No mirrored keys — the engine never calls this for PlanCheck.
	 *
	 * @param array<string,string> $keyValues
	 */
	public function writeMirrored(array $keyValues): void
	{
	}

	/** @return list<string> */
	public function securityRelevantKeys(): array
	{
		$out = [];
		foreach ($this->manifest->keys() as $key => $spec) {
			if (($spec['security'] ?? false) === true) {
				$out[] = (string)$key;
			}
		}
		return $out;
	}

	public function createSafetySnapshot(string $reason): ?string
	{
		return null; // no UpgradeBackupService-grade facility (see docblock)
	}

	public function settingsSectionForKey(string $key): ?string
	{
		$section = ($this->manifest->keySpec($key) ?? [])['section'] ?? null;
		return is_string($section) && $section !== '' ? $section : null;
	}

	/** @param array<string,mixed> $details */
	public function auditEvent(string $action, string $actor, array $details): void
	{
		try {
			$this->logger->info('plancheck: config transfer ' . $action, [
				'app' => 'plancheck',
				'actor' => $actor === '' ? 'cli' : $actor,
				'details' => $details,
			]);
		} catch (\Throwable) {
			// audit seam must never break the transfer itself
		}
	}

	/** Mirrors SettingsController::saveAccess storage rules exactly. */
	private function normalize(string $key, string $value): string
	{
		if (mb_strlen($value) > self::MAX_VALUE_LENGTH) {
			throw new \InvalidArgumentException('value_too_long');
		}
		return match ($key) {
			'access_mode' => in_array($value, ['open', 'restricted'], true)
				? $value
				: throw new \InvalidArgumentException('mode_invalid'),
			'access_allowed_users', 'app_admin_users' => $this->normalizeIdList($value, fn (string $s): bool => $this->users->get($s) !== null),
			'access_allowed_groups' => $this->normalizeIdList($value, fn (string $s): bool => $this->groups->groupExists($s)),
			'app_admin_group' => $this->normalizeGroup($value),
			'guest_portal_enabled', 'evidence_chain_default' => ($value === '1' || $value === '0')
				? $value
				: throw new \InvalidArgumentException('flag_invalid'),
			'attachment_max_mb' => $this->normalizeSize($value),
			'license_key' => $value,
			default => $value,
		};
	}

	/** @param callable(string):bool $exists — settings API: trim, skip empty, existence-check, dedupe, JSON-encode */
	private function normalizeIdList(string $value, callable $exists): string
	{
		try {
			$list = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw $e;
		}
		if (!is_array($list)) {
			throw new \InvalidArgumentException('list_invalid');
		}
		$out = [];
		foreach ($list as $item) {
			if (!is_string($item)) {
				throw new \InvalidArgumentException('entry_not_found');
			}
			$s = trim($item);
			if ($s === '') {
				continue;
			}
			if (!$exists($s)) {
				throw new \InvalidArgumentException('entry_not_found');
			}
			$out[] = $s;
		}
		return (string)json_encode(array_values(array_unique($out)));
	}

	private function normalizeGroup(string $value): string
	{
		$g = trim($value);
		if ($g !== '' && !$this->groups->groupExists($g)) {
			throw new \InvalidArgumentException('group_not_found');
		}
		return $g;
	}

	private function normalizeSize(string $value): string
	{
		if (!preg_match('/^\d+$/', trim($value))) {
			throw new \InvalidArgumentException('size_invalid');
		}
		$mb = (int)$value;
		if ($mb < 1 || $mb > 500) {
			throw new \InvalidArgumentException('size_invalid');
		}
		return (string)$mb;
	}
}
