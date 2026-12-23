<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * S8 (FM-DP-04): plc_card_deps - card-to-card dependencies on one board.
 * PlanCheckSchema owns the guarded definition.
 */
class Version1006Date20261222050000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		PlanCheckSchema::apply($schema);
		return $schema;
	}

	/** Reverses the step: drops plc_card_deps (guarded). */
	public function down(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('plc_card_deps')) {
			return null;
		}
		$schema->dropTable('plc_card_deps');
		return $schema;
	}
}
