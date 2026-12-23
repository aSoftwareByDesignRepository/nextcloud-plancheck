<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Activity;
use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\CardAssigneeMapper;
use OCA\PlanCheck\Db\CardLabelMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\AttachmentMapper;
use OCA\PlanCheck\Db\CheckItem;
use OCA\PlanCheck\Db\CheckItemMapper;
use OCA\PlanCheck\Db\ColumnEntity;
use OCA\PlanCheck\Db\TimeBookingMapper;
use OCA\PlanCheck\Exception\RevisionConflictException;
use OCA\PlanCheck\Service\ActivityService;
use OCA\PlanCheck\Service\CardService;
use OCA\PlanCheck\Service\ColumnService;
use OCA\PlanCheck\Service\NotificationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

/**
 * Behavioral pin for the review findings NN-10/MH-04 (PATCH/archive CAS
 * raced on the caller's stale copy) and EC-02 (production rebalance path
 * `rebalanceWithInsert` was untested; only the dead calculator helper was).
 */
final class CardServiceCasAndRebalanceTest extends TestCase {
	private function card(int $id, int $rev, string $title, int $pos = 1024, int $col = 7): Card {
		$c = new Card();
		$c->setId($id); $c->setBoardId(5); $c->setColumnId($col);
		$c->setTitle($title); $c->setRevision($rev); $c->setPosition($pos);
		$c->setCreatedBy('alice'); $c->setCreatedAt('2026-12-10 00:00:00'); $c->setUpdatedAt('2026-12-10 00:00:00');
		return $c;
	}
	private function board(): Board { $b = new Board(); $b->setId(5); $b->setTitle('B'); return $b; }

	/** @return array{0:CardService,1:CardMapper,2:object,3:ColumnService} db is loosely typed via mock var */
	private function makeService(CardMapper $mapper, $db, ?ColumnService $cols = null, ?CheckItemMapper $checkItems = null): array {
		$cols ??= $this->createMock(ColumnService::class);
		$checkItems ??= $this->createMock(CheckItemMapper::class);
		$activity = $this->createMock(ActivityService::class);
		$activity->method('record')->willReturnCallback(fn() => new Activity());
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-10 12:00:00'));
		$svc = new CardService(
			$mapper,
			$this->createMock(CardAssigneeMapper::class),
			$this->createMock(CardLabelMapper::class),
			$checkItems,
			$cols,
			$activity,
			$this->createMock(TimeBookingMapper::class),
			$this->createMock(AttachmentMapper::class),
			$this->createMock(\OCA\PlanCheck\Db\PlcCommentMapper::class),
			$this->createMock(NotificationService::class),
			$this->createMock(\OCA\PlanCheck\Service\WatcherService::class),
			$this->createMock(IUserManager::class),
			$time,
			$this->createMock(ILockingProvider::class),
			$db,
			$this->createMock(\OCA\PlanCheck\Db\CardDepMapper::class),
		);
		return [$svc, $mapper, $db, $cols];
	}

	public function testPatchStaleCallerCopyConflictsAgainstFreshRow(): void {
		$mapper = $this->createMock(CardMapper::class);
		$fresh = $this->card(42, 2, 'Winner title');
		$mapper->method('findActive')->willReturn($fresh);
		$mapper->expects($this->never())->method('update');
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->once())->method('beginTransaction');
		$db->expects($this->once())->method('rollBack');
		$db->expects($this->never())->method('commit');
		[$svc] = $this->makeService($mapper, $db);

