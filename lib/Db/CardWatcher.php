<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getCardId() @method void setCardId(int $cardId) */
/** @method string getUid() @method void setUid(string $uid) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
class CardWatcher extends Entity {
	protected int $cardId = 0;
	protected string $uid = '';
	protected string $createdAt = '';
	public function __construct() {
		$this->addType('cardId', 'integer');
		$this->addType('uid', 'string');
	}
}
