<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * Column actions contract (FM-CB-02, calm-board spec 2026-12-21): three
 * icon-only header buttons were replaced by ONE disclosure menu. The menu
 * trigger's icon still comes from a PHP <template data-plc-icon> rendered
 * via IconCatalog (never a forked SVG path in JS, §3.3.1); the accessible
 * name stays per-column; the destructive action stays inside the menu.
 *
 * Supersedes ColumnDeleteIconContractTest (owner directive 2026-12-11:
 * delete-column was an icon-only button) after the owner's calm-board spec.
 */
final class ColumnMenuContractTest extends TestCase {
	private string $root;

	protected function setUp(): void { $this->root = dirname(__DIR__, 3); }
	private function read(string $rel): string {
		$p = $this->root . '/' . $rel;
		self::assertFileExists($p, $rel);
		return (string)file_get_contents($p);
	}

	public function testBoardTemplateProvidesMenuIconViaCatalog(): void {
		$tpl = $this->read('templates/board.php');
		self::assertStringContainsString('<template data-plc-icon="menu">', $tpl);
		self::assertStringContainsString("IconCatalog::render('menu')", $tpl);
		self::assertStringContainsString("'menu' =>", $this->read('lib/Service/IconCatalog.php'));
	}

	public function testBoardJsClonesMenuIconAndKeepsPerColumnAriaLabel(): void {
		$js = $this->read('js/pages/board.js');
		self::assertStringContainsString("badgeIcon('menu')", $js, 'JS must clone the PHP icon template');
		self::assertStringContainsString('plc-column__menu-trigger', $js);
		self::assertStringContainsString("t('Column actions')+': '+col.title", $js, 'per-column accessible name must stay');
		foreach (['settings', 'left', 'right', 'delete'] as $action) {
			self::assertStringContainsString("'data-column-action':action", $js, 'menu item ' . $action);
		}
		self::assertStringNotContainsString('plc-column__delete', $js, 'the old standalone delete button stays gone');
		self::assertStringNotContainsString("t('Move column left')", $js, 'the old standalone reorder buttons stay gone');
		self::assertStringNotContainsString('<svg', $js, 'no forked SVG paths in JS (§3.3.1)');
	}
}
