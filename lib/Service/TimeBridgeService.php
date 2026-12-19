<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\LinkMapper;
use OCA\PlanCheck\Db\TimeBooking;
use OCA\PlanCheck\Db\TimeBookingMapper;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\SourceKeyFactory;
use OCP\App\IAppManager;
use OCP\IDBConnection;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Book-time bridge (FM-11, PBQ-3): writes ProjectCheck time entries ONLY
 * through ProjectTimeWriteFacade (NN-01) with a locally persisted,
 * server-allocated sourceKey (plc-card%06d-%04d) in plc_time_bookings.
 *
 * Idempotency: the client supplies an idemKey per booking intent.
 * Same key + same payload ⇒ stored response replayed, exactly one
 * facade entry (NN-08). Same key + different payload ⇒ 422 (EC-15).
 * billableUid is ALWAYS the actor (NN-14) — the dialog never offers an
 * arbitrary people picker for billable identity.
 * Sibling absent/disabled ⇒ bridgeAvailable=false and NO facade code
 * path executes (US-301 AC-3).
 */
class TimeBridgeService
{
	public const SOURCE_APP = 'plancheck';

	public function __construct(
		private readonly TimeBookingMapper $bookingMapper,
		private readonly LinkMapper $linkMapper,
		private readonly IAppManager $appManager,
		private readonly IUserManager $userManager,
		private readonly ActivityService $activity,
		private readonly ILockingProvider $locking,
		private readonly IDBConnection $db,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
	) {
	}

	public function bridgeAvailableFor(string $actorUid): bool
	{
		$user = $this->userManager->get($actorUid);
		if ($user === null) {
			return false;
		}
		if (!$this->appManager->isEnabledForUser('projectcheck', $user)) {
			return false;
		}
		if (!class_exists(\OCA\ProjectCheck\Public\ProjectTimeWriteFacade::class)
			|| !class_exists(\OCA\ProjectCheck\Public\ProjectTimeWriteRequest::class)) {
			return false;
		}
		if (\OCA\ProjectCheck\Public\ProjectTimeWriteFacade::FACADE_VERSION < 1) {
			return false;
		}
		try {
			Server::get(\OCA\ProjectCheck\Public\ProjectTimeWriteFacade::class);
			return true;
		} catch (\Throwable) {
			$this->logger->info('ProjectCheck time facade unavailable for plancheck bridge', ['app' => 'plancheck']);
			return false;
		}
	}

	/** @return list<array{id:int,title:string}> bookable projects for pickers */
	public function searchBookableProjects(string $actorUid, string $query): array
	{
		if (!$this->bridgeAvailableFor($actorUid)) {
			return [];
		}
		try {
			if (!class_exists(\OCA\ProjectCheck\Public\ProjectTimeReadFacade::class)) {
				return [];
			}
			$facade = Server::get(\OCA\ProjectCheck\Public\ProjectTimeReadFacade::class);
			$result = $facade->listBookableProjects($actorUid, $query, 20);
			if (!$result->ok) {
				return [];
			}
			$out = [];
			foreach ((array)($result->data['projects'] ?? []) as $p) {
				$pid = (int)($p['projectId'] ?? $p['id'] ?? 0);
				if ($pid > 0) {
					$name = (string)($p['name'] ?? $p['title'] ?? ('#' . $pid));
					$out[] = ['id' => $pid, 'projectId' => $pid, 'title' => $name, 'name' => $name, 'customerName' => (string)($p['customerName'] ?? '')];
				}
			}
			return $out;
		} catch (\Throwable $e) {
			$this->logger->warning('PlanCheck project search failed: ' . $e->getMessage());
			return [];
		}
	}

	/**
	 * @return array<string,mixed> facade result data (+ replay flag)
	 * @throws ValidationException field-mapped (facade code → human field error, US-301 AC-4)
	 */
	public function bookTime(Card $card, Board $board, string $actorUid, int $projectId, int $durationMinutes, string $workDate, string $description, string $idemKey): array
	{
		if (!$this->bridgeAvailableFor($actorUid)) {
			throw new ValidationException(['project_id' => 'projectcheck_unavailable']);
		}
		if ($projectId <= 0) {
			throw new ValidationException(['project_id' => 'project_invalid']);
		}
		if ($durationMinutes < 1 || $durationMinutes > 1440) {
			throw new ValidationException(['duration_minutes' => 'duration_invalid']);
		}
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $workDate);
		if ($date === false || $date->format('Y-m-d') !== $workDate || $workDate > gmdate('Y-m-d')) {
			throw new ValidationException(['work_date' => 'date_invalid']);
		}
		$idemKey = trim($idemKey);
		if ($idemKey === '' || mb_strlen($idemKey) > 64 || !preg_match('/^[A-Za-z0-9._\-:]+$/', $idemKey)) {
			throw new ValidationException(['idempotency_key' => 'idempotency_key_invalid']);
		}
		// Project must be linked to this card (US-301 precondition) — the
		// dialog may create the link first; booking against an unlinked
		// project is rejected rather than guessed.
		if (!$this->cardLinksProject((int)$card->getId(), $projectId)) {
			throw new ValidationException(['project_id' => 'project_not_linked']);
		}

