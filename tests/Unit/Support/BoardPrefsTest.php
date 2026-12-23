<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Support;

use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\BoardPrefs;
use PHPUnit\Framework\TestCase;

/** S7 (FM-PV-03): bounded personal board preferences. */
final class BoardPrefsTest extends TestCase
{
	public function testPruneDropsUnknownAndInvalidEntries(): void
	{
		$stored = [
			'5' => ['collapsed' => [7, '8', 7, -1]],
			'x' => ['collapsed' => [1]],
			'6' => ['other' => [1]],
			'7' => ['collapsed' => 'nope'],
			'0' => ['collapsed' => [1]],
		];
		self::assertSame(['5' => ['collapsed' => [7, 8]]], BoardPrefs::prune($stored));
		self::assertSame([], BoardPrefs::prune('not json'));
		self::assertSame([], BoardPrefs::prune(null));
	}

	public function testValidateAcceptsNumericKeysAndDedupes(): void
	{
		self::assertSame(['5' => ['collapsed' => [7, 8]]], BoardPrefs::validate(['5' => ['collapsed' => ['7', 8, 7]]]));
		self::assertSame([], BoardPrefs::validate([]));
	}

	public function testValidateRejectsUnknownEntryKey(): void
	{
		$this->expectException(ValidationException::class);
		BoardPrefs::validate(['5' => ['open' => [1]]]);
	}

	public function testValidateRejectsTooManyIds(): void
	{
		$this->expectException(ValidationException::class);
		BoardPrefs::validate(['5' => ['collapsed' => range(1, BoardPrefs::MAX_IDS + 1)]]);
	}

	public function testValidateRejectsTooManyBoards(): void
	{
		$map = [];
		for ($i = 1; $i <= BoardPrefs::MAX_BOARDS + 1; $i++) {
			$map[(string)$i] = ['collapsed' => []];
		}
		$this->expectException(ValidationException::class);
		BoardPrefs::validate($map);
	}

	public function testValidateRejectsOversizedPayload(): void
	{
		$map = [];
		for ($b = 1; $b <= BoardPrefs::MAX_BOARDS; $b++) {
			$ids = [];
			for ($i = 0; $i < BoardPrefs::MAX_IDS; $i++) {
				$ids[] = 100000 + $b * 1000 + $i;
			}
			$map[(string)$b] = ['collapsed' => $ids];
		}
		self::assertGreaterThan(BoardPrefs::MAX_BYTES, strlen((string)json_encode($map)));
		$this->expectException(ValidationException::class);
		BoardPrefs::validate($map);
	}

	public function testValidateRejectsNonPositiveIds(): void
	{
		$this->expectException(ValidationException::class);
		BoardPrefs::validate(['5' => ['collapsed' => [0]]]);
	}
}
