<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Service;
use OCA\PlanCheck\Db\{CardAssigneeMapper,CardLabelMapper,CardMapper,CheckItemMapper,ColumnEntityMapper,LinkMapper,TimeBookingMapper};
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;

/**
 * Cross-board overview read model (FM-OV-01/07): one bounded,
 * permission-scoped aggregation feeding My tasks / By person / Boards.
 * READ-ONLY (NN-OV-01): this service never calls a mapper write method.
 * Scope comes only from PermissionService::boardsForUser (NN-OV-02);
 * signals are deterministic ids computed server-side (NN-OV-05) from
 * stored calendar dates (BQ-OV-4 / AS-OV-03).
 */
class OverviewService {
	public const DUE_SOON_DAYS = 7;
	public const STALE_DAYS = 14;
	public const OVERLOAD_ACTIVE = 10;
	public const HORIZON_DEFAULT = 14;
	public const CARD_CAP = 200;
	public const PEOPLE_CAP = 50;
	public const LINKS_CAP = 5;
	/** Rendering/signal priority (AC-7.3). */
	public const SIGNAL_PRIORITY = ['overdue','due_today','due_soon','starting','stale','almost_done','over_estimate','unassigned','no_date'];
	public const GROUP_ORDER = ['overdue','due_today','due_soon','later','no_date'];
	/** Columns by id from the current request's batch load (boardRollups reuses — no per-board query). */
	private array $colById = [];

	public function __construct(
		private readonly PermissionService $perms,
		private readonly CardMapper $cards,
		private readonly CardAssigneeMapper $assignees,
		private readonly ColumnEntityMapper $columns,
		private readonly CheckItemMapper $checkitems,
		private readonly TimeBookingMapper $bookings,
		private readonly LinkMapper $links,
		private readonly CardLabelMapper $cardLabels,
		private readonly LinkService $linkService,
		private readonly IUserManager $users,
		private readonly ITimeFactory $time,
	) {}

	/* ---------- signal rulebook (FM-OV-07), pure + unit-testable ---------- */

	/**
	 * @param array{assignees:list<string>,dueAt:?string,startAt:?string,updatedAt:string,estMinutes:?int,bookedMinutes:int,checklist:array{done:int,total:int}} $c
	 * @return list<string> signal ids in priority order
	 */
	public static function computeSignals(array $c, string $today, bool $isBacklogColumn, bool $viewerManager, string $viewerUid): array {
		$due = $c['dueAt'] !== null ? substr((string)$c['dueAt'], 0, 10) : null;
		$start = $c['startAt'] !== null ? substr((string)$c['startAt'], 0, 10) : null;
		$soonEnd = self::plusDays($today, self::DUE_SOON_DAYS);
		$staleBefore = self::plusDays($today, -self::STALE_DAYS);
		$updated = substr((string)($c['updatedAt'] ?? ''), 0, 10);
		$found = [];
		if ($due !== null && $due < $today) $found['overdue'] = true;
		if ($due !== null && $due === $today) $found['due_today'] = true;
		if ($due !== null && $due > $today && $due <= $soonEnd) $found['due_soon'] = true;
		if ($start !== null && $start >= $today && $start <= $soonEnd && ($due === null || $due > $soonEnd)) $found['starting'] = true;
		if (!$isBacklogColumn && $updated !== '' && $updated <= $staleBefore) $found['stale'] = true;
		$cl = $c['checklist'] ?? ['done' => 0, 'total' => 0];
		if ((int)$cl['total'] > 0 && (int)$cl['done'] >= (int)$cl['total'] - 1) $found['almost_done'] = true;
		if (($c['estMinutes'] ?? null) !== null && (int)$c['estMinutes'] > 0 && (int)$c['bookedMinutes'] > (int)$c['estMinutes']) $found['over_estimate'] = true;
		if (($c['assignees'] ?? []) === [] && $viewerManager) $found['unassigned'] = true;
		if ($due === null && in_array($viewerUid, $c['assignees'] ?? [], true)) $found['no_date'] = true;
		return array_values(array_filter(self::SIGNAL_PRIORITY, static fn ($s) => isset($found[$s])));
	}

