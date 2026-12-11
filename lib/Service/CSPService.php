<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Security\CspNonceProvider;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;

/**
 * Centralized CSP policy management for PlanCheck (ticketcheck pattern).
 * Nonces come from CspNonceProvider so core layouts and app inline
 * scripts stay aligned.
 */
class CSPService
{
	public function __construct(
		private readonly CspNonceProvider $nonceProvider,
	) {
	}

	public function getDefaultPolicy(): ContentSecurityPolicy
	{
		$policy = new ContentSecurityPolicy();
		$policy->addAllowedScriptDomain("'self'");
		$policy->addAllowedStyleDomain("'self'");
		$policy->addAllowedImageDomain("'self'");
		$policy->addAllowedImageDomain('data:');
		$policy->addAllowedImageDomain('blob:');
		$policy->addAllowedFontDomain("'self'");
		$policy->addAllowedFontDomain('data:');
		$policy->addAllowedMediaDomain("'self'");
		$policy->addAllowedMediaDomain('blob:');
		$policy->addAllowedConnectDomain("'self'");
		$policy->addAllowedFrameAncestorDomain('none');
		return $policy;
	}

	public function getGuestPortalPolicy(): ContentSecurityPolicy
	{
		return $this->getDefaultPolicy();
	}

	public function getMainAppPolicy(): ContentSecurityPolicy
	{
		$policy = $this->getDefaultPolicy();
		// NC user chrome + theming emits inline styles; same residual as core's
		// default CSP builder on current NC versions (ticketcheck precedent).
		$policy->allowInlineStyle(true);
		return $policy;
	}

	public function applyPolicyWithNonce(TemplateResponse $response, string $context): TemplateResponse
	{
		$policy = $context === 'guest' ? $this->getGuestPortalPolicy() : $this->getMainAppPolicy();
		$nonce = $this->nonceProvider->getNonce();
		$params = $response->getParams();
		$params['cspNonce'] = $nonce;
		$params['csp_nonce'] = $nonce;
		$response->setParams($params);
		$response->setContentSecurityPolicy($policy);
		return $response;
	}
}
