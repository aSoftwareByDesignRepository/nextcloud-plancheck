<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getBoardId() @method void setBoardId(int $boardId) */
/** @method ?int getCardId() @method void setCardId(?int $cardId) */
/** @method string getActorUid() @method void setActorUid(string $actorUid) */
/** @method string getVerb() @method void setVerb(string $verb) */
/** @method ?string getPayload() @method void setPayload(?string $payload) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
class Activity extends Entity {
	protected int $boardId = 0;
	protected ?int $cardId = null;
	protected string $actorUid = '';
	protected string $verb = '';
	protected ?string $payload = null;
	protected string $createdAt = '';
	public function __construct() {
		$this->addType('boardId', 'integer');
		$this->addType('cardId', 'integer');
		$this->addType('actorUid', 'string');
		$this->addType('verb', 'string');
		$this->addType('payload', 'string');
		$this->addType('createdAt', 'string');
	}
}
