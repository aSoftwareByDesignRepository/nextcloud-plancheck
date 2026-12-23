<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Integration;

use OCA\PlanCheck\Db\BoardMapper;
use OCA\PlanCheck\Db\BoardShareMapper;
use OCA\PlanCheck\Db\CardLabel;
use OCA\PlanCheck\Db\CardLabelMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\CheckItem;
use OCA\PlanCheck\Db\CheckItemMapper;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\Label;
use OCA\PlanCheck\Db\LabelMapper;
use OCA\PlanCheck\Db\TemplateMapper;
use OCA\PlanCheck\Service\BoardService;
use OCA\PlanCheck\Service\BoardTemplateService;
use OCA\PlanCheck\Service\CardService;
use OCA\PlanCheck\Service\PermissionService;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * S8 (FM-DP-02 board half, Q5): the per-board subset round-trips through the
 * real transfer engine against the real database. A board template must
 * reproduce the work shape (columns, live cards, labels, assignees,
 * checkitems) as a NEW board with zero shares, never update the source board
 * and never carry archived cards.
 *
 * Runs in the `integration` suite (needs the Nextcloud bootstrap + DB):
 *   vendor/bin/phpunit --testsuite integration
 */
final class BoardTemplateRoundTripTest extends TestCase
{
	private static string $sourceUid = '';
	private static string $targetUid = '';
	/** @var list<int> */
	private static array $createdBoardIds = [];
	/** @var list<int> */
	private static array $createdTemplateIds = [];

