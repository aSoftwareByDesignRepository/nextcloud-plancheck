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

	/** Soft-deleted attachments whose retention expired (CleanupJob blob purge). */
	public function findDeletedBefore(string $cutoff): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->isNotNull('deleted_at'))
			->andWhere($qb->expr()->lt('deleted_at', $qb->createNamedParameter($cutoff)));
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
