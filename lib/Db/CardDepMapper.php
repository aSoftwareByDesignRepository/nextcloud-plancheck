<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<CardDep> */
class CardDepMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'plc_card_deps', CardDep::class);
	}

	/** @return list<CardDep> */
	public function findByBoard(int $boardId, int $limit = 501): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function findById(int $id): ?CardDep
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (\Throwable) {
			return null;
		}
	}

	public function findPair(int $fromCardId, int $toCardId): ?CardDep
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('from_card_id', $qb->createNamedParameter($fromCardId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('to_card_id', $qb->createNamedParameter($toCardId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * Batched per-card edge counts for card serialization: one grouped query
	 * per direction regardless of card count.
	 *
	 * @param list<int> $cardIds
	 * @return array<int,array{blockedBy:int,blocks:int}>
	 */
	public function countsByCardIds(array $cardIds): array
	{
		$out = [];
		if ($cardIds === []) {
			return $out;
		}
		$directions = [['to_card_id', 'blockedBy'], ['from_card_id', 'blocks']];
		foreach ($directions as [$column, $key]) {
			$qb = $this->db->getQueryBuilder();
			$qb->select($column)
				->addSelect($qb->func()->count('id', 'n'))
				->from($this->getTableName())
				->where($qb->expr()->in($column, $qb->createNamedParameter($cardIds, IQueryBuilder::PARAM_INT_ARRAY)))
				->groupBy($column);
			$res = $qb->executeQuery();
			while (($row = $res->fetch()) !== false) {
				$cardId = (int)$row[$column];
				$out[$cardId][$key] = (int)$row['n'];
			}
			$res->closeCursor();
		}
		return $out;
	}

	/**
	 * Whole-board edge adjacency for the bounded cycle walk:
	 * fromCardId => list of toCardIds. One query, no per-node reads.
	 *
	 * @return array<int,list<int>>
	 */
	public function adjacencyByBoard(int $boardId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('from_card_id')->addSelect('to_card_id')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$out = [];
		while (($row = $res->fetch()) !== false) {
			$out[(int)$row['from_card_id']][] = (int)$row['to_card_id'];
		}
		$res->closeCursor();
		return $out;
	}

	public function deleteByCard(int $cardId): int
	{		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->orX(
				$qb->expr()->eq('from_card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq('to_card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)),
			));
		return $qb->executeStatement();
	}

	public function deleteByBoard(int $boardId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/** Cleanup sweep: rows whose from/to card no longer exists, bounded. */
	public function deleteOrphanedCards(int $limit = 1000): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('d.id')->from($this->getTableName(), 'd')
			->leftJoin('d', 'plc_cards', 'f', 'd.from_card_id = f.id')
			->leftJoin('d', 'plc_cards', 't', 'd.to_card_id = t.id')
			->where($qb->expr()->orX(
				$qb->expr()->isNull('f.id'),
				$qb->expr()->isNull('t.id'),
			))
			->setMaxResults($limit);
		$res = $qb->executeQuery();
		$ids = array_map('intval', $res->fetchAll(\PDO::FETCH_COLUMN));
		$res->closeCursor();
		if ($ids === []) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		return $qb->executeStatement();
	}
}
