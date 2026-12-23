<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * S4 (FM-CO-06): adds plc_card_watchers.
 *
 * A separate step on purpose: Version1000 is already executed on existing
 * installs, and Nextcloud never re-runs an executed migration. PlanCheckSchema
 * stays the single idempotent source of the table definition (hasTable guard),
 * so this migration is safe on fresh and existing databases alike.
 */
class Version1001Date20261222000000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		PlanCheckSchema::apply($schema);
		return $schema;
	}

	/** Reverses the step: drops plc_card_watchers (guarded). */
	public function down(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('plc_card_watchers')) {
			return null;
		}
		$schema->dropTable('plc_card_watchers');
		return $schema;
	}
}
