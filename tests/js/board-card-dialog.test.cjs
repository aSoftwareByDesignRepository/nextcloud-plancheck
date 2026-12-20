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
  setAttribute(k, v) { this.attributes[k] = String(v); }
  getAttribute(k) { return k in this.attributes ? this.attributes[k] : null; }
  removeAttribute(k) { delete this.attributes[k]; }
  appendChild(c) { if (c && c.tagName !== undefined) c.parentNode = this; this.children.push(c); if (this.tagName === 'SELECT' && c && c.tagName === 'OPTION' && c.getAttribute && c.getAttribute('selected') !== null) this.value = c.getAttribute('value'); return c; }
  addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); }
  removeEventListener() {}
  fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn(ev || { preventDefault() {}, stopPropagation() {}, target: this })); }
  scrollIntoView() {}
  focus() {}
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
    comments: [{ authorUid: 'bob', body: 'hi' }],
    links: [], attachments: [], role: 'owner', bridgeAvailable: false, ticketAvailable: false,
  },
};

async function boot(apiCalls, dialogs, pickerState) {
  const byId = {};
  IDS.forEach((id) => { const e = new FakeEl('div'); e.id = id; byId[id] = e; });
  const documentStub = {
    getElementById: (id) => byId[id] || null,
    querySelector: (sel) => {
      if (!sel.startsWith('#')) return null;
      const id = sel.slice(1);
      if (byId[id]) return byId[id];
      let hit = null;
      if (byId['plc-board']) walkAll(byId['plc-board'], (n) => { if (!hit && n.id === id) hit = n; });
      dialogs.forEach((d) => walkAll(d.api.body, (n) => { if (!hit && n.id === id) hit = n; }));
      return hit;
    },
    createElement: (tag) => new FakeEl(tag),
    createTextNode: (txt) => ({ textContent: String(txt) }),
    addEventListener() {},
    activeElement: null,
    title: '',
  };
  const api = (path, opts) => {
    apiCalls.push({ path, opts });
    const m = (opts && opts.method) || 'GET';
    if (path === '/boards/5/labels') return Promise.resolve({ labels: [{ id: 1, title: 'Bug', colorKey: 'red' }] });
    if (path === '/boards/5/cards' && m === 'POST') return Promise.resolve({ card: { id: 44, columnId: opts.json.columnId, title: opts.json.title, revision: 1 } });
    if (path === '/boards/5/activity?limit=50') return Promise.resolve({ activity: [] });
    if (path === '/boards/5/guest-tokens') return Promise.resolve({ licensed: false });
    if (path === '/boards/5' && m === 'GET') return Promise.resolve(Object.assign({}, boardFixture, { board: Object.assign({}, boardFixture.board, { role: boardRole }) }));
    if (path === '/cards/42' && m === 'GET') return Promise.resolve({ card: Object.assign({}, cardFixture.card, { role: boardRole }) });
    if (path === '/cards/42' && m === 'DELETE') return Promise.resolve({ archived: true });
    if (path === '/cards/42/restore' && m === 'POST') return Promise.resolve({ card: Object.assign({}, cardFixture.card, { role: boardRole }) });
    if (path === '/cards/42' && m === 'PATCH') {
      const upd = Object.assign({}, cardFixture.card, opts.json || {}, { revision: (opts.json && opts.json.expectedRevision ? opts.json.expectedRevision : 3) + 1 });
      return Promise.resolve({ card: upd });
    }
    if (path === '/cards/42/assignees' && m === 'PUT') return Promise.resolve({ card: Object.assign({}, cardFixture.card, { revision: 4, assignees: opts.json.assignees }) });
    if (path === '/cards/42/labels' && m === 'PUT') return Promise.resolve({ card: Object.assign({}, cardFixture.card, { revision: 4, labelIds: opts.json.labelIds }) });
    if (path.indexOf('/cards/42/checkitems/') === 0) return Promise.resolve({ checkitem: { id: 9, isDone: true } });
    if (path === '/cards/42/comments' && m === 'POST') return Promise.resolve({ comment: { id: 1 } });
    return Promise.resolve({});
  };
  const PLC = {
    t: (s, vars) => {
      let i = 0;
      return String(s).replace(/%s/g, () => String(Array.isArray(vars) ? vars[i++] : vars));
    },
    el: makeEl,
    api,
    appBase: () => 'https://example.test/index.php/apps/plancheck',
    handleError(e) { throw e; },
    debounce: (fn) => fn,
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
      return api2;
    },
    confirmDialog: () => Promise.resolve(true),
    inputDialog: () => Promise.resolve(null),
    toast() {},
    busyGuard: () => ({ tryStart: () => true, end() {} }),
  };
  const sandbox = {
    window: null,
    document: documentStub,
    PLC,
    location: { pathname: '/index.php/apps/plancheck/boards/5', search: '', hash: '', href: '' },
    history: { replaceState() {} },
    URL, URLSearchParams, AbortController, console, FormData,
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
  return byId;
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
  const byId = await boot(apiCalls, dialogs, pickerState);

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

  // close the detail dialog → next openCard opens a fresh one
  cardApi.close();
  cardNode.fire('click');
  await flush();
  assert(dialogs.length === 3, 'after close, next open creates a new dialog, got ' + dialogs.length);

  // --- Move dialog: a bare confirm must not silently reorder the card.
  // Card A is first in its column, so "At start" (before Card B) is its
  // current place and must be preselected.
  const moveBtn = findByText(byId['plc-board'], 'Move');
  assert(moveBtn !== null, 'Move button rendered on the card');
  moveBtn.fire('click');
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
  const viewerById = await boot([], viewerDialogs, { selected: [], cfg: null });
  assert(viewerById['plc-add-column-btn'].hidden === true, 'viewer does not see Add column (server requires manager)');
  const viewerCard = findByAttr(viewerById['plc-board'], 'data-card-id', '42');
  viewerCard.fire('click');
  await flush();
  const viewerBody = viewerDialogs[0].api.body;
  assert(findByText(viewerBody, 'Edit card') === null, 'viewer card dialog hides Edit card');
  assert(findByText(viewerBody, 'Move card') === null, 'viewer card dialog hides Move card');

  if (failures === 0) process.stdout.write('board-card-dialog.test.cjs: ALL PASS\n');
  process.exit(failures ? 1 : 0);
}

main().catch((e) => { process.stderr.write('HARNESS ERROR: ' + (e && e.stack || e) + '\n'); process.exit(1); });
