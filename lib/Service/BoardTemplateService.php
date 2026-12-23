<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\ConfigTransfer\TransferService;
use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\BoardMapper;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\Template;
use OCA\PlanCheck\Db\TemplateMapper;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\DbError;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * S8 (FM-DP-02, Q5): board templates.
 *
 * A board template is a per-board subset of the config-transfer payload -
 * the SAME serializer, format and schema version - produced by
 * TransferService::buildSubsetPayload() and applied back through
 * TransferService::applySubset(). There is deliberately no second board
 * serializer: the subset is the transfer engine with a row filter and an
 * insert-only apply mode.
 *
 * The subset carries the work structure only: board row, live columns,
 * labels, live cards and their assignees/labels/checkitems. Shares, guest
 * tokens, comments, attachments, links, watchers, activity, time bookings,
 * saved views and templates are never copied.
 */
class BoardTemplateService
{
	public const MAX_PAYLOAD_BYTES = 1048576;

	public function __construct(
		private readonly TemplateMapper $templates,
		private readonly BoardMapper $boards,
		private readonly CardMapper $cards,
		private readonly PermissionService $permissions,
		private readonly TransferService $transfer,
		private readonly ActivityService $activity,
		private readonly ITimeFactory $time,
	) {
	}

	/** @return array<string,mixed> template summary */
	public function createFromBoard(string $uid, int $boardId, mixed $name): array
	{
		$name = $this->validName($name);
		$board = $this->permissions->boardOrUniform404($boardId, $uid);
		$this->permissions->requireBoardRole($uid, $board, 'manager');
		if ($this->templates->countByUid($uid) >= TemplateService::MAX_PER_USER) {
			throw new ValidationException(['name' => 'template_limit']);
		}
		if ($this->templates->findByName($uid, $name) !== null) {
			throw new ValidationException(['name' => 'template_name_taken']);
		}
		$subset = $this->transfer->buildSubsetPayload($this->boardRowFilters($boardId));
		$json = (string)json_encode(['v' => 1, 'header' => $subset['header'], 'payload' => $subset['payload']]);
		if (strlen($json) > self::MAX_PAYLOAD_BYTES) {
			throw new ValidationException(['payload' => 'template_too_large']);
		}
		$now = $this->now();
		$row = new Template();
		$row->setUid($uid);
		$row->setKind('board');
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

	/**
	 * Apply a board template: create a NEW board owned by the caller. The
	 * root row is rewritten before planning (owner, unique title, fresh
	 * timestamps) so the transfer engine's natural-key lookup can never
	 * update the board the template was taken from.
	 *
	 * @return array{board:array<string,mixed>,receipt:array<string,mixed>}
	 */
	public function applyBoard(string $uid, int $templateId): array
	{
		$template = $this->owned($uid, $templateId);
		if ($template->getKind() !== 'board') {
			throw new ValidationException(['template' => 'template_invalid']);
		}
		$decoded = json_decode((string)$template->getPayloadJson(), true);
		if (!is_array($decoded) || (int)($decoded['v'] ?? 0) !== 1
			|| !is_array($decoded['header'] ?? null) || !is_array($decoded['payload'] ?? null)) {
			throw new ValidationException(['template' => 'template_invalid']);
		}
		$payload = $decoded['payload'];
		$sourceBoardId = (int)($payload['tables']['plc_boards']['rows'][0]['id'] ?? 0);
		if ($sourceBoardId <= 0) {
			throw new ValidationException(['template' => 'template_invalid']);
		}
		$title = $this->uniqueTitle($uid, (string)$template->getName());
		$now = $this->now();
		$result = $this->transfer->applySubset(
			$payload,
			$decoded['header'],
			$uid,
			static function (string $table, array $row) use ($uid, $title, $now): array {
				if ($table !== 'plc_boards') {
					return $row;
				}
				$row['owner_uid'] = $uid;
				$row['title'] = $title;
				$row['created_at'] = $now;
				$row['updated_at'] = $now;
				$row['deleted_at'] = null;
				// A template of an archived board must not create an archived copy.
				$row['flags'] = ((int)($row['flags'] ?? 0)) & ~BoardService::FLAG_ARCHIVED;
				return $row;
			},
		);
		$newBoardId = (int)($result['idMaps']['plc_boards'][$sourceBoardId] ?? 0);
		if ($newBoardId <= 0) {
			throw new ValidationException(['template' => 'template_invalid']);
		}
		$board = $this->boards->find($newBoardId);
		$this->activity->record($board, null, $uid, 'board_created', ['title' => $title, 'templateId' => (int)$template->getId()]);
		return ['board' => $this->serialize($board), 'receipt' => $result['receipt']];
	}

	public function delete(string $uid, int $id): void
	{
		$this->templates->delete($this->owned($uid, $id));
	}

	/**
	 * The per-board subset: every row that makes up this board's work shape.
	 * Same table specs as the full transfer payload (the manifest stays the
	 * single classification), only the row set is narrowed.
	 *
	 * @return array<string,callable(array<string,mixed>):bool>
	 */
	private function boardRowFilters(int $boardId): array
	{
		$cardSet = [];
		foreach ($this->cards->findByBoard($boardId) as $card) {
			if ($card instanceof Card) {
				$cardSet[(int)$card->getId()] = true;
			}
		}
		return [
			'plc_boards' => static fn (array $row): bool => (int)($row['id'] ?? 0) === $boardId,
			'plc_columns' => static fn (array $row): bool => (int)($row['board_id'] ?? 0) === $boardId && ($row['deleted_at'] ?? null) === null,
			'plc_labels' => static fn (array $row): bool => (int)($row['board_id'] ?? 0) === $boardId,
			'plc_cards' => static fn (array $row): bool => (int)($row['board_id'] ?? 0) === $boardId && ($row['deleted_at'] ?? null) === null,
			'plc_card_assignees' => static fn (array $row): bool => isset($cardSet[(int)($row['card_id'] ?? 0)]),
			'plc_card_labels' => static fn (array $row): bool => isset($cardSet[(int)($row['card_id'] ?? 0)]),
			'plc_checkitems' => static fn (array $row): bool => isset($cardSet[(int)($row['card_id'] ?? 0)]),
		];
	}

	/** A board title that cannot collide with an existing board of this user. */
	private function uniqueTitle(string $uid, string $base): string
	{
		$base = trim($base) !== '' ? trim($base) : 'Template';
		$taken = [];
		foreach ($this->boards->findByOwner($uid) as $board) {
			if ($board instanceof Board) {
				$taken[(string)$board->getTitle()] = true;
			}
		}
		$title = mb_substr($base, 0, 190);
		$n = 2;
		while (isset($taken[$title])) {
			$suffix = ' (' . $n . ')';
			$title = mb_substr($base, 0, 190 - mb_strlen($suffix)) . $suffix;
			$n++;
		}
		return $title;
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

	/** @return array<string,mixed> */
	private function serialize(Board $board): array
	{
		return [
			'id' => (int)$board->getId(),
			'title' => (string)$board->getTitle(),
			'colorKey' => $board->getColorKey(),
			'ownerUid' => (string)$board->getOwnerUid(),
			'createdAt' => $board->getCreatedAt(),
			'updatedAt' => $board->getUpdatedAt(),
		];
	}

	private function now(): string
	{
		return $this->time->getDateTime()->format('Y-m-d H:i:s');
	}
}
