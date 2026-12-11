<?php

declare(strict_types=1);

namespace OCA\PlanCheck\License;

/**
 * PLC2 wire format (learncheck LRC2 shape, plancheck product):
 * `PLC2.<payload_b64url>.<signature_b64url>`, Ed25519 detached signature
 * over the canonical payload bytes.
 *
 * Canonical payload key order: v, product, customerId, issuedAt,
 * validUntil, mobileSeats, tier — JSON_UNESCAPED_UNICODE|UNESCAPED_SLASHES.
 *
 * PLC2 is RESERVED in sbdlicenseops (PBQ-2): minting stays blocked there
 * until ACTIVE registration. App-side verification therefore resolves the
 * vendor public key from app config at provision time and FAILS CLOSED
 * while no key is provisioned — an unprovisioned install is simply
 * unlicensed (locked guest/chain/companion surfaces, core board free).
 * Production key provisioning is owed at ACTIVE registration (env_gap).
 */
final class Plc2Codec
{
	public const FORMAT = 'PLC2';
	public const VERSION = 2;
	public const PRODUCT = 'plancheck';

	public const TIER_ORG = 'org';
	public const TIER_EDU = 'edu';

	public const ERROR_INVALID_FORMAT = 'invalid_format';
	public const ERROR_INVALID_SIGNATURE = 'invalid_signature';
	public const ERROR_INVALID_PAYLOAD = 'invalid_payload';
	public const ERROR_NO_KEY = 'no_key_provisioned';

	public function __construct(private readonly string $publicKeyBytes)
	{
	}

	public static function normalizeWireKey(string $wireKey): string
	{
		return preg_replace('/\s+/u', '', $wireKey) ?? trim($wireKey);
	}

	/** @return array{payload: array<string,mixed>, payloadB64: string, signatureB64: string}|null */
	public function parseAndVerify(string $wireKey): ?array
	{
		return $this->classifyError($wireKey) === '' ? $this->decodeUnchecked(self::normalizeWireKey($wireKey)) : null;
	}

	public function classifyError(string $wireKey): string
	{
		if ($this->publicKeyBytes === '' || strlen($this->publicKeyBytes) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
			return self::ERROR_NO_KEY;
		}
		$wireKey = self::normalizeWireKey($wireKey);
		$parts = explode('.', $wireKey);
		if (count($parts) !== 3 || $parts[0] !== self::FORMAT) {
			return self::ERROR_INVALID_FORMAT;
		}
		$payloadBytes = self::base64urlDecode($parts[1]);
		$signature = self::base64urlDecode($parts[2]);
		if ($payloadBytes === false || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
			return self::ERROR_INVALID_FORMAT;
		}
		if (!sodium_crypto_sign_verify_detached($signature, $payloadBytes, $this->publicKeyBytes)) {
			return self::ERROR_INVALID_SIGNATURE;
		}
		try {
			$payload = json_decode($payloadBytes, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return self::ERROR_INVALID_PAYLOAD;
		}
		if (!is_array($payload) || !self::validatePayloadFields($payload)) {
			return self::ERROR_INVALID_PAYLOAD;
		}
		if (!hash_equals(self::canonicalJson($payload), $payloadBytes)) {
			return self::ERROR_INVALID_PAYLOAD;
		}
		return '';
	}

	/** @param array<string,mixed> $payload */
	public static function validatePayloadFields(array $payload): bool
	{
		if (($payload['v'] ?? null) !== self::VERSION) {
			return false;
		}
		if (($payload['product'] ?? null) !== self::PRODUCT) {
			return false;
		}
		$customerId = $payload['customerId'] ?? null;
		if (!is_string($customerId) || !preg_match('/^[a-z0-9-]{3,64}$/', $customerId)) {
			return false;
		}
		foreach (['issuedAt', 'validUntil'] as $f) {
			$val = $payload[$f] ?? null;
			if (!is_string($val) || !self::isValidYmd($val)) {
				return false;
			}
		}
		if ($payload['validUntil'] < $payload['issuedAt']) {
			return false;
		}
		$seats = $payload['mobileSeats'] ?? null;
		if (!is_int($seats) || $seats < 1 || $seats > 100000) {
			return false;
		}
		$tier = $payload['tier'] ?? null;
		return $tier === self::TIER_ORG || $tier === self::TIER_EDU;
	}

	public static function isValidOn(string $validUntil, string $today): bool
	{
		return $today <= $validUntil;
	}

	/** @param array<string,mixed> $payload */
	public static function canonicalJson(array $payload): string
	{
		foreach (['v', 'product', 'customerId', 'issuedAt', 'validUntil', 'mobileSeats', 'tier'] as $key) {
			if (!is_scalar($payload[$key] ?? null)) {
				throw new \RuntimeException('PLC2 canonical payload non-scalar field: ' . $key);
			}
		}
		$ordered = [
			'v' => (int)$payload['v'],
			'product' => (string)$payload['product'],
			'customerId' => (string)$payload['customerId'],
			'issuedAt' => (string)$payload['issuedAt'],
			'validUntil' => (string)$payload['validUntil'],
			'mobileSeats' => (int)$payload['mobileSeats'],
			'tier' => (string)$payload['tier'],
		];
		$json = json_encode($ordered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($json === false) {
			throw new \RuntimeException('PLC2 canonical JSON encode failed.');
		}
		return $json;
	}

	/** @return array{payload: array<string,mixed>, payloadB64: string, signatureB64: string}|null */
	private function decodeUnchecked(string $wireKey): ?array
	{
		$parts = explode('.', $wireKey);
		if (count($parts) !== 3) {
			return null;
		}
		$payloadBytes = self::base64urlDecode($parts[1]);
		if ($payloadBytes === false) {
			return null;
		}
		$payload = json_decode($payloadBytes, true, 16);
		if (!is_array($payload)) {
			return null;
		}
		return ['payload' => $payload, 'payloadB64' => $parts[1], 'signatureB64' => $parts[2]];
	}

	private static function isValidYmd(string $v): bool
	{
		$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
		return $d !== false && $d->format('Y-m-d') === $v;
	}

	public static function base64urlEncode(string $bytes): string
	{
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}

	public static function base64urlDecode(string $s): string|false
	{
		$pad = strlen($s) % 4;
		if ($pad !== 0) {
			$s .= str_repeat('=', 4 - $pad);
		}
		return base64_decode(strtr($s, '-_', '+/'), true);
	}
}
