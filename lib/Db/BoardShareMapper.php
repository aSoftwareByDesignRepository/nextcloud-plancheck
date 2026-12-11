<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class BoardShareMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_board_shares', BoardShare::class);
	}

	public function findByBoard(int $boardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}
	public function findOne(int $boardId, string $ptype, string $participantId): ?BoardShare {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('ptype', $qb->createNamedParameter($ptype)))
			->andWhere($qb->expr()->eq('participant_id', $qb->createNamedParameter($participantId)));
		try { return $this->findEntity($qb); } catch (DoesNotExistException) { return null; }
	}
	public function findByParticipant(string $ptype, string $participantId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('ptype', $qb->createNamedParameter($ptype)))
			->andWhere($qb->expr()->eq('participant_id', $qb->createNamedParameter($participantId)));
		return $this->findEntities($qb);
	}
	public function deleteByBoard(int $boardId): void {
		foreach ($this->findByBoard($boardId) as $s) { $this->delete($s); }
	}

	public function find(int $id): BoardShare {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var BoardShare $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
