#!/usr/bin/env node
/**
 * Behavioural fixture tests for js/pages/board.js card dialog.
 * Run: node tests/js/board-card-dialog.test.cjs
 * Pins (kanban-boards D-LANE-2/3/4):
 *  - refreshCard re-fills the open dialog instead of stacking a new one
 *    (posting a comment must not leave a stale dialog underneath)
 *  - checkitem PATCH carries expectedRevision (CAS token)
 *  - edit dialog PATCH/PUT calls carry expectedRevision and thread the
 *    post-PATCH revision into the sub-resource PUTs; unchanged sets do
 *    not fire requests
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'pages', 'board.js'), 'utf8');

let failures = 0;
/* Tracked focus: the stub used to make focus() a no-op, which made every
   focus-return AC unobservable (mutation M10 survived). document.activeElement
   reads this. */
let focusedElement = null;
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
    this.id = '';
    this.value = '';
    this.checked = false;
    this.disabled = false;
    this.open = false;
    this._handlers = {};
    this.classList = {
      add: (c) => { const s = new Set(this.className.split(/\s+/).filter(Boolean)); s.add(c); this.className = [...s].join(' '); },
      remove: (c) => { this.className = this.className.split(/\s+/).filter((x) => x && x !== c).join(' '); },
      contains: (c) => this.className.split(/\s+/).includes(c),
    };
  }
  getBoundingClientRect() { return this._rect || { top: 0, left: 0, right: 0, bottom: 0, width: 0, height: 0 }; }
  contains(n) { if (!n) return false; let hit = false; walkAll(this, (x) => { if (x === n) hit = true; }); return hit; }
  closest(sel) {
    const parts = String(sel).split(',').map((s) => s.trim());
    let n = this;
    while (n && n.tagName) {
      for (const s of parts) {
        if (s.startsWith('.')) { if (String(n.className || '').split(/\s+/).includes(s.slice(1))) return n; }
        else if (s.startsWith('[')) {
          const m = s.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/);
          if (m && n.getAttribute && n.getAttribute(m[1]) !== null && (m[2] === undefined || n.getAttribute(m[1]) === m[2])) return n;
        } else if (n.tagName === s.toUpperCase()) return n;
      }
      n = n.parentNode;
    }
    return null;
  }
  remove() { if (this.parentNode && this.parentNode.children) { const i = this.parentNode.children.indexOf(this); if (i >= 0) this.parentNode.children.splice(i, 1); } this.parentNode = null; }
  setAttribute(k, v) { this.attributes[k] = String(v); }
  getAttribute(k) { return k in this.attributes ? this.attributes[k] : null; }
  removeAttribute(k) { delete this.attributes[k]; }
  appendChild(c) { if (c && c.tagName !== undefined) c.parentNode = this; this.children.push(c); if (this.tagName === 'SELECT' && c && c.tagName === 'OPTION' && c.getAttribute && c.getAttribute('selected') !== null) this.value = c.getAttribute('value'); return c; }
  addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); }
  removeEventListener() {}
  fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn(ev || { preventDefault() {}, stopPropagation() {}, target: this })); }
  scrollIntoView() {}
  focus() { focusedElement = this; }
  set innerHTML(v) { this.children = []; this._text = ''; }
  set textContent(v) { this._text = String(v === null || v === undefined ? '' : v); this.children = []; }
  get textContent() {
    let out = this._text;
    for (const c of this.children) out += (c && c.textContent !== undefined ? c.textContent : String(c));
    return out;
  }
  querySelector(sel) {
    let hit = null;
    const match = (n) => {
      if (sel.startsWith('.')) return (n.className || '').split(/\s+/).includes(sel.slice(1));
      if (sel.startsWith('#')) return n.id === sel.slice(1);
      return n.tagName === sel.toUpperCase();
    };
    (function walk(n) {
      if (hit || !n || !n.children) return;
      for (const c of n.children) {
        if (match(c)) { hit = c; return; }
        walk(c);
      }
    })(this);
    return hit;
  }
  querySelectorAll(sel) {
    const out = [];
    const match = (n) => {
      if (sel.startsWith('.')) return (n.className || '').split(/\s+/).includes(sel.slice(1));
      if (sel.startsWith('#')) return n.id === sel.slice(1);
      return n.tagName === sel.toUpperCase();
    };
    (function walk(n) {
      if (!n || !n.children) return;
      for (const c of n.children) {
        if (match(c)) out.push(c);
        walk(c);
      }
    })(this);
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
      else if (k.slice(0, 2) === 'on' && typeof v === 'function') { node.addEventListener('click', v); }
      else if (k === 'id') node.id = v;
      else if (k === 'checked') node.checked = !!v;
      else if (k === 'hidden') node.hidden = true;
      else node.setAttribute(k, v === true ? '' : v);
    });
  }
  (children || []).forEach((c) => {
    if (!c) return;
    node.appendChild(typeof c === 'string' ? { textContent: c } : c);
  });
  return node;
}

function walkAll(root, fn) {
  (function rec(n) {
    if (!n) return;
    fn(n);
    (n.children || []).forEach(rec);
  })(root);
}

const IDS = [
  'plc-board', 'plc-board-loading', 'plc-board-error', 'plc-board-filters',
  'plc-filter-count', 'plc-clear-filters', 'plc-live-region', 'plc-timeline-link',
  'plc-board-heading', 'plc-activity-panel', 'plc-activity', 'plc-activity-list',
  'plc-guest-panel', 'plc-guest-details', 'plc-guest-body',
  'plc-chain-panel', 'plc-chain-body',
  'plc-new-board-btn', 'plc-add-column-btn', 'plc-teacher', 'plc-teacher-dismiss',
  'plc-shortcuts-btn', 'plc-saved-views', 'plc-board-search', 'plc-board-search-clear', 'plc-board-sort',
];

const boardFixture = {
  board: { id: 5, title: 'B', role: 'owner' },
  columns: [{ id: 7, title: 'Col', cards: [
    { id: 42, columnId: 7, title: 'Card A', revision: 3, position: 1024, assignees: ['alice'], labelIds: [1], checklist: { done: 0, total: 1 }, dueAt: new Date(Date.now() + 86400000).toISOString().slice(0, 10) + ' 00:00:00', descriptionMd: 'hello **md**', attachmentCount: 2 },
    { id: 43, columnId: 7, title: 'Card B', revision: 1, position: 2048, assignees: [], labelIds: [], checklist: { done: 0, total: 0 } },
  ], wipCount: 2 }],
  shares: [],
};
let boardRole = 'owner';
const cardFixture = {
  card: {
    id: 42, boardId: 5, columnId: 7, title: 'Card A', revision: 3,
    descriptionMd: 'hello **md**', descriptionHtml: '<p>hello <strong>md</strong></p>',
    dueAt: new Date(Date.now() + 86400000).toISOString().slice(0, 10) + ' 00:00:00', startAt: null, estMinutes: 30, colorKey: null,
    attachmentCount: 2,
    bookedMinutes: 0, assignees: ['alice'], labelIds: [1],
    checkitems: [{ id: 9, title: 'Do thing', isDone: false, position: 1024 }],
    comments: [{ id: 1, authorUid: 'bob', body: 'hi' }, { id: 2, authorUid: 'alice', body: 'mine', bodyHtml: '<p>mine</p>' }],
    links: [], attachments: [], role: 'owner', bridgeAvailable: false, ticketAvailable: false,
  },
};

async function boot(apiCalls, dialogs, pickerState, opts) {
  opts = opts || {};
  focusedElement = null;
  const byId = {};
  IDS.forEach((id) => { const e = new FakeEl('div'); e.id = id; byId[id] = e; });
  const docHandlers = {};
  const documentStub = {
    getElementById: (id) => {
      if (byId[id]) return byId[id];
      let hit = null;
      walkAll(byId['plc-board'], (n) => { if (!hit && n.id === id) hit = n; });
      dialogs.forEach((d) => walkAll(d.api.body, (n) => { if (!hit && n.id === id) hit = n; }));
      return hit;
    },
    querySelector: (sel) => {
      if (sel === 'dialog.plc-dialog[open]') {
        const opened = dialogs.filter((d) => d.api.dialog.open)[0];
        return opened ? opened.api.dialog : null;
      }
      if (sel.startsWith('#')) {
        const id = sel.slice(1);
        let hit = null;
        if (byId[id]) return byId[id];
        walkAll(byId['plc-board'], (n) => { if (!hit && n.id === id) hit = n; });
        dialogs.forEach((d) => walkAll(d.api.body, (n) => { if (!hit && n.id === id) hit = n; }));
        return hit;
      }
      // supports ".class" and '.class[attr="value"]' against the board tree
      const m = sel.match(/^\.([\w-]+)(?:\[([\w-]+)="([^"]*)"\])?$/);
      if (!m) return null;
      let hit = null;
      walkAll(byId['plc-board'], (n) => {
        if (hit) return;
        const cls = String(n.className || '').split(/\s+/).includes(m[1]);
        const attr = m[2] ? (n.getAttribute && n.getAttribute(m[2]) === m[3]) : true;
        if (cls && attr) hit = n;
      });
      return hit;
    },
    querySelectorAll: (sel) => {
      const out = [];
      if (!sel.startsWith('.')) return out;
      const cls = sel.slice(1).split('[')[0];
      walkAll(byId['plc-board'], (n) => {
        if (n !== byId['plc-board'] && String(n.className || '').split(/\s+/).includes(cls)) out.push(n);
      });
      return out;
    },
    createElement: (tag) => new FakeEl(tag),
    createTextNode: (txt) => ({ textContent: String(txt) }),
    addEventListener(type, fn) { (docHandlers[type] = docHandlers[type] || []).push(fn); },
    get activeElement() { return focusedElement; },
    title: '',
  };
  const confirmCalls = [];
  const parsedDates = [];
  /* Date.parse spy: V8 accepts both "Y-m-d H:i:s" and the T form, so only a
     recorded argument can prove the space->T normalization (mutation M20). */
  class SpyDate extends Date {
    static parse(s) { parsedDates.push(String(s)); return super.parse(s); }
  }
  const api = (path, o) => {
    apiCalls.push({ path, opts: o });
    const m = (o && o.method) || 'GET';
    if (path.indexOf('/saved-views') === 0) {
      if (m === 'GET') return Promise.resolve({ views: opts.savedViews || [] });
      if (m === 'POST') return opts.savedViewCreate ? opts.savedViewCreate(o) : Promise.resolve({ view: { id: 2, name: o.json.name, boardId: 5, filter: o.json.filter } });
      if (m === 'PATCH') return Promise.resolve({ view: { id: 1, name: o.json.name } });
      if (m === 'DELETE') return Promise.resolve({ deleted: true });
    }
    if (path === '/boards/5/labels') return opts.labelsPromise ? opts.labelsPromise() : Promise.resolve({ labels: opts.labels || [{ id: 1, title: 'Bug', colorKey: 'red' }] });
    if (path === '/boards/5/cards' && m === 'POST') return Promise.resolve({ card: { id: 44, columnId: o.json.columnId, title: o.json.title, revision: 1 } });
    if (path === '/boards/5/activity?limit=50') return Promise.resolve({ activity: [] });
    if (path === '/boards/5/guest-tokens') return Promise.resolve({ licensed: false });
    if (path === '/boards/5' && m === 'GET') {
      const base = opts.board || boardFixture;
      return Promise.resolve(Object.assign({}, base, { board: Object.assign({}, base.board, { role: boardRole }) }));
    }
    if (/^\/boards\/5\/columns\/\d+$/.test(path) && m === 'PATCH') return opts.columnPatch ? opts.columnPatch(o) : Promise.resolve({ column: { id: 7 } });
    if (path === '/boards/5/columns/reorder' && m === 'POST') return Promise.resolve({ reordered: true });
    if (path === '/boards/5/columns/7' && m === 'DELETE') return Promise.resolve({ deleted: true });
    if (path === '/cards/42/activity' && m === 'GET') {
      if (typeof opts.activity === 'function') return opts.activity();
      if (opts.activityError) return Promise.reject(opts.activityError);
      return Promise.resolve({ activity: opts.activity || [] });
    }
    if (path === '/cards/42' && m === 'GET') return Promise.resolve({ card: Object.assign({}, opts.card || cardFixture.card, { role: boardRole }) });
    if (path === '/cards/42' && m === 'DELETE') return Promise.resolve({ archived: true });
    if (path === '/cards/42/move' && m === 'POST') return Promise.resolve({ card: Object.assign({}, cardFixture.card, { columnId: o.json.columnId }), wipExceeded: false, columnId: o.json.columnId });
    if (path === '/cards/42/watch' && m === 'POST') return Promise.resolve({ watching: true, watcherCount: 2 });
    if (path === '/cards/42/watch' && m === 'DELETE') return Promise.resolve({ watching: false, watcherCount: 1 });
    if (path === '/cards/42/restore' && m === 'POST') return Promise.resolve({ card: Object.assign({}, cardFixture.card, { role: boardRole }) });
    if (path === '/cards/42' && m === 'PATCH') {
      if (opts.cardPatch) return opts.cardPatch(o);
      const upd = Object.assign({}, cardFixture.card, o.json || {}, { revision: (o.json && o.json.expectedRevision ? o.json.expectedRevision : 3) + 1 });
      return Promise.resolve({ card: upd });
    }
    if (path === '/cards/42/assignees' && m === 'PUT') return Promise.resolve({ card: Object.assign({}, cardFixture.card, { revision: 4, assignees: o.json.assignees }) });
    if (path === '/cards/42/labels' && m === 'PUT') return Promise.resolve({ card: Object.assign({}, cardFixture.card, { revision: 4, labelIds: o.json.labelIds }) });
    if (path.indexOf('/cards/42/checkitems/') === 0) return Promise.resolve({ checkitem: { id: 9, isDone: true } });
    if (path === '/cards/42/comments' && m === 'POST') return Promise.resolve({ comment: { id: 1 } });
    if (path === '/cards/42/comments/2' && m === 'PATCH') return Promise.resolve({ comment: { id: 2 } });
    return Promise.resolve({});
  };
  const PLC = {
    boot: opts.boot || {},
    n: (sg, pl, count) => (count === 1 ? sg : pl),
    prefs: { shortcutsEnabled: opts.shortcutsEnabled !== false },
    t: (s, vars) => {
      let i = 0;
      return String(s).replace(/%s/g, () => String(Array.isArray(vars) ? vars[i++] : vars));
    },
    el: makeEl,
    esc: (v) => String(v === null || v === undefined ? '' : v),
    api,
    appBase: () => 'https://example.test/index.php/apps/plancheck',
    handleError(e) { throw e; },
    debounce: (fn) => fn,
    fmtDateTime: (s) => String(s || ''),
    todayYmd: () => '2026-12-21',
    markFieldError(input, msg) {
      input.setAttribute('aria-invalid', 'true');
      const err = new FakeEl('p');
      err.className = 'plc-field-error';
      err.textContent = msg;
      err.id = 'plc-field-error-' + (input.name || input.id);
      if (input.parentNode) input.parentNode.appendChild(err);
      input.setAttribute('aria-describedby', err.id);
    },
    clearFieldError(input) { input.removeAttribute('aria-invalid'); input.removeAttribute('aria-describedby'); },
    initPicker: (cfg) => {
      pickerState.cfg = cfg;
      return { getSelected: () => pickerState.selected.slice(), setSelected() {}, clear() {} };
    },
    openDialog: (cfg) => {
      const dlg = new FakeEl('dialog');
      dlg.open = true;
      const titleEl = new FakeEl('h2');
      titleEl.className = 'plc-dialog__title';
      titleEl.textContent = cfg.title || '';
      dlg.appendChild(titleEl);
      const body = new FakeEl('div');
      if (cfg.body) body.appendChild(cfg.body);
      const api2 = { dialog: dlg, body, close: () => { dlg.open = false; dlg.fire('close'); } };
      dlg._api = api2;
      dialogs.push({ cfg, api: api2 });
      if (cfg.onOpen) cfg.onOpen(api2);
      return api2;
    },
    confirmDialog: (text) => { confirmCalls.push(String(text)); return Promise.resolve(true); },
    inputDialog: () => Promise.resolve(null),
    toast() {},
    busyGuard: () => ({ tryStart: () => true, end() {} }),
  };
  const loc = { pathname: '/index.php/apps/plancheck/boards/5', search: opts.search || '', hash: opts.hash || '', href: '' };
  const historyCalls = opts.historyCalls || [];
  const sandbox = {
    window: null,
    document: documentStub,
    PLC,
    OC: { getCurrentUser: () => (opts.uid === null ? null : { uid: opts.uid || 'alice' }) },
    location: loc,
    history: { replaceState(state, title, url) { if (opts.historyThrows) throw new Error('replaceState denied'); historyCalls.push(url); if (url) { const u = new URL(url, 'http://localhost'); loc.search = u.search; loc.hash = u.hash; } loc.href = url; }, length: 7 },
    URL, URLSearchParams, AbortController, console, FormData, Date: SpyDate,
    setTimeout, clearTimeout, setImmediate,
    innerWidth: 1280,
    matchMedia: (q) => ({ matches: false, media: q, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} }),
    addEventListener() {},
    removeEventListener() {},
  };
  sandbox.window = sandbox;
  sandbox.window.innerWidth = 1280;
  sandbox.window.PLC = PLC;
  vm.createContext(sandbox);
  vm.runInContext(SRC, sandbox, { filename: 'board.js' });
  for (let i = 0; i < 12; i++) await new Promise((r) => setImmediate(r));
  return { byId, historyCalls, location: loc, sandbox, apiCalls, dialogs, docHandlers, confirmCalls, parsedDates };
}