		$callerCopy = $this->card(42, 1, 'Old title');
		try {
			$svc->patch($callerCopy, $this->board(), 'alice', ['title' => 'Loser title'], 1);
			$this->fail('expected RevisionConflictException (409), got silent last-write-wins');
		} catch (RevisionConflictException $e) {
			$this->assertSame(2, $e->getFreshCard()['revision']);
			$this->assertSame('Winner title', $e->getFreshCard()['title']);
		}
	}

	public function testPatchWithFreshRevisionSucceedsUnderLock(): void {
		$mapper = $this->createMock(CardMapper::class);
		$fresh = $this->card(42, 2, 'Winner title');
		$mapper->method('findActive')->willReturn($fresh);
		$mapper->method('update')->willReturnCallback(fn($c) => $c);
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->once())->method('beginTransaction');
		$db->expects($this->once())->method('commit');
		[$svc] = $this->makeService($mapper, $db);

		$callerCopy = $this->card(42, 1, 'Old title');
		$out = $svc->patch($callerCopy, $this->board(), 'alice', ['title' => 'New title'], 2);
		$this->assertSame('New title', $out->getTitle());
		$this->assertSame(3, (int)$out->getRevision());
	}

	public function testArchiveStaleCopyConflicts(): void {
		$mapper = $this->createMock(CardMapper::class);
		$mapper->method('findActive')->willReturn($this->card(42, 5, 'Fresh'));
		$mapper->expects($this->never())->method('update');
		$db = $this->createMock(IDBConnection::class);
		[$svc] = $this->makeService($mapper, $db);
		try {
			$svc->archive($this->card(42, 1, 'Old'), $this->board(), 'alice', 1);
			$this->fail('expected RevisionConflictException on stale archive');
		} catch (RevisionConflictException $e) {
			$this->assertSame(5, $e->getFreshCard()['revision']);
		}
	}

	public function testCheckItemStaleRevisionConflictsWhenTokenSupplied(): void {
		$items = $this->createMock(CheckItemMapper::class);
		$items->expects($this->never())->method('find');
		$items->expects($this->never())->method('update');
		[$svc] = $this->makeService($this->createMock(CardMapper::class), $this->createMock(IDBConnection::class), null, $items);
		try {
			$svc->setCheckItemDone(7, $this->card(42, 5, 'Fresh'), $this->board(), 'alice', true, 4);
			$this->fail('expected RevisionConflictException on stale checkitem toggle');
		} catch (RevisionConflictException $e) {
			$this->assertSame(5, $e->getFreshCard()['revision']);
		}
	}

	public function testCheckItemMatchingRevisionApplies(): void {
		$item = new CheckItem();
		$item->setId(7); $item->setCardId(42); $item->setIsDone(0);
		$items = $this->createMock(CheckItemMapper::class);
		$items->method('find')->willReturn($item);
		$items->method('update')->willReturnCallback(fn($i) => $i);
		[$svc] = $this->makeService($this->createMock(CardMapper::class), $this->createMock(IDBConnection::class), null, $items);
		$out = $svc->setCheckItemDone(7, $this->card(42, 5, 'Fresh'), $this->board(), 'alice', true, 5);
		$this->assertSame(1, (int)$out->getIsDone());
	}

	public function testCheckItemNoTokenKeepsLww(): void {
		// Back-compat leg (Deck importer + older JS): no token → serialized
		// last-writer-wins, never a 409 (D-LANE-4 documents mandatory CAS as
		// breaking that path).
		$item = new CheckItem();
		$item->setId(7); $item->setCardId(42); $item->setIsDone(0);
		$items = $this->createMock(CheckItemMapper::class);
		$items->method('find')->willReturn($item);
		$items->method('update')->willReturnCallback(fn($i) => $i);
		[$svc] = $this->makeService($this->createMock(CardMapper::class), $this->createMock(IDBConnection::class), null, $items);
		$out = $svc->setCheckItemDone(7, $this->card(42, 9, 'Card moved on'), $this->board(), 'alice', true);
		$this->assertSame(1, (int)$out->getIsDone());
	}

	public function testMoveRebalancesViaProductionPathWhenGapExhausted(): void {
		$s1 = $this->card(11, 1, 'S1', 1024);
		$s2 = $this->card(12, 1, 'S2', 1025); // gap of 1: no integer between
		$moving = $this->card(99, 1, 'Moving', 1024, 8);
		$mapper = $this->createMock(CardMapper::class);
		$mapper->method('findActive')->willReturn($moving);
		$mapper->method('findByColumn')->willReturn([$s1, $s2]);
		$updated = [];
		$mapper->method('update')->willReturnCallback(function ($c) use (&$updated) { $updated[(int)$c->getId()] = (int)$c->getPosition(); return $c; });
		$dest = new ColumnEntity(); $dest->setId(7); $dest->setBoardId(5); $dest->setTitle('Dest');
		$cols = $this->createMock(ColumnService::class);
		$cols->method('columnOr404')->willReturn($dest);
		$db = $this->createMock(IDBConnection::class);
		[$svc] = $this->makeService($mapper, $db, $cols);

		$result = $svc->move($moving, $this->board(), 'alice', 7, 11, null, null, 1);
		// Production rebalance: siblings renumbered at STEP multiples with a
		// STEP gap left for the moving card, strictly increasing overall.
		$this->assertSame(1024, $updated[11]);
		$this->assertSame(3072, $updated[12]);
		$this->assertSame(2048, (int)$result['card']->getPosition());
		$this->assertTrue($updated[11] < (int)$result['card']->getPosition() && (int)$result['card']->getPosition() < $updated[12], 'strictly increasing after rebalance');
	}
}