		$requestHash = self::requestHash($projectId, $durationMinutes, $workDate, $description);
		$existing = $this->bookingMapper->findByCardIdem((int)$card->getId(), $idemKey);
		if ($existing !== null) {
			if (!hash_equals((string)$existing->getRequestHash(), $requestHash)) {
				throw new ValidationException(['idempotency_key' => 'idempotency_payload_mismatch']);
			}
			$stored = json_decode((string)($existing->getResponseJson() ?? '{}'), true);
			return is_array($stored) ? $stored + ['replayed' => true] : ['replayed' => true];
		}

		$lockKey = 'plancheck/book/' . (int)$card->getId();
		\OCA\PlanCheck\Support\ExclusiveLock::acquireLock($this->locking, $lockKey);
		$booking = null;
		try {
			$this->db->beginTransaction();
			try {
				// Re-check under lock (lost-race convergence). The race
				// branch applies the SAME requestHash check as the
				// sequential replay path above: same key + different
				// payload must 422, never replay the winner's response.
				$again = $this->bookingMapper->findByCardIdem((int)$card->getId(), $idemKey);
				if ($again !== null) {
					if (!hash_equals((string)$again->getRequestHash(), $requestHash)) {
						throw new ValidationException(['idempotency_key' => 'idempotency_payload_mismatch']);
					}
					$stored = json_decode((string)($again->getResponseJson() ?? '{}'), true);
					$this->db->commit();
					return is_array($stored) ? $stored + ['replayed' => true] : ['replayed' => true];
				}
				$seq = $this->bookingMapper->countByCard((int)$card->getId()) + 1;
				$sourceKey = SourceKeyFactory::forCard((int)$card->getId(), $seq);

				[$request, $error] = \OCA\ProjectCheck\Public\ProjectTimeWriteRequest::tryFromArray([
					'actorUid' => $actorUid,
					'billableUid' => $actorUid, // NN-14: always the actor
					'existingPcEntryId' => null,
					'projectId' => $projectId,
					'workDate' => $workDate,
					'durationMinutes' => $durationMinutes,
					'description' => $description,
					'sourceApp' => self::SOURCE_APP,
					'sourceKey' => $sourceKey,
				]);
				if ($request === null) {
					throw new ValidationException(['duration_minutes' => 'facade_validation_failed']);
				}
				$facade = Server::get(\OCA\ProjectCheck\Public\ProjectTimeWriteFacade::class);
				$result = $facade->upsertCapture($request);
				if (!$result->ok) {
					$code = (string)($result->code ?? 'unavailable');
					$this->logger->warning('PlanCheck book-time facade rejected', ['code' => $code, 'cardId' => (int)$card->getId()]);
					throw new ValidationException(['project_id' => 'facade_' . $code]);
				}
				$data = is_array($result->data) ? $result->data : [];
				$booking = new TimeBooking();
				$booking->setCardId((int)$card->getId());
				$booking->setBoardId((int)$board->getId());
				$booking->setActorUid($actorUid);
				$booking->setIdemKey($idemKey);
				$booking->setSourceKey($sourceKey);
				$booking->setRequestHash($requestHash);
				$booking->setResponseHash(hash('sha256', json_encode($data) ?: ''));
				$booking->setResponseJson(json_encode($data) ?: '{}');
				$booking->setProjectId($projectId);
				$booking->setDurationMinutes($durationMinutes);
				$booking->setWorkDate($workDate);
				$booking->setCreatedAt($this->timeFactory->getDateTime()->format('Y-m-d H:i:s'));
				$this->bookingMapper->insert($booking);
				$this->activity->record($board, (int)$card->getId(), $actorUid, 'time_booked', [
					'projectId' => $projectId,
					'durationMinutes' => $durationMinutes,
					'workDate' => $workDate,
					'sourceKey' => $sourceKey,
					'pcTimeEntryId' => $data['pcTimeEntryId'] ?? null,
				]);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollback();
				throw $e;
			}
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}

		$response = json_decode((string)$booking->getResponseJson(), true);
		return is_array($response) ? $response + ['replayed' => false, 'sourceKey' => $booking->getSourceKey()] : ['replayed' => false];
	}

	private function cardLinksProject(int $cardId, int $projectId): bool
	{
		foreach ($this->linkMapper->findByCard($cardId) as $link) {
			if ($link->getTargetApp() === 'projectcheck'
				&& $link->getTargetType() === 'project'
				&& (int)$link->getTargetId() === $projectId) {
				return true;
			}
		}
		return false;
	}

	public static function requestHash(int $projectId, int $durationMinutes, string $workDate, string $description): string
	{
		return hash('sha256', implode("\n", ['v1', (string)$projectId, (string)$durationMinutes, $workDate, trim($description)]));
	}
}
