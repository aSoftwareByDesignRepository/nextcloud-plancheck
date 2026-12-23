<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Support;

use OCA\PlanCheck\Exception\ValidationException;

/**
 * S7 (FM-PV-03): the bounded personal board-preference map.
 *
 * `{"<boardId>":{"collapsed":[<columnId>...]}}`, max 32 KB, 100 boards and
 * 50 ids per board. Read-side pruning never throws (a later catalog change or
 * corrupt value must not break the board); write-side validation is strict and
 * answers 422 `prefs_invalid`.
 */
final class BoardPrefs
{
	public const MAX_BYTES = 32768;
	public const MAX_BOARDS = 100;
	public const MAX_IDS = 50;

	/** @return array<string,array{collapsed:list<int>}> */
	public static function prune(mixed $stored): array
	{
		if (!is_array($stored)) {
			return [];
		}
		$out = [];
		foreach ($stored as $boardId => $entry) {
			if (count($out) >= self::MAX_BOARDS) {
				break;
			}
			$bid = (int)$boardId;
			if ($bid < 1 || !is_array($entry) || !isset($entry['collapsed']) || !is_array($entry['collapsed'])) {
				continue;
			}
			$ids = [];
			foreach ($entry['collapsed'] as $id) {
				$n = (int)$id;
				if ($n > 0 && !in_array($n, $ids, true) && count($ids) < self::MAX_IDS) {
					$ids[] = $n;
				}
			}
			$out[(string)$bid] = ['collapsed' => $ids];
		}
		return $out;
	}

	/** @return array<string,array{collapsed:list<int>}> */
	public static function validate(mixed $value): array
	{
		if (!is_array($value)) {
			throw new ValidationException(['boardPrefs' => 'prefs_invalid']);
		}
		if (strlen((string)json_encode($value)) > self::MAX_BYTES) {
			throw new ValidationException(['boardPrefs' => 'prefs_invalid']);
		}
		if (count($value) > self::MAX_BOARDS) {
			throw new ValidationException(['boardPrefs' => 'prefs_invalid']);
		}
		$out = [];
		foreach ($value as $boardId => $entry) {
			if (!is_int($boardId) && !(is_string($boardId) && ctype_digit($boardId))) {
				throw new ValidationException(['boardPrefs' => 'prefs_invalid']);
			}
			$bid = (int)$boardId;
			if ($bid < 1 || !is_array($entry)) {
				throw new ValidationException(['boardPrefs' => 'prefs_invalid']);
			}
			foreach (array_keys($entry) as $key) {
				if ($key !== 'collapsed') {
					throw new ValidationException(['boardPrefs' => 'prefs_invalid']);
				}
			}
			$ids = $entry['collapsed'] ?? [];
			if (!is_array($ids) || count($ids) > self::MAX_IDS) {
				throw new ValidationException(['boardPrefs' => 'prefs_invalid']);
			}
			$clean = [];
			foreach ($ids as $id) {
				if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
					throw new ValidationException(['boardPrefs' => 'prefs_invalid']);
				}
				$n = (int)$id;
				if ($n < 1) {
					throw new ValidationException(['boardPrefs' => 'prefs_invalid']);
				}
				if (!in_array($n, $clean, true)) {
					$clean[] = $n;
				}
			}
			$out[(string)$bid] = ['collapsed' => $clean];
		}
		return $out;
	}
}
