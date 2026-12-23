<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;

/**
 * PlanCheck schema v1 — PRODUCT-SPEC §11.1 (logical), made portable:
 * no DB-level foreign keys (logical refs, family standard), booleans as
 * SMALLINT 0/1, enums as STRING (validated in services; portable to
 * PostgreSQL), timestamps as DATETIME strings 'Y-m-d H:i:s' UTC.
 *
 * Logged additions beyond the spec's logical schema (IMPLEMENTATION-MATRIX):
 * - plc_time_bookings (PBQ-3: booking idempotency keys + sourceKey store)
 * - plc_imports (import file-hash dedupe + report state)
 * - plc_chain.seq + payload_hash (ordering/verification, tourcheck pattern)
 * - plc_mobile_idem.request_hash + response_json (US-801 AC-2 mismatch)
 * - surrogate id PKs on plc_card_assignees/plc_card_labels (QBMapper needs
 *   an id; the spec's composite PKs become UNIQUE indexes instead)
 * Idempotent: every create is inside a hasTable() guard; index/column
 * names ≤ 30 chars.
 */
final class PlanCheckSchema
{
	public const TABLES = [
		'plc_boards', 'plc_board_shares', 'plc_columns', 'plc_cards',
		'plc_card_assignees', 'plc_labels', 'plc_card_labels', 'plc_checkitems',
		'plc_comments', 'plc_attachments', 'plc_links', 'plc_activity',
		'plc_chain', 'plc_guest_tokens', 'plc_mobile_idem',
		'plc_time_bookings', 'plc_imports', 'plc_card_watchers', 'plc_saved_views', 'plc_templates', 'plc_card_deps',
	];

