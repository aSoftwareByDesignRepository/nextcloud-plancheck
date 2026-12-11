<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class LinkMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_links', Link::class);
	}

	public function findByCard(int $cardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}
	/** Overview batch read (FM-OV-09): links for many cards, one query, payload order = id asc. @param list<int> $cardIds @return list<Link> */
	public function findByCardIds(array $cardIds): array {
		if ($cardIds === []) return [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('card_id', $qb->createNamedParameter($cardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	public function findByTarget(string $app, string $type, string $targetId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('target_app', $qb->createNamedParameter($app)))
			->andWhere($qb->expr()->eq('target_type', $qb->createNamedParameter($type)))
			->andWhere($qb->expr()->eq('target_id', $qb->createNamedParameter($targetId)));
		return $this->findEntities($qb);
	}

	public function find(int $id): Link {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var Link $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
