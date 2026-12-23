<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Activity;
use OCA\PlanCheck\Db\ActivityMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Exception\ValidationException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;

/**
 * S7 (FM-PV-02): cross-board "What changed" read projection.
 *
 * Scope comes only from PermissionService::boardsForUser (owner + shares,
 * groups resolved there), so a board without a role can never appear. The
 * response is a fixed key whitelist - never the stored payload. Keyset
 * pagination is (created_at, id) so equal-second rows neither duplicate nor
 * vanish between pages.
 */
class WhatChangedService
{
	public const DEFAULT_LIMIT = 25;
	public const MAX_LIMIT = 50;
	public const DEFAULT_DAYS = 14;

	public function __construct(
		private readonly PermissionService $permissions,
		private readonly ActivityMapper $activity,
		private readonly CardMapper $cards,
		private readonly IUserManager $users,
		private readonly ITimeFactory $time,
	) {
	}

	/** @return array{entries:list<array<string,mixed>>,nextCursor:?int} */
	public function page(string $uid, mixed $since, mixed $before, mixed $limit): array
	{
		$boardTitles = [];
		foreach ($this->permissions->boardsForUser($uid) as $board) {
			$boardTitles[(int)$board->getId()] = (string)$board->getTitle();
		}
		$sinceCutoff = $this->sinceCutoff($since);
		$beforeCreatedAt = null;
		$beforeId = null;
		if ($before !== null && $before !== '') {
			if (!is_numeric($before)) {
				throw new ValidationException(['before' => 'cursor_invalid']);
			}
			$beforeId = (int)$before;
			try {
				$beforeCreatedAt = (string)$this->activity->find($beforeId)->getCreatedAt();
			} catch (\Throwable) {
				throw new ValidationException(['before' => 'cursor_invalid']);
			}
		}
		$pageSize = ($limit === null || $limit === '') ? self::DEFAULT_LIMIT : (int)$limit;
		$pageSize = max(1, min(self::MAX_LIMIT, $pageSize));
		$rows = $this->activity->findForBoards(array_keys($boardTitles), $sinceCutoff, $beforeCreatedAt, $beforeId, $pageSize + 1);
		$hasMore = count($rows) > $pageSize;
		if ($hasMore) {
			array_pop($rows);
		}
		$cardIds = [];
		foreach ($rows as $row) {
			if ($row->getCardId() !== null) {
				$cardIds[] = (int)$row->getCardId();
			}
		}
		$cardTitles = [];
		foreach ($this->cards->findByIds(array_values(array_unique($cardIds))) as $card) {
			$cardTitles[(int)$card->getId()] = (string)$card->getTitle();
		}
		$actorNames = [];
		$entries = [];
		foreach ($rows as $row) {
			$actorUid = (string)$row->getActorUid();
			if (!array_key_exists($actorUid, $actorNames)) {
				$user = $actorUid === 'guest' ? null : $this->users->get($actorUid);
				$actorNames[$actorUid] = $user !== null ? ((string)$user->getDisplayName() ?: $actorUid) : $actorUid;
			}
			$cardId = $row->getCardId() === null ? null : (int)$row->getCardId();
			$entries[] = [
				'id' => (int)$row->getId(),
				'boardId' => (int)$row->getBoardId(),
				'boardTitle' => $boardTitles[(int)$row->getBoardId()] ?? '',
				'cardId' => $cardId,
				'cardTitle' => $cardId !== null ? ($cardTitles[$cardId] ?? 'Deleted card') : '',
				'actorName' => $actorNames[$actorUid],
				'verb' => (string)$row->getVerb(),
				'createdAt' => (string)$row->getCreatedAt(),
			];
		}
		$last = $entries === [] ? null : $entries[count($entries) - 1];
		return ['entries' => $entries, 'nextCursor' => $hasMore && $last !== null ? (int)$last['id'] : null];
	}

	private function sinceCutoff(mixed $since): string
	{
		if ($since === null || $since === '') {
			return $this->time->getDateTime()->modify('-' . self::DEFAULT_DAYS . ' days')->format('Y-m-d H:i:s');
		}
		if (!is_string($since) && !is_int($since)) {
			throw new ValidationException(['since' => 'cursor_invalid']);
		}
		$timestamp = strtotime(trim((string)$since));
		if ($timestamp === false) {
			throw new ValidationException(['since' => 'cursor_invalid']);
		}
		return gmdate('Y-m-d H:i:s', $timestamp);
	}
}
