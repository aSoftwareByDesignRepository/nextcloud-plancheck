<?php
declare(strict_types=1);
// is_uploaded_file() does not hold in CLI/test runs; the importer calls it
// unqualified inside its namespace, so this override is the test seam.
namespace OCA\PlanCheck\Service {
	function is_uploaded_file(string $filename): bool { return true; }
}
namespace OCA\PlanCheck\Tests\Unit\Service {
	use OCA\PlanCheck\Db\Board;
	use OCA\PlanCheck\Db\Card;
	use OCA\PlanCheck\Db\ColumnEntity;
	use OCA\PlanCheck\Db\ImportRecordMapper;
	use OCA\PlanCheck\Db\Label;
	use OCA\PlanCheck\Db\PlcComment;
	use OCA\PlanCheck\Db\PlcCommentMapper;
	use OCA\PlanCheck\Service\BoardService;
	use OCA\PlanCheck\Service\CardService;
	use OCA\PlanCheck\Service\ColumnService;
	use OCA\PlanCheck\Service\DeckImporterService;
	use OCA\PlanCheck\Service\HtmlSanitizerService;
	use OCA\PlanCheck\Service\LabelService;
	use OCA\PlanCheck\Service\PermissionService;
	use OCP\AppFramework\Utility\ITimeFactory;
	use OCP\IDBConnection;
	use OCP\IUser;
	use OCP\IUserManager;
	use PHPUnit\Framework\TestCase;

