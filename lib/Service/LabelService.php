<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Label;
use OCA\PlanCheck\Db\LabelMapper;
use OCA\PlanCheck\Db\CardLabelMapper;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;

/** Board labels (FM-05): board-scoped named color chips. */
class LabelService
{
	/** UI maps these keys to plc design tokens — never raw CSS colors. */
	public const COLOR_KEYS = ['red', 'orange', 'yellow', 'green', 'blue', 'purple', 'gray'];

	public function __construct(
		private readonly LabelMapper $labelMapper,
		private readonly CardLabelMapper $cardLabelMapper,
		private readonly ActivityService $activity,
	) {
	}

	public function create(Board $board, string $actorUid, string $title, string $colorKey): Label
	{
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 100) {
			throw new ValidationException(['title' => 'label_title_invalid']);
		}
		if (!in_array($colorKey, self::COLOR_KEYS, true)) {
			throw new ValidationException(['color_key' => 'color_key_invalid']);
		}
		$label = new Label();
		$label->setBoardId((int)$board->getId());
		$label->setTitle($title);
		$label->setColorKey($colorKey);
		$label = $this->labelMapper->insert($label);
		$this->activity->record($board, null, $actorUid, 'label_created', ['labelId' => (int)$label->getId(), 'title' => $title]);
		return $label;
	}

	public function update(int $labelId, Board $board, string $actorUid, ?string $title, ?string $colorKey): Label
	{
		$label = $this->labelOr404($labelId, (int)$board->getId());
		if ($title !== null) {
			$title = trim($title);
			if ($title === '' || mb_strlen($title) > 100) {
				throw new ValidationException(['title' => 'label_title_invalid']);
			}
			$label->setTitle($title);
		}
		if ($colorKey !== null) {
			if (!in_array($colorKey, self::COLOR_KEYS, true)) {
				throw new ValidationException(['color_key' => 'color_key_invalid']);
			}
			$label->setColorKey($colorKey);
		}
		$label = $this->labelMapper->update($label);
		$this->activity->record($board, null, $actorUid, 'label_updated', ['labelId' => $labelId]);
		return $label;
	}

	public function delete(int $labelId, Board $board, string $actorUid): void
	{
		$label = $this->labelOr404($labelId, (int)$board->getId());
		// Detach from cards first (no orphan join rows).
		$qbDelete = $this->cardLabelMapper->deleteByCardLabel($labelId);
		$this->labelMapper->delete($label);
		$this->activity->record($board, null, $actorUid, 'label_deleted', ['labelId' => $labelId]);
	}

	public function labelOr404(int $labelId, int $boardId): Label
	{
		try {
			$label = $this->labelMapper->find($labelId);
		} catch (\Throwable) {
			throw new NotFoundException();
		}
		if (!$label instanceof Label || (int)$label->getBoardId() !== $boardId) {
			throw new NotFoundException();
		}
		return $label;
	}

	/** @return array<string,mixed> */
	public function serialize(Label $label): array
	{
		return [
			'id' => (int)$label->getId(),
			'boardId' => (int)$label->getBoardId(),
			'title' => (string)$label->getTitle(),
			'colorKey' => (string)$label->getColorKey(),
		];
	}
}
