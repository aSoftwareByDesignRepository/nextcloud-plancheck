<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Service;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Server-driven grouped navigation (family pattern, adapted from
 * TicketCheck NavigationContextService). Builds the exact shape
 * templates/common/navigation.php consumes. Role decisions stay with
 * PermissionService — this service never re-derives them, and board
 * items come only from boardsForUser() so a board the caller cannot
 * open can never appear (no existence oracle).
 */
final class NavigationContextService {
	private const MAX_BOARDS = 10;

	public function __construct(
		private readonly PermissionService $perms,
		private readonly IURLGenerator $url,
		private readonly IL10N $l,
		private readonly ?LoggerInterface $logger = null,
	) {}

	/**
	 * @return array{navGroups: list<array{label:string,items:list<array>}>, settingsNav: list<array>}
	 */
	public function build(string $pageId, ?int $boardId, ?string $uid, bool $isAdmin, ?string $settingsSection = null): array {
		if ($pageId === 'denied' || $uid === null) {
			return ['navGroups' => [['label' => $this->l->t('Overview'), 'items' => [$this->dashboardItem(true)]]], 'settingsNav' => []];
		}
		$groups = [];
		$groups[] = ['label' => $this->l->t('Overview'), 'items' => [
			$this->dashboardItem($pageId === 'dashboard'),
			['id' => 'my-tasks', 'label' => $this->l->t('My tasks'), 'hint' => $this->l->t('Assigned to you'), 'href' => $this->url->linkToRoute('plancheck.page.overview'), 'icon' => 'inbox', 'active' => $pageId === 'overview'],
		]];

		$boards = [];
		try {
			$boards = $this->perms->boardsForUser($uid);
		} catch (\Throwable $e) {
			// Chrome must never 500: fall back to Overview-only nav.
			$this->logger?->warning('PlanCheck nav board list failed: ' . $e->getMessage());
			$boards = [];
		}
		usort($boards, static function ($a, $b): int {
			$byUpdated = strcmp((string)$b->getUpdatedAt(), (string)$a->getUpdatedAt());
			return $byUpdated !== 0 ? $byUpdated : ((int)$b->getId() <=> (int)$a->getId());
		});
		if ($boards !== []) {
			$items = [];
			foreach (array_slice($boards, 0, self::MAX_BOARDS) as $board) {
				$role = $this->perms->effectiveRole($uid, $board);
				$items[] = [
					'id' => 'board-' . (int)$board->getId(),
					'label' => self::truncate((string)$board->getTitle()),
					'hint' => $this->roleLabel((string)($role ?? '')),
					'href' => $this->url->linkToRoute('plancheck.page.board', ['boardId' => (int)$board->getId()]),
					'icon' => 'layout-grid',
					// Never active: the This-board group carries the single
					// aria-current="page" on board/timeline pages (AC-1.1 exactly once).
					'active' => false,
				];
			}
			if (count($boards) > self::MAX_BOARDS) {
				$items[] = ['id' => 'all-boards', 'label' => $this->l->t('All boards'), 'hint' => '', 'href' => $this->url->linkToRoute('plancheck.page.dashboard') . '#plc-boards', 'icon' => 'layout-grid', 'active' => false];
			}
			$groups[] = ['label' => $this->l->t('Boards'), 'items' => $items];
		}

		if (($pageId === 'board' || $pageId === 'timeline') && $boardId !== null) {
			$hasRole = false;
			foreach ($boards as $board) {
				if ((int)$board->getId() === $boardId) { $hasRole = $this->perms->effectiveRole($uid, $board) !== null; break; }
			}
			if ($hasRole) {
				$groups[] = ['label' => $this->l->t('This board'), 'items' => [
					['id' => 'this-board', 'label' => $this->l->t('Board'), 'hint' => '', 'href' => $this->url->linkToRoute('plancheck.page.board', ['boardId' => $boardId]), 'icon' => 'layout-grid', 'active' => $pageId === 'board'],
					['id' => 'this-timeline', 'label' => $this->l->t('Timeline'), 'hint' => '', 'href' => $this->url->linkToRoute('plancheck.page.timeline', ['boardId' => $boardId]), 'icon' => 'calendar', 'active' => $pageId === 'timeline'],
					['id' => 'this-activity', 'label' => $this->l->t('Activity'), 'hint' => '', 'href' => $this->url->linkToRoute('plancheck.page.board', ['boardId' => $boardId]) . '#plc-activity', 'icon' => 'inbox', 'active' => false],
				]];
			}
		}

		return ['navGroups' => $groups, 'settingsNav' => $this->settingsNav($isAdmin, $pageId, $settingsSection)];
	}

	/** @return list<array> */
	public function settingsNav(bool $isAdmin, string $pageId = '', ?string $settingsSection = null): array {
		$catalog = new SettingsSectionCatalog();
		$out = [];
		foreach (SettingsSectionCatalog::visibleSections($isAdmin) as $slug) {
			$out[] = [
				'id' => 'settings-' . $slug,
				'label' => $catalog->navLabel($this->l, $slug),
				'hint' => '',
				'href' => $this->url->linkToRoute('plancheck.page.settingsSection', ['section' => $slug]),
				'icon' => 'settings',
				'active' => $pageId === 'settings' && $settingsSection === $slug,
			];
		}
		return $out;
	}

	private function dashboardItem(bool $active): array {
		return ['id' => 'dashboard', 'label' => $this->l->t('Dashboard'), 'hint' => $this->l->t('My boards and cards'), 'href' => $this->url->linkToRoute('plancheck.page.dashboard'), 'icon' => 'home', 'active' => $active];
	}

	private function roleLabel(string $role): string {
		return match ($role) {
			'owner' => $this->l->t('Owner'),
			'manager' => $this->l->t('Manager'),
			'editor' => $this->l->t('Editor'),
			'viewer' => $this->l->t('Viewer'),
			default => '',
		};
	}

	public static function truncate(string $title): string {
		if (mb_strlen($title) <= 60) return $title;
		return mb_substr($title, 0, 57) . '…';
	}
}
