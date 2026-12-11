<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getBoardId() @method void setBoardId(int $boardId) */
/** @method int getSeq() @method void setSeq(int $seq) */
/** @method int getActivityId() @method void setActivityId(int $activityId) */
/** @method string getPrevHash() @method void setPrevHash(string $prevHash) */
/** @method string getPayloadHash() @method void setPayloadHash(string $payloadHash) */
/** @method string getEntryHash() @method void setEntryHash(string $entryHash) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
class ChainEntry extends Entity {
	protected int $boardId = 0;
	protected int $seq = 0;
	protected int $activityId = 0;
	protected string $prevHash = '';
	protected string $payloadHash = '';
	protected string $entryHash = '';
	protected string $createdAt = '';
	public function __construct() {
		$this->addType('boardId', 'integer');
		$this->addType('seq', 'integer');
		$this->addType('activityId', 'integer');
		$this->addType('prevHash', 'string');
		$this->addType('payloadHash', 'string');
		$this->addType('entryHash', 'string');
		$this->addType('createdAt', 'string');
	}
}
