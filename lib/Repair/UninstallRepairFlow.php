<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Repair;

use OCP\IDBConnection;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Uninstall safety flow (ticketcheck UninstallRepairFlow pattern): true
 * only when the call stack shows a real app-removal path — never on
 * plain disable/upgrade, where data must be preserved.
 */
final class UninstallRepairFlow
{
	public static function isRemovalContext(): bool
	{
		$trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32);
		foreach ($trace as $frame) {
			$what = ($frame['class'] ?? '') . '::' . ($frame['function'] ?? '');
			if (str_contains($what, 'OC\\Installer::removeApp')
				|| str_contains($what, 'OC\\Core\\Command\\App\\Remove::execute')
				|| str_contains($what, 'OCA\\Settings\\Controller\\AppSettingsController::uninstallApp')) {
				return true;
			}
		}
		return false;
	}
}
