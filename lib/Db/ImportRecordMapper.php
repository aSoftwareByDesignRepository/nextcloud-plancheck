<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class ImportRecordMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_imports', ImportRecord::class);
	}

	public function findByHash(string $hash): ?ImportRecord {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('file_hash', $qb->createNamedParameter($hash)));
		try { return $this->findEntity($qb); } catch (DoesNotExistException) { return null; }
	}

	public function find(int $id): ImportRecord {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var ImportRecord $e */
		$e = $this->findEntity($qb);
		return $e;
	}
}
