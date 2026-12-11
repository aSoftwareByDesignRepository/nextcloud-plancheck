<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getBoardId() @method void setBoardId(int $boardId) */
/** @method string getTokenHash() @method void setTokenHash(string $tokenHash) */
/** @method string getScope() @method void setScope(string $scope) */
/** @method string getLabel() @method void setLabel(string $label) */
/** @method ?string getExpiresAt() @method void setExpiresAt(?string $expiresAt) */
/** @method ?string getRevokedAt() @method void setRevokedAt(?string $revokedAt) */
/** @method string getCreatedBy() @method void setCreatedBy(string $createdBy) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
class GuestToken extends Entity {
	protected int $boardId = 0;
	protected string $tokenHash = '';
	protected string $scope = '';
	protected string $label = '';
	protected ?string $expiresAt = null;
	protected ?string $revokedAt = null;
	protected string $createdBy = '';
	protected string $createdAt = '';
	public function __construct() {
		$this->addType('boardId', 'integer');
		$this->addType('tokenHash', 'string');
		$this->addType('scope', 'string');
		$this->addType('label', 'string');
		$this->addType('expiresAt', 'string');
		$this->addType('revokedAt', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'string');
	}
}
