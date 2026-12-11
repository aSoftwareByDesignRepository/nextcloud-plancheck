<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getBoardId() @method void setBoardId(int $boardId) */
/** @method string getTitle() @method void setTitle(string $title) */
/** @method string getColorKey() @method void setColorKey(string $colorKey) */
class Label extends Entity {
	protected int $boardId = 0;
	protected string $title = '';
	protected string $colorKey = '';
	public function __construct() {
		$this->addType('boardId', 'integer');
		$this->addType('title', 'string');
		$this->addType('colorKey', 'string');
	}
}
