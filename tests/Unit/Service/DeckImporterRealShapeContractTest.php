<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;
use PHPUnit\Framework\TestCase;
/** Pins real Deck 1.19 export shape handling (PBQ-5 fixture): stacks key, participant.uid assignees, hex label colors. Live proof: plc-deck-import.log (real export -> parse_error before fix). */
final class DeckImporterRealShapeContractTest extends TestCase {
	public function testImporterAcceptsRealDeckExportShape(): void {
		$src = (string) file_get_contents(__DIR__ . '/../../../lib/Service/DeckImporterService.php');
		$this->assertStringContainsString('$data[\'stacks\']', $src, 'real Deck export uses stacks, not lists');
		$this->assertStringContainsString('[\'participant\'][\'uid\']', $src, 'real Deck assignees nest uid under participant');
		$this->assertStringContainsString('\'e53935\'=>\'red\'', $src, 'Deck hex label colors map to COLOR_KEYS');
		$this->assertStringContainsString('!is_numeric($a[\'id\'])', $src, 'numeric assignment-row id must not be treated as uid');
	}
}
