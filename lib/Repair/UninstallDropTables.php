<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Repair;

use OCP\Files\AppData\IAppDataFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Drops every plc_* table on real uninstall (removal context only).
 * Plain disable preserves all data (Nextcloud runs this step on disable
 * too — see ticketcheck's UninstallDropTables for the canonical shape).
 * Gate: uninstall leaves zero orphans (MH-12) — verified in Docker.
 *
 * NC35 removed `IDBConnection::getSchemaManager()` (the adapter no longer
 * exposes it), so — like ticketcheck — this uses `tableExists()` plus
 * platform-prefixed `DROP TABLE IF EXISTS` instead.
 */
class UninstallDropTables implements IRepairStep
{
	public function __construct(
		private readonly IDBConnection $db,
		private readonly IConfig $config,
		private readonly ?IAppDataFactory $appDataFactory = null,
	) {
	}

	public function getName(): string
	{
		return 'Drop PlanCheck tables on uninstall';
	}

	public function run(IOutput $output): void
	{
		if (!UninstallRepairFlow::isRemovalContext()) {
			// Disable path (manual or auto during a server upgrade): preserve data.
			$output->info(
				'plancheck: preserving data on disable. '
				. 'Tables, migration history, and settings are kept until the app is fully removed.'
			);
			return;
		}

		$prefix = (string)$this->config->getSystemValue('dbtableprefix', 'oc_');
		$provider = $this->db->getDatabaseProvider();
		$fkChecksDisabled = false;
		if ($provider === IDBConnection::PLATFORM_MYSQL) {
			$this->db->executeStatement('SET FOREIGN_KEY_CHECKS=0');
			$fkChecksDisabled = true;
		}

		$dropped = 0;
		try {
			foreach (SchemaTableCatalog::EXPECTED_TABLES as $table) {
				if (!$this->db->tableExists($table)) {
					continue;
				}
				$physical = $prefix . $table;
				if ($provider === IDBConnection::PLATFORM_MYSQL) {
					$this->db->executeStatement(sprintf('DROP TABLE IF EXISTS `%s`', $physical));
				} elseif ($provider === IDBConnection::PLATFORM_POSTGRES) {
					$this->db->executeStatement(sprintf('DROP TABLE IF EXISTS "%s" CASCADE', $physical));
				} elseif ($provider === IDBConnection::PLATFORM_ORACLE) {
					$this->db->executeStatement(sprintf('DROP TABLE %s CASCADE CONSTRAINTS', $physical));
				} elseif ($provider === IDBConnection::PLATFORM_SQLITE) {
					$this->db->executeStatement(sprintf('DROP TABLE IF EXISTS "%s"', $physical));
				} else {
					// Unknown platform: fall back to the query builder's
					// portable drop via the schema wrapper is unavailable
					// on NC35 adapters; fail loud rather than leave orphans.
					throw new \RuntimeException('PlanCheck uninstall: unsupported DB platform ' . $provider);
				}
				$dropped++;
			}
		} finally {
			if ($fkChecksDisabled) {
				$this->db->executeStatement('SET FOREIGN_KEY_CHECKS=1');
			}
		}

		// Remove migration bookkeeping rows for this app.
		$migrationsRemoved = 0;
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('migrations')->where($qb->expr()->eq('app', $qb->createNamedParameter('plancheck')));
			$migrationsRemoved = $qb->executeStatement();
		} catch (\Throwable $e) {
			// best-effort: the migrations table shape is core-owned and its
			// absence must not fail uninstall; the dropped app tables are the
			// actual uninstall contract and they were already verified above.
			error_log('plancheck uninstall: migration rows not removed: ' . $e->getMessage());
		}
		$this->config->deleteAppValues('plancheck');
		$snapshotsPurged = $this->purgeBackupSnapshots();

		$output->info(sprintf(
			'plancheck: dropped %d of %d table(s); removed %d migration row(s), app config%s.',
			$dropped,
			count(SchemaTableCatalog::EXPECTED_TABLES),
			$migrationsRemoved,
			$snapshotsPurged ? ', and upgrade-backup snapshots' : '',
		));
	}

	/**
	 * BackupBeforeUpdate snapshots live in appdata; a real uninstall must
	 * not leave them behind (MH-12 zero orphans). Best-effort: appdata
	 * absence must never fail the removal itself.
	 */
	private function purgeBackupSnapshots(): bool
	{
		if ($this->appDataFactory === null) {
			return false;
		}
		try {
			$folder = $this->appDataFactory->get('plancheck');
		} catch (\Throwable) {
			return false; // no appdata folder was ever created
		}
		$purged = false;
		// NC35: IAppData root is ISimpleRoot (no file methods); snapshots
		// live in the `upgrade-backups` subfolder — delete it wholesale,
		// plus any legacy root-level backup-* files.
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node->getName() === 'upgrade-backups' || str_starts_with($node->getName(), 'backup-')) {
				$node->delete();
				$purged = true;
			}
		}
		return $purged;
	}
}
