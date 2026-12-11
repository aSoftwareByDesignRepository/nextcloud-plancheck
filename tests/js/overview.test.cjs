#!/usr/bin/env node
/**
 * Behavioural fixture tests for js/pages/overview.js (FM-OV-02/03/04/05).
 * Run: node tests/js/overview.test.cjs
 * Covers: group rendering + signal/link chips (AC-2.1/2.2), filter pill
 * (AC-2.3), horizon buckets (AC-5.1/5.2), people list (AC-3.x),
 * board rollup without unassigned leak (AC-4.1), zero-board state.
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'pages', 'overview.js'), 'utf8');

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
    this._handlers = {};
    this._onclick = null;
  }
  setAttribute(k, v) { this.attributes[k] = String(v); }
  getAttribute(k) { return k in this.attributes ? this.attributes[k] : null; }
  removeAttribute(k) { delete this.attributes[k]; }
  appendChild(c) { c.parentNode = this; this.children.push(c); return c; }
  addEventListener(name, fn) { this._handlers[name] = fn; }
  set innerHTML(v) { this._text = String(v || ''); this.children = []; }
  get innerHTML() { return this._text; }
  querySelectorAll(sel) {
    if (sel !== '[data-window]') return [];
    return this.children.filter((c) => c.getAttribute && c.getAttribute('data-window'));
  }
  set textContent(v) { this._text = String(v === null || v === undefined ? '' : v); this.children = []; }
  get textContent() {
    let out = this._text;
    for (const c of this.children) out += (c && c.textContent !== undefined ? c.textContent : String(c));
    return out;
  }
  focus() {}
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
      else if (k === 'onclick') node._onclick = v;
      else node.setAttribute(k, v === true ? '' : v);
    });
  }
  (children || []).forEach((c) => {
    if (!c) return;
    node.appendChild(typeof c === 'string' ? { textContent: c } : c);
  });
  return node;
}

const IDS = [
  'plc-overview-loading', 'plc-overview-error', 'plc-overview-zero', 'plc-overview-empty',
  'plc-overview-main', 'plc-overview-stats', 'plc-overview-controls', 'plc-overview-filters',
  'plc-overview-filter-pills', 'plc-overview-filter-count', 'plc-overview-mode-row',
  'plc-mode-list', 'plc-mode-horizon', 'plc-overview-window-pills', 'plc-overview-person-head',
  'plc-overview-groups', 'plc-overview-horizon', 'plc-overview-people-section',
  'plc-overview-people', 'plc-overview-people-count', 'plc-overview-people-more',
  'plc-overview-boards-section', 'plc-overview-boards', 'plc-overview-boards-count',
  'plc-overview-archived', 'plc-overview-truncated', 'plc-overview-updated',
  'plc-lens-my', 'plc-lens-person', 'plc-lens-boards',
];

async function flush() {
  for (let i = 0; i < 6; i++) await new Promise((r) => setImmediate(r));
}

async function boot(fixture, search) {
  const byId = {};
  IDS.forEach((id) => { const e = new FakeEl('div'); e.id = id; byId[id] = e; });
  [7, 14, 30].forEach((w) => {
    const b = new FakeEl('button');
    b.setAttribute('data-window', String(w));
    byId['plc-overview-window-pills'].appendChild(b);
  });
  const calls = [];
  const documentStub = {
    getElementById: (id) => byId[id] || null,
    createElement: (tag) => new FakeEl(tag),
    createTextNode: (txt) => ({ textContent: String(txt) }),
  };
  const PLC = {
    t: (s, vars) => {
      let i = 0;
      return String(s).replace(/%s/g, () => String(Array.isArray(vars) ? vars[i++] : vars));
    },
    el: makeEl,
    api: (p) => { calls.push(p); return Promise.resolve(fixture); },
    appBase: () => 'https://example.test/index.php/apps/plancheck',
    badge: (variant, text) => makeEl('span', { class: 'plc-badge plc-badge--' + variant }, [makeEl('span', { text })]),
    fmtDate: (iso) => String(iso).slice(0, 10),
    fmtDateTime: (iso) => String(iso),
  };
  const sandbox = {
    window: null,
    document: documentStub,
    PLC,
    location: { search: search || '', hash: '', pathname: '/index.php/apps/plancheck/overview', href: 'https://example.test/index.php/apps/plancheck/overview' + (search || '') },
    history: { replaceState() {} },
    URL, URLSearchParams, console, setTimeout, clearTimeout, setImmediate,
  };
  sandbox.window = sandbox;
  sandbox.window.PLC = PLC;
  vm.createContext(sandbox);
  vm.runInContext(SRC, sandbox, { filename: 'overview.js' });
  await flush();
  return { byId, calls };
}

function card(over) {
  return Object.assign({
    id: 1, boardId: 2, boardTitle: 'Beta', columnId: 21, columnTitle: 'Doing',
    title: 'Card one', startAt: null, dueAt: '2026-12-10 00:00:00', estMinutes: 60,
    bookedMinutes: 30, checklist: { done: 2, total: 3 }, assignees: ['me'],
    signals: ['overdue'], links: [], linksOverflow: 0,
  }, over || {});
}

async function main() {
  // Scenario 1: my view groups, chips, filter pill
  let fixture = {
    view: 'my', boardCount: 2, generatedAt: '2026-12-11 08:30:00',
    totals: { active: 2, mine: 2, overdue: 1, dueSoon: 1, noDate: 0 },
    groups: [
      { key: 'overdue', count: 1, cards: [card({ signals: ['overdue', 'stale', 'almost_done', 'no_date'], links: [{ targetApp: 'projectcheck', targetType: 'project', targetId: '42', available: true }], linksOverflow: 1 })] },
      { key: 'due_today', count: 0, cards: [] },
      { key: 'due_soon', count: 1, cards: [card({ id: 2, title: 'Later card', dueAt: '2026-12-14 00:00:00', signals: ['due_soon'] })] },
      { key: 'later', count: 0, cards: [] },
      { key: 'no_date', count: 0, cards: [] },
    ],
    horizon: [], people: [], boards: [], totalMatching: 2, truncated: false,
  };
  let r = await boot(fixture, '?view=my');
  assert(r.calls[0].includes('view=my') && r.calls[0].includes('windowDays=14'), 'api called with view+window, got ' + r.calls[0]);
  let text = r.byId['plc-overview-groups'].textContent;
  assert(text.includes('Card one'), 'overdue card rendered');
  assert(text.includes('Later card'), 'due-soon card rendered');
  assert(text.includes('Overdue') && text.includes('Not updated recently'), 'signal chip labels rendered, got: ' + text.slice(0, 300));
  assert(text.includes('+1 more'), '4 signals -> +1 more chip');
  assert(text.includes('(No due date)'), '+N more chip lists remaining signals as sr text (AC-7.3), got: ' + text.slice(0, 300));
  assert(text.includes('ProjectCheck #42'), 'link chip rendered');
  assert(text.includes('2/3'), 'checklist progress rendered');
  assert(r.byId['plc-lens-my'].getAttribute('aria-current') === 'page', 'my lens aria-current');
  assert(r.byId['plc-overview-filter-count'].textContent.includes('2'), 'filter count shows 2 shown');
  let overduePill = r.byId['plc-overview-filter-pills'].children.find((b) => b.textContent === 'Overdue');
  assert(!!overduePill, 'overdue pill exists');
  if (overduePill) overduePill._onclick();
  text = r.byId['plc-overview-groups'].textContent;
  assert(text.includes('Card one') && !text.includes('Later card'), 'overdue filter hides due-soon card');
  assert(r.byId['plc-overview-filter-count'].textContent.includes('1'), 'filter count updates to 1');

  // Scenario 2: horizon mode + window switch refetch
  fixture = Object.assign({}, fixture, {
    horizon: [
      { key: 'overdue', date: null, count: 1, cards: [card({})] },
      { key: '2026-12-15', date: '2026-12-15', count: 1, cards: [card({ id: 3, title: 'Start only', startAt: '2026-12-15 00:00:00', dueAt: null })] },
    ],
  });
  r = await boot(fixture, '?view=my&mode=horizon&windowDays=7');
  let htext = r.byId['plc-overview-horizon'].textContent;
  assert(r.byId['plc-overview-groups'].hidden === true, 'horizon mode hides list');
  assert(r.byId['plc-overview-horizon'].hidden === false, 'horizon visible');
  assert(htext.includes('Overdue') && htext.includes('2026-12-15'), 'horizon day headings render, got: ' + htext.slice(0, 200));
  assert(htext.includes('Start only'), 'start-only card in horizon');
  assert(htext.includes('1 card') && !htext.includes('1 cards'), 'horizon singular count uses "1 card" (plural law), got: ' + htext.slice(0, 200));
  let win30 = r.byId['plc-overview-window-pills'].children.find((b) => b.getAttribute('data-window') === '30');
  assert(!!win30, 'window 30 pill exists');
  if (win30 && win30._handlers.click) win30._handlers.click();
  await flush();
  assert(r.calls[r.calls.length - 1].includes('windowDays=30'), 'window switch refetches, calls: ' + r.calls.join(' | '));

  // Scenario 3: people list with overload + more line
  r = await boot({
    view: 'person', boardCount: 1, generatedAt: '2026-12-11 08:30:00',
    totals: { active: 12, mine: 0, overdue: 3, dueSoon: 2, noDate: 1 },
    groups: [], horizon: [], boards: [], person: null,
    people: [{ uid: 'bob', displayName: 'Bob', active: 12, overdue: 3, dueSoon: 2, noDate: 1, overload: true }],
    peopleTotal: 51, totalMatching: 12, truncated: true,
  }, '?view=person');
  text = r.byId['plc-overview-people'].textContent;
  assert(text.includes('Bob'), 'person name rendered');
  assert(text.includes('Overload'), 'overload badge rendered');
  assert(r.byId['plc-overview-people-more'].textContent.includes('+50'), 'more-people line with count, got ' + r.byId['plc-overview-people-more'].textContent);
  assert(r.byId['plc-overview-people-section'].hidden === false, 'people section visible');

  // Scenario 4: boards rollup, viewer sees no unassigned
  r = await boot({
    view: 'boards', boardCount: 1, archivedBoardsHidden: 0, generatedAt: '2026-12-11 08:30:00',
    totals: { active: 3, mine: 1, overdue: 1, dueSoon: 1, noDate: 0 },
    groups: [], horizon: [], people: [], person: null,
    boards: [{ boardId: 1, title: 'Alpha', role: 'viewer', active: 3, mine: 1, overdue: 1, dueSoon: 1, wipBreaches: ['Doing'] }],
    totalMatching: 3, truncated: false,
  }, '?view=boards');
  text = r.byId['plc-overview-boards'].textContent;
  assert(text.includes('Alpha'), 'board title rendered');
  assert(text.includes('Doing'), 'WIP breach rendered');
  assert(!/unassigned/.test(text), 'viewer payload/DOM has no unassigned leak');

  // Scenario 5: zero boards state
  r = await boot({
    view: 'my', boardCount: 0, totals: { active: 0, mine: 0, overdue: 0, dueSoon: 0, noDate: 0 },
    groups: [], horizon: [], people: [], boards: [], totalMatching: 0, truncated: false,
  }, '?view=my');
  assert(r.byId['plc-overview-zero'].hidden === false, 'zero-board state visible');
  assert(r.byId['plc-overview-main'].hidden === true, 'main hidden for zero boards');

  // Scenario 6 (re-check): singular "+1 more person" + "1 archived board hidden"
  r = await boot({
    view: 'person', boardCount: 1, generatedAt: '2026-12-11 08:30:00',
    totals: { active: 2, mine: 0, overdue: 0, dueSoon: 0, noDate: 0 },
    groups: [], horizon: [], boards: [], person: null,
    people: [{ uid: 'bob', displayName: 'Bob', active: 2, overdue: 0, dueSoon: 0, noDate: 0, overload: false }],
    peopleTotal: 2, totalMatching: 2, truncated: true,
  }, '?view=person');
  assert(r.byId['plc-overview-people-more'].textContent.includes('+1 more person'), 'singular more-person line, got ' + r.byId['plc-overview-people-more'].textContent);

  r = await boot({
    view: 'boards', boardCount: 1, archivedBoardsHidden: 1, generatedAt: '2026-12-11 08:30:00',
    totals: { active: 1, mine: 0, overdue: 0, dueSoon: 0, noDate: 0 },
    groups: [], horizon: [], people: [], person: null,
    boards: [{ boardId: 1, title: 'Alpha', role: 'viewer', active: 1, mine: 0, overdue: 0, dueSoon: 0, wipBreaches: [] }],
    totalMatching: 1, truncated: false,
  }, '?view=boards');
  text = r.byId['plc-overview-archived'].textContent;
  assert(text.includes('1 archived board hidden'), 'singular archived line, got ' + text);

  if (failures) { process.stderr.write(failures + ' failure(s)\n'); process.exit(1); }
  console.log('overview.test.cjs: all assertions passed');
}

main().catch((e) => { process.stderr.write('ERROR ' + (e && e.stack || e) + '\n'); process.exit(1); });
