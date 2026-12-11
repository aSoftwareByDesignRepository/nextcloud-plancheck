<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class LabelMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_labels', Label::class);
	}

	public function findByBoard(int $boardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('title', 'ASC');
		return $this->findEntities($qb);
	}

	public function find(int $id): Label {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var Label $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
