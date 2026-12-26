<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud DB-Standards (auto-generated)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Tables that must exist after plancheck's current migrations ran —
 * every table ever created minus those intentionally dropped by later
 * migrations. Schema-repair (Ensure*Schema) and schema-readiness probes
 * use EXPECTED_TABLES; uninstall drop lists use UninstallDropTables::TABLES
 * (which deliberately keeps dropped legacy tables for complete cleanup).
 *
 * Regenerate via:
 *     php scripts/check-nextcloud-db-standards.php sync-uninstall --app=plancheck
 */
namespace OCA\PlanCheck\Repair;

final class SchemaTableCatalog
{
	/** @var list<string> */
	public const EXPECTED_TABLES = [
		'plc_activity',
		'plc_agent_audit',
		'plc_agent_tokens',
		'plc_agent_webhooks',
		'plc_attachments',
		'plc_board_shares',
		'plc_boards',
		'plc_card_assignees',
		'plc_card_labels',
		'plc_cards',
		'plc_chain',
		'plc_checkitems',
		'plc_columns',
		'plc_comments',
		'plc_guest_tokens',
		'plc_imports',
		'plc_labels',
		'plc_links',
		'plc_mobile_idem',
		'plc_time_bookings',
	];

	/** @var list<string> tables dropped intentionally by later migrations */
	public const DROPPED_LEGACY_TABLES = [
		'plc_card_deps',
		'plc_card_watchers',
		'plc_saved_views',
		'plc_templates',
	];
}
