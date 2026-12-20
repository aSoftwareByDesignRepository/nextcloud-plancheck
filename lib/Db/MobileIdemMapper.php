<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class MobileIdemMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_mobile_idem', MobileIdem::class);
	}

	public function findByUidKey(string $uid, string $key): ?MobileIdem {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('idem_key', $qb->createNamedParameter($key)));
		try { return $this->findEntity($qb); } catch (DoesNotExistException) { return null; }
	}

	public function find(int $id): MobileIdem {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var MobileIdem $e */
		$e = $this->findEntity($qb);
		return $e;
	}

	/**
	 * Retention: idempotency records only guard retries; past the retention
	 * window they are dead weight (unbounded growth otherwise).
	 */
	public function deleteOlderThan(string $cutoff): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($cutoff)));
		return $qb->executeStatement();
	}
}
