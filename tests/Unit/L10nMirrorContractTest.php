<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * NC loads JS translations from l10n/<lang>.js (Util::addTranslations);
 * the .json catalogs alone only feed server-side PHP l10n. PlanCheck
 * shipped json-only, so all JS-side t() strings silently fell back to
 * English for German users (server-side welcome seeding worked, which
 * masked it). Pin json↔js mirror parity so the catalogs cannot drift
 * apart again; regenerate via scripts/regenerate-l10n-js.php.
 */
final class L10nMirrorContractTest extends TestCase
{
	public function testEveryJsonCatalogHasJsMirrorWithSameKeys(): void
	{
		$l10nDir = __DIR__ . '/../../l10n';
		$jsons = glob($l10nDir . '/*.json') ?: [];
		self::assertNotEmpty($jsons, 'expected at least the en/de catalogs');
		foreach ($jsons as $jsonFile) {
			$lang = basename($jsonFile, '.json');
			$jsFile = $l10nDir . '/' . $lang . '.js';
			self::assertFileExists($jsFile, $lang . '.json needs a .js mirror or JS t() falls back to English');
			$cat = json_decode((string)file_get_contents($jsonFile), true, 512, JSON_THROW_ON_ERROR);
			$js = (string)file_get_contents($jsFile);
			self::assertStringContainsString('OC.L10N.register(', $js, $lang . '.js');
			self::assertStringContainsString('"plancheck"', $js, $lang . '.js');
			foreach (array_keys($cat['translations'] ?? []) as $key) {
				$needle = json_encode($key, JSON_UNESCAPED_UNICODE);
				self::assertStringContainsString($needle, $js, $lang . '.js missing key: ' . $key);
			}
		}
	}
}