const flush = async () => { for (let i = 0; i < 8; i++) await new Promise((r) => setImmediate(r)); };

function findByAttr(root, attr, val) {
  let hit = null;
  walkAll(root, (n) => { if (!hit && n.getAttribute && n.getAttribute(attr) === val) hit = n; });
  return hit;
}
function findByText(root, text) {
  let hit = null;
  walkAll(root, (n) => {
    if (hit || !n.tagName) return;
    if ((n.tagName === 'BUTTON' || n.tagName === 'A') && n.textContent === text) hit = n;
  });
  return hit;
}

async function main() {
  const apiCalls = [];
  const dialogs = [];
  const pickerState = { selected: [{ id: 'alice', label: 'alice' }], cfg: null };
  const byId = (await boot(apiCalls, dialogs, pickerState)).byId;

  // board rendered with our card
  const cardNode = findByAttr(byId['plc-board'], 'data-card-id', '42');
  assert(cardNode !== null, 'card rendered on board');

  // --- Card face: at-a-glance badges (Trello/Deck table stakes)
  assert(findByAttr(byId['plc-board'], 'data-badge', 'attachments') !== null, 'attachment count badge rendered');
  assert(findByAttr(byId['plc-board'], 'data-badge', 'description') !== null, 'description indicator rendered');
  let dueText = null;
  walkAll(byId['plc-board'], (n) => { if (!dueText && n.textContent === 'Due tomorrow') dueText = n; });
  assert(dueText !== null, 'due badge uses human urgency text (Due tomorrow)');

  // --- Inline quick-add (Trello pattern): Enter adds, composer stays open
  const addBtn = findByText(byId['plc-board'], 'Add card');
  assert(addBtn !== null, 'Add card trigger rendered');
  addBtn.fire('click');
  const qi = byId['plc-board'].querySelector('#plc-quick-add-input');
  assert(qi !== null, 'inline composer input rendered (no modal)');
  assert(dialogs.length === 0, 'inline composer opens no dialog, got ' + dialogs.length);
  const composerAdd = findByText(byId['plc-board'], 'Add card');
  assert(composerAdd !== null && composerAdd.disabled === true, 'composer Add starts disabled');
  qi.value = 'New thing';
  qi.fire('input');
  assert(composerAdd.disabled === false, 'composer Add enables with text');
  const callsBeforeQa = apiCalls.length;
  qi.fire('keydown', { key: 'Enter', preventDefault() {}, stopPropagation() {} });
  await flush();
  const qaCall = apiCalls.slice(callsBeforeQa).filter((c) => c.path === '/boards/5/cards' && c.opts && c.opts.method === 'POST')[0];
  assert(qaCall !== undefined && qaCall.opts.json.title === 'New thing' && qaCall.opts.json.columnId === 7, 'quick-add POSTs the card, got ' + JSON.stringify(qaCall && qaCall.opts.json));
  const qi2 = byId['plc-board'].querySelector('#plc-quick-add-input');
  assert(qi2 !== null && qi2.value === '', 'composer stays open and clears for the next card');

  // --- Due filter (Trello/Vikunja lesson): "what is late?" must be one click
  const dueNone = findByText(byId['plc-board-filters'], 'No due date');
  assert(dueNone !== null, 'due filter pill rendered');
  if (dueNone) {
    dueNone.fire('click');
    await flush();
    assert(findByAttr(byId['plc-board'], 'data-card-id', '42') === null, 'due filter hides non-matching cards');
    assert(findByAttr(byId['plc-board'], 'data-card-id', '43') !== null, 'due filter keeps matching cards');
    findByText(byId['plc-board-filters'], 'No due date').fire('click');
    await flush();
    assert(findByAttr(byId['plc-board'], 'data-card-id', '42') !== null, 'clearing the due filter restores cards');
  }

  // open the card → exactly one dialog
  cardNode.fire('click');
  await flush();
  assert(dialogs.length === 1, 'one card dialog opened, got ' + dialogs.length);
  const cardApi = dialogs[0].api;
  assert(cardApi.body.children.length > 0, 'card dialog body filled');

  // Edit card button present for owner
  const editBtn = findByText(cardApi.body, 'Edit card');
  assert(editBtn !== null, 'Edit card button rendered for editor role');

  // --- Card detail layout: label-wrapped checkbox (alignment + a11y
  // name), checklist progress, honest meta (no bare "0 Minutes").
  const checkbox0 = (function find() { let hit = null; walkAll(cardApi.body, (n) => { if (!hit && n.tagName === 'INPUT' && n.getAttribute('type') === 'checkbox') hit = n; }); return hit; })();
  assert(checkbox0 !== null, 'checkitem checkbox rendered');
  assert(checkbox0.parentNode && checkbox0.parentNode.tagName === 'LABEL', 'checkitem checkbox is wrapped in a <label> (inline alignment + accessible name)');
  assert(checkbox0.parentNode && checkbox0.parentNode.textContent.indexOf('Do thing') >= 0, 'checkitem label text carries the item title');
  const progress = findByAttr(cardApi.body, 'role', 'progressbar');
  assert(progress !== null && progress.getAttribute('aria-valuenow') === '0' && progress.getAttribute('aria-valuemax') === '1', 'checklist progressbar announces 0 of 1');
  let bareMinutes = false; let bookedLabel = false; let doneCount = false;
  walkAll(cardApi.body, (n) => {
    if (n.textContent === '0 Minutes') bareMinutes = true;
    if (n.textContent === 'Booked') bookedLabel = true;
    if (n.textContent === '0 of 1 done') doneCount = true;
  });
  assert(!bareMinutes, 'no bare "0 Minutes" meta line when nothing is booked');
  assert(!bookedLabel, 'no Booked meta row at 0 booked minutes');
  assert(doneCount, 'checklist count "0 of 1 done" rendered');

  // --- D-LANE-4: checkitem PATCH carries expectedRevision=3
  const apiBefore = apiCalls.length;
  const checkbox = checkbox0;
  checkbox.checked = true;
  checkbox.fire('change');
  await flush();
  const chkCall = apiCalls.slice(apiBefore).filter((c) => c.path === '/cards/42/checkitems/9' && c.opts && c.opts.method === 'PATCH')[0];
  assert(chkCall !== undefined, 'checkitem PATCH fired');
  assert(chkCall && chkCall.opts.json.expectedRevision === 3, 'checkitem PATCH carries expectedRevision=3, got ' + JSON.stringify(chkCall && chkCall.opts.json));

  // --- D-LANE-3: that PATCH triggered a refresh, but no new dialog
  assert(dialogs.length === 1, 'still one dialog after checkitem refresh (no stacking), got ' + dialogs.length);

  // --- Inline checklist add: input + button, no stacked prompt dialog
  const newItemInput = findByAttr(cardApi.body, 'aria-label', 'Checklist item');
  assert(newItemInput !== null, 'inline checklist-item input rendered');
  const addItemBtn = findByText(cardApi.body, 'Add checklist item');
  assert(addItemBtn !== null && addItemBtn.disabled === true, 'Add checklist item starts disabled');
  newItemInput.value = 'Second thing';
  newItemInput.fire('input');
  assert(addItemBtn.disabled === false, 'Add checklist item enables once text is typed');
  const addCallsBefore = apiCalls.length;
  addItemBtn.fire('click');
  await flush();
  const addCall = apiCalls.slice(addCallsBefore).filter((c) => c.path === '/cards/42/checkitems' && c.opts && c.opts.method === 'POST')[0];
  assert(addCall !== undefined && addCall.opts.json.title === 'Second thing', 'inline add POSTs the checkitem title, got ' + JSON.stringify(addCall && addCall.opts.json));
  assert(dialogs.length === 1, 'inline add opens no extra dialog, got ' + dialogs.length);

  // --- Link button stays disabled until a target ID is typed
  const linkBtn = findByText(cardApi.body, 'Link');
  assert(linkBtn !== null && linkBtn.disabled === true, 'Link button starts disabled (no target ID)');
  const linkIdInput = (function find() { let hit = null; walkAll(cardApi.body, (n) => { if (!hit && n.tagName === 'INPUT' && n.id === 'plc-card-link-id-42') hit = n; }); return hit; })();
  assert(linkIdInput !== null, 'link target-ID input rendered with visible label');
  linkIdInput.value = '7';
  linkIdInput.fire('input');
  assert(linkBtn.disabled === false, 'Link button enables once a target ID is typed');

  // --- D-LANE-3: comment post refreshes in place, no stacking
  const commentBtn = findByText(cardApi.body, 'Comment');
  assert(commentBtn !== null, 'comment button present');
  assert(commentBtn.disabled === true, 'Comment button starts disabled (empty textarea)');
  const commentTa = (function find() { let hit = null; walkAll(cardApi.body, (n) => { if (!hit && n.tagName === 'TEXTAREA') hit = n; }); return hit; })();
  commentTa.value = 'hello there';
  commentTa.fire('input');
  assert(commentBtn.disabled === false, 'Comment button enables once text is typed');
  commentBtn.fire('click');
  await flush();
  assert(dialogs.length === 1, 'comment refresh reuses dialog (no stacking), got ' + dialogs.length);

  // --- Jira-style comment depth: own comment edits inline, PATCH carries body
  const editCommentBtn = findByText(cardApi.body, 'Edit');
  assert(editCommentBtn !== null, 'Edit action rendered on own comment');
  editCommentBtn.fire('click');
  const editTa = findByAttr(cardApi.body, 'aria-label', 'Edit comment');
  assert(editTa !== null, 'inline comment editor rendered');
  const editSave = findByText(cardApi.body, 'Save');
  assert(editSave !== null, 'inline comment Save rendered');
  editTa.value = 'edited body';
  const callsBeforeEdit = apiCalls.length;
  editSave.fire('click');
  await flush();
  const editCall = apiCalls.slice(callsBeforeEdit).filter((c) => c.path === '/cards/42/comments/2' && c.opts && c.opts.method === 'PATCH')[0];
  assert(editCall !== undefined && editCall.opts.json.body === 'edited body', 'comment PATCH carries the new body, got ' + JSON.stringify(editCall && editCall.opts.json));

  // --- D-LANE-2: edit dialog opens on top, PATCH carries CAS token
  const editBtn2 = findByText(cardApi.body, 'Edit card');
  editBtn2.fire('click');
  await flush();
  assert(dialogs.length === 2, 'edit dialog stacked on detail dialog, got ' + dialogs.length);
  const editCfg = dialogs[1].cfg;

  // unchanged submit → no PATCH/PUT at all
  const callsBefore = apiCalls.length;
  const fd = new FormData();
  fd.set('title', 'Card A');
  await editCfg.onSubmit(fd, dialogs[1].api);
  const muts = apiCalls.slice(callsBefore).filter((c) => c.opts && c.opts.method && c.opts.method !== 'GET');
  assert(muts.length === 0, 'unchanged edit fires zero mutations, got ' + JSON.stringify(muts.map((m) => m.path)));

  // changed title → PATCH with expectedRevision
  const fd2 = new FormData();
  fd2.set('title', 'Renamed');
  const callsBefore2 = apiCalls.length;
  await editCfg.onSubmit(fd2, dialogs[1].api);
  const patch = apiCalls.slice(callsBefore2).filter((c) => c.path === '/cards/42' && c.opts && c.opts.method === 'PATCH')[0];
  assert(patch !== undefined, 'title PATCH fired');
  assert(patch && patch.opts.json.title === 'Renamed' && patch.opts.json.expectedRevision === 3, 'PATCH body has title + expectedRevision=3, got ' + JSON.stringify(patch && patch.opts.json));

  // changed assignees only → PUT assignees with expectedRevision
  pickerState.selected = [{ id: 'alice', label: 'alice' }, { id: 'bob', label: 'bob' }];
  const fd3 = new FormData();
  fd3.set('title', 'Card A');
  const callsBefore3 = apiCalls.length;
  await editCfg.onSubmit(fd3, dialogs[1].api);
  const put = apiCalls.slice(callsBefore3).filter((c) => c.path === '/cards/42/assignees' && c.opts && c.opts.method === 'PUT')[0];
  assert(put !== undefined, 'assignees PUT fired when selection changed');
  assert(put && put.opts.json.expectedRevision === 3, 'assignees PUT carries expectedRevision=3, got ' + JSON.stringify(put && put.opts.json));
  assert(put && JSON.stringify(put.opts.json.assignees) === JSON.stringify(['alice', 'bob']), 'assignees PUT sends full set');

  // --- Self-assign toggle: one click, same CAS-protected assignee endpoint
  const assignBtn = findByText(cardApi.body, 'Assign to me');
  assert(assignBtn !== null, 'Assign-to-me toggle rendered for a member');
  assert(assignBtn && assignBtn.getAttribute('aria-pressed') === 'true', 'toggle reflects that alice is already assigned');
  const callsBeforeAssign = apiCalls.length;
  if (assignBtn) assignBtn.fire('click');
  await flush();
  const selfAssign = apiCalls.slice(callsBeforeAssign).filter((c) => c.path === '/cards/42/assignees' && c.opts && c.opts.method === 'PUT')[0];
  assert(selfAssign !== undefined, 'self-assign PUT fired');
  assert(selfAssign && JSON.stringify(selfAssign.opts.json.assignees) === '[]' && selfAssign.opts.json.expectedRevision === 3, 'self-assign sends the full set + CAS token, got ' + JSON.stringify(selfAssign && selfAssign.opts.json));

  // close the detail dialog → next openCard opens a fresh one
  cardApi.close();
  cardNode.fire('click');
  await flush();
  assert(dialogs.length === 3, 'after close, next open creates a new dialog, got ' + dialogs.length);

  // --- Move dialog: a bare confirm must not silently reorder the card.
  // Card A is first in its column, so "At start" (before Card B) is its
  // current place and must be preselected. The card face no longer carries
  // action buttons (FM-CB-01): Move is reached from the detail dialog.
  const detailApiForMove = dialogs[2].api;
  const moveCardBtn = findByText(detailApiForMove.body, 'Move card');
  assert(moveCardBtn !== null, 'Move card rendered in the detail dialog');
  moveCardBtn.fire('click');
  await flush();
  const moveCfg = dialogs[dialogs.length - 1].cfg;
  const posSel = (function find(root) { let hit = null; walkAll(root, (n) => { if (!hit && n.id === 'plc-move-position') hit = n; }); return hit; })(moveCfg.body);
  assert(posSel !== null, 'move dialog renders the position select');
  assert(posSel && posSel.value === 'before:43', 'move dialog preselects the card\'s current place (At start), got ' + JSON.stringify(posSel && posSel.value));
  dialogs[dialogs.length - 1].api.close();

  // --- Drop above the first card must insert BEFORE it, not append.
  const colNode = findByAttr(byId['plc-board'], 'data-column-id', '7');
  assert(colNode !== null, 'column node rendered');
  const cardNodes = [];
  walkAll(colNode, (n) => { if (n.getAttribute && n.getAttribute('data-card-id') && n.tagName === 'ARTICLE') cardNodes.push(n); });
  assert(cardNodes.length === 2, 'two card nodes in the column, got ' + cardNodes.length);
  if (cardNodes.length === 2) {
    cardNodes[0]._rect = { top: 100, height: 50, left: 0, right: 100, bottom: 150 };
    cardNodes[1]._rect = { top: 200, height: 50, left: 0, right: 100, bottom: 250 };
    const callsBeforeDrop = apiCalls.length;
    colNode.fire('drop', {
      preventDefault() {},
      clientY: 110,
      dataTransfer: { getData: () => '43' },
    });
    await flush();
    const dropCall = apiCalls.slice(callsBeforeDrop).filter((c) => c.path === '/cards/43/move')[0];
    assert(dropCall !== undefined, 'drop fired a move for the dragged card');
    assert(dropCall && dropCall.opts.json.beforeCardId === 42, 'drop at top sends beforeCardId=42, got ' + JSON.stringify(dropCall && dropCall.opts.json));
    assert(dropCall && dropCall.opts.json.afterCardId === null, 'drop at top sends no afterCardId');
    assert(dropCall && dropCall.opts.json.expectedRevision === 1, 'drop move carries the card revision (CAS), got ' + JSON.stringify(dropCall && dropCall.opts.json));
    const movedNode = findByAttr(byId['plc-board'], 'data-card-id', '43');
    assert(movedNode !== null && movedNode.classList.contains('plc-kanban-card--moved'), 'FM-CB-05: moved card carries the confirmation class after the re-render, got ' + JSON.stringify(movedNode && movedNode.className));
  }

  // --- Archive is reversible in place (no dead end).
  const cardApi3 = dialogs[2].api;
  const archiveBtn = findByText(cardApi3.body, 'Archive card');
  assert(archiveBtn !== null, 'Archive card action rendered for editor');
  archiveBtn.fire('click');
  await flush();
  const archiveCall = apiCalls.filter((c) => c.path === '/cards/42' && c.opts && c.opts.method === 'DELETE')[0];
  assert(archiveCall !== undefined, 'archive DELETE fired');
  const restoreBtn = findByText(cardApi3.body, 'Restore card');
  assert(restoreBtn !== null, 'archived card dialog offers Restore');
  const callsBeforeRestore = apiCalls.length;
  if (restoreBtn) restoreBtn.fire('click');
  await flush();
  const restoreCall = apiCalls.slice(callsBeforeRestore).filter((c) => c.path === '/cards/42/restore' && c.opts && c.opts.method === 'POST')[0];
  assert(restoreCall !== undefined, 'restore POST fired from the archived state');

  // --- Role-gated chrome: a viewer gets no Add column and no edit chrome.
  boardRole = 'viewer';
  const viewerDialogs = [];
  const viewerById = (await boot([], viewerDialogs, { selected: [], cfg: null })).byId;
  assert(viewerById['plc-add-column-btn'].hidden === true, 'viewer does not see Add column (server requires manager)');
  const viewerCard = findByAttr(viewerById['plc-board'], 'data-card-id', '42');
  viewerCard.fire('click');
  await flush();
  const viewerBody = viewerDialogs[0].api.body;
  assert(findByText(viewerBody, 'Edit card') === null, 'viewer card dialog hides Edit card');
  assert(findByText(viewerBody, 'Move card') === null, 'viewer card dialog hides Move card');
  assert(findClass(viewerBody, 'plc-card-detail__toolbar') === null, 'viewer card dialog has no action toolbar');

  await speedSuite();
  await collaborationSuite();
  await signalsSuite();
  await savedViewsSuite();
  await planningViewsSuite();
  await calmBoardSuite();

  if (failures === 0) process.stdout.write('board-card-dialog.test.cjs: ALL PASS\n');
  process.exit(failures ? 1 : 0);
}

