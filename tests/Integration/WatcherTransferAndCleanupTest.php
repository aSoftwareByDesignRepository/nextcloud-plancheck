<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Integration;

use OCA\PlanCheck\ConfigTransfer\TransferService;
use OCA\PlanCheck\Db\CardWatcher;
use OCA\PlanCheck\Db\CardWatcherMapper;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Service\BoardService;
use OCA\PlanCheck\Service\CardService;
use OCA\PlanCheck\Service\PermissionService;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * S4 (FM-CO-06) remainder: the watcher transfer round-trip and the bounded
 * cleanup sweep, executed against the real database and the real transfer
 * engine. 10k stale rows must drain in bounded batches, never one unbounded
 * DELETE.
 */
final class WatcherTransferAndCleanupTest extends TestCase
{
	private const OWNER = 'plcver-owner';
	private const ORPHAN_CARD_ID = 999999999;
	/** @var list<int> */
	private static array $createdBoardIds = [];
	private IDBConnection $db;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !class_exists(\OCP\Server::class)) {
			self::markTestSkipped('Needs the Nextcloud integration bootstrap (run inside the Nextcloud tree).');
		}
		\OC_App::loadApp('plancheck');
		if (Server::get(IUserManager::class)->get(self::OWNER) === null) {
			self::markTestSkipped('Fixture user ' . self::OWNER . ' is missing on this instance.');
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
			$qb = $db->getQueryBuilder();
			$res = $qb->select('id')->from('plc_cards')
				->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
				->executeQuery();
			$cardIds = array_map('intval', $res->fetchAll(\PDO::FETCH_COLUMN));
			$res->closeCursor();
			if ($cardIds !== []) {
				$qb = $db->getQueryBuilder();
				$qb->delete('plc_card_watchers')->where($qb->expr()->in('card_id', $qb->createNamedParameter($cardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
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
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('plc_card_watchers')->where($qb->expr()->eq('uid', $qb->createNamedParameter('plcdrain')));
		$qb->executeStatement();
	}

	public function testWatcherRowsRoundTripThroughTheTransferEngine(): void
	{
		$boards = Server::get(BoardService::class);
		$cards = Server::get(CardService::class);
		$columns = Server::get(ColumnEntityMapper::class);
		$watchers = Server::get(CardWatcherMapper::class);
		$transfer = Server::get(TransferService::class);

		$board = $boards->create(self::OWNER, 'Watcher transfer source', null, ['To do', 'Done']);
		self::$createdBoardIds[] = (int)$board->getId();
		$column = $columns->findByBoard((int)$board->getId())[0];
		$card = $cards->create($board, $column, self::OWNER, 'Watched card');

		$now = gmdate('Y-m-d H:i:s');
		foreach ([self::OWNER, 'plcver-viewer', 'plcghost-' . bin2hex(random_bytes(3))] as $uid) {
			$row = new CardWatcher();
			$row->setCardId((int)$card->getId());
			$row->setUid($uid);
			$row->setCreatedAt($now);
			$watchers->insert($row);
		}
		self::assertCount(3, $watchers->findByCard((int)$card->getId()));

		$cardSet = [(int)$card->getId() => true];
		$subset = $transfer->buildSubsetPayload([
			'plc_boards' => static fn (array $row): bool => (int)($row['id'] ?? 0) === (int)$board->getId(),
			'plc_columns' => static fn (array $row): bool => (int)($row['board_id'] ?? 0) === (int)$board->getId(),
			'plc_labels' => static fn (array $row): bool => (int)($row['board_id'] ?? 0) === (int)$board->getId(),
			'plc_cards' => static fn (array $row): bool => (int)($row['board_id'] ?? 0) === (int)$board->getId(),
			'plc_card_assignees' => static fn (array $row): bool => isset($cardSet[(int)($row['card_id'] ?? 0)]),
			'plc_card_labels' => static fn (array $row): bool => isset($cardSet[(int)($row['card_id'] ?? 0)]),
			'plc_checkitems' => static fn (array $row): bool => isset($cardSet[(int)($row['card_id'] ?? 0)]),
			'plc_card_watchers' => static fn (array $row): bool => isset($cardSet[(int)($row['card_id'] ?? 0)]),
		]);
		self::assertArrayHasKey('plc_card_watchers', $subset['payload']['tables']);

		$title = 'Watcher transfer copy ' . bin2hex(random_bytes(3));
		$result = $transfer->applySubset(
			$subset['payload'],
			$subset['header'],
			self::OWNER,
			static function (string $table, array $row) use ($title): array {
				if ($table === 'plc_boards') {
					$row['title'] = $title;
					$row['created_at'] = gmdate('Y-m-d H:i:s');
					$row['updated_at'] = gmdate('Y-m-d H:i:s');
				}
				return $row;
			},
		);
		$newBoardId = (int)($result['idMaps']['plc_boards'][(int)$board->getId()] ?? 0);
		self::assertGreaterThan(0, $newBoardId);
		self::$createdBoardIds[] = $newBoardId;

		$newCard = Server::get(CardMapper::class)->findByBoard($newBoardId)[0];
		$uids = array_map(static fn ($w): string => (string)$w->getUid(), $watchers->findByCard((int)$newCard->getId()));
		sort($uids);
		$expected = [self::OWNER, 'plcver-viewer'];
		sort($expected);
		self::assertSame($expected, $uids, 'existing watchers travel, the ghost uid is skipped');
		self::assertSame(1, (int)$result['receipt']['counts']['rowsSkipped'], 'the ghost uid is a receipt count, not a silent drop');
		self::assertCount(3, $watchers->findByCard((int)$card->getId()), 'the source board is untouched');
	}

	public function testCleanupSweepDrainsTenThousandRowsInBoundedBatches(): void
	{
		$watchers = Server::get(CardWatcherMapper::class);
		$now = gmdate('Y-m-d H:i:s');
		$total = 10000;
		for ($offset = 0; $offset < $total; $offset += 2000) {
			$tuples = [];
			$params = [];
			for ($i = 0; $i < 2000; $i++) {
				$tuples[] = '(?, ?, ?)';
				array_push($params, self::ORPHAN_CARD_ID + $offset + $i, 'plcdrain', $now);
			}
			$this->db->executeStatement(
				'INSERT INTO `*PREFIX*plc_card_watchers` (card_id, uid, created_at) VALUES ' . implode(',', $tuples),
				$params,
			);
		}

		$started = microtime(true);
		$first = $watchers->deleteOrphanedCards(1000);
		$elapsedMs = (microtime(true) - $started) * 1000;
		self::assertSame(1000, $first, 'one call deletes at most its batch');
		self::assertLessThan(5000, $elapsedMs, 'one batch stays well under a request timeout');

		$drained = $first;
		for ($i = 0; $i < 20 && $drained < $total; $i++) {
			$n = $watchers->deleteOrphanedCards(1000);
			self::assertLessThanOrEqual(1000, $n);
			if ($n === 0) {
				break;
			}
			$drained += $n;
		}
		self::assertSame($total, $drained, 'every stale row drained');
	}
}
