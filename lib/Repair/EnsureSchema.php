<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Repair;

use OC\DB\Connection;
use OC\DB\MigrationService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Install/post-migration repair: verify every plc_* table exists; if any
 * are missing (e.g. partial install, or a migration marked complete
 * without creating every table), re-run pending migrations to latest and
 * re-check. Fails loud rather than letting the app boot on half a schema.
 *
 * NC35 notes (learned the hard way, 2026-12-10 uninstall/upgrade proof):
 * - `OCP\Migration\MigrationService` does not exist; the service is
 *   `OC\DB\MigrationService` constructed with `OC\DB\Connection`
 *   (ticketcheck EnsureTicketcheckSchema pattern).
 * - `IDBConnection::getSchemaManager()` was removed; `tableExists()` is
 *   the portable existence check.
 */
class EnsureSchema implements IRepairStep
{
	public function __construct(
		private readonly IDBConnection $db,
		private readonly IConfig $config,
		private readonly LoggerInterface $logger,
	) {
	}

	public function getName(): string
	{
		return 'Ensure PlanCheck schema';
	}

	public function run(IOutput $output): void
	{
		$missing = $this->missingTables();
		if ($missing === []) {
			$output->info('PlanCheck: all ' . count(SchemaTableCatalog::EXPECTED_TABLES) . ' tables are present.');
			$this->config->setAppValue('plancheck', 'schema_version', '1000');
			return;
		}

		$output->info(sprintf(
			'PlanCheck: %d table(s) missing (%s); running pending migrations.',
			count($missing),
			implode(', ', $missing),
		));
		$this->logger->warning('PlanCheck schema incomplete ({missing}); re-running migrations', ['missing' => $missing]);

		$migrationService = new MigrationService(
			'plancheck',
			Server::get(Connection::class),
		);
		$migrationService->migrate('latest', false);

		$missing = $this->missingTables();
		if ($missing !== []) {
			throw new \RuntimeException(sprintf(
				'PlanCheck schema is still incomplete after migrate("latest"). Missing: %s. '
				. 'Run `php occ upgrade` or re-enable the app and check nextcloud.log.',
				implode(', ', $missing),
			));
		}
		$output->info('PlanCheck: schema repair completed; all tables are now present.');
		$this->config->setAppValue('plancheck', 'schema_version', '1000');
	}

	/** @return list<string> */
	private function missingTables(): array
	{
		$missing = [];
		foreach (SchemaTableCatalog::EXPECTED_TABLES as $table) {
			if (!$this->db->tableExists($table)) {
				$missing[] = $table;
			}
		}
		return $missing;
	}
}
