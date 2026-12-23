<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Support;

/**
 * S6 (FM-SV-05): the card-History verbs a user may hide.
 *
 * One server-side whitelist shared by validation and the settings UI. Safety
 * verbs (WIP breach, archive) are never hideable; unknown or stale stored
 * values are pruned on read so a later catalog change can never hide a
 * critical entry.
 */
final class HistoryVerbCatalog
{
	public const MAX_HIDDEN = 40;

	/** @var list<string> */
	public const HIDEABLE = [
		'card_created', 'card_updated', 'card_moved', 'card_assignees_changed',
		'card_labels_changed', 'checkitem_added', 'checkitem_deleted',
		'checkitem_done', 'checkitem_reopened', 'attachment_added',
		'attachment_deleted', 'time_booked', 'link_created', 'link_deleted',
		'ticket_escalated', 'card_recurred', 'card_dependency_added',
		'card_dependency_removed',
	];

	/** @var list<string> always rendered in History */
	public const CRITICAL = ['wip_limit_breached', 'card_archived'];

	/** @var array<string,string> English msgids (translated at the edge) */
	public const LABELS = [
		'card_created' => 'Created a card',
		'card_updated' => 'Updated a card',
		'card_moved' => 'Moved a card',
		'card_assignees_changed' => 'Changed card assignees',
		'card_labels_changed' => 'Changed card labels',
		'checkitem_added' => 'Added a checklist item',
		'checkitem_deleted' => 'Deleted a checklist item',
		'checkitem_done' => 'Completed a checklist item',
		'checkitem_reopened' => 'Reopened a checklist item',
		'attachment_added' => 'Added an attachment',
		'attachment_deleted' => 'Deleted an attachment',
		'time_booked' => 'Booked time',
		'link_created' => 'Linked an object',
		'link_deleted' => 'Removed an object link',
		'ticket_escalated' => 'Escalated to a ticket',
		'card_recurred' => 'Created the next repeat',
		'card_dependency_added' => 'Added a card dependency',
		'card_dependency_removed' => 'Removed a card dependency',
		'wip_limit_breached' => 'WIP limit exceeded',
		'card_archived' => 'Archived a card',
	];

	/** @return list<string> every verb that can appear in card History */
	public static function all(): array
	{
		return array_merge(self::HIDEABLE, self::CRITICAL);
	}

	/** @return list<string> a safe, deduplicated, bounded subset */
	public static function prune(mixed $stored): array
	{
		if (!is_array($stored)) {
			return [];
		}
		$out = [];
		foreach ($stored as $value) {
			$value = (string)$value;
			if (in_array($value, self::HIDEABLE, true) && !in_array($value, $out, true)) {
				$out[] = $value;
			}
		}
		return array_slice($out, 0, self::MAX_HIDDEN);
	}
}
