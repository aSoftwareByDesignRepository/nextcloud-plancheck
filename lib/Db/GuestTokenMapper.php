<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

class GuestTokenMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'plc_guest_tokens', GuestToken::class);
	}

	public function findByHash(string $hash): ?GuestToken {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('token_hash', $qb->createNamedParameter($hash)));
		try { return $this->findEntity($qb); } catch (DoesNotExistException) { return null; }
	}
	public function findByBoard(int $boardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'DESC');
		return $this->findEntities($qb);
	}

	public function find(int $id): GuestToken {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		/** @var GuestToken $e */
		$e = $this->findEntity($qb);
		return $e;
	}

	/**
	 * Retention: revoked or expired tokens older than the cutoff carry no
	 * access anymore; their hashes are only retained for 90 days of audit.
	 */
	public function deleteDeadBefore(string $cutoff): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->orX(
				$qb->expr()->andX($qb->expr()->isNotNull('revoked_at'), $qb->expr()->lt('revoked_at', $qb->createNamedParameter($cutoff))),
				$qb->expr()->andX($qb->expr()->isNotNull('expires_at'), $qb->expr()->lt('expires_at', $qb->createNamedParameter($cutoff))),
			));
		return $qb->executeStatement();
	}
}
