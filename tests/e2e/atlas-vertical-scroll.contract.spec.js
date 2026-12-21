// @ts-check
/**
 * ATLAS_VERTICAL_SCROLL_CONTRACT - a tall board page must scroll to its last
 * column; guards unpaired overflow-x:clip truncating tall content.
 */
const { test } = require('@playwright/test');
const { login, boardUrl } = require('./helpers/auth.cjs');
const { assertAtlasVerticalScrollReachable } = require('../../../_shared/e2e/atlas-vertical-scroll-contract.js');

test.describe('ATLAS_VERTICAL_SCROLL_CONTRACT', () => {
	test.skip(!process.env.NC_USER || !process.env.NC_PASS, 'Requires NC_USER / NC_PASS');

	test('board page scrolls to the end of the last column', async ({ page }) => {
		await page.setViewportSize({ width: 320, height: 640 });
		await login(page);
		await page.goto(boardUrl(), { waitUntil: 'domcontentloaded' });
		await page.waitForSelector('.plc-column', { timeout: 45_000 });

		await assertAtlasVerticalScrollReachable(page, {
			scrollport: '#app-content',
			target: '.plc-column:last-of-type',
			bottomSlopPx: 12,
		});
	});
});
