<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\CardDep;
use OCA\PlanCheck\Db\CardDepMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\ActivityService;
use OCA\PlanCheck\Service\DependencyService;
use OCA\PlanCheck\Service\PermissionService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

/** S8 (FM-DP-04): same-board, self and cycle rules, bounded payload. */
final class DependencyServiceTest extends TestCase
{
	private function card(int $id, int $boardId = 5): Card
	{
		$c = new Card();
		$c->setId($id);
		$c->setBoardId($boardId);
		return $c;
	}

	private function service(array $o = []): DependencyService
	{
		$perms = $this->createMock(PermissionService::class);
		$board = new Board();
		$board->setId(5);
		$perms->method('boardOrUniform404')->willReturn($board);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-22 10:00:00'));
		$cards = $o['cards'] ?? $this->createMock(CardMapper::class);
		if (!isset($o['cards'])) {
			$cards->method('findActive')->willReturnCallback(fn (int $id): ?Card => in_array($id, [1, 2, 3], true) ? $this->card($id) : null);
		}
		return new DependencyService(
			$o['deps'] ?? $this->createMock(CardDepMapper::class),
			$cards,
			$perms,
			$o['activity'] ?? $this->createMock(ActivityService::class),
			$time,
		);
	}

	public function testSelfDependencyIs422(): void
	{
		try {
			$this->service()->add(5, 1, 'alice', 1, null);
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(['toCardId' => 'dependency_self'], $e->getErrors());
		}
	}

	public function testCrossBoardCardIsUniform404(): void
	{
		$cards = $this->createMock(CardMapper::class);
		$cards->method('findActive')->willReturnCallback(fn (int $id): ?Card => $id === 1 ? $this->card(1) : $this->card($id, 99));
		$this->expectException(NotFoundException::class);
		$this->service(['cards' => $cards])->add(5, 1, 'alice', 2, null);
	}

	public function testCycleIsRejected(): void
	{
		$deps = $this->createMock(CardDepMapper::class);
		// existing 2 -> 1; adding 1 -> 2 closes the cycle
		$deps->method('adjacencyByBoard')->willReturn([2 => [1]]);
		try {
			$this->service(['deps' => $deps])->add(5, 1, 'alice', 2, null);
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(['toCardId' => 'dependency_cycle'], $e->getErrors());
		}
	}

	public function testAddInsertsAndRecordsActivity(): void
	{
		$deps = $this->createMock(CardDepMapper::class);
		$deps->method('findPair')->willReturn(null);
		$deps->method('adjacencyByBoard')->willReturn([]);
		$captured = null;
		$deps->method('insert')->willReturnCallback(function (CardDep $d) use (&$captured): CardDep { $captured = $d; $d->setId(9); return $d; });
		$activity = $this->createMock(ActivityService::class);
		$activity->expects(self::once())->method('record');
		$dep = $this->service(['deps' => $deps, 'activity' => $activity])->add(5, 1, 'alice', 2, 'blocks');
		self::assertSame(9, (int)$dep->getId());
		self::assertSame('blocks', $captured?->getKind());
	}

	public function testRemoveForeignDepIs404(): void
	{
		$deps = $this->createMock(CardDepMapper::class);
		$deps->method('findById')->willReturn(null);
		$this->expectException(NotFoundException::class);
		$this->service(['deps' => $deps])->remove(5, 1, 'alice', 77);
	}

	public function testBoardPayloadIsBoundedWithAnExplicitFlag(): void
	{
		$deps = $this->createMock(CardDepMapper::class);
		$rows = [];
		for ($i = 1; $i <= DependencyService::MAX_BOARD_DEPS + 1; $i++) {
			$d = new CardDep();
			$d->setId($i);
			$d->setFromCardId($i);
			$d->setToCardId($i + 1);
			$d->setKind('blocks');
			$rows[] = $d;
		}
		$deps->method('findByBoard')->willReturn($rows);
		$out = $this->service(['deps' => $deps])->payloadForBoard(5);
		self::assertTrue($out['truncated']);
		self::assertCount(DependencyService::MAX_BOARD_DEPS, $out['deps']);
		self::assertSame(['id' => 1, 'fromCardId' => 1, 'toCardId' => 2, 'kind' => 'blocks'], $out['deps'][0]);
	}
}
