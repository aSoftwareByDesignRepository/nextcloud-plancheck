<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getCardId() @method void setCardId(int $cardId) */
/** @method string getAuthorUid() @method void setAuthorUid(string $authorUid) */
/** @method string getBody() @method void setBody(string $body) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
/** @method ?string getEditedAt() @method void setEditedAt(?string $editedAt) */
/** @method ?string getDeletedAt() @method void setDeletedAt(?string $deletedAt) */
class PlcComment extends Entity {
	protected int $cardId = 0;
	protected string $authorUid = '';
	protected string $body = '';
	protected string $createdAt = '';
	protected ?string $editedAt = null;
	protected ?string $deletedAt = null;
	public function __construct() {
		$this->addType('cardId', 'integer');
		$this->addType('authorUid', 'string');
		$this->addType('body', 'string');
		$this->addType('createdAt', 'string');
		$this->addType('editedAt', 'string');
		$this->addType('deletedAt', 'string');
	}
}