/* ================= S3 Speed (FM-SP-01..05) =================
   Behavioural pins for the shortcut engine, sheet, card keys and palette. */
async function speedSuite() {
  boardRole = 'owner';
  const speedBoard = () => ({
    board: { id: 5, title: 'B', role: 'owner' },
    columns: [
      { id: 7, title: 'Col', wipCount: 2, wipLimit: null, isDone: false, position: 1024, cards: [
        { id: 42, columnId: 7, title: 'Card A', revision: 3, position: 1024, assignees: ['alice'], assigneeNames: { alice: 'Alice' }, labelIds: [], checklist: { done: 0, total: 0 }, updatedAt: localStamp(3600000) },
        { id: 43, columnId: 7, title: 'Card B', revision: 1, position: 2048, assignees: ['bob'], labelIds: [], checklist: { done: 0, total: 0 }, updatedAt: localStamp(25 * 3600000) },
      ] },
      { id: 8, title: 'Other', wipCount: 0, wipLimit: null, isDone: false, position: 2048, cards: [] },
    ],
    shares: [{ id: 1, ptype: 'user', participantId: 'alice', role: 'editor' }],
  });
  const press = (ctx, key, extra) => {
    const ev = Object.assign({
      key,
      target: ctx.sandbox.document.activeElement || new FakeEl('div'),
      defaultPrevented: false,
      preventDefault() { this.defaultPrevented = true; },
      stopPropagation() {},
    }, extra || {});
    (ctx.docHandlers.keydown || []).forEach((fn) => fn(ev));
    return ev;
  };
  const openBoard = (opts) => boot([], [], { selected: [], cfg: null }, Object.assign({ board: speedBoard() }, opts || {}));

  // FM-SP-01/03: j/k walk visible cards in DOM order, no wrap.
  {
    const ctx = await openBoard();
    const cards = ctx.sandbox.document.querySelectorAll('.plc-kanban-card');
    assert(cards.length === 2, 'S3: two cards visible, got ' + cards.length);
    press(ctx, 'j');
    assert(ctx.sandbox.document.activeElement === cards[0], 'S3: j focuses the first card');
    press(ctx, 'j');
    assert(ctx.sandbox.document.activeElement === cards[1], 'S3: j moves to the next card');
    press(ctx, 'j');
    assert(ctx.sandbox.document.activeElement === cards[1], 'S3: j stops at the last card (no wrap)');
    press(ctx, 'k');
    assert(ctx.sandbox.document.activeElement === cards[0], 'S3: k moves back');
    press(ctx, 'k');
    assert(ctx.sandbox.document.activeElement === cards[0], 'S3: k stops at the first card (no wrap)');

    // FM-SP-03 AC-2: o opens the focused card.
    press(ctx, 'o');
    await flush();
    assert(ctx.dialogs.length === 1 && ctx.dialogs[0].cfg.title === 'Card A', 'S3: o opens the focused card, got ' + (ctx.dialogs[0] && ctx.dialogs[0].cfg.title));

    // FM-SP-01 guard: while a kernel dialog is open, board keys do not run.
    const activeInDialog = ctx.sandbox.document.activeElement;
    press(ctx, 'j');
    assert(ctx.sandbox.document.activeElement === activeInDialog, 'S3: keys do not move focus behind an open dialog');
  }

  // FM-SP-03 AC-3: i toggles the current user through the assignee API with CAS.
  {
    const ctx = await openBoard();
    press(ctx, 'j');
    press(ctx, 'i');
    await flush();
    const put = ctx.apiCalls.filter((c) => c.path === '/cards/42/assignees' && c.opts && c.opts.method === 'PUT')[0];
    assert(put !== undefined, 'S3: i sends the assignee PUT');
    assert(put && JSON.stringify(put.opts.json.assignees) === '[]' && put.opts.json.expectedRevision === 3, 'S3: i sends the full set + revision, got ' + JSON.stringify(put && put.opts.json));
    assert(ctx.byId['plc-live-region'].textContent === 'Unassigned from you', 'S3: i announces the change, got ' + JSON.stringify(ctx.byId['plc-live-region'].textContent));
  }

  // FM-SP-03 AC-4: m opens the card and lands in its comment box.
  {
    const ctx = await openBoard();
    press(ctx, 'j');
    press(ctx, 'm');
    await flush();
    const ta = findById(ctx.dialogs[0].api.body, 'plc-card-comment-42');
    assert(ta !== null, 'S3: m opens the card detail with a comment box');
    assert(ctx.sandbox.document.activeElement === ta, 'S3: m focuses the comment box');
  }

  // FM-SP-03 AC-5: n opens the inline composer in the focused card's column.
  {
    const ctx = await openBoard();
    press(ctx, 'j');
    press(ctx, 'n');
    const qi = findById(ctx.byId['plc-board'], 'plc-quick-add-input');
    assert(qi !== null, 'S3: n opens the inline composer');
    assert(ctx.sandbox.document.activeElement === qi, 'S3: n focuses the composer input');
  }

  // FM-SP-02: the sheet is generated from KEYMAP and the button always works.
  {
    const ctx = await openBoard({ shortcutsEnabled: false });
    const ev = press(ctx, 'j');
    assert(ctx.sandbox.document.activeElement === null, 'S3: disabled setting suppresses single-key shortcuts');
    assert(ev.defaultPrevented === false, 'S3: a suppressed shortcut does not preventDefault');
    ctx.byId['plc-shortcuts-btn'].fire('click');
    assert(ctx.dialogs.length === 1 && ctx.dialogs[0].cfg.title === 'Keyboard shortcuts', 'S3: the toolbar button opens the sheet even when disabled');
    let kbds = 0;
    walkAll(ctx.dialogs[0].api.body, (n) => { if (n.tagName === 'KBD') kbds += 1; });
    assert(kbds === 8, 'S3: sheet lists every KEYMAP entry, got ' + kbds);
  }

  // FM-SP-01 guards: editable target, IME, modifier.
  {
    const ctx = await openBoard();
    const input = new FakeEl('input');
    press(ctx, 'n', { target: input });
    assert(findById(ctx.byId['plc-board'], 'plc-quick-add-input') === null, 'S3: n in an input types instead of opening the composer');
    press(ctx, 'j', { isComposing: true });
    assert(ctx.sandbox.document.activeElement === null, 'S3: IME composition suppresses shortcuts');
    press(ctx, 'j', { ctrlKey: true });
    assert(ctx.sandbox.document.activeElement === null, 'S3: a modifier suppresses single-key shortcuts');
  }

  // FM-SP-04: Ctrl/Cmd+K palette - filter, active option, Enter runs, cache.
  {
    const ctx = await openBoard();
    press(ctx, 'k', { ctrlKey: true, target: new FakeEl('div') });
    assert(ctx.dialogs.length === 1 && ctx.dialogs[0].cfg.title === 'Command palette', 'S3: Ctrl+K opens the palette');
    const palette = ctx.dialogs[0].api.body;
    const input = findById(palette, 'plc-palette-input');
    assert(input !== null && input.getAttribute('role') === 'combobox' && input.getAttribute('aria-controls') === 'plc-palette-list', 'S3: palette input has combobox semantics');
    input.value = 'tim';
    input.fire('input');
    const opts = [];
    walkAll(palette, (n) => { if (n.getAttribute && n.getAttribute('role') === 'option') opts.push(n); });
    assert(opts.length === 1 && opts[0].textContent === 'Go to timeline', 'S3: case-insensitive substring filter, got ' + JSON.stringify(opts.map((o) => o.textContent)));
    assert(input.getAttribute('aria-activedescendant') === 'plc-palette-opt-0', 'S3: aria-activedescendant tracks the active option');
    input.fire('keydown', { key: 'Enter', preventDefault() {} });
    assert(ctx.dialogs[0].api.dialog.open === false, 'S3: running a command closes the palette');
    assert(/\/boards\/5\/timeline$/.test(ctx.location.href), 'S3: Go to timeline navigates, got ' + JSON.stringify(ctx.location.href));
    const boardsFetches = ctx.apiCalls.filter((c) => c.path === '/boards').length;
    press(ctx, 'k', { ctrlKey: true, target: new FakeEl('div') });
    const boardsFetches2 = ctx.apiCalls.filter((c) => c.path === '/boards').length;
    assert(boardsFetches === 1 && boardsFetches2 === 1, 'S3: the board list is fetched once and cached, got ' + boardsFetches + '/' + boardsFetches2);
    const input2 = findById(ctx.dialogs[1].api.body, 'plc-palette-input');
    input2.value = 'zzz';
    input2.fire('input');
    let empty = null;
    walkAll(ctx.dialogs[1].api.body, (n) => { if (!empty && n.textContent === 'No matching commands.') empty = n; });
    assert(empty !== null, 'S3: empty command state is visible');
  }
}

