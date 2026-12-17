<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\BoardMapper;
use OCA\PlanCheck\Db\BoardShareMapper;
use OCA\PlanCheck\Exception\ForbiddenRoleException;
use OCA\PlanCheck\Exception\NotFoundException;
use OCP\IGroupManager;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Access door + board effective-role resolution (spec §3, MH-01/MH-11).
 *
 * Access door (family standard): Open (any logged-in user) or Restricted
 * (allowlisted users/groups) plus a dedicated App Admin concept
 * (NC admins ∪ configured admin group ∪ configured admin user ids).
 * The door is evaluated BEFORE any board share — a user without door
 * access sees board ids as uniformly not-found.
 *
 * Board roles: owner (implicit, board creator) > manager > editor >
 * viewer. Effective role = max(direct user share, group shares), always
 * re-resolved per request — group membership is never cached across
 * requests (spec §16 EC-03).
 */
class PermissionService
{
	public const ROLE_RANK = ['viewer' => 1, 'editor' => 2, 'manager' => 3, 'owner' => 4];

	public function __construct(
		private readonly IUserSession $userSession,
		private readonly IGroupManager $groupManager,
		private readonly IConfig $config,
		private readonly IUserManager $userManager,
		private readonly BoardMapper $boardMapper,
		private readonly BoardShareMapper $boardShareMapper,
		private readonly ?\OCA\PlanCheck\Agent\AgentContext $agentContext = null,
	) {
	}

	public function currentUid(): ?string
	{
		// Armed agent context (FM-OV-10) wins over any ambient session —
		// an explicit credential beats a cookie.
		if ($this->agentContext !== null && $this->agentContext->isArmed()) {
			return $this->agentContext->uid();
		}
		return $this->userSession->getUser()?->getUID();
	}

	public function isSystemAdmin(string $uid): bool
	{
		return $this->groupManager->isAdmin($uid);
	}

	public function isAppAdmin(string $uid): bool
	{
		$user = $this->userManager->get($uid);
		if ($user !== null && $this->groupManager->isAdmin($uid)) {
			return true;
		}
		if (in_array($uid, $this->jsonList('app_admin_users'), true)) {
			return true;
		}
		$adminGroup = trim((string)$this->config->getAppValue('plancheck', 'app_admin_group', ''));
		return $adminGroup !== '' && $this->groupManager->isInGroup($uid, $adminGroup);
	}

	/** Whole-app door (spec §3.2): Open passes every logged-in user. */
	public function canAccessApp(?string $uid = null): bool
	{
		$uid ??= $this->currentUid();
		if ($uid === null || $this->userManager->get($uid) === null) {
			return false;
		}
		if ($this->isAppAdmin($uid)) {
			return true;
		}
		$mode = (string)$this->config->getAppValue('plancheck', 'access_mode', 'open');
		if ($mode !== 'restricted') {
			return true;
		}
		if (in_array($uid, $this->jsonList('access_allowed_users'), true)) {
			return true;
		}
		foreach ($this->jsonList('access_allowed_groups') as $gid) {
			if ($gid !== '' && $this->groupManager->isInGroup($uid, $gid)) {
				return true;
			}
		}
		return false;
	}

	public function requireAppAccess(?string $uid = null): string
	{
		$uid ??= $this->currentUid();
		if ($uid === null || !$this->canAccessApp($uid)) {
			throw new NotFoundException();
		}
		return $uid;
	}

	public function canManageSettings(?string $uid = null): bool
	{
		$uid ??= $this->currentUid();
		return $uid !== null && $this->isAppAdmin($uid);
	}

	/**
	 * Effective role of $uid on $board, or null when the user has no
	 * access at all (callers turn null into uniform-404, never 403).
	 */
	public function effectiveRole(string $uid, Board $board): ?string
	{
		if ($board->getOwnerUid() === $uid) {
			return 'owner';
		}
		$best = null;
		foreach ($this->boardShareMapper->findByBoard((int)$board->getId()) as $share) {
			$matches = $share->getPtype() === 'user'
				? $share->getParticipantId() === $uid
				: $this->groupManager->isInGroup($uid, $share->getParticipantId());
			if (!$matches) {
				continue;
			}
			$role = $share->getRole();
			if (isset(self::ROLE_RANK[$role]) && ($best === null || self::ROLE_RANK[$role] > self::ROLE_RANK[$best])) {
				$best = $role;
			}
		}
		return $best;
	}

	/**
	 * Load a board the user may see at all. Missing board and access-less
	 * board collapse to the same uniform NotFoundException (NN-02).
	 */
	public function boardOrUniform404(int $boardId, string $uid): Board
	{
		$board = $this->boardMapper->findNotDeleted($boardId);
		if ($board === null || $this->effectiveRole($uid, $board) === null) {
			throw new NotFoundException();
		}
		return $board;
	}

	/** @throws NotFoundException|ForbiddenRoleException */
	public function requireBoardRole(string $uid, Board $board, string $minRole): string
	{
		$role = $this->effectiveRole($uid, $board);
		if ($role === null) {
			throw new NotFoundException();
		}
		if (self::rank($role) < self::rank($minRole)) {
			throw new ForbiddenRoleException();
		}
		return $role;
	}

	public static function rank(string $role): int
	{
		return self::ROLE_RANK[$role] ?? 0;
	}

	public static function maxRole(?string $a, ?string $b): ?string
	{
		if ($a === null) {
			return $b;
		}
		if ($b === null) {
			return $a;
		}
		return self::rank($a) >= self::rank($b) ? $a : $b;
	}

	/** @return list<Board> every non-deleted board visible to $uid */
	public function boardsForUser(string $uid): array
	{
		$boards = [];
		foreach ($this->boardMapper->findByOwner($uid) as $b) {
			$boards[(int)$b->getId()] = $b;
		}
		$participantIds = [['user', $uid]];
		$user = $this->userManager->get($uid);
		if ($user !== null) {
			foreach ($this->groupManager->getUserGroups($user) as $group) {
				$participantIds[] = ['group', $group->getGID()];
			}
		}
		foreach ($participantIds as [$ptype, $pid]) {
			foreach ($this->boardShareMapper->findByParticipant($ptype, $pid) as $share) {
				$bid = (int)$share->getBoardId();
				if (!isset($boards[$bid])) {
					$b = $this->boardMapper->findNotDeleted($bid);
					if ($b !== null) {
						$boards[$bid] = $b;
					}
				}
			}
		}
		return array_values($boards);
	}

	/** @return list<string> */
	private function jsonList(string $key): array
	{
		$raw = (string)$this->config->getAppValue('plancheck', $key, '[]');
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return [];
		}
		return array_values(array_filter(array_map(static fn ($v) => is_string($v) ? $v : '', $decoded), static fn ($v) => $v !== ''));
	}
}
