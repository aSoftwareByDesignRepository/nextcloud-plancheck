<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getCardId() @method void setCardId(int $cardId) */
/** @method string getTitle() @method void setTitle(string $title) */
/** @method int getIsDone() @method void setIsDone(int $isDone) */
/** @method int getPosition() @method void setPosition(int $position) */
class CheckItem extends Entity {
	protected int $cardId = 0;
	protected string $title = '';
	protected int $isDone = 0;
	protected int $position = 0;
	public function __construct() {
		$this->addType('cardId', 'integer');
		$this->addType('title', 'string');
		$this->addType('isDone', 'integer');
		$this->addType('position', 'integer');
	}
}
