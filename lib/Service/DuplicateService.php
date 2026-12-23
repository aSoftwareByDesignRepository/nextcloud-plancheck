<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\BoardMapper;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\CardAssignee;
use OCA\PlanCheck\Db\CardAssigneeMapper;
use OCA\PlanCheck\Db\CardLabel;
use OCA\PlanCheck\Db\CardLabelMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\CheckItem;
use OCA\PlanCheck\Db\CheckItemMapper;
use OCA\PlanCheck\Db\ColumnEntity;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\Label;
use OCA\PlanCheck\Db\LabelMapper;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\DbError;
use OCA\PlanCheck\Support\PositionCalculator;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * S7 (FM-PV-05): duplicate a card or a board.
 *
 * A duplicate is a new work item: it copies the work data (description,
 * dates, estimate, labels, assignees, checkitems, blocked state) and never
 * the conversation or access state (comments, attachments, links, time,
 * activity, shares, tokens, watchers, saved views). Both operations run in
 * one transaction, so a failure leaves nothing half-copied.
 */
class DuplicateService
{
	public const MAX_BOARD_COLUMNS = 50;
	public const MAX_BOARD_CARDS = 5000;

	public function __construct(
		private readonly CardMapper $cards,
		private readonly ColumnEntityMapper $columns,
		private readonly CardLabelMapper $cardLabels,
		private readonly CardAssigneeMapper $assignees,
		private readonly CheckItemMapper $checkitems,
		private readonly LabelMapper $labels,
		private readonly BoardMapper $boards,
		private readonly ActivityService $activity,
		private readonly CardService $cardService,
		private readonly IDBConnection $db,
		private readonly ITimeFactory $time,
	) {
	}

	/** @return array<string,mixed> the serialized copy */
	public function duplicateCard(Card $source, Board $board, string $uid): array
	{
		$now = $this->now();
		$this->db->beginTransaction();
		try {
			$columnId = (int)$source->getColumnId();
			$siblings = $this->cards->findByColumn($columnId);
			$max = 0;
			foreach ($siblings as $c) {
				$max = max($max, (int)$c->getPosition());
			}
			$copy = new Card();
			$copy->setBoardId((int)$board->getId());
			$copy->setColumnId($columnId);
			$copy->setTitle(mb_substr('Copy of ' . (string)$source->getTitle(), 0, 500));
			$copy->setDescriptionMd($source->getDescriptionMd());
			$copy->setPosition(PositionCalculator::endPosition($max));
			$copy->setStartAt($source->getStartAt());
			$copy->setDueAt($source->getDueAt());
			$copy->setEstMinutes($source->getEstMinutes());
			$copy->setColorKey($source->getColorKey());
			$copy->setBlocked((int)$source->getBlocked());
			$copy->setBlockedReason($source->getBlockedReason());
			$copy->setBlockedAt($source->getBlockedAt());
			$copy->setRevision(1);
			$copy->setCreatedBy($uid);
			$copy->setCreatedAt($now);
			$copy->setUpdatedAt($now);
			$copy = $this->cards->insert($copy);
			$this->placeAfter($siblings, $source, $copy);
			foreach ($this->assignees->findByCard((int)$source->getId()) as $a) {
				$row = new CardAssignee();
				$row->setCardId((int)$copy->getId());
				$row->setUid((string)$a->getUid());
				$this->assignees->insert($row);
			}
			foreach ($this->cardLabels->findByCard((int)$source->getId()) as $l) {
				$row = new CardLabel();
				$row->setCardId((int)$copy->getId());
				$row->setLabelId((int)$l->getLabelId());
				$this->cardLabels->insert($row);
			}
			// Checkitems are copied unchecked: a duplicate is fresh work.
			foreach ($this->checkitems->findByCard((int)$source->getId()) as $item) {
				$row = new CheckItem();
				$row->setCardId((int)$copy->getId());
				$row->setTitle((string)$item->getTitle());
				$row->setIsDone(0);
				$row->setPosition((int)$item->getPosition());
				$this->checkitems->insert($row);
			}
			$this->activity->record($board, (int)$copy->getId(), $uid, 'card_duplicated', [
				'sourceCardId' => (int)$source->getId(), 'duplicatedCardId' => (int)$copy->getId(),
			]);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollback();
			if (DbError::isUniqueConstraint($e)) {
				// A concurrent copy hit the same unique row: the whole
				// transaction rolled back, so report a retryable conflict.
				throw new ValidationException(['duplicate' => 'duplicate_conflict']);
			}
			throw $e;
		}
		return $this->cardService->serialize($copy, $board);
	}

	/** @param list<Card> $siblings position-ordered, source included */
	private function placeAfter(array $siblings, Card $source, Card $copy): void
	{
		try {
			$index = -1;
			foreach ($siblings as $i => $c) {
				if ((int)$c->getId() === (int)$source->getId()) {
					$index = $i;
				}
			}
			$next = $index >= 0 ? ($siblings[$index + 1] ?? null) : null;
			$between = $next !== null ? PositionCalculator::between((int)$source->getPosition(), (int)$next->getPosition()) : null;
			if ($between !== null) {
				$copy->setPosition($between);
				$this->cards->update($copy);
				return;
			}
			$ids = [];
			foreach ($siblings as $c) {
				$ids[] = (int)$c->getId();
			}
			if ($index < 0) {
				$ids[] = (int)$copy->getId();
			} else {
				array_splice($ids, $index + 1, 0, [(int)$copy->getId()]);
			}
			$map = PositionCalculator::rebalanced($ids);
			foreach ($siblings as $c) {
				$new = $map[(int)$c->getId()] ?? null;
				if ($new !== null && $new !== (int)$c->getPosition()) {
					$c->setPosition($new);
					$this->cards->update($c);
				}
			}
			$copy->setPosition($map[(int)$copy->getId()]);
			$this->cards->update($copy);
		} catch (\Throwable $e) {
			if (DbError::isUniqueConstraint($e)) {
				throw new ValidationException(['duplicate' => 'duplicate_conflict']);
			}
			throw $e;
		}
	}

