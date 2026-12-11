<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getCardId() @method void setCardId(int $cardId) */
/** @method string getTargetApp() @method void setTargetApp(string $targetApp) */
/** @method string getTargetType() @method void setTargetType(string $targetType) */
/** @method string getTargetId() @method void setTargetId(string $targetId) */
/** @method string getCreatedBy() @method void setCreatedBy(string $createdBy) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
class Link extends Entity {
	protected int $cardId = 0;
	protected string $targetApp = '';
	protected string $targetType = '';
	protected string $targetId = '';
	protected string $createdBy = '';
	protected string $createdAt = '';
	public function __construct() {
		$this->addType('cardId', 'integer');
		$this->addType('targetApp', 'string');
		$this->addType('targetType', 'string');
		$this->addType('targetId', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'string');
	}
}
