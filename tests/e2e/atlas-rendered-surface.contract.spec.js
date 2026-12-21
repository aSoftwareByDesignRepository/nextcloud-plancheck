// @ts-check
/**
 * ATLAS_RENDERED_SURFACE_CONTRACT - asserts the rendered truth of the app's
 * page surfaces: list markers not reset by shell CSS, selects centred, icons
 * with real boxes, controls not text-centred, panels not empty, card grids not
 * staggered, and header/body content edges aligned.
 */
const { test } = require('@playwright/test');
const { login, boardUrl } = require('./helpers/auth.cjs');
const { assertAtlasRenderedSurface } = require('../../../_shared/e2e/atlas-rendered-surface-contract.js');

const SURFACES = [
	['/apps/plancheck/dashboard', 'dashboard'],
	['/apps/plancheck/overview', 'overview'],
	[boardUrl(), 'board'],
	['/apps/plancheck/settings/personal', 'settings personal'],
];

test.describe('ATLAS_RENDERED_SURFACE_CONTRACT', () => {
	test.skip(!process.env.NC_USER || !process.env.NC_PASS, 'Requires NC_USER / NC_PASS');

	for (const [path, name] of SURFACES) {
		test(`rendered surface: ${name}`, async ({ page }) => {
			await page.setViewportSize({ width: 1280, height: 900 });
			await login(page);
			await page.goto(path, { waitUntil: 'domcontentloaded' });
			await page.waitForSelector('#plc-main-content', { timeout: 45_000 });

			await assertAtlasRenderedSurface(page, {
				content: '#plc-main-content',
				lists: true,
				selects: true,
				icons: true,
				centering: true,
				controls: true,
				panels: true,
				grids: true,
				headerAlignment: true,
				degenerateImages: true,
			});
		});
	}
});
