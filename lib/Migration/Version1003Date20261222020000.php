<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** S6 (FM-SV-01): plc_saved_views. PlanCheckSchema owns the guarded definition. */
class Version1003Date20261222020000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		PlanCheckSchema::apply($schema);
		return $schema;
	}

	/** Reverses the step: drops plc_saved_views (guarded). */
	public function down(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('plc_saved_views')) {
			return null;
		}
		$schema->dropTable('plc_saved_views');
		return $schema;
	}
}
