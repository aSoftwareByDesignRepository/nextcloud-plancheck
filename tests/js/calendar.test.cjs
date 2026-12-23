'use strict';
/*
 * Calendar harness (js/pages/calendar.js): the month-grid model and the
 * rendered projection, executed in a VM with a fake DOM.
 * Run: node tests/js/calendar.test.cjs
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'pages', 'calendar.js'), 'utf8');

let failures = 0;
function assert(cond, msg) { if (!cond) { failures += 1; process.stderr.write('FAIL: ' + msg + '\n'); } }

class FakeEl {
	constructor(tag) { this.tagName = String(tag || 'div').toUpperCase(); this.children = []; this.attrs = {}; this.className = ''; this._text = ''; this._handlers = {}; this.hidden = false; }
	appendChild(n) { this.children.push(n); return n; }
	setAttribute(k, v) { if (k === 'class') this.className = String(v); else this.attrs[k] = String(v); }
	getAttribute(k) { if (k === 'class') return this.className; return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; }
	addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); }
	fire(type) { (this._handlers[type] || []).forEach((fn) => fn({ preventDefault() {}, stopPropagation() {}, target: this })); }
	focus() { this.focused = true; }
	set innerHTML(v) { this.children = []; this._text = ''; }
	set textContent(v) { this._text = String(v === null || v === undefined ? '' : v); this.children = []; }
	get textContent() { return this.children.length ? this.children.map((c) => (typeof c === 'string' ? c : c.textContent)).join('') : this._text; }
}

function walkAll(node, fn) { fn(node); (node && node.children ? node.children : []).forEach((c) => { if (c && c.tagName) walkAll(c, fn); }); }
function findAllTag(root, tag) { const out = []; walkAll(root, (n) => { if (n.tagName === tag) out.push(n); }); return out; }

async function boot(opts) {
	opts = opts || {};
	const byId = {};
	['plc-calendar', 'plc-calendar-loading', 'plc-calendar-error', 'plc-calendar-undated-section', 'plc-calendar-undated', 'plc-cal-prev', 'plc-cal-next', 'plc-cal-today', 'plc-calendar-caption'].forEach((id) => { byId[id] = new FakeEl('div'); });
	byId['plc-calendar-undated-section'].hidden = true;
	const document = {
		getElementById: (id) => byId[id] || null,
		createElement: (tag) => new FakeEl(tag),
		createTextNode: (txt) => ({ textContent: String(txt) }),
	};
	const t = (s, vars) => {
		let out = String(s); let i = 0;
		if (Array.isArray(vars)) out = out.replace(/%s/g, () => String(vars[i++]));
		return out;
	};
	const el = (tag, attrs, children) => {
		const n = new FakeEl(tag);
		Object.keys(attrs || {}).forEach((k) => {
			const v = attrs[k];
			if (v === null || v === undefined || v === false) return;
			if (k === 'class') n.className = v;
			else if (k === 'text') n.textContent = v;
			else if (k.slice(0, 2) === 'on' && typeof v === 'function') n.addEventListener(k.slice(2).toLowerCase(), v);
			else n.setAttribute(k, v === true ? '' : v);
		});
		(children || []).forEach((c) => { if (c) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
		return n;
	};
	const apiCalls = [];
	const PLC = {
		t, el, fmtDate: (iso) => String(iso), appBase: () => '/index.php/apps/plancheck',
		api: (p, o) => { apiCalls.push({ path: p, opts: o }); return (opts.api || (() => Promise.resolve({ columns: [] })))(p, o); },
	};
	const location = { pathname: '/index.php/apps/plancheck/boards/9/calendar' };
	const window = { PLC };
	const sandbox = { window, document, location, console, Date, Math, String, Number, Array, Object, JSON, isNaN, parseInt, parseFloat, setTimeout, clearTimeout, PLC };
	sandbox.globalThis = sandbox;
	vm.createContext(sandbox);
	vm.runInContext(SRC, sandbox, { filename: 'calendar.js' });
	for (let i = 0; i < 8; i++) await new Promise((r) => setImmediate(r));
	return { byId, sandbox, model: window.PLCCalendarModel, apiCalls };
}

async function suite() {
	// ---------- pure month-grid model ----------
	const ctx = await boot({ api: () => Promise.resolve({ columns: [] }) });
	const model = ctx.model;
	assert(model && typeof model.monthGrid === 'function', 'monthGrid is exported');
	const dec = model.monthGrid(2026, 11, [
		{ id: 1, title: 'Due in Dec', dueAt: '2026-12-28 15:00:00' },
		{ id: 2, title: 'First day', dueAt: '2026-12-01 00:00:00' },
		{ id: 3, title: 'November', dueAt: '2026-11-30 23:59:59' },
		{ id: 4, title: 'Undated' },
		{ id: 5, title: 'Invalid', dueAt: 'not-a-date' },
	]);
	// 2026-12-01 is a Tuesday → Monday-first grid starts with one empty cell.
	assert(dec[0][0] === null, 'Dec 2026 starts with a leading empty cell');
	assert(dec[0][1] && dec[0][1].day === 1, 'Dec 1 lands in the second cell');
	const allCells = dec.reduce((a, w) => a.concat(w), []);
	const dayOf = (id) => allCells.filter((c) => c && c.cards.some((x) => x.id === id)).map((c) => c.day);
	assert(JSON.stringify(dayOf(1)) === '[28]', 'a due date maps to its calendar day, got ' + JSON.stringify(dayOf(1)));
	assert(JSON.stringify(dayOf(2)) === '[1]', 'the first of the month is not shifted by its time component');
	assert(dayOf(3).length === 0, 'a November card is not projected into December');
	assert(dayOf(4).length === 0 && dayOf(5).length === 0, 'undated and invalid cards stay out of the grid');
	assert(dec.length === 5, 'December 2026 fits five Monday-first weeks, got ' + dec.length);
	assert(model.ymd(Date.parse('2026-12-28T00:00:00')) === '2026-12-28', 'ymd key');
	assert(model.parseDay('') === null && model.parseDay(null) === null, 'missing due is null');

	// ---------- rendered projection ----------
	const renderCtx = await boot({
		api: () => Promise.resolve({ columns: [{ title: 'To do', cards: [
			{ id: 42, title: 'Dated card', dueAt: '2026-12-15 00:00:00', columnTitle: 'To do' },
			{ id: 43, title: 'Undated card', dueAt: null, columnTitle: 'To do' },
		] }] }),
	});
	const host = renderCtx.byId['plc-calendar'];
	const tables = findAllTag(host, 'TABLE');
	assert(tables.length === 1, 'calendar renders one month table, got ' + tables.length);
	const links = findAllTag(host, 'A');
	assert(links.some((a) => a.getAttribute('href') === '/index.php/apps/plancheck/boards/9#card-42'), 'dated card links to the board deep link');
	assert(renderCtx.byId['plc-calendar-undated-section'].hidden === false, 'undated section shown');
	const undatedLinks = findAllTag(renderCtx.byId['plc-calendar-undated'], 'A');
	assert(undatedLinks.length === 1 && undatedLinks[0].getAttribute('href').endsWith('#card-43'), 'undated card listed separately, got ' + undatedLinks.length);

	// month navigation re-renders without leaving the page
	const caption = renderCtx.byId['plc-calendar-caption'];
	const before = caption.textContent;
	renderCtx.byId['plc-cal-next'].fire('click');
	assert(caption.textContent !== before && caption.textContent !== '', 'Next month re-renders the caption');
	renderCtx.byId['plc-cal-today'].fire('click');
	assert(caption.textContent === before, 'Today returns to the current month');

	// empty month state
	const emptyCtx = await boot({ api: () => Promise.resolve({ columns: [{ title: 'C', cards: [{ id: 7, title: 'Undated', dueAt: null }] }] }) });
	const hints = [];
	walkAll(emptyCtx.byId['plc-calendar'], (n) => { if (n.className && String(n.className).includes('plc-hint')) hints.push(n.textContent); });
	assert(hints.some((h) => h === 'No cards with a due date this month.'), 'empty month message, got ' + JSON.stringify(hints));
}

suite().then(() => {
	if (failures === 0) process.stdout.write('calendar.test.cjs: ALL PASS\n');
	process.exit(failures ? 1 : 0);
});
