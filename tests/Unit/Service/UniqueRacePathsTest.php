<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\BoardMapper;
use OCA\PlanCheck\Db\BoardShare;
use OCA\PlanCheck\Db\BoardShareMapper;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\CardDep;
use OCA\PlanCheck\Db\CardDepMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\CardWatcherMapper;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\GuestToken;
use OCA\PlanCheck\Db\GuestTokenMapper;
use OCA\PlanCheck\Db\Link;
use OCA\PlanCheck\Db\LinkMapper;
use OCA\PlanCheck\Db\SavedView;
use OCA\PlanCheck\Db\SavedViewMapper;
use OCA\PlanCheck\Service\ActivityService;
use OCA\PlanCheck\Service\BoardService;
use OCA\PlanCheck\Service\DependencyService;
use OCA\PlanCheck\Service\GuestTokenService;
use OCA\PlanCheck\Service\LicenseService;
use OCA\PlanCheck\Service\LinkService;
use OCA\PlanCheck\Service\PermissionService;
use OCA\PlanCheck\Service\SavedViewService;
use OCA\PlanCheck\Service\WatcherService;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\DbError;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

/**
 * UNIQUE-index races: two requests past the same pre-check must converge on a
 * friendly outcome, never an opaque 500 (db-standards gate
 * unique_index_write_no_conflict_path).
 */