	public static function plusDays(string $ymd, int $days): string {
		$d = new \DateTimeImmutable($ymd . ' 00:00:00');
		return $d->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
	}

	/** Group key for a card DTO (FM-OV-02 order). Start-only future cards land in later. */
	public static function groupKey(array $c, string $today): string {
		$due = $c['dueAt'] !== null ? substr((string)$c['dueAt'], 0, 10) : null;
		$start = $c['startAt'] !== null ? substr((string)$c['startAt'], 0, 10) : null;
		$soonEnd = self::plusDays($today, self::DUE_SOON_DAYS);
		if ($due !== null && $due < $today) return 'overdue';
		if ($due !== null && $due === $today) return 'due_today';
		if ($due !== null && $due <= $soonEnd) return 'due_soon';
		if ($due !== null) return 'later';
		if ($start !== null && $start >= $today) return 'later';
		return 'no_date';
	}

	/**
	 * Build the FM-OV-01 envelope for one lens. Params pre-validated by the
	 * controller (view/windowDays/boardId); personUid empty = list mode.
	 * @return array<string,mixed>
	 */
	public function overview(string $uid, string $view, ?string $personUid, int $windowDays, ?int $boardId): array {
		$today = $this->time->getDateTime()->format('Y-m-d');
		$generatedAt = $this->time->getDateTime()->format('Y-m-d H:i:s');
		[$boards, $archivedHidden, $boardById, $roles] = $this->resolveBoards($uid, $boardId, in_array($view, ['boards', 'progress'], true));
		$boardIds = array_keys($boardById);
		$active = $this->loadActiveCards($boardIds, $boardById, $uid, $roles, $today);
		$byId = [];
		foreach ($active as $c) $byId[(int)$c['id']] = $c;

		$envelope = [
			'view' => $view,
			'generatedAt' => $generatedAt,
			'windowDays' => $windowDays,
			'totals' => ['active' => 0, 'mine' => 0, 'overdue' => 0, 'dueSoon' => 0, 'noDate' => 0],
			'groups' => [],
			'horizon' => [],
			'people' => [],
			'peopleTotal' => 0,
			'boards' => [],
			'person' => null,
			'archivedBoardsHidden' => $archivedHidden,
			'boardCount' => count($boards),
			'totalMatching' => 0,
			'truncated' => false,
		];
		/* S5 (FM-SG-02): blocked signal from the same role-scoped load. */
		$blocked = array_values(array_filter($active, static fn (array $c): bool => !empty($c['blocked'])));
		$envelope['blockedCount'] = count($blocked);
		$envelope['blockedCards'] = array_map(static fn (array $c): array => [
			'cardId' => (int)$c['id'], 'title' => (string)$c['title'],
			'boardId' => (int)$c['boardId'], 'boardTitle' => (string)$c['boardTitle'],
			'blockedReason' => $c['blockedReason'] !== null ? mb_substr((string)$c['blockedReason'], 0, 120) : null,
		], array_slice($blocked, 0, 20));

		if ($view === 'progress') {
			$envelope['progress'] = $this->progressRows($boards, $roles, $today);
			$envelope['totalMatching'] = count($envelope['progress']);
			return $envelope;
		}
		if ($view === 'boards') {
			$envelope['boards'] = $this->boardRollups($uid, $boards, $active, $roles);
			$envelope['totals'] = $this->totals($active, $uid, $today);
			$envelope['totalMatching'] = count($active);
			return $envelope;
		}
		if ($view === 'person' && ($personUid === null || $personUid === '')) {
			[$people, $peopleTotal, $truncated] = $this->peopleList($active, $today);
			$envelope['people'] = $people;
			$envelope['peopleTotal'] = $peopleTotal;
			$envelope['totals'] = $this->totals($active, $uid, $today);
			$envelope['totalMatching'] = count($active);
			$envelope['truncated'] = $truncated;
			return $envelope;
		}
		// my / person drilldown
		$subjectUid = $view === 'person' ? (string)$personUid : $uid;
		$subject = array_values(array_filter($active, static fn ($c) => in_array($subjectUid, $c['assignees'], true)));
		[$groups, $returned] = $this->groups($subject, $today);
		$envelope['groups'] = $groups;
		$envelope['horizon'] = $this->horizon($subject, $today, $windowDays);
		$envelope['totals'] = $this->totals($subject, $uid, $today);
		$envelope['totalMatching'] = count($subject);
		$envelope['truncated'] = count($subject) > $returned;
		if ($view === 'person') {
			$envelope['person'] = $this->personHeader($subjectUid, $subject, $today);
		}
		return $envelope;
	}

