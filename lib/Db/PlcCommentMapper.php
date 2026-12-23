<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class PlcCommentMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_comments', PlcComment::class);
	}

	public function findByCard(int $cardId, bool $includeDeleted = false): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'ASC');
		if (!$includeDeleted) { $qb->andWhere($qb->expr()->isNull('deleted_at')); }
		return $this->findEntities($qb);
	}
	public function countRecentByUser(string $uid, string $since): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'c'))->from($this->getTableName())
			->where($qb->expr()->eq('author_uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** One grouped query for card-face comment counts (no per-card query). @param list<int> $cardIds @return array<int,int> */
	public function countsByCardIds(array $cardIds): array {
		if ($cardIds === []) { return []; }
		$qb = $this->db->getQueryBuilder();
		$qb->select('card_id')->addSelect($qb->func()->count('*', 'c'))->from($this->getTableName())
			->where($qb->expr()->in('card_id', $qb->createNamedParameter($cardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->isNull('deleted_at'))->groupBy('card_id');
		$res = $qb->executeQuery(); $out = [];
		while ($row = $res->fetch()) { $out[(int)$row['card_id']] = (int)$row['c']; }
		$res->closeCursor();
		return $out;
	}

	public function find(int $id): PlcComment {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var PlcComment $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
