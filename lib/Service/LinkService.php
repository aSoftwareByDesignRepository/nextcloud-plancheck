<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\Link;
use OCA\PlanCheck\Db\LinkMapper;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\DbError;
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Typed object links (FM-10): {app,type,id} references resolved at read
 * time behind isEnabledForUser guards — never stored rendered URLs.
 * A sibling vanishing renders a muted "unavailable" chip, no errors.
 */
class LinkService
{
	/** Linkable family targets (spec §13): app => types. */
	public const TARGETS = [
		'projectcheck' => ['project'],
		'ticketcheck' => ['ticket'],
		'customercheck' => ['customer', 'company'],
	];

	public function __construct(
		private readonly LinkMapper $linkMapper,
		private readonly IAppManager $appManager,
		private readonly IUserManager $userManager,
		private readonly ActivityService $activity,
		private readonly ITimeFactory $timeFactory,
	) {
	}

	public function siblingAvailableFor(string $appId, string $actorUid): bool
	{
		$user = $this->userManager->get($actorUid);
		if ($user === null) {
			return false;
		}
		try {
			return $this->appManager->isEnabledForUser($appId, $user);
		} catch (\Throwable) {
			return false;
		}
	}

	public function create(Card $card, Board $board, string $actorUid, string $targetApp, string $targetType, string $targetId): Link
	{
		$targetApp = trim($targetApp);
		$targetType = trim($targetType);
		$targetId = trim($targetId);
		if (!isset(self::TARGETS[$targetApp]) || !in_array($targetType, self::TARGETS[$targetApp], true)) {
			throw new ValidationException(['target_app' => 'target_not_supported']);
		}
		if ($targetId === '' || mb_strlen($targetId) > 64 || !preg_match('/^\d+$/', $targetId)) {
			throw new ValidationException(['target_id' => 'target_id_invalid']);
		}
		if (!$this->siblingAvailableFor($targetApp, $actorUid)) {
			throw new ValidationException(['target_app' => 'sibling_unavailable']);
		}
		foreach ($this->linkMapper->findByCard((int)$card->getId()) as $existing) {
			if ($existing->getTargetApp() === $targetApp && $existing->getTargetType() === $targetType && $existing->getTargetId() === $targetId) {
				return $existing;
			}
		}
		$link = new Link();
		$link->setCardId((int)$card->getId());
		$link->setTargetApp($targetApp);
		$link->setTargetType($targetType);
		$link->setTargetId($targetId);
		$link->setCreatedBy($actorUid);
		$link->setCreatedAt($this->now());
		try {
			$link = $this->linkMapper->insert($link);
		} catch (\Throwable $e) {
			// Two requests past the same pre-check: the UNIQUE index decides.
			// The loser returns the winner's row (still one activity entry).
			if (!DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			foreach ($this->linkMapper->findByCard((int)$card->getId()) as $existing) {
				if ($existing->getTargetApp() === $targetApp && $existing->getTargetType() === $targetType && $existing->getTargetId() === $targetId) {
					return $existing;
				}
			}
			throw $e;
		}
		$this->activity->record($board, (int)$card->getId(), $actorUid, 'link_created', [
			'targetApp' => $targetApp, 'targetType' => $targetType, 'targetId' => $targetId,
		]);
		return $link;
	}

	public function delete(int $linkId, Card $card, Board $board, string $actorUid): void
	{
		try {
			$link = $this->linkMapper->find($linkId);
		} catch (\Throwable) {
			return;
		}
		if ($link instanceof Link && (int)$link->getCardId() === (int)$card->getId()) {
			$this->linkMapper->delete($link);
			$this->activity->record($board, (int)$card->getId(), $actorUid, 'link_deleted', ['linkId' => $linkId]);
		}
	}

	/**
	 * @return array<string,mixed> link + availability for THIS actor —
	 *         unavailable siblings render muted, never an error (EC-05).
	 */
	public function serialize(Link $link, string $actorUid): array
	{
		$available = $this->siblingAvailableFor((string)$link->getTargetApp(), $actorUid);
		return [
			'id' => (int)$link->getId(),
			'cardId' => (int)$link->getCardId(),
			'targetApp' => (string)$link->getTargetApp(),
			'targetType' => (string)$link->getTargetType(),
			'targetId' => (string)$link->getTargetId(),
			'available' => $available,
			'displayLabel' => $available
				? (string)$link->getTargetApp() . ' #' . (string)$link->getTargetId()
				: 'Unavailable',
		];
	}

	private function now(): string
	{
		return $this->timeFactory->getDateTime()->format('Y-m-d H:i:s');
	}
}
