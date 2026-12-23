<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\ConfigTransfer\TransferService;
use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\BoardMapper;
use OCA\PlanCheck\Db\CardMapper;
use OCA\PlanCheck\Db\Template;
use OCA\PlanCheck\Db\TemplateMapper;
use OCA\PlanCheck\Exception\ForbiddenRoleException;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\ActivityService;
use OCA\PlanCheck\Service\BoardTemplateService;
use OCA\PlanCheck\Service\PermissionService;
use OCA\PlanCheck\Service\TemplateService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

/** S8 (FM-DP-02 board half, Q5): board-template validation and uid scoping. */
final class BoardTemplateServiceTest extends TestCase
{
	private function service(array $o = []): BoardTemplateService
	{
		$perms = $o['perms'] ?? $this->createMock(PermissionService::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-22 10:00:00'));
		return new BoardTemplateService(
			$o['templates'] ?? $this->createMock(TemplateMapper::class),
			$o['boards'] ?? $this->createMock(BoardMapper::class),
			$o['cards'] ?? $this->createMock(CardMapper::class),
			$perms,
			$o['transfer'] ?? $this->createMock(TransferService::class),
			$o['activity'] ?? $this->createMock(ActivityService::class),
			$time,
		);
	}

	public function testBoardTemplateNeedsManagerRole(): void
	{
		$perms = $this->createMock(PermissionService::class);
		$board = new Board();
		$board->setId(5);
		$perms->method('boardOrUniform404')->willReturn($board);
		$perms->method('requireBoardRole')->willThrowException(new ForbiddenRoleException());
		$this->expectException(ForbiddenRoleException::class);
		$this->service(['perms' => $perms])->createFromBoard('alice', 5, 'Tpl');
	}

	public function testTemplateLimitIs422(): void
	{
		$perms = $this->createMock(PermissionService::class);
		$board = new Board();
		$board->setId(5);
		$perms->method('boardOrUniform404')->willReturn($board);
		$templates = $this->createMock(TemplateMapper::class);
		$templates->method('countByUid')->willReturn(TemplateService::MAX_PER_USER);
		try {
			$this->service(['perms' => $perms, 'templates' => $templates])->createFromBoard('alice', 5, 'Tpl');
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(['name' => 'template_limit'], $e->getErrors());
		}
	}

	public function testDuplicateNameIs422(): void
	{
		$perms = $this->createMock(PermissionService::class);
		$board = new Board();
		$board->setId(5);
		$perms->method('boardOrUniform404')->willReturn($board);
		$templates = $this->createMock(TemplateMapper::class);
		$templates->method('countByUid')->willReturn(0);
		$templates->method('findByName')->willReturn(new Template());
		try {
			$this->service(['perms' => $perms, 'templates' => $templates])->createFromBoard('alice', 5, 'Tpl');
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(['name' => 'template_name_taken'], $e->getErrors());
		}
	}

	public function testForeignTemplateIdIsUniform404(): void
	{
		$templates = $this->createMock(TemplateMapper::class);
		$templates->method('findOwned')->willThrowException(new DoesNotExistException('gone'));
		$this->expectException(NotFoundException::class);
		$this->service(['templates' => $templates])->applyBoard('alice', 99);
	}

	public function testCardTemplateCannotBeAppliedAsBoard(): void
	{
		$templates = $this->createMock(TemplateMapper::class);
		$row = new Template();
		$row->setId(3);
		$row->setKind('card');
		$row->setPayloadJson('{"v":1,"title":"T"}');
		$templates->method('findOwned')->willReturn($row);
		$this->expectException(ValidationException::class);
		$this->service(['templates' => $templates])->applyBoard('alice', 3);
	}
}
