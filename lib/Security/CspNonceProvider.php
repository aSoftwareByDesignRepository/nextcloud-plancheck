<?php

declare(strict_types=1);

/**
 * Abstraction over Nextcloud's CSP script nonce source (ticketcheck pattern).
 * Core exposes the nonce manager as a private OC\ class; this wrapper keeps
 * plancheck code on an app-owned contract.
 */

namespace OCA\PlanCheck\Security;

use OC\Security\CSP\ContentSecurityPolicyNonceManager;

class CspNonceProvider
{
	public function __construct(
		private readonly ContentSecurityPolicyNonceManager $nonceManager,
	) {
	}

	public function getNonce(): string
	{
		return $this->nonceManager->getNonce();
	}
}
