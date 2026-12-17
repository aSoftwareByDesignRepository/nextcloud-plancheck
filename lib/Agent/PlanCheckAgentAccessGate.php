<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Agent;

use OCA\PlanCheck\Service\PermissionService;

/**
 * App-door adapter: the agent surface honours the exact same access policy
 * as the web UI. canUseApp = the app access door; canAdminister = app
 * admins (isAppAdmin, which already includes server admins) — matching who
 * may reach the settings pages that host the "AI access (MCP)" section.
 */
final class PlanCheckAgentAccessGate implements AgentAccessGate
{
	public function __construct(
		private readonly PermissionService $perms,
	) {
	}

	public function canUseApp(string $uid): bool
	{
		return $this->perms->canAccessApp($uid);
	}

	public function canAdminister(string $uid): bool
	{
		return $this->perms->isAppAdmin($uid);
	}
}
