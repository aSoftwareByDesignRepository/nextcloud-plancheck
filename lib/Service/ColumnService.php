<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\ColumnEntity;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\PositionCalculator;
use OCP\IDBConnection;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;

/** Columns: ordered lanes with WIP limit + done-flag (FM-03). */
class ColumnService
{
	public const MAX_COLUMNS = 50;

	public function __construct(
		private readonly ColumnEntityMapper $columnMapper,
		private readonly CardMapper $cardMapper,
		private readonly ActivityService $activity,
		private readonly ITimeFactory $timeFactory,
		private readonly ILockingProvider $locking,
		private readonly IDBConnection $db,
	) {
	}

	public function columnOr404(int $columnId, int $boardId): ColumnEntity
	{
		try {
			$column = $this->columnMapper->find($columnId);
		} catch (\Throwable) {
			throw new NotFoundException();
		}
		if (!$column instanceof ColumnEntity
			|| (int)$column->getBoardId() !== $boardId
			|| $column->getDeletedAt() !== null) {
			throw new NotFoundException();
		}
		return $column;
	}

	/** @return list<ColumnEntity> */
	public function forBoard(int $boardId): array
	{
		return $this->columnMapper->findByBoard($boardId);
	}

	public function create(Board $board, string $actorUid, string $title, ?int $wipLimit, bool $isDone): ColumnEntity
	{
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 190) {
			throw new ValidationException(['title' => 'title_invalid']);
		}
		if ($wipLimit !== null && $wipLimit < 1) {
			throw new ValidationException(['wip_limit' => 'wip_invalid']);
		}
		$existing = $this->columnMapper->findByBoard((int)$board->getId());
		if (count($existing) >= self::MAX_COLUMNS) {
			throw new ValidationException(['title' => 'column_limit_reached']);
		}
		$max = 0;
		foreach ($existing as $c) {
			$max = max($max, (int)$c->getPosition());
		}
		$column = new ColumnEntity();
		$column->setBoardId((int)$board->getId());
		$column->setTitle($title);
		$column->setPosition(PositionCalculator::endPosition($max));
		$column->setWipLimit($wipLimit);
		$column->setIsDone($isDone ? 1 : 0);
		$column = $this->columnMapper->insert($column);
		$this->activity->record($board, null, $actorUid, 'column_created', ['columnId' => (int)$column->getId(), 'title' => $title]);
		return $column;
	}

	public function update(ColumnEntity $column, Board $board, string $actorUid, ?string $title, ?int $wipLimit, ?bool $isDone, bool $wipProvided): ColumnEntity
	{
		if ($title !== null) {
			$title = trim($title);
			if ($title === '' || mb_strlen($title) > 190) {
				throw new ValidationException(['title' => 'title_invalid']);
			}
			$column->setTitle($title);
		}
		if ($wipProvided) {
			if ($wipLimit !== null && $wipLimit < 1) {
				throw new ValidationException(['wip_limit' => 'wip_invalid']);
			}
			$column->setWipLimit($wipLimit);
		}
		if ($isDone !== null) {
			$column->setIsDone($isDone ? 1 : 0);
		}
		$column = $this->columnMapper->update($column);
		$this->activity->record($board, null, $actorUid, 'column_updated', ['columnId' => (int)$column->getId()]);
		return $column;
	}

	/** @param list<int> $orderedColumnIds */
	public function reorder(Board $board, string $actorUid, array $orderedColumnIds): void
	{
		$columns = $this->columnMapper->findByBoard((int)$board->getId());
		$byId = [];
		foreach ($columns as $c) {
			$byId[(int)$c->getId()] = $c;
		}
		foreach ($orderedColumnIds as $cid) {
			if (!isset($byId[$cid])) {
				throw new ValidationException(['column_ids' => 'column_not_on_board']);
			}
		}
		$lockKey = 'plancheck/board/' . (int)$board->getId();
		\OCA\PlanCheck\Support\ExclusiveLock::acquireLock($this->locking, $lockKey);
		try {
			$this->db->beginTransaction();
			try {
				$position = PositionCalculator::STEP;
				foreach ($orderedColumnIds as $cid) {
					$byId[$cid]->setPosition($position);
					$this->columnMapper->update($byId[$cid]);
					$position += PositionCalculator::STEP;
				}
				$this->activity->record($board, null, $actorUid, 'column_reordered', ['columnIds' => $orderedColumnIds]);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollback();
				throw $e;
			}
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Delete a column (EC-08): with cards present a destination column is
	 * REQUIRED — cards move there, never orphaned silently.
	 */
	public function delete(ColumnEntity $column, Board $board, string $actorUid, ?int $destinationColumnId): void
	{
		$cards = $this->cardMapper->findByColumn((int)$column->getId());
		$destination = null;
		if ($cards !== []) {
			if ($destinationColumnId === null || $destinationColumnId === (int)$column->getId()) {
				throw new ValidationException(['destination_column_id' => 'destination_required']);
			}
			$destination = $this->columnOr404($destinationColumnId, (int)$board->getId());
		}
		$now = $this->timeFactory->getDateTime()->format('Y-m-d H:i:s');
		$this->db->beginTransaction();
		try {
			if ($destination !== null) {
				$destCards = $this->cardMapper->findByColumn((int)$destination->getId());
				$max = 0;
				foreach ($destCards as $c) {
					$max = max($max, (int)$c->getPosition());
				}
				foreach ($cards as $card) {
					$max += PositionCalculator::STEP;
					$card->setColumnId((int)$destination->getId());
					$card->setPosition($max);
					$card->setRevision((int)$card->getRevision() + 1);
					$card->setUpdatedAt($now);
					$this->cardMapper->update($card);
				}
			}
			$column->setDeletedAt($now);
			$this->columnMapper->update($column);
			$this->activity->record($board, null, $actorUid, 'column_deleted', [
				'columnId' => (int)$column->getId(),
				'movedCardsTo' => $destination === null ? null : (int)$destination->getId(),
				'movedCardCount' => count($cards),
			]);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
	}

	/** @param list<\OCA\PlanCheck\Db\Card> $cards */
	public function wipState(ColumnEntity $column, array $cards): array
	{
		$limit = $column->getWipLimit();
		$count = count($cards);
		return [
			'limit' => $limit,
			'count' => $count,
			'breached' => $limit !== null && $count > (int)$limit,
		];
	}

	/** @return array<string,mixed> */
	public function serialize(ColumnEntity $column, array $wip): array
	{
		return [
			'id' => (int)$column->getId(),
			'boardId' => (int)$column->getBoardId(),
			'title' => (string)$column->getTitle(),
			'position' => (int)$column->getPosition(),
			'wipLimit' => $column->getWipLimit(),
			'wipCount' => $wip['count'],
			'wipBreached' => $wip['breached'],
			'isDone' => (int)$column->getIsDone() === 1,
		];
	}
}
