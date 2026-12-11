<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getCardId() @method void setCardId(int $cardId) */
/** @method int getLabelId() @method void setLabelId(int $labelId) */
class CardLabel extends Entity {
	protected int $cardId = 0;
	protected int $labelId = 0;
	public function __construct() {
		$this->addType('cardId', 'integer');
		$this->addType('labelId', 'integer');
	}
}
