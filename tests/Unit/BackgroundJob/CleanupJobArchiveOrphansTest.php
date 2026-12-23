<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\BackgroundJob;

use OCA\PlanCheck\BackgroundJob\CleanupJob;
use OCA\PlanCheck\Db\ActivityMapper;
use OCA\PlanCheck\Db\CardWatcherMapper;
use OCA\PlanCheck\Db\Attachment;
use OCA\PlanCheck\Db\AttachmentMapper;
use OCA\PlanCheck\Db\GuestTokenMapper; use OCA\PlanCheck\Db\MobileIdemMapper;
use OCA\PlanCheck\Service\ActivityService;
use OCA\PlanCheck\Service\AttachmentService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\IDBConnection;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * EC-07 archive sub-path: archiving a card never stamped its attachments, so
 * the retention purge could never see them. CleanupJob must purge blob + row
 * for attachments whose card was soft-deleted before the cutoff, and must NOT
 * drop the row when the blob delete failed (retry, never orphan the content).
 */
final class CleanupJobArchiveOrphansTest extends TestCase
{
	private function time(): ITimeFactory
	{
		$t = $this->createMock(ITimeFactory::class);
		$t->method('getDateTime')->willReturn(new \DateTime('2027-02-01 00:00:00'));
		return $t;
	}

	private function db(): IDBConnection
	{
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('lt')->willReturn('lt');
		$expr->method('isNotNull')->willReturn('nn');
		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['delete', 'where', 'andWhere'] as $m) {
			$qb->method($m)->willReturnSelf();
		}
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturn('param');
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);
		return $db;
	}

	private function runJob(AttachmentMapper $attachments, AttachmentService $attachSvc): void
	{
		$activity = $this->createMock(ActivityService::class);
		$job = new CleanupJob($this->time(), $activity, $this->createMock(ActivityMapper::class), $this->createMock(MobileIdemMapper::class), $this->createMock(GuestTokenMapper::class), $this->db(), $attachments, $attachSvc, $this->createMock(CardWatcherMapper::class), $this->createMock(\OCA\PlanCheck\Db\CardDepMapper::class), $this->createMock(IUserManager::class), $this->createMock(\Psr\Log\LoggerInterface::class));
		$m = new \ReflectionMethod(CleanupJob::class, 'run');
		$m->setAccessible(true);
		$m->invoke($job, null);
	}

	public function testArchiveOrphanBlobAndRowArePurged(): void
	{
		$att = new Attachment();
		$att->setId(7);
		$attachments = $this->createMock(AttachmentMapper::class);
		$attachments->method('findDeletedBefore')->willReturn([]);
		$attachments->expects($this->once())->method('findOrphanedByDeletedCards')->willReturn([$att]);
		$attachments->expects($this->once())->method('delete')->with($att);

		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('delete');
		$svc = $this->createMock(AttachmentService::class);
		$svc->method('resolveFile')->with($att)->willReturn($file);

		$this->runJob($attachments, $svc);
	}

	public function testFailedBlobDeleteKeepsRowForRetry(): void
	{
		$att = new Attachment();
		$att->setId(8);
		$attachments = $this->createMock(AttachmentMapper::class);
		$attachments->method('findDeletedBefore')->willReturn([]);
		$attachments->method('findOrphanedByDeletedCards')->willReturn([$att]);
		$attachments->expects($this->never())->method('delete');

		$svc = $this->createMock(AttachmentService::class);
		$svc->method('resolveFile')->willThrowException(new \RuntimeException('files unavailable'));

		$this->runJob($attachments, $svc);
	}

	public function testRetentionPrunesIdempotencyAndDeadGuestTokens(): void
	{
		$attachments = $this->createMock(AttachmentMapper::class);
		$attachments->method('findDeletedBefore')->willReturn([]);
		$attachments->method('findOrphanedByDeletedCards')->willReturn([]);
		$activity = $this->createMock(ActivityService::class);
		$activity->expects($this->once())->method('purgeOlderThan');
		$mobile = $this->createMock(MobileIdemMapper::class);
		$mobile->expects($this->once())->method('deleteOlderThan');
		$guest = $this->createMock(GuestTokenMapper::class);
		$guest->expects($this->once())->method('deleteDeadBefore');

		$job = new CleanupJob($this->time(), $activity, $this->createMock(ActivityMapper::class), $mobile, $guest, $this->db(), $attachments, $this->createMock(AttachmentService::class), $this->createMock(CardWatcherMapper::class), $this->createMock(\OCA\PlanCheck\Db\CardDepMapper::class), $this->createMock(IUserManager::class), $this->createMock(\Psr\Log\LoggerInterface::class));
		$m = new \ReflectionMethod(CleanupJob::class, 'run');
		$m->setAccessible(true);
		$m->invoke($job, null);
	}
}
