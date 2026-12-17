<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\License\Plc2Codec;
use OCP\IConfig;

/**
 * PLC2 license state + gates (spec §14): the free web board is never
 * gated; the licensed PLC2 surfaces are the guest portal, the evidence
 * chain (enablement), and the companion app.
 *
 * PLC2 is ACTIVE in sbdlicenseops (OW-06) — verification runs against the
 * embedded `VendorPublicKey` production key and still fails closed: a
 * broken key configuration ⇒ unlicensed.
 */
class LicenseService
{
	public function __construct(private readonly IConfig $config)
	{
	}

	/**
	 * @return array{licensed: bool, error: string, seats: int, tier: string, validUntil: string, customerId: string}
	 */
	public function state(): array
	{
		$empty = ['licensed' => false, 'error' => Plc2Codec::ERROR_NO_KEY, 'seats' => 0, 'tier' => '', 'validUntil' => '', 'customerId' => ''];
		$key = trim((string)$this->config->getAppValue('plancheck', 'license_key', ''));
		if ($key === '') {
			$empty['error'] = 'no_key';
			return $empty;
		}
		$error = Plc2Codec::classifyError($key);
		if ($error !== '') {
			$empty['error'] = $error;
			return $empty;
		}
		$parsed = Plc2Codec::parseAndVerify($key);
		if ($parsed === null) {
			return $empty;
		}
		$p = $parsed['payload'];
		$today = gmdate('Y-m-d');
		$validUntil = (string)$p['validUntil'];
		$licensed = Plc2Codec::isValidOn($validUntil, $today);
		return [
			'licensed' => $licensed,
			'error' => $licensed ? '' : 'expired',
			'seats' => (int)$p['mobileSeats'],
			'tier' => (string)$p['tier'],
			'validUntil' => $validUntil,
			'customerId' => (string)$p['customerId'],
		];
	}

	public function isLicensed(): bool
	{
		return $this->state()['licensed'];
	}

	/** PLC2 web gate — externally-facing guest portal (spec §14). */
	public function canUseGuestPortal(): bool
	{
		return $this->isLicensed();
	}

	/** PLC2 web gate — enabling/using the evidence chain (spec §14). */
	public function canUseEvidenceChain(): bool
	{
		return $this->isLicensed();
	}

	/** PLC2 seat gate — companion app authentication (spec §14). */
	public function canUseCompanion(): bool
	{
		return $this->isLicensed();
	}

	/** Store a PLC2 key (admin settings surface). Never log the key. */
	public function storeKey(string $wireKey): string
	{
		$error = Plc2Codec::classifyError($wireKey);
		if ($error === Plc2Codec::ERROR_NO_KEY) {
			// Broken vendor-key configuration: accept storage so repair is
			// one config step, but report the state honestly — verification
			// cannot pass while the key configuration is broken.
			$this->config->setAppValue('plancheck', 'license_key', Plc2Codec::normalizeWireKey($wireKey));
			return $error;
		}
		if ($error !== '') {
			return $error;
		}
		$this->config->setAppValue('plancheck', 'license_key', Plc2Codec::normalizeWireKey($wireKey));
		return '';
	}
}
