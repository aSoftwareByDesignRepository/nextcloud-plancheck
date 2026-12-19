#!/usr/bin/env node
/**
 * Behavioural fixture tests for js/pages/dashboard.js (FM-05).
 * Run: node tests/js/dashboard.test.cjs
 * Covers: attention-queue ordering (AC-5.2), ?filter= persistence reads
 * (AC-5.3 leg), cap-20 (FM-05), missing optional keys omit their UI
 * instead of rendering placeholder text (AC-5.6 / principle 23).
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'pages', 'dashboard.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
  if (!cond) { failures += 1; process.stderr.write('FAIL: ' + msg + '\n'); }
}

class FakeEl {
  constructor(tag) {
    this.tagName = String(tag).toUpperCase();
    this.children = [];
    this.attributes = {};
    this._text = '';
    this.hidden = false;
    this.className = '';
    this.style = {};
    this.parentNode = null;
  }
  setAttribute(k, v) { this.attributes[k] = String(v); }
  getAttribute(k) { return k in this.attributes ? this.attributes[k] : null; }
  removeAttribute(k) { delete this.attributes[k]; }
  appendChild(c) { c.parentNode = this; this.children.push(c); return c; }
  addEventListener() {}
  scrollIntoView() {}
  focus() {}
  set textContent(v) { this._text = String(v === null || v === undefined ? '' : v); this.children = []; }
  get textContent() {
    let out = this._text;
    for (const c of this.children) out += (c && c.textContent !== undefined ? c.textContent : String(c));
    return out;
  }
}

function makeEl(tag, attrs, children) {
  const node = new FakeEl(tag);
  if (attrs) {
    Object.keys(attrs).forEach((k) => {
      const v = attrs[k];
      if (v === null || v === undefined || v === false) return;
      if (k === 'class') node.className = v;
      else if (k === 'text') node.textContent = v;
      else if (k === 'html') node._text = String(v);
      else if (k.slice(0, 2) === 'on' && typeof v === 'function') { /* ignored in harness */ }
      else node.setAttribute(k, v === true ? '' : v);
    });
  }
  (children || []).forEach((c) => {
    if (!c) return;
    node.appendChild(typeof c === 'string' ? { textContent: c } : c);
  });
  return node;
}

const IDS = ['plc-dashboard-loading','plc-dashboard-error','plc-dashboard-stats','plc-board-grid','plc-board-pills','plc-boards-count','plc-board-filter-count','plc-boards-empty-filter','plc-attention-list','plc-attention-empty','plc-attention-more','plc-attention-footer','plc-attention-open-overview','plc-my-cards','plc-boards','plc-dashboard-empty','plc-new-board-btn','plc-create-first-board'];

function texts(el) {
  const out = [];
  (function walk(n) {
    if (!n) return;
    if (n._text) out.push(n._text);
    (n.children || []).forEach(walk);
  })(el);
  return out;
}

async function boot(fixture, search) {
  const byId = {};
  IDS.forEach((id) => { const e = new FakeEl('div'); e.id = id; byId[id] = e; });
  const documentStub = {
    getElementById: (id) => byId[id] || null,
    createElement: (tag) => new FakeEl(tag),
    createTextNode: (txt) => ({ textContent: String(txt) }),
  };
  const PLC = {
    t: (s, vars) => {
      let i = 0;
      let out = String(s).replace(/%s/g, () => String(Array.isArray(vars) ? vars[i++] : vars));
      return out;
    },
    el: makeEl,
    api: () => Promise.resolve(fixture),
    appBase: () => 'https://example.test/index.php/apps/plancheck',
    badge: (variant, text) => makeEl('span', { class: 'plc-badge plc-badge--' + variant }, [makeEl('span', { text })]),
    fmtDate: (iso) => String(iso).slice(0, 10),
    openDialog: () => ({ dialog: new FakeEl('dialog'), close() {} }),
  };
  const sandbox = {
    window: null,
    document: documentStub,
    PLC,
    location: { search: search || '', hash: '', href: 'https://example.test/index.php/apps/plancheck/dashboard' + (search || '') },
    history: { replaceState() {} },
    URL, URLSearchParams, AbortController, console,
    setTimeout, clearTimeout, setImmediate,
  };
  sandbox.window = sandbox;
  sandbox.window.PLC = PLC;
  vm.createContext(sandbox);
  vm.runInContext(SRC, sandbox, { filename: 'dashboard.js' });
  // flush promise chain (api resolve -> render)
  for (let i = 0; i < 5; i++) await new Promise((r) => setImmediate(r));
  return byId;
}

function attentionTitles(byId) {
  return byId['plc-attention-list'].children.map((li) => li.children[0].textContent);
}

