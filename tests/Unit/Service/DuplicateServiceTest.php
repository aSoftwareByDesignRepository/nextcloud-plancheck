<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\BoardMapper;
use OCA\PlanCheck\Db\CardAssigneeMapper;
use OCA\PlanCheck\Db\CardLabelMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\CheckItemMapper;
use OCA\PlanCheck\Db\ColumnEntity;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\LabelMapper;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\ActivityService;
use OCA\PlanCheck\Service\CardService;
use OCA\PlanCheck\Service\DuplicateService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/** S7 (FM-PV-05): the duplicate bounds refuse before anything is written. */
final class DuplicateServiceTest extends TestCase
{
	private function service(ColumnEntityMapper $columns, CardMapper $cards, BoardMapper $boards): DuplicateService
	{
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-22 10:00:00'));
		return new DuplicateService(
			$cards,
			$columns,
			$this->createMock(CardLabelMapper::class),
			$this->createMock(CardAssigneeMapper::class),
			$this->createMock(CheckItemMapper::class),
			$this->createMock(LabelMapper::class),
			$boards,
			$this->createMock(ActivityService::class),
			$this->createMock(CardService::class),
			$this->createMock(IDBConnection::class),
			$time,
		);
	}

	private function sourceBoard(): Board
	{
		$b = new Board(); $b->setId(5); $b->setTitle('Source'); $b->setOwnerUid('alice');
		return $b;
	}

	public function testTooManyColumnsIsRefusedBeforeWriting(): void
	{
		$cols = [];
		for ($i = 1; $i <= DuplicateService::MAX_BOARD_COLUMNS + 1; $i++) {
			$c = new ColumnEntity(); $c->setId($i); $c->setBoardId(5);
			$cols[] = $c;
		}
		$columns = $this->createMock(ColumnEntityMapper::class);
		$columns->method('findByBoard')->willReturn($cols);
		$boards = $this->createMock(BoardMapper::class);
		$boards->expects(self::never())->method('insert');
		$this->expectException(ValidationException::class);
		$this->service($columns, $this->createMock(CardMapper::class), $boards)->duplicateBoard($this->sourceBoard(), 'alice');
	}

	public function testTooManyCardsIsRefusedBeforeWriting(): void
	{
		$column = new ColumnEntity(); $column->setId(11); $column->setBoardId(5);
		$columns = $this->createMock(ColumnEntityMapper::class);
		$columns->method('findByBoard')->willReturn([$column]);
		$cards = $this->createMock(CardMapper::class);
		$many = array_fill(0, DuplicateService::MAX_BOARD_CARDS + 1, new \OCA\PlanCheck\Db\Card());
		$cards->method('findByColumn')->willReturn($many);
		$boards = $this->createMock(BoardMapper::class);
		$boards->expects(self::never())->method('insert');
		$this->expectException(ValidationException::class);
		$this->service($columns, $cards, $boards)->duplicateBoard($this->sourceBoard(), 'alice');
	}
}
