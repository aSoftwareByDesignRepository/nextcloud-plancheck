<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\CardDep;
use OCA\PlanCheck\Db\CardDepMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\DbError;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * S8 (FM-DP-04): card-to-card dependencies on one board.
 *
 * Direction is `from_card_id blocks to_card_id`. Same board only (DEC-14),
 * no self-edge, no cycles - the cycle walk is depth-bounded so a crafted
 * chain is a 422, never a stack overflow. A dependency is a signal, never a
 * gate: nothing here prevents a move.
 */
class DependencyService
{
	public const MAX_BOARD_DEPS = 500;
	public const MAX_CYCLE_DEPTH = 1000;
	public const KINDS = ['blocks'];

	public function __construct(
		private readonly CardDepMapper $deps,
		private readonly CardMapper $cards,
		private readonly PermissionService $permissions,
		private readonly ActivityService $activity,
		private readonly ITimeFactory $time,
	) {
	}

	public function add(int $boardId, int $cardId, string $uid, int $toCardId, ?string $kind): CardDep
	{
		$board = $this->permissions->boardOrUniform404($boardId, $uid);
		$this->permissions->requireBoardRole($uid, $board, 'editor');
		$card = $this->liveCard($cardId, $boardId);
		$this->liveCard($toCardId, $boardId);
		if ($cardId === $toCardId) {
			throw new ValidationException(['toCardId' => 'dependency_self']);
		}
		$kind = trim((string)($kind ?? 'blocks'));
		if ($kind === '') {
			$kind = 'blocks';
		}
		if (!in_array($kind, self::KINDS, true)) {
			throw new ValidationException(['kind' => 'dependency_kind_invalid']);
		}
		$existing = $this->deps->findPair($cardId, $toCardId);
		if ($existing !== null) {
			return $existing;
		}
		if ($this->wouldCycle($boardId, $cardId, $toCardId)) {
			throw new ValidationException(['toCardId' => 'dependency_cycle']);
		}
		$dep = new CardDep();
		$dep->setBoardId($boardId);
		$dep->setFromCardId($cardId);
		$dep->setToCardId($toCardId);
		$dep->setKind($kind);
		$dep->setCreatedAt($this->now());
		try {
			$dep = $this->deps->insert($dep);
		} catch (\OCP\DB\Exception $e) {
			if (!DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			// Concurrent identical add: the unique index decides, converge.
			$again = $this->deps->findPair($cardId, $toCardId);
			if ($again === null) {
				throw $e;
			}
			return $again;
		}
		$this->activity->record($board, $cardId, $uid, 'card_dependency_added', [
			'depId' => (int)$dep->getId(), 'toCardId' => $toCardId, 'kind' => $kind,
		]);
		return $dep;
	}

	public function remove(int $boardId, int $cardId, string $uid, int $depId): void
	{
		$board = $this->permissions->boardOrUniform404($boardId, $uid);
		$this->permissions->requireBoardRole($uid, $board, 'editor');
		$dep = $this->deps->findById($depId);
		if ($dep === null) {
			throw new NotFoundException();
		}
		if ((int)$dep->getBoardId() !== $boardId
			|| ((int)$dep->getFromCardId() !== $cardId && (int)$dep->getToCardId() !== $cardId)) {
			throw new NotFoundException();
		}
		$this->deps->delete($dep);
		$this->activity->record($board, $cardId, $uid, 'card_dependency_removed', [
			'depId' => $depId, 'fromCardId' => (int)$dep->getFromCardId(), 'toCardId' => (int)$dep->getToCardId(),
		]);
	}

	/**
	 * Board payload projection: bounded list + explicit truncation flag so
	 * the Gantt can say it is partial instead of silently dropping edges.
	 *
	 * @return array{deps:list<array{id:int,fromCardId:int,toCardId:int,kind:string}>,truncated:bool}
	 */
	public function payloadForBoard(int $boardId): array
	{
		$rows = $this->deps->findByBoard($boardId, self::MAX_BOARD_DEPS + 1);
		$truncated = count($rows) > self::MAX_BOARD_DEPS;
		if ($truncated) {
			array_pop($rows);
		}
		return [
			'deps' => array_map(static fn (CardDep $d): array => [
				'id' => (int)$d->getId(),
				'fromCardId' => (int)$d->getFromCardId(),
				'toCardId' => (int)$d->getToCardId(),
				'kind' => (string)$d->getKind(),
			], $rows),
			'truncated' => $truncated,
		];
	}

	/** Archiving a card removes its edges; the archive is the delete users see. */
	public function onCardArchived(int $cardId): void
	{
		$this->deps->deleteByCard($cardId);
	}

	/** The board is gone: drop its rows with it (hard cleanup path). */
	public function onBoardDeleted(int $boardId): void
	{
		$this->deps->deleteByBoard($boardId);
	}

	private function liveCard(int $cardId, int $boardId): Card
	{
		$card = $cardId > 0 ? $this->cards->findActive($cardId) : null;
		if ($card === null || (int)$card->getBoardId() !== $boardId) {
			throw new NotFoundException();
		}
		return $card;
	}

	/**
	 * Adding card → toCard closes a cycle iff toCard already reaches card.
	 * One adjacency read for the board, then an iterative depth-bounded DFS.
	 */
	private function wouldCycle(int $boardId, int $cardId, int $toCardId): bool
	{
		$adjacency = $this->deps->adjacencyByBoard($boardId);
		$stack = [[$toCardId, 0]];
		$seen = [];
		while ($stack !== []) {
			[$node, $depth] = array_pop($stack);
			if ($node === $cardId) {
				return true;
			}
			if ($depth >= self::MAX_CYCLE_DEPTH) {
				// Cannot prove it is acyclic: fail closed like a found cycle.
				return true;
			}
			if (isset($seen[$node])) {
				continue;
			}
			$seen[$node] = true;
			foreach ($adjacency[$node] ?? [] as $next) {
				$stack[] = [$next, $depth + 1];
			}
		}
		return false;
	}

	private function now(): string
	{
		return $this->time->getDateTime()->format('Y-m-d H:i:s');
	}
}
