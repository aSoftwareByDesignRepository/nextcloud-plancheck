<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Repair;

use OCA\PlanCheck\Migration\PlanCheckSchema;

/** Single table catalog shared by EnsureSchema + UninstallDropTables. */
final class SchemaTableCatalog
{
	/** @var list<string> */
	public const EXPECTED_TABLES = PlanCheckSchema::TABLES;
}