	/** @return array{0:list<mixed>,1:int,2:array<int,mixed>,3:array<int,?string>} boards, archivedHidden, boardById, roles (boards mode only) */
	private function resolveBoards(string $uid, ?int $boardId, bool $withRoles): array {
		$all = $this->perms->boardsForUser($uid);
		if ($boardId !== null) {
			$all = array_values(array_filter($all, static fn ($b) => (int)$b->getId() === $boardId));
		}
		$kept = [];
		$archivedHidden = 0;
		foreach ($all as $b) {
			if (BoardService::flag($b, BoardService::FLAG_ARCHIVED)) { $archivedHidden++; continue; }
			$kept[] = $b;
		}
		$byId = [];
		$roles = [];
		foreach ($kept as $b) {
			$byId[(int)$b->getId()] = $b;
			if ($withRoles) $roles[(int)$b->getId()] = $this->perms->effectiveRole($uid, $b);
		}
		return [$kept, $archivedHidden, $byId, $roles];
	}

	/**
	 * Batched load (≤7 queries: cards, columns, assignees, labels,
	 * checklist counts, booked sums, links) → active-card internals.
	 * @param array<int,mixed> $boardById @param array<int,?string> $roles
	 * @return list<array<string,mixed>>
	 */
	private function loadActiveCards(array $boardIds, array $boardById, string $uid, array $roles, string $today): array {
		if ($boardIds === []) return [];
		$cardRows = $this->cards->findByBoards($boardIds);
		$colRows = $this->columns->findByBoards($boardIds);
		$colById = [];
		$this->colById = [];
		$firstNonDone = [];
		foreach ($colRows as $col) {
			$colById[(int)$col->getId()] = $col;
			$bid = (int)$col->getBoardId();
			if ((int)$col->getIsDone() === 0 && !isset($firstNonDone[$bid])) $firstNonDone[$bid] = (int)$col->getId();
		}
		$this->colById = $colById;
		$activeRows = [];
		foreach ($cardRows as $card) {
			if (!isset($boardById[(int)$card->getBoardId()])) continue;
			$col = $colById[(int)$card->getColumnId()] ?? null;
			if ($col !== null && (int)$col->getIsDone() === 1) continue;
			if ($col !== null && (int)$col->getBoardId() !== (int)$card->getBoardId()) continue;
			$activeRows[] = $card;
		}
		if ($activeRows === []) return [];
		$cardIds = array_map(static fn ($c) => (int)$c->getId(), $activeRows);
		$assigneeMap = [];
		foreach ($this->assignees->findByCardIds($cardIds) as $a) $assigneeMap[(int)$a->getCardId()][] = (string)$a->getUid();
		$labelMap = [];
		foreach ($this->cardLabels->findByCardIds($cardIds) as $l) $labelMap[(int)$l->getCardId()][] = (int)$l->getLabelId();
		$checklistMap = $this->checkitems->countsByCardIds($cardIds);
		$bookedMap = $this->bookings->sumsByCardIds($cardIds);
		$linkMap = [];
		$availCache = [];
		foreach ($this->links->findByCardIds($cardIds) as $link) {
			$cid = (int)$link->getCardId();
			$app = (string)$link->getTargetApp();
			if (!array_key_exists($app, $availCache)) $availCache[$app] = $this->linkService->siblingAvailableFor($app, $uid);
			$linkMap[$cid][] = ['targetApp' => $app, 'targetType' => (string)$link->getTargetType(), 'targetId' => (string)$link->getTargetId(), 'available' => $availCache[$app]];
		}
		$out = [];
		foreach ($activeRows as $card) {
			$cid = (int)$card->getId();
			$bid = (int)$card->getBoardId();
			$col = $colById[(int)$card->getColumnId()] ?? null;
			$board = $boardById[$bid] ?? null;
			$assignees = $assigneeMap[$cid] ?? [];
			$checklist = $checklistMap[$cid] ?? ['done' => 0, 'total' => 0];
			$booked = $bookedMap[$cid] ?? 0;
			$allLinks = $linkMap[$cid] ?? [];
			$role = $roles[$bid] ?? null;
			$viewerManager = $role !== null && PermissionService::rank((string)$role) >= PermissionService::rank('manager');
			$norm = [
				'assignees' => $assignees, 'dueAt' => $card->getDueAt(), 'startAt' => $card->getStartAt(),
				'updatedAt' => (string)$card->getUpdatedAt(), 'estMinutes' => $card->getEstMinutes(),
				'bookedMinutes' => $booked, 'checklist' => $checklist,
			];
			$signals = self::computeSignals($norm, $today, $col !== null && (int)$col->getId() === ($firstNonDone[$bid] ?? -1), $viewerManager, $uid);
			$out[] = [
				'id' => $cid, 'boardId' => $bid,
				'boardTitle' => $board !== null ? (string)$board->getTitle() : '',
				'columnId' => (int)$card->getColumnId(),
				'columnTitle' => $col !== null ? (string)$col->getTitle() : '',
				'isDoneColumn' => false,
				'title' => (string)$card->getTitle(),
				'blocked' => (int)$card->getBlocked() === 1, 'blockedReason' => $card->getBlockedReason(),
				'startAt' => $card->getStartAt(), 'dueAt' => $card->getDueAt(),
				'estMinutes' => $card->getEstMinutes(), 'bookedMinutes' => $booked,
				'checklist' => $checklist, 'assignees' => $assignees,
				'labelIds' => $labelMap[$cid] ?? [],
				'signals' => $signals,
				'links' => array_slice($allLinks, 0, self::LINKS_CAP),
				'linksOverflow' => max(0, count($allLinks) - self::LINKS_CAP),
				'_updatedAt' => (string)$card->getUpdatedAt(), '_boardIdRef' => $bid,
			];
		}
		return $out;
	}

