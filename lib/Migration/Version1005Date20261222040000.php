<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * S8 (FM-DP-03): recurrence columns + series unique index on plc_cards.
 * PlanCheckSchema owns the guarded definition.
 */
class Version1005Date20261222040000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		PlanCheckSchema::apply($schema);
		return $schema;
	}

	/** Reverses the step: drops the recurrence columns + unique index (guarded). */
	public function down(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('plc_cards')) {
			return null;
		}
		$table = $schema->getTable('plc_cards');
		$changed = false;
		if ($table->hasIndex('plc_cards_recurrence_uniq')) {
			$table->dropIndex('plc_cards_recurrence_uniq');
			$changed = true;
		}
		foreach (['recurrence', 'recurrence_source_id', 'recurrence_index'] as $column) {
			if ($table->hasColumn($column)) {
				$table->dropColumn($column);
				$changed = true;
			}
		}
		return $changed ? $schema : null;
	}
}