	/** @return Board the new board (no shares, tokens, activity or views) */
	public function duplicateBoard(Board $source, string $uid): Board
	{
		$columns = $this->columns->findByBoard((int)$source->getId());
		$cardsByColumn = [];
		$cardCount = 0;
		foreach ($columns as $column) {
			$cardsByColumn[(int)$column->getId()] = $this->cards->findByColumn((int)$column->getId());
			$cardCount += count($cardsByColumn[(int)$column->getId()]);
		}
		if (count($columns) > self::MAX_BOARD_COLUMNS || $cardCount > self::MAX_BOARD_CARDS) {
			throw new ValidationException(['board' => 'board_too_large']);
		}
		$now = $this->now();
		$this->db->beginTransaction();
		try {
			$board = new Board();
			$board->setOwnerUid($uid);
			$board->setTitle(mb_substr('Copy of ' . (string)$source->getTitle(), 0, 190));
			$board->setColorKey($source->getColorKey());
			$board->setFlags(0);
			$board->setCreatedAt($now);
			$board->setUpdatedAt($now);
			$board = $this->boards->insert($board);

			$labelMap = [];
			foreach ($this->labels->findByBoard((int)$source->getId()) as $label) {
				$row = new Label();
				$row->setBoardId((int)$board->getId());
				$row->setTitle((string)$label->getTitle());
				$row->setColorKey((string)$label->getColorKey());
				$row = $this->labels->insert($row);
				$labelMap[(int)$label->getId()] = (int)$row->getId();
			}

			foreach ($columns as $sourceColumn) {
				$column = new ColumnEntity();
				$column->setBoardId((int)$board->getId());
				$column->setTitle((string)$sourceColumn->getTitle());
				$column->setPosition((int)$sourceColumn->getPosition());
				$column->setWipLimit($sourceColumn->getWipLimit());
				$column->setIsDone((int)$sourceColumn->getIsDone());
				$column = $this->columns->insert($column);
				foreach ($cardsByColumn[(int)$sourceColumn->getId()] as $sourceCard) {
					$this->copyCardInto($board, $column, $sourceCard, $labelMap, $uid, $now);
				}
			}
			$this->activity->record($board, null, $uid, 'board_duplicated', [
				'sourceBoardId' => (int)$source->getId(), 'duplicatedBoardId' => (int)$board->getId(),
			]);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollback();
			if (DbError::isUniqueConstraint($e)) {
				// A concurrent copy hit the same unique row: the whole
				// transaction rolled back, so report a retryable conflict.
				throw new ValidationException(['duplicate' => 'duplicate_conflict']);
			}
			throw $e;
		}
		return $board;
	}

	/** @param array<int,int> $labelMap */
	private function copyCardInto(Board $board, ColumnEntity $column, Card $source, array $labelMap, string $uid, string $now): void
	{
		try {
			$copy = new Card();
			$copy->setBoardId((int)$board->getId());
			$copy->setColumnId((int)$column->getId());
			$copy->setTitle((string)$source->getTitle());
			$copy->setDescriptionMd($source->getDescriptionMd());
			$copy->setPosition((int)$source->getPosition());
			$copy->setStartAt($source->getStartAt());
			$copy->setDueAt($source->getDueAt());
			$copy->setEstMinutes($source->getEstMinutes());
			$copy->setColorKey($source->getColorKey());
			$copy->setBlocked((int)$source->getBlocked());
			$copy->setBlockedReason($source->getBlockedReason());
			$copy->setBlockedAt($source->getBlockedAt());
			$copy->setRevision(1);
			$copy->setCreatedBy($uid);
			$copy->setCreatedAt($now);
			$copy->setUpdatedAt($now);
			$copy = $this->cards->insert($copy);
			foreach ($this->assignees->findByCard((int)$source->getId()) as $a) {
				$row = new CardAssignee();
				$row->setCardId((int)$copy->getId());
				$row->setUid((string)$a->getUid());
				$this->assignees->insert($row);
			}
			foreach ($this->cardLabels->findByCard((int)$source->getId()) as $l) {
				$newLabelId = $labelMap[(int)$l->getLabelId()] ?? null;
				if ($newLabelId === null) {
					continue;
				}
				$row = new CardLabel();
				$row->setCardId((int)$copy->getId());
				$row->setLabelId($newLabelId);
				$this->cardLabels->insert($row);
			}
			foreach ($this->checkitems->findByCard((int)$source->getId()) as $item) {
				$row = new CheckItem();
				$row->setCardId((int)$copy->getId());
				$row->setTitle((string)$item->getTitle());
				$row->setIsDone((int)$item->getIsDone());
				$row->setPosition((int)$item->getPosition());
				$this->checkitems->insert($row);
			}
		} catch (\Throwable $e) {
			if (DbError::isUniqueConstraint($e)) {
				throw new ValidationException(['duplicate' => 'duplicate_conflict']);
			}
			throw $e;
		}
	}

	private function now(): string
	{
		return $this->time->getDateTime()->format('Y-m-d H:i:s');
	}
}
