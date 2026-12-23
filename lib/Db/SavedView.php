<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method string getUid() @method void setUid(string $uid) */
/** @method ?int getBoardId() @method void setBoardId(?int $boardId) */
/** @method string getName() @method void setName(string $name) */
/** @method string getFilterJson() @method void setFilterJson(string $filterJson) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
/** @method string getUpdatedAt() @method void setUpdatedAt(string $updatedAt) */
class SavedView extends Entity {
	protected string $uid = '';
	protected ?int $boardId = null;
	protected string $name = '';
	protected string $filterJson = '{}';
	protected string $createdAt = '';
	protected string $updatedAt = '';
	public function __construct() {
		$this->addType('boardId', 'integer');
		$this->addType('uid', 'string');
		$this->addType('name', 'string');
		$this->addType('filterJson', 'string');
	}
}
