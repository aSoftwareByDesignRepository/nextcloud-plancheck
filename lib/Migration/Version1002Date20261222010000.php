<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * S5 (FM-SG-01): additive blocked columns on plc_cards.
 * PlanCheckSchema owns the guarded definition (hasColumn), so fresh and
 * existing databases converge; this step exists because Version1001 is
 * already executed on live installs.
 */
class Version1002Date20261222010000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		PlanCheckSchema::apply($schema);
		return $schema;
	}

	/** Reverses the step: drops the blocked columns + index (guarded). */
	public function down(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('plc_cards')) {
			return null;
		}
		$table = $schema->getTable('plc_cards');
		$changed = false;
		if ($table->hasIndex('plc_cards_blocked')) {
			$table->dropIndex('plc_cards_blocked');
			$changed = true;
		}
		foreach (['blocked', 'blocked_reason', 'blocked_at'] as $column) {
			if ($table->hasColumn($column)) {
				$table->dropColumn($column);
				$changed = true;
			}
		}
		return $changed ? $schema : null;
	}
}