final class UniqueRacePathsTest extends TestCase
{
	private function uniqueViolation(): DbException
	{
		$e = $this->createMock(DbException::class);
		$e->method('getReason')->willReturn(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		return $e;
	}

	private function fixedTime(): ITimeFactory
	{
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-10 10:00:00', new \DateTimeZone('UTC')));
		return $time;
	}

	public function testDbErrorDetectsDirectAndNestedUniqueViolationsOnly(): void
	{
		self::assertTrue(DbError::isUniqueConstraint($this->uniqueViolation()));
		self::assertTrue(DbError::isUniqueConstraint(new \RuntimeException('wrapped', 0, $this->uniqueViolation())));
		self::assertFalse(DbError::isUniqueConstraint(new \RuntimeException('plain')));
		$other = $this->createMock(DbException::class);
		$other->method('getReason')->willReturn(42);
		self::assertFalse(DbError::isUniqueConstraint($other));
	}

	public function testGuestTokenCollisionMintsOnceThenSucceeds(): void
	{
		$mapper = $this->getMockBuilder(GuestTokenMapper::class)
			->disableOriginalConstructor()
			->onlyMethods(['insert'])
			->getMock();
		$calls = 0;
		$mapper->method('insert')->willReturnCallback(function (GuestToken $t) use (&$calls): GuestToken {
			if ($calls++ === 0) {
				throw $this->uniqueViolation();
			}
			return $t;
		});
		$license = $this->createMock(LicenseService::class);
		$license->method('canUseGuestPortal')->willReturn(true);
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn('1');
		$activity = $this->createMock(ActivityService::class);
		$activity->expects(self::once())->method('record');
		$service = new GuestTokenService($mapper, $license, $config, $this->fixedTime(), $this->createMock(PermissionService::class), $activity);
		$board = new Board();
		$board->setId(9);

		$result = $service->create($board, 'alice', 'Partner view');
		self::assertSame(43, strlen($result['plain']));
		self::assertSame(2, $calls);
	}

	public function testLinkServiceDuplicateReturnsExistingWithoutDoubleActivity(): void
	{
		$card = new Card();
		$card->setId(7);
		$board = new Board();
		$board->setId(3);
		$existing = new Link();
		$existing->setId(11);
		$existing->setCardId(7);
		$existing->setTargetApp('projectcheck');
		$existing->setTargetType('project');
		$existing->setTargetId('42');

		$mapper = $this->createMock(LinkMapper::class);
		$reads = 0;
		$mapper->method('findByCard')->willReturnCallback(function () use (&$reads, $existing): array {
			return $reads++ === 0 ? [] : [$existing];
		});
		$mapper->method('insert')->willThrowException($this->uniqueViolation());
		$user = $this->createMock(IUser::class);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($user);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$activity = $this->createMock(ActivityService::class);
		$activity->expects(self::never())->method('record');
		$service = new LinkService($mapper, $apps, $users, $activity, $this->fixedTime());

		$link = $service->create($card, $board, 'alice', 'projectcheck', 'project', '42');
		self::assertSame(11, (int)$link->getId());
	}

	public function testBoardShareRaceConvergesOnWinnerRow(): void
	{
		$board = new Board();
		$board->setId(5);
		$existing = new BoardShare();
		$existing->setId(30);
		$existing->setRole('viewer');

		$shares = $this->createMock(BoardShareMapper::class);
		$reads = 0;
		$shares->method('findOne')->willReturnCallback(function () use (&$reads, $existing) {
			return $reads++ === 0 ? null : $existing;
		});
		$shares->method('findByBoard')->willReturn([]);
		$shares->method('insert')->willThrowException($this->uniqueViolation());
		$shares->method('update')->willReturnCallback(static fn (BoardShare $s): BoardShare => $s);
		$user = $this->createMock(IUser::class);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($user);
		$activity = $this->createMock(ActivityService::class);
		$activity->expects(self::once())->method('record')->with(self::anything(), null, 'alice', 'share_updated', self::anything());
		$service = new BoardService(
			$this->createMock(BoardMapper::class),
			$shares,
			$this->createMock(ColumnEntityMapper::class),
			$this->createMock(CardMapper::class),
			$this->createMock(PermissionService::class),
			$activity,
			$this->createMock(LicenseService::class),
			$users,
			$this->createMock(IGroupManager::class),
			$this->createMock(IConfig::class),
			$this->fixedTime(),
			$this->createMock(IDBConnection::class),
			$this->createMock(ILockingProvider::class),
		);

		$share = $service->share($board, 'alice', 'owner', 'user', 'bob', 'editor');
		self::assertSame('editor', $share->getRole());
		self::assertSame(30, (int)$share->getId());
	}

	public function testSavedViewInsertRaceKeepsTheFriendlyNameError(): void
	{
		$mapper = $this->createMock(SavedViewMapper::class);
		$mapper->method('findByName')->willReturn(null);
		$mapper->method('insert')->willThrowException($this->uniqueViolation());
		$perms = $this->createMock(PermissionService::class);
		$service = new SavedViewService($mapper, $perms);
		try {
			$service->create('alice', 'Bugs', null, []);
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(['name' => 'view_name_taken'], $e->getErrors());
		}
	}

	public function testSavedViewRenameRaceKeepsTheFriendlyNameError(): void
	{
		$view = new SavedView();
		$view->setId(3);
		$view->setUid('alice');
		$view->setName('Old');
		$mapper = $this->createMock(SavedViewMapper::class);
		$mapper->method('findOwned')->willReturn($view);
		$mapper->method('findByName')->willReturn(null);
		$mapper->method('update')->willThrowException($this->uniqueViolation());
		$service = new SavedViewService($mapper, $this->createMock(PermissionService::class));
		try {
			$service->update('alice', 3, ['name' => 'New']);
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(['name' => 'view_name_taken'], $e->getErrors());
		}
	}

	public function testWatcherInsertRaceIsIdempotentButOtherErrorsSurface(): void
	{
		$card = new Card();
		$card->setId(7);
		$watchers = $this->createMock(CardWatcherMapper::class);
		$watchers->method('isWatching')->willReturn(false);
		$watchers->method('countByCard')->willReturn(2);
		$watchers->method('insert')->willThrowException($this->uniqueViolation());
		$out = (new WatcherService($watchers))->watch($card, 'alice');
		self::assertSame(['watching' => true, 'watcherCount' => 2], $out);

		$broken = $this->createMock(CardWatcherMapper::class);
		$broken->method('isWatching')->willReturn(false);
		$broken->method('insert')->willThrowException(new \RuntimeException('disk gone'));
		$this->expectException(\RuntimeException::class);
		(new WatcherService($broken))->watch($card, 'alice');
	}

	public function testDependencyInsertRaceConvergesOnlyOnUniqueViolation(): void
	{
		$existing = new CardDep();
		$existing->setId(11);
		$deps = $this->createMock(CardDepMapper::class);
		$reads = 0;
		$deps->method('findPair')->willReturnCallback(function () use (&$reads, $existing) {
			return $reads++ === 0 ? null : $existing;
		});
		$deps->method('adjacencyByBoard')->willReturn([]);
		$deps->method('insert')->willThrowException($this->uniqueViolation());
		$cards = $this->createMock(CardMapper::class);
		$cards->method('findActive')->willReturnCallback(function (int $id): Card {
			$c = new Card();
			$c->setId($id);
			$c->setBoardId(5);
			return $c;
		});
		$perms = $this->createMock(PermissionService::class);
		$board = new Board();
		$board->setId(5);
		$perms->method('boardOrUniform404')->willReturn($board);
		$activity = $this->createMock(ActivityService::class);
		$activity->expects(self::never())->method('record');
		$service = new DependencyService($deps, $cards, $perms, $activity, $this->fixedTime());
		self::assertSame(11, (int)$service->add(5, 1, 'alice', 2, null)->getId());

		$brokenDeps = $this->createMock(CardDepMapper::class);
		$brokenDeps->method('findPair')->willReturn(null);
		$brokenDeps->method('adjacencyByBoard')->willReturn([]);
		$brokenDeps->method('insert')->willThrowException(new \RuntimeException('disk gone'));
		$broken = new DependencyService($brokenDeps, $cards, $perms, $activity, $this->fixedTime());
		$this->expectException(\RuntimeException::class);
		$broken->add(5, 1, 'alice', 2, null);
	}
}
