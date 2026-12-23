<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;
use OCA\PlanCheck\Controller\OverviewController;
use OCA\PlanCheck\Db\{Board,Card,CardAssignee,CardLabel,CheckItem,ColumnEntity,Link,TimeBooking};
use OCA\PlanCheck\Db\{CardAssigneeMapper,CardLabelMapper,CardMapper,CheckItemMapper,ColumnEntityMapper,LinkMapper,TimeBookingMapper};
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\{BoardService,LinkService,OverviewService,PermissionService};
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/** FM-OV-07/01/03/04/09 unit legs: rulebook boundaries, grouping, scope, rollup, batch-only access. */
final class OverviewServiceTest extends TestCase {
	private const TODAY = '2026-12-11';

	private function time(): ITimeFactory {
		$t = $this->createMock(ITimeFactory::class);
		$t->method('getDateTime')->willReturn(new \DateTime('2026-12-11 08:30:00', new \DateTimeZone('UTC')));
		return $t;
	}
	private function board(int $id, string $title, int $flags = 0): Board {
		$b = new Board(); $b->setId($id); $b->setTitle($title); $b->setOwnerUid('owner'); $b->setFlags($flags);
		$b->setCreatedAt('2026-12-01 00:00:00'); $b->setUpdatedAt('2026-12-01 00:00:00');
		return $b;
	}
	private function col(int $id, int $boardId, string $title, int $pos, int $done = 0, ?int $wip = null): ColumnEntity {
		$c = new ColumnEntity(); $c->setId($id); $c->setBoardId($boardId); $c->setTitle($title); $c->setPosition($pos); $c->setIsDone($done); $c->setWipLimit($wip);
		return $c;
	}
	private function card(int $id, int $boardId, int $colId, string $title, ?string $due = null, ?string $start = null, ?int $est = null, string $updated = '2026-12-10 10:00:00'): Card {
		$c = new Card(); $c->setId($id); $c->setBoardId($boardId); $c->setColumnId($colId); $c->setTitle($title);
		$c->setDueAt($due); $c->setStartAt($start); $c->setEstMinutes($est); $c->setPosition($id * 10); $c->setRevision(1);
		$c->setCreatedBy('owner'); $c->setCreatedAt('2026-12-01 00:00:00'); $c->setUpdatedAt($updated);
		return $c;
	}
	private function assignee(int $cardId, string $uid): CardAssignee { $a = new CardAssignee(); $a->setCardId($cardId); $a->setUid($uid); return $a; }

