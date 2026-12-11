<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getCardId() @method void setCardId(int $cardId) */
/** @method string getFileRef() @method void setFileRef(string $fileRef) */
/** @method string getDisplayName() @method void setDisplayName(string $displayName) */
/** @method string getMime() @method void setMime(string $mime) */
/** @method int getSize() @method void setSize(int $size) */
/** @method string getUploadedBy() @method void setUploadedBy(string $uploadedBy) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
/** @method ?string getDeletedAt() @method void setDeletedAt(?string $deletedAt) */
class Attachment extends Entity {
	protected int $cardId = 0;
	protected string $fileRef = '';
	protected string $displayName = '';
	protected string $mime = '';
	protected int $size = 0;
	protected string $uploadedBy = '';
	protected string $createdAt = '';
	protected ?string $deletedAt = null;
	public function __construct() {
		$this->addType('cardId', 'integer');
		$this->addType('fileRef', 'string');
		$this->addType('displayName', 'string');
		$this->addType('mime', 'string');
		$this->addType('size', 'integer');
		$this->addType('uploadedBy', 'string');
		$this->addType('createdAt', 'string');
		$this->addType('deletedAt', 'string');
	}
}
