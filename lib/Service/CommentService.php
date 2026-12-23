<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\PlcComment;
use OCA\PlanCheck\Db\PlcCommentMapper;
use OCA\PlanCheck\Exception\ValidationException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;

/**
 * Card comments (FM-06): identical sanitized path for members and guests
 * (US-701 AC-3 — guest actor recorded as literal "guest", never a uid).
 * Rate limit 30/min/actor enforced here (spec §12).
 */
class CommentService
{
	public const RATE_PER_MINUTE = 30;

	public function __construct(
		private readonly PlcCommentMapper $commentMapper,
		private readonly HtmlSanitizerService $sanitizer,
		private readonly ActivityService $activity,
		private readonly ITimeFactory $timeFactory,
		private readonly MarkdownRenderer $markdown,
		private readonly IUserManager $userManager,
		private readonly NotificationService $notifications,
		private readonly WatcherService $watchers,
	) {
	}

	public function add(Card $card, Board $board, string $authorUid, string $body): PlcComment
	{
		$body = trim($body);
		if ($body === '' || mb_strlen($body) > 10000) {
			throw new ValidationException(['body' => 'body_invalid']);
		}
		$since = $this->timeFactory->getDateTime()->modify('-1 minute')->format('Y-m-d H:i:s');
		if ($this->commentMapper->countRecentByUser($authorUid, $since) >= self::RATE_PER_MINUTE) {
			throw new ValidationException(['body' => 'rate_limited']);
		}
		$comment = new PlcComment();
		$comment->setCardId((int)$card->getId());
		$comment->setAuthorUid($authorUid);
		$comment->setBody($this->sanitizer->sanitize($body));
		$comment->setCreatedAt($this->now());
		$comment = $this->commentMapper->insert($comment);
		$this->activity->record($board, (int)$card->getId(), $authorUid, $authorUid === 'guest' ? 'guest_comment_added' : 'comment_added', [
			'commentId' => (int)$comment->getId(),
		]);
		$this->notifyMentions($card, $board, $authorUid, $body);
		/* S4 (FM-CO-02): commenting auto-watches and notifies the other watchers. */
		$this->watchers->autoWatch($card, $authorUid);
		$this->notifications->watcherEvent($board, $card, $authorUid, 'card_commented', $this->watchers->watcherUids($card));
		return $comment;
	}

	public function edit(PlcComment $comment, Card $card, Board $board, string $actorUid, string $body): PlcComment
	{
		$body = trim($body);
		if ($body === '' || mb_strlen($body) > 10000) {
			throw new ValidationException(['body' => 'body_invalid']);
		}
		$comment->setBody($this->sanitizer->sanitize($body));
		$comment->setEditedAt($this->now());
		$comment = $this->commentMapper->update($comment);
		$this->activity->record($board, (int)$card->getId(), $actorUid, 'comment_edited', ['commentId' => (int)$comment->getId()]);
		return $comment;
	}

	public function delete(PlcComment $comment, Card $card, Board $board, string $actorUid): void
	{
		$comment->setDeletedAt($this->now());
		$this->commentMapper->update($comment);
		$this->activity->record($board, (int)$card->getId(), $actorUid, 'comment_deleted', ['commentId' => (int)$comment->getId()]);
	}

	/** @return array<string,mixed> */
	public function serialize(PlcComment $comment): array
	{
		return [
			'id' => (int)$comment->getId(),
			'cardId' => (int)$comment->getCardId(),
			'authorUid' => (string)$comment->getAuthorUid(),
			'body' => (string)$comment->getBody(),
			/* Server-rendered markdown (sanitized by MarkdownRenderer). The raw
			   body stays for the edit form and plain-text clients. */
			'bodyHtml' => $this->markdown->render((string)$comment->getBody()),
			'createdAt' => $comment->getCreatedAt(),
			'editedAt' => $comment->getEditedAt(),
		];
	}

	/**
	 * @-mentions notify board members (Jira-style). Board access is resolved by
	 * NotificationService (NN-09); unknown uids and the author are skipped.
	 * Guests do not trigger mention notifications in v1 (spam surface).
	 *
	 * @return list<string> resolved uids (test seam)
	 */
	public function notifyMentions(Card $card, Board $board, string $authorUid, string $body): array
	{
		if ($authorUid === 'guest') {
			return [];
		}
		$seen = [];
		if (preg_match_all('/@([A-Za-z0-9_][A-Za-z0-9_.@-]*)/', $body, $m)) {
			foreach ($m[1] as $raw) {
				$uid = rtrim($raw, '.,;:!?');
				if ($uid === '' || isset($seen[$uid]) || $this->userManager->get($uid) === null) {
					continue;
				}
				$seen[$uid] = true;
				$this->notifications->cardMentioned($board, $card, $authorUid, $uid);
			}
		}
		return array_keys($seen);
	}

	private function now(): string
	{
		return $this->timeFactory->getDateTime()->format('Y-m-d H:i:s');
	}
}