	/**
	 * S6 (FM-SV-03): manager progress per board. Reuses the two batch reads
	 * (cards + columns) from the request's board set, so the query count does
	 * not grow with the number of boards. Definitions are fixed by the spec:
	 * done = card in a column rendered as done (isDone OR the legacy title
	 * rule); overdue = not done AND due_at < today; blocked = flag set;
	 * wipBreaches = columns where count > wipLimit; donePercent rounds.
	 *
	 * @param list<\OCA\PlanCheck\Db\Board> $boards
	 * @param array<int,?string> $roles
	 * @return list<array{boardId:int,title:string,cards:int,done:int,overdue:int,blocked:int,wipBreaches:int,donePercent:int}>
	 */
	private function progressRows(array $boards, array $roles, string $today): array {
		$managed = [];
		foreach ($boards as $b) {
			$role = $roles[(int)$b->getId()] ?? null;
			if ($role !== null && PermissionService::rank((string)$role) >= PermissionService::rank('manager')) $managed[(int)$b->getId()] = $b;
		}
		if ($managed === []) return [];
		$boardIds = array_keys($managed);
		$cardRows = $this->cards->findByBoards($boardIds);
		$colRows = $this->columns->findByBoards($boardIds);
		$doneCol = []; $wipLimit = []; $colCount = [];
		foreach ($colRows as $col) {
			$cid = (int)$col->getId();
			$doneCol[$cid] = (int)$col->getIsDone() === 1 || preg_match('/done|finished|complete|completed|erledigt|fertig|abgeschlossen/i', (string)$col->getTitle()) === 1;
			$wipLimit[$cid] = $col->getWipLimit();
		}
		$per = [];
		foreach ($boardIds as $bid) $per[$bid] = ['cards' => 0, 'done' => 0, 'overdue' => 0, 'blocked' => 0];
		foreach ($cardRows as $card) {
			$bid = (int)$card->getBoardId(); if (!isset($per[$bid])) continue;
			$cid = (int)$card->getColumnId();
			$per[$bid]['cards']++;
			$isDone = $doneCol[$cid] ?? false;
			if ($isDone) $per[$bid]['done']++;
			elseif ($card->getDueAt() !== null && substr((string)$card->getDueAt(), 0, 10) < $today) $per[$bid]['overdue']++;
			if ((int)$card->getBlocked() === 1) $per[$bid]['blocked']++;
			$colCount[$cid] = ($colCount[$cid] ?? 0) + 1;
		}
		$breaches = [];
		foreach ($colCount as $cid => $count) {
			if ($wipLimit[$cid] !== null && $count > (int)$wipLimit[$cid]) {
				$bid = 0;
				foreach ($colRows as $col) { if ((int)$col->getId() === $cid) { $bid = (int)$col->getBoardId(); break; } }
				$breaches[$bid] = ($breaches[$bid] ?? 0) + 1;
			}
		}
		$out = [];
		foreach ($managed as $bid => $board) {
			$row = $per[$bid];
			$out[] = [
				'boardId' => $bid, 'title' => (string)$board->getTitle(),
				'cards' => $row['cards'], 'done' => $row['done'], 'overdue' => $row['overdue'],
				'blocked' => $row['blocked'], 'wipBreaches' => $breaches[$bid] ?? 0,
				'donePercent' => $row['cards'] > 0 ? (int)round($row['done'] * 100 / $row['cards']) : 0,
			];
		}
		usort($out, static fn (array $a, array $b): int => ($b['overdue'] <=> $a['overdue']) ?: strcasecmp($a['title'], $b['title']));
		return array_slice($out, 0, 50);
	}

