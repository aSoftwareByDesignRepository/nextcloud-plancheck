<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** S8 (FM-DP-02): plc_templates. PlanCheckSchema owns the guarded definition. */
class Version1004Date20261222030000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		PlanCheckSchema::apply($schema);
		return $schema;
	}

	/** Reverses the step: drops plc_templates (guarded). */
	public function down(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('plc_templates')) {
			return null;
		}
		$schema->dropTable('plc_templates');
		return $schema;
	}
}
