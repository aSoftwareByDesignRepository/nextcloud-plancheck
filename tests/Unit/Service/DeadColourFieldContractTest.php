<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * Board/card colourKey is stored + serialized by the API but rendered
 * nowhere (no tile, nav, header or card reader; no CSS consumes it).
 * The free-text "Optional colour key…" inputs in the board-create and
 * card-edit dialogs were dead friction — deleted 2026-12-11. This pins
 * them gone from the UI layer while label colourKey (validated
 * allowlist in LabelService) is explicitly out of scope and kept.
 */
final class DeadColourFieldContractTest extends TestCase {
	private string $root;

	protected function setUp(): void { $this->root = dirname(__DIR__, 3); }
	private function read(string $rel): string {
		$p = $this->root . '/' . $rel;
		self::assertFileExists($p, $rel);
		return (string)file_get_contents($p);
	}

	public function testBoardAndCardDialogsHaveNoColourKeyInput(): void {
		foreach (['js/pages/dashboard.js', 'js/pages/board.js'] as $rel) {
			$js = $this->read($rel);
			self::assertStringNotContainsString('Optional colour key', $js, "{$rel}: dead hint must stay gone");
			self::assertStringNotContainsString('plc-new-board-color', $js, "{$rel}");
			self::assertStringNotContainsString('plc-card-edit-color', $js, "{$rel}");
		}
	}

	public function testBoardCreatePayloadIsTitleOnlyAndCardSaveNeverSendsColour(): void {
		$dash = $this->read('js/pages/dashboard.js');
		self::assertStringNotContainsString("fd.get('colorKey')", $dash);
		$board = $this->read('js/pages/board.js');
		self::assertStringNotContainsString('fields.colorKey', $board);
		// The picker-free dialogs still do their real job.
		self::assertStringContainsString("PLC.api('/boards',{method:'POST',json:payload})", $dash);
	}

	public function testApiContractKeptLabelAllowlistUntouched(): void {
		// Zero contract break: services still accept/serialize colorKey.
		self::assertStringContainsString('function create(string $uid, string $title, ?string $colorKey', $this->read('lib/Service/BoardService.php'));
		self::assertStringContainsString("'colorKey' => \$board->getColorKey()", $this->read('lib/Service/BoardService.php'));
		// Label colours are a real validated concept — not part of the deletion.
		self::assertStringContainsString('public const COLOR_KEYS', $this->read('lib/Service/LabelService.php'));
	}
}
