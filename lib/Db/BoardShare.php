<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getBoardId() @method void setBoardId(int $boardId) */
/** @method string getPtype() @method void setPtype(string $ptype) */
/** @method string getParticipantId() @method void setParticipantId(string $participantId) */
/** @method string getRole() @method void setRole(string $role) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
class BoardShare extends Entity {
	protected int $boardId = 0;
	protected string $ptype = '';
	protected string $participantId = '';
	protected string $role = '';
	protected string $createdAt = '';
	public function __construct() {
		$this->addType('boardId', 'integer');
		$this->addType('ptype', 'string');
		$this->addType('participantId', 'string');
		$this->addType('role', 'string');
		$this->addType('createdAt', 'string');
	}
}