	/** Public DTO strip (drops internal sort keys). */
	private static function dto(array $c): array {
		unset($c['_updatedAt'], $c['_boardIdRef']);
		return $c;
	}

	/** @param list<array<string,mixed>> $subject @return array{0:list<array<string,mixed>>,1:int} groups + returned count */
	private function groups(array $subject, string $today): array {
		$bucket = array_fill_keys(self::GROUP_ORDER, []);
		foreach ($subject as $c) $bucket[self::groupKey($c, $today)][] = $c;
		$groups = [];
		$budget = self::CARD_CAP;
		$returned = 0;
		foreach (self::GROUP_ORDER as $key) {
			$items = $bucket[$key];
			usort($items, static function ($a, $b) {
				$da = (string)($a['dueAt'] ?? '');
				$db = (string)($b['dueAt'] ?? '');
				if (($a['dueAt'] === null) !== ($b['dueAt'] === null)) return $a['dueAt'] === null ? 1 : -1;
				if ($da !== $db) return strcmp($da, $db);
				$ua = (string)$a['_updatedAt'];
				$ub = (string)$b['_updatedAt'];
				if ($ua !== $ub) return strcmp($ua, $ub);
				return (int)$a['id'] <=> (int)$b['id'];
			});
			$shown = array_slice($items, 0, max(0, $budget));
			$budget -= count($shown);
			$returned += count($shown);
			$groups[] = ['key' => $key, 'count' => count($items), 'cards' => array_map([self::class, 'dto'], $shown)];
		}
		return [$groups, $returned];
	}

