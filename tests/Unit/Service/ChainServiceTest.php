<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Activity;
use OCA\PlanCheck\Db\ChainEntry;
use OCA\PlanCheck\Db\ChainEntryMapper;
use OCA\PlanCheck\Service\ChainService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

final class ChainServiceTest extends TestCase
{
	// Golden vectors computed from the canonicalisation rules (i64be ints,
	// u32be length-prefixed strings, sha256(prev_raw || canonical)).
	private const GOLDEN_PAYLOAD_HASH = '201e2341dd77b78a77f574f55d81a5987d5e139b9d814b963d91e97925e4e9d5';
	private const GOLDEN_GENESIS = 'aa05fb5fa36673fe5fd5a3ffdf3823d3d203173a134d17e2ffbb532e803ce3e2';
	private const GOLDEN_ENTRY_HASH = '485824c592ccd8b16eea5cff96a8d9f9331b922dc20558245b8989722f1fa5d3';

	public function testPayloadHashIsKeyOrderIndependent(): void
	{
		self::assertSame(
			ChainService::payloadHash(['title' => 'Hello', 'n' => 1]),
			ChainService::payloadHash(['n' => 1, 'title' => 'Hello'])
		);
	}

	public function testPayloadHashGoldenVector(): void
	{
		self::assertSame(self::GOLDEN_PAYLOAD_HASH, ChainService::payloadHash(['title' => 'Hello', 'n' => 1]));
	}

	public function testGenesisAndEntryHashGoldenVectors(): void
	{
		$genesis = ChainService::genesisHash(7, '2026-12-10T10:00:00Z');
		self::assertSame(self::GOLDEN_GENESIS, $genesis);
		$canonical = ChainService::canonicalEntry([
			'seq' => 1,
			'boardId' => 7,
			'activityId' => 42,
			'actorUid' => 'alice',
			'verb' => 'card_created',
			'payloadHash' => self::GOLDEN_PAYLOAD_HASH,
			'ts' => '2026-12-10T10:00:00Z',
		]);
		self::assertSame(self::GOLDEN_ENTRY_HASH, ChainService::entryHash($genesis, $canonical));
	}

	public function testTamperedPayloadDetectedAtSeq(): void
	{
		$service = $this->makeService([$this->makeEntry(1, 42, ['title' => 'Hello', 'n' => 1])]);
		$loader = static function (int $activityId): ?Activity {
			$a = new Activity();
			$a->setId($activityId);
			$a->setActorUid('alice');
			$a->setVerb('card_created');
			$a->setPayload(json_encode(['title' => 'Tampered', 'n' => 1]));
			return $a;
		};
		$result = $service->verify(7, $loader);
		self::assertFalse($result['ok']);
		self::assertSame(1, $result['brokenAt']);
	}

	public function testIntactEntryVerifies(): void
	{
		$service = $this->makeService([$this->makeEntry(1, 42, ['title' => 'Hello', 'n' => 1])]);
		$loader = static function (int $activityId): ?Activity {
			$a = new Activity();
			$a->setId($activityId);
			$a->setActorUid('alice');
			$a->setVerb('card_created');
			$a->setPayload(json_encode(['title' => 'Hello', 'n' => 1]));
			return $a;
		};
		$result = $service->verify(7, $loader);
		self::assertTrue($result['ok']);
		self::assertNull($result['brokenAt']);
		self::assertSame(1, $result['count']);
	}

	private function makeService(array $entries): ChainService
	{
		$mapper = $this->getMockBuilder(ChainEntryMapper::class)
			->disableOriginalConstructor()
			->onlyMethods(['findByBoard'])
			->getMock();
		$mapper->method('findByBoard')->willReturn($entries);
		return new ChainService(
			$mapper,
			$this->createMock(ILockingProvider::class),
			$this->createMock(ITimeFactory::class),
		);
	}

	private function makeEntry(int $seq, int $activityId, array $payload): ChainEntry
	{
		// Entry created at the fixed UTC second matching the golden vector,
		// so canonical ts derivation in verify() reproduces the same bytes.
		$ts = '2026-12-10T10:00:00Z';
		$payloadHash = ChainService::payloadHash($payload);
		$genesis = ChainService::genesisHash(7, $ts);
		$canonical = ChainService::canonicalEntry([
			'seq' => $seq,
			'boardId' => 7,
			'activityId' => $activityId,
			'actorUid' => 'alice',
			'verb' => 'card_created',
			'payloadHash' => $payloadHash,
			'ts' => $ts,
		]);
		$e = new ChainEntry();
		$e->setBoardId(7);
		$e->setSeq($seq);
		$e->setActivityId($activityId);
		$e->setPrevHash($genesis);
		$e->setPayloadHash($payloadHash);
		$e->setEntryHash(ChainService::entryHash($genesis, $canonical));
		$e->setCreatedAt('2026-12-10 10:00:00');
		return $e;
	}
}
