<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\ActivityMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Service\BoardVersionService;
use PHPUnit\Framework\TestCase;

/** S8 (FM-DP-01): the version is stable and sensitive to all three aggregates. */
final class BoardVersionServiceTest extends TestCase
{
	private function service(int $maxActivity, int $cards, int $columns): BoardVersionService
	{
		$a = $this->createMock(ActivityMapper::class); $a->method('maxIdForBoard')->willReturn($maxActivity);
		$c = $this->createMock(CardMapper::class); $c->method('countByBoard')->willReturn($cards);
		$col = $this->createMock(ColumnEntityMapper::class); $col->method('countByBoard')->willReturn($columns);
		return new BoardVersionService($a, $c, $col);
	}

	public function testStableAndComponentSensitive(): void
	{
		$v1 = $this->service(10, 5, 2)->version(7);
		self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $v1);
		self::assertSame($v1, $this->service(10, 5, 2)->version(7), 'same aggregates, same version');
		self::assertNotSame($v1, $this->service(11, 5, 2)->version(7), 'activity changes it');
		self::assertNotSame($v1, $this->service(10, 4, 2)->version(7), 'card count changes it (deletions)');
		self::assertNotSame($v1, $this->service(10, 5, 3)->version(7), 'column count changes it');
	}
}
