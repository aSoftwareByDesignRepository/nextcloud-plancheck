<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class CardLabelMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_card_labels', CardLabel::class);
	}

	/** Overview batch read (FM-OV-01): label rows for many cards, one query. @param list<int> $cardIds @return list<CardLabel> */
	public function findByCardIds(array $cardIds): array {
		if ($cardIds === []) return [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('card_id', $qb->createNamedParameter($cardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
		return $this->findEntities($qb);
	}

	public function findByCard(int $cardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}
	public function deleteByCard(int $cardId): void {
		foreach ($this->findByCard($cardId) as $l) { $this->delete($l); }
	}
	public function deleteByCardLabel(int $labelId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())->where($qb->expr()->eq('label_id', $qb->createNamedParameter($labelId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	public function find(int $id): CardLabel {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var CardLabel $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