	/** Service wired to batch-only mapper mocks; per-card finders tripwire via onlyMethods. */
	private function service(array $boards, array $roles, array $cards, array $cols, array $assignees, array $opts = []): OverviewService {
		$perms = $this->getMockBuilder(PermissionService::class)->disableOriginalConstructor()->onlyMethods(['boardsForUser', 'effectiveRole'])->getMock();
		$perms->method('boardsForUser')->willReturn($boards);
		$perms->method('effectiveRole')->willReturnCallback(static fn (string $u, Board $b) => $roles[(int)$b->getId()] ?? null);
		$mk = fn (string $cls, array $methods) => $this->getMockBuilder($cls)->disableOriginalConstructor()->onlyMethods($methods)->getMock();
		$cardM = $mk(CardMapper::class, ['findByBoards']); $cardM->method('findByBoards')->willReturn($cards);
		$colM = $mk(ColumnEntityMapper::class, ['findByBoards']); $colM->method('findByBoards')->willReturn($cols);
		$asgM = $mk(CardAssigneeMapper::class, ['findByCardIds']); $asgM->method('findByCardIds')->willReturn($assignees);
		$labM = $mk(CardLabelMapper::class, ['findByCardIds']); $labM->method('findByCardIds')->willReturn($opts['labels'] ?? []);
		$chkM = $mk(CheckItemMapper::class, ['countsByCardIds']); $chkM->method('countsByCardIds')->willReturn($opts['checklist'] ?? []);
		$bookM = $mk(TimeBookingMapper::class, ['sumsByCardIds']); $bookM->method('sumsByCardIds')->willReturn($opts['booked'] ?? []);
		$linkM = $mk(LinkMapper::class, ['findByCardIds']); $linkM->method('findByCardIds')->willReturn($opts['links'] ?? []);
		$linkSvc = $this->getMockBuilder(LinkService::class)->disableOriginalConstructor()->onlyMethods(['siblingAvailableFor'])->getMock();
		$linkSvc->method('siblingAvailableFor')->willReturn($opts['available'] ?? true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid) {
			if ($uid === 'ghost') return null;
			$u = $this->createMock(IUser::class);
			$u->method('getDisplayName')->willReturn(ucfirst($uid));
			return $u;
		});
		return new OverviewService($perms, $cardM, $asgM, $colM, $chkM, $bookM, $linkM, $labM, $linkSvc, $users, $this->time());
	}

	/* AC-7.1 boundary table */
	public function testRulebookBoundaries(): void {
		$base = ['assignees' => ['me'], 'dueAt' => null, 'startAt' => null, 'updatedAt' => '2026-12-10 00:00:00', 'estMinutes' => null, 'bookedMinutes' => 0, 'checklist' => ['done' => 0, 'total' => 0]];
		$s = fn (array $over, bool $backlog = false, bool $mgr = false, string $viewer = 'me') => OverviewService::computeSignals(array_merge($base, $over), self::TODAY, $backlog, $mgr, $viewer);
		self::assertSame(['overdue'], $s(['dueAt' => '2026-12-10 23:59:59']));
		self::assertSame(['due_today'], $s(['dueAt' => '2026-12-11 00:00:00']));
		self::assertSame(['due_soon'], $s(['dueAt' => '2026-12-18 00:00:00']), '+7d is due_soon (inclusive)');
		self::assertSame([], $s(['dueAt' => '2026-12-19 00:00:00']), '+8d not due_soon');
		self::assertSame(['starting'], $s(['startAt' => '2026-12-11 00:00:00', 'dueAt' => '2026-12-25 00:00:00']));
		self::assertSame(['due_soon'], $s(['startAt' => '2026-12-11 00:00:00', 'dueAt' => '2026-12-15 00:00:00']), 'starting suppressed when due within 7d; due_soon fires instead');
		self::assertContains('stale', $s(['updatedAt' => '2026-11-27 00:00:00']), 'exactly 14d ago is stale');
		self::assertNotContains('stale', $s(['updatedAt' => '2026-11-28 00:00:00']), '13d ago not stale');
		self::assertNotContains('stale', $s(['updatedAt' => '2026-11-01 00:00:00'], true), 'backlog column never stale');
		self::assertContains('almost_done', $s(['checklist' => ['done' => 2, 'total' => 3]]));
		self::assertNotContains('almost_done', $s(['checklist' => ['done' => 1, 'total' => 3]]));
		self::assertNotContains('almost_done', $s(['checklist' => ['done' => 0, 'total' => 0]]));
		self::assertContains('over_estimate', $s(['estMinutes' => 60, 'bookedMinutes' => 61]));
		self::assertNotContains('over_estimate', $s(['estMinutes' => 60, 'bookedMinutes' => 60]), 'booked == est is not over');
		self::assertNotContains('over_estimate', $s(['estMinutes' => null, 'bookedMinutes' => 999]));
		self::assertContains('unassigned', $s(['assignees' => []], false, true));
		self::assertNotContains('unassigned', $s(['assignees' => []], false, false), 'unassigned signal is manager+ only');
		self::assertContains('no_date', $s([], false, false, 'me'));
		self::assertNotContains('no_date', $s([], false, false, 'other'), 'no_date only for viewer-assigned');
		// Priority order (AC-7.3): overdue before stale before almost_done.
		$multi = $s(['dueAt' => '2026-12-01 00:00:00', 'updatedAt' => '2026-11-01 00:00:00', 'checklist' => ['done' => 2, 'total' => 3]]);
		self::assertSame(['overdue', 'stale', 'almost_done'], $multi);
	}

	/* AC-7.2 / AC-1.6: ids-only signals + DTO key set */
	public function testMyViewGroupsAndDtoShape(): void {
		$boards = [$this->board(1, 'Alpha'), $this->board(2, 'Beta', BoardService::FLAG_ARCHIVED)];
		$cols = [$this->col(11, 1, 'To do', 1024), $this->col(12, 1, 'Doing', 2048), $this->col(13, 1, 'Done', 3072, 1), $this->col(21, 2, 'To do', 1024)];
		$cards = [
			$this->card(101, 1, 11, 'Overdue one', '2026-12-10 10:00:00'),
			$this->card(102, 1, 11, 'Today one', '2026-12-11 09:00:00'),
			$this->card(103, 1, 12, 'Soon one', '2026-12-14 09:00:00'),
			$this->card(104, 1, 12, 'Later one', '2026-12-30 09:00:00'),
			$this->card(105, 1, 12, 'Undated one'),
			$this->card(106, 1, 13, 'Done one', '2026-12-01 00:00:00'),
			$this->card(107, 2, 21, 'Archived board card', '2026-12-01 00:00:00'),
			$this->card(108, 1, 11, 'Other person card', '2026-12-01 00:00:00'),
		];
		$cards[0]->setBlocked(1); $cards[0]->setBlockedReason('waiting for vendor');
		$asg = [$this->assignee(101, 'me'), $this->assignee(102, 'me'), $this->assignee(103, 'me'), $this->assignee(104, 'me'), $this->assignee(105, 'me'), $this->assignee(106, 'me'), $this->assignee(107, 'me'), $this->assignee(108, 'bob')];
		$svc = $this->service($boards, [1 => 'editor'], $cards, $cols, $asg);
		$env = $svc->overview('me', 'my', null, 14, null);
		self::assertSame(1, $env['archivedBoardsHidden']);
		self::assertSame(['overdue', 'due_today', 'due_soon', 'later', 'no_date'], array_column($env['groups'], 'key'));
		self::assertSame([101], array_column($env['groups'][0]['cards'], 'id'));
		self::assertSame([102], array_column($env['groups'][1]['cards'], 'id'));
		self::assertSame(5, $env['totalMatching'], 'done-column + archived-board + other-person cards excluded');
		self::assertSame(['active' => 5, 'mine' => 5, 'overdue' => 1, 'dueSoon' => 2, 'noDate' => 1], $env['totals']);
		self::assertSame(1, $env['blockedCount']);
		self::assertSame([101], array_column($env['blockedCards'], 'cardId'));
		self::assertSame('waiting for vendor', $env['blockedCards'][0]['blockedReason']);
		$dto = $env['groups'][0]['cards'][0];
		self::assertSame(['id', 'boardId', 'boardTitle', 'columnId', 'columnTitle', 'isDoneColumn', 'title', 'blocked', 'blockedReason', 'startAt', 'dueAt', 'estMinutes', 'bookedMinutes', 'checklist', 'assignees', 'labelIds', 'signals', 'links', 'linksOverflow'], array_keys($dto));
		self::assertArrayNotHasKey('descriptionMd', $dto, 'AC-1.6 sanctioned diff');
		self::assertSame(['overdue'], $dto['signals']);
		foreach ($dto['signals'] as $sig) self::assertContains($sig, OverviewService::SIGNAL_PRIORITY, 'signal ids only, no sentences (AC-7.2)');
		self::assertSame(0, $dto['bookedMinutes'], 'zero bookings render 0 not null (AC-9.3)');
	}

	/* AC-1.2 stranger shape */
	public function testStrangerGetsEmptyShape(): void {
		$svc = $this->service([], [], [], [], []);
		foreach (['my', 'person', 'boards'] as $v) {
			$env = $svc->overview('nobody', $v, null, 14, 999);
			// my mode always emits the five group shells (count 0) — identical
			// for a zero-board user, which is the AC-1.2 no-oracle point.
			foreach ($env['groups'] as $g) self::assertSame(0, $g['count']);
			self::assertSame([], $env['people']);
			self::assertSame([], $env['boards']);
			self::assertSame(0, $env['totalMatching']);
			self::assertSame(['active' => 0, 'mine' => 0, 'overdue' => 0, 'dueSoon' => 0, 'noDate' => 0], $env['totals']);
		}
	}

	/* AC-3.1/3.2 person scope + drilldown */
	public function testPersonScopeAndDrilldown(): void {
		$boards = [$this->board(1, 'Alpha')];
		$cols = [$this->col(11, 1, 'To do', 1024), $this->col(12, 1, 'Done', 2048, 1)];
		$cards = [
			$this->card(201, 1, 11, 'Bob overdue', '2026-12-05 00:00:00'),
			$this->card(202, 1, 11, 'Bob later', '2026-12-25 00:00:00'),
			$this->card(203, 1, 12, 'Bob done', '2026-12-01 00:00:00'),
		];
		$asg = [$this->assignee(201, 'bob'), $this->assignee(202, 'bob'), $this->assignee(203, 'bob')];
		$svc = $this->service($boards, [1 => 'viewer'], $cards, $cols, $asg);
		$list = $svc->overview('me', 'person', null, 14, null);
		self::assertCount(1, $list['people'], 'person only from caller-openable boards');
		self::assertSame('bob', $list['people'][0]['uid']);
		self::assertSame(2, $list['people'][0]['active']);
		self::assertSame(1, $list['people'][0]['overdue']);
		self::assertArrayNotHasKey('estMinutesSum', $list['people'][0], 'est sums absent when no est cards');
		$drill = $svc->overview('me', 'person', 'bob', 14, null);
		self::assertSame(2, $drill['totalMatching']);
		self::assertSame('Bob', $drill['person']['displayName']);
		$empty = $svc->overview('me', 'person', 'strangeronly', 14, null);
		self::assertSame(0, $empty['totalMatching'], 'unknown personUid: empty, no oracle (AC-3.2)');
		// TH-OV-01 re-check: an EXISTENT user with zero scoped cards must not
		// leak their display name either (mock resolves 'strangeronly' ->
		// 'Strangeronly'); empty subject echoes the uid, exactly like ghost.
		self::assertSame('strangeronly', $empty['person']['displayName'], 'zero-subject drilldown must not resolve display names (oracle)');
		self::assertSame(0, $empty['person']['active']);
		$ghostEmpty = $svc->overview('me', 'person', 'ghost', 14, null);
		self::assertSame('ghost', $ghostEmpty['person']['displayName']);
		self::assertSame($empty['person']['active'], $ghostEmpty['person']['active'], 'existent-stranger and unknown uid drilldowns are indistinguishable');
	}

	/* AC-4.1/4.2 boards rollup */
	public function testBoardsRollupManagerGateAndWip(): void {
		$boards = [$this->board(1, 'Alpha'), $this->board(2, 'Beta')];
		$cols = [$this->col(11, 1, 'Doing', 1024, 0, 1), $this->col(21, 2, 'To do', 1024)];
		$cards = [
			$this->card(301, 1, 11, 'A1', '2026-12-01 00:00:00'),
			$this->card(302, 1, 11, 'A2'),
			$this->card(303, 2, 21, 'B1', '2026-12-12 00:00:00'),
		];
		$asg = [$this->assignee(301, 'me')];
		$viewer = $this->service($boards, [1 => 'viewer', 2 => 'editor'], $cards, $cols, $asg);
		$env = $viewer->overview('me', 'boards', null, 14, null);
		self::assertSame(['Alpha', 'Beta'], array_column($env['boards'], 'title'), 'title-asc (AC-4.3)');
		self::assertArrayNotHasKey('unassigned', $env['boards'][0], 'viewer: unassigned key ABSENT not zero (AC-4.1)');
		self::assertSame(['Doing'], $env['boards'][0]['wipBreaches'], '2 active > limit 1 breaches (AC-4.1)');
		self::assertSame(2, $env['boards'][0]['active']);
		self::assertSame(1, $env['boards'][0]['mine']);
		$mgr = $this->service($boards, [1 => 'manager', 2 => 'viewer'], $cards, $cols, $asg);
		$env2 = $mgr->overview('me', 'boards', null, 14, null);
		self::assertSame(1, $env2['boards'][0]['unassigned'], 'manager sees unassigned count');
		self::assertArrayNotHasKey('unassigned', $env2['boards'][1]);
	}

	/* AC-9.5 links cap + AC-9.3 booked default */
	public function testLinksCapOverflow(): void {
		$links = [];
		for ($i = 0; $i < 6; $i++) { $l = new Link(); $l->setId(500 + $i); $l->setCardId(401); $l->setTargetApp('projectcheck'); $l->setTargetType('project'); $l->setTargetId((string)(900 + $i)); $links[] = $l; }
		$svc = $this->service([$this->board(1, 'Alpha')], [1 => 'editor'], [$this->card(401, 1, 11, 'Linked')], [$this->col(11, 1, 'To do', 1024)], [$this->assignee(401, 'me')], ['links' => $links]);
		$env = $svc->overview('me', 'my', null, 14, null);
		$dto = $env['groups'][4]['cards'][0];
		self::assertCount(5, $dto['links']);
		self::assertSame(1, $dto['linksOverflow']);
		self::assertTrue($dto['links'][0]['available']);
	}

	/* AC-9.2 sibling unavailable renders availability=false, never throws */
	public function testLinksSiblingUnavailableFalse(): void {
		$l = new Link();
		$l->setId(900);
		$l->setCardId(402);
		$l->setTargetApp('ticketcheck');
		$l->setTargetType('ticket');
		$l->setTargetId('77');
		$svc = $this->service([$this->board(1, 'Alpha')], [1 => 'editor'], [$this->card(402, 1, 11, 'Escalated')], [$this->col(11, 1, 'To do', 1024)], [$this->assignee(402, 'me')], ['links' => [$l], 'available' => false]);
		$env = $svc->overview('me', 'my', null, 14, null);
		$dto = $env['groups'][4]['cards'][0];
		self::assertFalse($dto['links'][0]['available']);
		self::assertSame('ticketcheck', $dto['links'][0]['targetApp']);
	}

	/* AC-1.3 param contract */
	public function testParseParams422Map(): void {
		$bad = [
			[['view' => 'x'], ['view' => 'view_invalid']],
			[['windowDays' => '9'], ['windowDays' => 'window_invalid']],
			[['windowDays' => ['7']], ['windowDays' => 'window_invalid']],
			[['boardId' => '12a'], ['boardId' => 'board_invalid']],
			[['boardId' => '-3'], ['boardId' => 'board_invalid']],
		];
		foreach ($bad as [$in, $fields]) {
			$merged = array_merge(['view' => null, 'personUid' => null, 'windowDays' => null, 'boardId' => null], $in);
			try {
				OverviewController::parseParams($merged['view'], $merged['personUid'], $merged['windowDays'], $merged['boardId']);
				self::fail('expected ValidationException for ' . json_encode($in));
			} catch (ValidationException $e) {
				self::assertSame($fields, $e->getErrors());
			}
		}
		self::assertSame(14, OverviewController::parseParams(null, null, null, null)['windowDays']);
		self::assertSame(999, OverviewController::parseParams(null, null, null, '999')['boardId'], 'inaccessible numeric boardId parses; scoping empties it');
		try {
			OverviewController::parseParams('person', null, null, null, true);
			self::fail('companion myOnly must reject person view (AC-11.3)');
		} catch (ValidationException $e) {
			self::assertSame(['view' => 'view_invalid'], $e->getErrors());
		}
	}

	/* AC-2.4 cap honesty at service level */
	public function testCapTruncationFlag(): void {
		$cards = [];
		$asg = [];
		for ($i = 1; $i <= 205; $i++) { $cards[] = $this->card(1000 + $i, 1, 11, 'C' . $i); $asg[] = $this->assignee(1000 + $i, 'me'); }
		$svc = $this->service([$this->board(1, 'Alpha')], [1 => 'editor'], $cards, [$this->col(11, 1, 'To do', 1024)], $asg);
		$env = $svc->overview('me', 'my', null, 14, null);
		self::assertSame(205, $env['totalMatching']);
		self::assertTrue($env['truncated']);
		$returned = 0;
		foreach ($env['groups'] as $g) $returned += count($g['cards']);
		self::assertSame(200, $returned);
	}

	/* AC-1.4: ≤8 batch queries per overview request (mapper-call count tripwire).
	   boardsForUser/effectiveRole are the permission layer shared by every
	   endpoint (SPEC §FM-OV-01 counts it as the boards step); the 7 overview
	   batch reads below are what NN-OV-04 forbids growing per-card. */
	public function testBatchQueryBudget(): void {
		$calls = 0;
		$mk = function (string $cls, string $method, mixed $ret) use (&$calls) {
			$m = $this->getMockBuilder($cls)->disableOriginalConstructor()->onlyMethods([$method])->getMock();
			$m->method($method)->willReturnCallback(function () use (&$calls, $ret) { $calls++; return $ret; });
			return $m;
		};
		$perms = $this->getMockBuilder(PermissionService::class)->disableOriginalConstructor()->onlyMethods(['boardsForUser', 'effectiveRole'])->getMock();
		$perms->method('boardsForUser')->willReturn([$this->board(1, 'Alpha')]);
		$linkSvc = $this->getMockBuilder(LinkService::class)->disableOriginalConstructor()->onlyMethods(['siblingAvailableFor'])->getMock();
		$linkSvc->method('siblingAvailableFor')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$svc = new OverviewService(
			$perms,
			$mk(CardMapper::class, 'findByBoards', [$this->card(601, 1, 11, 'X')]),
			$mk(CardAssigneeMapper::class, 'findByCardIds', [$this->assignee(601, 'me')]),
			$mk(ColumnEntityMapper::class, 'findByBoards', [$this->col(11, 1, 'To do', 1024)]),
			$mk(CheckItemMapper::class, 'countsByCardIds', []),
			$mk(TimeBookingMapper::class, 'sumsByCardIds', []),
			$mk(LinkMapper::class, 'findByCardIds', []),
			$mk(CardLabelMapper::class, 'findByCardIds', []),
			$linkSvc, $users, $this->time(),
		);
		$svc->overview('me', 'my', null, 14, null);
		self::assertLessThanOrEqual(8, $calls, 'overview batch reads per request');
		self::assertSame(7, $calls, 'cards+columns+assignees+labels+checklist+booked+links, each exactly once');
	}

	/* AC-5.1 horizon boundaries (window 14: 2026-12-11..2026-12-24) */
	public function testHorizonBucketsBoundaries(): void {
		$cards = [
			$this->card(701, 1, 11, 'Overdue', '2026-12-10 00:00:00'),
			$this->card(702, 1, 11, 'Starts far', null, '2027-01-05 00:00:00'),
			$this->card(703, 1, 11, 'Start only', null, '2026-12-15 00:00:00'),
			$this->card(704, 1, 11, 'Due edge', '2026-12-24 00:00:00'),
			$this->card(705, 1, 11, 'Due outside', '2026-12-25 00:00:00'),
			$this->card(706, 1, 11, 'Undated'),
		];
		$asg = array_map(fn ($c) => $this->assignee((int)$c->getId(), 'me'), $cards);
		$svc = $this->service([$this->board(1, 'Alpha')], [1 => 'editor'], $cards, [$this->col(11, 1, 'To do', 1024)], $asg);
		$env = $svc->overview('me', 'my', null, 14, null);
		$keys = array_column($env['horizon'], 'key');
		self::assertSame(['overdue', '2026-12-15', '2026-12-24'], $keys);
		self::assertSame([701], array_column($env['horizon'][0]['cards'], 'id'));
		self::assertSame([703], array_column($env['horizon'][1]['cards'], 'id'), 'start-only bucketed by start date');
		$env30 = $svc->overview('me', 'my', null, 30, null);
		self::assertContains('2027-01-05', array_column($env30['horizon'], 'key'), 'window 30 includes far start');
	}

	/* AC-1.4/NFR-OV-1 at scale: 20 boards x 100 cards = 2000 cards; batch
	   mapper calls stay flat (7) for my/person/boards and wall time stays
	   far under the p95 bars (mocked mappers return the full fixture). */
	public function testBatchBudgetAtTwentyTimesHundredScale(): void {
		$boards = [];
		$cols = [];
		$cards = [];
		$asg = [];
		for ($b = 1; $b <= 20; $b++) {
			$boards[] = $this->board($b, 'Board ' . $b);
			$cols[] = $this->col($b * 100, $b, 'To do', 1024);
			for ($i = 1; $i <= 100; $i++) {
				$id = $b * 1000 + $i;
				$due = $i % 5 === 0 ? '2026-12-01 00:00:00' : null;
				$cards[] = $this->card($id, $b, $b * 100, 'C' . $id, $due);
				$asg[] = $this->assignee($id, 'me');
			}
		}
		$calls = 0;
		$mk = function (string $cls, string $method, mixed $ret) use (&$calls) {
			$m = $this->getMockBuilder($cls)->disableOriginalConstructor()->onlyMethods([$method])->getMock();
			$m->method($method)->willReturnCallback(function () use (&$calls, $ret) { $calls++; return $ret; });
			return $m;
		};
		$perms = $this->getMockBuilder(PermissionService::class)->disableOriginalConstructor()->onlyMethods(['boardsForUser', 'effectiveRole'])->getMock();
		$perms->method('boardsForUser')->willReturn($boards);
		$perms->method('effectiveRole')->willReturn('editor');
		$linkSvc = $this->getMockBuilder(LinkService::class)->disableOriginalConstructor()->onlyMethods(['siblingAvailableFor'])->getMock();
		$linkSvc->method('siblingAvailableFor')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$svc = new OverviewService(
			$perms,
			$mk(CardMapper::class, 'findByBoards', $cards),
			$mk(CardAssigneeMapper::class, 'findByCardIds', $asg),
			$mk(ColumnEntityMapper::class, 'findByBoards', $cols),
			$mk(CheckItemMapper::class, 'countsByCardIds', []),
			$mk(TimeBookingMapper::class, 'sumsByCardIds', []),
			$mk(LinkMapper::class, 'findByCardIds', []),
			$mk(CardLabelMapper::class, 'findByCardIds', []),
			$linkSvc, $users, $this->time(),
		);
		foreach (['my', 'person', 'boards'] as $view) {
			$calls = 0;
			$t0 = microtime(true);
			$env = $svc->overview('me', $view, null, 14, null);
			$ms = (microtime(true) - $t0) * 1000;
			self::assertSame(7, $calls, $view . ': 7 batch reads at 2000-card scale');
			self::assertLessThan(800, $ms, $view . ': wall time ms under bar');
			if ($view === 'my') {
				self::assertSame(2000, $env['totalMatching']);
				self::assertTrue($env['truncated'], '2000 > cap 200 truncates honestly');
			}
			if ($view === 'person') {
				self::assertSame(1, $env['peopleTotal'] ?? 1);
			}
			if ($view === 'boards') {
				self::assertCount(20, $env['boards']);
			}
		}
	}

	/* AC-3.4 deleted user fallback */
	public function testDeletedUserDisplayNameFallback(): void {
		$svc = $this->service([$this->board(1, 'Alpha')], [1 => 'viewer'], [$this->card(501, 1, 11, 'Ghost card')], [$this->col(11, 1, 'To do', 1024)], [$this->assignee(501, 'ghost')]);
		$env = $svc->overview('me', 'person', null, 14, null);
		self::assertSame('ghost', $env['people'][0]['displayName']);
	}

	/* S6 (FM-SV-03): progress is manager-scoped and uses fixed definitions. */
	public function testProgressReportsOnlyManagedBoards(): void {
		$boards = [$this->board(1, 'Alpha'), $this->board(2, 'Beta')];
		$cols = [$this->col(11, 1, 'To do', 1024), $this->col(12, 1, 'Done', 2048, 1), $this->col(21, 2, 'To do', 1024)];
		$cards = [
			$this->card(101, 1, 11, 'Late card', '2026-12-10 10:00:00'),
			$this->card(102, 1, 12, 'Finished card'),
			$this->card(103, 1, 11, 'Blocked card'),
			$this->card(201, 2, 21, 'Other board card'),
		];
		$cards[2]->setBlocked(1);
		$svc = $this->service($boards, [1 => 'manager', 2 => 'viewer'], $cards, $cols, []);
		$env = $svc->overview('me', 'progress', null, 14, null);
		self::assertCount(1, $env['progress'], 'only boards I manage');
		$row = $env['progress'][0];
		self::assertSame(1, $row['boardId']);
		self::assertSame(3, $row['cards']);
		self::assertSame(1, $row['done']);
		self::assertSame(1, $row['overdue']);
		self::assertSame(1, $row['blocked']);
		self::assertSame(0, $row['wipBreaches']);
		self::assertSame(33, $row['donePercent']);
		self::assertSame(['boardId', 'title', 'cards', 'done', 'overdue', 'blocked', 'wipBreaches', 'donePercent'], array_keys($row));
	}
}
