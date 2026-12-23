<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getBoardId() @method void setBoardId(int $boardId) */
/** @method int getFromCardId() @method void setFromCardId(int $fromCardId) */
/** @method int getToCardId() @method void setToCardId(int $toCardId) */
/** @method string getKind() @method void setKind(string $kind) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
class CardDep extends Entity
{
	protected int $boardId = 0;
	protected int $fromCardId = 0;
	protected int $toCardId = 0;
	protected string $kind = 'blocks';
	protected string $createdAt = '';

	public function __construct()
	{
		$this->addType('boardId', 'integer');
		$this->addType('fromCardId', 'integer');
		$this->addType('toCardId', 'integer');
		$this->addType('kind', 'string');
		$this->addType('createdAt', 'string');
	}
}
