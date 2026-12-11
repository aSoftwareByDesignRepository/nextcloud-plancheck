<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class CheckItemMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_checkitems', CheckItem::class);
	}

	public function findByCard(int $cardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('position', 'ASC');
		return $this->findEntities($qb);
	}
	/**
	 * Overview batch read (FM-OV-01): checklist done/total per card in one
	 * grouped query. Rows aggregated in SQL via COUNT + conditional SUM.
	 * @param list<int> $cardIds @return array<int, array{done:int,total:int}>
	 */
	public function countsByCardIds(array $cardIds): array {
		if ($cardIds === []) return [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('card_id')->addSelect($qb->func()->count('*', 'total'))
			// NC35 sum() has no alias param (silently ignored) — alias via createFunction (kb26 live proof).
			->addSelect($qb->createFunction('SUM(CASE WHEN is_done = 1 THEN 1 ELSE 0 END) AS done'))
			->from($this->getTableName())
			->where($qb->expr()->in('card_id', $qb->createNamedParameter($cardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
			->groupBy('card_id');
		$out = [];
		$result = $qb->executeQuery();
		while (($row = $result->fetch()) !== false) {
			$cid = (int)$row['card_id'];
			$out[$cid] = ['done' => (int)($row['done'] ?? 0), 'total' => (int)($row['total'] ?? 0)];
		}
		$result->closeCursor();
		return $out;
	}

	public function deleteByCard(int $cardId): void {
		foreach ($this->findByCard($cardId) as $i) { $this->delete($i); }
	}

	public function find(int $id): CheckItem {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var CheckItem $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
