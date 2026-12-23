<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Service\NotificationService;
use OCA\PlanCheck\Service\PermissionService;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\Notification\INotification;
use OCP\IURLGenerator;
use OCP\Notification\IManager as NotificationManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * NN-09: a user without an effective board role never receives card
 * content; subjects carry at most a 120-char title snippet (SF-03
 * digest budget: >5 events/actor/board/hour are skipped).
 */
final class NotificationServiceTest extends TestCase
{
	private Board $board;
	private Card $card;
	private array $store = [];
	private ?array $subjectParams = null;
	private int $notifyCalls = 0;

	protected function setUp(): void
	{
		$this->board = new Board();
		$this->board->setId(7);
		$this->board->setTitle('Secret board');
		$this->card = new Card();
		$this->card->setId(9);
		$this->card->setTitle(str_repeat('A', 200));
	}

	/** @param (\Closure(string):?string)|null $role @param (\Closure(string):string)|string $optout */
	private function service(mixed $role, mixed $optout = '0'): NotificationService
	{
		$notification = $this->createMock(INotification::class);
		$notification->method('setApp')->willReturn($notification);
		$notification->method('setUser')->willReturn($notification);
		$notification->method('setObject')->willReturn($notification);
		$notification->method('setDateTime')->willReturn($notification);
		$notification->method('setLink')->willReturn($notification);
		$notification->method('setSubject')->willReturnCallback(function (string $subject, array $params) use ($notification) {
			$this->subjectParams = $params;
			return $notification;
		});

		$manager = $this->createMock(NotificationManager::class);
		$manager->method('createNotification')->willReturn($notification);
		$manager->method('notify')->willReturnCallback(function () {
			$this->notifyCalls++;
		});

		$perms = $this->getMockBuilder(PermissionService::class)
			->disableOriginalConstructor()
			->onlyMethods(['effectiveRole'])
			->getMock();
		$perms->method('effectiveRole')->willReturnCallback(static function (string $uid) use ($role): ?string {
			return $role instanceof \Closure ? $role($uid) : $role;
		});

		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(static function (string $uid) use ($optout): string {
			return $optout instanceof \Closure ? $optout($uid) : $optout;
		});

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(function (string $key) {
			return $this->store[$key] ?? null;
		});
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value) {
			$this->store[$key] = $value;
			return true;
		});
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturn('http://localhost/board');

		return new NotificationService($manager, $perms, $config, $cacheFactory, $url, $this->createMock(LoggerInterface::class));
	}

	public function testRecipientWithoutBoardRoleGetsNoNotification(): void
	{
		$svc = $this->service(null);
		self::assertFalse($svc->cardAssigned($this->board, $this->card, 'alice', 'mallory'));
		self::assertSame(0, $this->notifyCalls);
		self::assertNull($this->subjectParams);
	}

	public function testSubjectTitleSnippetTruncatedTo120Chars(): void
	{
		$svc = $this->service('viewer');
		self::assertTrue($svc->cardAssigned($this->board, $this->card, 'alice', 'bob'));
		self::assertSame(1, $this->notifyCalls);
		self::assertIsArray($this->subjectParams);
		self::assertSame(120, mb_strlen((string)$this->subjectParams['cardTitle']));
	}

	public function testSelfAssignmentSkipped(): void
	{
		$svc = $this->service('owner');
		self::assertFalse($svc->cardAssigned($this->board, $this->card, 'alice', 'alice'));
		self::assertSame(0, $this->notifyCalls);
	}

	public function testOptedOutRecipientSkipped(): void
	{
		$svc = $this->service('viewer', '1');
		self::assertFalse($svc->cardAssigned($this->board, $this->card, 'alice', 'bob'));
		self::assertSame(0, $this->notifyCalls);
	}

	public function testDigestBudgetStopsAfterFivePerActorBoardHour(): void
	{
		$svc = $this->service('viewer');
		$results = [];
		for ($i = 1; $i <= 6; $i++) {
			$results[] = $svc->cardAssigned($this->board, $this->card, 'alice', 'bob');
		}
		self::assertSame([true, true, true, true, true, false], $results);
		self::assertSame(5, $this->notifyCalls);
	}

	public function testWatcherFanOutIsBoundedAtFiveHundredWatchers(): void
	{
		$svc = $this->service(
			static fn (string $uid): ?string => $uid === 'roleless' ? null : 'viewer',
			static fn (string $uid): string => $uid === 'opted-out' ? '1' : '0',
		);
		$uids = [];
		for ($i = 0; $i < 500; $i++) {
			$uids[] = 'watcher' . $i;
		}
		$uids[] = 'alice';      // the actor never notifies themselves
		$uids[] = 'opted-out';  // per-member opt-out
		$uids[] = 'roleless';   // no effective board role (NN-09)
		$svc->watcherEvent($this->board, $this->card, 'alice', 'card_moved', $uids);
		self::assertSame(500, $this->notifyCalls, 'exactly one notification per eligible watcher');
		// A repeated event is fully deduped per recipient/card/subject/hour:
		// the fan-out never grows with repeated moves.
		$svc->watcherEvent($this->board, $this->card, 'alice', 'card_moved', $uids);
		self::assertSame(500, $this->notifyCalls, 'repeat is deduped, not re-fanned');
	}

	public function testWatcherFanOutExcludesActorAndDedupesPerHour(): void
	{
		$svc = $this->service('viewer');
		$svc->watcherEvent($this->board, $this->card, 'alice', 'card_moved', ['alice', 'bob']);
		$svc->watcherEvent($this->board, $this->card, 'alice', 'card_moved', ['bob']);
		// alice is the actor; bob's second move falls inside the 1h dedupe.
		self::assertSame(1, $this->notifyCalls);
	}
}
