<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCP\IConfig;
use OCP\ICacheFactory;
use OCP\IURLGenerator;
use OCP\Notification\IManager as NotificationManager;
use OCP\Notification\INotification;
use Psr\Log\LoggerInterface;

/**
 * Due/assign notifications (FM-13). Hard rules:
 * - recipients are resolved per-board (NN-09): a user without an
 *   effective board role NEVER receives card content via this channel;
 * - subjects carry at most a 120-char title snippet, never descriptions;
 * - fan-out is digested: >5 events/actor/board/hour are skipped
 *   individually (SF-03) and per-member opt-out is honoured.
 */
class NotificationService
{
	private const SNIPPET_CHARS = 120;
	private const DIGEST_THRESHOLD = 5;

	public function __construct(
		private readonly NotificationManager $notifications,
		private readonly PermissionService $permissions,
		private readonly IConfig $config,
		private readonly ICacheFactory $cacheFactory,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
	) {
	}

	public function cardAssigned(Board $board, Card $card, string $actorUid, string $recipientUid): bool
	{
		return $this->notify($board, $card, $actorUid, $recipientUid, 'card_assigned');
	}

	public function cardDue(Board $board, Card $card, string $recipientUid): bool
	{
		return $this->notify($board, $card, null, $recipientUid, 'card_due');
	}

	public function cardDueSoon(Board $board, Card $card, string $actorUid, string $recipientUid): bool
	{
		return $this->notify($board, $card, $actorUid, $recipientUid, 'card_due_soon');
	}

	public function cardMentioned(Board $board, Card $card, string $actorUid, string $recipientUid): bool
	{
		return $this->notify($board, $card, $actorUid, $recipientUid, 'card_mentioned');
	}

	/**
	 * S4 (FM-CO-02): fan out one watcher subject to every watcher of a card.
	 * Each recipient still passes the NN-09 role check, opt-out, digest and
	 * the per-card/per-subject 1h dedupe; the actor is always excluded.
	 * @param list<string> $watcherUids
	 */
	public function watcherEvent(Board $board, Card $card, string $actorUid, string $subject, array $watcherUids): void
	{
		foreach ($watcherUids as $recipientUid) {
			$this->notify($board, $card, $actorUid, $recipientUid, $subject);
		}
	}

	private function notify(Board $board, Card $card, ?string $actorUid, string $recipientUid, string $subject): bool
	{
		if ($recipientUid === '' || $recipientUid === $actorUid || $recipientUid === 'guest') {
			return false;
		}
		if ((string)$this->config->getUserValue($recipientUid, 'plancheck', 'notif_optout', '0') === '1') {
			return false;
		}
		// NN-09 recipient resolution: no effective role ⇒ no notification.
		if ($this->permissions->effectiveRole($recipientUid, $board) === null) {
			return false;
		}
		if (in_array($subject, ['card_commented', 'card_moved', 'card_updated'], true)
			&& !$this->withinSubjectDedupe($recipientUid, (int)$card->getId(), $subject)) {
			return false;
		}
		if (!$this->withinDigestBudget($board, $actorUid ?? 'system', $recipientUid)) {
			return false;
		}
		$title = (string)$card->getTitle();
		if (mb_strlen($title) > self::SNIPPET_CHARS) {
			$title = mb_substr($title, 0, self::SNIPPET_CHARS);
		}
		try {
			$notification = $this->notifications->createNotification();
			$notification->setApp('plancheck')
				->setUser($recipientUid)
				->setDateTime(new \DateTime())
				->setObject('card', (string)$card->getId())
				->setSubject($subject, ['cardId' => (int)$card->getId(), 'cardTitle' => $title, 'boardTitle' => (string)$board->getTitle()])
				->setLink($this->urlGenerator->linkToRouteAbsolute('plancheck.page.board', ['boardId' => (int)$board->getId()]) . '#card-' . (int)$card->getId());
			$this->notifications->notify($notification);
			return true;
		} catch (\Throwable $e) {
			$this->logger->warning('PlanCheck notification failed: ' . $e->getMessage(), ['boardId' => (int)$board->getId(), 'cardId' => (int)$card->getId()]);
			return false;
		}
	}

	/** One notification per recipient/card/subject per hour (S4 FM-CO-02). */
	private function withinSubjectDedupe(string $recipientUid, int $cardId, string $subject): bool
	{
		try {
			$cache = $this->cacheFactory->createDistributed('plancheck_notif');
			$key = 'plc_notif_' . $recipientUid . '_' . $cardId . '_' . $subject;
			if ($cache->get($key) !== null) {
				return false;
			}
			$cache->set($key, 1, 3600);
			return true;
		} catch (\Throwable) {
			return true;
		}
	}

	private function withinDigestBudget(Board $board, string $actorUid, string $recipientUid): bool
	{
		try {
			$cache = $this->cacheFactory->createDistributed('plancheck_notif');
			$key = hash('sha256', $actorUid . '|' . (int)$board->getId() . '|' . $recipientUid);
			$count = (int)($cache->get($key) ?? 0);
			if ($count >= self::DIGEST_THRESHOLD) {
				return false;
			}
			$cache->set($key, $count + 1, 3600);
			return true;
		} catch (\Throwable) {
			return true; // cache unavailable must not silence notifications wholesale
		}
	}
}