	/**
	 * Behavioral pin for the defects the independent review found in the
	 * real-fixture import (label cache leaking across cards, checklist
	 * done-state dropped, startdate unmapped, isDoneColumn ignored):
	 * importer runs end-to-end against mocked services and we assert the
	 * exact per-card label/checkitem/column outcomes.
	 */
	final class DeckImporterBehaviorTest extends TestCase {
		public function testPerCardLabelsChecklistDatesAndDoneColumn(): void {
			$board = new Board(); $board->setId(99);
			$boards = $this->createMock(BoardService::class);
			$boards->method('create')->willReturn($board);
			$cols = $this->createMock(ColumnService::class);
			$cols->method('forBoard')->willReturn([]);
			$colCreates = [];
			$colSeq = 10;
			$cols->method('create')->willReturnCallback(function () use (&$colCreates, &$colSeq) {
				$args = func_get_args();
				$colCreates[] = ['title' => $args[2], 'isDone' => $args[4]];
				$c = new ColumnEntity(); $c->setId(++$colSeq); return $c;
			});
			$cards = $this->createMock(CardService::class);
			$cardCreates = [];
			$cardSeq = 100;
			$cards->method('create')->willReturnCallback(function () use (&$cardCreates, &$cardSeq) {
				$args = func_get_args();
				$cardCreates[] = ['title' => $args[3], 'startAt' => $args[6], 'dueAt' => $args[7]];
				$c = new Card(); $c->setId(++$cardSeq); $c->setRevision(1); return $c;
			});
			$checkDone = [];
			$cards->method('addCheckItem')->willReturnCallback(function () use (&$checkDone) {
				$args = func_get_args();
				$checkDone[] = $args[4] ?? false;
				return new \OCA\PlanCheck\Db\CheckItem();
			});
			$setLabelsCalls = [];
			$cards->method('setLabels')->willReturnCallback(function () use (&$setLabelsCalls) {
				$args = func_get_args();
				$setLabelsCalls[] = ['cardId' => (int)$args[0]->getId(), 'labelIds' => $args[3]];
				return $args[0];
			});
			$cards->method('setAssignees')->willReturnCallback(fn($c) => $c);
			$labels = $this->createMock(LabelService::class);
			$labelCreates = [];
			$labelSeq = 500;
			$labels->method('create')->willReturnCallback(function () use (&$labelCreates, &$labelSeq) {
				$args = func_get_args();
				$labelCreates[] = ['title' => $args[2], 'colorKey' => $args[3]];
				$l = new Label(); $l->setId(++$labelSeq); return $l;
			});
			$san = $this->createMock(HtmlSanitizerService::class);
			$san->method('sanitize')->willReturnCallback(fn($s) => $s);
			$bob = $this->createMock(IUser::class);
			$users = $this->createMock(IUserManager::class);
			$users->method('get')->willReturnCallback(fn($u) => $u === 'bob' ? $bob : null);
			$time = $this->createMock(ITimeFactory::class);
			$time->method('getDateTime')->willReturn(new \DateTime('2026-12-10 12:00:00'));
			$db = $this->createMock(IDBConnection::class);
			$db->expects($this->once())->method('beginTransaction');
			$db->expects($this->once())->method('commit');
			$db->expects($this->never())->method('rollBack');
			$perms = $this->createMock(PermissionService::class);
			$perms->method('effectiveRole')->willReturn(null);
			$imports = $this->createMock(ImportRecordMapper::class);
			$imports->method('findByHash')->willReturn(null);
			$commentInserts = [];
			$commentMapper = $this->createMock(PlcCommentMapper::class);
			$commentMapper->method('insert')->willReturnCallback(function ($c) use (&$commentInserts) { $commentInserts[] = $c; return $c; });

			$svc = new DeckImporterService($imports, $boards, $cols, $cards, $labels, $san, $users, $time, $db, $perms, $commentMapper);

			$fixture = [
				'title' => 'Derived Board',
				'stacks' => [
					['title' => 'To do', 'isDoneColumn' => false, 'cards' => [
						['title' => 'Card one', 'description' => "- [x] done thing\n- [ ] open thing",
						 'labels' => [['title' => 'Bug', 'color' => 'e53935']],
						 'assignedUsers' => [['participant' => ['uid' => 'bob']]],
						 'startdate' => '2026-12-11T09:00:00+00:00', 'duedate' => '2026-12-20T00:00:00+00:00',
						 'comments' => [['message' => 'Hello there', 'author' => ['primaryKey' => 'bob'], 'createdAt' => 1796935384]]],
						['title' => 'Card two', 'description' => 'plain', 'labels' => [['title' => 'Docs', 'color' => '31cc7c']]],
					]],
					['title' => 'Finished col', 'isDoneColumn' => true, 'cards' => [
						['title' => 'Card three', 'description' => ''],
					]],
				],
			];
			$tmp = tempnam(sys_get_temp_dir(), 'plcdeck');
			file_put_contents($tmp, json_encode($fixture));
			try {
				$result = $svc->importFile(['tmp_name' => $tmp, 'size' => filesize($tmp), 'name' => 'x.json'], 'alice', '');
			} finally {
				unlink($tmp);
			}

			$this->assertSame(99, $result['boardId']);
			$this->assertSame(['Card one', 'Card two', 'Card three'], $result['report']['mapped']);
			// Columns: isDoneColumn honoured per stack (not "last column done").
			$this->assertSame([['title' => 'To do', 'isDone' => false], ['title' => 'Finished col', 'isDone' => true]], $colCreates);
			// Dates: startdate mapped, duedate mapped (normalised local format).
			$this->assertSame('2026-12-11 09:00:00', $cardCreates[0]['startAt']);
			$this->assertSame('2026-12-20 00:00:00', $cardCreates[0]['dueAt']);
			// Checklist: [x] done, [ ] open preserved.
			$this->assertSame([true, false], $checkDone);
			// Labels: created once each with mapped color keys; applied PER CARD.
			$this->assertSame([['title' => 'Bug', 'colorKey' => 'red'], ['title' => 'Docs', 'colorKey' => 'green']], $labelCreates);
			$this->assertCount(2, $setLabelsCalls, 'card three has no labels and must not receive any');
			$byCard = [];
			foreach ($setLabelsCalls as $call) { $byCard[$call['cardId']] = $call['labelIds']; }
			$ids = array_values($byCard);
			$this->assertCount(1, $ids[0]);
			$this->assertCount(1, $ids[1]);
			$this->assertNotSame($ids[0], $ids[1], 'card two must not inherit card one labels (label-cache leak regression)');
			// Comments imported with original timestamp + resolved author.
			$this->assertCount(1, $commentInserts);
			/** @var PlcComment $pc */
			$pc = $commentInserts[0];
			$this->assertSame('bob', $pc->getAuthorUid());
			$this->assertSame('Hello there', $pc->getBody());
			$this->assertSame(gmdate('Y-m-d H:i:s', 1796935384), $pc->getCreatedAt());
		}