/* ================= S4 Collaboration (FM-CO-01/03/04) ================= */
async function collaborationSuite() {
  boardRole = 'owner';
  const collabBoard = () => ({
    board: { id: 5, title: 'B', role: 'owner' },
    columns: [{ id: 7, title: 'Col', wipCount: 1, wipLimit: null, isDone: false, position: 1024, cards: [
      { id: 42, columnId: 7, title: 'Card A', revision: 3, position: 1024, assignees: ['alice'], labelIds: [], checklist: { done: 0, total: 0 }, commentCount: 2, updatedAt: localStamp(3600000) },
    ] }],
    shares: [{ id: 1, ptype: 'user', participantId: 'alice', role: 'editor' }],
  });

  // FM-CO-04: one grouped count rendered as a text badge with an sr label.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: collabBoard() });
    const badge = findByAttr(ctx.byId['plc-board'], 'data-badge', 'comments');
    assert(badge !== null, 'S4: comment badge rendered');
    assert(badge && badge.textContent.indexOf('2') >= 0 && badge.textContent.indexOf('Comments') >= 0, 'S4: comment badge carries the count and the sr label, got ' + JSON.stringify(badge && badge.textContent));
  }

  // FM-CO-01: watch toggle posts and deletes, reflecting server state.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: collabBoard() });
    findByAttr(ctx.byId['plc-board'], 'data-card-id', '42').fire('click');
    await flush();
    const btn = findByText(ctx.dialogs[0].api.body, 'Watch');
    assert(btn !== null && btn.getAttribute('aria-pressed') === 'false', 'S4: unwatched card renders Watch with aria-pressed=false');
    btn.fire('click');
    await flush();
    assert(ctx.apiCalls.some((c) => c.path === '/cards/42/watch' && c.opts && c.opts.method === 'POST'), 'S4: Watch sends POST');
    const ctx2 = await boot([], [], { selected: [], cfg: null }, { board: collabBoard(), card: Object.assign({}, cardFixture.card, { watching: true, watcherCount: 2 }) });
    findByAttr(ctx2.byId['plc-board'], 'data-card-id', '42').fire('click');
    await flush();
    const btn2 = findByText(ctx2.dialogs[0].api.body, 'Watching');
    assert(btn2 !== null && btn2.getAttribute('aria-pressed') === 'true', 'S4: watched card renders Watching/pressed');
    btn2.fire('click');
    await flush();
    assert(ctx2.apiCalls.some((c) => c.path === '/cards/42/watch' && c.opts && c.opts.method === 'DELETE'), 'S4: Watching sends DELETE');
  }

  // FM-SV-05: a hidden History verb is filtered, the others stay.
  {
    const activity = [
      { id: 2, verb: 'card_moved', actorUid: 'bob', actorName: 'Bob', payload: { fromColumnId: 7, toColumnId: 7 }, createdAt: '2026-12-21 10:00:00' },
      { id: 1, verb: 'card_updated', actorUid: 'alice', actorName: 'Alice', payload: { fields: ['title'] }, createdAt: '2026-12-21 09:00:00' },
    ];
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: collabBoard(), activity, boot: { historyVerbsHidden: ['card_moved'] } });
    findByAttr(ctx.byId['plc-board'], 'data-card-id', '42').fire('click');
    await flush();
    const details = findClass(ctx.dialogs[0].api.body, 'plc-card-history');
    details.open = true; details.fire('toggle');
    await flush();
    const text = findClass(details, 'plc-card-history__body').textContent;
    assert(!text.includes('Moved from'), 'S6: hidden verb omitted from History, got ' + JSON.stringify(text));
    assert(text.includes('Updated:'), 'S6: other verbs stay in History, got ' + JSON.stringify(text));
  }

  // FM-CO-03: #card-<id>-comment-<id> focuses and marks the anchored comment.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: collabBoard(), hash: '#card-42-comment-1' });
    await settle();
    assert(ctx.dialogs.length === 1, 'S4: comment deep link opens the card dialog, got ' + ctx.dialogs.length);
    const comment = findById(ctx.dialogs[0].api.body, 'plc-comment-1');
    assert(comment !== null, 'S4: anchored comment rendered with its stable id');
    assert(comment.classList.contains('plc-comment--target'), 'S4: anchored comment marked for 2s');
    assert(ctx.sandbox.document.activeElement === comment, 'S4: anchored comment receives focus');
  }
}

/* ================= S5 Signals (FM-SG-01/02) ================= */
async function signalsSuite() {
  boardRole = 'owner';
  const sigBoard = (blocked) => ({
    board: { id: 5, title: 'B', role: 'owner' },
    columns: [{ id: 7, title: 'Col', wipCount: 2, wipLimit: null, isDone: false, position: 1024, cards: [
      { id: 42, columnId: 7, title: 'Card A', revision: 3, position: 1024, assignees: ['alice'], labelIds: [], checklist: { done: 0, total: 0 }, blocked: blocked, blockedReason: blocked ? 'waiting for vendor' : null, updatedAt: localStamp(3600000) },
      { id: 43, columnId: 7, title: 'Card B', revision: 1, position: 2048, assignees: [], labelIds: [], checklist: { done: 0, total: 0 }, updatedAt: localStamp(3600000) },
    ] }],
    shares: [{ id: 1, ptype: 'user', participantId: 'alice', role: 'editor' }],
  });
  const sigCard = (blocked) => Object.assign({}, cardFixture.card, { blocked: blocked, blockedReason: blocked ? 'waiting for vendor' : null, blockedAt: blocked ? '2026-12-21 10:00:00' : null });
  const openCard = async (ctx) => { findByAttr(ctx.byId['plc-board'], 'data-card-id', '42').fire('click'); await flush(); return ctx.dialogs[0].api.body; };

  // Badge: text + sr label + reason title, never colour-only.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: sigBoard(true), card: sigCard(true) });
    const badge = findByAttr(ctx.byId['plc-board'], 'data-badge', 'blocked');
    assert(badge !== null && badge.textContent.indexOf('Blocked') >= 0, 'S5: blocked badge renders its text');
    assert(badge && badge.getAttribute('title') === 'waiting for vendor', 'S5: blocked badge carries the reason as title');
    const body = await openCard(ctx);
    let chip = null;
    walkAll(body, (n) => { if (!chip && n.className && String(n.className).indexOf('plc-badge--danger') >= 0 && n.textContent.indexOf('Blocked') === 0) chip = n; });
    assert(chip !== null, 'S5: dialog chip shows Blocked');
  }

  // Quick filter: blocked only, and it combines with the URL contract.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: sigBoard(true), card: sigCard(true) });
    let pill = null;
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (!pill && n.getAttribute && n.getAttribute('data-filter-kind') === 'quick' && n.getAttribute('data-filter-value') === 'blocked') pill = n; });
    assert(pill !== null, 'S5: Blocked quick pill renders');
    pill.fire('click'); await flush();
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '42') !== null && findByAttr(ctx.byId['plc-board'], 'data-card-id', '43') === null, 'S5: Blocked filter keeps only blocked cards');
    assert(/fq=blocked/.test(ctx.historyCalls[ctx.historyCalls.length - 1] || ''), 'S5: fq=blocked is written to the URL');
  }

  // Switch saves immediately with CAS.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: sigBoard(false), card: sigCard(false) });
    const body = await openCard(ctx);
    const sw = findById(body, 'plc-card-blocked-42');
    assert(sw !== null && sw.getAttribute('role') === 'switch', 'S5: blocked switch renders in More options');
    sw.checked = true; sw.fire('change'); await flush();
    const patch = ctx.apiCalls.filter((c) => c.path === '/cards/42' && c.opts && c.opts.method === 'PATCH').pop();
    assert(patch && patch.opts.json.blocked === true && patch.opts.json.expectedRevision === 3, 'S5: switch PATCH carries blocked + revision, got ' + JSON.stringify(patch && patch.opts.json));
  }

  // Client validation: 191 chars blocks the request and renders the inline message.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: sigBoard(true), card: sigCard(true) });
    const body = await openCard(ctx);
    const input = findById(body, 'plc-card-blocked-reason-42');
    assert(input !== null && input.getAttribute('maxlength') === '190', 'S5: reason input capped at 190');
    input.value = 'x'.repeat(191);
    findByText(body, 'Save').fire('click'); await flush();
    const reasonPatch = ctx.apiCalls.filter((c) => c.path === '/cards/42' && c.opts && c.opts.method === 'PATCH' && c.opts.json && 'blockedReason' in c.opts.json);
    assert(reasonPatch.length === 0, 'S5: 191-char reason sends no request');
    let errText = null;
    walkAll(body, (n) => { if (!errText && n.className && String(n.className).indexOf('plc-field-error') >= 0) errText = n.textContent; });
    assert(errText === 'The reason is too long.', 'S5: inline too-long message, got ' + JSON.stringify(errText));
  }

  // Server 422 field mapping keeps the dialog open.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: sigBoard(true), card: sigCard(true), cardPatch: () => Promise.reject(Object.assign(new Error('invalid'), { status: 422, fields: { blocked_reason: 'blocked_reason_invalid' } })) });
    const body = await openCard(ctx);
    findById(body, 'plc-card-blocked-reason-42').value = 'too long server side';
    findByText(body, 'Save').fire('click'); await flush();
    let errText = null;
    walkAll(body, (n) => { if (!errText && n.className && String(n.className).indexOf('plc-field-error') >= 0) errText = n.textContent; });
    assert(errText === 'The reason is too long.', 'S5: server blocked_reason_invalid mapped inline, got ' + JSON.stringify(errText));
  }
}

/* ================= S6 Saved views (FM-SV-01) ================= */
async function savedViewsSuite() {
  boardRole = 'owner';
  const viewBoard = () => ({
    board: { id: 5, title: 'B', role: 'owner' },
    columns: [{ id: 7, title: 'Col', wipCount: 2, wipLimit: null, isDone: false, position: 1024, cards: [
      { id: 42, columnId: 7, title: 'Card A', revision: 3, position: 1024, assignees: [], labelIds: [1], checklist: { done: 0, total: 0 }, updatedAt: localStamp(3600000) },
      { id: 43, columnId: 7, title: 'Card B', revision: 1, position: 2048, assignees: [], labelIds: [], checklist: { done: 0, total: 0 }, updatedAt: localStamp(3600000) },
    ] }],
    shares: [{ id: 1, ptype: 'user', participantId: 'alice', role: 'editor' }],
  });

  // Apply: the saved filter drives the same pills and board predicate.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: viewBoard(), savedViews: [{ id: 1, name: 'Bugs', boardId: 5, filter: { v: 1, labels: [1] } }] });
    await settle();
    const applyBtn = findByText(ctx.byId['plc-saved-views'], 'Bugs');
    assert(applyBtn !== null, 'S6: saved view listed');
    applyBtn.fire('click');
    await flush();
    let pressed = null;
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'label' && n.getAttribute('data-filter-value') === '1') pressed = n.getAttribute('aria-pressed'); });
    assert(pressed === 'true', 'S6: applying a view presses its pill');
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '43') === null, 'S6: applying a view filters the board');
  }

  // Save: the current filter is posted with the v1 shape.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: viewBoard(), savedViews: [] });
    await settle();
    findByText(ctx.byId['plc-saved-views'], 'Save view').fire('click');
    findByAttr(ctx.byId['plc-saved-views'], 'aria-label', 'View name').value = 'Mine';
    findByText(ctx.byId['plc-saved-views'], 'Save').fire('click');
    await flush();
    const post = ctx.apiCalls.filter((c) => c.path === '/saved-views' && c.opts && c.opts.method === 'POST')[0];
    assert(post !== undefined, 'S6: Save view POSTs');
    assert(post.opts.json.name === 'Mine' && post.opts.json.boardId === 5 && post.opts.json.filter.v === 1, 'S6: save payload, got ' + JSON.stringify(post && post.opts.json));
  }

  // Duplicate name maps to the inline message.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: viewBoard(), savedViews: [], savedViewCreate: () => Promise.reject(Object.assign(new Error('dup'), { fields: { name: 'view_name_taken' } })) });
    await settle();
    findByText(ctx.byId['plc-saved-views'], 'Save view').fire('click');
    findByAttr(ctx.byId['plc-saved-views'], 'aria-label', 'View name').value = 'Bugs';
    findByText(ctx.byId['plc-saved-views'], 'Save').fire('click');
    await flush();
    let errText = null;
    walkAll(ctx.byId['plc-saved-views'], (n) => { if (!errText && n.className && String(n.className).indexOf('plc-field-error') >= 0) errText = n.textContent; });
    assert(errText === 'A view with this name already exists.', 'S6: duplicate name inline, got ' + JSON.stringify(errText));
  }
}

