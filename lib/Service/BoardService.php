<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\BoardMapper;
use OCA\PlanCheck\Db\BoardShare;
use OCA\PlanCheck\Db\BoardShareMapper;
use OCA\PlanCheck\Db\ColumnEntity;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\DbError;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\Lock\ILockingProvider;
use OCP\IConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;

/** Board CRUD + shares + flags (FM-02, spec §3/§11.3). */
class BoardService
{
	public const FLAG_ARCHIVED = 1;
	public const FLAG_EVIDENCE_CHAIN = 2;

	public const MAX_SHARES = 500;

	public function __construct(
		private readonly BoardMapper $boardMapper,
		private readonly BoardShareMapper $boardShareMapper,
		private readonly ColumnEntityMapper $columnMapper,
		private readonly CardMapper $cardMapper,
		private readonly PermissionService $permissions,
		private readonly ActivityService $activity,
		private readonly LicenseService $license,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly IConfig $config,
		private readonly ITimeFactory $timeFactory,
		private readonly IDBConnection $db,
		private readonly ILockingProvider $locking,
	) {
	}

	public static function flag(Board $board, int $flag): bool
	{
		return ((int)$board->getFlags() & $flag) !== 0;
	}

	/** @param list<string> $defaultColumnTitles localized by the caller */
	public function create(string $uid, string $title, ?string $colorKey, array $defaultColumnTitles = ['To do', 'Doing', 'Done']): Board
	{
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 190) {
			throw new ValidationException(['title' => 'title_invalid']);
		}
		$now = $this->now();
		$chainDefault = (int)$this->config->getAppValue('plancheck', 'evidence_chain_default', '0') === 1
			&& $this->license->canUseEvidenceChain();

		$board = new Board();
		$board->setOwnerUid($uid);
		$board->setTitle($title);
		$board->setColorKey($colorKey);
		$board->setFlags($chainDefault ? self::FLAG_EVIDENCE_CHAIN : 0);
		$board->setCreatedAt($now);
		$board->setUpdatedAt($now);

		$this->db->beginTransaction();
		try {
			$board = $this->boardMapper->insert($board);
			$position = 1024;
			foreach ($defaultColumnTitles as $columnTitle) {
				$column = new ColumnEntity();
				$column->setBoardId((int)$board->getId());
				$column->setTitle($columnTitle);
				$column->setPosition($position);
				$column->setIsDone($columnTitle === end($defaultColumnTitles) ? 1 : 0);
				$this->columnMapper->insert($column);
				$position += 1024;
			}
			$this->activity->record($board, null, $uid, 'board_created', ['title' => $title]);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
		return $board;
	}

