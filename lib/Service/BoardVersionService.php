<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\ActivityMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\ColumnEntityMapper;

/**
 * S8 (FM-DP-01): a cheap opaque board version.
 *
 * Hashes three indexed aggregates - newest activity id, live card count,
 * column count - so a move, edit, create, delete or column change all change
 * the value without a new table, event bus or SSE. Deletions are covered by
 * the counts (a MAX(id) alone would miss them).
 */
class BoardVersionService
{
	public function __construct(
		private readonly ActivityMapper $activity,
		private readonly CardMapper $cards,
		private readonly ColumnEntityMapper $columns,
	) {
	}

	public function version(int $boardId): string
	{
		return sha1($this->activity->maxIdForBoard($boardId) . ':' . $this->cards->countByBoard($boardId) . ':' . $this->columns->countByBoard($boardId));
	}
}