	/**
	 * Plan horizon (FM-OV-05): server-bucketed by calendar day so clients
	 * never recompute dates/signals (NN-OV-05). Overdue first; then the
	 * bucket date (due if set, else start) inside the rolling window.
	 * @param list<array<string,mixed>> $subject @return list<array<string,mixed>>
	 */
	private function horizon(array $subject, string $today, int $windowDays): array {
		$end = self::plusDays($today, max(0, $windowDays - 1));
		$buckets = [];
		foreach ($subject as $c) {
			$due = $c['dueAt'] !== null ? substr((string)$c['dueAt'], 0, 10) : null;
			$start = $c['startAt'] !== null ? substr((string)$c['startAt'], 0, 10) : null;
			if ($due === null && $start === null) continue;
			if ($due !== null && $due < $today) {
				$key = 'overdue';
			} else {
				$bucketDate = $due ?? $start;
				// Interval intersection: [start ?? due, due ?? start] ∩ window.
				$lo = $start ?? $due;
				$hi = $due ?? $start;
				if ($hi === null || $lo === null || $hi < $today || ($start !== null && $lo > $end)) continue;
				if ($bucketDate === null || $bucketDate < $today || $bucketDate > $end) continue;
				$key = $bucketDate;
			}
			$buckets[$key][] = $c;
		}
		if ($buckets === []) return [];
		$keys = array_keys($buckets);
		usort($keys, static fn ($a, $b) => $a === 'overdue' ? -1 : ($b === 'overdue' ? 1 : strcmp((string)$a, (string)$b)));
		$out = [];
		$budget = self::CARD_CAP;
		foreach ($keys as $key) {
			$items = $buckets[$key];
			usort($items, static function ($a, $b) {
				$da = (string)($a['dueAt'] ?? $a['startAt'] ?? '');
				$db = (string)($b['dueAt'] ?? $b['startAt'] ?? '');
				if ($da !== $db) return strcmp($da, $db);
				$ua = (string)$a['_updatedAt'];
				$ub = (string)$b['_updatedAt'];
				if ($ua !== $ub) return strcmp($ua, $ub);
				return (int)$a['id'] <=> (int)$b['id'];
			});
			$shown = array_slice($items, 0, max(0, $budget));
			$budget -= count($shown);
			$out[] = [
				'key' => $key,
				'date' => $key === 'overdue' ? null : $key,
				'count' => count($items),
				'cards' => array_map([self::class, 'dto'], $shown),
			];
		}
		return $out;
	}

	/** @param list<array<string,mixed>> $set */
	private function totals(array $set, string $uid, string $today): array {
		$soonEnd = self::plusDays($today, self::DUE_SOON_DAYS);
		$t = ['active' => count($set), 'mine' => 0, 'overdue' => 0, 'dueSoon' => 0, 'noDate' => 0];
		foreach ($set as $c) {
			if (in_array($uid, $c['assignees'], true)) $t['mine']++;
			$due = $c['dueAt'] !== null ? substr((string)$c['dueAt'], 0, 10) : null;
			if ($due !== null && $due < $today) $t['overdue']++;
			if ($due !== null && $due >= $today && $due <= $soonEnd) $t['dueSoon']++;
			if ($due === null) $t['noDate']++;
		}
		return $t;
	}

	private function displayName(string $uid): string {
		try {
			$u = $this->users->get($uid);
			$name = $u !== null ? trim((string)$u->getDisplayName()) : '';
			return $name !== '' ? $name : $uid;
		} catch (\Throwable) {
			return $uid;
		}
	}

	/** @param list<array<string,mixed>> $subject */
	private function personHeader(string $personUid, array $subject, string $today): array {
		// No-oracle (TH-OV-01/AC-3.2): resolve the display name only when the
		// person actually has scoped cards in the caller's boards. An existent
		// user with zero scoped cards must be indistinguishable from an
		// unknown uid (both echo the supplied uid, totals 0).
		$name = $subject === [] ? $personUid : $this->displayName($personUid);
		$p = ['uid' => $personUid, 'displayName' => $name] + $this->totals($subject, $personUid, $today);
		$p['overload'] = (int)$p['active'] > self::OVERLOAD_ACTIVE;
		[$est, $booked, $hasEst] = $this->estSums($subject);
		if ($hasEst) { $p['estMinutesSum'] = $est; $p['bookedMinutesSum'] = $booked; }
		unset($p['mine']);
		return $p;
	}

	/** @param list<array<string,mixed>> $cards @return array{0:int,1:int,2:bool} est sum, booked sum (est cards only), any est */
	private function estSums(array $cards): array {
		$est = 0; $booked = 0; $has = false;
		foreach ($cards as $c) {
			if (($c['estMinutes'] ?? null) !== null && (int)$c['estMinutes'] > 0) {
				$has = true;
				$est += (int)$c['estMinutes'];
				$booked += (int)$c['bookedMinutes'];
			}
		}
		return [$est, $booked, $has];
	}

