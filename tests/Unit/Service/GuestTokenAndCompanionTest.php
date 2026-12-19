<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\GuestToken;
use OCA\PlanCheck\Db\GuestTokenMapper;
use OCA\PlanCheck\Db\MobileIdem;
use OCA\PlanCheck\Db\MobileIdemMapper;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\ActivityService;
use OCA\PlanCheck\Service\BoardService;
use OCA\PlanCheck\Service\CardService;
use OCA\PlanCheck\Service\CompanionService;
use OCA\PlanCheck\Service\DeckImporterService;
use OCA\PlanCheck\Service\GuestTokenService;
use OCA\PlanCheck\Service\LicenseService;
use OCA\PlanCheck\Service\PermissionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

final class GuestTokenAndCompanionTest extends TestCase
{
	private function fixedTime(): ITimeFactory
	{
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-10 10:00:00', new \DateTimeZone('UTC')));
		return $time;
	}

	public function testGuestTokenStoredHashedNeverPlain(): void
	{
		$mapper = $this->getMockBuilder(GuestTokenMapper::class)
			->disableOriginalConstructor()
			->onlyMethods(['insert', 'findByHash'])
			->getMock();
		$mapper->method('insert')->willReturnCallback(static fn (GuestToken $t): GuestToken => $t);
		$license = $this->createMock(LicenseService::class);
		$license->method('canUseGuestPortal')->willReturn(true);
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn('1');
		$activity = $this->createMock(ActivityService::class);
		$service = new GuestTokenService(
			$mapper,
			$license,
			$config,
			$this->fixedTime(),
			$this->createMock(PermissionService::class),
			$activity,
		);
		$board = new Board();
		$board->setId(9);

		$result = $service->create($board, 'alice', 'Partner view');
		$plain = $result['plain'];
		$stored = $result['token']->getTokenHash();

		self::assertNotSame($plain, $stored);
		self::assertSame(hash('sha256', $plain), $stored);
		// 32 random bytes → 43 base64url chars, no padding, well above 128-bit.
		self::assertSame(43, strlen($plain));
	}

	/**
	 * MH-18 expiry leg: create() stamps now+90d by default (fixed clock
	 * 2026-12-10 10:00 UTC → 2027-03-10 10:00), and resolve() refuses an
	 * expired token even when the hash matches.
	 */
	public function testGuestTokenDefaultExpiryNinetyDaysAndExpiredResolveNull(): void
	{
		$mapper = $this->getMockBuilder(GuestTokenMapper::class)
			->disableOriginalConstructor()
			->onlyMethods(['insert', 'findByHash'])
			->getMock();
		$mapper->method('insert')->willReturnCallback(static fn (GuestToken $t): GuestToken => $t);
		$license = $this->createMock(LicenseService::class);
		$license->method('canUseGuestPortal')->willReturn(true);
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn('1');
		$service = new GuestTokenService(
			$mapper,
			$license,
			$config,
			$this->fixedTime(),
			$this->createMock(PermissionService::class),
			$this->createMock(ActivityService::class),
		);
		$board = new Board();
		$board->setId(9);

		$result = $service->create($board, 'alice', 'Partner view');
		self::assertSame('2027-03-10 10:00:00', $result['token']->getExpiresAt());

		$expired = new GuestToken();
		$expired->setExpiresAt('2020-01-01 00:00:00');
		$mapper->method('findByHash')->willReturn($expired);
		self::assertNull($service->resolve($result['plain']));
	}

	public function testCompanionRequestHashOrderIndependent(): void
	{
		self::assertSame(
			CompanionService::requestHash(['a' => 1, 'b' => 2]),
			CompanionService::requestHash(['b' => 2, 'a' => 1])
		);
		self::assertNotSame(
			CompanionService::requestHash(['a' => 1]),
			CompanionService::requestHash(['a' => 2])
		);
	}

	public function testCompanionSameKeyDifferentPayloadRejected(): void
	{
		$existing = new MobileIdem();
		$existing->setUid('alice');
		$existing->setIdemKey('key-1');
		// Canonical hash form: all four keys with casts/defaults applied.
		$existing->setRequestHash(CompanionService::requestHash(['boardId' => 0, 'columnId' => 0, 'title' => 'Original', 'descriptionMd' => '']));
		$existing->setResponseJson(json_encode(['replayed' => false]));

		$idem = $this->getMockBuilder(MobileIdemMapper::class)
			->disableOriginalConstructor()
			->onlyMethods(['findByUidKey'])
			->getMock();
		$idem->method('findByUidKey')->willReturn($existing);

		$license = $this->createMock(LicenseService::class);
		$license->method('canUseCompanion')->willReturn(true);

		$service = new CompanionService(
			$idem,
			$this->createMock(CardMapper::class),
			$this->createMock(ColumnEntityMapper::class),
			$this->createMock(CardService::class),
			$this->createMock(PermissionService::class),
			$this->createMock(BoardService::class),
			$license,
			$this->fixedTime(),
			$this->createMock(\Psr\Log\LoggerInterface::class),
		);

		try {
			$service->quickAdd('alice', 'key-1', ['title' => 'Mutated']);
			self::fail('Expected idempotency payload mismatch');
		} catch (ValidationException $e) {
			self::assertSame('idempotency_payload_mismatch', $e->getErrorCode());
		}

		// Same key + same payload replays instead of writing twice (US-801 AC-2).
		$replay = $service->quickAdd('alice', 'key-1', ['title' => 'Original']);
		self::assertTrue($replay['replayed']);
	}

	public function testDeckImporterCeilingsMatchSpec(): void
	{
		self::assertSame(20 * 1024 * 1024, DeckImporterService::MAX_BYTES);
		self::assertSame(5000, DeckImporterService::MAX_CARDS);
		self::assertSame(50, DeckImporterService::MAX_COLS);
		self::assertSame(8 * 1024 * 1024, DeckImporterService::MAX_DESC_TOTAL);
	}
}