		/** Step-2 fix: stack without a scalar title falls back to "Column N"
		 *  (was array+int TypeError before the transaction); non-scalar card
		 *  fields are skipped/emptied instead of literal "Array" text. */
		public function testMissingStackTitleFallsBackAndNonScalarCardFieldsSkipped(): void {
			$board = new Board(); $board->setId(100);
			$boards = $this->createMock(BoardService::class);
			$boards->method('create')->willReturn($board);
			$cols = $this->createMock(ColumnService::class);
			$cols->method('forBoard')->willReturn([]);
			$colTitles = [];
			$colSeq = 20;
			$cols->method('create')->willReturnCallback(function () use (&$colTitles, &$colSeq) {
				$args = func_get_args();
				$colTitles[] = $args[2];
				$c = new ColumnEntity(); $c->setId(++$colSeq); return $c;
			});
			$cards = $this->createMock(CardService::class);
			$cardDescs = [];
			$cards->method('create')->willReturnCallback(function () use (&$cardDescs) {
				$args = func_get_args();
				$cardDescs[] = $args[4];
				$c = new Card(); $c->setId(7); $c->setRevision(1); return $c;
			});
			$cards->method('setAssignees')->willReturnCallback(fn($c) => $c);
			$san = $this->createMock(HtmlSanitizerService::class);
			$san->method('sanitize')->willReturnCallback(fn($s) => $s);
			$users = $this->createMock(IUserManager::class);
			$users->method('get')->willReturn(null);
			$time = $this->createMock(ITimeFactory::class);
			$time->method('getDateTime')->willReturn(new \DateTime('2026-12-10 12:00:00'));
			$db = $this->createMock(IDBConnection::class);
			$perms = $this->createMock(PermissionService::class);
			$perms->method('effectiveRole')->willReturn(null);
			$imports = $this->createMock(ImportRecordMapper::class);
			$imports->method('findByHash')->willReturn(null);
			$commentMapper = $this->createMock(PlcCommentMapper::class);
			$commentMapper->method('insert')->willReturnCallback(fn($c) => $c);
			$svc = new DeckImporterService($imports, $boards, $cols, $cards, $this->createMock(LabelService::class), $san, $users, $time, $db, $perms, $commentMapper);

			$fixture = [
				'title' => 'Derived Board',
				'stacks' => [
					['cards' => [['title' => 'ArrayDesc', 'description' => ['x']]]],
					['title' => ['nested'], 'cards' => [['title' => 'Second']]],
				],
			];
			$tmp = tempnam(sys_get_temp_dir(), 'plcdeck');
			file_put_contents($tmp, json_encode($fixture));
			try {
				$result = $svc->importFile(['tmp_name' => $tmp, 'size' => filesize($tmp), 'name' => 'x.json'], 'alice', '');
			} finally {
				unlink($tmp);
			}
			$this->assertSame(['Column 1', 'Column 2'], $colTitles);
			$this->assertSame(['ArrayDesc', 'Second'], $result['report']['mapped']);
			$this->assertEmpty($cardDescs[0], 'non-scalar description must become empty/null, not literal "Array"');
		}
	}
}
