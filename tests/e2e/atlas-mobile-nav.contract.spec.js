// @ts-check
/**
 * ATLAS_MOBILE_NAV_CONTRACT - at phone width the in-page Menu opens the
 * navigation drawer and the page does not pan horizontally.
 */
const { test } = require('@playwright/test');
const { login } = require('./helpers/auth.cjs');
const { assertAtlasMobileNav } = require('../../../_shared/e2e/atlas-mobile-nav-contract.js');

test.describe('ATLAS_MOBILE_NAV_CONTRACT', () => {
	test.skip(!process.env.NC_USER || !process.env.NC_PASS, 'Requires NC_USER / NC_PASS');

	test('board shell: in-page Menu opens the drawer without horizontal pan', async ({ page }) => {
		await page.setViewportSize({ width: 375, height: 800 });
		await login(page);
		await page.goto('/apps/plancheck/dashboard', { waitUntil: 'domcontentloaded' });
		await page.waitForSelector('#plc-main-content', { timeout: 45_000 });

		await assertAtlasMobileNav(page, {
			toggle: page.locator('#plc-nav-toggle'),
			nav: page.locator('#app-navigation'),
			openClass: /plc-nav--open/,
		});
	});
});
