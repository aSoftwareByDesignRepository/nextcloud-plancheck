<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class CardMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_cards', Card::class);
	}

	public function findActive(int $id): ?Card {
		try { $c = $this->find($id); } catch (\Throwable) { return null; }
		return ($c instanceof Card && $c->getDeletedAt() === null) ? $c : null;
	}
	public function findByColumn(int $columnId, bool $includeDeleted = false): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('column_id', $qb->createNamedParameter($columnId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('position', 'ASC');
		if (!$includeDeleted) { $qb->andWhere($qb->expr()->isNull('deleted_at')); }
		return $this->findEntities($qb);
	}
	public function findByBoard(int $boardId, bool $includeDeleted = false): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('position', 'ASC');
		if (!$includeDeleted) { $qb->andWhere($qb->expr()->isNull('deleted_at')); }
		return $this->findEntities($qb);
	}
	public function findDueBetween(string $from, string $to): array { $qb=$this->db->getQueryBuilder(); $qb->select('*')->from($this->getTableName())->where($qb->expr()->andX($qb->expr()->gte('due_at',$qb->createNamedParameter($from)),$qb->expr()->lte('due_at',$qb->createNamedParameter($to)),$qb->expr()->isNull('deleted_at')))->orderBy('due_at','ASC')->setMaxResults(500); return $this->findEntities($qb); }
	/** Overview batch read (FM-OV-01): all non-deleted cards on boards, one query. @param list<int> $boardIds @return list<Card> */
	/** S8 (FM-DP-01): non-archived card count of one board (version aggregate). */
	public function countByBoard(int $boardId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		$res = $qb->executeQuery();
		$count = (int)$res->fetchOne();
		$res->closeCursor();
		return $count;
	}

	public function findByBoards(array $boardIds): array {
		if ($boardIds === []) return [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('board_id', $qb->createNamedParameter($boardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->orderBy('board_id', 'ASC')->addOrderBy('position', 'ASC');
		return $this->findEntities($qb);
	}
	public function searchByTitle(int $boardId, string $term): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->iLike('title', $qb->createNamedParameter('%' . $term . '%')));
		return $this->findEntities($qb);
	}

	/**
	 * S7 (FM-PV-06): archived cards of one board, keyset by (deleted_at, id).
	 * @return list<Card>
	 */
	public function findArchivedForBoard(int $boardId, ?string $beforeDeletedAt, ?int $beforeId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('deleted_at'))
			->orderBy('deleted_at', 'DESC')->addOrderBy('id', 'DESC')
			->setMaxResults($limit);
		if ($beforeDeletedAt !== null && $beforeId !== null) {
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->lt('deleted_at', $qb->createNamedParameter($beforeDeletedAt)),
				$qb->expr()->andX(
					$qb->expr()->eq('deleted_at', $qb->createNamedParameter($beforeDeletedAt)),
					$qb->expr()->lt('id', $qb->createNamedParameter($beforeId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
				)
			));
		}
		return $this->findEntities($qb);
	}

	/** S7 (FM-PV-02): batch title lookup, archived cards included. @param list<int> $ids @return list<Card> */
	public function findByIds(array $ids): array {
		if ($ids === []) { return []; }
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
		return $this->findEntities($qb);
	}

	/** S8 (FM-DP-03): the occurrence a series index already created (idempotent retry). */
	public function findNextOccurrence(int $sourceId, int $index): ?Card {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('recurrence_source_id', $qb->createNamedParameter($sourceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('recurrence_index', $qb->createNamedParameter($index, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		try { return $this->findEntity($qb); } catch (\Throwable) { return null; }
	}

	public function find(int $id): Card {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var Card $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
