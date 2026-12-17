<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Agent;

use OCA\PlanCheck\Service\LicenseService;

/**
 * Per-request seat entitlement for agent requests (FM-OV-10, suite BQ-3 /
 * BQ-OV-6 (a)): agent reads ride the PLC2 companion seat. Delegates to the
 * app's license authority — a lapsed or absent PLC2 key kills the token on
 * its next call, without waiting for token expiry.
 *
 * Distinct from the family-default 403 `agent_seat_revoked`: the overview
 * spec pins the PLC2 shape — 402 `license_required` (AC-10.4), matching
 * every other PLC2-gated surface in this app.
 */
final class PlanCheckAgentSeatGate implements AgentSeatGate
{
	public function __construct(
		private readonly LicenseService $license,
	) {
	}

	public function assertEntitled(string $uid): void
	{
		try {
			if ($this->license->canUseCompanion()) {
				return;
			}
		} catch (AgentException $e) {
			throw $e;
		} catch (\Throwable) {
		}
		throw new AgentException(
			'license_required',
			'This agent token has no active PLC2 entitlement.',
			402,
		);
	}
}
