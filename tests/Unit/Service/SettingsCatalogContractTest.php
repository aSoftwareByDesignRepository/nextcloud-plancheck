<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Service\SettingsSectionCatalog;
use PHPUnit\Framework\TestCase;

/**
 * AC-2.5/2.7 + NN-UI-01: the catalog is the single source — routes pin
 * to it, partials exist, dead mega-page leftovers stay dead, and the
 * JS legacy-anchor mirror matches the PHP map.
 */
final class SettingsCatalogContractTest extends TestCase {
	private string $root;

	protected function setUp(): void { $this->root = dirname(__DIR__, 3); }
	private function read(string $rel): string {
		$p = $this->root . '/' . $rel;
		self::assertFileExists($p, $rel);
		return (string)file_get_contents($p);
	}

	public function testRouteRequirementMatchesCatalog(): void {
		$routes = require $this->root . '/appinfo/routes.php';
		$found = null;
		foreach ($routes['routes'] as $r) {
			if (($r['name'] ?? '') === 'page#settingsSection') $found = $r;
		}
		self::assertNotNull($found, 'page#settingsSection route missing');
		self::assertSame(SettingsSectionCatalog::routeRequirement(), $found['requirements']['section'] ?? null);
		// Legacy /settings route name preserved (AC-2.1).
		$names = array_column($routes['routes'], 'name');
		self::assertContains('page#settings', $names);
	}

	public function testEverySlugHasPartialAndAdministrationIncludesTransferOnce(): void {
		foreach (SettingsSectionCatalog::routableSections() as $slug) {
			self::assertFileExists($this->root . '/templates/parts/settings/' . $slug . '.php', "missing partial for {$slug}");
		}
		$admin = $this->read('templates/parts/settings/administration.php');
		self::assertStringContainsString('/transfer.php', $admin);
		$all = '';
		foreach (glob($this->root . '/templates/parts/settings/*.php') ?: [] as $f) {
			if (basename($f) === 'transfer.php') continue;
			$all .= file_get_contents($f);
		}
		self::assertSame(1, substr_count($all, 'transfer.php'), 'transfer partial must be included by exactly one section partial');
	}

	public function testDeadPartialsGoneAndSingleNotifOptoutSite(): void {
		self::assertFileDoesNotExist($this->root . '/templates/settings/admin.php');
		self::assertFileDoesNotExist($this->root . '/templates/settings/personal.php');
		$hits = 0;
		foreach (glob($this->root . '/templates/**/*.php') ?: [] as $f) { $hits += substr_count((string)file_get_contents($f), 'id="plc-notif-optout"'); }
		foreach (glob($this->root . '/templates/parts/settings/*.php') ?: [] as $f) { $hits += substr_count((string)file_get_contents($f), 'id="plc-notif-optout"'); }
		self::assertSame(1, $hits, 'exactly one plc-notif-optout definition site');
	}

	public function testNoRawTextareasOrOnePerLineKeysInSettingsTemplates(): void {
		foreach (SettingsSectionCatalog::routableSections() as $slug) {
			$body = $this->read('templates/parts/settings/' . $slug . '.php');
			// 'agent' is a synced _shared/agent-auth partial — its readonly
			// plc-agent-config <textarea> is the spec'd MCP config copy field
			// (OC-OV-4), not a user-input one-per-line list.
			if ($slug !== 'agent') {
				self::assertStringNotContainsString('<textarea', $body, "{$slug} must not contain a textarea");
			}
			self::assertStringNotContainsString('one per line', $body, "{$slug} must not mention one-per-line");
		}
		$shell = $this->read('templates/settings.php');
		self::assertStringContainsString('Settings pages', $shell);
	}

