<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * Delete-column is an icon-only button (§3.3.1): the trash SVG comes from
 * a PHP <template data-plc-icon> rendered via IconCatalog — never a
 * forked path or visible text label in the cramped column header. The
 * aria-label ("Delete column <title>") is the accessible name and must
 * stay. Owner directive 2026-12-11.
 */
final class ColumnDeleteIconContractTest extends TestCase {
	private string $root;

	protected function setUp(): void { $this->root = dirname(__DIR__, 3); }
	private function read(string $rel): string {
		$p = $this->root . '/' . $rel;
		self::assertFileExists($p, $rel);
		return (string)file_get_contents($p);
	}

	public function testBoardTemplateProvidesTrashIconViaCatalog(): void {
		$tpl = $this->read('templates/board.php');
		self::assertStringContainsString('<template data-plc-icon="trash-2">', $tpl);
		self::assertStringContainsString("IconCatalog::render('trash-2')", $tpl);
		self::assertStringContainsString("'trash-2' =>", $this->read('lib/Service/IconCatalog.php'));
	}

	public function testBoardJsClonesIconAndKeepsAriaLabel(): void {
		$js = $this->read('js/pages/board.js');
		self::assertStringContainsString('template[data-plc-icon="trash-2"]', $js, 'JS must clone the PHP icon template');
		self::assertStringContainsString('plc-column__delete', $js);
		self::assertStringContainsString("t('Delete column')+' '+col.title", $js, 'accessible name must stay');
		self::assertStringNotContainsString("text:t('Delete column')", $js, 'visible text label must stay gone');
		self::assertStringNotContainsString('<svg', $js, 'no forked SVG paths in JS (§3.3.1)');
	}
}
