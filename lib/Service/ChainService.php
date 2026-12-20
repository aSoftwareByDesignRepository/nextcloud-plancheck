<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Activity;
use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\ChainEntry;
use OCA\PlanCheck\Db\ChainEntryMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;

/**
 * Per-board hash-chained evidence log (tourcheck ChainService pattern,
 * simplified to the board domain): entry_hash = sha256(prev_hash_raw ||
 * canonical), canonical = field-whitelist bytes (i64be ints, u32be
 * length-prefixed strings — no JSON reserialization of rows).
 *
 * Concurrency: named lock plancheck/chain/<boardId> + UNIQUE(board,seq)
 * backstop. The first entry anchors to a genesis hash over board id +
 * timestamp (US-401 AC-3); pre-chain history stays plain activity.
 *
 * Chain writes run inside the mutation transaction; a chain failure
 * fails the mutation (fail-closed, spec §11.4).
 */
class ChainService
{
	private const LOCK_PREFIX = 'plancheck/chain/';

	public function __construct(
		private readonly ChainEntryMapper $chainMapper,
		private readonly ILockingProvider $locking,
		private readonly ITimeFactory $timeFactory,
	) {
	}

	public static function i64be(int $v): string
	{
		return pack('N2', ($v >> 32) & 0xffffffff, $v & 0xffffffff);
	}

	public static function lp(string $s): string
	{
		return pack('N', strlen($s)) . $s;
	}

	/** Canonical payload hash: sha256 over recursively key-sorted JSON. */
	public static function payloadHash(mixed $payload): string
	{
		$json = json_encode(self::sortKeys($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		return hash('sha256', $json === false ? '' : $json);
	}

	private static function sortKeys(mixed $v): mixed
	{
		if (is_array($v)) {
			if (!array_is_list($v)) {
				ksort($v);
			}
			return array_map(static fn (mixed $x): mixed => self::sortKeys($x), $v);
		}
		return $v;
	}

	/**
	 * @param array{seq:int,boardId:int,activityId:int,actorUid:string,verb:string,payloadHash:string,ts:string} $e
	 */
	public static function canonicalEntry(array $e): string
	{
		return self::i64be($e['seq'])
			. self::i64be($e['boardId'])
			. self::i64be($e['activityId'])
			. self::lp($e['actorUid'])
			. self::lp($e['verb'])
			. self::lp($e['payloadHash'])
			. self::lp($e['ts']);
	}

	public static function entryHash(string $prevHashHex, string $canonical): string
	{
		$raw = hex2bin($prevHashHex);
		return hash('sha256', ($raw === false ? '' : $raw) . $canonical);
	}

	public static function genesisHash(int $boardId, string $isoTs): string
	{
		return hash('sha256', 'plancheck-genesis|board:' . $boardId . '|at:' . $isoTs);
	}

	public function isEnabled(Board $board): bool
	{
		return ((int)$board->getFlags() & BoardService::FLAG_EVIDENCE_CHAIN) !== 0;
	}

	/**
	 * Append one chained entry for a just-written activity row.
	 * Caller must already hold the mutation; this acquires the chain lock.
	 */
	/**
	 * Which of these activity ids are referenced by a chain entry?
	 * Batched so the retention job never loads the whole chain.
	 *
	 * @param list<int> $activityIds
	 * @return array<int,true>
	 */
	public function activityIdsAmong(array $activityIds): array
	{
		return $this->chainMapper->findActivityIdsAmong($activityIds);
	}

	public function append(Board $board, Activity $activity, mixed $payload): ChainEntry
	{
		$boardId = (int)$board->getId();
		$lockKey = self::LOCK_PREFIX . $boardId;
		\OCA\PlanCheck\Support\ExclusiveLock::acquireLock($this->locking, $lockKey);
		try {
			$last = $this->chainMapper->findLast($boardId);
			$seq = $last === null ? 1 : (int)$last->getSeq() + 1;
			$ts = $this->timeFactory->getDateTime()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
			$prevHash = $last === null
				? self::genesisHash($boardId, $ts)
				: (string)$last->getEntryHash();
			$payloadHash = self::payloadHash($payload ?? []);
			$canonical = self::canonicalEntry([
				'seq' => $seq,
				'boardId' => $boardId,
				'activityId' => (int)$activity->getId(),
				'actorUid' => (string)$activity->getActorUid(),
				'verb' => (string)$activity->getVerb(),
				'payloadHash' => $payloadHash,
				'ts' => $ts,
			]);

			$entry = new ChainEntry();
			$entry->setBoardId($boardId);
			$entry->setSeq($seq);
			$entry->setActivityId((int)$activity->getId());
			$entry->setPrevHash($prevHash);
			$entry->setPayloadHash($payloadHash);
			$entry->setEntryHash(self::entryHash($prevHash, $canonical));
			$entry->setCreatedAt($this->timeFactory->getDateTime()->format('Y-m-d H:i:s'));
			return $this->chainMapper->insert($entry);
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Walk the chain and recompute every hash from current DB state.
	 *
	 * @return array{ok: bool, brokenAt: ?int, count: int}
	 *         brokenAt is the seq of the first entry that fails.
	 */
	public function verify(int $boardId, callable $activityLoader): array
	{
		$entries = $this->chainMapper->findByBoard($boardId);
		$prevHash = null;
		foreach ($entries as $entry) {
			/** @var Activity|null $activity */
			$activity = $activityLoader((int)$entry->getActivityId());
			if ($activity === null) {
				return ['ok' => false, 'brokenAt' => (int)$entry->getSeq(), 'count' => count($entries)];
			}
			if ($prevHash !== null && !hash_equals($prevHash, (string)$entry->getPrevHash())) {
				return ['ok' => false, 'brokenAt' => (int)$entry->getSeq(), 'count' => count($entries)];
			}
			$payload = json_decode((string)($activity->getPayload() ?? '[]'), true);
			$payloadHash = self::payloadHash(is_array($payload) ? $payload : []);
			if (!hash_equals((string)$entry->getPayloadHash(), $payloadHash)) {
				return ['ok' => false, 'brokenAt' => (int)$entry->getSeq(), 'count' => count($entries)];
			}
			$ts = self::toIso((string)$entry->getCreatedAt());
			$canonical = self::canonicalEntry([
				'seq' => (int)$entry->getSeq(),
				'boardId' => $boardId,
				'activityId' => (int)$entry->getActivityId(),
				'actorUid' => (string)$activity->getActorUid(),
				'verb' => (string)$activity->getVerb(),
				'payloadHash' => $payloadHash,
				'ts' => $ts,
			]);
			if (!hash_equals((string)$entry->getEntryHash(), self::entryHash((string)$entry->getPrevHash(), $canonical))) {
				return ['ok' => false, 'brokenAt' => (int)$entry->getSeq(), 'count' => count($entries)];
			}
			$prevHash = (string)$entry->getEntryHash();
		}
		return ['ok' => true, 'brokenAt' => null, 'count' => count($entries)];
	}

	private static function toIso(string $dbTs): string
	{
		$d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dbTs, new \DateTimeZone('UTC'));
		if ($d === false) {
			$d = new \DateTimeImmutable($dbTs, new \DateTimeZone('UTC'));
		}
		return $d->format('Y-m-d\TH:i:s\Z');
	}
}
