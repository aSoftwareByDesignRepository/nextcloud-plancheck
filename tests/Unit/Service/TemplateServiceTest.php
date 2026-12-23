<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Db\CardAssignee;
use OCA\PlanCheck\Db\CardAssigneeMapper;
use OCA\PlanCheck\Db\CardLabel;
use OCA\PlanCheck\Db\CardLabelMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\CheckItem;
use OCA\PlanCheck\Db\CheckItemMapper;
use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Db\Label;
use OCA\PlanCheck\Db\LabelMapper;
use OCA\PlanCheck\Db\Template;
use OCA\PlanCheck\Db\TemplateMapper;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\CardService;
use OCA\PlanCheck\Service\PermissionService;
use OCA\PlanCheck\Service\TemplateService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/** S8 (FM-DP-02): reduced payload, uid scoping and limits. */
final class TemplateServiceTest extends TestCase
{
	private function board(): Board { $b = new Board(); $b->setId(5); $b->setTitle('B'); return $b; }
	private function sourceCard(): Card { $c = new Card(); $c->setId(42); $c->setBoardId(5); $c->setColumnId(7); $c->setTitle('Source'); $c->setRevision(2); return $c; }
	private function template(string $payload = '{"v":1,"title":"T"}'): Template { $x = new Template(); $x->setId(3); $x->setUid('alice'); $x->setKind('card'); $x->setName('Tpl'); $x->setPayloadJson($payload); $x->setUpdatedAt('2026-12-22 10:00:00'); return $x; }

	/** @param array<string,mixed> $o */
	private function service(array $o = []): TemplateService
	{
		$perms = $this->getMockBuilder(PermissionService::class)->disableOriginalConstructor()->onlyMethods(['boardOrUniform404', 'requireBoardRole', 'effectiveRole'])->getMock();
		$perms->method('boardOrUniform404')->willReturn($this->board());
		$perms->method('effectiveRole')->willReturn('editor');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-22 10:00:00'));
		return new TemplateService(
			$o['templates'] ?? $this->createMock(TemplateMapper::class),
			$o['cards'] ?? $this->createMock(CardMapper::class),
			$o['cardLabels'] ?? $this->createMock(CardLabelMapper::class),
			$o['assignees'] ?? $this->createMock(CardAssigneeMapper::class),
			$o['checkitems'] ?? $this->createMock(CheckItemMapper::class),
			$o['labels'] ?? $this->createMock(LabelMapper::class),
			$this->createMock(ColumnEntityMapper::class),
			$perms,
			$o['cardService'] ?? $this->createMock(CardService::class),
			$this->createMock(IUserManager::class),
			$time,
		);
	}

	public function testCreateStoresOnlyTheReducedWorkPayload(): void
	{
		$cards = $this->createMock(CardMapper::class); $cards->method('findActive')->willReturn($this->sourceCard());
		$labels = $this->createMock(LabelMapper::class);
		$label = new Label(); $label->setId(1); $label->setTitle('Bug'); $label->setColorKey('red');
		$labels->method('findByBoard')->willReturn([$label]);
		$cardLabels = $this->createMock(CardLabelMapper::class);
		$cl = new CardLabel(); $cl->setCardId(42); $cl->setLabelId(1);
		$cardLabels->method('findByCard')->willReturn([$cl]);
		$assignees = $this->createMock(CardAssigneeMapper::class);
		$asg = new CardAssignee(); $asg->setCardId(42); $asg->setUid('bob');
		$assignees->method('findByCard')->willReturn([$asg]);
		$items = $this->createMock(CheckItemMapper::class);
		$it = new CheckItem(); $it->setCardId(42); $it->setTitle('Do thing');
		$items->method('findByCard')->willReturn([$it]);
		$templates = $this->createMock(TemplateMapper::class);
		$templates->method('countByUid')->willReturn(0);
		$templates->method('findByName')->willReturn(null);
		$captured = null;
		$templates->method('insert')->willReturnCallback(function (Template $t) use (&$captured): Template { $captured = $t; $t->setId(9); return $t; });
		$out = $this->service(['cards' => $cards, 'labels' => $labels, 'cardLabels' => $cardLabels, 'assignees' => $assignees, 'checkitems' => $items, 'templates' => $templates])->createFromCard('alice', 42, 'My template');
		self::assertSame(9, $out['id']);
		self::assertNotNull($captured);
		$payload = json_decode((string)$captured->getPayloadJson(), true);
		self::assertSame([['title' => 'Bug', 'colorKey' => 'red']], $payload['labels']);
		self::assertSame(['bob'], $payload['assignees']);
		self::assertSame(['Do thing'], $payload['checkitems']);
		self::assertArrayNotHasKey('comments', $payload);
		self::assertArrayNotHasKey('attachments', $payload);
	}

	public function testForeignTemplateIdIsUniform404(): void
	{
		$templates = $this->createMock(TemplateMapper::class);
		$templates->method('findOwned')->willThrowException(new DoesNotExistException('gone'));
		$this->expectException(NotFoundException::class);
		$this->service(['templates' => $templates])->delete('alice', 99);
	}

	public function testTemplateLimitIs422(): void
	{
		$cards = $this->createMock(CardMapper::class); $cards->method('findActive')->willReturn($this->sourceCard());
		$templates = $this->createMock(TemplateMapper::class);
		$templates->method('countByUid')->willReturn(TemplateService::MAX_PER_USER);
		try {
			$this->service(['cards' => $cards, 'templates' => $templates])->createFromCard('alice', 42, 'One too many');
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(['name' => 'template_limit'], $e->getErrors());
		}
	}

	public function testInvalidPayloadVersionIs422(): void
	{
		$templates = $this->createMock(TemplateMapper::class);
		$templates->method('findOwned')->willReturn($this->template('{"v":2,"title":"T"}'));
		$this->expectException(ValidationException::class);
		$this->service(['templates' => $templates])->applyCard('alice', 3, 5, 7);
	}

	public function testNonScalarPayloadFieldIs422(): void
	{
		$templates = $this->createMock(TemplateMapper::class);
		$templates->method('findOwned')->willReturn($this->template('{"v":1,"title":["x"]}'));
		try {
			$this->service(['templates' => $templates])->applyCard('alice', 3, 5, 7);
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(['template' => 'template_invalid'], $e->getErrors());
		}
	}

	public function testNonScalarApplyTargetIs422NotBoardOne(): void
	{
		$templates = $this->createMock(TemplateMapper::class);
		$templates->method('findOwned')->willReturn($this->template());
		try {
			$this->service(['templates' => $templates])->applyCard('alice', 3, ['5'], 7);
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(['boardId' => 'board_id_invalid'], $e->getErrors());
		}
	}

	public function testBoolOrNonPositiveApplyTargetIs422(): void
	{
		$templates = $this->createMock(TemplateMapper::class);
		$templates->method('findOwned')->willReturn($this->template());
		foreach ([[5, true], [0, 7], [5, -1]] as [$boardId, $columnId]) {
			try {
				$this->service(['templates' => $templates])->applyCard('alice', 3, $boardId, $columnId);
				self::fail('expected ValidationException');
			} catch (ValidationException $e) {
				self::assertSame(['boardId' => 'board_id_invalid'], $e->getErrors());
			}
		}
	}
}
