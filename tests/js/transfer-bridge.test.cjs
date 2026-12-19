#!/usr/bin/env node
/**
 * Contract fixture for js/transfer-bridge.js.
 * Run: node tests/js/transfer-bridge.test.cjs
 *
 * The shared config-transfer page (synced js/transfer.js) expects
 * window.PlanCheckApi / window.PlanCheckMessaging. AssetRegistrar only loads
 * the bridge `is_file`-guarded, so a missing or broken bridge silently
 * disabled the whole Transfer UI (found in the 2026-12-19 surface sweep).
 * This pins the contract and the '/api' → kernel path mapping.
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'transfer-bridge.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
  if (!cond) { failures += 1; process.stderr.write('FAIL: ' + msg + '\n'); }
}

const calls = [];
const toasts = [];
const live = {};
const sandbox = {
  window: {
    PLC: {
      appBase: () => '/index.php/apps/plancheck',
      api: (p, o) => { calls.push({ p, o }); return Promise.resolve({ ok: true }); },
      toast: (kind, text) => toasts.push({ kind, text }),
    },
  },
  document: { getElementById: (id) => ({ set textContent(v) { live[id] = v; } }) },
  FormData,
  Object,
  String,
};
sandbox.window.window = sandbox.window;
vm.runInNewContext(SRC, sandbox, { filename: 'transfer-bridge.js' });

const api = sandbox.window.PlanCheckApi;
const msg = sandbox.window.PlanCheckMessaging;
assert(api && typeof api === 'object', 'PlanCheckApi is exposed');
assert(msg && typeof msg === 'object', 'PlanCheckMessaging is exposed');
for (const m of ['url', 'get', 'post', 'upload']) assert(api && typeof api[m] === 'function', 'PlanCheckApi.' + m + ' is a function');
for (const m of ['alert', 'polite']) assert(msg && typeof msg[m] === 'function', 'PlanCheckMessaging.' + m + ' is a function');

assert(api.url('/api/admin/transfer/status') === '/index.php/apps/plancheck/api/admin/transfer/status', 'url() maps /api to the app route, got ' + api.url('/api/admin/transfer/status'));

calls.length = 0;
api.get('/api/admin/transfer/status');
assert(calls.length === 1 && calls[0].p === '/admin/transfer/status', 'get() strips the /api prefix, got ' + JSON.stringify(calls[0]));

calls.length = 0;
api.post('/api/admin/transfer/apply', { pendingId: 'x' });
assert(calls.length === 1 && calls[0].p === '/admin/transfer/apply' && calls[0].o.method === 'POST' && calls[0].o.json.pendingId === 'x', 'post() sends JSON through the kernel, got ' + JSON.stringify(calls[0]));

calls.length = 0;
api.upload('/api/admin/transfer/preview', 'file-bytes', { mode: 'merge' });
assert(calls.length === 1 && calls[0].p === '/admin/transfer/preview' && calls[0].o.method === 'POST' && calls[0].o.formData instanceof FormData, 'upload() posts multipart through the kernel');
assert(calls[0].o.formData.get('mode') === 'merge', 'upload() forwards extra fields');

msg.alert('boom');
msg.polite('fine');
assert(toasts.length === 2 && toasts[0].kind === 'error' && toasts[1].kind === 'success', 'alert/polite map to error/success toasts, got ' + JSON.stringify(toasts));
assert(live['plc-transfer-result-live'] === 'fine', 'polite() updates the live region');

if (failures) { process.stderr.write(failures + ' failure(s)\n'); process.exit(1); }
process.stdout.write('transfer-bridge.test.cjs: ALL PASS\n');
