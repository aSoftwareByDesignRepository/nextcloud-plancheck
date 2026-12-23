<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\CardAssigneeMapper;
use OCA\PlanCheck\Db\CardLabelMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\CheckItem;
use OCA\PlanCheck\Db\CheckItemMapper;
use OCA\PlanCheck\Db\ColumnEntity;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\Label;
use OCA\PlanCheck\Db\LabelMapper;
use OCA\PlanCheck\Db\Template;
use OCA\PlanCheck\Db\TemplateMapper;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\DbError;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;

/**
 * S8 (FM-DP-02): personal card templates.
 *
 * A template is a reduced card export - title, description, dates, estimate,
 * labels by title+colour, assignees by uid, checkitem titles - never comments,
 * attachments, links, time, activity or shares. Rows are uid-scoped: a foreign
 * id is the uniform 404.
 *
 * Board templates are BLOCKED (Q5): the config-transfer engine is
 * container-scoped and has no per-board serializer to reuse.
 */
class TemplateService
{
	public const MAX_PER_USER = 50;
	public const MAX_PAYLOAD_BYTES = 1048576;
	public const MAX_NEW_LABELS = 20;

	public function __construct(
		private readonly TemplateMapper $templates,
		private readonly CardMapper $cards,
		private readonly CardLabelMapper $cardLabels,
		private readonly CardAssigneeMapper $assignees,
		private readonly CheckItemMapper $checkitems,
		private readonly LabelMapper $labels,
		private readonly ColumnEntityMapper $columns,
		private readonly PermissionService $permissions,
		private readonly CardService $cardService,
		private readonly IUserManager $users,
		private readonly ITimeFactory $time,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listFor(string $uid): array
	{
		return array_map(fn (Template $t): array => $this->summary($t), $this->templates->findByUid($uid));
	}

	/** @return array<string,mixed> */
	public function createFromCard(string $uid, int $cardId, mixed $name): array
	{
		$name = $this->validName($name);
		$card = $this->cards->findActive($cardId);
		if ($card === null) {
			throw new NotFoundException();
		}
		$board = $this->permissions->boardOrUniform404((int)$card->getBoardId(), $uid);
		$this->permissions->requireBoardRole($uid, $board, 'editor');
		if ($this->templates->countByUid($uid) >= self::MAX_PER_USER) {
			throw new ValidationException(['name' => 'template_limit']);
		}
		if ($this->templates->findByName($uid, $name) !== null) {
			throw new ValidationException(['name' => 'template_name_taken']);
		}
		$labels = [];
		$labelById = [];
		foreach ($this->labels->findByBoard((int)$board->getId()) as $label) {
			$labelById[(int)$label->getId()] = $label;
		}
		foreach ($this->cardLabels->findByCard($cardId) as $row) {
			$label = $labelById[(int)$row->getLabelId()] ?? null;
			if ($label !== null) {
				$labels[] = ['title' => (string)$label->getTitle(), 'colorKey' => (string)$label->getColorKey()];
			}
		}
		$assignees = array_map(static fn ($a): string => (string)$a->getUid(), $this->assignees->findByCard($cardId));
		$items = array_map(static fn ($i): string => (string)$i->getTitle(), $this->checkitems->findByCard($cardId));
		$payload = [
			'v' => 1,
			'title' => (string)$card->getTitle(),
			'descriptionMd' => $card->getDescriptionMd(),
			'startAt' => $card->getStartAt(),
			'dueAt' => $card->getDueAt(),
			'estMinutes' => $card->getEstMinutes(),
			'labels' => $labels,
			'assignees' => $assignees,
			'checkitems' => $items,
		];
		$json = (string)json_encode($payload);
		if (strlen($json) > self::MAX_PAYLOAD_BYTES) {
			throw new ValidationException(['payload' => 'template_too_large']);
		}
		$now = $this->time->getDateTime()->format('Y-m-d H:i:s');
		$row = new Template();
		$row->setUid($uid);
		$row->setKind('card');
		$row->setName($name);
		$row->setPayloadJson($json);
		$row->setCreatedAt($now);
		$row->setUpdatedAt($now);
		try {
			$row = $this->templates->insert($row);
		} catch (\OCP\DB\Exception $e) {
			if (!DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			throw new ValidationException(['name' => 'template_name_taken']);
		}
		return $this->summary($row);
	}

	/** @return array{card:array<string,mixed>,skipped:array{labels:int,assignees:int}} */
	public function applyCard(string $uid, int $templateId, mixed $boardId, mixed $columnId): array
	{
		$template = $this->owned($uid, $templateId);
		if ($template->getKind() !== 'card') {
			throw new ValidationException(['template' => 'template_invalid']);
		}
		$payload = json_decode((string)$template->getPayloadJson(), true);
		if (!is_array($payload) || (int)($payload['v'] ?? 0) !== 1) {
			throw new ValidationException(['template' => 'template_invalid']);
		}
		// bool is_scalar but never a valid id: reject it with every other
		// non-scalar so an array request value can never coerce to board 1.
		if (is_bool($boardId) || !is_scalar($boardId) || is_bool($columnId) || !is_scalar($columnId)) {
			throw new ValidationException(['boardId' => 'board_id_invalid']);
		}
		$bid = (int)$boardId;
		$cid = (int)$columnId;
		if ($bid <= 0 || $cid <= 0) {
			throw new ValidationException(['boardId' => 'board_id_invalid']);
		}
		// Validate the stored payload shape before any lookup/side effect.
		$titleRaw = self::scalarField($payload, 'title');
		$title = trim($titleRaw === null ? '' : (string)$titleRaw);
		$descriptionMd = self::scalarField($payload, 'descriptionMd');
		$estMinutes = self::scalarField($payload, 'estMinutes', 'int');
		$startAt = self::scalarField($payload, 'startAt');
		$dueAt = self::scalarField($payload, 'dueAt');
		$board = $this->permissions->boardOrUniform404($bid, $uid);
		$this->permissions->requireBoardRole($uid, $board, 'editor');
		try {
			$column = $this->columns->find($cid);
		} catch (DoesNotExistException) {
			throw new NotFoundException();
		}
		if ((int)$column->getBoardId() !== $bid) {
			throw new NotFoundException();
		}
		$card = $this->cardService->create(
			$board, $column, $uid, $title,
			$descriptionMd === null ? null : (string)$descriptionMd,
			$estMinutes === null ? null : (int)$estMinutes,
			$startAt === null ? null : (string)$startAt,
			$dueAt === null ? null : (string)$dueAt,
		);
		$skippedLabels = 0;
		$templateLabels = is_array($payload['labels'] ?? null) ? $payload['labels'] : [];
		if ($templateLabels !== []) {
			$byTitle = [];
			foreach ($this->labels->findByBoard($bid) as $label) {
				$byTitle[(string)$label->getTitle()] = (int)$label->getId();
			}
			$newCount = 0;
			$wanted = [];
			foreach ($templateLabels as $entry) {
				$labelTitle = trim((string)($entry['title'] ?? ''));
				if ($labelTitle === '') {
					continue;
				}
				if (!isset($byTitle[$labelTitle])) {
					if ($newCount >= self::MAX_NEW_LABELS) {
						$skippedLabels++;
						continue;
					}
					$label = new Label();
					$label->setBoardId($bid);
					$label->setTitle($labelTitle);
					$label->setColorKey((string)($entry['colorKey'] ?? 'gray'));
					try {
						$label = $this->labels->insert($label);
					} catch (\Throwable $e) {
						if (!DbError::isUniqueConstraint($e)) {
							throw $e;
						}
						// Concurrent apply created the same board label:
						// converge on the winner instead of failing the card.
						$winner = null;
						foreach ($this->labels->findByBoard($bid) as $candidate) {
							if ((string)$candidate->getTitle() === $labelTitle) {
								$winner = $candidate;
								break;
							}
						}
						if ($winner === null) {
							throw $e;
						}
						$label = $winner;
					}
					$byTitle[$labelTitle] = (int)$label->getId();
					$newCount++;
				}
				$wanted[] = $byTitle[$labelTitle];
			}
			if ($wanted !== []) {
				$card = $this->cardService->setLabels($card, $board, $uid, $wanted, (int)$card->getRevision());
			}
		}
		$skippedAssignees = 0;
		$validAssignees = [];
		foreach (is_array($payload['assignees'] ?? null) ? $payload['assignees'] : [] as $assigneeUid) {
			$assigneeUid = (string)$assigneeUid;
			if ($assigneeUid === '' || $this->users->get($assigneeUid) === null || $this->permissions->effectiveRole($assigneeUid, $board) === null) {
				$skippedAssignees++;
				continue;
			}
			$validAssignees[] = $assigneeUid;
		}
		if ($validAssignees !== []) {
			$card = $this->cardService->setAssignees($card, $board, $uid, $validAssignees, $this->permissions, false, (int)$card->getRevision());
		}
		$position = 1024;
		foreach (is_array($payload['checkitems'] ?? null) ? $payload['checkitems'] : [] as $itemTitle) {
			$itemTitle = trim((string)$itemTitle);
			if ($itemTitle === '') {
				continue;
			}
			$item = new CheckItem();
			$item->setCardId((int)$card->getId());
			$item->setTitle($itemTitle);
			$item->setIsDone(0);
			$item->setPosition($position);
			try {
				$this->checkitems->insert($item);
			} catch (\Throwable $e) {
				if (DbError::isUniqueConstraint($e)) {
					throw new ValidationException(['template' => 'template_invalid']);
				}
				throw $e;
			}
			$position += 1024;
		}
		return ['card' => $this->cardService->serialize($card, $board), 'skipped' => ['labels' => $skippedLabels, 'assignees' => $skippedAssignees]];
	}

	public function delete(string $uid, int $id): void
	{
		$this->templates->delete($this->owned($uid, $id));
	}

	private function owned(string $uid, int $id): Template
	{
		try {
			return $this->templates->findOwned($uid, $id);
		} catch (DoesNotExistException) {
			throw new NotFoundException();
		}
	}

	private function validName(mixed $name): string
	{
		$name = is_string($name) ? trim($name) : '';
		if ($name === '' || mb_strlen($name) > 100) {
			throw new ValidationException(['name' => 'template_invalid']);
		}
		return $name;
	}

	/**
	 * Stored template payload field, read fail-closed: a hand-edited or
	 * legacy row must never coerce an array into "Array" / 1.
	 *
	 * @param array<string,mixed> $payload
	 */
	private static function scalarField(array $payload, string $key, ?string $type = null): mixed
	{
		$value = $payload[$key] ?? null;
		if ($value === null) {
			return null;
		}
		if (!is_scalar($value) || is_bool($value) || ($type === 'int' && !is_numeric($value))) {
			throw new ValidationException(['template' => 'template_invalid']);
		}
		return $value;
	}

	/** @return array<string,mixed> */
	private function summary(Template $template): array
	{
		return [
			'id' => (int)$template->getId(),
			'name' => (string)$template->getName(),
			'kind' => (string)$template->getKind(),
			'updatedAt' => (string)$template->getUpdatedAt(),
		];
	}
}
