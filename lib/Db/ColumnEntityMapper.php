<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class ColumnEntityMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_columns', ColumnEntity::class);
	}

	public function findByBoard(int $boardId, bool $includeDeleted = false): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('position', 'ASC');
		if (!$includeDeleted) { $qb->andWhere($qb->expr()->isNull('deleted_at')); }
		return $this->findEntities($qb);
	}

	/** Overview batch read (FM-OV-01): columns for many boards, one query. @param list<int> $boardIds @return list<ColumnEntity> */
	/** S8 (FM-DP-01): column count of one board (version aggregate). */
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

	public function find(int $id): ColumnEntity {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var ColumnEntity $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
