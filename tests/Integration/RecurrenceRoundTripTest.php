<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Integration;

use OCA\PlanCheck\Db\CardLabel;
use OCA\PlanCheck\Db\CardLabelMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\CheckItem;
use OCA\PlanCheck\Db\CheckItemMapper;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\Label;
use OCA\PlanCheck\Db\LabelMapper;
use OCA\PlanCheck\Service\BoardService;
use OCA\PlanCheck\Service\CardService;
use OCA\PlanCheck\Service\PermissionService;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * S8 (FM-DP-03): completing or archiving a recurring card mints exactly one
 * next occurrence, atomically, with the unique index as the idempotency
 * authority. Runs in the `integration` suite (Nextcloud bootstrap + DB).
 */
final class RecurrenceRoundTripTest extends TestCase
{
	private const UID = 'plcver-owner';
	/** @var list<int> */
	private static array $createdBoardIds = [];
	private IDBConnection $db;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !class_exists(\OCP\Server::class)) {
			self::markTestSkipped('Needs the Nextcloud integration bootstrap (run inside the Nextcloud tree).');
		}
		\OC_App::loadApp('plancheck');
		if (Server::get(IUserManager::class)->get(self::UID) === null) {
			self::markTestSkipped('Fixture user ' . self::UID . ' is missing on this instance.');
		}
		$this->db = Server::get(IDBConnection::class);
	}

	public static function tearDownAfterClass(): void
	{
		if (!class_exists(\OC::class)) {
			return;
		}
		\OC_App::loadApp('plancheck');
		$db = Server::get(IDBConnection::class);
		foreach (self::$createdBoardIds as $boardId) {
			try {
			$qb = $db->getQueryBuilder();
			$res = $qb->select('id')->from('plc_cards')
				->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
				->executeQuery();
			$cardIds = array_map('intval', $res->fetchAll(\PDO::FETCH_COLUMN));
			$res->closeCursor();
			foreach (['plc_card_assignees', 'plc_card_labels', 'plc_checkitems'] as $table) {
				if ($cardIds === []) {
					break;
				}
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->in('card_id', $qb->createNamedParameter($cardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
				$qb->executeStatement();
			}
			foreach (['plc_cards', 'plc_columns', 'plc_labels'] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
				$qb->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('plc_boards')->where($qb->expr()->eq('id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
			} catch (\Throwable) {
				// one failed board must not strand the rest of the cleanup
			}
		}
	}

	public function testDoneMoveMintsTheNextOccurrenceOnce(): void
	{
		$boards = Server::get(BoardService::class);
		$cards = Server::get(CardService::class);
		$columns = Server::get(ColumnEntityMapper::class);
		$labels = Server::get(LabelMapper::class);
		$cardLabels = Server::get(CardLabelMapper::class);
		$checkitems = Server::get(CheckItemMapper::class);

		$board = $boards->create(self::UID, 'Recurrence source', null, ['To do', 'Done']);
		self::$createdBoardIds[] = (int)$board->getId();
		$cols = $columns->findByBoard((int)$board->getId());
		[$todo, $done] = [$cols[0], $cols[1]];
		self::assertSame(1, (int)$done->getIsDone(), 'last default column is done');

		$card = $cards->create($board, $todo, self::UID, 'Weekly report', 'Body', 15, '2026-12-15', '2026-12-21');
		$card = $cards->patch($card, $board, self::UID, ['recurrence' => 'freq=weekly'], (int)$card->getRevision());
		self::assertSame('FREQ=WEEKLY;INTERVAL=1', $card->getRecurrence());

		$label = new Label();
		$label->setBoardId((int)$board->getId());
		$label->setTitle('Ops');
		$label->setColorKey('blue');
		$label = $labels->insert($label);
		$link = new CardLabel();
		$link->setCardId((int)$card->getId());
		$link->setLabelId((int)$label->getId());
		$cardLabels->insert($link);
		$item = new CheckItem();
		$item->setCardId((int)$card->getId());
		$item->setTitle('Gather numbers');
		$item->setIsDone(0);
		$item->setPosition(1024);
		$checkitems->insert($item);
		$cards->setAssignees($card, $board, self::UID, [self::UID], Server::get(PermissionService::class), false);
		$card = Server::get(CardMapper::class)->findActive((int)$card->getId());

		$moved = $cards->move($card, $board, self::UID, (int)$done->getId(), null, null, null, (int)$card->getRevision());
		self::assertSame(1, (int)$moved['card']->getRecurrenceIndex());

		$todoCards = Server::get(CardMapper::class)->findByColumn((int)$todo->getId());
		self::assertCount(1, $todoCards, 'exactly one next occurrence');
		$next = $todoCards[0];
		self::assertSame('Weekly report', $next->getTitle());
		self::assertSame('2026-12-28 00:00:00', $next->getDueAt());
		self::assertSame('2026-12-22 00:00:00', $next->getStartAt(), 'start shifts by the same delta');
		self::assertSame('FREQ=WEEKLY;INTERVAL=1', $next->getRecurrence());
		self::assertSame((int)$card->getId(), (int)$next->getRecurrenceSourceId());
		self::assertSame(1, (int)$next->getRecurrenceIndex());
		$nextItems = $checkitems->findByCard((int)$next->getId());
		self::assertCount(1, $nextItems);
		self::assertSame(0, (int)$nextItems[0]->getIsDone());
		self::assertCount(1, $cardLabels->findByCard((int)$next->getId()));

		// The unique index is the idempotency authority: a second row for the
		// same series index is a database error, never a silent duplicate.
		$duplicate = new \OCA\PlanCheck\Db\Card();
		$duplicate->setBoardId((int)$board->getId());
		$duplicate->setColumnId((int)$todo->getId());
		$duplicate->setTitle('duplicate');
		$duplicate->setPosition(2048);
		$duplicate->setRevision(1);
		$duplicate->setCreatedBy(self::UID);
		$duplicate->setCreatedAt('2026-12-22 00:00:00');
		$duplicate->setUpdatedAt('2026-12-22 00:00:00');
		$duplicate->setRecurrence('FREQ=WEEKLY;INTERVAL=1');
		$duplicate->setRecurrenceSourceId((int)$card->getId());
		$duplicate->setRecurrenceIndex(1);
		$this->expectUniqueViolation(fn () => Server::get(CardMapper::class)->insert($duplicate));
	}

	public function testArchiveMintsTheNextOccurrenceInTheCardsColumn(): void
	{
		$boards = Server::get(BoardService::class);
		$cards = Server::get(CardService::class);
		$columns = Server::get(ColumnEntityMapper::class);

		$board = $boards->create(self::UID, 'Recurrence archive', null, ['To do', 'Done']);
		self::$createdBoardIds[] = (int)$board->getId();
		$col = $columns->findByBoard((int)$board->getId())[0];
		$card = $cards->create($board, $col, self::UID, 'Monthly close', null, null, null, '2026-01-31');
		$card = $cards->patch($card, $board, self::UID, ['recurrence' => 'FREQ=MONTHLY'], (int)$card->getRevision());
		$cards->archive($card, $board, self::UID, (int)$card->getRevision());

		$remaining = Server::get(CardMapper::class)->findByColumn((int)$col->getId());
		self::assertCount(1, $remaining, 'archive mints one next occurrence in the same column');
		self::assertSame('2026-02-28 00:00:00', $remaining[0]->getDueAt(), 'monthly clamps to the last day');
	}

	private function expectUniqueViolation(callable $fn): void
	{
		try {
			$fn();
			self::fail('the unique series index accepted a duplicate');
		} catch (\OCP\DB\Exception $e) {
			self::assertTrue(true);
		}
	}
}
