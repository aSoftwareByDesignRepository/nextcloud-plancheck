<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class AttachmentMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_attachments', Attachment::class);
	}

	public function findByCard(int $cardId, bool $includeDeleted = false): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'ASC');
		if (!$includeDeleted) { $qb->andWhere($qb->expr()->isNull('deleted_at')); }
		return $this->findEntities($qb);
	}

	/**
	 * Batched live-attachment counts per card (spec §9 anti-Deck rule:
	 * one grouped query, never one query per card).
	 *
	 * @param list<int> $cardIds
	 * @return array<int,int> cardId => count
	 */
	public function countsByCardIds(array $cardIds): array {
		if ($cardIds === []) return [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('card_id')->addSelect($qb->func()->count('*', 'total'))
			->from($this->getTableName())
			->where($qb->expr()->in('card_id', $qb->createNamedParameter($cardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->groupBy('card_id');
		$out = [];
		$res = $qb->executeQuery();
		while (($row = $res->fetch()) !== false) { $out[(int)$row['card_id']] = (int)($row['total'] ?? 0); }
		$res->closeCursor();
		return $out;
	}

	/** Soft-deleted attachments whose retention expired (CleanupJob blob purge). */
	public function findDeletedBefore(string $cutoff): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->isNotNull('deleted_at'))
			->andWhere($qb->expr()->lt('deleted_at', $qb->createNamedParameter($cutoff)));
		return $this->findEntities($qb);
	}

	/**
	 * Archive-path orphans: attachments whose OWN deleted_at is null but whose
	 * card was soft-deleted before $cutoff. Archiving a card never stamped its
	 * attachments, so the plain retention purge could never see them (EC-07
	 * archive sub-path, documented 2026-12-11). CleanupJob purges blob + row.
	 *
	 * @return Attachment[]
	 */
	public function findOrphanedByDeletedCards(string $cutoff): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('a.*')->from($this->getTableName(), 'a')
			->innerJoin('a', 'plc_cards', 'c', $qb->expr()->eq('c.id', 'a.card_id'))
			->where($qb->expr()->isNotNull('c.deleted_at'))
			->andWhere($qb->expr()->lt('c.deleted_at', $qb->createNamedParameter($cutoff)))
			->andWhere($qb->expr()->isNull('a.deleted_at'));
		return $this->findEntities($qb);
	}

	public function find(int $id): Attachment {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var Attachment $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
