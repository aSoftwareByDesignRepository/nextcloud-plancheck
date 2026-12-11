<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method string getOwnerUid() @method void setOwnerUid(string $ownerUid) */
/** @method string getTitle() @method void setTitle(string $title) */
/** @method ?string getColorKey() @method void setColorKey(?string $colorKey) */
/** @method int getFlags() @method void setFlags(int $flags) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
/** @method string getUpdatedAt() @method void setUpdatedAt(string $updatedAt) */
/** @method ?string getDeletedAt() @method void setDeletedAt(?string $deletedAt) */
class Board extends Entity {
	protected string $ownerUid = '';
	protected string $title = '';
	protected ?string $colorKey = null;
	protected int $flags = 0;
	protected string $createdAt = '';
	protected string $updatedAt = '';
	protected ?string $deletedAt = null;
	public function __construct() {
		$this->addType('ownerUid', 'string');
		$this->addType('title', 'string');
		$this->addType('colorKey', 'string');
		$this->addType('flags', 'integer');
		$this->addType('createdAt', 'string');
		$this->addType('updatedAt', 'string');
		$this->addType('deletedAt', 'string');
	}
}
