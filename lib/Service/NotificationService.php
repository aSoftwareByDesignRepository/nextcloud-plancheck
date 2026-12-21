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
