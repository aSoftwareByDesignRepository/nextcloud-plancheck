<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getBoardId() @method void setBoardId(int $boardId) */
/** @method string getTitle() @method void setTitle(string $title) */
/** @method int getPosition() @method void setPosition(int $position) */
/** @method ?int getWipLimit() @method void setWipLimit(?int $wipLimit) */
/** @method int getIsDone() @method void setIsDone(int $isDone) */
/** @method ?string getDeletedAt() @method void setDeletedAt(?string $deletedAt) */
class ColumnEntity extends Entity {
	protected int $boardId = 0;
	protected string $title = '';
	protected int $position = 0;
	protected ?int $wipLimit = null;
	protected int $isDone = 0;
	protected ?string $deletedAt = null;
	public function __construct() {
		$this->addType('boardId', 'integer');
		$this->addType('title', 'string');
		$this->addType('position', 'integer');
		$this->addType('wipLimit', 'integer');
		$this->addType('isDone', 'integer');
		$this->addType('deletedAt', 'string');
	}
}
