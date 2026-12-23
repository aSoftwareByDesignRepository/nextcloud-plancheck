<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\CardWatcher;
use OCA\PlanCheck\Db\CardWatcherMapper;
use OCA\PlanCheck\Support\DbError;

/**
 * S4 (FM-CO-01/FM-CO-06): per-card watch rows.
 *
 * Watching is a read preference: any effective board role (viewer+) may
 * watch. The controller already resolved the board through
 * PermissionService::boardOrUniform404, so a stranger never reaches here.
 * Rows are never listed through the API: a card exposes only the caller's
 * own `watching` flag and a `watcherCount`.
 */
class WatcherService
{
	public function __construct(private readonly CardWatcherMapper $watchers)
	{
	}

	/** @return array{watching:bool,watcherCount:int} */
	public function watch(Card $card, string $uid): array
	{
		$cardId = (int)$card->getId();
		if ($uid !== '' && !$this->watchers->isWatching($cardId, $uid)) {
			$row = new CardWatcher();
			$row->setCardId($cardId);
			$row->setUid($uid);
			$row->setCreatedAt(gmdate('Y-m-d H:i:s'));
			try {
				$this->watchers->insert($row);
			} catch (\Throwable $e) {
				// Unique(card_id,uid) race with a second tab: watching is
				// idempotent, so the loser simply re-reads the count. Any
				// other failure is real and must surface (autoWatch is the
				// best-effort caller).
				if (!DbError::isUniqueConstraint($e)) {
					throw $e;
				}
			}
		}
		return ['watching' => $uid !== '', 'watcherCount' => $this->watchers->countByCard($cardId)];
	}

	/** @return array{watching:bool,watcherCount:int} */
	public function unwatch(Card $card, string $uid): array
	{
		$cardId = (int)$card->getId();
		if ($uid !== '') {
			$this->watchers->deleteByCardAndUid($cardId, $uid);
		}
		return ['watching' => false, 'watcherCount' => $this->watchers->countByCard($cardId)];
	}

	public function isWatching(Card $card, string $uid): bool
	{
		return $uid !== '' && $this->watchers->isWatching((int)$card->getId(), $uid);
	}

	public function watcherCount(Card $card): int
	{
		return $this->watchers->countByCard((int)$card->getId());
	}

	/** Auto-watch on comment/assignment (FM-CO-02); never fails the mutation. */
	public function autoWatch(Card $card, string $uid): void
	{
		try {
			$this->watch($card, $uid);
		} catch (\Throwable) {
			// Watching is a preference; a failure must not fail the write.
		}
	}

	/** @return list<string> watcher uids of one card (notification fan-out) */
	public function watcherUids(Card $card): array
	{
		return array_map(static fn (CardWatcher $w): string => (string)$w->getUid(), $this->watchers->findByCard((int)$card->getId()));
	}
}
