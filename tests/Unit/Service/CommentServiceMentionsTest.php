<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\PlcComment;
use OCA\PlanCheck\Db\PlcCommentMapper;
use OCA\PlanCheck\Service\ActivityService;
use OCA\PlanCheck\Service\CommentService;
use OCA\PlanCheck\Service\HtmlSanitizerService;
use OCA\PlanCheck\Service\MarkdownRenderer;
use OCA\PlanCheck\Service\NotificationService;
use OCA\PlanCheck\Service\WatcherService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * Jira-style comment depth: mentions resolve real users and notify them
 * through the board-scoped notification service (NN-09 lives there), the
 * author is never notified, guests cannot fan out, and serialization
 * carries sanitized rendered markdown next to the raw body.
 */
final class CommentServiceMentionsTest extends TestCase
{
	private function service(
		PlcCommentMapper $mapper,
		IUserManager $users,
		NotificationService $notifications,
		MarkdownRenderer $markdown,
	): CommentService {
		$sanitizer = $this->createMock(HtmlSanitizerService::class);
		$sanitizer->method('sanitize')->willReturnCallback(static fn (string $s): string => $s);
		$activity = $this->createMock(ActivityService::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-21 10:00:00'));
		return new CommentService($mapper, $sanitizer, $activity, $time, $markdown, $users, $notifications, $this->createMock(WatcherService::class));
	}

	private function user(): IUser
	{
		return $this->createMock(IUser::class);
	}

	public function testMentionsNotifyResolvedUsersOnceAndSkipAuthorOrGhosts(): void
	{
		$comment = new PlcComment();
		$comment->setId(5);
		$mapper = $this->createMock(PlcCommentMapper::class);
		$mapper->method('insert')->willReturn($comment);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(fn (string $uid) => in_array($uid, ['alice', 'bob'], true) ? $this->user() : null);
		$notifications = $this->createMock(NotificationService::class);
		$notified = [];
		$notifications->expects($this->exactly(2))->method('cardMentioned')->willReturnCallback(
			function (Board $b, Card $c, string $actor, string $recipient) use (&$notified): bool {
				$notified[] = $recipient;
				return true;
			}
		);
		$markdown = $this->createMock(MarkdownRenderer::class);

		$board = new Board();
		$board->setId(7);
		$card = new Card();
		$card->setId(42);

		$uids = $this->service($mapper, $users, $notifications, $markdown)
			->notifyMentions($card, $board, 'author', '@alice hi @ghost and @alice again, @bob.');

		$this->assertSame(['alice', 'bob'], $uids);
		$this->assertSame(['alice', 'bob'], $notified);
	}

	public function testGuestAuthorCannotFanOutMentions(): void
	{
		$users = $this->createMock(IUserManager::class);
		$users->expects($this->never())->method('get');
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->never())->method('cardMentioned');

		$board = new Board();
		$board->setId(7);
		$card = new Card();
		$card->setId(42);

		$uids = $this->service($this->createMock(PlcCommentMapper::class), $users, $notifications, $this->createMock(MarkdownRenderer::class))
			->notifyMentions($card, $board, 'guest', '@alice hello');

		$this->assertSame([], $uids);
	}

	public function testSerializeCarriesRenderedMarkdownAndEditedMarker(): void
	{
		$comment = new PlcComment();
		$comment->setId(9);
		$comment->setCardId(42);
		$comment->setAuthorUid('alice');
		$comment->setBody('**bold**');
		$comment->setCreatedAt('2026-12-21 10:00:00');
		$comment->setEditedAt('2026-12-21 10:05:00');
		$markdown = $this->createMock(MarkdownRenderer::class);
		$markdown->method('render')->with('**bold**')->willReturn('<p><strong>bold</strong></p>');

		$out = $this->service($this->createMock(PlcCommentMapper::class), $this->createMock(IUserManager::class), $this->createMock(NotificationService::class), $markdown)->serialize($comment);

		$this->assertSame('**bold**', $out['body']);
		$this->assertSame('<p><strong>bold</strong></p>', $out['bodyHtml']);
		$this->assertSame('2026-12-21 10:05:00', $out['editedAt']);
	}
}
