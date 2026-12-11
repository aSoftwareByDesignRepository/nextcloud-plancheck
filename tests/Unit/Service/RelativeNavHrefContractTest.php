<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * No relative "../" navigation hrefs in templates. From
 * /apps/plancheck/overview, "../dashboard" resolves to /apps/dashboard
 * (owner-reported dead end, 2026-12-11) — page-to-page links must use
 * the absolute route URLs the controller passes as urls.home/overview.
 */
final class RelativeNavHrefContractTest extends TestCase {
	private string $root;

	protected function setUp(): void { $this->root = dirname(__DIR__, 3); }
	private function read(string $rel): string {
		$p = $this->root . '/' . $rel;
		self::assertFileExists($p, $rel);
		return (string)file_get_contents($p);
	}

	public function testNoParentRelativeHrefsInTemplates(): void {
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/templates'));
		foreach ($it as $file) {
			if (!$file->isFile() || $file->getExtension() !== 'php') continue;
			$src = (string)file_get_contents($file->getPathname());
			self::assertStringNotContainsString(
				'href="../',
				$src,
				'relative ../ href in ' . str_replace($this->root . '/', '', $file->getPathname())
			);
		}
	}

	public function testOverviewAndDashboardUseRouteUrls(): void {
		$this->assertStringContainsString(
			"\$_['urls']['home']",
			$this->read('templates/overview.php'),
			'overview empty-state links must use urls.home'
		);
		$this->assertStringContainsString(
			"\$_['urls']['overview']",
			$this->read('templates/dashboard.php'),
			'dashboard attention footer must use urls.overview'
		);
		$ctl = $this->read('lib/Controller/PageController.php');
		self::assertStringContainsString("linkToRoute('plancheck.page.dashboard')", $ctl);
		self::assertStringContainsString("linkToRoute('plancheck.page.overview')", $ctl);
	}
}
