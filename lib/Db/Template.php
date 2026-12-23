<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method string getUid() @method void setUid(string $uid) */
/** @method string getKind() @method void setKind(string $kind) */
/** @method string getName() @method void setName(string $name) */
/** @method string getPayloadJson() @method void setPayloadJson(string $payloadJson) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
/** @method string getUpdatedAt() @method void setUpdatedAt(string $updatedAt) */
class Template extends Entity {
	protected string $uid = '';
	protected string $kind = '';
	protected string $name = '';
	protected string $payloadJson = '{}';
	protected string $createdAt = '';
	protected string $updatedAt = '';
	public function __construct() {
		$this->addType('uid', 'string');
		$this->addType('kind', 'string');
		$this->addType('name', 'string');
		$this->addType('payloadJson', 'string');
	}
}
