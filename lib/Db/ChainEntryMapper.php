<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class ChainEntryMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_chain', ChainEntry::class);
	}

	public function findByBoard(int $boardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('seq', 'ASC');
		return $this->findEntities($qb);
	}
	public function findLast(int $boardId): ?ChainEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('seq', 'DESC')->setMaxResults(1);
		try { return $this->findEntity($qb); } catch (DoesNotExistException) { return null; }
	}
	/** @param list<int> $activityIds @return array<int,true> activity ids among $activityIds referenced by a chain entry */
	public function findActivityIdsAmong(array $activityIds): array {
		if ($activityIds === []) { return []; }
		$qb = $this->db->getQueryBuilder();
		$qb->select('activity_id')->from($this->getTableName())
			->where($qb->expr()->in('activity_id', $qb->createNamedParameter($activityIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
		$out = [];
		$res = $qb->executeQuery();
		while (($row = $res->fetch()) !== false) { $out[(int)$row['activity_id']] = true; }
		$res->closeCursor();
		return $out;
	}

	public function find(int $id): ChainEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var ChainEntry $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
