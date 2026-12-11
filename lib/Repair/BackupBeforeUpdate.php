<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Repair;

use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/**
 * Pre-migration snapshot: before an upgrade touches the schema, write a
 * row-count + board-title manifest into appdata so a bad migration is
 * diagnosable afterwards. Skipped on fresh installs (no boards yet).
 */
class BackupBeforeUpdate implements IRepairStep
{
	public function __construct(
		private readonly IDBConnection $db,
		private readonly ?IAppDataFactory $appDataFactory = null,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	public function getName(): string
	{
		return 'Snapshot PlanCheck data before update';
	}

	public function run(IOutput $output): void
	{
		// NC35 removed IDBConnection::getSchemaManager(); tableExists() is
		// the portable check (same adaptation as UninstallDropTables).
		if (!$this->db->tableExists('plc_boards')) {
			return; // fresh install
		}
		$counts = [];
		foreach (SchemaTableCatalog::EXPECTED_TABLES as $table) {
			if (!$this->db->tableExists($table)) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select($qb->func()->count('*', 'c'))->from($table);
			$counts[$table] = (int)$qb->executeQuery()->fetchOne();
		}
		if (($counts['plc_boards'] ?? 0) === 0) {
			return;
		}
		$manifest = json_encode([
			'created_at' => gmdate('c'),
			'counts' => $counts,
		], JSON_PRETTY_PRINT);
		if ($this->appDataFactory !== null && $manifest !== false) {
			try {
				// NC35: IAppDataFactory->get() returns IAppData (ISimpleRoot:
				// getFolder/newFolder/getDirectoryListing only — no file
				// methods on the root). Snapshots therefore live in the
				// `upgrade-backups` subfolder, the ticketcheck shape.
				$appData = $this->appDataFactory->get('plancheck');
				try {
					$folder = $appData->getFolder('upgrade-backups');
				} catch (\OCP\Files\NotFoundException) {
					$folder = $appData->newFolder('upgrade-backups');
				}
				$name = 'backup-' . gmdate('Ymd-His') . '.json';
				if ($folder->fileExists($name)) {
					$folder->getFile($name)->putContent($manifest);
				} else {
					$folder->newFile($name, $manifest);
				}
				$output->info('PlanCheck: pre-update snapshot written to appdata upgrade-backups/' . $name . '.');
			} catch (\Throwable $e) {
				$this->logger?->warning('PlanCheck pre-update snapshot failed: ' . $e->getMessage());
			}
		}
	}
}
