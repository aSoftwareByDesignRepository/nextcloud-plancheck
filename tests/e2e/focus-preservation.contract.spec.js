// @ts-check
/**
 * FOCUS_PRESERVATION_CONTRACT - the shared focus-rescue observer
 * (js/common/focus-preservation.js, synced from _shared) must survive hostile
 * DOM transitions: a rebuild under focus rescues to the rebuilt equivalent
 * (never <body>), a genuine user leave disarms the rescue, and a modal close
 * restores to the trigger.
 */
const { test } = require('@playwright/test');
const { login, boardUrl } = require('./helpers/auth.cjs');
const {
	assertRebuildPreservesFocus,
	assertLeaveThenWipeDoesNotSteal,
	assertModalRestoresFocus,
	assertUniqueLandmarks,
} = require('../../../_shared/e2e/focus-preservation-contract.js');

test.describe('FOCUS_PRESERVATION_CONTRACT', () => {
	test.skip(!process.env.NC_USER || !process.env.NC_PASS, 'Requires NC_USER / NC_PASS');

	test.beforeEach(async ({ page }) => {
		await page.setViewportSize({ width: 1280, height: 900 });
		await login(page);
		await page.goto(boardUrl(), { waitUntil: 'domcontentloaded' });
		await page.waitForSelector('.plc-kanban-card', { timeout: 45_000 });
	});

	test('rebuild under focus rescues to the rebuilt equivalent (never body)', async ({ page }) => {
		await assertRebuildPreservesFocus(page, {
			target: '.plc-kanban-card',
			scope: '#app-content',
			rebuild: () =>
				page.evaluate(() => {
					const card = document.querySelector('.plc-kanban-card');
					const list = card.closest('.plc-column__cards');
					list.replaceWith(list.cloneNode(true));
					return true;
				}),
		});
	});

	test('a genuine leave disarms the rescue (no focus steal on later wipe)', async ({ page }) => {
		await assertLeaveThenWipeDoesNotSteal(page, {
			target: '.plc-kanban-card',
			scope: '#app-content',
			leave: async () => {
				// Trusted click on a non-focusable region: focus goes to body.
				await page.mouse.click(5, 300);
			},
			rebuild: () =>
				page.evaluate(() => {
					const list = document.querySelector('.plc-column__cards');
					list.replaceWith(list.cloneNode(true));
				}),
		});
	});

	test('card dialog close restores focus to the invoking card', async ({ page }) => {
		await assertModalRestoresFocus(page, {
			openTrigger: '.plc-kanban-card',
			dialog: 'dialog.plc-dialog[open]',
			closeControl: 'dialog.plc-dialog[open] .plc-dialog__close',
		});
	});

	test('landmarks are unique inside the app content', async ({ page }) => {
		await assertUniqueLandmarks(page, { scope: '#app-content' });
	});
});
