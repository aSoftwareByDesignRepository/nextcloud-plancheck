<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method int getCardId() @method void setCardId(int $cardId) */
/** @method int getBoardId() @method void setBoardId(int $boardId) */
/** @method string getActorUid() @method void setActorUid(string $actorUid) */
/** @method string getIdemKey() @method void setIdemKey(string $idemKey) */
/** @method string getSourceKey() @method void setSourceKey(string $sourceKey) */
/** @method string getRequestHash() @method void setRequestHash(string $requestHash) */
/** @method string getResponseHash() @method void setResponseHash(string $responseHash) */
/** @method ?string getResponseJson() @method void setResponseJson(?string $responseJson) */
/** @method int getProjectId() @method void setProjectId(int $projectId) */
/** @method int getDurationMinutes() @method void setDurationMinutes(int $durationMinutes) */
/** @method string getWorkDate() @method void setWorkDate(string $workDate) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
class TimeBooking extends Entity {
	protected int $cardId = 0;
	protected int $boardId = 0;
	protected string $actorUid = '';
	protected string $idemKey = '';
	protected string $sourceKey = '';
	protected string $requestHash = '';
	protected string $responseHash = '';
	protected ?string $responseJson = null;
	protected int $projectId = 0;
	protected int $durationMinutes = 0;
	protected string $workDate = '';
	protected string $createdAt = '';
	public function __construct() {
		$this->addType('cardId', 'integer');
		$this->addType('boardId', 'integer');
		$this->addType('actorUid', 'string');
		$this->addType('idemKey', 'string');
		$this->addType('sourceKey', 'string');
		$this->addType('requestHash', 'string');
		$this->addType('responseHash', 'string');
		$this->addType('responseJson', 'string');
		$this->addType('projectId', 'integer');
		$this->addType('durationMinutes', 'integer');
		$this->addType('workDate', 'string');
		$this->addType('createdAt', 'string');
	}
}
