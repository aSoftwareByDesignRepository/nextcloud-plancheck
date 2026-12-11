<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Db;

use OCP\AppFramework\Db\Entity;

/** @method int getId() @method void setId(int $id) */
/** @method string getFileHash() @method void setFileHash(string $fileHash) */
/** @method ?int getBoardId() @method void setBoardId(?int $boardId) */
/** @method string getStatus() @method void setStatus(string $status) */
/** @method ?string getReportJson() @method void setReportJson(?string $reportJson) */
/** @method string getCreatedBy() @method void setCreatedBy(string $createdBy) */
/** @method string getCreatedAt() @method void setCreatedAt(string $createdAt) */
class ImportRecord extends Entity {
	protected string $fileHash = '';
	protected ?int $boardId = null;
	protected string $status = '';
	protected ?string $reportJson = null;
	protected string $createdBy = '';
	protected string $createdAt = '';
	public function __construct() {
		$this->addType('fileHash', 'string');
		$this->addType('boardId', 'integer');
		$this->addType('status', 'string');
		$this->addType('reportJson', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'string');
	}
}
