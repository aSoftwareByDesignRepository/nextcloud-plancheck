#!/usr/bin/env node
/**
 * PlanCheck screenshot-matrix capture (FM-08 / AC-8.1).
 *
 * Plain-node Playwright driver (no @playwright/test harness in this app);
 * the farm gate `.cursor/atlas-farm-v3/scripts/check-screenshot-matrix.py
 * plancheck` only requires this file to exist and every declared cell PNG
 * to be present under artifacts/plancheck/craft/web/.
 *
 * Run (from the app dir, dev instance up on :8081):
 *   node e2e/capture-screenshot-matrix.spec.js
 * Env overrides: PLC_BASE (default http://localhost:8081/index.php),
 * PLC_QA_FILE (default /tmp/opencode/plc-qa-users.json — {admin:{uid,pw},
 * alice:{uid,pw}}), PLC_SHOT_OUT (default <workspace>/.cursor/atlas-farm-v3/
 * artifacts/plancheck/craft/web).
 *
 * States: populated = alice's real boards as-is; empty = a throwaway user
 * whose welcome board is deleted (deleted afterwards); board/filtered =
 * first board from alice's grid, filtered = first label/assignee pill
 * pressed at capture time.
 */
'use strict';
const fs = require('fs');
const path = require('path');

let chromium;
try {
  ({ chromium } = require('playwright'));
} catch (e) {
  ({ chromium } = require('/home/alex/Development/nextcloud-dev/nextcloud/apps/arbeitszeitcheck/node_modules/playwright'));
}

const BASE = process.env.PLC_BASE || 'http://localhost:8081/index.php';
const qa = JSON.parse(fs.readFileSync(process.env.PLC_QA_FILE || '/tmp/opencode/plc-qa-users.json', 'utf8'));
const MANIFEST = JSON.parse(fs.readFileSync(path.join(__dirname, 'screenshot-matrix.json'), 'utf8'));

function defaultOutDir() {
  let dir = __dirname;
  for (let i = 0; i < 8; i++) {
    const candidate = path.join(dir, '.cursor', 'atlas-farm-v3', 'artifacts', 'plancheck', 'craft', 'web');
    // Workspace root, not nextcloud/: the farm gate resolves artifacts from
    // the repo root, so anchor on root/nextcloud/apps existing.
    if (fs.existsSync(path.join(dir, '.cursor', 'atlas-farm-v3', 'scripts', 'check-screenshot-matrix.py'))
      && fs.existsSync(path.join(dir, 'nextcloud', 'apps'))) return candidate;
    dir = path.dirname(dir);
  }
  return path.resolve(__dirname, '..', '..', '..', '..', '.cursor', 'atlas-farm-v3', 'artifacts', 'plancheck', 'craft', 'web');
}
const OUT = process.env.PLC_SHOT_OUT || defaultOutDir();
fs.mkdirSync(OUT, { recursive: true });

const VIEWPORTS = { mobile: { width: 320, height: 800 }, tablet: { width: 768, height: 800 }, desktop: { width: 1280, height: 800 } };

async function login(browser, user, viewport, colorScheme) {
  const ctx = await browser.newContext({ viewport, colorScheme: colorScheme || 'light' });
  const page = await ctx.newPage();
  await page.goto(BASE + '/login', { waitUntil: 'load', timeout: 60000 });
  await page.fill('#user', user.uid);
  await page.fill('#password', user.pw);
  await page.press('#password', 'Enter');
  await page.waitForTimeout(4000);
  // Login POST rotates the token on the login page itself; land on the
  // dashboard so session + requesttoken are settled (predecessor pattern).
  await page.goto(BASE + '/apps/plancheck/dashboard', { waitUntil: 'load', timeout: 60000 }).catch(() => {});
  await page.waitForTimeout(1500);
  return { ctx, page };
}

async function shot(page, urlPath, file) {
  await page.goto(BASE + urlPath, { waitUntil: 'load', timeout: 60000 });
  await page.waitForTimeout(2200);
  await page.screenshot({ path: path.join(OUT, file) });
  console.log('shot', file);
}

async function ocs(user, method, p, form) {
  const res = await fetch('http://localhost:8081/ocs/v2.php' + p, {
    method,
    headers: { 'OCS-APIRequest': 'true', Authorization: 'Basic ' + Buffer.from(user.uid + ':' + user.pw).toString('base64'), 'Content-Type': 'application/x-www-form-urlencoded' },
    body: form ? new URLSearchParams(form).toString() : undefined,
  });
  return res.status;
}

