<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Support;

use OCA\PlanCheck\Support\SourceKeyFactory;
use PHPUnit\Framework\TestCase;

final class SourceKeyFactoryTest extends TestCase
{
	public function testPaddedKeyMatchesFacadePattern(): void
	{
		$key = SourceKeyFactory::forCard(42, 1);
		self::assertSame('plc-card000042-0001', $key);
		self::assertMatchesRegularExpression('/^[a-z0-9-]{8,64}$/', $key);
	}

	public function testSmallestIdsStillSatisfyFacadeMinimumLength(): void
	{
		$key = SourceKeyFactory::forCard(1, 1);
		self::assertSame('plc-card000001-0001', $key);
		self::assertGreaterThanOrEqual(8, strlen($key));
		self::assertMatchesRegularExpression('/^[a-z0-9-]{8,64}$/', $key);
	}

	public function testDistinctSeqProducesDistinctKey(): void
	{
		self::assertNotSame(
			SourceKeyFactory::forCard(7, 1),
			SourceKeyFactory::forCard(7, 2)
		);
	}

	public function testNonPositiveIdsRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		SourceKeyFactory::forCard(0, 1);
	}

	public function testNonPositiveSeqRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		SourceKeyFactory::forCard(1, 0);
	}
}
