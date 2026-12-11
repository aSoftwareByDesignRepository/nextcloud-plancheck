<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class BoardMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_boards', Board::class);
	}

	public function findNotDeleted(int $id): ?Board {
		try { $b = $this->find($id); } catch (\Throwable) { return null; }
		return ($b instanceof Board && $b->getDeletedAt() === null) ? $b : null;
	}
	public function findByOwner(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('owner_uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		return $this->findEntities($qb);
	}
	public function findAllActive(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->isNull('deleted_at'));
		return $this->findEntities($qb);
	}

	public function find(int $id): Board {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var Board $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
