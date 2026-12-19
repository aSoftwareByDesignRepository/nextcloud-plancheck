<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\ColumnEntity;
use OCA\PlanCheck\Db\MobileIdem;
use OCA\PlanCheck\Db\MobileIdemMapper;
use OCA\PlanCheck\Public\PlanCheckBoardWriteFacade;
use OCA\PlanCheck\Public\PlanCheckBoardWriteRequest;
use OCA\PlanCheck\Service\CardService;
use OCA\PlanCheck\Service\ColumnService;
use OCA\PlanCheck\Service\PermissionService;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * FM-10 pin: facade idempotency must (a) dedupe long/unsafe keys too
 * (previously skipped → fail-open double-create), and (b) claim-first so
 * concurrent same-key calls cannot both create a card.
 */
final class FacadeIdempotencyTest extends TestCase {
	private ?MobileIdem $claimed = null;

	/** @var array<string,MobileIdem> */
	private array $store = [];
	private int $creates = 0;

	private function makeFacade(?MobileIdemMapper $idem = null): PlanCheckBoardWriteFacade {
		$this->store = []; $this->creates = 0;
		$board = new Board(); $board->setId(5);
		$col = new ColumnEntity(); $col->setId(7); $col->setBoardId(5);
		$perms = $this->createMock(PermissionService::class);
		$perms->method('boardOrUniform404')->willReturn($board);
		$cols = $this->createMock(ColumnService::class);
		$cols->method('forBoard')->willReturn([$col]);
		$cards = $this->createMock(CardService::class);
		$cards->method('create')->willReturnCallback(function () {
			$this->creates++;
			$c = new Card(); $c->setId(770 + $this->creates); return $c;
		});
		$user = $this->createMock(IUser::class);
		$user->method('isEnabled')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($user);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$idem ??= $this->fakeIdem();
		return new PlanCheckBoardWriteFacade($cards, $cols, $perms, $users, $session, $this->createMock(IDBConnection::class), $idem, $this->createMock(\Psr\Log\LoggerInterface::class));
	}

	private function fakeIdem(): MobileIdemMapper {
		$m = $this->createMock(MobileIdemMapper::class);
		$m->method('findByUidKey')->willReturnCallback(fn($uid, $key) => $this->store[$uid . '|' . $key] ?? null);
		$m->method('insert')->willReturnCallback(function ($e) {
			$this->claimed = $e;
			$k = $e->getUid() . '|' . $e->getIdemKey();
			if (isset($this->store[$k])) throw new \Exception('duplicate');
			$e->setId(1); $this->store[$k] = $e; return $e;
		});
		$m->method('update')->willReturnCallback(function ($e) { $this->store[$e->getUid() . '|' . $e->getIdemKey()] = $e; return $e; });
		$m->method('delete')->willReturnCallback(function ($e) { unset($this->store[$e->getUid() . '|' . $e->getIdemKey()]); return $e; });
		return $m;
	}

	private function req(string $key, string $title = 'Hello'): PlanCheckBoardWriteRequest {
		return new PlanCheckBoardWriteRequest('alice', 5, 7, $title, null, $key);
	}

	public function testLongKeyDedupesAndPayloadMismatch(): void {
		$facade = $this->makeFacade();
		$longKey = str_repeat('k', 90) . '-with-Ünicode/and/slashes';
		$r1 = $facade->createCard($this->req($longKey));
		$this->assertTrue($r1->ok, (string)$r1->code);
		$this->assertFalse($r1->data['replayed']);
		$r2 = $facade->createCard($this->req($longKey));
		$this->assertTrue($r2->ok);
		$this->assertTrue($r2->data['replayed']);
		$this->assertSame(64, strlen((string)$this->claimed?->getResponseHash()), 'claim responseHash must be a non-empty pending placeholder (empty string equals entity default, QBMapper omits it, MariaDB NOT NULL rejects)');
		$this->assertSame($r1->data['cardId'], $r2->data['cardId']);
		$this->assertSame(1, $this->creates, 'long key must dedupe, not fail open');
		foreach ($this->store as $k => $_) {
			$this->assertLessThanOrEqual(64, strlen(explode('|', $k, 2)[1]), 'store key fits 64-char column');
		}
		$r3 = $facade->createCard($this->req($longKey, 'Different title'));
		$this->assertFalse($r3->ok);
		$this->assertSame('idempotency_payload_mismatch', $r3->code);
		$this->assertSame(1, $this->creates);
	}

	public function testConcurrentClaimLoserGetsUnavailableNotSecondCard(): void {
		$inFlight = new MobileIdem();
		$inFlight->setUid('alice');
		$inFlight->setIdemKey('facade:race-key');
		$inFlight->setRequestHash(hash('sha256', json_encode(['boardId' => 5, 'columnId' => 7, 'title' => 'Hello', 'descriptionMd' => null, 'dueAt' => null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''));
		$inFlight->setResponseJson('{}');
		$calls = 0;
		$idem = $this->createMock(MobileIdemMapper::class);
		$idem->method('findByUidKey')->willReturnCallback(function () use (&$calls, $inFlight) {
			$calls++;
			return $calls === 1 ? null : $inFlight; // pre-check misses, claim race loses
		});
		$idem->method('insert')->willThrowException(new \Exception('unique violation'));
		$facade = $this->makeFacade($idem);
		$r = $facade->createCard($this->req('race-key'));
		$this->assertFalse($r->ok);
		$this->assertSame('unavailable', $r->code);
		$this->assertSame(0, $this->creates, 'loser must not create a second card');
	}
}
