<?php

declare(strict_types=1);

/**
 * PlanCheck transfer manifest — every appconfig key the app writes and
 * every plc_* table classified exactly once (gate:
 * scripts/check-config-transfer-manifest.py). Classifications mirror the
 * ticketcheck precedents: instance-bound credential/file tables stay
 * internal, cross-app ids travel verbatim (dead links degrade to the
 * muted chip), audit provenance (comment/activity actors, incl. the
 * 'guest' marker) is carried verbatim.
 */

namespace OCA\PlanCheck\ConfigTransfer;

final class TransferManifest extends AbstractTransferManifest
{
	private const SCHEMA_VERSION = 1;

	public function schemaVersion(): int
	{
		return self::SCHEMA_VERSION;
	}

	/** @return array<string,array> */
	public function keys(): array
	{
		return self::normaliseKeys([
			// ── access door (Settings → Access): app-local appconfig, no
			// platform restriction mirror → no mirrored keys; the door
			// fails closed on empty scopes, so no cross-key invariant
			// needs an atomic writer (ticketcheck precedent) ──
			'access_mode' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'access_allowed_users' => ['class' => 'plain', 'security' => true, 'refs' => ['kind' => 'uid_list_json'], 'section' => 'access'],
			'access_allowed_groups' => ['class' => 'plain', 'security' => true, 'refs' => ['kind' => 'gid_list_json'], 'section' => 'access'],
			'app_admin_users' => ['class' => 'plain', 'security' => true, 'refs' => ['kind' => 'uid_list_json'], 'section' => 'access'],
			'app_admin_group' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'guest_portal_enabled' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			// Admin policy: may users mint their own AI tokens (agent-auth pack).
			'agent_self_mint' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			// ── feature/attachment policy ──
			'evidence_chain_default' => ['class' => 'plain', 'section' => 'access'],
			'attachment_max_mb' => ['class' => 'plain', 'section' => 'access'],
			// ── license material — redacted inside the encrypted container,
			// never on the wire ──
			'license_key' => ['class' => 'secret', 'section' => 'license'],
			// ── internal bookkeeping — never transferred ──
			'schema_version' => 'internal',
			'installed_version' => 'internal',
			'enabled' => 'internal',
			'transfer_receipts' => 'internal',
			'transfer_job_state' => 'internal',
			'transfer_last_import_at' => 'internal',
		]);
	}

