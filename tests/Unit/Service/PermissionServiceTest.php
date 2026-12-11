<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\BoardMapper;
use OCA\PlanCheck\Db\BoardShare;
use OCA\PlanCheck\Db\BoardShareMapper;
use OCA\PlanCheck\Exception\ForbiddenRoleException;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Service\PermissionService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

final class PermissionServiceTest extends TestCase
{
	private IGroupManager $groups;
	private BoardShareMapper $shares;
	private PermissionService $service;
	private Board $board;

	protected function setUp(): void
	{
		$this->groups = $this->createMock(IGroupManager::class);
		$this->shares = $this->getMockBuilder(BoardShareMapper::class)
			->disableOriginalConstructor()
			->onlyMethods(['findByBoard'])
			->getMock();
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnMap([
			['plancheck', 'app_admin_users', '[]', '[]'],
			['plancheck', 'app_admin_group', '', ''],
			['plancheck', 'access_mode', 'open', 'open'],
			['plancheck', 'access_allowed_users', '[]', '[]'],
			['plancheck', 'access_allowed_groups', '[]', '[]'],
		]);
		$this->service = new PermissionService(
			$this->createMock(IUserSession::class),
			$this->groups,
			$config,
			$users,
			$this->createMock(BoardMapper::class),
			$this->shares,
		);
		$this->board = new Board();
		$this->board->setId(5);
		$this->board->setOwnerUid('owner1');
	}

	private function share(string $ptype, string $participant, string $role): BoardShare
	{
		$s = new BoardShare();
		$s->setBoardId(5);
		$s->setPtype($ptype);
		$s->setParticipantId($participant);
		$s->setRole($role);
		return $s;
	}

	public function testOwnerHasOwnerRoleWithoutShares(): void
	{
		$this->shares->method('findByBoard')->willReturn([]);
		self::assertSame('owner', $this->service->effectiveRole('owner1', $this->board));
	}

	public function testNoShareMeansNullRole(): void
	{
		$this->shares->method('findByBoard')->willReturn([$this->share('user', 'someone', 'editor')]);
		self::assertNull($this->service->effectiveRole('bob', $this->board));
	}

	public function testEffectiveRoleIsMaxOfUserAndGroupShares(): void
	{
		$this->shares->method('findByBoard')->willReturn([
			$this->share('user', 'bob', 'viewer'),
			$this->share('group', 'team', 'editor'),
		]);
		$this->groups->method('isInGroup')->willReturnMap([['bob', 'team', false]]);
		self::assertSame('viewer', $this->service->effectiveRole('bob', $this->board));

		// EC-03: membership is re-resolved per call — joining the group
		// upgrades the effective role without any cached share change.
		$groups2 = $this->createMock(IGroupManager::class);
		$groups2->method('isInGroup')->willReturnMap([['bob', 'team', true]]);
		$service2 = new PermissionService(
			$this->createMock(IUserSession::class),
			$groups2,
			$this->createMock(IConfig::class),
			$this->createMock(IUserManager::class),
			$this->createMock(BoardMapper::class),
			$this->shares,
		);
		self::assertSame('editor', $service2->effectiveRole('bob', $this->board));
	}

	public function testRequireRoleWithoutAnyRoleIsUniform404(): void
	{
		$this->shares->method('findByBoard')->willReturn([]);
		$this->expectException(NotFoundException::class);
		$this->service->requireBoardRole('stranger', $this->board, 'viewer');
	}

	public function testRequireRoleViewerInsufficientIsForbidden(): void
	{
		$this->shares->method('findByBoard')->willReturn([$this->share('user', 'bob', 'viewer')]);
		$this->expectException(ForbiddenRoleException::class);
		$this->service->requireBoardRole('bob', $this->board, 'editor');
	}

	public function testRankAndMaxRoleStatics(): void
	{
		self::assertSame(4, PermissionService::rank('owner'));
		self::assertSame(0, PermissionService::rank('bogus'));
		self::assertSame('manager', PermissionService::maxRole('editor', 'manager'));
		self::assertSame('viewer', PermissionService::maxRole(null, 'viewer'));
	}
}
