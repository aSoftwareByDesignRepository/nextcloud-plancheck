<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Activity;
use OCA\PlanCheck\Db\ActivityMapper;
use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\PermissionService;
use OCA\PlanCheck\Service\WhatChangedService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/** S7 (FM-PV-02): role scoping, key whitelist and keyset cursor rules. */
final class WhatChangedServiceTest extends TestCase
{
	private array $boards = [];
	private array $activityRows = [];
	private ?int $expectedLimit = null;
	private array $knownCards = [];

	private function board(int $id, string $title): Board
	{
		$b = new Board(); $b->setId($id); $b->setTitle($title);
		return $b;
	}

	private function activity(int $id, int $boardId, ?int $cardId, string $createdAt = '2026-12-21 10:00:00'): Activity
	{
		$a = new Activity(); $a->setId($id); $a->setBoardId($boardId); $a->setCardId($cardId);
		$a->setActorUid('bob'); $a->setVerb('card_moved'); $a->setPayload('{"fromColumnId":1}'); $a->setCreatedAt($createdAt);
		return $a;
	}

	private function service(): WhatChangedService
	{
		$perms = $this->getMockBuilder(PermissionService::class)->disableOriginalConstructor()->onlyMethods(['boardsForUser'])->getMock();
		$perms->method('boardsForUser')->willReturn($this->boards);
		$act = $this->getMockBuilder(ActivityMapper::class)->disableOriginalConstructor()->onlyMethods(['findForBoards', 'find'])->getMock();
		$act->method('findForBoards')->willReturnCallback(function (array $boardIds, string $since, ?string $beforeCreatedAt, ?int $beforeId, int $limit) {
			$this->expectedLimit = $limit;
			return $this->activityRows;
		});
		$act->method('find')->willReturnCallback(function (int $id) {
			if ($id !== 500) { throw new \OCP\AppFramework\Db\DoesNotExistException('gone'); }
			return $this->activity(500, 1, null);
		});
		$cards = $this->getMockBuilder(CardMapper::class)->disableOriginalConstructor()->onlyMethods(['findByIds'])->getMock();
		$cards->method('findByIds')->willReturn($this->knownCards);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid) {
			if ($uid !== 'bob') { return null; }
			$u = $this->createMock(IUser::class); $u->method('getDisplayName')->willReturn('Bob Builder');
			return $u;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-22 12:00:00'));
		return new WhatChangedService($perms, $act, $cards, $users, $time);
	}

	public function testScopeAndFixedKeyWhitelist(): void
	{
		$this->boards = [$this->board(1, 'Alpha'), $this->board(2, 'Beta')];
		$card = new Card(); $card->setId(9); $card->setTitle('Redesign');
		$this->knownCards = [$card];
		$this->activityRows = [$this->activity(11, 1, 9)];
		$out = $this->service()->page('me', null, null, null);
		self::assertCount(1, $out['entries']);
		self::assertSame(['id', 'boardId', 'boardTitle', 'cardId', 'cardTitle', 'actorName', 'verb', 'createdAt'], array_keys($out['entries'][0]));
		self::assertSame('Alpha', $out['entries'][0]['boardTitle']);
		self::assertSame('Redesign', $out['entries'][0]['cardTitle']);
		self::assertSame('Bob Builder', $out['entries'][0]['actorName']);
		self::assertArrayNotHasKey('payload', $out['entries'][0]);
		self::assertNull($out['nextCursor']);
	}

	public function testDeletedCardGetsFallbackTitle(): void
	{
		$this->boards = [$this->board(1, 'Alpha')];
		$this->activityRows = [$this->activity(12, 1, 999)];
		$out = $this->service()->page('me', null, null, null);
		self::assertSame('Deleted card', $out['entries'][0]['cardTitle']);
	}

	public function testKeysetCursorComesFromTheLastKeptRow(): void
	{
		$this->boards = [$this->board(1, 'Alpha')];
		$this->activityRows = [$this->activity(30, 1, null), $this->activity(29, 1, null), $this->activity(28, 1, null)];
		// limit 2 → the mapper is asked for 3; one is dropped, cursor = 29.
		$out = $this->service()->page('me', null, null, '2');
		self::assertSame(3, $this->expectedLimit, 'limit+1 is fetched');
		self::assertCount(2, $out['entries']);
		self::assertSame(29, $out['nextCursor']);
	}

	public function testLimitIsClamped(): void
	{
		$this->boards = [$this->board(1, 'Alpha')];
		$this->service()->page('me', null, null, '999');
		self::assertSame(WhatChangedService::MAX_LIMIT + 1, $this->expectedLimit);
		$this->service()->page('me', null, null, '0');
		self::assertSame(2, $this->expectedLimit);
	}

	public function testValidCursorIsAccepted(): void
	{
		$this->boards = [$this->board(1, 'Alpha')];
		$this->activityRows = [];
		$out = $this->service()->page('me', null, '500', null);
		self::assertSame([], $out['entries']);
	}

	public function testMalformedSinceOrBeforeIs422(): void
	{
		$this->boards = [$this->board(1, 'Alpha')];
		foreach ([['nope', null], [null, 'abc'], [null, '999']] as [$since, $before]) {
			try {
				$this->service()->page('me', $since, $before, null);
				self::fail('expected ValidationException for ' . json_encode([$since, $before]));
			} catch (ValidationException) {
				self::assertTrue(true);
			}
		}
	}
}
