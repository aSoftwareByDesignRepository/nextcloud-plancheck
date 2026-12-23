<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<CardWatcher> */
class CardWatcherMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_card_watchers', CardWatcher::class);
	}

	/** @return list<CardWatcher> */
	public function findByCard(int $cardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	public function isWatching(int $cardId, string $uid): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->setMaxResults(1);
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		return $row !== false;
	}

	public function countByCard(int $cardId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$count = (int)$res->fetchOne();
		$res->closeCursor();
		return $count;
	}

	public function deleteByCardAndUid(int $cardId, string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		$qb->executeStatement();
	}

	public function deleteByCard(int $cardId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteByUid(string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		$qb->executeStatement();
	}

	/** Watcher rows pointing at a card that no longer exists, bounded. */
	public function deleteOrphanedCards(int $limit = 1000): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('w.id')->from($this->getTableName(), 'w')
			->leftJoin('w', 'plc_cards', 'c', 'w.card_id = c.id')
			->where($qb->expr()->isNull('c.id'))
			->setMaxResults($limit);
		$res = $qb->executeQuery();
		$ids = array_map('intval', $res->fetchAll(\PDO::FETCH_COLUMN));
		$res->closeCursor();
		return $this->deleteIds($ids);
	}

	/** @return list<string> distinct watcher uids, bounded */
	public function distinctUids(int $limit = 1000): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('uid')->from($this->getTableName())->setMaxResults($limit);
		$res = $qb->executeQuery();
		$uids = array_map('strval', $res->fetchAll(\PDO::FETCH_COLUMN));
		$res->closeCursor();
		return $uids;
	}

	/** @param list<int> $ids */
	private function deleteIds(array $ids): int {
		if ($ids === []) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		return $qb->executeStatement();
	}
}