	/**
	 * @param list<array<string,mixed>> $active
	 * @return array{0:list<array<string,mixed>>,1:int,2:bool} people (≤cap, sorted), distinct total, truncated
	 */
	private function peopleList(array $active, string $today): array {
		$soonEnd = self::plusDays($today, self::DUE_SOON_DAYS);
		$agg = [];
		foreach ($active as $c) {
			$due = $c['dueAt'] !== null ? substr((string)$c['dueAt'], 0, 10) : null;
			foreach ($c['assignees'] as $puid) {
				$a = $agg[$puid] ??= ['uid' => $puid, 'active' => 0, 'overdue' => 0, 'dueSoon' => 0, 'noDate' => 0, '_cards' => []];
				$a['active']++;
				if ($due !== null && $due < $today) $a['overdue']++;
				if ($due !== null && $due >= $today && $due <= $soonEnd) $a['dueSoon']++;
				if ($due === null) $a['noDate']++;
				$a['_cards'][] = $c;
				$agg[$puid] = $a;
			}
		}
		$people = [];
		foreach ($agg as $puid => $a) {
			$p = ['uid' => $puid, 'displayName' => $this->displayName($puid), 'active' => $a['active'], 'overdue' => $a['overdue'], 'dueSoon' => $a['dueSoon'], 'noDate' => $a['noDate'], 'overload' => $a['active'] > self::OVERLOAD_ACTIVE];
			[$est, $booked, $has] = $this->estSums($a['_cards']);
			if ($has) { $p['estMinutesSum'] = $est; $p['bookedMinutesSum'] = $booked; }
			$people[] = $p;
		}
		usort($people, static function ($a, $b) {
			if ($a['overdue'] !== $b['overdue']) return $b['overdue'] <=> $a['overdue'];
			if ($a['active'] !== $b['active']) return $b['active'] <=> $a['active'];
			return strcmp((string)$a['displayName'], (string)$b['displayName']);
		});
		$truncated = count($people) > self::PEOPLE_CAP;
		return [array_slice($people, 0, self::PEOPLE_CAP), count($people), $truncated];
	}

	/**
	 * @param list<mixed> $boards @param list<array<string,mixed>> $active @param array<int,?string> $roles
	 * @return list<array<string,mixed>>
	 */
	private function boardRollups(string $uid, array $boards, array $active, array $roles): array {
		$byBoard = [];
		foreach ($active as $c) $byBoard[(int)$c['boardId']][] = $c;
		$sorted = $boards;
		usort($sorted, static fn ($a, $b) => strcmp((string)$a->getTitle(), (string)$b->getTitle()) ?: ((int)$a->getId() <=> (int)$b->getId()));
		$out = [];
		foreach ($sorted as $board) {
			$bid = (int)$board->getId();
			$set = $byBoard[$bid] ?? [];
			$t = $this->totals($set, $uid, $this->time->getDateTime()->format('Y-m-d'));
			$row = [
				'boardId' => $bid, 'title' => (string)$board->getTitle(),
				'role' => $roles[$bid] ?? null,
				'active' => $t['active'], 'mine' => $t['mine'], 'overdue' => $t['overdue'], 'dueSoon' => $t['dueSoon'],
			];
			$role = (string)($roles[$bid] ?? '');
			if (PermissionService::rank($role) >= PermissionService::rank('manager')) {
				$un = 0;
				foreach ($set as $c) if ($c['assignees'] === []) $un++;
				$row['unassigned'] = $un;
			}
			// WIP breaches: active (non-done-column) count per column > limit.
			$perCol = [];
			foreach ($set as $c) $perCol[(int)$c['columnId']][] = $c;
			$breaches = [];
			foreach ($this->colById as $col) {
				if ((int)$col->getBoardId() !== $bid) continue;
				$limit = $col->getWipLimit();
				if ($limit !== null && (int)$col->getIsDone() === 0 && count($perCol[(int)$col->getId()] ?? []) > (int)$limit) {
					$breaches[] = (string)$col->getTitle();
				}
			}
			$row['wipBreaches'] = $breaches;
			[$est, $booked, $has] = $this->estSums($set);
			if ($has) { $row['estMinutesSum'] = $est; $row['bookedMinutesSum'] = $booked; }
			$out[] = $row;
		}
		return $out;
	}
}
