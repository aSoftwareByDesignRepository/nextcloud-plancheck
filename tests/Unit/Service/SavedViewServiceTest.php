<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Db\SavedView;
use OCA\PlanCheck\Db\SavedViewMapper;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\PermissionService;
use OCA\PlanCheck\Service\SavedViewService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;

/** S6 (FM-SV-01): filter validation, uid scoping and name collisions. */
final class SavedViewServiceTest extends TestCase
{
	private function service(?SavedViewMapper $mapper = null): SavedViewService
	{
		$perms = $this->getMockBuilder(PermissionService::class)->disableOriginalConstructor()->onlyMethods(['boardOrUniform404'])->getMock();
		$perms->expects(self::never())->method('boardOrUniform404');
		return new SavedViewService($mapper ?? $this->createMock(SavedViewMapper::class), $perms);
	}

	public function testFilterIsCanonicalAndWhitelisted(): void
	{
		$svc = $this->service();
		$f = $svc->validateFilter(['labels' => ['2', 1, 2], 'assignees' => ['alice', 'alice'], 'due' => ['week'], 'quick' => ['mine'], 'q' => '  onboarding  ', 'sort' => 'due']);
		self::assertSame(['v' => 1, 'labels' => [2, 1], 'assignees' => ['alice'], 'due' => ['week'], 'quick' => ['mine'], 'q' => 'onboarding', 'sort' => 'due'], $f);
	}

	public function testUnknownKeyIsRejected(): void {
		$this->expectException(ValidationException::class);
		$this->service()->validateFilter(['evil' => 1]);
	}

	public function testUnknownDueBucketIsRejected(): void {
		$this->expectException(ValidationException::class);
		$this->service()->validateFilter(['due' => ['someday']]);
	}

	public function testFilterOverFourKilobytesIsRejected(): void {
		$this->expectException(ValidationException::class);
		$this->service()->validateFilter(['assignees' => array_map(static fn (int $i): string => 'user-' . $i, range(1, 600))]);
	}

	public function testDuplicateNameIsRejected(): void
	{
		$existing = new SavedView(); $existing->setId(7); $existing->setName('Bugs');
		$mapper = $this->createMock(SavedViewMapper::class);
		$mapper->method('findByName')->willReturn($existing);
		$mapper->expects(self::never())->method('insert');
		$this->expectException(ValidationException::class);
		$this->service($mapper)->create('alice', 'Bugs', null, []);
	}

	public function testForeignIdIsUniform404(): void
	{
		$mapper = $this->createMock(SavedViewMapper::class);
		$mapper->method('findOwned')->willThrowException(new DoesNotExistException('gone'));
		$this->expectException(NotFoundException::class);
		$this->service($mapper)->delete('alice', 42);
	}

	public function testSerializedViewCarriesTheFilter(): void
	{
		$v = new SavedView(); $v->setId(3); $v->setName('Mine'); $v->setBoardId(5); $v->setFilterJson('{"v":1,"quick":["mine"]}');
		$out = $this->service()->serialize($v);
		self::assertSame(['id' => 3, 'name' => 'Mine', 'boardId' => 5, 'filter' => ['v' => 1, 'quick' => ['mine']]], $out);
	}
}