/* ================= S7 Planning views (FM-PV-04 search/sort) ================= */
async function planningViewsSuite() {
  boardRole = 'owner';
  const pvBoard = () => ({
    board: { id: 5, title: 'B', role: 'owner' },
    columns: [{ id: 7, title: 'Col', wipCount: 3, wipLimit: null, isDone: false, position: 1024, cards: [
      { id: 42, columnId: 7, title: 'Zebra', revision: 1, position: 1024, assignees: [], labelIds: [1], checklist: { done: 0, total: 0 }, dueAt: '2026-12-30 00:00:00', updatedAt: localStamp(3600000) },
      { id: 43, columnId: 7, title: 'Alpha', revision: 1, position: 2048, assignees: [], labelIds: [], checklist: { done: 0, total: 0 }, dueAt: '2026-12-21 00:00:00', updatedAt: localStamp(7200000) },
      { id: 45, columnId: 7, title: 'Middle', revision: 1, position: 3072, assignees: [], labelIds: [], checklist: { done: 0, total: 0 }, updatedAt: localStamp(1800000) },
    ] }],
    shares: [{ id: 1, ptype: 'user', participantId: 'alice', role: 'editor' }],
  });
  const cardOrder = (ctx) => { const out = []; walkAll(ctx.byId['plc-board'], (n) => { if (n.tagName === 'ARTICLE' && n.getAttribute && n.getAttribute('data-card-id')) out.push(n.getAttribute('data-card-id')); }); return out; };
  const open = (opts) => boot([], [], { selected: [], cfg: null }, Object.assign({ board: pvBoard() }, opts || {}));

  // Search matches title and label, writes q, shows the clear control.
  {
    const ctx = await open();
    const input = ctx.byId['plc-board-search'];
    input.value = 'Alpha'; input.fire('input'); await flush();
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '43') !== null && findByAttr(ctx.byId['plc-board'], 'data-card-id', '42') === null, 'FM-PV-04: title search filters');
    assert(ctx.byId['plc-board-search-clear'].hidden === false, 'FM-PV-04: clear control appears with a query');
    assert(/q=Alpha/.test(ctx.historyCalls[ctx.historyCalls.length - 1] || ''), 'FM-PV-04: q written to the URL');
    input.value = 'Bug'; input.fire('input'); await flush();
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '42') !== null && findByAttr(ctx.byId['plc-board'], 'data-card-id', '43') === null, 'FM-PV-04: label-title search matches');
    const calls = ctx.apiCalls.length;
    input.value = 'Bug'; input.fire('input'); await flush();
    assert(ctx.apiCalls.length === calls, 'FM-PV-04: zero API requests per keystroke');
  }

  // Sort within the column: due earliest first, undated last.
  {
    const ctx = await open();
    const sel = ctx.byId['plc-board-sort'];
    sel.value = 'due'; sel.fire('change'); await flush();
    assert(cardOrder(ctx).join(',') === '43,42,45', 'FM-PV-04: due sort, got ' + cardOrder(ctx).join(','));
    sel.value = 'title'; sel.fire('change'); await flush();
    assert(cardOrder(ctx).join(',') === '43,45,42', 'FM-PV-04: title sort, got ' + cardOrder(ctx).join(','));
    sel.value = 'updated'; sel.fire('change'); await flush();
    assert(cardOrder(ctx).join(',') === '45,42,43', 'FM-PV-04: updated sort newest first, got ' + cardOrder(ctx).join(','));
    sel.value = 'position'; sel.fire('change'); await flush();
    assert(cardOrder(ctx).join(',') === '42,43,45', 'FM-PV-04: manual order restores the server order');
    assert(!/sort=/.test(ctx.historyCalls[ctx.historyCalls.length - 1] || ''), 'FM-PV-04: default sort leaves the URL clean');
  }

  // FM-PV-03: collapse memory from boot, persisted on toggle.
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: pvBoard(), boot: { boardPrefs: { 5: { collapsed: [7] } } } });
    const col = findByAttr(ctx.byId['plc-board'], 'data-column-id', '7');
    let toggle = null;
    walkAll(col, (n) => { if (!toggle && n.className && String(n.className).split(/\s+/).includes('plc-column__collapse')) toggle = n; });
    assert(toggle !== null, 'FM-PV-03: collapse toggle rendered');
    assert(toggle.getAttribute('aria-expanded') === 'false' && toggle.getAttribute('aria-controls') === 'plc-column-cards-7', 'FM-PV-03: collapsed ARIA state');
    assert(findById(ctx.byId['plc-board'], 'plc-column-cards-7').hidden === true, 'FM-PV-03: cards region hidden when collapsed');
    toggle.fire('click'); await flush();
    assert(findById(ctx.byId['plc-board'], 'plc-column-cards-7').hidden === false, 'FM-PV-03: toggle expands the column');
    const post = ctx.apiCalls.filter((c) => c.path === '/settings/personal' && c.opts && c.opts.method === 'POST')[0];
    assert(post !== undefined, 'FM-PV-03: collapse state is persisted');
    assert(JSON.stringify(post.opts.json.boardPrefs['5'].collapsed) === '[]', 'FM-PV-03: persisted payload, got ' + JSON.stringify(post.opts.json.boardPrefs));
  }

  // URL round-trip: q and sort restore after a reload; clear resets both.
  {
    const ctx = await open({ search: '?q=Alpha&sort=title' });
    await settle();
    assert(ctx.byId['plc-board-search'].value === 'Alpha' && ctx.byId['plc-board-sort'].value === 'title', 'FM-PV-04: q/sort restored into the controls');
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '43') !== null && findByAttr(ctx.byId['plc-board'], 'data-card-id', '42') === null, 'FM-PV-04: q applies after reload');
    ctx.byId['plc-board-search-clear'].fire('click'); await flush();
    assert(ctx.byId['plc-board-search'].value === '' && ctx.byId['plc-board-sort'].value === 'position', 'FM-PV-04: clear resets search and sort');
    assert(!/q=|sort=/.test(ctx.historyCalls[ctx.historyCalls.length - 1] || ''), 'FM-PV-04: clear removes q and sort from the URL');
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '42') !== null, 'FM-PV-04: every card returns after clear');
  }
}

function findById(root, id) { let hit = null; walkAll(root, (n) => { if (!hit && n.id === id) hit = n; }); return hit; }
function findClass(root, cls) { let hit = null; walkAll(root, (n) => { if (hit || !n.className) return; if (String(n.className).split(/\s+/).includes(cls)) hit = n; }); return hit; }
function findTag(root, tag) { let hit = null; walkAll(root, (n) => { if (!hit && n.tagName === tag) hit = n; }); return hit; }
function findAction(menu, action) { let hit = null; walkAll(menu, (n) => { if (!hit && n.getAttribute && n.getAttribute('data-column-action') === action) hit = n; }); return hit; }
function findTrigger(board, colId) { let hit = null; walkAll(board, (n) => { if (!hit && n.getAttribute && n.getAttribute('aria-controls') === 'plc-column-menu-' + colId) hit = n; }); return hit; }
function countCalls(apiCalls, path, method) { return apiCalls.filter((c) => c.path === path && (!method || (c.opts && c.opts.method) === method)).length; }
function localStamp(msAgo) { const d = new Date(Date.now() - msAgo); const p = (n) => String(n).padStart(2, '0'); return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds()); }
const settle = async (n) => { for (let i = 0; i < (n || 30); i++) await new Promise((r) => setImmediate(r)); };

