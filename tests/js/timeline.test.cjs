'use strict';
/*
 * Timeline harness (js/pages/timeline.js): the pure scale model and the
 * rendered time-table DOM, executed in a VM with a fake DOM.
 * Run: node tests/js/timeline.test.cjs
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'pages', 'timeline.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) { failures += 1; process.stderr.write('FAIL: ' + msg + '\n'); }
}

class FakeEl {
	constructor(tag) {
		this.tagName = String(tag || 'div').toUpperCase();
		this.children = [];
		this.attrs = {};
		this.className = '';
		this._text = '';
		this._handlers = {};
		this.hidden = false;
	}
	appendChild(n) { this.children.push(n); return n; }
	setAttribute(k, v) { if (k === 'class') this.className = String(v); else this.attrs[k] = String(v); }
	getAttribute(k) { if (k === 'class') return this.className; return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; }
	addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); }
	fire(type) { (this._handlers[type] || []).forEach((fn) => fn({ preventDefault() {}, stopPropagation() {}, target: this })); }
	focus() { this.focused = true; }
	set innerHTML(v) { this.children = []; this._text = ''; }
	set textContent(v) { this._text = String(v === null || v === undefined ? '' : v); this.children = []; }
	get textContent() {
		if (this.children.length === 0) return this._text;
		return this.children.map((c) => (typeof c === 'string' ? c : c.textContent)).join('');
	}
}

function walkAll(node, fn) {
	fn(node);
	(node && node.children ? node.children : []).forEach((c) => { if (c && c.tagName) walkAll(c, fn); });
}
function findByClass(root, cls) {
	let hit = null;
	walkAll(root, (n) => { if (!hit && n.className && String(n.className).split(/\s+/).includes(cls)) hit = n; });
	return hit;
}
function findAllClass(root, cls) {
	const out = [];
	walkAll(root, (n) => { if (n.className && String(n.className).split(/\s+/).includes(cls)) out.push(n); });
	return out;
}

function makeTranslate() {
	return (text, vars) => {
		let out = String(text);
		if (Array.isArray(vars)) { let i = 0; out = out.replace(/%s/g, () => String(vars[i++])); }
		return out;
	};
}

async function boot(opts) {
	opts = opts || {};
	const timeline = new FakeEl('div');
	const loading = new FakeEl('div');
	const errorHost = new FakeEl('div');
	errorHost.hidden = true;
	const byId = { 'plc-timeline': timeline, 'plc-timeline-loading': loading, 'plc-timeline-error': errorHost };
	const apiCalls = [];
	let apiImpl = opts.api || (() => Promise.resolve({ lanes: [] }));
	const document = {
		getElementById: (id) => byId[id] || null,
		createElement: (tag) => new FakeEl(tag),
		createTextNode: (txt) => ({ textContent: String(txt) }),
	};
	const t = makeTranslate();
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
	const PLC = {
		t,
		n: (s, p, c) => (c === 1 ? s : p),
		el,
		fmtDate: (iso) => String(iso),
		appBase: () => '/index.php/apps/plancheck',
		api: (p, o) => { apiCalls.push({ path: p, opts: o }); return apiImpl(p, o); },
	};
	const location = { pathname: opts.pathname || '/index.php/apps/plancheck/boards/9/timeline', href: '' };
	const window = {
		PLC, innerWidth: opts.width || 1280,
		setTimeout: (fn, ms) => setTimeout(fn, ms), clearTimeout: (id) => clearTimeout(id),
	};
	const sandbox = { window, document, location, console, Date, Math, String, Number, Array, Object, JSON, isNaN, parseInt, parseFloat, AbortController, setTimeout, clearTimeout, PLC };
	sandbox.globalThis = sandbox;
	vm.createContext(sandbox);
	vm.runInContext(SRC, sandbox, { filename: 'timeline.js' });
	for (let i = 0; i < 8; i++) await new Promise((r) => setImmediate(r));
	return { timeline, loading, errorHost, sandbox, model: window.PLCTimelineModel, apiCalls, location, setApi: (fn) => { apiImpl = fn; } };
}

const flush = async () => { for (let i = 0; i < 8; i++) await new Promise((r) => setImmediate(r)); };
const DAY = 86400000;
const iso = (ms) => new Date(ms).toISOString().slice(0, 10) + ' 00:00:00';

async function suite() {
	// ---------- pure model ----------
	{
		const { model } = await boot();
		assert(model && typeof model.computeScale === 'function', 'model is exposed');

		const single = model.computeScale([{ start: Date.parse('2026-12-21T00:00:00'), end: Date.parse('2026-12-21T00:00:00') }], { minSpanDays: 7 });
		assert(Math.round(single.span / DAY) === 7, 'one one-day card gets a 7-day scale, got ' + (single.span / DAY));
		assert(single.left(single.min) === 0 && single.left(single.max) === 100, 'scale endpoints map to 0..100');
		assert(Math.abs(single.width(single.min, single.min + DAY) - 100 / 7) < 1e-9, 'a one-day range is 1/7 of a week scale');

		const reverse = model.cardRange({ startAt: '2026-12-24 00:00:00', dueAt: '2026-12-22 00:00:00' });
		assert(reverse.start < reverse.end, 'reversed dates are normalized');
		const dueOnly = model.cardRange({ dueAt: '2026-12-22 00:00:00' });
		assert(dueOnly.start === dueOnly.end, 'a due-only card is a point range');
		assert(model.cardRange({}) === null, 'an undated card has no range');

		assert(model.tickCount(320) === 2 && model.tickCount(600) === 3 && model.tickCount(800) === 4 && model.tickCount(1280) === 6, 'tick count adapts to width');

		const scale = model.computeScale([{ start: Date.parse('2026-12-20T00:00:00'), end: Date.parse('2026-12-27T00:00:00') }], { minSpanDays: 7 });
		const tk = model.ticks(scale, 3);
		assert(tk.length === 3 && tk[0].left === 0 && tk[2].left === 100, 'ticks span the scale edges');
		assert(tk[1].label === model.ymd(scale.min + scale.span / 2), 'middle tick is the midpoint date');

		assert(model.todayLeft(scale, Date.parse('2026-12-22T10:00:00')) !== null, 'today inside the range renders');
		assert(model.todayLeft(scale, Date.parse('2027-01-10T10:00:00')) === null, 'today outside the range is omitted');

		assert(model.overdue({ dueAt: '2026-12-20 00:00:00' }, Date.parse('2026-12-21T10:00:00')) === true, 'yesterday is overdue');
		assert(model.overdue({ dueAt: '2026-12-21 09:00:00' }, Date.parse('2026-12-21T10:00:00')) === false, 'due today is not overdue');
		assert(model.overdue({}, Date.now()) === false, 'no due date is never overdue');
	}

	// ---------- empty state ----------
	{
		const { timeline } = await boot({ api: () => Promise.resolve({ lanes: [{ column: { id: 1, title: 'To do' }, cards: [] }] }) });
		const empty = findByClass(timeline, 'plc-empty-state');
		assert(empty !== null, 'no dated cards renders the empty state');
		assert(empty.textContent.includes('No cards with dates yet.'), 'empty state names the reason, got ' + empty.textContent);
		const link = findByClass(timeline, 'plc-btn--primary');
		assert(link && link.getAttribute('href') === '/index.php/apps/plancheck/boards/9', 'empty state offers a primary way back to the board');
	}

	// ---------- rendered rows ----------
	{
		const lanes = [
			{ column: { id: 1, title: 'To do' }, cards: [
				{ id: 11, title: 'Ship it', startAt: '2026-12-20 00:00:00', dueAt: '2026-12-24 00:00:00' },
				{ id: 12, title: 'No date' },
			] },
			{ column: { id: 2, title: 'Done' }, cards: [] },
			{ column: { id: 3, title: 'Doing' }, cards: [
				{ id: 13, title: 'Late thing', dueAt: '2020-01-01 00:00:00' },
			] },
		];
		const { timeline, model } = await boot({ api: () => Promise.resolve({ lanes }) });
		const rows = findAllClass(timeline, 'plc-timeline__row');
		assert(rows.length === 2, 'one row per dated card, empty lane dropped, got ' + rows.length);
		const laneTitles = findAllClass(timeline, 'plc-timeline__lane-title').map((n) => n.textContent);
		assert(laneTitles.join(',') === 'To do,Doing', 'only lanes with dated cards render, got ' + laneTitles.join(','));
		assert(rows[0].getAttribute('aria-label').includes('Ship it') && rows[0].getAttribute('aria-label').startsWith('Open:'), 'row is a named open-card control, got ' + rows[0].getAttribute('aria-label'));
		const late = rows.filter((r) => r.className.includes('plc-timeline__row--overdue'));
		assert(late.length === 1 && late[0].textContent.includes('Overdue'), 'overdue is a row state with visible text, not colour alone');
		const fills = findAllClass(timeline, 'plc-timeline__track-fill');
		const lefts = fills.map((f) => parseFloat(/left:([\d.]+)%/.exec(f.getAttribute('style'))[1]));
		assert(fills.length === 2 && Math.min(...lefts) === 0, 'the earliest card starts at 0% and every track shares the scale, got ' + fills.map((f) => f.getAttribute('style')).join(' | '));
		assert(fills.every((f) => /width:[\d.]+%/.test(f.getAttribute('style'))), 'every fill carries a computed width');
		assert(findByClass(timeline, 'plc-timeline__axis') !== null, 'the axis renders');
		assert(findAllClass(timeline, 'plc-timeline__tick').length === 6, '1280px gets six ticks');
		assert(findByClass(timeline, 'plc-timeline__summary').textContent.includes(' – '), 'summary states the visible range');
		assert(model !== undefined, 'model still exposed while rendering');
	}

	// ---------- 320px tick count ----------
	{
		const { timeline } = await boot({ width: 320, api: () => Promise.resolve({ lanes: [{ column: { id: 1, title: 'C' }, cards: [{ id: 1, title: 'A', dueAt: '2026-12-21 00:00:00' }] }] }) });
		assert(findAllClass(timeline, 'plc-timeline__tick').length === 2, '320px gets two ticks so labels never collide');
	}

	// ---------- error + retry ----------
	{
		let calls = 0;
		const ctx = await boot({ api: () => { calls += 1; return calls === 1 ? Promise.reject(Object.assign(new Error('boom'), { code: 'SERVER_ERROR' })) : Promise.resolve({ lanes: [] }); } });
		assert(ctx.errorHost.hidden === false, 'a failed load shows the error host');
		const box = findByClass(ctx.errorHost, 'plc-callout--danger');
		assert(box !== null && box.getAttribute('role') === 'alert', 'error is an alert callout');
		const retry = findByClass(ctx.errorHost, 'plc-btn--secondary');
		assert(retry !== null && retry.textContent === 'Try again', 'error offers Try again');
		retry.fire('click');
		await flush();
		assert(calls === 2, 'Try again re-runs the request');
		assert(ctx.errorHost.hidden === true, 'a successful retry clears the error');
	}
}

suite().then(() => {
	if (failures) { process.stderr.write('timeline: ' + failures + ' FAILURE(S)\n'); process.exit(1); }
	process.stdout.write('timeline: ALL PASS\n');
}).catch((e) => { console.error(e); process.exit(1); });
