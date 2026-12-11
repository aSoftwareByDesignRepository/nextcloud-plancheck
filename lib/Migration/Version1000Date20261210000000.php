<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** PlanCheck schema v1 — all plc_* tables (PRODUCT-SPEC §11.1). */
class Version1000Date20261210000000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		PlanCheckSchema::apply($schema);
		return $schema;
	}
}
