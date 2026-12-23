<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class ActivityMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_activity', Activity::class);
	}

	public function findByBoard(int $boardId, int $limit = 100, int $offset = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')->setMaxResults($limit)->setFirstResult($offset);
		return $this->findEntities($qb);
	}
	public function findByCard(int $cardId, int $limit = 100): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')->setMaxResults($limit);
		return $this->findEntities($qb);
	}
	/** S8 (FM-DP-01): newest activity id of one board (version aggregate). */
	public function maxIdForBoard(int $boardId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->max('id'))->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$max = (int)$res->fetchOne();
		$res->closeCursor();
		return $max;
	}

	public function deleteOlderThan(string $before): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())->where($qb->expr()->lt('created_at', $qb->createNamedParameter($before)));
		return $qb->executeStatement();
	}
	public function findOlderThan(string $before, int $limit = 500): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($before)))
			->orderBy('id', 'ASC')->setMaxResults($limit);
		return $this->findEntities($qb);
	}
	/** Next page of the retention scan: old rows with id > $afterId (bounded memory, no re-reads). */
	public function findOlderThanAfter(string $before, int $afterId, int $limit = 500): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($before)))
			->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')->setMaxResults($limit);
		return $this->findEntities($qb);
	}
	public function deleteById(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * S7 (FM-PV-02): cross-board keyset page, newest first by (created_at, id).
	 * The caller passes only board ids it already resolved through the
	 * permission service; no payload filtering happens here.
	 * @param list<int> $boardIds
	 * @return list<Activity>
	 */
	public function findForBoards(array $boardIds, string $since, ?string $beforeCreatedAt, ?int $beforeId, int $limit): array {
		if ($boardIds === []) { return []; }
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('board_id', $qb->createNamedParameter($boardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since)))
			->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')
			->setMaxResults($limit);
		if ($beforeCreatedAt !== null && $beforeId !== null) {
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->lt('created_at', $qb->createNamedParameter($beforeCreatedAt)),
				$qb->expr()->andX(
					$qb->expr()->eq('created_at', $qb->createNamedParameter($beforeCreatedAt)),
					$qb->expr()->lt('id', $qb->createNamedParameter($beforeId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
				)
			));
		}
		return $this->findEntities($qb);
	}

	public function find(int $id): Activity {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var Activity $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
