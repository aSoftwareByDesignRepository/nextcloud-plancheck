<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class TimeBookingMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_time_bookings', TimeBooking::class);
	}

	public function findByCardIdem(int $cardId, string $idemKey): ?TimeBooking {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('idem_key', $qb->createNamedParameter($idemKey)));
		try { return $this->findEntity($qb); } catch (DoesNotExistException) { return null; }
	}
	public function findByCard(int $cardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}
	public function countByCard(int $cardId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'c'))->from($this->getTableName())
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}
	/**
	 * Overview batch read (FM-OV-09): booked-minutes sum per card in one
	 * grouped query — exactly serialize()'s source (plc_time_bookings).
	 * @param list<int> $cardIds @return array<int,int> cardId => minutes (only cards with ≥1 booking)
	 */
	public function sumsByCardIds(array $cardIds): array {
		if ($cardIds === []) return [];
		$qb = $this->db->getQueryBuilder();
		// NC35 IQueryFunction::sum() takes no alias (extra arg silently
		// ignored, kb26 live proof: bookedMinutes read back 0) — alias via createFunction.
		$qb->select('card_id')->addSelect($qb->createFunction('SUM(duration_minutes) AS mins'))
			->from($this->getTableName())
			->where($qb->expr()->in('card_id', $qb->createNamedParameter($cardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
			->groupBy('card_id');
		$out = [];
		$result = $qb->executeQuery();
		while (($row = $result->fetch()) !== false) {
			$out[(int)$row['card_id']] = (int)($row['mins'] ?? 0);
		}
		$result->closeCursor();
		return $out;
	}

	public function findBySourceKey(string $sourceKey): ?TimeBooking {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('source_key', $qb->createNamedParameter($sourceKey)));
		try { return $this->findEntity($qb); } catch (DoesNotExistException) { return null; }
	}

	public function find(int $id): TimeBooking {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var TimeBooking $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