	private IDBConnection $db;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !class_exists(\OCP\Server::class)) {
			self::markTestSkipped('Needs the Nextcloud integration bootstrap (run inside the Nextcloud tree).');
		}
		\OC_App::loadApp('plancheck');
		$this->db = Server::get(IDBConnection::class);
	}

	private static function ensureUsers(): void
	{
		if (self::$sourceUid !== '') {
			return;
		}
		// Existing dev-instance members: creating/deleting users fires every
		// app's user-deleted listeners, which is not this test's subject.
		self::$sourceUid = 'plcver-owner';
		self::$targetUid = 'plcver-viewer';
		$users = Server::get(IUserManager::class);
		if ($users->get(self::$sourceUid) === null || $users->get(self::$targetUid) === null) {
			self::$sourceUid = '';
			self::markTestSkipped('Fixture users plcver-owner/plcver-viewer are missing on this instance.');
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (!class_exists(\OC::class) || self::$sourceUid === '') {
			return;
		}
		\OC_App::loadApp('plancheck');
		$db = Server::get(IDBConnection::class);
		foreach (self::$createdTemplateIds as $templateId) {
			$qb = $db->getQueryBuilder();
			$qb->delete('plc_templates')->where($qb->expr()->eq('id', $qb->createNamedParameter($templateId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
		}
		foreach (self::$createdBoardIds as $boardId) {
			try {
			$cardIds = [];
			$qb = $db->getQueryBuilder();
			$res = $qb->select('id')->from('plc_cards')->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))->executeQuery();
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
			foreach (['plc_cards', 'plc_columns', 'plc_labels', 'plc_board_shares'] as $table) {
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

	public function testBoardTemplateRoundTripsWorkShapeAsNewBoardWithoutShares(): void
	{
		self::ensureUsers();
		$boards = Server::get(BoardService::class);
		$cards = Server::get(CardService::class);
		$columns = Server::get(ColumnEntityMapper::class);
		$labels = Server::get(LabelMapper::class);
		$cardLabels = Server::get(CardLabelMapper::class);
		$checkitems = Server::get(CheckItemMapper::class);
		$templates = Server::get(BoardTemplateService::class);

		$source = $boards->create(self::$sourceUid, 'Subset source', null, ['To do', 'Doing', 'Done']);
		self::$createdBoardIds[] = (int)$source->getId();
		$cols = $columns->findByBoard((int)$source->getId());
		self::assertCount(3, $cols);

		$card = $cards->create($source, $cols[0], self::$sourceUid, 'Template card', 'Template description', 30, '2026-12-01', '2026-12-10');

		$label = new Label();
		$label->setBoardId((int)$source->getId());
		$label->setTitle('Bug');
		$label->setColorKey('red');
		$label = $labels->insert($label);
		$link = new CardLabel();
		$link->setCardId((int)$card->getId());
		$link->setLabelId((int)$label->getId());
		$cardLabels->insert($link);

		$item = new CheckItem();
		$item->setCardId((int)$card->getId());
		$item->setTitle('Do the thing');
		$item->setIsDone(0);
		$item->setPosition(1024);
		$checkitems->insert($item);

		$cards->setAssignees($card, $source, self::$sourceUid, [self::$sourceUid], Server::get(PermissionService::class), false);

		// Neither archived cards nor shares travel in a template.
		$archived = $cards->create($source, $cols[1], self::$sourceUid, 'Archived card');
		$cards->archive($archived, $source, self::$sourceUid, (int)$archived->getRevision());
		$boards->share($source, self::$sourceUid, 'owner', 'user', self::$targetUid, 'viewer');

		$template = $templates->createFromBoard(self::$sourceUid, (int)$source->getId(), 'Subset template');
		self::$createdTemplateIds[] = (int)$template['id'];
		self::assertSame('board', $template['kind']);

		// Templates are uid-scoped personal state: the owner applies their own.
		$applied = $templates->applyBoard(self::$sourceUid, (int)$template['id']);
		$newBoardId = (int)$applied['board']['id'];
		self::$createdBoardIds[] = $newBoardId;

		self::assertNotSame((int)$source->getId(), $newBoardId, 'template apply must create a new board');
		self::assertSame(self::$sourceUid, $applied['board']['ownerUid']);
		self::assertSame('Subset template', $applied['board']['title']);

		$newCols = $columns->findByBoard($newBoardId);
		self::assertSame(array_map(static fn ($c): string => (string)$c->getTitle(), $cols), array_map(static fn ($c): string => (string)$c->getTitle(), $newCols));
		self::assertSame(array_map(static fn ($c) => $c->getWipLimit(), $cols), array_map(static fn ($c) => $c->getWipLimit(), $newCols));

		$newCards = Server::get(CardMapper::class)->findByBoard($newBoardId);
		self::assertCount(1, $newCards, 'only the live card travels');
		self::assertSame('Template card', $newCards[0]->getTitle());
		self::assertSame('Template description', $newCards[0]->getDescriptionMd());
		self::assertSame(30, $newCards[0]->getEstMinutes());
		self::assertNotSame((int)$card->getId(), (int)$newCards[0]->getId());
		self::assertSame((int)$newCols[0]->getId(), (int)$newCards[0]->getColumnId());

		$newAssignees = Server::get(\OCA\PlanCheck\Db\CardAssigneeMapper::class)->findByCard((int)$newCards[0]->getId());
		self::assertSame([self::$sourceUid], array_map(static fn ($a): string => (string)$a->getUid(), $newAssignees));

		$newLabels = $cardLabels->findByCard((int)$newCards[0]->getId());
		self::assertCount(1, $newLabels);
		$newLabel = $labels->find((int)$newLabels[0]->getLabelId());
		self::assertSame('Bug', $newLabel->getTitle());

		$newItems = $checkitems->findByCard((int)$newCards[0]->getId());
		self::assertCount(1, $newItems);
		self::assertSame('Do the thing', $newItems[0]->getTitle());

		self::assertSame([], Server::get(BoardShareMapper::class)->findByBoard($newBoardId), 'a template copy has no shares');

		// A second apply in the same second still gets its own board: the
		// title collision is resolved before planning.
		$second = $templates->applyBoard(self::$sourceUid, (int)$template['id']);
		self::$createdBoardIds[] = (int)$second['board']['id'];
		self::assertNotSame($newBoardId, (int)$second['board']['id']);
		self::assertNotSame($applied['board']['title'], $second['board']['title']);

		$templates->delete(self::$sourceUid, (int)$template['id']);
		self::$createdTemplateIds = [];
	}
}
