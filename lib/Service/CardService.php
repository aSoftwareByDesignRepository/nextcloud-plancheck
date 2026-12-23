<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\AttachmentMapper;
use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\CardAssignee;
use OCA\PlanCheck\Db\CardAssigneeMapper;
use OCA\PlanCheck\Db\CardDepMapper;
use OCA\PlanCheck\Db\CardLabelMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\CheckItem;
use OCA\PlanCheck\Db\CheckItemMapper;
use OCA\PlanCheck\Db\ColumnEntity;
use OCA\PlanCheck\Db\PlcCommentMapper;
use OCA\PlanCheck\Db\TimeBookingMapper;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\RevisionConflictException;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\PositionCalculator;
use OCA\PlanCheck\Support\Recurrence;
use OCP\IDBConnection;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;
use OCP\IUserManager;

/**
 * Cards (FM-04/05): ordered by integer position inside a column,
 * optimistic-locked by `revision` (CAS — stale writer gets 409 with
 * fresh state, never silent last-write-wins), moved via drag OR the
 * equal-citizen dialog (identical mutation), WIP breach advisory only.
 */
class CardService
{
	public const MAX_CARDS_PER_BOARD = 5000;

	/** Fields a PATCH may touch — everything else is server-owned (§12). */
	public const PATCHABLE_FIELDS = ['title', 'description_md', 'start_at', 'due_at', 'est_minutes', 'color_key', 'blocked', 'blocked_reason', 'recurrence'];

	public function __construct(
		private readonly CardMapper $cardMapper,
		private readonly CardAssigneeMapper $assigneeMapper,
		private readonly CardLabelMapper $cardLabelMapper,
		private readonly CheckItemMapper $checkItemMapper,
		private readonly ColumnService $columns,
		private readonly ActivityService $activity,
		private readonly TimeBookingMapper $bookingMapper,
		private readonly AttachmentMapper $attachmentMapper,
		private readonly PlcCommentMapper $commentMapper,
		private readonly NotificationService $notifications,
		private readonly WatcherService $watchers,
		private readonly IUserManager $userManager,
		private readonly ITimeFactory $timeFactory,
		private readonly ILockingProvider $locking,
		private readonly IDBConnection $db,
		private readonly CardDepMapper $depMapper,
	) {
	}

	public function cardOr404(int $cardId): Card
	{
		$card = $this->cardMapper->findActive($cardId);
		if ($card === null) {
			throw new NotFoundException();
		}
		return $card;
	}