(async () => {
  const browser = await chromium.launch();
  const cells = [];
  for (const s of MANIFEST.surfaces) {
    const states = s.states || ['current'];
    for (const state of states) for (const vp of Object.keys(VIEWPORTS)) cells.push(`${MANIFEST.prefix}-${s.id}-${state}-${vp}.png`);
    if (s.dark) cells.push(`${MANIFEST.prefix}-${s.id}-${states[0]}-desktop-dark.png`);
  }
  console.log('expected cells:', cells.length, 'out:', OUT);

  // ---- populated surfaces as alice (dashboard, board, denied)
  const aliceLight = {};
  for (const vp of Object.keys(VIEWPORTS)) aliceLight[vp] = await login(browser, qa.alice, VIEWPORTS[vp], 'light');
  const aliceDark = await login(browser, qa.alice, VIEWPORTS.desktop, 'dark');

  const boardId = await aliceLight.desktop.page.evaluate(() => {
    const a = document.querySelector('#plc-board-grid .plc-board-tile');
    const m = a ? (a.getAttribute('href') || '').match(/boards\/(\d+)/) : null;
    return m ? m[1] : null;
  });
  if (!boardId) throw new Error('no board tile on alice dashboard — cannot capture board cells');

  for (const vp of Object.keys(VIEWPORTS)) {
    const page = aliceLight[vp].page;
    await shot(page, '/apps/plancheck/dashboard', `plc-dashboard-populated-${vp}.png`);
    await shot(page, '/apps/plancheck/boards/' + boardId, `plc-board-populated-${vp}.png`);
    await shot(page, '/apps/plancheck/boards/' + boardId + '/timeline', `plc-timeline-populated-${vp}.png`);
    // filtered: press the first filter pill if the board has any
    await page.goto(BASE + '/apps/plancheck/boards/' + boardId, { waitUntil: 'load' });
    await page.waitForTimeout(2000);
    const pill = page.locator('#plc-board-filters .plc-filter').first();
    if (await pill.count()) { await pill.click().catch(() => {}); await page.waitForTimeout(1000); }
    await page.screenshot({ path: path.join(OUT, `plc-board-filtered-${vp}.png`) });
    console.log('shot', `plc-board-filtered-${vp}.png`);
    await shot(page, '/apps/plancheck/access-denied', `plc-denied-current-${vp}.png`);
  }
  await shot(aliceDark.page, '/apps/plancheck/dashboard', 'plc-dashboard-populated-desktop-dark.png');
  await shot(aliceDark.page, '/apps/plancheck/boards/' + boardId, 'plc-board-populated-desktop-dark.png');
  await shot(aliceDark.page, '/apps/plancheck/boards/' + boardId + '/timeline', 'plc-timeline-populated-desktop-dark.png');
  await shot(aliceDark.page, '/apps/plancheck/access-denied', 'plc-denied-current-desktop-dark.png');

  // FM-OV-12 overview cells (FM-08 manifest) as bob: alice owns boards but
  // has zero assigned cards (empty state), bob carries the populated queue.
  for (const vp of Object.keys(VIEWPORTS)) {
    const { ctx, page } = await login(browser, qa.bob, VIEWPORTS[vp], 'light');
    await shot(page, '/apps/plancheck/overview', `plc-overview-populated-${vp}.png`);
    await shot(page, '/apps/plancheck/overview?view=person', `plc-overview-person-populated-${vp}.png`);
    await shot(page, '/apps/plancheck/overview?view=person&personUid=' + encodeURIComponent(qa.bob.uid), `plc-overview-person-drilldown-populated-${vp}.png`);
    await shot(page, '/apps/plancheck/overview?view=boards', `plc-overview-boards-populated-${vp}.png`);
    await shot(page, '/apps/plancheck/overview?mode=horizon', `plc-overview-horizon-populated-${vp}.png`);
    await ctx.close();
  }
  {
    const { ctx, page } = await login(browser, qa.bob, VIEWPORTS.desktop, 'dark');
    await shot(page, '/apps/plancheck/overview', 'plc-overview-populated-desktop-dark.png');
    await shot(page, '/apps/plancheck/overview?view=person', 'plc-overview-person-populated-desktop-dark.png');
    await shot(page, '/apps/plancheck/overview?view=person&personUid=' + encodeURIComponent(qa.bob.uid), 'plc-overview-person-drilldown-populated-desktop-dark.png');
    await shot(page, '/apps/plancheck/overview?view=boards', 'plc-overview-boards-populated-desktop-dark.png');
    await shot(page, '/apps/plancheck/overview?mode=horizon', 'plc-overview-horizon-populated-desktop-dark.png');
    await ctx.close();
  }

  // ---- settings sections as admin
  for (const vp of Object.keys(VIEWPORTS)) {
    const { ctx, page } = await login(browser, qa.admin, VIEWPORTS[vp], 'light');
    for (const slug of ['access', 'boards', 'license', 'import', 'administration', 'personal', 'support']) {
      await shot(page, '/apps/plancheck/settings/' + slug, `plc-settings-${slug}-current-${vp}.png`);
    }
    await ctx.close();
  }
  {
    const { ctx, page } = await login(browser, qa.admin, VIEWPORTS.desktop, 'dark');
    for (const slug of ['access', 'boards', 'license', 'import', 'administration', 'personal', 'support']) {
      await shot(page, '/apps/plancheck/settings/' + slug, `plc-settings-${slug}-current-desktop-dark.png`);
    }
    await ctx.close();
  }

  // ---- dashboard-empty via a throwaway user (removed afterwards)
  const freshUid = 'plcshot' + Date.now().toString(36);
  const freshPw = 'ShotPw12345!';
  await ocs(qa.admin, 'POST', '/cloud/users', { userid: freshUid, password: freshPw, displayName: 'Shot Fresh' });
  try {
    for (const vp of Object.keys(VIEWPORTS)) {
      const { ctx, page } = await login(browser, { uid: freshUid, pw: freshPw }, VIEWPORTS[vp], 'light');
      await page.evaluate(async () => {
        const d = await PLC.api('/boards').catch(() => ({ boards: [] }));
        for (const b of d.boards || []) { try { await PLC.api('/boards/' + b.id, { method: 'DELETE' }); } catch (e) {} }
      });
      await page.reload({ waitUntil: 'load' });
      await page.waitForTimeout(2000);
      await page.screenshot({ path: path.join(OUT, `plc-dashboard-empty-${vp}.png`) });
      console.log('shot', `plc-dashboard-empty-${vp}.png`);
      await shot(page, '/apps/plancheck/overview', `plc-overview-empty-${vp}.png`);
      await ctx.close();
    }
    const { ctx, page } = await login(browser, { uid: freshUid, pw: freshPw }, VIEWPORTS.desktop, 'light');
    await page.evaluate(async () => {
      const d = await PLC.api('/boards').catch(() => ({ boards: [] }));
      for (const b of d.boards || []) { try { await PLC.api('/boards/' + b.id, { method: 'DELETE' }); } catch (e) {} }
    });
    await ctx.close();
  } finally {
    await ocs(qa.admin, 'DELETE', '/cloud/users/' + encodeURIComponent(freshUid), null);
  }

  // ---- timeline-empty via a throwaway board on alice (deleted afterwards)
  // A freshly created board with default columns and no dated cards renders
  // the empty timeline state (FM-08 / AC-8.1, decision 2026-12-21 timeline-empty).
  {
    const { ctx: tlCtx, page } = await login(browser, qa.alice, VIEWPORTS.desktop, 'light');
    const boardId = await page.evaluate(async () => {
      const d = await PLC.api('/boards', { method: 'POST', json: { title: 'Timeline Empty Probe' } });
      return d.board ? d.board.id : null;
    });
    await tlCtx.close();
    if (!boardId) {
      console.log('SKIP timeline-empty: API call returned no board');
    } else {
      for (const vp of Object.keys(VIEWPORTS)) {
        const { ctx: tl2, page: p2 } = await login(browser, qa.alice, VIEWPORTS[vp], 'light');
        await shot(p2, '/apps/plancheck/boards/' + boardId + '/timeline', `plc-timeline-empty-${vp}.png`);
        await tl2.close();
      }
      // clean up the probe board once, after all captures
      const { ctx: tl3, page: p3 } = await login(browser, qa.alice, VIEWPORTS.desktop, 'light');
      await p3.evaluate(async () => { try { await PLC.api('/boards/' + boardId, { method: 'DELETE' }); } catch (e) {} });
      await tl3.close();
    }
  }

  // ---- Family-UI SPEC dark cross-product (FM-08): dark at mobile/tablet
  // for every UI surface-state, plus dark-desktop for the second states
  // (dashboard-empty, board-filtered). The farm gate declares desktop-dark
  // only; these 26 cells complete the SPEC 320/768/1280 x light+dark grid
  // (72/72). Additive block — overview-lane cells above are untouched.
  const darkExtra = [];
  {
    for (const vp of ['mobile', 'tablet']) {
      const { ctx, page } = await login(browser, qa.alice, VIEWPORTS[vp], 'dark');
      await shot(page, '/apps/plancheck/dashboard', `plc-dashboard-populated-${vp}-dark.png`);
      await shot(page, '/apps/plancheck/boards/' + boardId, `plc-board-populated-${vp}-dark.png`);
      await page.goto(BASE + '/apps/plancheck/boards/' + boardId, { waitUntil: 'load' });
      await page.waitForTimeout(2000);
      const pill = page.locator('#plc-board-filters .plc-filter').first();
      if (await pill.count()) { await pill.click().catch(() => {}); await page.waitForTimeout(1000); }
      await page.screenshot({ path: path.join(OUT, `plc-board-filtered-${vp}-dark.png`) });
      console.log('shot', `plc-board-filtered-${vp}-dark.png`);
      await shot(page, '/apps/plancheck/access-denied', `plc-denied-current-${vp}-dark.png`);
      darkExtra.push(`plc-dashboard-populated-${vp}-dark.png`, `plc-board-populated-${vp}-dark.png`, `plc-board-filtered-${vp}-dark.png`, `plc-denied-current-${vp}-dark.png`);
      await ctx.close();
    }
    {
      const { ctx, page } = await login(browser, qa.alice, VIEWPORTS.desktop, 'dark');
      await page.goto(BASE + '/apps/plancheck/boards/' + boardId, { waitUntil: 'load' });
      await page.waitForTimeout(2000);
      const pill = page.locator('#plc-board-filters .plc-filter').first();
      if (await pill.count()) { await pill.click().catch(() => {}); await page.waitForTimeout(1000); }
      await page.screenshot({ path: path.join(OUT, 'plc-board-filtered-desktop-dark.png') });
      console.log('shot plc-board-filtered-desktop-dark.png');
      darkExtra.push('plc-board-filtered-desktop-dark.png');
      await ctx.close();
    }
    for (const vp of ['mobile', 'tablet']) {
      const { ctx, page } = await login(browser, qa.admin, VIEWPORTS[vp], 'dark');
      for (const slug of ['access', 'boards', 'license', 'import', 'administration', 'personal', 'support']) {
        await shot(page, '/apps/plancheck/settings/' + slug, `plc-settings-${slug}-current-${vp}-dark.png`);
        darkExtra.push(`plc-settings-${slug}-current-${vp}-dark.png`);
      }
      await ctx.close();
    }
    const freshDarkUid = 'plcfamshot' + Date.now().toString(36);
    await ocs(qa.admin, 'POST', '/cloud/users', { userid: freshDarkUid, password: freshPw, displayName: 'Shot Fresh Dark' });
    try {
      for (const vp of Object.keys(VIEWPORTS)) {
        const { ctx, page } = await login(browser, { uid: freshDarkUid, pw: freshPw }, VIEWPORTS[vp], 'dark');
        await page.evaluate(async () => {
          const d = await PLC.api('/boards').catch(() => ({ boards: [] }));
          for (const b of d.boards || []) { try { await PLC.api('/boards/' + b.id, { method: 'DELETE' }); } catch (e) {} }
        });
        await page.reload({ waitUntil: 'load' });
        await page.waitForTimeout(2000);
        await page.screenshot({ path: path.join(OUT, `plc-dashboard-empty-${vp}-dark.png`) });
        console.log('shot', `plc-dashboard-empty-${vp}-dark.png`);
        darkExtra.push(`plc-dashboard-empty-${vp}-dark.png`);
        await ctx.close();
      }
    } finally {
      await ocs(qa.admin, 'DELETE', '/cloud/users/' + encodeURIComponent(freshDarkUid), null);
    }
    const darkMissing = darkExtra.filter((f) => !fs.existsSync(path.join(OUT, f)));
    console.log('dark cross-product captured', darkExtra.length - darkMissing.length + '/' + darkExtra.length, darkMissing.length ? 'MISSING ' + darkMissing.join(',') : '');
    if (darkMissing.length) process.exitCode = 1;
  }

  for (const s of [aliceLight, aliceDark]) {
    const sessions = Array.isArray(s) ? s : [s];
    for (const sess of sessions) { try { await sess.ctx.close(); } catch (e) {} }
  }
  await browser.close();

  const missing = cells.filter((f) => !fs.existsSync(path.join(OUT, f)));
  console.log('captured', cells.length - missing.length + '/' + cells.length, missing.length ? 'MISSING ' + missing.join(',') : '');
  process.exit(missing.length ? 1 : 0);
})().catch((e) => { console.error(e && e.stack || e); process.exit(1); });
