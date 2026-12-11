<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * Board page design contract (TicketCheck tc-kanban recipe, owner
 * directive 2026-12-11): grid lanes, accent-topped tinted columns,
 * dashed dragover outline, colour-dot label chips, avatar assignees,
 * icon badges via PHP templates, empty-column hint — and none of the
 * retired defects (stray drop-indicator div, JS-hidden mobile columns,
 * raw-uid assignee pills, labels fetch racing first paint).
 */
final class KanbanDesignContractTest extends TestCase {
	private string $root;

	protected function setUp(): void { $this->root = dirname(__DIR__, 3); }
	private function read(string $rel): string {
		$p = $this->root . '/' . $rel;
		self::assertFileExists($p, $rel);
		return (string)file_get_contents($p);
	}

	public function testKanbanCssRecipe(): void {
		$css = $this->read('css/app.css');
		self::assertStringContainsString('grid-template-columns:repeat(auto-fit,minmax(min(17rem,100%),1fr))', $css, 'grid lanes');
		self::assertStringContainsString('border-top:4px solid var(--plc-kanban-accent)', $css, 'accent top border');
		self::assertStringContainsString('.plc-column--dragover', $css, 'dragover outline');
		self::assertStringContainsString('.plc-column__empty', $css, 'empty hint');
		self::assertStringContainsString('.plc-column__marker', $css, 'column dot marker');
		self::assertStringContainsString('[data-color="red"]', $css, 'label colour dots');
		self::assertStringContainsString('.plc-avatar', $css, 'assignee avatars');
		self::assertStringContainsString('.plc-add-card', $css, 'dashed add-card');
		self::assertStringNotContainsString('.plc-drop-indicator', $css, 'retired drop div stays gone');
		self::assertStringNotContainsString('.plc-column-pills', $css, 'retired mobile pill switcher stays gone');
		self::assertStringContainsString('@media (prefers-reduced-motion:reduce)', $css);
	}

	public function testBoardJsStructure(): void {
		$js = $this->read('js/pages/board.js');
		self::assertStringContainsString('labelsPromise', $js, 'labels race fix');
		self::assertStringContainsString('ensureLabels()', $js);
		self::assertStringContainsString('plc-column--dragover', $js, 'dragover class toggle');
		self::assertStringContainsString('plc-column__empty', $js, 'empty hint rendered');
		self::assertStringContainsString('plc-column--done', $js, 'done-title accent');
		self::assertStringContainsString('plc-avatar', $js, 'avatar assignees');
		self::assertStringContainsString('plc-kanban-card--dragging', $js, 'dragging state');
		self::assertStringNotContainsString('plc-drop-indicator', $js);
		self::assertStringNotContainsString('plc-column-pills', $js);
		self::assertStringNotContainsString('innerWidth<768', $js, 'no JS column hiding');
		self::assertStringNotContainsString('<svg', $js, 'icons via PHP templates only (§3.3.1)');
	}

	public function testBoardTemplateIconSet(): void {
		$tpl = $this->read('templates/board.php');
		foreach (['trash-2', 'calendar', 'check-circle', 'calendar-clock'] as $name) {
			self::assertStringContainsString('data-plc-icon="' . $name . '"', $tpl, $name);
			self::assertStringContainsString("IconCatalog::render('{$name}')", $tpl, $name);
		}
	}
}
