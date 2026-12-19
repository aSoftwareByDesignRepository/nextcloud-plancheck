<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\ColumnEntity;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\MobileIdem;
use OCA\PlanCheck\Db\MobileIdemMapper;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\BoardService;
use OCA\PlanCheck\Service\CardService;
use OCA\PlanCheck\Service\CompanionService;
use OCA\PlanCheck\Service\LicenseService;
use OCA\PlanCheck\Service\PermissionService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

/** FM-16 pin: quickAdd claims the idempotency row BEFORE creating the card. */
final class CompanionClaimFirstTest extends TestCase {
	private function time(): ITimeFactory {
		$t = $this->createMock(ITimeFactory::class);
		$t->method('getDateTime')->willReturn(new \DateTime('2026-12-10 12:00:00'));
		return $t;
	}
	private function license(): LicenseService {
		$l = $this->createMock(LicenseService::class);
		$l->method('canUseCompanion')->willReturn(true);
		return $l;
	}

	public function testClaimInsertedBeforeCardCreate(): void {
		$events = [];
		$board = new Board(); $board->setId(9);
		$col = new ColumnEntity(); $col->setId(3); $col->setBoardId(9);
		$idem = $this->createMock(MobileIdemMapper::class);
		$idem->method('findByUidKey')->willReturn(null);
		$idem->method('insert')->willReturnCallback(function ($e) use (&$events) { $events[] = 'claim:' . $e->getIdemKey(); $this->assertSame(64, strlen((string)$e->getResponseHash()), 'claim responseHash pending placeholder must be non-empty (QBMapper omits default-equal empty string)');
				$this->assertSame('{}', (string)$e->getResponseJson(), 'claim response_json placeholder must be set (NOT NULL column, QBMapper omits unset fields)');
				$this->assertNotSame('', (string)$e->getCreatedAt(), 'claim created_at must be set (NOT NULL column, no DB default)'); $e->setId(1); return $e; });
		$idem->method('update')->willReturnCallback(function ($e) use (&$events) { $events[] = 'update'; return $e; });
		$cols = $this->createMock(ColumnEntityMapper::class);
		$cols->method('findByBoard')->willReturn([$col]);
		$perms = $this->createMock(PermissionService::class);
		$perms->method('boardOrUniform404')->willReturn($board);
		$cardSvc = $this->createMock(CardService::class);
		$cardSvc->method('create')->willReturnCallback(function () use (&$events) { $events[] = 'create'; $c = new Card(); $c->setId(55); return $c; });
		$cardSvc->method('serialize')->willReturn(['id' => 55]);
		$svc = new CompanionService($idem, $this->createMock(CardMapper::class), $cols, $cardSvc, $perms, $this->createMock(BoardService::class), $this->license(), $this->time(), $this->createMock(\Psr\Log\LoggerInterface::class));
		$resp = $svc->quickAdd('alice', 'ck-1', ['boardId' => 9, 'title' => 'Hi']);
		$this->assertFalse($resp['replayed']);
		$this->assertSame(['claim:ck-1', 'create', 'update'], $events, 'claim must precede card creation');
	}

	/** Step-2 scalar guards: non-scalar/bool ids and description 422 before any claim. */
	public function testNonScalarPayloadRejectedBeforeClaim(): void {
		$cardSvc = $this->createMock(CardService::class);
		$cardSvc->expects($this->never())->method('create');
		$svc = new CompanionService($this->createMock(MobileIdemMapper::class), $this->createMock(CardMapper::class), $this->createMock(ColumnEntityMapper::class), $cardSvc, $this->createMock(PermissionService::class), $this->createMock(BoardService::class), $this->license(), $this->time(), $this->createMock(\Psr\Log\LoggerInterface::class));
		foreach ([['boardId' => ['x'], 'title' => 'Hi'], ['boardId' => true, 'title' => 'Hi'], ['boardId' => 9, 'title' => 'Hi', 'descriptionMd' => ['x']]] as $payload) {
			try {
				$svc->quickAdd('alice', 'ck-guard', $payload);
				$this->fail('expected ValidationException for non-scalar payload');
			} catch (ValidationException $e) {
				$this->assertNotSame('', (string)$e->getErrorCode());
			}
		}
	}

	public function testConcurrentClaimLoserCreatesNothing(): void {
		$board = new Board(); $board->setId(9);
		$inFlight = new MobileIdem();
		$inFlight->setUid('alice'); $inFlight->setIdemKey('ck-2');
		// Canonical hash form (Step-2 fix): all four keys, casts applied,
		// descriptionMd '' when absent — same shape the controller built.
		$inFlight->setRequestHash(CompanionService::requestHash(['boardId' => 9, 'columnId' => 0, 'title' => 'Hi', 'descriptionMd' => '']));
		$inFlight->setResponseJson('{}');
		$calls = 0;
		$idem = $this->createMock(MobileIdemMapper::class);
		$idem->method('findByUidKey')->willReturnCallback(function () use (&$calls, $inFlight) { $calls++; return $calls === 1 ? null : $inFlight; });
		$idem->method('insert')->willThrowException((function () {
			$e = $this->createMock(\OCP\DB\Exception::class);
			$e->method('getReason')->willReturn(\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
			return $e;
		})());
		$cardSvc = $this->createMock(CardService::class);
		$cardSvc->expects($this->never())->method('create');
		$svc = new CompanionService($idem, $this->createMock(CardMapper::class), $this->createMock(ColumnEntityMapper::class), $cardSvc, $this->createMock(PermissionService::class), $this->createMock(BoardService::class), $this->license(), $this->time(), $this->createMock(\Psr\Log\LoggerInterface::class));
		try {
			$svc->quickAdd('alice', 'ck-2', ['boardId' => 9, 'title' => 'Hi']);
			$this->fail('expected idempotency_in_progress');
		} catch (ValidationException $e) {
			$this->assertSame('idempotency_in_progress', $e->getErrorCode());
		}
	}
}