async function main() {
  const now = Date.now();
  const iso = (ms) => new Date(ms).toISOString();
  // --- Scenario 1: ordering + badges + owned filter from URL + missing updatedAt omitted
  let byId = await boot({
    stats: [
      { label: 'Boards', value: 2 },
      { label: 'My cards', value: 4 },
      { label: 'Due within 7 days', value: 3 },
    ],
    boards: [
      { id: 1, title: 'Alpha', role: 'owner', updatedAt: '2026-12-01 10:00:00' },
      { id: 2, title: 'Beta', role: 'viewer' }, // no updatedAt key (AC-5.6)
    ],
    mycards: [
      { id: 9, boardId: 2, title: 'Later', dueAt: iso(now + 30 * 86400000) },
      { id: 7, boardId: 1, title: 'Old', dueAt: iso(now - 86400000) },
      { id: 8, boardId: 1, title: 'Soon', dueAt: iso(now + 86400000) },
      { id: 10, boardId: 1, title: 'Undated' }, // no dueAt key (AC-5.6)
    ],
  }, '?filter=owned');

  assert(byId['plc-dashboard-empty'].hidden === true, 'populated: empty state hidden');
  assert(byId['plc-boards'].hidden === false, 'populated: boards section visible');
  const titles = attentionTitles(byId);
  assert(JSON.stringify(titles) === JSON.stringify(['Old', 'Soon', 'Later', 'Undated']), 'attention order overdue>due-soon>future>undated, got ' + JSON.stringify(titles));
  const allText = byId['plc-attention-list'].textContent;
  assert(allText.includes('Overdue'), 'overdue badge text present');
  assert(allText.includes('Alpha'), 'board title present in attention row');
  assert(allText.includes('No due date'), 'undated card shows No due date');
  const gridTitles = byId['plc-board-grid'].children.map((a) => a.textContent);
  assert(gridTitles.length === 1 && gridTitles[0].includes('Alpha'), '?filter=owned shows only owned tile, got ' + JSON.stringify(gridTitles));
  assert(byId['plc-board-filter-count'].textContent === 'One board', 'filter count uses the singular form for 1, got ' + JSON.stringify(byId['plc-board-filter-count'].textContent));
  assert(byId['plc-dashboard-stats'].children.length === 3, 'three stat tiles rendered');
  assert(byId['plc-dashboard-stats'].children[0].getAttribute('href') === '#plc-boards', 'Boards tile links to #plc-boards');
  assert(String(byId['plc-dashboard-stats'].children[1].getAttribute('href')).endsWith('/overview'), 'My cards tile links to /overview (FM-OV-06)');

  // --- Scenario 2: FM-OV-06 preview cap 5 + more line + footer link
  const many = [];
  for (let i = 0; i < 25; i++) many.push({ id: 100 + i, boardId: 1, title: 'Card ' + i });
  byId = await boot({
    stats: [],
    boards: [{ id: 1, title: 'Alpha', role: 'owner' }],
    mycards: many,
  }, '');
  assert(byId['plc-attention-list'].children.length === 5, 'attention preview capped at 5, got ' + byId['plc-attention-list'].children.length);
  assert(byId['plc-attention-more'].hidden === false && byId['plc-attention-more'].textContent.includes('20'), 'more line names remaining 20');
  assert(byId['plc-attention-footer'].hidden === false, 'Open My tasks footer visible with preview');
  assert(String(byId['plc-attention-open-overview'].getAttribute('href')).endsWith('/overview'), 'footer links to /overview');

  // --- Scenario 3: empty state
  byId = await boot({ stats: [{ label: 'Boards', value: 0 }], boards: [], mycards: [] }, '');
  assert(byId['plc-dashboard-empty'].hidden === false, 'empty: empty state visible');
  assert(byId['plc-boards'].hidden === true && byId['plc-my-cards'].hidden === true, 'empty: populated sections hidden (single CTA owner)');

  // --- Scenario 4: sparse payload (no stats key at all, minimal board/card)
  byId = await boot({ boards: [{ id: 5, title: 'Solo' }], mycards: [{ id: 3, title: 'Bare' }] }, '');
  assert(byId['plc-dashboard-stats'].children.length === 0, 'missing stats omits stat strip tiles, no crash');
  assert(!byId['plc-board-grid'].textContent.includes('undefined'), 'no undefined placeholder in grid');
  assert(!byId['plc-attention-list'].textContent.includes('undefined'), 'no undefined placeholder in attention');
  assert(byId['plc-attention-list'].children.length === 1, 'bare card still listed');

  if (failures) { process.stderr.write(failures + ' failure(s)\n'); process.exit(1); }
  console.log('dashboard.test.cjs: all assertions passed');
}

main().catch((e) => { process.stderr.write('ERROR ' + (e && e.stack || e) + '\n'); process.exit(1); });
