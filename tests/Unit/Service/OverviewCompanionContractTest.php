<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;
use OCA\PlanCheck\Controller\CompanionController;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\{CompanionService,LicenseService,OverviewService,PermissionService,RateLimitService};
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/** FM-OV-11 unit legs: PLC2 seat gate shape (AC-11.2), view=my-only (AC-11.3), envelope delegation (AC-11.1). */
final class OverviewCompanionContractTest extends TestCase {
	private function controller(bool $licensed, array $params): CompanionController {
		$req = $this->createMock(IRequest::class);
		$req->method('getParam')->willReturnCallback(static fn (string $k, $d = null) => $params[$k] ?? $d);
		$perms = $this->getMockBuilder(PermissionService::class)->disableOriginalConstructor()->onlyMethods(['currentUid'])->getMock();
		$perms->method('currentUid')->willReturn('me');
		$license = $this->createMock(LicenseService::class);
		$license->method('canUseCompanion')->willReturn($licensed);
		$companion = new CompanionService(
			$this->createMock(\OCA\PlanCheck\Db\MobileIdemMapper::class),
			$this->createMock(\OCA\PlanCheck\Db\CardMapper::class),
			$this->createMock(\OCA\PlanCheck\Db\ColumnEntityMapper::class),
			$this->createMock(\OCA\PlanCheck\Service\CardService::class),
			$perms,
			$this->createMock(\OCA\PlanCheck\Service\BoardService::class),
			$license,
			$this->createMock(\OCP\AppFramework\Utility\ITimeFactory::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
		);
		$overview = $this->getMockBuilder(OverviewService::class)->disableOriginalConstructor()->onlyMethods(['overview'])->getMock();
		$overview->method('overview')->willReturn(['view' => 'my', 'groups' => [], 'totalMatching' => 0, 'truncated' => false]);
		return new CompanionController($req, $perms, $companion, $license, $this->createMock(RateLimitService::class), $overview);
	}

	public function testUnlicensedYieldsExistingCompanionUnlicensedShape(): void {
		$c = $this->controller(false, []);
		try {
			$c->overview();
			self::fail('expected companion_unlicensed');
		} catch (ValidationException $e) {
			self::assertSame(['license' => 'companion_unlicensed'], $e->getErrors());
			self::assertSame('companion_unlicensed', $e->getErrorCode());
		}
	}

	public function testLicensedMyViewDelegatesVerbatimEnvelope(): void {
		$c = $this->controller(true, ['view' => 'my', 'windowDays' => '7']);
		$resp = $c->overview();
		$data = $resp->getData();
		self::assertSame('my', $data['data']['view']);
		self::assertSame(0, $data['data']['totalMatching']);
	}

	public function testPersonAndBoardsViewsRejectedOnCompanionTransport(): void {
		foreach (['person', 'boards'] as $v) {
			$c = $this->controller(true, ['view' => $v]);
			try {
				$c->overview();
				self::fail('expected view_invalid for ' . $v);
			} catch (ValidationException $e) {
				self::assertSame(['view' => 'view_invalid'], $e->getErrors());
			}
		}
	}
}
