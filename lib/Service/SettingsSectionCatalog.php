<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Service;
use OCP\IL10N;

/**
 * Single source of truth for split settings pages (family pattern,
 * adapted from TicketCheck SettingsSectionCatalog).
 *
 * Routes pin their {section} requirement to routeRequirement(), the
 * controller validates/dispatches through this catalog, navigation and
 * the §3.12 tab row derive labels from it, and js/pages/settings.js mirrors
 * LEGACY_ANCHORS for old /settings#anchor bookmarks. Contract tests pin
 * all artifacts together so a drifting copy fails the build.
 */
final class SettingsSectionCatalog {
	public const SECTIONS = ['access','boards','license','agent','import','administration','personal','support'];
	public const HIDDEN_SECTIONS = [];
	/** Admin-only sections; personal+support are for any logged-in user. */
	public const ADMIN_SECTIONS = ['access','boards','license','agent','import','administration'];
	public const LEGACY_ANCHORS = [
		'plc-access-form' => 'access',
		'plc-import-form' => 'import',
		'plc-orphans' => 'administration',
		'plc-license-key' => 'license',
	];

	/** @return list<string> */
	public static function routableSections(): array { return array_values(array_diff(self::SECTIONS, self::HIDDEN_SECTIONS)); }
	public static function routeRequirement(): string { return implode('|', self::routableSections()); }
	public function isSection(string $section): bool { return in_array($section, self::routableSections(), true); }
	public function isAdminSection(string $section): bool { return in_array($section, self::ADMIN_SECTIONS, true); }
	public static function defaultSectionFor(bool $isAdmin): string { return $isAdmin ? 'access' : 'personal'; }

	/** @return list<string> sections visible in nav/chips for this caller */
	public static function visibleSections(bool $isAdmin): array {
		return $isAdmin ? self::routableSections() : ['personal','support'];
	}

	public function label(IL10N $l, string $section): string {
		return match ($section) {
			'access' => $l->t('Access control'),
			'boards' => $l->t('Board defaults'),
			'license' => $l->t('License'),
			'agent' => $l->t('AI access (MCP)'),
			'import' => $l->t('Import a Deck board'),
			'administration' => $l->t('Housekeeping & transfer'),
			'personal' => $l->t('Personal settings'),
			'support' => $l->t('Support & us'),
			default => $l->t('Settings'),
		};
	}

	public function navLabel(IL10N $l, string $section): string {
		return match ($section) {
			'access' => $l->t('Access'),
			'boards' => $l->t('Boards'),
			'license' => $l->t('License'),
			'agent' => $l->t('AI access'),
			'import' => $l->t('Import'),
			'administration' => $l->t('Administration'),
			'personal' => $l->t('Personal'),
			'support' => $l->t('Support'),
			default => $l->t('Settings'),
		};
	}

	public function help(IL10N $l, string $section): string {
		return match ($section) {
			'access' => $l->t('Who can open PlanCheck, who administers it, and whether guests may use the portal.'),
			'boards' => $l->t('Defaults applied to new boards and uploads.'),
			'license' => $l->t('Your PLC2 license key for guest portal, evidence chain and companion features.'),
			'agent' => $l->t('Connect an AI assistant with a scoped token (rides your PLC2 seat).'),
			'import' => $l->t('Bring a Nextcloud Deck board into PlanCheck.'),
			'administration' => $l->t('Housekeeping: orphaned boards and configuration transfer.'),
			'personal' => $l->t('Your own PlanCheck preferences.'),
			'support' => $l->t('Help, partner offers and more from Software by Design.'),
			default => '',
		};
	}
}