async function calmBoardSuite() {
  const twoCols = () => ({
    board: { id: 5, title: 'B', role: 'owner' },
    columns: [
      { id: 7, title: 'Col', wipCount: 2, wipLimit: null, isDone: false, position: 1024, cards: [
        { id: 42, columnId: 7, title: 'Card A', revision: 3, position: 1024, assignees: ['alice'], assigneeNames: { alice: 'Alice' }, labelIds: [1], checklist: { done: 0, total: 0 }, updatedAt: localStamp(3600000) },
        { id: 43, columnId: 7, title: 'Card B', revision: 1, position: 2048, assignees: ['bob'], labelIds: [2], checklist: { done: 0, total: 0 }, updatedAt: localStamp(25 * 3600000) },
      ] },
      { id: 8, title: 'Other', wipCount: 0, wipLimit: 3, isDone: true, position: 2048, cards: [] },
    ],
    shares: [{ id: 1, ptype: 'user', participantId: 'alice', role: 'editor' }],
  });

  // ---------- FM-CB-01 card face ----------
  {
    const ctx = await boot([], [], { selected: [], cfg: null });
    const board = ctx.byId['plc-board'];
    const card = findByAttr(board, 'data-card-id', '42');
    assert(card !== null, 'FM-CB-01: card rendered');
    assert(card.getAttribute('tabindex') === '0' && card.getAttribute('aria-label') === 'Card A', 'FM-CB-01: card keeps tabindex=0 and aria-label=title');
    assert(card.getAttribute('aria-haspopup') === 'dialog', 'FM-CB-01: card has aria-haspopup=dialog');
    assert(findByText(card, 'Move') === null && findByText(card, 'Open') === null, 'FM-CB-01: no Move/Open buttons on the card face');
    assert(findClass(board, 'plc-card__actions') === null, 'FM-CB-01: .plc-card__actions is gone');
    card.fire('keydown', { key: 'Enter', target: card, preventDefault() {} });
    await flush();
    assert(ctx.dialogs.length === 1 && ctx.dialogs[0].cfg.title === 'Card A', 'FM-CB-01: Enter opens the detail dialog titled by the card');
    ctx.dialogs[0].api.close(); ctx.dialogs.length = 0;
    let prevented = false;
    card.fire('keydown', { key: ' ', target: card, preventDefault() { prevented = true; } });
    await flush();
    assert(ctx.dialogs.length === 1, 'FM-CB-01: Space opens the detail dialog');
    assert(prevented, 'FM-CB-01: Space default (scroll) is prevented');
    ctx.dialogs[0].api.close(); ctx.dialogs.length = 0;
    card.fire('keydown', { key: 'Enter', target: new FakeEl('button'), preventDefault() {} });
    await flush();
    assert(ctx.dialogs.length === 0, 'FM-CB-01: keydown from an inner control is not hijacked');
  }

  // ---------- card detail hierarchy (calm dialog) ----------
  {
    boardRole = 'owner';
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: twoCols() });
    const card = findByAttr(ctx.byId['plc-board'], 'data-card-id', '42');
    card.fire('click'); await flush();
    const body = ctx.dialogs[0].api.body;
    const toolbar = findClass(body, 'plc-card-detail__toolbar');
    assert(toolbar !== null, 'detail: action toolbar rendered');
    assert(findByText(toolbar, 'Move card') !== null && findByText(toolbar, 'Edit card') !== null && findByText(toolbar, 'Assign to me') !== null, 'detail: the three everyday actions live in the toolbar');
    const descHead = findClass(body, 'plc-card-detail__section-head');
    assert(findByText(descHead, 'Edit card') === null, 'detail: Edit is not duplicated in the Description head');
    const disclosures = [];
    walkAll(body, (n) => { if (n.tagName === 'DETAILS') disclosures.push(n); });
    assert(disclosures.length >= 4, 'detail: rare surfaces are disclosures, got ' + disclosures.length);
    assert(disclosures.every((d) => d.open !== true), 'detail: every disclosure starts collapsed');
    assert(findClass(body, 'plc-card-detail__chips') !== null, 'detail: at-a-glance chips render');
    assert(findByText(body, 'Upload attachment') !== null, 'detail: attachment action stays reachable inside its disclosure');
  }

  // ---------- inline description: no round-trip through the edit modal ----------
  {
    boardRole = 'owner';
    const noDesc = Object.assign({}, cardFixture.card, { descriptionMd: '', descriptionHtml: '' });
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: twoCols(), card: noDesc });
    findByAttr(ctx.byId['plc-board'], 'data-card-id', '42').fire('click');
    await flush();
    const body = ctx.dialogs[0].api.body;
    assert(findByText(body, 'No description yet.') === null, 'desc: a member never sees a dead empty sentence');
    const add = findByText(body, 'Add description');
    assert(add !== null, 'desc: an empty description is an affordance');
    add.fire('click');
    const ta = findById(body, 'plc-card-desc-42');
    assert(ta !== null, 'desc: the affordance opens the inline editor');
    assert(add.hidden === true, 'desc: the affordance hides while editing');
    ta.value = 'New **md**';
    findByText(body, 'Save').fire('click');
    await flush();
    const patch = ctx.apiCalls.filter((c) => c.path === '/cards/42' && c.opts && c.opts.method === 'PATCH')[0];
    assert(patch && patch.opts.json.descriptionMd === 'New **md**' && patch.opts.json.expectedRevision === 3, 'desc: saves markdown with the rendered revision, got ' + JSON.stringify(patch && patch.opts.json));
    assert(ctx.byId['plc-live-region'].textContent === 'Description saved', 'desc: the save is announced');

    // Cancel re-reads and sends nothing.
    const ctx2 = await boot([], [], { selected: [], cfg: null }, { board: twoCols(), card: noDesc });
    findByAttr(ctx2.byId['plc-board'], 'data-card-id', '42').fire('click');
    await flush();
    const body2 = ctx2.dialogs[0].api.body;
    findByText(body2, 'Add description').fire('click');
    findById(body2, 'plc-card-desc-42').value = 'discard me';
    findByText(body2, 'Cancel').fire('click');
    await flush();
    assert(ctx2.apiCalls.filter((c) => c.path === '/cards/42' && c.opts && c.opts.method === 'PATCH').length === 0, 'desc: cancel sends no PATCH');
    assert(ctx2.apiCalls.filter((c) => c.path === '/cards/42' && (!c.opts || !c.opts.method)).length >= 2, 'desc: cancel re-reads the card');
  }

  // ---------- inline description 409: latest wins, no overwrite ----------
  {
    boardRole = 'owner';
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: twoCols(), cardPatch: () => Promise.reject(Object.assign(new Error('conflict'), { status: 409 })) });
    findByAttr(ctx.byId['plc-board'], 'data-card-id', '42').fire('click');
    await flush();
    const body = ctx.dialogs[0].api.body;
    findByText(body, 'Edit description').fire('click');
    findById(body, 'plc-card-desc-42').value = 'stale text';
    findByText(body, 'Save').fire('click');
    await flush();
    assert(ctx.byId['plc-live-region'].textContent === 'This card was changed. Showing latest.', 'desc: a 409 announces the refresh, got ' + JSON.stringify(ctx.byId['plc-live-region'].textContent));
    assert(ctx.apiCalls.filter((c) => c.path === '/cards/42' && (!c.opts || !c.opts.method)).length >= 2, 'desc: a 409 re-reads the card instead of overwriting');
  }

  // ---------- FM-CB-02 column menu + settings ----------
  {
    boardRole = 'owner';
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: twoCols() });
    const board = ctx.byId['plc-board'];
    let triggers = [];
    walkAll(board, (n) => { if (n.className && String(n.className).split(/\s+/).includes('plc-column__menu-trigger')) triggers.push(n); });
    assert(triggers.length === 2, 'FM-CB-02: exactly one trigger per column, got ' + triggers.length);
    let standalone = 0;
    walkAll(board, (n) => { if (n.tagName === 'BUTTON' && /Move column|Delete column/.test(n.getAttribute('aria-label') || '')) standalone += 1; });
    assert(standalone === 0, 'FM-CB-02: zero standalone move/delete buttons, got ' + standalone);
    const t0 = findTrigger(board, 7);
    assert(t0 && t0.getAttribute('aria-expanded') === 'false' && t0.getAttribute('aria-haspopup') === 'true', 'FM-CB-02: trigger ARIA wiring (expanded=false, haspopup=true)');

    // header display half: n/limit, plain n, breach badge + column modifier
    const wipCtx = await boot([], [], { selected: [], cfg: null }, { board: { board: { id: 5, title: 'B', role: 'owner' }, columns: [
      { id: 7, title: 'Full', wipCount: 3, wipLimit: 2, wipBreached: true, isDone: false, position: 1024, cards: [] },
      { id: 8, title: 'Open', wipCount: 1, wipLimit: null, isDone: false, position: 2048, cards: [] },
    ], shares: [] } });
    const badgeTexts = [];
    walkAll(wipCtx.byId['plc-board'], (n) => { if (n.className && String(n.className).split(/\s+/).includes('plc-column__count')) badgeTexts.push(n.textContent); });
    assert(badgeTexts.includes('3/2') && badgeTexts.includes('1'), 'FM-CB-02: header badge shows n/limit and bare n, got ' + JSON.stringify(badgeTexts));
    let breachBadge = null;
    walkAll(wipCtx.byId['plc-board'], (n) => { if (!breachBadge && n.className && String(n.className).includes('plc-badge') && n.textContent === 'WIP limit exceeded') breachBadge = n; });
    assert(breachBadge !== null, 'FM-CB-02: breach renders the WIP warning badge');
    const wipCol = findByAttr(wipCtx.byId['plc-board'], 'data-column-id', '7');
    assert(wipCol.classList.contains('plc-column--wip'), 'FM-CB-02: breached column gets the wip modifier');

    t0.fire('click', { stopPropagation() {}, target: t0 });
    const menu = findById(board, 'plc-column-menu-7');
    assert(menu !== null && menu.hidden === false, 'FM-CB-02: trigger opens the menu');
    assert(t0.getAttribute('aria-expanded') === 'true', 'FM-CB-02: aria-expanded flips to true');
    const items = [];
    walkAll(menu, (n) => { if (n.tagName === 'BUTTON') items.push(n); });
    assert(items.map((b) => b.getAttribute('data-column-action')).join(',') === 'settings,left,right,delete', 'FM-CB-02: items in spec order, got ' + items.map((b) => b.getAttribute('data-column-action')).join(','));
    assert(items[1].disabled === true && items[2].disabled !== true, 'FM-CB-02: move-left disabled on first column');

    // settings: title-only PATCH
    items[0].fire('click');
    await flush();
    const cfg = ctx.dialogs[ctx.dialogs.length - 1].cfg;
    assert(cfg.title === 'Column settings: Col', 'FM-CB-02: settings dialog title, got ' + JSON.stringify(cfg.title));
    const titleInput = findById(cfg.body, 'plc-column-settings-title');
    const wipInput = findById(cfg.body, 'plc-column-settings-wip');
    const doneInput = findById(cfg.body, 'plc-column-settings-done');
    assert(titleInput !== null && wipInput !== null && doneInput !== null, 'FM-CB-02: settings fields rendered');
    assert(titleInput.value === 'Col' && wipInput.value === '' && doneInput.checked === false, 'FM-CB-02: fields prefilled from the column');
    let before = ctx.apiCalls.length;
    await cfg.onSubmit();
    assert(ctx.apiCalls.length === before, 'FM-CB-02: unchanged settings fire no request');
    titleInput.value = '   ';
    before = ctx.apiCalls.length;
    const keepEmpty = await cfg.onSubmit();
    assert(ctx.apiCalls.length === before && keepEmpty === false, 'FM-CB-02: empty title blocks the request');
    const titleErr = findClass(cfg.body, 'plc-field-error');
    assert(titleErr !== null && titleErr.textContent === 'Enter a column title.', 'FM-CB-02: empty-title inline message, got ' + (titleErr && titleErr.textContent));
    titleInput.value = 'Doing now';
    before = ctx.apiCalls.length;
    await cfg.onSubmit();
    let patch = ctx.apiCalls.slice(before).filter((c) => c.path === '/boards/5/columns/7' && c.opts.method === 'PATCH')[0];
    assert(patch && JSON.stringify(patch.opts.json) === JSON.stringify({ title: 'Doing now' }), 'FM-CB-02: title-only PATCH, got ' + JSON.stringify(patch && patch.opts.json));

    // settings on column 8: WIP set / clear / done toggle
    const t1 = findTrigger(board, 8);
    t1.fire('click', { stopPropagation() {}, target: t1 });
    findAction(findById(board, 'plc-column-menu-8'), 'settings').fire('click');
    await flush();
    const cfg8 = ctx.dialogs[ctx.dialogs.length - 1].cfg;
    const wip8 = findById(cfg8.body, 'plc-column-settings-wip');
    const done8 = findById(cfg8.body, 'plc-column-settings-done');
    assert(wip8.value === '3', 'FM-CB-02: WIP prefilled from the column');
    assert(done8.checked === true, 'FM-CB-02: done checkbox prefilled from the column');
    wip8.value = '';
    before = ctx.apiCalls.length;
    await cfg8.onSubmit();
    patch = ctx.apiCalls.slice(before).filter((c) => c.path === '/boards/5/columns/8' && c.opts.method === 'PATCH')[0];
    assert(patch && patch.opts.json.wipLimit === null && 'wipLimit' in patch.opts.json, 'FM-CB-02: clearing WIP sends wipLimit:null with the key present, got ' + JSON.stringify(patch && patch.opts.json));
    wip8.value = '5';
    before = ctx.apiCalls.length;
    await cfg8.onSubmit();
    patch = ctx.apiCalls.slice(before).filter((c) => c.path === '/boards/5/columns/8' && c.opts.method === 'PATCH')[0];
    assert(patch && patch.opts.json.wipLimit === 5, 'FM-CB-02: WIP set sends wipLimit:5, got ' + JSON.stringify(patch && patch.opts.json));
    done8.checked = false; // fixture column is done=true → toggling off is a change
    before = ctx.apiCalls.length;
    await cfg8.onSubmit();
    patch = ctx.apiCalls.slice(before).filter((c) => c.path === '/boards/5/columns/8' && c.opts.method === 'PATCH')[0];
    assert(patch && patch.opts.json.isDone === false, 'FM-CB-02: done toggle sends isDone, got ' + JSON.stringify(patch && patch.opts.json));

    // invalid WIP blocks the request and associates the inline error
    const t0b = findTrigger(board, 7);
    t0b.fire('click', { stopPropagation() {}, target: t0b });
    findAction(findById(board, 'plc-column-menu-7'), 'settings').fire('click');
    await flush();
    const cfgv = ctx.dialogs[ctx.dialogs.length - 1].cfg;
    const wipv = findById(cfgv.body, 'plc-column-settings-wip');
    wipv.value = '0';
    before = ctx.apiCalls.length;
    await cfgv.onSubmit();
    assert(ctx.apiCalls.length === before, 'FM-CB-02: WIP 0 blocks the request');
    const err = findClass(cfgv.body, 'plc-field-error');
    assert(err !== null && err.textContent === 'WIP limit must be 1 or more.', 'FM-CB-02: inline WIP error text, got ' + (err && err.textContent));
    assert(wipv.getAttribute('aria-describedby') === err.id, 'FM-CB-02: WIP error associated via aria-describedby');

    // server 422 mapping keeps the dialog open with the mapped message
    const ctx422 = await boot([], [], { selected: [], cfg: null }, { board: twoCols(), columnPatch: () => Promise.reject(Object.assign(new Error('nope'), { fields: { wip_limit: 'wip_invalid' } })) });
    const b422 = ctx422.byId['plc-board'];
    const tr422 = findTrigger(b422, 8);
    tr422.fire('click', { stopPropagation() {}, target: tr422 });
    findAction(findById(b422, 'plc-column-menu-8'), 'settings').fire('click');
    await flush();
    const cfg422 = ctx422.dialogs[ctx422.dialogs.length - 1].cfg;
    const wip422 = findById(cfg422.body, 'plc-column-settings-wip');
    wip422.value = '9';
    const kept = await cfg422.onSubmit();
    assert(kept === false, 'FM-CB-02: server 422 keeps the dialog open');
    const err422 = findClass(cfg422.body, 'plc-field-error');
    assert(err422 !== null && err422.textContent === 'WIP limit must be 1 or more.', 'FM-CB-02: server wip_invalid mapped to the inline message');

    // delete reuses the destination dialog
    const td = findTrigger(board, 7);
    td.fire('click', { stopPropagation() {}, target: td });
    findAction(findById(board, 'plc-column-menu-7'), 'delete').fire('click');
    await flush();
    const delCfg = ctx.dialogs[ctx.dialogs.length - 1].cfg;
    assert(delCfg.title === 'Delete column: Col', 'FM-CB-02: delete opens the existing destination dialog, got ' + JSON.stringify(delCfg.title));
    const fd = new FormData(); fd.set('destinationColumnId', '8');
    before = ctx.apiCalls.length;
    await delCfg.onSubmit(fd);
    const del = ctx.apiCalls.slice(before).filter((c) => c.path === '/boards/5/columns/7' && c.opts.method === 'DELETE')[0];
    assert(del && del.opts.json.destinationColumnId === 8, 'FM-CB-02: delete sends the destination, got ' + JSON.stringify(del && del.opts.json));

    // reorder sends the full id list
    const tri = findTrigger(board, 7);
    tri.fire('click', { stopPropagation() {}, target: tri });
    findAction(findById(board, 'plc-column-menu-7'), 'right').fire('click');
    await flush();
    const reorder = ctx.apiCalls.filter((c) => c.path === '/boards/5/columns/reorder')[0];
    assert(reorder && JSON.stringify(reorder.opts.json.columnIds) === '[8,7]', 'FM-CB-02: reorder sends the full id list in the new order, got ' + JSON.stringify(reorder && reorder.opts.json));

    // failure mode: a drawBoard re-render keeps the menu open; Escape and
    // an outside click both close it (document wiring is a real stub here).
    let trigR = findTrigger(ctx.byId['plc-board'], 7);
    trigR.fire('click', { stopPropagation() {}, target: trigR });
    assert(findById(ctx.byId['plc-board'], 'plc-column-menu-7').hidden === false, 'FM-CB-02: menu opens before the re-render');
    findByText(ctx.byId['plc-board-filters'], 'No due date').fire('click');
    await flush();
    let menuR = findById(ctx.byId['plc-board'], 'plc-column-menu-7');
    trigR = findTrigger(ctx.byId['plc-board'], 7);
    assert(menuR !== null && menuR.hidden === false && trigR.getAttribute('aria-expanded') === 'true', 'FM-CB-02: an open column menu survives a drawBoard re-render');
    ctx.docHandlers.keydown.forEach((fn) => fn({ key: 'Escape', stopPropagation() {} }));
    menuR = findById(ctx.byId['plc-board'], 'plc-column-menu-7');
    trigR = findTrigger(ctx.byId['plc-board'], 7);
    assert(menuR.hidden === true && trigR.getAttribute('aria-expanded') === 'false', 'FM-CB-02: Escape closes the menu');
    trigR.fire('click', { stopPropagation() {}, target: trigR });
    ctx.docHandlers.click.forEach((fn) => fn({ target: new FakeEl('div') }));
    assert(findById(ctx.byId['plc-board'], 'plc-column-menu-7').hidden === true, 'FM-CB-02: outside click closes the menu');
    findByText(ctx.byId['plc-board-filters'], 'No due date').fire('click');
    await flush();

    // editor/viewer: no trigger at all
    for (const role of ['editor', 'viewer']) {
      boardRole = role;
      const rctx = await boot([], [], { selected: [], cfg: null }, { board: twoCols() });
      let any = 0;
      walkAll(rctx.byId['plc-board'], (n) => { if (n.className && String(n.className).split(/\s+/).includes('plc-column__menu-trigger')) any += 1; });
      assert(any === 0, 'FM-CB-02: no menu trigger for ' + role);
    }
    boardRole = 'owner';
  }

  // ---------- FM-CB-03 + FM-AW-01 filters ----------
  {
    const labels = [{ id: 1, title: 'Bug', colorKey: 'red' }, { id: 2, title: 'Feature', colorKey: 'blue' }];
    const boardWithCards = () => ({
      board: { id: 5, title: 'B', role: 'owner' },
      columns: [
        { id: 7, title: 'Col', wipCount: 3, wipLimit: null, isDone: false, position: 1024, cards: [
          { id: 42, columnId: 7, title: 'Card A', revision: 3, position: 1024, assignees: ['alice'], labelIds: [1], checklist: { done: 0, total: 0 }, updatedAt: localStamp(3600000) },
          { id: 43, columnId: 7, title: 'Card B', revision: 1, position: 2048, assignees: ['bob'], labelIds: [2], checklist: { done: 0, total: 0 }, updatedAt: localStamp(25 * 3600000) },
          { id: 45, columnId: 7, title: 'Card C', revision: 1, position: 3072, assignees: [], labelIds: [], checklist: { done: 0, total: 0 } },
        ] },
        { id: 8, title: 'Empty', wipCount: 0, wipLimit: null, isDone: false, position: 2048, cards: [] },
      ],
      shares: [{ id: 1, ptype: 'user', participantId: 'alice', role: 'editor' }],
    });
    const open = async (opts) => { const ctx = await boot([], [], { selected: [], cfg: null }, Object.assign({ board: boardWithCards(), labels }, opts || {})); await settle(); return ctx; };
    const pressed = (ctx, kind, val) => { let hit = null; walkAll(ctx.byId['plc-board-filters'], (n) => { if (!hit && n.getAttribute && n.getAttribute('data-filter-kind') === kind && n.getAttribute('data-filter-value') === val) hit = n; }); return hit && hit.getAttribute('aria-pressed') === 'true'; };

    // AC-1: fl from the URL restores the pressed pill and the same cards
    let ctx = await open({ search: '?fl=1' });
    assert(pressed(ctx, 'label', '1'), 'FM-CB-03: fl=1 restores the pressed label pill');
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '42') !== null && findByAttr(ctx.byId['plc-board'], 'data-card-id', '43') === null, 'FM-CB-03: fl=1 filters the board');
    assert(ctx.byId['plc-filter-count'].textContent === 'Showing 1 of 3 cards', 'FM-CB-03: count reflects the filtered set, got ' + JSON.stringify(ctx.byId['plc-filter-count'].textContent));

    // AC-3: stale id is pruned, URL rewritten, full board renders
    ctx = await open({ search: '?fl=999999' });
    assert(!pressed(ctx, 'label', '999999'), 'FM-CB-03: stale label id applies no filter');
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '43') !== null, 'FM-CB-03: stale id does not hide the board');
    assert(ctx.historyCalls.length && !/fl=/.test(ctx.historyCalls[ctx.historyCalls.length - 1]), 'FM-CB-03: stale fl removed from the URL, got ' + JSON.stringify(ctx.historyCalls.slice(-1)));

    // unknown due bucket dropped
    ctx = await open({ search: '?fd=bogus' });
    assert(!/fd=/.test(ctx.historyCalls[ctx.historyCalls.length - 1] || ''), 'FM-CB-03: unknown due bucket pruned from the URL');

    // AC-2: two labels selected in order 2 then 1 → fl=1,2
    ctx = await open();
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'label' && n.getAttribute('data-filter-value') === '2') n.fire('click'); });
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'label' && n.getAttribute('data-filter-value') === '1') n.fire('click'); });
    await flush();
    assert(/[?&]fl=1%2C2|[?&]fl=1,2/.test(ctx.historyCalls[ctx.historyCalls.length - 1] || ''), 'FM-CB-03: fl is sorted and unique, got ' + JSON.stringify(ctx.historyCalls.slice(-1)));

    // AC-4: Clear keeps other params
    ctx = await open({ search: '?foo=bar&fl=1&fq=mine' });
    ctx.byId['plc-clear-filters'].fire('click');
    await flush();
    assert(/foo=bar/.test(ctx.historyCalls[ctx.historyCalls.length - 1]) && !/fl=/.test(ctx.historyCalls[ctx.historyCalls.length - 1]) && !/fq=/.test(ctx.historyCalls[ctx.historyCalls.length - 1]), 'FM-CB-03: Clear keeps foo=bar and removes fl+fq, got ' + JSON.stringify(ctx.historyCalls.slice(-1)));

    // URL contract: the #hash survives a filter write
    ctx = await open({ search: '?foo=bar', hash: '#keep-me' });
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'label' && n.getAttribute('data-filter-value') === '1') n.fire('click'); });
    await flush();
    assert(/#keep-me$/.test(ctx.historyCalls[ctx.historyCalls.length - 1] || ''), 'FM-CB-03: filter write preserves the hash, got ' + JSON.stringify(ctx.historyCalls.slice(-1)));

    // FM-AW-01 AC-1/2/3/4: quick filters
    ctx = await open();
    assert(pressed(ctx, 'quick', 'mine') === false && pressed(ctx, 'quick', 'recent') === false, 'FM-AW-01: quick filters default off');
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'quick' && n.getAttribute('data-filter-value') === 'mine') n.fire('click'); });
    await flush();
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '42') !== null && findByAttr(ctx.byId['plc-board'], 'data-card-id', '43') === null && findByAttr(ctx.byId['plc-board'], 'data-card-id', '45') === null, 'FM-AW-01: mine shows only my cards');
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'quick' && n.getAttribute('data-filter-value') === 'recent') n.fire('click'); });
    await flush();
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '45') === null, 'FM-AW-01: recent alone still excludes a card without updatedAt');
    assert(/fq=mine(,|%2C)recent|fq=recent(,|%2C)mine/.test(ctx.historyCalls[ctx.historyCalls.length - 1] || ''), 'FM-AW-01: fq serialized sorted, got ' + JSON.stringify(ctx.historyCalls.slice(-1)));

    // quick toggles issue zero API requests
    const before = ctx.apiCalls.length;
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'quick' && n.getAttribute('data-filter-value') === 'recent') n.fire('click'); });
    await flush();
    assert(ctx.apiCalls.length === before, 'FM-AW-01: quick pill toggles issue zero API requests');

    // AC-5: fq from URL restores both pills
    ctx = await open({ search: '?fq=mine,recent' });
    assert(pressed(ctx, 'quick', 'mine') && pressed(ctx, 'quick', 'recent'), 'FM-AW-01: fq=mine,recent restores both pills');
    // AC-6: no uid → mine (and bogus) dropped, fq removed
    ctx = await open({ search: '?fq=mine,bogus', uid: null });
    assert(!pressed(ctx, 'quick', 'mine') && !pressed(ctx, 'quick', 'recent'), 'FM-AW-01: fq pruned with no uid');
    assert(!/fq=/.test(ctx.historyCalls[ctx.historyCalls.length - 1] || ''), 'FM-AW-01: fq removed from the URL');

    // 24h window and OR within the quick category: one card per quadrant
    const quickBoard = () => ({
      board: { id: 5, title: 'B', role: 'owner' },
      columns: [{ id: 7, title: 'Col', wipCount: 4, wipLimit: null, isDone: false, position: 1024, cards: [
        { id: 50, columnId: 7, title: 'Mine but old', revision: 1, position: 1024, assignees: ['alice'], labelIds: [], checklist: { done: 0, total: 0 }, updatedAt: localStamp(25 * 3600000) },
        { id: 51, columnId: 7, title: 'Recent not mine', revision: 1, position: 2048, assignees: ['bob'], labelIds: [], checklist: { done: 0, total: 0 }, updatedAt: localStamp(3600000) },
        { id: 52, columnId: 7, title: 'Mine and recent', revision: 1, position: 3072, assignees: ['alice'], labelIds: [], checklist: { done: 0, total: 0 }, updatedAt: localStamp(3600000) },
        { id: 53, columnId: 7, title: 'Neither', revision: 1, position: 4096, assignees: [], labelIds: [], checklist: { done: 0, total: 0 } },
      ] }],
      shares: [{ id: 1, ptype: 'user', participantId: 'alice', role: 'editor' }],
    });
    const visible = (c, id) => findByAttr(c.byId['plc-board'], 'data-card-id', String(id)) !== null;
    const clickPill = async (c, kind, val) => { let hit = null; walkAll(c.byId['plc-board-filters'], (n) => { if (!hit && n.getAttribute && n.getAttribute('data-filter-kind') === kind && n.getAttribute('data-filter-value') === val) hit = n; }); assert(hit !== null, 'pill exists: ' + kind + '/' + val); hit.fire('click'); await flush(); };
    ctx = await open({ board: quickBoard() });
    await clickPill(ctx, 'quick', 'mine');
    assert(visible(ctx, 50) && !visible(ctx, 51) && visible(ctx, 52) && !visible(ctx, 53), 'FM-AW-01: mine matches the assignee regardless of age and excludes others');
    await clickPill(ctx, 'quick', 'mine');
    await clickPill(ctx, 'quick', 'recent');
    assert(!visible(ctx, 50) && visible(ctx, 51) && visible(ctx, 52) && !visible(ctx, 53), 'FM-AW-01: recent enforces the 24h window');
    await clickPill(ctx, 'quick', 'mine');
    assert(visible(ctx, 50) && visible(ctx, 51) && visible(ctx, 52) && !visible(ctx, 53), 'FM-AW-01: both quick pills OR within the category');

    // assignee filter really filters (old ?fa=__proto__ assertion was vacuous on an empty list)
    ctx = await open();
    await clickPill(ctx, 'assignee', 'alice');
    assert(visible(ctx, 42) && !visible(ctx, 43) && !visible(ctx, 45), 'FM-CB-03: assignee pill filters the board');
    ctx = await open({ search: '?fa=alice' });
    assert(pressed(ctx, 'assignee', 'alice') && visible(ctx, 42) && !visible(ctx, 43), 'FM-CB-03: fa from the URL restores the pill and the filter');

    // pending URL filter survives an unrelated toggle while labels are in flight
    let releaseLabels;
    const labelsGate = new Promise((res) => { releaseLabels = res; });
    ctx = await boot([], [], { selected: [], cfg: null }, { search: '?fl=1', labelsPromise: () => labelsGate });
    let quickRecent = null;
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (!quickRecent && n.getAttribute && n.getAttribute('data-filter-kind') === 'quick' && n.getAttribute('data-filter-value') === 'recent') quickRecent = n; });
    quickRecent.fire('click');
    await flush();
    releaseLabels({ labels: [{ id: 1, title: 'Bug', colorKey: 'red' }] });
    await settle();
    let pendingLabelPill = null;
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (!pendingLabelPill && n.getAttribute && n.getAttribute('data-filter-kind') === 'label' && n.getAttribute('data-filter-value') === '1') pendingLabelPill = n; });
    assert(pendingLabelPill !== null && pendingLabelPill.getAttribute('aria-pressed') === 'true', 'FM-CB-03: pending fl still applies after an unrelated quick toggle');
    const settledUrl = ctx.historyCalls[ctx.historyCalls.length - 1] || '';
    assert(/fl=1/.test(settledUrl) && /fq=recent/.test(settledUrl), 'FM-CB-03: both fl and fq survive settling, got ' + JSON.stringify(settledUrl));

    // AC-7: filtered-empty copy vs truly empty copy
    ctx = await open();
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'label' && n.getAttribute('data-filter-value') === '2') n.fire('click'); });
    await flush();
    let emptyText = null;
    walkAll(ctx.byId['plc-board'], (n) => { if (!emptyText && n.className && String(n.className).includes('plc-column__empty')) emptyText = n.textContent; });
    assert(emptyText === 'No cards match these filters.', 'FM-AW-01: filtered-empty copy, got ' + JSON.stringify(emptyText));
    ctx = await open();
    emptyText = null;
    walkAll(ctx.byId['plc-board'], (n) => { if (!emptyText && n.className && String(n.className).includes('plc-column__empty')) emptyText = n.textContent; });
    assert(emptyText === 'Drop a card here, or add one.', 'FM-CB-04: truly-empty copy, got ' + JSON.stringify(emptyText));
  }

  // ---------- FM-AW-02 card history ----------
  {
    const activityFixture = [
      { id: 5, verb: 'card_moved', actorUid: 'bob', actorName: 'Bob', payload: { fromColumnId: 8, toColumnId: 7, position: 2, revision: 3 }, createdAt: '2026-12-21 10:00:00' },
      { id: 4, verb: 'card_updated', actorUid: 'alice', actorName: 'Alice', payload: { fields: ['due_at', 'title', 'weird_field'], revision: 2 }, createdAt: '2026-12-21 09:30:00' },
      { id: 3, verb: 'card_assignees_changed', actorUid: 'alice', actorName: 'Alice', payload: { added: ['alice'], removed: ['ghost'] }, createdAt: '2026-12-21 09:00:00' },
      { id: 2, verb: 'comment_added', actorUid: 'alice', actorName: 'Alice', payload: { commentId: 9 }, createdAt: '2026-12-21 08:00:00' },
      { id: 1, verb: 'foo_bar', actorUid: 'carol', actorName: 'Carol', payload: { secret: 'x' }, createdAt: '2026-12-21 07:00:00' },
      { id: 0, verb: 'attachment_added', actorUid: 'bob', actorName: 'Bob', payload: { attachmentId: 3, displayName: 'report.pdf' }, createdAt: '2026-12-21 06:00:00' },
      { id: -1, verb: 'time_booked', actorUid: 'bob', actorName: 'Bob', payload: { projectId: 1, durationMinutes: 30, sourceKey: 'sk', pcTimeEntryId: 7 }, createdAt: '2026-12-21 05:00:00' },
      { id: -2, verb: 'wip_limit_breached', actorUid: 'bob', actorName: 'Bob', payload: { columnId: 7, limit: 2, count: 3 }, createdAt: '2026-12-21 04:00:00' },
    ];
    const openCardAndHistory = async (opts) => {
      const ctx = await boot([], [], { selected: [], cfg: null }, Object.assign({ board: twoCols() }, opts || {}));
      const card = findByAttr(ctx.byId['plc-board'], 'data-card-id', '42');
      card.fire('click');
      await flush();
      const body = ctx.dialogs[0].api.body;
      const details = findClass(body, 'plc-card-history');
      return { ctx, body, details };
    };

    const { ctx, body, details } = await openCardAndHistory({ activity: activityFixture });
    assert(details !== null && details.open !== true, 'FM-AW-02: History is collapsed when the card opens');
    assert(countCalls(ctx.apiCalls, '/cards/42/activity') === 0, 'FM-AW-02: no activity request before expanding');
    details.open = true; details.fire('toggle');
    await flush();
    assert(countCalls(ctx.apiCalls, '/cards/42/activity') === 1, 'FM-AW-02: expanding makes exactly one GET');
    const histBody = findClass(details, 'plc-card-history__body');
    const retention = findClass(details, 'plc-card-history__retention');
    assert(retention !== null && retention.hidden === false && retention.textContent === 'History is kept for 90 days.', 'FM-HX-01: retention hint after a loaded History');
    assert(histBody.contains(retention) === false, 'FM-HX-01: hint sits outside the live region');
    const text = histBody.textContent;
    assert(text.includes('Moved from Other to Col'), 'FM-AW-02: card_moved resolves column titles, got ' + JSON.stringify(text.slice(0, 300)));
    assert(text.includes('Updated: Due, Title, Weird field'), 'FM-AW-02: card_updated maps fields + humanizes unknown, got ' + JSON.stringify(text.slice(0, 300)));
    assert(text.includes('Added Alice') && text.includes('Removed ghost'), 'FM-AW-02: assignee names resolve, unknown uid stays verbatim');
    assert(text.includes('Foo bar') && !text.includes('foo_bar'), 'FM-AW-02: unknown verb humanized');
    assert(!text.includes('secret'), 'FM-AW-02: unknown-verb payload values never render');
    assert(text.includes('Bob') && text.includes('Carol'), 'FM-AW-02: actor display name rendered, not the uid');
    const iMoved = text.indexOf('Moved from'), iUpd = text.indexOf('Updated:'), iAss = text.indexOf('Added Alice');
    assert(iMoved >= 0 && iUpd > iMoved && iAss > iUpd, 'FM-AW-02: entries render newest first, got ' + JSON.stringify({ iMoved, iUpd, iAss }));
    assert(text.includes('Added attachment: report.pdf'), 'FM-AW-02: attachment detail');
    assert(text.includes('Booked 30 min'), 'FM-AW-02: time_booked detail');
    assert(text.includes('WIP limit exceeded (3/2)'), 'FM-AW-02: wip breach detail');
    assert(!text.includes('Commented'), 'FM-AW-02: comment events excluded from History');
    ['"sourceKey"', '"pcTimeEntryId"', '"fromColumnId"', '"payload"', 'sourceKey', 'pcTimeEntryId', 'fromColumnId'].forEach((m) => assert(!body.textContent.includes(m), 'FM-AW-02: forbidden payload marker not rendered: ' + m));
    // cached for the dialog lifetime: collapse + expand again → no second fetch
    details.open = false; details.fire('toggle');
    details.open = true; details.fire('toggle');
    await flush();
    assert(countCalls(ctx.apiCalls, '/cards/42/activity') === 1, 'FM-AW-02: a second expand does not refetch (cached)');

    // double expand while the first request is in flight → still one fetch
    const { ctx: ctxDouble, details: d2 } = await openCardAndHistory({ activity: activityFixture });
    d2.open = true; d2.fire('toggle'); d2.fire('toggle');
    await flush();
    assert(countCalls(ctxDouble.apiCalls, '/cards/42/activity') === 1, 'FM-AW-02: double expand does not double-fetch');

    // empty + error/retry
    let e = await openCardAndHistory({ activity: [] });
    e.details.open = true; e.details.fire('toggle'); await flush();
    assert(findClass(e.details, 'plc-card-history__body').textContent.includes('No changes yet.'), 'FM-AW-02: empty state');
    assert(findClass(e.details, 'plc-card-history__retention').hidden === false, 'FM-HX-01: retention hint after an empty History');
    let n = 0;
    e = await openCardAndHistory({ activity: () => { n += 1; return n === 1 ? Promise.reject(new Error('boom')) : Promise.resolve({ activity: [activityFixture[0]] }); } });
    e.details.open = true; e.details.fire('toggle'); await flush();
    const errHost = findClass(e.details, 'plc-card-history__body');
    assert(errHost.textContent.includes('Could not load history.'), 'FM-AW-02: error state');
    assert(findClass(e.details, 'plc-card-history__retention').hidden === true, 'FM-HX-01: retention hint hidden on error');
    findByText(errHost, 'Try again').fire('click');
    await flush();
    assert(n === 2 && errHost.textContent.includes('Moved from Other to Col'), 'FM-AW-02: Try again refetches and can succeed');

    // 200-cap hint
    const cap = Array.from({ length: 200 }, (_, i) => ({ id: i, verb: 'foo_bar', actorUid: 'a', actorName: 'A', payload: {}, createdAt: '2026-12-21 07:00:00' }));
    e = await openCardAndHistory({ activity: cap });
    e.details.open = true; e.details.fire('toggle'); await flush();
    assert(findClass(e.details, 'plc-card-history__body').textContent.includes('Showing the latest 200 changes.'), 'FM-AW-02: cap hint at 200 entries');

    // FM-IX-01: relative text for recent entries, absolute fallback kept for old ones.
    const recentActs = [
      { id: 9, verb: 'card_moved', actorUid: 'bob', actorName: 'Bob', payload: { fromColumnId: 7, toColumnId: 7 }, createdAt: localStamp(5000) },
      { id: 8, verb: 'card_updated', actorUid: 'bob', actorName: 'Bob', payload: { fields: ['title'] }, createdAt: localStamp(90 * 60000) },
      { id: 7, verb: 'card_created', actorUid: 'bob', actorName: 'Bob', payload: {}, createdAt: localStamp(8 * 86400000) },
    ];
    const rel = await openCardAndHistory({ activity: recentActs });
    rel.details.open = true; rel.details.fire('toggle'); await flush();
    const relBody = findClass(rel.details, 'plc-card-history__body');
    const relText = relBody.textContent;
    assert(relText.includes('just now'), 'FM-IX-01: <60s reads just now, got ' + JSON.stringify(relText));
    assert(relText.includes('1 hour ago'), 'FM-IX-01: 90min reads 1 hour ago, got ' + JSON.stringify(relText));
    assert(!relText.includes('days ago') && relText.includes(localStamp(8 * 86400000)), 'FM-IX-01: 8 days falls back to the absolute stamp, got ' + JSON.stringify(relText));
    const timeNodes = [];
    walkAll(relBody, (n) => { if (n.tagName === 'TIME') timeNodes.push(n); });
    assert(timeNodes.length === 3, 'FM-IX-01: one <time> per entry, got ' + timeNodes.length);
    assert(timeNodes[0].getAttribute('datetime') === localStamp(5000).replace(' ', 'T') && timeNodes[0].getAttribute('title') === localStamp(5000), 'FM-IX-01: datetime keeps the exact stamp and title the absolute one');

    // viewer still gets History (BQ-AW-2 recommendation)
    boardRole = 'viewer';
    const v = await openCardAndHistory({ activity: [] });
    assert(v.details !== null, 'FM-AW-02: viewer sees the History section');
    boardRole = 'owner';
  }

  // ---------- FM-CB-03 failure mode: replaceState throws ----------
  {
    const ctx = await boot([], [], { selected: [], cfg: null }, { historyThrows: true });
    let pill = null;
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (!pill && n.getAttribute && n.getAttribute('data-filter-kind') === 'due') pill = n; });
    const target = pill.getAttribute('data-filter-value');
    pill.fire('click');
    await flush();
    let pressed = null;
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'due' && n.getAttribute('data-filter-value') === target) pressed = n.getAttribute('aria-pressed'); });
    assert(pressed === 'true' && ctx.historyCalls.length === 0, 'FM-CB-03: a throwing replaceState keeps the filter in memory (pressed=' + pressed + ', historyCalls=' + ctx.historyCalls.length + ')');
  }

  // ---------- URL parsing hardening (adversarial) ----------
  {
    let ctx = await boot([], [], { selected: [], cfg: null }, { search: '?fa=__proto__' });
    await settle();
    const assigneeStates = [];
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'assignee') assigneeStates.push(n.getAttribute('aria-pressed')); });
    assert(assigneeStates.length > 0 && assigneeStates.every((v) => v !== 'true'), 'FM-CB-03: __proto__ is not a known assignee (prototype-safe pruning, ' + assigneeStates.length + ' pills)');
    assert(!/fa=/.test(ctx.historyCalls[ctx.historyCalls.length - 1] || ''), 'FM-CB-03: __proto__ pruned from the URL');
    ctx = await boot([], [], { selected: [], cfg: null }, { search: '?fq=mine,mine' });
    await settle();
    let quick = null;
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (!quick && n.getAttribute && n.getAttribute('data-filter-kind') === 'quick' && n.getAttribute('data-filter-value') === 'mine') quick = n; });
    quick.fire('click');
    await flush();
    const quickStates = [];
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'quick') quickStates.push([n.getAttribute('data-filter-value'), n.getAttribute('aria-pressed')]); });
    let pressedQuick = null;
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (n.getAttribute && n.getAttribute('data-filter-kind') === 'quick' && n.getAttribute('data-filter-value') === 'mine') pressedQuick = n.getAttribute('aria-pressed'); });
    assert(pressedQuick === 'false', 'FM-AW-01: duplicate URL values are deduped so one click clears the pill, got ' + pressedQuick + ' ' + JSON.stringify(quickStates));
  }

  // ---------- pins added by independent mutation review (2026-12-21) ----------
  {
    // FM-CB-02 AC-3: Escape returns focus to the trigger.
    boardRole = 'owner';
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: twoCols() });
    const trigger = findTrigger(ctx.byId['plc-board'], 7);
    trigger.focus();
    trigger.fire('click', { stopPropagation() {}, target: trigger });
    const menu = findById(ctx.byId['plc-board'], 'plc-column-menu-7');
    let firstItem = null;
    walkAll(menu, (n) => { if (!firstItem && n.tagName === 'BUTTON') firstItem = n; });
    firstItem.focus();
    (ctx.docHandlers.keydown || []).forEach((fn) => fn({ key: 'Escape', preventDefault() {}, stopPropagation() {} }));
    assert(ctx.sandbox.document.activeElement === trigger, 'FM-CB-02 AC-3: Escape returns focus from the menu item to the trigger');
  }

  {
    // FM-CB-03 AC-3: a stale fl id is pruned once labels load - it must never
    // empty the board (prune in applyUrlFiltersForLabels, not just later).
    const ctx = await boot([], [], { selected: [], cfg: null }, { search: '?fl=999' });
    await settle();
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '42') !== null, 'FM-CB-03 AC-3: a stale fl id does not hide the board');
    assert(!/fl=/.test(ctx.historyCalls[ctx.historyCalls.length - 1] || ''), 'FM-CB-03 AC-3: the stale fl id is removed from the URL');
  }

  {
    // AS-AW-2: updatedAt is parsed in its T-normalized form.
    boardRole = 'owner';
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: twoCols() });
    let recent = null;
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (!recent && n.getAttribute && n.getAttribute('data-filter-kind') === 'quick' && n.getAttribute('data-filter-value') === 'recent') recent = n; });
    recent.fire('click');
    await flush();
    assert(ctx.parsedDates.some((s) => /\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/.test(s)), 'AS-AW-2: updatedAt is parsed T-normalized, got ' + JSON.stringify(ctx.parsedDates.slice(0, 3)));
  }

  {
    // Due filter: "Next 7 days" includes a card due today.
    const today = localStamp(0).slice(0, 10);
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: { board: { id: 5, title: 'B', role: 'owner' }, columns: [{ id: 7, title: 'Col', wipCount: 1, cards: [{ id: 42, columnId: 7, title: 'Due today', revision: 1, position: 1024, assignees: [], labelIds: [], checklist: { done: 0, total: 0 }, updatedAt: localStamp(1000), dueAt: today + ' 00:00:00' }] }], shares: [] } });
    let week = null;
    walkAll(ctx.byId['plc-board-filters'], (n) => { if (!week && n.getAttribute && n.getAttribute('data-filter-kind') === 'due' && n.getAttribute('data-filter-value') === 'week') week = n; });
    week.fire('click');
    await flush();
    assert(findByAttr(ctx.byId['plc-board'], 'data-card-id', '42') !== null, 'FM-CB-03: Next 7 days includes a card due today');
  }

  {
    // FM-CB-01 AC-6: board load issues no card requests.
    boardRole = 'owner';
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: twoCols() });
    const paths = ctx.apiCalls.map((c) => c.path);
    assert(!paths.some((p) => p.startsWith('/cards/')), 'FM-CB-01 AC-6: board load issues no card requests, got ' + JSON.stringify(paths));
  }

  {
    // FM-CB-01 AC-4: Move dialog submit parses before:/after ids.
    boardRole = 'owner';
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: twoCols() });
    findByAttr(ctx.byId['plc-board'], 'data-card-id', '42').fire('click');
    await flush();
    findByText(ctx.dialogs[ctx.dialogs.length - 1].api.body, 'Move card').fire('click');
    await flush();
    const moveCfg = ctx.dialogs[ctx.dialogs.length - 1].cfg;
    const colSel = findById(moveCfg.body, 'plc-move-column');
    const posSel = findById(moveCfg.body, 'plc-move-position');
    colSel.value = '7';
    (ctx.docHandlers.change || []).forEach((fn) => fn({ target: colSel }));
    posSel.value = 'before:43';
    await moveCfg.onSubmit({ get: (k) => ({ columnId: '7', position: 'before:43' }[k]) }, { close() {} });
    await flush();
    const mv = ctx.apiCalls.filter((c) => c.path === '/cards/42/move' && c.opts && c.opts.method === 'POST')[0];
    assert(mv !== undefined && mv.opts.json.columnId === 7 && mv.opts.json.beforeCardId === 43 && mv.opts.json.afterCardId === null, 'FM-CB-01 AC-4: Move submit carries beforeCardId, not after, got ' + JSON.stringify(mv && mv.opts.json));
  }

  {
    // D-LANE-3: the post-PATCH revision threads into the assignees PUT.
    boardRole = 'owner';
    const picker = { selected: [{ id: 'alice', label: 'Alice' }], cfg: null };
    const ctx = await boot([], [], picker, { board: twoCols() });
    findByAttr(ctx.byId['plc-board'], 'data-card-id', '42').fire('click');
    await flush();
    findByText(ctx.dialogs[ctx.dialogs.length - 1].api.body, 'Edit card').fire('click');
    await flush();
    const editCfg = ctx.dialogs[ctx.dialogs.length - 1].cfg;
    picker.selected = [{ id: 'alice', label: 'Alice' }, { id: 'bob', label: 'Bob' }];
    await editCfg.onSubmit({ get: (k) => ({ title: 'Renamed card' }[k] || null) });
    await flush();
    const put = ctx.apiCalls.filter((c) => c.path === '/cards/42/assignees' && c.opts && c.opts.method === 'PUT')[0];
    assert(put !== undefined && put.opts.json.expectedRevision === 4, 'D-LANE-3: assignees PUT carries the post-PATCH revision 4, got ' + JSON.stringify(put && put.opts.json));
  }

  {
    // Archive asks for confirmation once and sends the CAS token.
    boardRole = 'owner';
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: twoCols() });
    findByAttr(ctx.byId['plc-board'], 'data-card-id', '42').fire('click');
    await flush();
    findByText(ctx.dialogs[ctx.dialogs.length - 1].api.body, 'Archive card').fire('click');
    await flush();
    assert(ctx.confirmCalls.length === 1, 'archive asks for confirmation exactly once, got ' + ctx.confirmCalls.length);
    const del = ctx.apiCalls.filter((c) => c.path === '/cards/42' && c.opts && c.opts.method === 'DELETE')[0];
    assert(del !== undefined && del.opts.json.expectedRevision === 3, 'archive DELETE carries expectedRevision=3, got ' + JSON.stringify(del && del.opts.json));
  }

  {
    // FM-CB-01 AC-5: the viewer's checkitem checkbox is disabled and PATCHes nothing.
    boardRole = 'viewer';
    const calls = [];
    const ctx = await boot(calls, [], { selected: [], cfg: null }, { board: twoCols() });
    findByAttr(ctx.byId['plc-board'], 'data-card-id', '42').fire('click');
    await flush();
    let cb = null;
    walkAll(ctx.dialogs[0].api.body, (n) => { if (!cb && n.tagName === 'INPUT' && n.getAttribute('type') === 'checkbox') cb = n; });
    assert(cb !== null && cb.disabled === true, 'FM-CB-01 AC-5: viewer checkitem checkbox is disabled');
    boardRole = 'owner';
  }

  {
    // FM-AW-02 AC-3/AC-4 adversarial: timestamp rendered; deleted column falls back.
    boardRole = 'owner';
    const ctx = await boot([], [], { selected: [], cfg: null }, { board: twoCols(), activity: [{ id: 1, verb: 'card_moved', actorUid: 'bob', actorName: 'Bob', payload: { fromColumnId: 999, toColumnId: 7 }, createdAt: '2026-12-21 10:00:00' }] });
    findByAttr(ctx.byId['plc-board'], 'data-card-id', '42').fire('click');
    await flush();
    const details = findClass(ctx.dialogs[0].api.body, 'plc-card-history');
    details.open = true;
    details.fire('toggle');
    await flush();
    const hist = findClass(details, 'plc-card-history__body');
    assert(hist.textContent.includes('Column #999'), 'FM-AW-02 AC-4: deleted column renders Column #<id>, got ' + JSON.stringify(hist.textContent.slice(0, 200)));
    let timeEl = null;
    walkAll(hist, (n) => { if (!timeEl && n.tagName === 'TIME') timeEl = n; });
    assert(timeEl !== null && timeEl.getAttribute('datetime') === '2026-12-21T10:00:00' && timeEl.textContent.length > 0, 'FM-AW-02 AC-3: history entry renders a localized timestamp');
  }
}

main().catch((e) => { process.stderr.write('HARNESS ERROR: ' + (e && e.stack || e) + '\n'); process.exit(1); });