	/**
	 * §3.12 tabs, not pill chips: the settings shell renders text tabs
	 * (underline on aria-current only). The bordered pill chip bar is the
	 * retired defect — it must not come back in template or css.
	 */
	public function testSettingsShellUses312TabsNotPillChips(): void {
		$shell = $this->read('templates/settings.php');
		self::assertStringContainsString('plc-settings-tabs__row', $shell);
		self::assertStringContainsString('plc-settings-tab', $shell);
		self::assertStringContainsString('aria-current="page"', $shell);
		self::assertStringNotContainsString('plc-settings-chip', $shell);
		$css = $this->read('css/app.css');
		self::assertStringNotContainsString('plc-settings-chip', $css, 'pill chip styles must stay deleted');
		self::assertStringContainsString('.plc-settings-tab[aria-current="page"]', $css);
		self::assertStringContainsString('border-bottom:2px solid transparent', $css);
		self::assertStringContainsString('.plc-settings-tab:hover', $css);
	}

	/**
	 * Access progressive disclosure: allow-list pickers live in wrappers
	 * settings.js hides unless mode=restricted (hidden != cleared), and
	 * the tab row keeps its §3.12 arrow-key focus travel.
	 */
	public function testAccessDisclosureHooksAndTabKeys(): void {
		$access = $this->read('templates/parts/settings/access.php');
		self::assertStringContainsString('id="plc-allowed-users-field"', $access);
		self::assertStringContainsString('id="plc-allowed-groups-field"', $access);
		$js = $this->read('js/pages/settings.js');
		self::assertStringContainsString('plc-allowed-users-field', $js);
		self::assertStringContainsString('plc-allowed-groups-field', $js);
		self::assertStringContainsString('ArrowRight', $js);
		self::assertStringContainsString('ArrowLeft', $js);
	}

	public function testLegacyAnchorMirrorMatchesJs(): void {
		$js = $this->read('js/pages/settings.js');
		foreach (SettingsSectionCatalog::LEGACY_ANCHORS as $anchor => $slug) {
			self::assertStringContainsString("'{$anchor}':'{$slug}'", $js, "JS legacy mirror missing {$anchor}");
		}
	}

	/**
	 * AC-4.7 named regression (SETTINGS-PAGES-STANDARD §1.1 stuck-ON class):
	 * every settings switch is hidden-0 + checkbox-1 under one name
	 * (FormData last-wins), and settings.js syncs from `checked` only —
	 * never from the hidden companion's value.
	 */
	public function testEverySettingsSwitchHasFormDataContractAndCheckedSync(): void {
		$switches = [
			'access.php' => ['plc-guest-enabled', 'guestPortalEnabled'],
			'boards.php' => ['plc-chain-default', 'evidenceChainDefault'],
			'personal.php' => ['plc-notif-optout', 'notifOptout'],
		];
		foreach ($switches as $file => [$id, $name]) {
			$body = $this->read('templates/parts/settings/' . $file);
			self::assertMatchesRegularExpression(
				'/<input type="hidden" name="' . preg_quote($name, '/') . '" value="0"><input type="checkbox" name="'
					. preg_quote($name, '/') . '" id="' . preg_quote($id, '/') . '" value="1">/',
				$body,
				"{$file}: {$id} must be the hidden-0 + checkbox-1 pair"
			);
		}
		$js = $this->read('js/pages/settings.js');
		foreach (['plc-guest-enabled', 'plc-chain-default', 'plc-notif-optout'] as $id) {
			self::assertStringContainsString("$('{$id}').checked", $js, "settings.js must read {$id} via .checked");
		}
		self::assertStringNotContainsString("value==='1'", $js, 'stuck-ON class: never decide a switch by value===\'1\'');
	}

	public function testCatalogVisibilityAndDefaults(): void {
		self::assertSame(['personal', 'support'], SettingsSectionCatalog::visibleSections(false));
		self::assertSame(SettingsSectionCatalog::routableSections(), SettingsSectionCatalog::visibleSections(true));
		self::assertSame('access', SettingsSectionCatalog::defaultSectionFor(true));
		self::assertSame('personal', SettingsSectionCatalog::defaultSectionFor(false));
		$cat = new SettingsSectionCatalog();
		self::assertTrue($cat->isAdminSection('license'));
		self::assertFalse($cat->isAdminSection('personal'));
	}
}
