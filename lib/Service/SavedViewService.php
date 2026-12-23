<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\SavedView;
use OCA\PlanCheck\Db\SavedViewMapper;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\DbError;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * S6 (FM-SV-01/FM-SV-02): personal saved views.
 *
 * One filter model: `filter_json` mirrors the board URL contract
 * (FM-CB-03/FM-AW-01) and is applied client-side through the same writer.
 * Every row is uid-scoped; a foreign id is the uniform 404.
 */
class SavedViewService
{
	public const ALLOWED_KEYS = ['v', 'labels', 'assignees', 'due', 'quick', 'q', 'sort'];
	public const DUE = ['overdue', 'today', 'week', 'none'];
	public const QUICK = ['mine', 'recent', 'blocked'];
	public const SORT = ['position', 'due', 'title', 'updated'];
	public const MAX_BYTES = 4096;

	public function __construct(
		private readonly SavedViewMapper $views,
		private readonly PermissionService $permissions,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listFor(string $uid, ?int $boardId): array
	{
		return array_map(fn (SavedView $v): array => $this->serialize($v), $this->views->findForUser($uid, $boardId));
	}

	/** @return array<string,mixed> */
	public function create(string $uid, mixed $name, mixed $boardId, mixed $filter): array
	{
		$name = $this->validateName($name);
		$bid = ($boardId === null || $boardId === '') ? null : (int)$boardId;
		if ($bid !== null) {
			// Board-scoped views need at least read access to that board.
			$this->permissions->boardOrUniform404($bid, $uid);
		}
		$clean = $this->validateFilter($filter);
		if ($this->views->findByName($uid, $name) !== null) {
			throw new ValidationException(['name' => 'view_name_taken']);
		}
		$now = gmdate('Y-m-d H:i:s');
		$view = new SavedView();
		$view->setUid($uid);
		$view->setBoardId($bid);
		$view->setName($name);
		$view->setFilterJson((string)json_encode($clean));
		$view->setCreatedAt($now);
		$view->setUpdatedAt($now);
		try {
			$view = $this->views->insert($view);
		} catch (\OCP\DB\Exception $e) {
			// Unique(uid,name) race: same answer as the pre-check.
			if (!DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			throw new ValidationException(['name' => 'view_name_taken']);
		}
		return $this->serialize($view);
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public function update(string $uid, int $id, array $body): array
	{
		$view = $this->owned($uid, $id);
		if (array_key_exists('name', $body)) {
			$name = $this->validateName($body['name']);
			$other = $this->views->findByName($uid, $name);
			if ($other !== null && (int)$other->getId() !== $id) {
				throw new ValidationException(['name' => 'view_name_taken']);
			}
			$view->setName($name);
		}
		if (array_key_exists('filter', $body)) {
			$view->setFilterJson((string)json_encode($this->validateFilter($body['filter'])));
		}
		$view->setUpdatedAt(gmdate('Y-m-d H:i:s'));
		try {
			return $this->serialize($this->views->update($view));
		} catch (\OCP\DB\Exception $e) {
			// Unique(uid,name) race on rename: same answer as the pre-check.
			if (!DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			throw new ValidationException(['name' => 'view_name_taken']);
		}
	}

	public function delete(string $uid, int $id): void
	{
		$this->views->delete($this->owned($uid, $id));
	}

	/** @return array<string,mixed> */
	public function serialize(SavedView $view): array
	{
		$filter = json_decode((string)$view->getFilterJson(), true);
		return [
			'id' => (int)$view->getId(),
			'name' => (string)$view->getName(),
			'boardId' => $view->getBoardId(),
			'filter' => is_array($filter) ? $filter : new \stdClass(),
		];
	}

	private function owned(string $uid, int $id): SavedView
	{
		try {
			return $this->views->findOwned($uid, $id);
		} catch (DoesNotExistException) {
			throw new NotFoundException();
		}
	}

	private function validateName(mixed $name): string
	{
		$name = is_string($name) ? trim($name) : '';
		if ($name === '' || mb_strlen($name) > 100) {
			throw new ValidationException(['name' => 'view_name_invalid']);
		}
		return $name;
	}

	/** @return array<string,mixed> canonical v1 filter */
	public function validateFilter(mixed $filter): array
	{
		if (!is_array($filter)) {
			throw new ValidationException(['filter' => 'filter_invalid']);
		}
		foreach (array_keys($filter) as $key) {
			if (!in_array((string)$key, self::ALLOWED_KEYS, true)) {
				throw new ValidationException(['filter' => 'filter_invalid']);
			}
		}
		$out = ['v' => 1];
		if (array_key_exists('v', $filter) && (int)$filter['v'] !== 1) {
			throw new ValidationException(['filter' => 'filter_invalid']);
		}
		$list = function (mixed $value, string $kind): array {
			if (!is_array($value)) {
				throw new ValidationException(['filter' => 'filter_invalid']);
			}
			$res = [];
			foreach ($value as $item) {
				if ($kind === 'int') {
					if (!is_int($item) && !(is_string($item) && ctype_digit($item))) {
						throw new ValidationException(['filter' => 'filter_invalid']);
					}
					$n = (int)$item;
					if ($n < 1) {
						throw new ValidationException(['filter' => 'filter_invalid']);
					}
					if (!in_array($n, $res, true)) {
						$res[] = $n;
					}
				} else {
					if (!is_string($item) || $item === '') {
						throw new ValidationException(['filter' => 'filter_invalid']);
					}
					if (!in_array($item, $res, true)) {
						$res[] = $item;
					}
				}
			}
			return $res;
		};
		$subset = function (mixed $value, array $allowed): array {
			$items = is_array($value) ? $value : null;
			if ($items === null) {
				throw new ValidationException(['filter' => 'filter_invalid']);
			}
			$res = [];
			foreach ($items as $item) {
				if (!is_string($item) || !in_array($item, $allowed, true)) {
					throw new ValidationException(['filter' => 'filter_invalid']);
				}
				if (!in_array($item, $res, true)) {
					$res[] = $item;
				}
			}
			return $res;
		};
		if (array_key_exists('labels', $filter)) {
			$out['labels'] = $list($filter['labels'], 'int');
		}
		if (array_key_exists('assignees', $filter)) {
			$out['assignees'] = $list($filter['assignees'], 'str');
		}
		if (array_key_exists('due', $filter)) {
			$out['due'] = $subset($filter['due'], self::DUE);
		}
		if (array_key_exists('quick', $filter)) {
			$out['quick'] = $subset($filter['quick'], self::QUICK);
		}
		if (array_key_exists('q', $filter)) {
			if (!is_string($filter['q'])) {
				throw new ValidationException(['filter' => 'filter_invalid']);
			}
			$q = mb_substr(trim($filter['q']), 0, 200);
			if ($q !== '') {
				$out['q'] = $q;
			}
		}
		if (array_key_exists('sort', $filter)) {
			if (!is_string($filter['sort']) || !in_array($filter['sort'], self::SORT, true)) {
				throw new ValidationException(['filter' => 'filter_invalid']);
			}
			$out['sort'] = $filter['sort'];
		}
		if (strlen((string)json_encode($out)) > self::MAX_BYTES) {
			throw new ValidationException(['filter' => 'filter_invalid']);
		}
		return $out;
	}
}
