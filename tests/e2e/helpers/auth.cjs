'use strict';
/**
 * Shared login for the PlanCheck ATLAS contract specs.
 * Credentials come from the environment (never committed):
 *   NC_USER / NC_PASS                 any board member (owner for menus)
 *   PLC_BOARD_URL                     e.g. /apps/plancheck/boards/226
 */
async function login(page, kind) {
	const prefix = kind ? `NC_${kind}_` : 'NC_';
	const user = process.env[prefix + 'USER'] || process.env.NC_USER;
	const pass = process.env[prefix + 'PASS'] || process.env.NC_PASS;
	if (!user || !pass) {
		throw new Error('login: NC_USER/NC_PASS (or NC_<KIND>_USER/PASS) must be set');
	}
	await page.goto('/login', { waitUntil: 'domcontentloaded' });
	await page.fill('#user', user);
	await page.fill('#password', pass);
	await Promise.all([
		page.waitForURL((u) => !/\/login/.test(String(u)), { timeout: 30_000 }),
		page.click('button[type=submit]'),
	]);
}

function boardUrl() {
	return process.env.PLC_BOARD_URL || '/apps/plancheck/dashboard';
}

module.exports = { login, boardUrl };
