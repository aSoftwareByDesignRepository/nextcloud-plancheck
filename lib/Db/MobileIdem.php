<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method string getUid() @method void setUid(string $uid) */
/** @method string getIdemKey() @method void setIdemKey(string $idemKey) */
/** @method string getRequestHash() @method void setRequestHash(string $requestHash) */
/** @method string getResponseHash() @method void setResponseHash(string $responseHash) */
/** @method ?string getResponseJson() @method void setResponseJson(?string $responseJson) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
class MobileIdem extends Entity {
	protected string $uid = '';
	protected string $idemKey = '';
	protected string $requestHash = '';
	protected string $responseHash = '';
	protected ?string $responseJson = null;
	protected string $createdAt = '';
	public function __construct() {
		$this->addType('uid', 'string');
		$this->addType('idemKey', 'string');
		$this->addType('requestHash', 'string');
		$this->addType('responseHash', 'string');
		$this->addType('responseJson', 'string');
		$this->addType('createdAt', 'string');
	}
}
