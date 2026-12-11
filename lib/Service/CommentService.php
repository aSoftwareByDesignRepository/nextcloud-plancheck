<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\PlcComment;
use OCA\PlanCheck\Db\PlcCommentMapper;
use OCA\PlanCheck\Exception\ValidationException;
use OCP\AppFramework\Utility\ITimeFactory;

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
			'createdAt' => $comment->getCreatedAt(),
			'editedAt' => $comment->getEditedAt(),
		];
	}

	private function now(): string
	{
		return $this->timeFactory->getDateTime()->format('Y-m-d H:i:s');
	}
}
