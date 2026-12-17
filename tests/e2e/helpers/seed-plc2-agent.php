#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * E2E-only helper (FM-OV-10): provision a real PLC2 license via
 * sbdlicenseops and mint/revoke scoped agent tokens on the dev stack.
 *
 * The minted PLC2 wire key verifies under plancheck's EMBEDDED production
 * vendor key — this is the full mint→verify round trip, not a fixture.
 *
 * Usage (from nextcloud/):
 *   docker exec -u www-data nextcloud-app php \
 *     /var/www/html/custom_apps/plancheck/tests/e2e/helpers/seed-plc2-agent.php \
 *     seed | clear | mint-agent <uid> [scope ...] | revoke-agent <raw-token>
 */

$nextcloudRoot = getenv('NEXTCLOUD_ROOT') ?: '/var/www/html';
require_once rtrim($nextcloudRoot, '/') . '/lib/base.php';

use OCP\Server;

$action = strtolower((string)($argv[1] ?? ''));

/** Real mint via the vendor signing key (sbd_signing_key_path). */
function seedPlc2License(): void
{
	$appManager = Server::get(\OCP\App\IAppManager::class);
	if (!$appManager->isEnabledForUser('sbdlicenseops')) {
		fwrite(STDERR, "sbdlicenseops is not enabled on this stack.\n");
		exit(2);
	}
	$appManager->loadApp('sbdlicenseops');
	$generator = Server::get(\OCA\SbdLicenseOps\Service\LicenseKeyGeneratorService::class);
	$minted = $generator->generate(
		'plancheck',
		'e2e-plc2',
		['mobileSeats' => 10, 'tierEdu' => 0],
		(new \DateTimeImmutable('today +1 year'))->format('Y-m-d'),
	);
	$wireKey = (string)($minted['wireKey'] ?? '');
	if ($wireKey === '') {
		fwrite(STDERR, "sbdlicenseops returned no PLC2 wire key.\n");
		exit(2);
	}
	Server::get(\OCP\IConfig::class)->setAppValue('plancheck', 'license_key', $wireKey);
	$state = Server::get(\OCA\PlanCheck\Service\LicenseService::class)->state();
	echo json_encode([
		'stored' => true,
		'licensed' => $state['licensed'],
		'seats' => $state['seats'],
		'tier' => $state['tier'],
		'validUntil' => $state['validUntil'],
		'keyPrefix' => $minted['keyPrefix'] ?? '',
	], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

function clearPlc2License(): void
{
	Server::get(\OCP\IConfig::class)->deleteAppValue('plancheck', 'license_key');
	echo "{\"cleared\":true}\n";
}

function mintAgent(string $uid, array $scopes): void
{
	if ($scopes === []) {
		$scopes = ['plancheck:overview:read'];
	}
	$tokens = Server::get(\OCA\PlanCheck\Agent\AgentTokenService::class);
	try {
		[$raw, $entity] = $tokens->mint($uid, 'e2e-agent', $scopes, time());
	} catch (\Throwable $e) {
		fwrite(STDERR, 'mint failed: ' . $e->getMessage() . "\n");
		exit(2);
	}
	echo json_encode([
		'raw' => $raw,
		'id' => $entity->getId(),
		'uid' => $uid,
		'scopes' => $scopes,
	], JSON_UNESCAPED_SLASHES) . "\n";
}

function revokeAgent(string $raw): void
{
	$tokens = Server::get(\OCA\PlanCheck\Agent\AgentTokenService::class);
	try {
		$entity = $tokens->resolve($raw, time());
		$tokens->revoke($entity, time());
		echo "{\"revoked\":true}\n";
	} catch (\Throwable $e) {
		fwrite(STDERR, 'revoke failed: ' . $e->getMessage() . "\n");
		exit(2);
	}
}

switch ($action) {
	case 'seed':
		seedPlc2License();
		break;
	case 'clear':
		clearPlc2License();
		break;
	case 'mint-agent':
		$uid = (string)($argv[2] ?? '');
		if ($uid === '') {
			fwrite(STDERR, "mint-agent requires a uid.\n");
			exit(2);
		}
		mintAgent($uid, array_slice($argv, 3));
		break;
	case 'revoke-agent':
		$raw = (string)($argv[2] ?? '');
		if ($raw === '') {
			fwrite(STDERR, "revoke-agent requires the raw token.\n");
			exit(2);
		}
		revokeAgent($raw);
		break;
	default:
		fwrite(STDERR, "Usage: seed|clear|mint-agent <uid> [scope...]|revoke-agent <raw>\n");
		exit(2);
}