	public static function apply(ISchemaWrapper $schema): bool
	{
		$changed = false;
		$id = static function ($t): void {
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		};
		$dt = static function ($t, string $name, bool $notnull = true): void {
			$t->addColumn($name, Types::DATETIME, ['notnull' => $notnull]);
		};
		$str = static function ($t, string $name, int $len, bool $notnull = true, ?string $def = null) {
			$o = ['notnull' => $notnull, 'length' => $len];
			if ($def !== null) {
				$o['default'] = $def;
			}
			$t->addColumn($name, Types::STRING, $o);
		};
		$int = static function ($t, string $name, bool $notnull = true, int $def = 0, bool $unsigned = false): void {
			$t->addColumn($name, $unsigned ? Types::BIGINT : Types::INTEGER, ['notnull' => $notnull, 'default' => $def, 'unsigned' => $unsigned]);
		};

		if (!$schema->hasTable('plc_boards')) {
			$t = $schema->createTable('plc_boards');
			$id($t);
			$str($t, 'owner_uid', 64);
			$str($t, 'title', 191);
			$str($t, 'color_key', 32, false);
			$int($t, 'flags');
			$dt($t, 'created_at');
			$dt($t, 'updated_at');
			$dt($t, 'deleted_at', false);
			$t->setPrimaryKey(['id'], 'plc_boards_pk');
			$t->addIndex(['owner_uid'], 'plc_boards_owner');
			$changed = true;
		}

		if (!$schema->hasTable('plc_board_shares')) {
			$t = $schema->createTable('plc_board_shares');
			$id($t);
			$int($t, 'board_id', true, 0, true);
			$str($t, 'ptype', 8);
			$str($t, 'participant_id', 191);
			$str($t, 'role', 16, true, 'viewer');
			$dt($t, 'created_at');
			$t->setPrimaryKey(['id'], 'plc_shares_pk');
			$t->addUniqueIndex(['board_id', 'ptype', 'participant_id'], 'plc_shares_uniq');
			$t->addIndex(['participant_id', 'ptype'], 'plc_shares_part');
			$changed = true;
		}

		if (!$schema->hasTable('plc_columns')) {
			$t = $schema->createTable('plc_columns');
			$id($t);
			$int($t, 'board_id', true, 0, true);
			$str($t, 'title', 191);
			$int($t, 'position');
			$t->addColumn('wip_limit', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('is_done', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$dt($t, 'deleted_at', false);
			$t->setPrimaryKey(['id'], 'plc_columns_pk');
			$t->addIndex(['board_id', 'position'], 'plc_columns_board');
			$changed = true;
		}

		if (!$schema->hasTable('plc_cards')) {
			$t = $schema->createTable('plc_cards');
			$id($t);
			$int($t, 'board_id', true, 0, true);
			$int($t, 'column_id', true, 0, true);
			$str($t, 'title', 500);
			$t->addColumn('description_md', Types::TEXT, ['notnull' => false]);
			$int($t, 'position');
			$dt($t, 'start_at', false);
			$dt($t, 'due_at', false);
			$t->addColumn('est_minutes', Types::INTEGER, ['notnull' => false]);
			$str($t, 'color_key', 32, false);
			$int($t, 'revision', true, 1);
			$str($t, 'created_by', 64);
			$dt($t, 'created_at');
			$dt($t, 'updated_at');
			$dt($t, 'deleted_at', false);
			$t->setPrimaryKey(['id'], 'plc_cards_pk');
			$t->addIndex(['board_id', 'column_id', 'position'], 'plc_cards_board');
			$t->addIndex(['column_id', 'position'], 'plc_cards_col');
			$t->addIndex(['due_at'], 'plc_cards_due');
			$t->addColumn('blocked', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('blocked_reason', Types::STRING, ['notnull' => false, 'length' => 190]);
			$t->addColumn('blocked_at', Types::DATETIME, ['notnull' => false]);
			$t->addIndex(['blocked'], 'plc_cards_blocked');
			/* S8 (FM-DP-03): recurrence rule (RRULE subset), series anchor and
			   occurrence index. The unique index is the idempotency guarantee:
			   a retried completion can never mint a duplicate next card. */
			$t->addColumn('recurrence', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('recurrence_source_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('recurrence_index', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addUniqueIndex(['recurrence_source_id', 'recurrence_index'], 'plc_cards_recurrence_uniq');
			$changed = true;
		}

		/* S5/S8 (FM-SG-01, FM-DP-03): additive card columns for existing
		   installs. Same hasColumn guards as the table creates, so fresh and
		   upgraded databases converge. */
		if ($schema->hasTable('plc_cards')) {
			$t = $schema->getTable('plc_cards');
			if (!$t->hasColumn('blocked')) { $t->addColumn('blocked', Types::SMALLINT, ['notnull' => true, 'default' => 0]); $changed = true; }
			if (!$t->hasColumn('blocked_reason')) { $t->addColumn('blocked_reason', Types::STRING, ['notnull' => false, 'length' => 190]); $changed = true; }
			if (!$t->hasColumn('blocked_at')) { $t->addColumn('blocked_at', Types::DATETIME, ['notnull' => false]); $changed = true; }
			if (!$t->hasIndex('plc_cards_blocked')) { $t->addIndex(['blocked'], 'plc_cards_blocked'); $changed = true; }
			if (!$t->hasColumn('recurrence')) { $t->addColumn('recurrence', Types::STRING, ['notnull' => false, 'length' => 255]); $changed = true; }
			if (!$t->hasColumn('recurrence_source_id')) { $t->addColumn('recurrence_source_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]); $changed = true; }
			if (!$t->hasColumn('recurrence_index')) { $t->addColumn('recurrence_index', Types::INTEGER, ['notnull' => true, 'default' => 0]); $changed = true; }
			if (!$t->hasIndex('plc_cards_recurrence_uniq')) { $t->addUniqueIndex(['recurrence_source_id', 'recurrence_index'], 'plc_cards_recurrence_uniq'); $changed = true; }
		}

		if (!$schema->hasTable('plc_card_assignees')) {
			$t = $schema->createTable('plc_card_assignees');
			$id($t);
			$int($t, 'card_id', true, 0, true);
			$str($t, 'uid', 64);
			$t->setPrimaryKey(['id'], 'plc_assignees_pk');
			$t->addUniqueIndex(['card_id', 'uid'], 'plc_assignees_uniq');
			$t->addIndex(['uid'], 'plc_assignees_uid');
			$changed = true;
		}

		if (!$schema->hasTable('plc_labels')) {
			$t = $schema->createTable('plc_labels');
			$id($t);
			$int($t, 'board_id', true, 0, true);
			$str($t, 'title', 100);
			$str($t, 'color_key', 32);
			$t->setPrimaryKey(['id'], 'plc_labels_pk');
			$t->addIndex(['board_id'], 'plc_labels_board');
			$changed = true;
		}

		if (!$schema->hasTable('plc_card_labels')) {
			$t = $schema->createTable('plc_card_labels');
			$id($t);
			$int($t, 'card_id', true, 0, true);
			$int($t, 'label_id', true, 0, true);
			$t->setPrimaryKey(['id'], 'plc_cardlabels_pk');
			$t->addUniqueIndex(['card_id', 'label_id'], 'plc_cardlab_uniq');
			$changed = true;
		}

		if (!$schema->hasTable('plc_checkitems')) {
			$t = $schema->createTable('plc_checkitems');
			$id($t);
			$int($t, 'card_id', true, 0, true);
			$str($t, 'title', 500);
			$t->addColumn('is_done', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$int($t, 'position');
			$t->setPrimaryKey(['id'], 'plc_checkitems_pk');
			$t->addIndex(['card_id', 'position'], 'plc_checkitems_card');
			$changed = true;
		}

		if (!$schema->hasTable('plc_comments')) {
			$t = $schema->createTable('plc_comments');
			$id($t);
			$int($t, 'card_id', true, 0, true);
			$str($t, 'author_uid', 64);
			$t->addColumn('body', Types::TEXT, ['notnull' => true]);
			$dt($t, 'created_at');
			$dt($t, 'edited_at', false);
			$dt($t, 'deleted_at', false);
			$t->setPrimaryKey(['id'], 'plc_comments_pk');
			$t->addIndex(['card_id', 'created_at'], 'plc_comments_card');
			$changed = true;
		}

		if (!$schema->hasTable('plc_attachments')) {
			$t = $schema->createTable('plc_attachments');
			$id($t);
			$int($t, 'card_id', true, 0, true);
			$str($t, 'file_ref', 191);
			$str($t, 'display_name', 191);
			$str($t, 'mime', 100);
			$t->addColumn('size', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$str($t, 'uploaded_by', 64);
			$dt($t, 'created_at');
			$dt($t, 'deleted_at', false);
			$t->setPrimaryKey(['id'], 'plc_attach_pk');
			$t->addIndex(['card_id'], 'plc_attach_card');
			$changed = true;
		}

		if (!$schema->hasTable('plc_links')) {
			$t = $schema->createTable('plc_links');
			$id($t);
			$int($t, 'card_id', true, 0, true);
			$str($t, 'target_app', 32);
			$str($t, 'target_type', 32);
			$str($t, 'target_id', 64);
			$str($t, 'created_by', 64);
			$dt($t, 'created_at');
			$t->setPrimaryKey(['id'], 'plc_links_pk');
			$t->addUniqueIndex(['card_id', 'target_app', 'target_type', 'target_id'], 'plc_links_uniq');
			$t->addIndex(['target_app', 'target_type', 'target_id'], 'plc_links_target');
			$changed = true;
		}

		if (!$schema->hasTable('plc_activity')) {
			$t = $schema->createTable('plc_activity');
			$id($t);
			$int($t, 'board_id', true, 0, true);
			$t->addColumn('card_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$str($t, 'actor_uid', 64);
			$str($t, 'verb', 40);
			$t->addColumn('payload', Types::TEXT, ['notnull' => false]);
			$dt($t, 'created_at');
			$t->setPrimaryKey(['id'], 'plc_activity_pk');
			$t->addIndex(['board_id', 'created_at'], 'plc_activity_board');
			$t->addIndex(['card_id'], 'plc_activity_card');
			$changed = true;
		}

		if (!$schema->hasTable('plc_chain')) {
			$t = $schema->createTable('plc_chain');
			$id($t);
			$int($t, 'board_id', true, 0, true);
			$t->addColumn('seq', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$int($t, 'activity_id', true, 0, true);
			$str($t, 'prev_hash', 64);
			$str($t, 'payload_hash', 64);
			$str($t, 'entry_hash', 64);
			$dt($t, 'created_at');
			$t->setPrimaryKey(['id'], 'plc_chain_pk');
			$t->addUniqueIndex(['board_id', 'seq'], 'plc_chain_seq');
			$t->addIndex(['board_id'], 'plc_chain_board');
			$changed = true;
		}

		if (!$schema->hasTable('plc_guest_tokens')) {
			$t = $schema->createTable('plc_guest_tokens');
			$id($t);
			$int($t, 'board_id', true, 0, true);
			$str($t, 'token_hash', 64);
			$str($t, 'scope', 20, true, 'board');
			$str($t, 'label', 191);
			$dt($t, 'expires_at', false);
			$dt($t, 'revoked_at', false);
			$str($t, 'created_by', 64);
			$dt($t, 'created_at');
			$t->setPrimaryKey(['id'], 'plc_guest_pk');
			$t->addUniqueIndex(['token_hash'], 'plc_guest_hash');
			$t->addIndex(['board_id'], 'plc_guest_board');
			$changed = true;
		}

		if (!$schema->hasTable('plc_mobile_idem')) {
			$t = $schema->createTable('plc_mobile_idem');
			$id($t);
			$str($t, 'uid', 64);
			$str($t, 'idem_key', 64);
			$str($t, 'request_hash', 64);
			$str($t, 'response_hash', 64);
			$t->addColumn('response_json', Types::TEXT, ['notnull' => false]);
			$dt($t, 'created_at');
			$t->setPrimaryKey(['id'], 'plc_mobile_pk');
			$t->addUniqueIndex(['uid', 'idem_key'], 'plc_mobile_uniq');
			$changed = true;
		}

		if (!$schema->hasTable('plc_time_bookings')) {
			$t = $schema->createTable('plc_time_bookings');
			$id($t);
			$int($t, 'card_id', true, 0, true);
			$int($t, 'board_id', true, 0, true);
			$str($t, 'actor_uid', 64);
			$str($t, 'idem_key', 64);
			$str($t, 'source_key', 64);
			$str($t, 'request_hash', 64);
			$str($t, 'response_hash', 64);
			$t->addColumn('response_json', Types::TEXT, ['notnull' => false]);
			$int($t, 'project_id', true, 0, true);
			$int($t, 'duration_minutes');
			$str($t, 'work_date', 10);
			$dt($t, 'created_at');
			$t->setPrimaryKey(['id'], 'plc_bookings_pk');
			$t->addUniqueIndex(['source_key'], 'plc_bookings_src');
			$t->addUniqueIndex(['card_id', 'idem_key'], 'plc_bookings_idem');
			$changed = true;
		}

		if (!$schema->hasTable('plc_card_watchers')) {
			$t = $schema->createTable('plc_card_watchers');
			$id($t);
			$int($t, 'card_id', true, 0, true);
			$str($t, 'uid', 64);
			$dt($t, 'created_at');
			$t->setPrimaryKey(['id'], 'plc_watchers_pk');
			$t->addUniqueIndex(['card_id', 'uid'], 'plc_watchers_uniq');
			$t->addIndex(['uid'], 'plc_watchers_uid');
			$t->addIndex(['card_id'], 'plc_watchers_card');
			$changed = true;
		}

		if (!$schema->hasTable('plc_templates')) {
			$t = $schema->createTable('plc_templates');
			$id($t);
			$str($t, 'uid', 64);
			$str($t, 'kind', 8);
			$str($t, 'name', 100);
			$t->addColumn('payload_json', Types::TEXT, ['notnull' => true]);
			$dt($t, 'created_at');
			$dt($t, 'updated_at');
			$t->setPrimaryKey(['id'], 'plc_templates_pk');
			$t->addUniqueIndex(['uid', 'name'], 'plc_templates_name');
			$t->addIndex(['uid', 'kind'], 'plc_templates_owner');
			$changed = true;
		}

		if (!$schema->hasTable('plc_saved_views')) {
			$t = $schema->createTable('plc_saved_views');
			$id($t);
			$str($t, 'uid', 64);
			$t->addColumn('board_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$str($t, 'name', 100);
			$t->addColumn('filter_json', Types::TEXT, ['notnull' => true]);
			$dt($t, 'created_at');
			$dt($t, 'updated_at');
			$t->setPrimaryKey(['id'], 'plc_views_pk');
			$t->addUniqueIndex(['uid', 'name'], 'plc_views_name_uniq');
			$t->addIndex(['uid', 'board_id'], 'plc_views_owner');
			$changed = true;
		}

		if (!$schema->hasTable('plc_card_deps')) {
			$t = $schema->createTable('plc_card_deps');
			$id($t);
			$int($t, 'board_id', true, 0, true);
			$int($t, 'from_card_id', true, 0, true);
			$int($t, 'to_card_id', true, 0, true);
			$str($t, 'kind', 16, true, 'blocks');
			$dt($t, 'created_at');
			$t->setPrimaryKey(['id'], 'plc_deps_pk');
			$t->addUniqueIndex(['from_card_id', 'to_card_id'], 'plc_deps_uniq');
			$t->addIndex(['board_id'], 'plc_deps_board');
			$t->addIndex(['to_card_id'], 'plc_deps_to');
			$changed = true;
		}

		if (!$schema->hasTable('plc_imports')) {			$t = $schema->createTable('plc_imports');
			$id($t);
			$str($t, 'file_hash', 64);
			$t->addColumn('board_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$str($t, 'status', 20, true, 'done');
			$t->addColumn('report_json', Types::TEXT, ['notnull' => false]);
			$str($t, 'created_by', 64);
			$dt($t, 'created_at');
			$t->setPrimaryKey(['id'], 'plc_imports_pk');
			$t->addIndex(['file_hash'], 'plc_imports_hash');
			$changed = true;
		}

		return $changed;
	}
}
