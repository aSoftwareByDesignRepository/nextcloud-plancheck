<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Activity;
use OCA\PlanCheck\Db\ActivityMapper;
use OCA\PlanCheck\Service\ActivityService;
use OCA\PlanCheck\Service\ChainService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

/**
 * Retention (spec §23): the nightly purge must never preload the whole
 * evidence chain into memory, must skip chain-referenced rows, and must
 * finish the backlog across pages instead of stopping at the first 500.
 */
final class ActivityRetentionTest extends TestCase
{
	private function activity(int $id): Activity
	{
		$a = new Activity();
		$a->setId($id);
		return $a;
	}

	private function service(ActivityMapper $mapper, ChainService $chain): ActivityService
	{
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2027-02-01 00:00:00'));
		return new ActivityService($mapper, $chain, $time);
	}

	public function testSkipsChainedRowsAndKeepsScanningByBoundedPages(): void
	{
		$page1 = [$this->activity(1), $this->activity(2), $this->activity(3)];
		$mapper = $this->createMock(ActivityMapper::class);
		$mapper->method('findOlderThanAfter')->willReturnCallback(
			static fn (string $before, int $after, int $limit): array => $after === 0 ? $page1 : []
		);
		$deleted = [];
		$mapper->method('deleteById')->willReturnCallback(static function (int $id) use (&$deleted): void { $deleted[] = $id; });
		$chain = $this->createMock(ChainService::class);
		$chain->method('activityIdsAmong')->willReturnCallback(
			static fn (array $ids): array => in_array(2, $ids, true) ? [2 => true] : []
		);

		$purged = $this->service($mapper, $chain)->purgeOlderThan('2026-11-01 00:00:00');

		$this->assertSame([1, 3], $deleted, 'only unchained rows are deleted');
		$this->assertSame(2, $purged);
	}

	public function testFinishesBacklogBeyondOnePage(): void
	{
		$first = [];
		for ($i = 1; $i <= 500; $i++) {
			$first[] = $this->activity($i);
		}
		$tail = [$this->activity(501)];
		$mapper = $this->createMock(ActivityMapper::class);
		$mapper->method('findOlderThanAfter')->willReturnCallback(
			static fn (string $before, int $after, int $limit): array => match (true) {
				$after === 0 => $first,
				$after === 500 => $tail,
				default => [],
			}
		);
		$mapper->expects($this->exactly(501))->method('deleteById');
		$chain = $this->createMock(ChainService::class);
		$chain->method('activityIdsAmong')->willReturn([]);

		$this->assertSame(501, $this->service($mapper, $chain)->purgeOlderThan('2026-11-01 00:00:00'));
	}
}
