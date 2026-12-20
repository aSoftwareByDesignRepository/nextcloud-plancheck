<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Activity;
use OCA\PlanCheck\Db\ActivityMapper;
use OCA\PlanCheck\Db\Board;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Plain activity log (FM-08): one row per domain mutation, written in
 * the SAME transaction as the mutation (spec §7). When the board's
 * evidence-chain flag is on, a chained entry is appended in the same
 * breath — chain failure fails the mutation (fail-closed).
 */
class ActivityService
{
	public function __construct(
		private readonly ActivityMapper $activityMapper,
		private readonly ChainService $chainService,
		private readonly ITimeFactory $timeFactory,
	) {
	}

	/** @param array<string,mixed> $payload */
	public function record(Board $board, ?int $cardId, string $actorUid, string $verb, array $payload = []): Activity
	{
		$activity = new Activity();
		$activity->setBoardId((int)$board->getId());
		$activity->setCardId($cardId);
		$activity->setActorUid($actorUid);
		$activity->setVerb($verb);
		$activity->setPayload(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
		$activity->setCreatedAt($this->now());
		$activity = $this->activityMapper->insert($activity);

		if ($this->chainService->isEnabled($board)) {
			$this->chainService->append($board, $activity, $payload);
		}
		return $activity;
	}

	public function findById(int $id): ?Activity
	{
		try {
			$a = $this->activityMapper->find($id);
			return $a instanceof Activity ? $a : null;
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return list<Activity> newest first */
	public function forBoard(int $boardId, int $limit = 100, int $offset = 0): array
	{
		return $this->activityMapper->findByBoard($boardId, $limit, $offset);
	}

	/** @return list<Activity> newest first */
	public function forCard(int $cardId, int $limit = 100): array
	{
		return $this->activityMapper->findByCard($cardId, $limit);
	}

	/**
	 * Retention purge in bounded pages: scans old activity once by id,
	 * never preloading the whole chain into memory, and always finishes
	 * the backlog instead of stopping at one page. Chain-referenced rows
	 * are skipped (chain integrity needs the full history).
	 */
	public function purgeOlderThan(string $before): int
	{
		$purged = 0;
		$afterId = 0;
		do {
			$batch = $this->activityMapper->findOlderThanAfter($before, $afterId, 500);
			if ($batch === []) {
				break;
			}
			$ids = array_map(static fn (Activity $a): int => (int)$a->getId(), $batch);
			$chained = $this->chainService->activityIdsAmong($ids);
			foreach ($batch as $activity) {
				$id = (int)$activity->getId();
				$afterId = $id;
				if (isset($chained[$id])) {
					continue;
				}
				$this->activityMapper->deleteById($id);
				$purged++;
			}
		} while (count($batch) === 500);
		return $purged;
	}

	private function now(): string
	{
		return $this->timeFactory->getDateTime()->format('Y-m-d H:i:s');
	}
}
