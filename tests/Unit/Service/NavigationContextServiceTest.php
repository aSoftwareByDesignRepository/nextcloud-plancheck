<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Service\NavigationContextService;
use OCA\PlanCheck\Service\PermissionService;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

final class NavigationContextServiceTest extends TestCase {
	private function l10n(): IL10N {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $s, array $p = []) => $s);
		return $l;
	}
	private function url(): IURLGenerator {
		$u = $this->createMock(IURLGenerator::class);
		$u->method('linkToRoute')->willReturnCallback(static function (string $route, array $params = []) {
			return match ($route) {
				'plancheck.page.dashboard' => '/index.php/apps/plancheck/dashboard',
				'plancheck.page.board' => '/index.php/apps/plancheck/boards/' . ($params['boardId'] ?? 0),
				'plancheck.page.timeline' => '/index.php/apps/plancheck/boards/' . ($params['boardId'] ?? 0) . '/timeline',
				'plancheck.page.settingsSection' => '/index.php/apps/plancheck/settings/' . ($params['section'] ?? ''),
				default => '/' . $route,
			};
		});
		return $u;
	}
	private function board(int $id, string $title, string $updated): Board {
		$b = new Board(); $b->setId($id); $b->setTitle($title); $b->setUpdatedAt($updated); $b->setOwnerUid('owner');
		return $b;
	}
	/** @param list<Board> $boards @param array<int,string> $roles */
	private function service(array $boards, array $roles = []): NavigationContextService {
		$perms = $this->getMockBuilder(PermissionService::class)->disableOriginalConstructor()
			->onlyMethods(['boardsForUser', 'effectiveRole'])->getMock();
		$perms->method('boardsForUser')->willReturn($boards);
		$perms->method('effectiveRole')->willReturnCallback(static fn (string $uid, Board $b) => $roles[(int)$b->getId()] ?? 'editor');
		return new NavigationContextService($perms, $this->url(), $this->l10n());
	}
	private function group(array $nav, string $label): ?array {
		foreach ($nav['navGroups'] as $g) { if ($g['label'] === $label) return $g; }
		return null;
	}
	private function activeCount(array $nav): int {
		$n = 0;
		foreach ($nav['navGroups'] as $g) { foreach ($g['items'] as $i) { if (!empty($i['active'])) $n++; } }
		foreach ($nav['settingsNav'] as $i) { if (!empty($i['active'])) $n++; }
		return $n;
	}

	public function testThreeBoardsOrderedWithRoleHintsAndSingleActive(): void {
		$svc = $this->service([
			$this->board(1, 'Alpha', '2026-12-01 10:00:00'),
			$this->board(2, 'Beta', '2026-12-10 10:00:00'),
			$this->board(3, 'Gamma', '2026-12-05 10:00:00'),
		], [1 => 'owner', 2 => 'viewer', 3 => 'editor']);
		$nav = $svc->build('board', 2, 'u1', false);
		$boards = $this->group($nav, 'Boards');
		self::assertNotNull($boards);
		self::assertSame(['Beta', 'Gamma', 'Alpha'], array_column($boards['items'], 'label'));
		self::assertSame(['Viewer', 'Editor', 'Owner'], array_column($boards['items'], 'hint'));
		// AC-1.1: exactly one aria-current in the whole nav — the This-board
		// "Board" item carries it on a board page; Boards items never do.
		$activeInBoards = array_filter($boards['items'], static fn ($i) => !empty($i['active']));
		self::assertCount(0, $activeInBoards);
		self::assertSame(1, $this->activeCount($nav));
		$thisBoard = $this->group($nav, 'This board');
		self::assertNotNull($thisBoard);
		$activeHere = array_values(array_filter($thisBoard['items'], static fn ($i) => !empty($i['active'])));
		self::assertSame('/index.php/apps/plancheck/boards/2', $activeHere[0]['href']);
		// FM-OV-06 (overview-planner): My tasks points to /overview (was
		// dashboard#plc-my-cards anchor, BQ-UI-4 provisional); active only
		// on the overview page itself.
		$overview = $this->group($nav, 'Overview');
		self::assertSame('My tasks', $overview['items'][1]['label']);
		self::assertFalse($overview['items'][1]['active']);
		self::assertStringContainsString('overview', $overview['items'][1]['href']);
	}

	public function testTwelveBoardsCappedAtTenPlusAllBoards(): void {
		$boards = [];
		for ($i = 1; $i <= 12; $i++) { $boards[] = $this->board($i, 'Board ' . $i, sprintf('2026-12-%02d 00:00:00', $i)); }
		$nav = $this->service($boards)->build('dashboard', null, 'u1', false);
		$items = $this->group($nav, 'Boards')['items'];
		self::assertCount(11, $items);
		self::assertSame('All boards', $items[10]['label']);
		self::assertStringEndsWith('#plc-boards', $items[10]['href']);
		$labels = array_column($items, 'label');
		self::assertNotContains('Board 1', $labels);
		self::assertNotContains('Board 2', $labels);
	}

	public function testZeroBoardsOmitsGroup(): void {
		$nav = $this->service([])->build('dashboard', null, 'u1', false);
		self::assertNull($this->group($nav, 'Boards'));
		self::assertCount(1, $nav['navGroups']);
	}

	public function testStrangerBoardNeverAppears(): void {
		// boardsForUser is the sole source: a board the caller cannot open
		// is simply not in its return, so it cannot leak into nav (AC-1.4).
		$svc = $this->service([$this->board(9, 'Mine', '2026-12-01 00:00:00')]);
		$nav = $svc->build('board', 42, 'stranger', false);
		$json = json_encode($nav);
		self::assertStringNotContainsString('SecretForeign', (string)$json);
		self::assertNull($this->group($nav, 'This board'));
	}

	public function testSettingsNavFiltersByAdminAndMarksActive(): void {
		$svc = $this->service([]);
		$member = $svc->build('settings', null, 'u1', false, 'personal');
		self::assertSame(['Personal'], array_column(array_filter($member['settingsNav'], static fn ($i) => $i['label'] === 'Personal'), 'label'));
		self::assertCount(2, $member['settingsNav']); // Personal + Support
		$admin = $svc->build('settings', null, 'root', true, 'license');
		self::assertCount(8, $admin['settingsNav']);
		$active = array_values(array_filter($admin['settingsNav'], static fn ($i) => !empty($i['active'])));
		self::assertCount(1, $active);
		self::assertStringEndsWith('/settings/license', $active[0]['href']);
	}

	public function testDeniedNavIsDashboardOnly(): void {
		$nav = $this->service([$this->board(1, 'X', '2026-12-01 00:00:00')])->build('denied', null, 'u1', true);
		self::assertCount(1, $nav['navGroups']);
		self::assertCount(1, $nav['navGroups'][0]['items']);
		self::assertSame([], $nav['settingsNav']);
	}

	public function testBoardsForUserFailureFallsBackToOverviewOnly(): void {
		$perms = $this->getMockBuilder(PermissionService::class)->disableOriginalConstructor()
			->onlyMethods(['boardsForUser', 'effectiveRole'])->getMock();
		$perms->method('boardsForUser')->willThrowException(new \RuntimeException('db gone'));
		$svc = new NavigationContextService($perms, $this->url(), $this->l10n());
		$nav = $svc->build('dashboard', null, 'u1', false);
		self::assertCount(1, $nav['navGroups']);
		self::assertSame('Overview', $nav['navGroups'][0]['label']);
	}

	public function testLongTitleTruncatedAtSixty(): void {
		$svc = $this->service([$this->board(1, str_repeat('a', 70), '2026-12-01 00:00:00')]);
		$nav = $svc->build('dashboard', null, 'u1', false);
		$label = $this->group($nav, 'Boards')['items'][0]['label'];
		self::assertSame(58, mb_strlen($label)); // 57 chars + ellipsis = 58 columns, ≤60 budget
		self::assertStringEndsWith('…', $label);
	}
}
