<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getBoardId() @method void setBoardId(int $boardId) */
/** @method int getColumnId() @method void setColumnId(int $columnId) */
/** @method string getTitle() @method void setTitle(string $title) */
/** @method ?string getDescriptionMd() @method void setDescriptionMd(?string $descriptionMd) */
/** @method int getPosition() @method void setPosition(int $position) */
/** @method ?string getStartAt() @method void setStartAt(?string $startAt) */
/** @method ?string getDueAt() @method void setDueAt(?string $dueAt) */
/** @method ?int getEstMinutes() @method void setEstMinutes(?int $estMinutes) */
/** @method ?string getColorKey() @method void setColorKey(?string $colorKey) */
/** @method int getRevision() @method void setRevision(int $revision) */
/** @method string getCreatedBy() @method void setCreatedBy(string $createdBy) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
/** @method string getUpdatedAt() @method void setUpdatedAt(string $updatedAt) */
/** @method ?string getDeletedAt() @method void setDeletedAt(?string $deletedAt) */
/** @method int getBlocked() @method void setBlocked(int $blocked) */
/** @method ?string getBlockedReason() @method void setBlockedReason(?string $blockedReason) */
/** @method ?string getBlockedAt() @method void setBlockedAt(?string $blockedAt) */
/** @method ?string getRecurrence() @method void setRecurrence(?string $recurrence) */
/** @method ?int getRecurrenceSourceId() @method void setRecurrenceSourceId(?int $recurrenceSourceId) */
/** @method int getRecurrenceIndex() @method void setRecurrenceIndex(int $recurrenceIndex) */
class Card extends Entity {
	protected int $boardId = 0;
	protected int $columnId = 0;
	protected string $title = '';
	protected ?string $descriptionMd = null;
	protected int $position = 0;
	protected ?string $startAt = null;
	protected ?string $dueAt = null;
	protected ?int $estMinutes = null;
	protected ?string $colorKey = null;
	protected int $revision = 0;
	protected string $createdBy = '';
	protected string $createdAt = '';
	protected string $updatedAt = '';
	protected ?string $deletedAt = null;
	protected int $blocked = 0;
	protected ?string $blockedReason = null;
	protected ?string $blockedAt = null;
	protected ?string $recurrence = null;
	protected ?int $recurrenceSourceId = null;
	protected int $recurrenceIndex = 0;
	public function __construct() {
		$this->addType('boardId', 'integer');
		$this->addType('columnId', 'integer');
		$this->addType('title', 'string');
		$this->addType('descriptionMd', 'string');
		$this->addType('position', 'integer');
		$this->addType('startAt', 'string');
		$this->addType('dueAt', 'string');
		$this->addType('estMinutes', 'integer');
		$this->addType('colorKey', 'string');
		$this->addType('revision', 'integer');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'string');
		$this->addType('updatedAt', 'string');
		$this->addType('deletedAt', 'string');
		$this->addType('blocked', 'integer');
		$this->addType('blockedReason', 'string');
		$this->addType('blockedAt', 'string');
		$this->addType('recurrence', 'string');
		$this->addType('recurrenceSourceId', 'integer');
		$this->addType('recurrenceIndex', 'integer');
	}
}