	/** @return array<string,array> */
	public function tables(): array
	{
		return self::normaliseTables([
			// ══ boards + structure ══
			'plc_boards' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['owner_uid', 'title', 'created_at'],
				'uid_ref' => ['owner_uid']],
			// participant_id is a uid OR a gid by ptype — carried verbatim
			// (group ids are stable across instances; remapping by uid
			// would corrupt group shares).
			'plc_board_shares' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['board_id', 'ptype', 'participant_id'],
				'fk' => ['board_id' => 'plc_boards'], 'depends_on' => ['plc_boards']],
			'plc_columns' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['board_id', 'position'],
				'fk' => ['board_id' => 'plc_boards'], 'depends_on' => ['plc_boards']],
			'plc_labels' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['board_id', 'title', 'color_key'],
				'fk' => ['board_id' => 'plc_boards'], 'depends_on' => ['plc_boards']],

			// ══ cards + satellites ══
			// Cards have no honest natural key (titles repeat) → seed-if-empty.
			'plc_cards' => ['class' => 'business', 'strategy' => 'seed-if-empty',
				'fk' => ['board_id' => 'plc_boards', 'column_id' => 'plc_columns'],
				'depends_on' => ['plc_boards', 'plc_columns'],
				// S8 recurrence anchor: remapped with the card ids; an
				// occurrence whose root is not in the bundle lands with a
				// NULL anchor (fk_late semantics) instead of a dangling id.
				'fk_late' => ['recurrence_source_id' => 'plc_cards'],
				'uid_ref' => ['created_by']],
			'plc_card_assignees' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['card_id', 'uid'],
				'fk' => ['card_id' => 'plc_cards'], 'depends_on' => ['plc_cards'],
				'uid_ref' => ['uid']],
			'plc_card_watchers' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['card_id', 'uid'],
				'fk' => ['card_id' => 'plc_cards'], 'depends_on' => ['plc_cards'],
				'uid_ref' => ['uid']],
			'plc_card_labels' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['card_id', 'label_id'],
				'fk' => ['card_id' => 'plc_cards', 'label_id' => 'plc_labels'],
				'depends_on' => ['plc_cards', 'plc_labels']],
			'plc_checkitems' => ['class' => 'business', 'strategy' => 'seed-if-empty',
				'fk' => ['card_id' => 'plc_cards'], 'depends_on' => ['plc_cards']],
			// author_uid mixes NC uids with the 'guest' marker → provenance
			// carried verbatim (ticketcheck created_by precedent).
			'plc_comments' => ['class' => 'business', 'strategy' => 'seed-if-empty',
				'fk' => ['card_id' => 'plc_cards'], 'depends_on' => ['plc_cards']],
			// Cross-app link targets (projectcheck/ticketcheck ids) travel
			// verbatim; unresolvable targets degrade to the muted dead-link
			// chip on the target instance (FM-10).
			'plc_links' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['card_id', 'target_app', 'target_type', 'target_id'],
				'fk' => ['card_id' => 'plc_cards'], 'depends_on' => ['plc_cards'],
				'uid_ref' => ['created_by']],

			// S8 (FM-DP-04): card dependencies are board data. board_id is
			// recomputed through the FK map; a row whose cards are missing
			// is skipped by the engine like any unresolved FK.
			'plc_card_deps' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['from_card_id', 'to_card_id'],
				'fk' => ['board_id' => 'plc_boards', 'from_card_id' => 'plc_cards', 'to_card_id' => 'plc_cards'],
				'depends_on' => ['plc_boards', 'plc_cards']],

			// ══ activity + evidence chain ══
			// actor_uid verbatim (may carry the 'guest' marker). card_id is
			// nullable → fk_late so board-level rows always land.
			'plc_activity' => ['class' => 'business', 'strategy' => 'seed-if-empty',
				'fk' => ['board_id' => 'plc_boards'], 'depends_on' => ['plc_boards'],
				'fk_late' => ['card_id' => 'plc_cards']],
			'plc_chain' => ['class' => 'business', 'strategy' => 'seed-if-empty',
				'fk' => ['board_id' => 'plc_boards'], 'depends_on' => ['plc_boards', 'plc_activity'],
				'fk_late' => ['activity_id' => 'plc_activity']],

			// ══ instance-bound — never transferred ══
			// Attachments live in the source instance's Files (file_ref is a
			// source-instance node id) — ticketcheck precedent.
			'plc_attachments' => ['class' => 'internal'],
			// Guest tokens are credentials (hashed at rest, scoped to this
			// instance's sessions) — reissue on the target.
			'plc_guest_tokens' => ['class' => 'internal'],
			// Companion idempotency ledger — per-instance replay state.
			'plc_mobile_idem' => ['class' => 'internal'],
			// Bookings reference ProjectCheck entry ids on this instance.
			'plc_time_bookings' => ['class' => 'internal'],
			// Import dedupe hashes — per-instance.
			'plc_imports' => ['class' => 'internal'],
			// Personal saved views are user preferences (same class as the
			// notification opt-out): excluded from board transfer on purpose.
			// A deleted user's rows are removed by SavedViewUserDeletedListener.
			'plc_saved_views' => ['class' => 'internal'],
			// Personal templates are user preferences like saved views:
			// excluded from board transfer; TemplateUserDeletedListener
			// removes them with the account.
			'plc_templates' => ['class' => 'internal'],
		]);
	}
}