	public function rename(Board $board, string $actorUid, string $title, ?string $colorKey): Board
	{
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 190) {
			throw new ValidationException(['title' => 'title_invalid']);
		}
		$board->setTitle($title);
		$board->setColorKey($colorKey);
		$board->setUpdatedAt($this->now());
		$board = $this->boardMapper->update($board);
		$this->activity->record($board, null, $actorUid, 'board_updated', ['title' => $title]);
		return $board;
	}

	/**
	 * Share a board (spec §12): granter role caps the grant —
	 * owner→any role; manager→≤manager; editor/viewer→cannot share.
	 * Participant must exist (user) / exist (group) — never a ghost row.
	 */
	public function share(Board $board, string $actorUid, string $actorRole, string $ptype, string $participantId, string $role): BoardShare
	{
		if (!in_array($role, ['viewer', 'editor', 'manager'], true)) {
			throw new ValidationException(['role' => 'role_invalid']);
		}
		// Granter cap (§12): owner→any grantable role; manager→≤manager
		// (every grantable role is ≤ manager); editor/viewer→cannot share.
		if ($actorRole !== 'owner' && $actorRole !== 'manager') {
			throw new ValidationException(['role' => 'insufficient_grant_role']);
		}
		if ($ptype === 'user') {
			if ($this->userManager->get($participantId) === null) {
				throw new ValidationException(['participant' => 'user_not_found']);
			}
		} elseif ($ptype === 'group') {
			if (!$this->groupManager->groupExists($participantId)) {
				throw new ValidationException(['participant' => 'group_not_found']);
			}
		} else {
			throw new ValidationException(['ptype' => 'ptype_invalid']);
		}
		// Serialize share grants per board: pre-check + insert is a classic
		// check-then-act race; the UNIQUE index stays as the backstop below.
		$lockKey = 'plancheck/board/' . (int)$board->getId();
		\OCA\PlanCheck\Support\ExclusiveLock::acquireLock($this->locking, $lockKey);
		try {
			$existing = $this->boardShareMapper->findOne((int)$board->getId(), $ptype, $participantId);
			if ($existing !== null) {
				$existing->setRole($role);
				$share = $this->boardShareMapper->update($existing);
				$this->activity->record($board, null, $actorUid, 'share_updated', ['ptype' => $ptype, 'participant' => $participantId, 'role' => $role]);
				return $share;
			}
			$shares = $this->boardShareMapper->findByBoard((int)$board->getId());
			if (count($shares) >= self::MAX_SHARES) {
				throw new ValidationException(['participant' => 'share_limit_reached']);
			}
			$share = new BoardShare();
			$share->setBoardId((int)$board->getId());
			$share->setPtype($ptype);
			$share->setParticipantId($participantId);
			$share->setRole($role);
			$share->setCreatedAt($this->now());
			try {
				$share = $this->boardShareMapper->insert($share);
			} catch (\Throwable $e) {
				// Concurrent grant for the same participant: the UNIQUE index
				// decides. The loser converges on the winner's row and applies
				// its requested role, exactly like the sequential update path.
				if (!DbError::isUniqueConstraint($e)) {
					throw $e;
				}
				$existing = $this->boardShareMapper->findOne((int)$board->getId(), $ptype, $participantId);
				if ($existing === null) {
					throw $e;
				}
				$existing->setRole($role);
				$share = $this->boardShareMapper->update($existing);
				$this->activity->record($board, null, $actorUid, 'share_updated', ['ptype' => $ptype, 'participant' => $participantId, 'role' => $role]);
				return $share;
			}
			$this->activity->record($board, null, $actorUid, 'share_created', ['ptype' => $ptype, 'participant' => $participantId, 'role' => $role]);
			return $share;
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	public function unshare(Board $board, string $actorUid, string $actorRole, int $shareId): void
	{
		if ($actorRole !== 'owner' && $actorRole !== 'manager') {
			throw new ValidationException(['role' => 'insufficient_grant_role']);
		}
		try {
			$share = $this->boardShareMapper->find($shareId);
		} catch (\Throwable) {
			return;
		}
		if ((int)$share->getBoardId() !== (int)$board->getId()) {
			return;
		}
		$this->boardShareMapper->delete($share);
		$this->activity->record($board, null, $actorUid, 'share_removed', ['participant' => (string)$share->getParticipantId()]);
	}

	/** Evidence chain toggle — PLC2-licensed enablement (MH-19). */
	public function setEvidenceChain(Board $board, string $actorUid, bool $enabled): Board
	{
		if ($enabled && !$this->license->canUseEvidenceChain()) {
			throw new ValidationException(['evidence_chain' => 'license_required']);
		}
		$flags = (int)$board->getFlags();
		$flags = $enabled ? ($flags | self::FLAG_EVIDENCE_CHAIN) : ($flags & ~self::FLAG_EVIDENCE_CHAIN);
		$board->setFlags($flags);
		$board->setUpdatedAt($this->now());
		$board = $this->boardMapper->update($board);
		$this->activity->record($board, null, $actorUid, $enabled ? 'evidence_chain_enabled' : 'evidence_chain_disabled', []);
		return $board;
	}

	public function setArchived(Board $board, string $actorUid, bool $archived): Board
	{
		$flags = (int)$board->getFlags();
		$flags = $archived ? ($flags | self::FLAG_ARCHIVED) : ($flags & ~self::FLAG_ARCHIVED);
		$board->setFlags($flags);
		$board->setUpdatedAt($this->now());
		$board = $this->boardMapper->update($board);
		$this->activity->record($board, null, $actorUid, $archived ? 'board_archived' : 'board_restored', []);
		return $board;
	}

	/** Soft-delete the board and cascade soft-delete children in one tx. */
	public function delete(Board $board, string $actorUid): void
	{
		$now = $this->now();
		$this->db->beginTransaction();
		try {
			foreach ($this->cardMapper->findByBoard((int)$board->getId(), true) as $card) {
				if ($card->getDeletedAt() === null) {
					$card->setDeletedAt($now);
					$this->cardMapper->update($card);
				}
			}
			foreach ($this->columnMapper->findByBoard((int)$board->getId(), true) as $column) {
				if ($column->getDeletedAt() === null) {
					$column->setDeletedAt($now);
					$this->columnMapper->update($column);
				}
			}
			$board->setDeletedAt($now);
			$board->setUpdatedAt($now);
			$this->boardMapper->update($board);
			$this->activity->record($board, null, $actorUid, 'board_deleted', []);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
	}

	/**
	 * Boards whose owner account no longer exists (EC-09). Only app
	 * admins may see or repair these; everyone else gets uniform 404
	 * at the controller.
	 *
	 * @return list<array{id:int,title:string,ownerUid:string,createdAt:?string}>
	 */
	public function orphanBoards(): array
	{
		$out = [];
		foreach ($this->boardMapper->findAllActive() as $board) {
			$owner = (string)$board->getOwnerUid();
			if ($owner !== '' && $this->userManager->get($owner) === null) {
				$out[] = [
					'id' => (int)$board->getId(),
					'title' => (string)$board->getTitle(),
					'ownerUid' => $owner,
					'createdAt' => $board->getCreatedAt(),
				];
			}
		}
		return $out;
	}

	/** Transfer an orphaned board to an existing user (EC-09). */
	public function transferOwnership(Board $board, string $actorUid, string $newOwnerUid): Board
	{
		$newOwnerUid = trim($newOwnerUid);
		if ($newOwnerUid === '' || $this->userManager->get($newOwnerUid) === null) {
			throw new ValidationException(['newOwnerUid' => 'user_not_found']);
		}
		$oldOwner = (string)$board->getOwnerUid();
		if ($oldOwner !== '' && $this->userManager->get($oldOwner) !== null) {
			throw new ValidationException(['boardId' => 'not_orphaned']);
		}
		$board->setOwnerUid($newOwnerUid);
		$board->setUpdatedAt($this->now());
		$board = $this->boardMapper->update($board);
		$this->activity->record($board, null, $actorUid, 'board_transferred', [
			'fromOwnerUid' => $oldOwner,
			'toOwnerUid' => $newOwnerUid,
		]);
		return $board;
	}

	/** @return array<string,mixed> */
	public function serialize(Board $board, ?string $role): array
	{
		return [
			'id' => (int)$board->getId(),
			'title' => (string)$board->getTitle(),
			'colorKey' => $board->getColorKey(),
			'ownerUid' => (string)$board->getOwnerUid(),
			'archived' => self::flag($board, self::FLAG_ARCHIVED),
			'evidenceChain' => self::flag($board, self::FLAG_EVIDENCE_CHAIN),
			'evidenceChainLicensed' => $this->license->canUseEvidenceChain(),
			'role' => $role,
			'createdAt' => $board->getCreatedAt(),
			'updatedAt' => $board->getUpdatedAt(),
		];
	}

	private function now(): string
	{
		return $this->timeFactory->getDateTime()->format('Y-m-d H:i:s');
	}
}
