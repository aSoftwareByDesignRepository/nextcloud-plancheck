<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Repair;

use OCA\PlanCheck\Repair\BackupBeforeUpdate;
use OCA\PlanCheck\Repair\EnsureSchema;
use OCA\PlanCheck\Repair\UninstallDropTables;
use OCP\Migration\IRepairStep;
use PHPUnit\Framework\TestCase;

/**
 * NC35 `OC\Repair::addStep()` silently skips steps that do not implement
 * `IRepairStep` (logs "Failed to add app migration step" and continues) —
 * PlanCheck shipped three such steps whose install/uninstall bodies never
 * ran; only the schema migration created the tables. This contract pins
 * the interface + the info.xml registration so the drift cannot recur.
 */
final class RepairStepsContractTest extends TestCase
{
	/** @return array<string, array{class-string}> */
	public static function stepProvider(): array
	{
		return [
			'EnsureSchema' => [EnsureSchema::class],
			'BackupBeforeUpdate' => [BackupBeforeUpdate::class],
			'UninstallDropTables' => [UninstallDropTables::class],
		];
	}

	/** @param class-string $class */
	#[\PHPUnit\Framework\Attributes\DataProvider('stepProvider')]
	public function testStepImplementsIRepairStep(string $class): void
	{
		$ref = new \ReflectionClass($class);
		self::assertTrue($ref->implementsInterface(IRepairStep::class), $class . ' must implement IRepairStep or NC silently skips it');
		$instance = $ref->newInstanceWithoutConstructor();
		self::assertInstanceOf(IRepairStep::class, $instance);
	}

	/**
	 * NC35: the migration service is `OC\DB\MigrationService` (constructed
	 * with `OC\DB\Connection`), NOT `OCP\Migration\MigrationService`
	 * (which does not exist — EnsureSchema's first heal attempt failed
	 * with "Class not found" and left the schema incomplete).
	 */
	public function testEnsureSchemaUsesOcMigrationService(): void
	{
		$source = file_get_contents(__DIR__ . '/../../../lib/Repair/EnsureSchema.php');
		self::assertIsString($source);
		self::assertStringContainsString('use OC\\DB\\MigrationService;', $source);
		self::assertStringContainsString('Server::get(Connection::class)', $source);
		self::assertStringNotContainsString('use OCP\\Migration\\MigrationService;', $source);
	}

	/**
	 * NC35 removed `IDBConnection::getSchemaManager()` from the adapter
	 * (only `tableExists()` remains). PlanCheck's first uninstall attempt
	 * failed with "Call to undefined method ...::getSchemaManager()" and
	 * left every plc_* table behind — pin the portable API so the drift
	 * cannot recur silently.
	 */
	public function testRepairStepsAvoidRemovedSchemaManagerApi(): void
	{
		$repairDir = __DIR__ . '/../../../lib/Repair';
		foreach (['EnsureSchema.php', 'BackupBeforeUpdate.php', 'UninstallDropTables.php'] as $file) {
			$source = file_get_contents($repairDir . '/' . $file);
			self::assertIsString($source, $file);
			self::assertStringNotContainsString(
				'->getSchemaManager(',
				$source,
				$file . ' must use IDBConnection::tableExists() — getSchemaManager() does not exist on NC35',
			);
			self::assertStringContainsString('tableExists', $source, $file);
		}
	}

	/**
	 * NC35 `IAppDataFactory->get()` returns `IAppData` (ISimpleRoot:
	 * folders only, no fileExists/getFile/newFile on the root). Files
	 * must go through a subfolder — ticketcheck's `upgrade-backups`
	 * shape. PlanCheck's first snapshot attempt failed with
	 * "Call to undefined method AppData::fileExists()" and silently
	 * wrote nothing (caught + logged), so pin the subfolder pattern.
	 */
	public function testBackupSnapshotUsesAppDataSubfolder(): void
	{
		$source = file_get_contents(__DIR__ . '/../../../lib/Repair/BackupBeforeUpdate.php');
		self::assertIsString($source);
		self::assertStringContainsString("getFolder('upgrade-backups')", $source);
		self::assertStringNotContainsString('$appData->fileExists', $source);
		self::assertStringNotContainsString('$appData->newFile', $source);
	}

	public function testInfoXmlRegistersAllSteps(): void
	{
		$info = file_get_contents(__DIR__ . '/../../../appinfo/info.xml');
		self::assertIsString($info);
		foreach ([EnsureSchema::class, BackupBeforeUpdate::class, UninstallDropTables::class] as $class) {
			self::assertStringContainsString($class, $info);
		}
	}
}