	public function create(Board $board, ColumnEntity $column, string $actorUid, string $title, ?string $descriptionMd = null, ?int $estMinutes = null, ?string $startAt = null, ?string $dueAt = null, ?string $colorKey = null): Card
	{
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 500) {
			throw new ValidationException(['title' => 'title_invalid']);
		}
		if ($descriptionMd !== null && mb_strlen($descriptionMd) > 100000) {
			throw new ValidationException(['description_md' => 'description_too_long']);
		}
		$this->assertDates($startAt, $dueAt);
		// Board lock + transaction: count check and end-position read must
		// be atomic with the insert, else concurrent creates in one column
		// pick the same position (kb26 probe: 12 parallel creates produced
		// a duplicate position). Same pattern as patch()/move().
		$lockKey = 'plancheck/board/' . (int)$board->getId();
		\OCA\PlanCheck\Support\ExclusiveLock::acquireLock($this->locking, $lockKey);
		try {
			$this->db->beginTransaction();
			try {
				$boardCards = $this->cardMapper->findByBoard((int)$board->getId());
				if (count($boardCards) >= self::MAX_CARDS_PER_BOARD) {
					throw new ValidationException(['title' => 'board_card_limit_reached']);
				}
				$now = $this->now();
				$card = new Card();
				$card->setBoardId((int)$board->getId());
				$card->setColumnId((int)$column->getId());
				$card->setTitle($title);
				$card->setDescriptionMd($descriptionMd);
				$card->setPosition($this->endPositionForColumn((int)$column->getId()));
				$card->setStartAt($startAt);
				$card->setDueAt($dueAt);
				$card->setEstMinutes($estMinutes);
				$card->setColorKey($colorKey);
				$card->setRevision(1);
				$card->setCreatedBy($actorUid);
				$card->setCreatedAt($now);
				$card->setUpdatedAt($now);
				$card = $this->cardMapper->insert($card);
				$this->activity->record($board, (int)$card->getId(), $actorUid, 'card_created', ['title' => $title, 'columnId' => (int)$column->getId()]);
				$this->db->commit();
				return $card;
			} catch (\Throwable $e) {
				$this->db->rollback();
				throw $e;
			}
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * @param array<string,mixed> $fields allowlisted subset (PATCHABLE_FIELDS)
	 * @throws RevisionConflictException when expectedRevision is missing/stale (fail-closed CAS)
	 */
	public function patch(Card $card, Board $board, string $actorUid, array $fields, ?int $expectedRevision): Card
	{
		// CAS must hold against the freshest row, not the caller's copy:
		// board lock + transaction + re-read (same pattern as move()).
		// Two concurrent PATCHes with the same expectedRevision serialize
		// here; the loser re-reads the winner's revision and gets 409.
		$lockKey = 'plancheck/board/' . (int)$board->getId();
		\OCA\PlanCheck\Support\ExclusiveLock::acquireLock($this->locking, $lockKey);
		try {
			$this->db->beginTransaction();
			try {
				$fresh = $this->cardMapper->findActive((int)$card->getId());
				if ($fresh === null) {
					throw new NotFoundException();
				}
				$this->assertRevision($fresh, $expectedRevision);
				$card = $fresh;
				foreach ($fields as $key => $value) {
					if (!in_array($key, self::PATCHABLE_FIELDS, true)) {
						throw new ValidationException([$key => 'field_not_patchable']);
					}
				}
				if (array_key_exists('title', $fields)) {
					$title = trim((string)$fields['title']);
					if ($title === '' || mb_strlen($title) > 500) {
						throw new ValidationException(['title' => 'title_invalid']);
					}
					$card->setTitle($title);
				}
				if (array_key_exists('description_md', $fields)) {
					$desc = $fields['description_md'] === null ? null : (string)$fields['description_md'];
					if ($desc !== null && mb_strlen($desc) > 100000) {
						throw new ValidationException(['description_md' => 'description_too_long']);
					}
					$card->setDescriptionMd($desc);
				}
				if (array_key_exists('start_at', $fields) || array_key_exists('due_at', $fields)) {
					$startAt = array_key_exists('start_at', $fields) ? $this->nullableDateTime($fields['start_at'], 'start_at') : $card->getStartAt();
					$dueAt = array_key_exists('due_at', $fields) ? $this->nullableDateTime($fields['due_at'], 'due_at') : $card->getDueAt();
					$this->assertDates($startAt, $dueAt);
					$card->setStartAt($startAt);
					$card->setDueAt($dueAt);
				}
				if (array_key_exists('est_minutes', $fields)) {
					$est = $fields['est_minutes'];
					if ($est !== null && (!is_int($est) || $est < 0 || $est > 100000)) {
						throw new ValidationException(['est_minutes' => 'est_invalid']);
					}
					$card->setEstMinutes($est);
				}
				if (array_key_exists('color_key', $fields)) {
					$card->setColorKey($fields['color_key'] === null ? null : (string)$fields['color_key']);
				}
				if (array_key_exists('recurrence', $fields)) {
					$rule = $fields['recurrence'];
					if ($rule !== null && !is_string($rule)) {
						throw new ValidationException(['recurrence' => 'recurrence_invalid']);
					}
					try {
						$card->setRecurrence(Recurrence::canonical($rule === null ? null : (string)$rule));
					} catch (\InvalidArgumentException) {
						throw new ValidationException(['recurrence' => 'recurrence_invalid']);
					}
				}
				$blockedTransition = null;
				if (array_key_exists('blocked', $fields) || array_key_exists('blocked_reason', $fields)) {
					$wasBlocked = (int)$card->getBlocked() === 1;
					$blocked = array_key_exists('blocked', $fields) ? (bool)$fields['blocked'] : $wasBlocked;
					$reason = array_key_exists('blocked_reason', $fields) ? $fields['blocked_reason'] : $card->getBlockedReason();
					if ($reason !== null) {
						$reason = trim((string)$reason);
						if ($reason === '') { $reason = null; }
					}
					if ($reason !== null && mb_strlen($reason) > 190) {
						throw new ValidationException(['blocked_reason' => 'blocked_reason_invalid']);
					}
					if (!$blocked) { $reason = null; $card->setBlockedAt(null); }
					elseif (!$wasBlocked) { $card->setBlockedAt($this->now()); }
					$card->setBlocked($blocked ? 1 : 0);
					$card->setBlockedReason($blocked ? $reason : null);
					if ($blocked !== $wasBlocked) { $blockedTransition = $blocked ? 'card_blocked' : 'card_unblocked'; }
				}
				$card->setRevision((int)$card->getRevision() + 1);
				$card->setUpdatedAt($this->now());
				$card = $this->cardMapper->update($card);
				$this->activity->record($board, (int)$card->getId(), $actorUid, 'card_updated', [
					'fields' => array_keys($fields),
					'revision' => (int)$card->getRevision(),
				]);
				if ($blockedTransition !== null) {
					$this->activity->record($board, (int)$card->getId(), $actorUid, $blockedTransition, ['reason' => $card->getBlockedReason()]);
				}
				$this->db->commit();
				/* S4 (FM-CO-02): only title/due/description changes notify. */
				if (array_intersect(['title', 'description_md', 'due_at'], array_keys($fields)) !== []) {
					$this->notifications->watcherEvent($board, $card, $actorUid, 'card_updated', $this->watchers->watcherUids($card));
				}
				return $card;
			} catch (\Throwable $e) {
				$this->db->rollback();
				throw $e;
			}
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Move a card (US-201): same mutation for drag and dialog paths.
	 * Cross-board column → 422 (EC-04). WIP breach is advisory (200 +
	 * flag + activity), never an error (§7).
	 *
	 * @return array{card: Card, wipExceeded: bool, columnId: int}
	 */
	public function move(Card $card, Board $board, string $actorUid, int $destColumnId, ?int $afterCardId, ?int $beforeCardId, ?int $explicitPosition, ?int $expectedRevision): array
	{
		$this->assertRevision($card, $expectedRevision);
		$dest = $this->columns->columnOr404($destColumnId, (int)$board->getId());

		$lockKey = 'plancheck/board/' . (int)$board->getId();
		\OCA\PlanCheck\Support\ExclusiveLock::acquireLock($this->locking, $lockKey);
		try {
			$this->db->beginTransaction();
			try {
				// Re-read under lock so CAS checks the freshest row.
				$fresh = $this->cardMapper->findActive((int)$card->getId());
				if ($fresh === null) {
					throw new NotFoundException();
				}
				if ($expectedRevision !== (int)$fresh->getRevision()) {
					throw new RevisionConflictException($this->serialize($fresh, $board));
				}
				$card = $fresh;

				$siblings = array_values(array_filter(
					$this->cardMapper->findByColumn($destColumnId),
					static fn (Card $c): bool => (int)$c->getId() !== (int)$card->getId()
				));
				$insertIndex = $this->resolveInsertIndex($siblings, $afterCardId, $beforeCardId, $explicitPosition, $card);
				$position = $this->positionAtIndex($siblings, $insertIndex, $destColumnId !== (int)$card->getColumnId() || true);

				$oldColumnId = (int)$card->getColumnId();
				$oldColumn = null;
				try {
					$oldColumn = $this->columns->columnOr404($oldColumnId, (int)$board->getId());
				} catch (\Throwable) {
					// A card in a vanished column has no "came from" state to
					// recur from; the move itself still proceeds.
				}
				$card->setColumnId($destColumnId);
				$card->setBoardId((int)$board->getId());
				$card->setPosition($position);
				$card->setRevision((int)$card->getRevision() + 1);
				$card->setUpdatedAt($this->now());
				$card = $this->cardMapper->update($card);

				$destCards = $this->cardMapper->findByColumn($destColumnId);
				$wipExceeded = $dest->getWipLimit() !== null && count($destCards) > (int)$dest->getWipLimit();

				$this->activity->record($board, (int)$card->getId(), $actorUid, 'card_moved', [
					'fromColumnId' => $oldColumnId,
					'toColumnId' => $destColumnId,
					'position' => $position,
					'revision' => (int)$card->getRevision(),
				]);
				if ($wipExceeded) {
					$this->activity->record($board, (int)$card->getId(), $actorUid, 'wip_limit_breached', [
						'columnId' => $destColumnId,
						'limit' => (int)$dest->getWipLimit(),
						'count' => count($destCards),
					]);
				}
				/* S8 (FM-DP-03): completing a recurring card mints the next
				   occurrence in the column it came from. Runs in this
				   transaction: a failed recurrence rolls the move back (loud,
				   never a silent drop). Entering done only - a move between
				   two done columns is not a new completion. */
				if ($oldColumn !== null && $card->getRecurrence() !== null
					&& $this->isDoneColumn($dest) && !$this->isDoneColumn($oldColumn)) {
					$this->createNextOccurrence($card, $board, $oldColumn, $actorUid);
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollback();
				throw $e;
			}
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}

		$this->notifications->watcherEvent($board, $card, $actorUid, 'card_moved', $this->watchers->watcherUids($card));
		return ['card' => $card, 'wipExceeded' => $wipExceeded, 'columnId' => $destColumnId];
	}

	public function archive(Card $card, Board $board, string $actorUid, ?int $expectedRevision): Card
	{
		$lockKey = 'plancheck/board/' . (int)$board->getId();
		\OCA\PlanCheck\Support\ExclusiveLock::acquireLock($this->locking, $lockKey);
		try {
			$this->db->beginTransaction();
			try {
				$fresh = $this->cardMapper->findActive((int)$card->getId());
				if ($fresh === null) {
					throw new NotFoundException();
				}
				$this->assertRevision($fresh, $expectedRevision);
				$fresh->setDeletedAt($this->now());
				$fresh->setRevision((int)$fresh->getRevision() + 1);
				$fresh->setUpdatedAt($this->now());
				$fresh = $this->cardMapper->update($fresh);
				$this->activity->record($board, (int)$fresh->getId(), $actorUid, 'card_archived', []);
				/* S8 (FM-DP-04): an archived card's dependency edges go with it. */
				$this->depMapper->deleteByCard((int)$fresh->getId());
				/* S8 (FM-DP-03): an archived recurring card also mints its next
				   occurrence, in the column it was archived from. */
				if ($fresh->getRecurrence() !== null) {
					try {
						$column = $this->columns->columnOr404((int)$fresh->getColumnId(), (int)$board->getId());
					} catch (\Throwable) {
						$column = null;
					}
					if ($column !== null) {
						$this->createNextOccurrence($fresh, $board, $column, $actorUid);
					}
				}
				$this->db->commit();
				return $fresh;
			} catch (\Throwable $e) {
				$this->db->rollback();
				throw $e;
			}
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	public function restore(int $cardId, string $actorUid): Card
	{
		try {
			$card = $this->cardMapper->find($cardId);
		} catch (\Throwable) {
			throw new NotFoundException();
		}
		if (!$card instanceof Card) {
			throw new NotFoundException();
		}
		$card->setDeletedAt(null);
		$card->setRevision((int)$card->getRevision() + 1);
		$card->setUpdatedAt($this->now());
		$card = $this->cardMapper->update($card);
		return $card;
	}

	/** @param list<string> $uids */
	public function setAssignees(Card $card, Board $board, string $actorUid, array $uids, PermissionService $permissions, bool $notify = true, ?int $expectedRevision = null): Card
	{
		$uids = array_values(array_unique(array_filter(array_map(static fn ($u) => is_string($u) ? trim($u) : '', $uids), static fn ($u) => $u !== '')));
		foreach ($uids as $uid) {
			// Both legs (api-security-patterns §2): exists …
			if ($this->userManager->get($uid) === null) {
				throw new ValidationException(['assignees' => 'user_not_found']);
			}
			// … and the assignee must be able to see this board, else the
			// assignment is a dead letter that leaks nothing but confuses.
			if ($permissions->effectiveRole($uid, $board) === null) {
				throw new ValidationException(['assignees' => 'user_no_board_access']);
			}
		}
		// Serialized under the board lock with a fresh re-read: the write
		// bumps revision so concurrent PATCH/move writers holding the old
		// revision conflict (409) instead of silently overwriting, and a
		// caller-supplied expectedRevision is CAS-checked when present.
		$lockKey = 'plancheck/board/' . (int)$board->getId();
		\OCA\PlanCheck\Support\ExclusiveLock::acquireLock($this->locking, $lockKey);
		$added = [];
		try {
			$this->db->beginTransaction();
			try {
				$fresh = $this->cardMapper->findActive((int)$card->getId());
				if ($fresh === null) {
					throw new NotFoundException();
				}
				if ($expectedRevision !== null) {
					$this->assertRevision($fresh, $expectedRevision);
				}
				$previous = array_map(static fn (CardAssignee $a): string => (string)$a->getUid(), $this->assigneeMapper->findByCard((int)$card->getId()));
				$this->assigneeMapper->deleteByCard((int)$card->getId());
				foreach ($uids as $uid) {
					$row = new CardAssignee();
					$row->setCardId((int)$card->getId());
					$row->setUid($uid);
					$this->assigneeMapper->insert($row);
				}
				$fresh->setRevision((int)$fresh->getRevision() + 1);
				$fresh->setUpdatedAt($this->now());
				$card = $this->cardMapper->update($fresh);
				$added = array_values(array_diff($uids, $previous));
				$this->activity->record($board, (int)$card->getId(), $actorUid, 'card_assignees_changed', [
					'added' => $added,
					'removed' => array_values(array_diff($previous, $uids)),
				]);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollback();
				throw $e;
			}
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
		foreach ($added as $newUid) {
			if ($notify) { $this->notifications->cardAssigned($board, $card, $actorUid, $newUid); }
			$this->watchers->autoWatch($card, $newUid);
		}
		return $card;
	}

	/** @param list<int> $labelIds */
	public function setLabels(Card $card, Board $board, string $actorUid, array $labelIds, ?int $expectedRevision = null): Card
	{
		// Same serialization as setAssignees(): board lock + fresh re-read
		// + revision bump; expectedRevision CAS-checked when supplied.
		$lockKey = 'plancheck/board/' . (int)$board->getId();
		\OCA\PlanCheck\Support\ExclusiveLock::acquireLock($this->locking, $lockKey);
		try {
			$this->db->beginTransaction();
			try {
				$fresh = $this->cardMapper->findActive((int)$card->getId());
				if ($fresh === null) {
					throw new NotFoundException();
				}
				if ($expectedRevision !== null) {
					$this->assertRevision($fresh, $expectedRevision);
				}
				$this->cardLabelMapper->deleteByCard((int)$card->getId());
				foreach (array_unique($labelIds) as $labelId) {
					$link = new \OCA\PlanCheck\Db\CardLabel();
					$link->setCardId((int)$card->getId());
					$link->setLabelId((int)$labelId);
					$this->cardLabelMapper->insert($link);
				}
				$fresh->setRevision((int)$fresh->getRevision() + 1);
				$fresh->setUpdatedAt($this->now());
				$card = $this->cardMapper->update($fresh);
				$this->activity->record($board, (int)$card->getId(), $actorUid, 'card_labels_changed', ['labelIds' => array_values(array_map('intval', $labelIds))]);
				$this->db->commit();
				return $card;
			} catch (\Throwable $e) {
				$this->db->rollback();
				throw $e;
			}
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	public function addCheckItem(Card $card, Board $board, string $actorUid, string $title, bool $done = false): CheckItem
	{
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 500) {
			throw new ValidationException(['title' => 'checkitem_title_invalid']);
		}
		// Board lock + transaction: max-position read and insert must be
		// atomic, else concurrent adds pick the same position (kb26 probe:
		// 12 parallel adds produced duplicate checkitem positions).
		$lockKey = 'plancheck/board/' . (int)$board->getId();
		\OCA\PlanCheck\Support\ExclusiveLock::acquireLock($this->locking, $lockKey);
		try {
			$this->db->beginTransaction();
			try {
				$items = $this->checkItemMapper->findByCard((int)$card->getId());
				$max = 0;
				foreach ($items as $i) {
					$max = max($max, (int)$i->getPosition());
				}
				$item = new CheckItem();
				$item->setCardId((int)$card->getId());
				$item->setTitle($title);
				$item->setIsDone($done ? 1 : 0);
				$item->setPosition(PositionCalculator::endPosition($max));
				$item = $this->checkItemMapper->insert($item);
				$this->activity->record($board, (int)$card->getId(), $actorUid, 'checkitem_added', ['checkItemId' => (int)$item->getId()]);
				$this->db->commit();
				return $item;
			} catch (\Throwable $e) {
				$this->db->rollback();
				throw $e;
			}
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	public function setCheckItemDone(int $checkItemId, Card $card, Board $board, string $actorUid, bool $done, ?int $expectedRevision = null): CheckItem
	{
		// Optional CAS (D-LANE-4 follow-up): callers that hold a card
		// snapshot (the board JS sends expectedRevision) get a 409 when the
		// card moved under them. Callers that pass no token keep LWW —
		// mandatory CAS would break the Deck importer path.
		if ($expectedRevision !== null) {
			$this->assertRevision($card, $expectedRevision);
		}
		try {
			$item = $this->checkItemMapper->find($checkItemId);
		} catch (\Throwable) {
			throw new NotFoundException();
		}
		if (!$item instanceof CheckItem || (int)$item->getCardId() !== (int)$card->getId()) {
			throw new NotFoundException();
		}
		$item->setIsDone($done ? 1 : 0);
		$item = $this->checkItemMapper->update($item);
		$this->activity->record($board, (int)$card->getId(), $actorUid, $done ? 'checkitem_done' : 'checkitem_reopened', ['checkItemId' => $checkItemId]);
		return $item;
	}

	public function deleteCheckItem(int $checkItemId, Card $card, Board $board, string $actorUid): void
	{
		try {
			$item = $this->checkItemMapper->find($checkItemId);
		} catch (\Throwable) {
			return;
		}
		if ($item instanceof CheckItem && (int)$item->getCardId() === (int)$card->getId()) {
			$this->checkItemMapper->delete($item);
			$this->activity->record($board, (int)$card->getId(), $actorUid, 'checkitem_deleted', ['checkItemId' => $checkItemId]);
		}
	}

	/** Fail-closed CAS: missing or stale token ⇒ 409, never merge semantics. */
	public function assertRevision(Card $card, ?int $expectedRevision): void
	{
		if ($expectedRevision === null || $expectedRevision !== (int)$card->getRevision()) {
			$board = null;
			try {
				$board = \OCP\Server::get(\OCA\PlanCheck\Db\BoardMapper::class)->find((int)$card->getBoardId());
			} catch (\Throwable) {
			}
			throw new RevisionConflictException($this->serialize($card, $board instanceof Board ? $board : null));
		}
	}

	/**
	 * Read-side serialization with derived badges (never stored counters —
	 * §7 badge rule). Booked minutes come from local booking records.
	 *
	 * @return array<string,mixed>
	 */
	public function serialize(Card $card, ?Board $board = null): array
	{
		return $this->serializeMany([$card], $board)[0];
	}

	/**
	 * Batched read-side serialization (spec §9 anti-Deck rule: zero
	 * per-card queries for badges). One grouped query per aggregate
	 * (checklist counts, assignees, labels, booked minutes) plus one
	 * columns read for the done-flag, regardless of card count.
	 *
	 * @param list<Card> $cards
	 * @return list<array<string,mixed>> same order as input
	 */
	public function serializeMany(array $cards, ?Board $board = null): array
	{
		if ($cards === []) {
			return [];
		}
		$ids = array_map(static fn (Card $c): int => (int)$c->getId(), $cards);
		$checks = $this->checkItemMapper->countsByCardIds($ids);
		$assignees = [];
		foreach ($this->assigneeMapper->findByCardIds($ids) as $a) {
			$assignees[(int)$a->getCardId()][] = (string)$a->getUid();
		}
		/* Principle 26: person fields render display names, never raw uids
		   (LDAP/OIDC uids are unreadable). Resolve once for the whole page. */
		$assigneeNameMap = [];
		foreach ($assignees as $uids) {
			foreach ($uids as $u) {
				if (isset($assigneeNameMap[$u])) continue;
				$user = $this->userManager->get($u);
				$assigneeNameMap[$u] = $user !== null ? ((string)$user->getDisplayName() ?: $u) : $u;
			}
		}
		$labelIds = [];
		foreach ($this->cardLabelMapper->findByCardIds($ids) as $l) {
			$labelIds[(int)$l->getCardId()][] = (int)$l->getLabelId();
		}
		$booked = $this->bookingMapper->sumsByCardIds($ids);
		/* S8 (FM-DP-04): dependency counts are batched (one grouped query per
		   direction), never per card. */
		$depCounts = $this->depMapper->countsByCardIds($ids);
		$attachmentCounts = $this->attachmentMapper->countsByCardIds($ids);
		$commentCounts = $this->commentMapper->countsByCardIds($ids);
		$doneMap = [];
		if ($board !== null) {
			try {
				foreach ($this->columns->forBoard((int)$board->getId()) as $col) {
					$doneMap[(int)$col->getId()] = (int)$col->getIsDone() === 1;
				}
			} catch (\Throwable) {
				$doneMap = [];
			}
		}
		$out = [];
		foreach ($cards as $card) {
			$cardId = (int)$card->getId();
			$chk = $checks[$cardId] ?? ['done' => 0, 'total' => 0];
			$out[] = [
				'id' => $cardId,
				'boardId' => (int)$card->getBoardId(),
				'columnId' => (int)$card->getColumnId(),
				'title' => (string)$card->getTitle(),
				'descriptionMd' => $card->getDescriptionMd(),
				'position' => (int)$card->getPosition(),
				'startAt' => $card->getStartAt(),
				'dueAt' => $card->getDueAt(),
				'estMinutes' => $card->getEstMinutes(),
				'colorKey' => $card->getColorKey(),
				'revision' => (int)$card->getRevision(),
				'cardDone' => $board !== null && ($doneMap[(int)$card->getColumnId()] ?? false),
				'checklist' => ['done' => (int)$chk['done'], 'total' => (int)$chk['total']],
				'assignees' => $assignees[$cardId] ?? [],
				'assigneeNames' => array_combine(
					$assignees[$cardId] ?? [],
					array_map(static fn (string $u): string => $assigneeNameMap[$u] ?? $u, $assignees[$cardId] ?? [])
				) ?: new \stdClass(),
				'labelIds' => $labelIds[$cardId] ?? [],
				'bookedMinutes' => (int)($booked[$cardId] ?? 0),
				'attachmentCount' => (int)($attachmentCounts[$cardId] ?? 0),
				'blocked' => (int)$card->getBlocked() === 1,
				'blockedReason' => $card->getBlockedReason(),
				'blockedAt' => $card->getBlockedAt(),
				'recurrence' => $card->getRecurrence(),
				'blockedByCount' => (int)($depCounts[$cardId]['blockedBy'] ?? 0),
				'blocksCount' => (int)($depCounts[$cardId]['blocks'] ?? 0),
				'commentCount' => (int)($commentCounts[$cardId] ?? 0),
				'createdBy' => (string)$card->getCreatedBy(),
				'createdAt' => $card->getCreatedAt(),
				'updatedAt' => $card->getUpdatedAt(),
			];
		}
		return $out;
	}

	/** The done rule the board renders: the explicit flag or the legacy title rule. */
	private function isDoneColumn(?ColumnEntity $column): bool
	{
		if ($column === null) {
			return false;
		}
		if ((int)$column->getIsDone() === 1) {
			return true;
		}
		return preg_match('/done|finished|complete|completed|erledigt|fertig|abgeschlossen/i', (string)$column->getTitle()) === 1;
	}

	/**
	 * S8 (FM-DP-03): mint the next occurrence of a recurring card. Runs inside
	 * the triggering mutation's transaction and board lock. The unique index
	 * (recurrence_source_id, recurrence_index) is the idempotency authority: a
	 * retried completion finds the already-created occurrence and returns it
	 * instead of minting a duplicate. UNTIL (inclusive) stops the series.
	 */
	private function createNextOccurrence(Card $card, Board $board, ColumnEntity $column, string $actorUid): ?Card
	{
		try {
			$parsed = Recurrence::parse($card->getRecurrence());
		} catch (\InvalidArgumentException) {
			return null; // stored rule outside the subset: never block the move
		}
		if ($parsed === null) {
			return null;
		}
		$rootId = (int)($card->getRecurrenceSourceId() ?? $card->getId());
		$index = (int)$card->getRecurrenceIndex() + 1;
		$existing = $this->cardMapper->findNextOccurrence($rootId, $index);
		if ($existing !== null) {
			$card->setRecurrenceIndex($index);
			$this->cardMapper->update($card);
			return $existing;
		}
		$now = $this->now();
		$nextDue = Recurrence::nextDue($parsed, $card->getDueAt(), $now);
		if ($nextDue === null) {
			return null;
		}
		$next = new Card();
		$next->setBoardId((int)$board->getId());
		$next->setColumnId((int)$column->getId());
		$next->setTitle((string)$card->getTitle());
		$next->setDescriptionMd($card->getDescriptionMd());
		$next->setPosition($this->endPositionForColumn((int)$column->getId()));
		$next->setStartAt(Recurrence::shiftStart($card->getStartAt(), $card->getDueAt(), $nextDue, $parsed));
		$next->setDueAt($nextDue);
		$next->setEstMinutes($card->getEstMinutes());
		$next->setColorKey($card->getColorKey());
		$next->setBlocked((int)$card->getBlocked());
		$next->setBlockedReason($card->getBlockedReason());
		$next->setBlockedAt($card->getBlockedAt());
		$next->setRecurrence((string)$card->getRecurrence());
		$next->setRecurrenceSourceId($rootId);
		$next->setRecurrenceIndex($index);
		$next->setRevision(1);
		$next->setCreatedBy($actorUid);
		$next->setCreatedAt($now);
		$next->setUpdatedAt($now);
		$next = $this->cardMapper->insert($next);
		foreach ($this->assigneeMapper->findByCard((int)$card->getId()) as $assignee) {
			$row = new \OCA\PlanCheck\Db\CardAssignee();
			$row->setCardId((int)$next->getId());
			$row->setUid((string)$assignee->getUid());
			$this->assigneeMapper->insert($row);
		}
		foreach ($this->cardLabelMapper->findByCard((int)$card->getId()) as $label) {
			$row = new \OCA\PlanCheck\Db\CardLabel();
			$row->setCardId((int)$next->getId());
			$row->setLabelId((int)$label->getLabelId());
			$this->cardLabelMapper->insert($row);
		}
		foreach ($this->checkItemMapper->findByCard((int)$card->getId()) as $item) {
			$row = new CheckItem();
			$row->setCardId((int)$next->getId());
			$row->setTitle((string)$item->getTitle());
			$row->setIsDone(0);
			$row->setPosition((int)$item->getPosition());
			$this->checkItemMapper->insert($row);
		}
		$this->activity->record($board, (int)$card->getId(), $actorUid, 'card_recurred', [
			'createdCardId' => (int)$next->getId(),
			'index' => $index,
		]);
		$card->setRecurrenceIndex($index);
		$this->cardMapper->update($card);
		return $next;
	}

	/** @param list<Card> $siblings current dest-column cards (moved card excluded), position-sorted */
	private function resolveInsertIndex(array $siblings, ?int $afterCardId, ?int $beforeCardId, ?int $explicitPosition, Card $moving): int
	{
		$indexById = [];
		foreach ($siblings as $i => $c) {
			$indexById[(int)$c->getId()] = $i;
		}
		if ($afterCardId !== null) {
			if (!isset($indexById[$afterCardId])) {
				throw new ValidationException(['after_card_id' => 'card_not_in_column']);
			}
			return $indexById[$afterCardId] + 1;
		}
		if ($beforeCardId !== null) {
			if (!isset($indexById[$beforeCardId])) {
				throw new ValidationException(['before_card_id' => 'card_not_in_column']);
			}
			return $indexById[$beforeCardId];
		}
		if ($explicitPosition !== null) {
			// Explicit integer position is a position VALUE, not an index:
			// find the first sibling at or after it.
			foreach ($siblings as $i => $c) {
				if ((int)$c->getPosition() >= $explicitPosition) {
					return $i;
				}
			}
			return count($siblings);
		}
		// No placement hint: keep relative order in the source column when
		// moving within it, else append at the end of the destination.
		return count($siblings);
	}

	/** @param list<Card> $siblings */
	private function positionAtIndex(array $siblings, int $index, bool $unused): int
	{
		if ($siblings === []) {
			return PositionCalculator::STEP;
		}
		if ($index <= 0) {
			$first = (int)$siblings[0]->getPosition();
			$between = PositionCalculator::between(0, $first);
			if ($between === null || PositionCalculator::needsRebalance(0, $first)) {
				return $this->rebalanceWithInsert($siblings, 0);
			}
			return $between;
		}
		if ($index >= count($siblings)) {
			$last = (int)$siblings[count($siblings) - 1]->getPosition();
			return PositionCalculator::endPosition($last);
		}
		$before = (int)$siblings[$index - 1]->getPosition();
		$after = (int)$siblings[$index]->getPosition();
		$between = PositionCalculator::between($before, $after);
		if ($between === null || PositionCalculator::needsRebalance($before, $after)) {
			return $this->rebalanceWithInsert($siblings, $index);
		}
		return $between;
	}

	/**
	 * Rewrite the whole column at STEP multiples with the moving card at
	 * $index, in the current transaction (spec §11.4 — never a cron race).
	 * Returns the moving card's new position; caller persists the card.
	 *
	 * @param list<Card> $siblings
	 */
	private function rebalanceWithInsert(array $siblings, int $index): int
	{
		// The moving card itself is persisted by move() after this returns;
		// here we only renumber siblings, leaving a STEP gap at $index.
		$position = 0;
		$result = PositionCalculator::STEP;
		foreach ($siblings as $i => $sibling) {
			$position += PositionCalculator::STEP;
			if ($i === $index) {
				$result = $position;
				$position += PositionCalculator::STEP;
			}
			$sibling->setPosition($position);
			$this->cardMapper->update($sibling);
		}
		if ($index >= count($siblings)) {
			$result = $position + PositionCalculator::STEP;
		}
		return $result;
	}

	private function endPositionForColumn(int $columnId): int
	{
		$max = 0;
		foreach ($this->cardMapper->findByColumn($columnId) as $c) {
			$max = max($max, (int)$c->getPosition());
		}
		return PositionCalculator::endPosition($max);
	}

	private function assertDates(?string $startAt, ?string $dueAt): void
	{
		if ($startAt !== null && $dueAt !== null && $startAt > $dueAt) {
			throw new ValidationException(['due_at' => 'due_before_start']);
		}
	}

	private function nullableDateTime(mixed $value, string $field): ?string
	{
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_string($value) || \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value) === false
			&& \DateTimeImmutable::createFromFormat('Y-m-d', $value) === false) {
			throw new ValidationException([$field => 'datetime_invalid']);
		}
		return strlen($value) === 10 ? $value . ' 00:00:00' : $value;
	}

	private function now(): string
	{
		return $this->timeFactory->getDateTime()->format('Y-m-d H:i:s');
	}
}
