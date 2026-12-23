(function () {
	'use strict';
	if (!window.PLC) return;
	var t = PLC.t, el = PLC.el;
	var $ = function (id) { return document.getElementById(id); };

	var params = new URLSearchParams(location.search);
	var view = params.get('view') || 'my';
	if (['my', 'person', 'boards', 'progress', 'what-changed'].indexOf(view) < 0) view = 'my';
	var personUid = params.get('personUid') || '';
	var windowDays = parseInt(params.get('windowDays') || '14', 10);
	if ([7, 14, 30].indexOf(windowDays) < 0) windowDays = 14;
	var boardIdParam = params.get('boardId') || '';
	var filter = params.get('filter') || 'all';
	var mode = params.get('mode') === 'horizon' ? 'horizon' : 'list';
	var current = null;
	var inflight = null;
	/* S6 (FM-SV-02): applied saved view - due buckets map to signals, every
	   unmappable category is named in the status line, never silently dropped. */
	var appliedViewSignals = null, appliedViewName = '', appliedViewUnavailable = [], overviewViews = null;

	var SIGNAL_LABELS = {
		overdue: ['danger', 'Overdue'],
		due_today: ['danger', 'Due today'],
		due_soon: ['warn', 'Due soon'],
		starting: ['info', 'Starting soon'],
		stale: ['warn', 'Not updated recently'],
		almost_done: ['success', 'Almost done'],
		over_estimate: ['warn', 'Over estimate'],
		unassigned: ['neutral', 'Unassigned'],
		no_date: ['neutral', 'No due date']
	};
	var GROUP_LABELS = {
		overdue: 'Overdue',
		due_today: 'Due today',
		due_soon: 'Next 7 days',
		later: 'Later',
		no_date: 'No date'
	};
	var LINK_APPS = {
		projectcheck: 'ProjectCheck',
		ticketcheck: 'TicketCheck',
		customercheck: 'CustomerCheck'
	};

	function boardUrl(id) { return PLC.appBase() + '/boards/' + id; }
	function cardUrl(c) { return boardUrl(c.boardId) + '#card-' + c.id; }
	function qs(extra) {
		var p = new URLSearchParams();
		p.set('view', view);
		if (view === 'person' && personUid) p.set('personUid', personUid);
		p.set('windowDays', String(windowDays));
		if (boardIdParam) p.set('boardId', boardIdParam);
		if (extra) Object.keys(extra).forEach(function (k) { p.set(k, extra[k]); });
		return p.toString();
	}
	function setUrl() {
		var p = new URLSearchParams(qs());
		if (filter !== 'all') p.set('filter', filter);
		if (mode === 'horizon') p.set('mode', 'horizon');
		try { history.replaceState(null, '', location.pathname + '?' + p.toString()); } catch (e) { /* noop */ }
	}

	function signalChips(c) {
		var host = el('span', { class: 'plc-badge-row plc-overview-chips' });
		var ids = Array.isArray(c.signals) ? c.signals : [];
		ids.slice(0, 3).forEach(function (id) {
			var def = SIGNAL_LABELS[id];
			if (def) host.appendChild(PLC.badge(def[0], t(def[1])));
		});
		if (ids.length > 3) {
			// AC-7.3: the "+N more" chip must list the remaining signals as
			// text (title for sighted hover, sr-only text for screen readers).
			var rest = ids.slice(3).map(function (id) { return SIGNAL_LABELS[id] ? t(SIGNAL_LABELS[id][1]) : id; }).join(', ');
			var moreBadge = PLC.badge('neutral', '+' + (ids.length - 3) + ' ' + t('more'));
			moreBadge.setAttribute('title', rest);
			host.appendChild(moreBadge);
			host.appendChild(el('span', { class: 'plc-sr-only', text: ' (' + rest + ')' }));
		}
		return host;
	}
	function linkChips(c) {
		var host = el('span', { class: 'plc-badge-row plc-overview-chips' });
		(Array.isArray(c.links) ? c.links : []).forEach(function (l) {
			var app = LINK_APPS[l.targetApp] || l.targetApp;
			var text = app + ' #' + l.targetId;
			if (!l.available) text += ' — ' + t('Unavailable');
			host.appendChild(PLC.badge('neutral', text));
		});
		if (c.linksOverflow > 0) host.appendChild(PLC.badge('neutral', '+' + c.linksOverflow + ' ' + t('more')));
		return host;
	}
	function cardRow(c) {
		var parts = [el('a', { class: 'plc-attention-link plc-overview-card-title', href: cardUrl(c), text: c.title || '' })];
		var meta = [];
		if (c.boardTitle) meta.push(c.boardTitle);
		if (c.columnTitle) meta.push(c.columnTitle);
		if (meta.length) parts.push(el('span', { class: 'plc-attention-board', text: meta.join(' · ') }));
		var dates = [];
		if (c.dueAt) dates.push(t('Due') + ' ' + PLC.fmtDate(c.dueAt));
		if (c.startAt) dates.push(t('Start') + ' ' + PLC.fmtDate(c.startAt));
		if (!c.dueAt && !c.startAt) dates.push(t('No due date'));
		parts.push(el('span', { class: 'plc-attention-due', text: dates.join(' · ') }));
		var extra = [];
		if (c.checklist && c.checklist.total > 0) extra.push(c.checklist.done + '/' + c.checklist.total);
		if (c.estMinutes !== null && c.estMinutes !== undefined) {
			extra.push(t('Estimate') + ' ' + c.estMinutes + ' ' + t('min') + ' · ' + t('Booked') + ' ' + (c.bookedMinutes || 0) + ' ' + t('min'));
		}
		if (Array.isArray(c.assignees) && c.assignees.length) {
			var shown = c.assignees.slice(0, 2).join(', ');
			if (c.assignees.length > 2) shown += ' +' + (c.assignees.length - 2);
			extra.push(shown);
		}
		if (extra.length) parts.push(el('span', { class: 'plc-overview-meta', text: extra.join(' · ') }));
		parts.push(signalChips(c));
		parts.push(linkChips(c));
		return el('li', { class: 'plc-attention-item plc-overview-row' }, parts);
	}

	function groupVisible(key) {
		if (filter === 'overdue' && key !== 'overdue') return false;
		if (filter === 'due7' && key !== 'due_today' && key !== 'due_soon') return false;
		if (filter === 'nodate' && key !== 'no_date') return false;
		if (appliedViewSignals !== null && appliedViewSignals.indexOf(key) < 0) return false;
		return true;
	}
	function uniqueList(a) { return a.filter(function (v, i) { return a.indexOf(v) === i; }); }
	function dueToSignals(due) {
		var out = [];
		(due || []).forEach(function (b) {
			if (b === 'overdue') out.push('overdue');
			else if (b === 'today') out.push('due_today');
			else if (b === 'week') { out.push('due_soon'); out.push('due_today'); }
			else if (b === 'none') out.push('no_date');
		});
		return uniqueList(out);
	}
	function applyOverviewView(v) {
		var f = (v && v.filter) || {};
		var signals = dueToSignals(f.due);
		appliedViewSignals = signals.length ? signals : null;
		appliedViewName = v && v.name ? v.name : '';
		appliedViewUnavailable = [];
		(f.quick || []).forEach(function (q) {
			if (q === 'mine') return; // the my-tasks scope already satisfies it
			appliedViewUnavailable.push(q === 'recent' ? t('Recently updated') : q === 'blocked' ? t('Blocked') : String(q));
		});
		if (f.q) appliedViewUnavailable.push(t('Search'));
		if ((f.labels || []).length) appliedViewUnavailable.push(t('Labels'));
		if ((f.assignees || []).length) appliedViewUnavailable.push(t('Assignees'));
		renderOverviewViews();
		if (current) renderGroups(current);
	}
	function renderOverviewViews() {
		var host = $('plc-overview-views');
		if (!host) return;
		host.innerHTML = '';
		if (overviewViews === null) { host.appendChild(el('p', { class: 'plc-hint', text: t('Loading…') })); return; }
		var det = el('details', { class: 'plc-details' });
		det.appendChild(el('summary', { class: 'plc-card-detail__disclosure-summary', text: t('Views') }));
		var body = el('div', { class: 'plc-card-detail__disclosure-body' });
		var globals = overviewViews.filter(function (v) { return v.boardId === null || v.boardId === undefined; });
		if (!globals.length) body.appendChild(el('p', { class: 'plc-hint', text: t('No saved views yet.') }));
		globals.forEach(function (v) {
			var btn = el('button', { type: 'button', class: 'plc-btn plc-btn--tertiary' + (appliedViewName === v.name ? ' plc-saved-views__active' : ''), text: v.name, 'aria-pressed': String(appliedViewName === v.name) });
			btn.addEventListener('click', function () { applyOverviewView(v); });
			body.appendChild(el('div', { class: 'plc-saved-views__row' }, [btn]));
		});
		det.appendChild(body);
		host.appendChild(det);
		if (appliedViewName) {
			var line = t('View: %s', [appliedViewName]);
			if (appliedViewUnavailable.length) line += ' · ' + t('Not available here: %s', [appliedViewUnavailable.join(', ')]);
			host.appendChild(el('p', { class: 'plc-hint', text: line }));
		}
	}
	function loadOverviewViews() {
		if (!$('plc-overview-views')) return;
		renderOverviewViews();
		PLC.api('/saved-views').then(function (d) { overviewViews = Array.isArray(d.views) ? d.views : []; renderOverviewViews(); }).catch(function () { overviewViews = []; renderOverviewViews(); });
	}
	function renderGroups(data) {
		var host = $('plc-overview-groups');
		host.innerHTML = '';
		var visible = 0;
		(Array.isArray(data.groups) ? data.groups : []).forEach(function (g) {
			if (!groupVisible(g.key)) return;
			visible += (g.cards || []).length;
			var sec = el('section', { class: 'plc-dashboard-section', 'aria-labelledby': 'plc-overview-group-' + g.key + '-heading' });
			var head = el('div', { class: 'plc-list-head' }, [
				el('h3', { class: 'plc-list-head__title', id: 'plc-overview-group-' + g.key + '-heading', text: t(GROUP_LABELS[g.key] || g.key) }),
				el('span', { class: 'plc-list-head__count', text: String(g.count) })
			]);
			sec.appendChild(head);
			var list = el('ul', { class: 'plc-attention-list plc-list--plain', id: 'plc-overview-group-' + g.key });
			(g.cards || []).forEach(function (c) { list.appendChild(cardRow(c)); });
			sec.appendChild(list);
			host.appendChild(sec);
		});
		var countEl = $('plc-overview-filter-count');
		if (countEl) countEl.textContent = visible + ' ' + t('shown');
		return visible;
	}
	function renderHorizon(data) {
		var host = $('plc-overview-horizon');
		host.innerHTML = '';
		var days = Array.isArray(data.horizon) ? data.horizon : [];
		if (!days.length) {
			host.appendChild(el('p', { class: 'plc-hint', text: t('Nothing is scheduled in this window.') }));
			return;
		}
		days.forEach(function (d) {
			var label = d.key === 'overdue' ? t('Overdue') : PLC.fmtDate(d.date);
			var sec = el('section', { class: 'plc-dashboard-section', 'aria-labelledby': 'plc-overview-day-' + String(d.key).replace(/[^a-zA-Z0-9-]/g, '') + '-heading' });
			sec.appendChild(el('div', { class: 'plc-list-head' }, [
				el('h3', { class: 'plc-list-head__title', id: 'plc-overview-day-' + String(d.key).replace(/[^a-zA-Z0-9-]/g, '') + '-heading', text: label }),
				el('span', { class: 'plc-list-head__count', text: d.count + ' ' + t(d.count === 1 ? 'card' : 'cards') })
			]));
			var list = el('ul', { class: 'plc-attention-list plc-list--plain' });
			(d.cards || []).forEach(function (c) { list.appendChild(cardRow(c)); });
			sec.appendChild(list);
			host.appendChild(sec);
		});
	}
	function tile(label, value, href, mod) {
		var inner = [
			el('span', { class: 'plc-stat-tile__label', text: label }),
			el('span', { class: 'plc-stat-tile__value', text: String(value) })
		];
		if (href) return el('a', { class: 'plc-stat-tile' + (mod ? ' plc-stat-tile--' + mod : ''), href: href }, inner);
		return el('div', { class: 'plc-stat-tile' + (mod ? ' plc-stat-tile--' + mod : '') }, inner);
	}
	function renderStats(data) {
		var host = $('plc-overview-stats');
		host.innerHTML = '';
		var totals = data.totals || {};
		var drill = view === 'person' && personUid;
		var generic = view === 'boards' || (view === 'person' && !personUid);
		host.appendChild(tile((drill || generic) ? t('Active') : t('Mine active'), totals.active || 0, '#plc-overview-groups', 'primary'));
		host.appendChild(tile(t('Overdue'), totals.overdue || 0, '#plc-overview-group-overdue', 'danger'));
		host.appendChild(tile(t('Due 7 days'), totals.dueSoon || 0, '#plc-overview-group-due_today', 'warning'));
		host.appendChild(tile(t('No date'), totals.noDate || 0, '#plc-overview-group-no_date', ''));
	}
	/* S5 (FM-SG-02): blocked signal fed by the same role-scoped overview payload. */
	function renderBlocked(data) {
		var section = $('plc-overview-blocked-section');
		if (!section) return;
		var list = $('plc-overview-blocked');
		var items = Array.isArray(data.blockedCards) ? data.blockedCards : [];
		list.innerHTML = '';
		items.forEach(function (c) {
			var href = PLC.appBase() + '/boards/' + c.boardId + '#card-' + c.cardId;
			var meta = (c.boardTitle || '') + (c.blockedReason ? ' · ' + c.blockedReason : '');
			list.appendChild(el('li', { class: 'plc-attention-item' }, [
				el('a', { class: 'plc-attention-link', href: href, text: c.title || '' }),
				el('span', { class: 'plc-attention-due', text: meta })
			]));
		});
		var count = $('plc-overview-blocked-count');
		if (count) count.textContent = String(data.blockedCount || 0);
		var empty = $('plc-overview-blocked-empty');
		if (empty) empty.hidden = items.length > 0;
		section.hidden = false;
	}
	/* S6 (FM-SV-03): manager progress table (boards where I am owner/manager). */
	function renderProgress(data) {
		var section = $('plc-overview-progress-section');
		if (!section) return;
		var body = $('plc-overview-progress-body');
		var rows = Array.isArray(data.progress) ? data.progress : [];
		body.innerHTML = '';
		rows.forEach(function (r) {
			var board = el('a', { class: 'plc-attention-link', href: boardUrl(r.boardId), text: r.title || '' });
			var bar = el('div', { class: 'plc-card-detail__progress', role: 'progressbar', 'aria-label': t('Progress'), 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(r.donePercent || 0) }, [
				el('div', { class: 'plc-card-detail__progress-fill' })
			]);
			bar.children[0].style.width = (r.donePercent || 0) + '%';
			body.appendChild(el('tr', {}, [
				el('td', {}, [board]),
				el('td', { text: r.done + '/' + r.cards }),
				el('td', {}, [bar, el('span', { class: 'plc-hint', text: ' ' + (r.donePercent || 0) + '%' })]),
				el('td', { text: String(r.overdue || 0) }),
				el('td', { text: String(r.blocked || 0) }),
				el('td', { text: String(r.wipBreaches || 0) })
			]));
		});
		var count = $('plc-overview-progress-count');
		if (count) count.textContent = String(rows.length);
		var empty = $('plc-overview-progress-empty');
		if (empty) empty.hidden = rows.length > 0;
		section.hidden = false;
	}
	function minutesText(p) {
		if (p.estMinutesSum === undefined) return '';
		return ' · ' + t('Estimate') + ' ' + p.estMinutesSum + ' ' + t('min') + ' · ' + t('Booked') + ' ' + (p.bookedMinutesSum || 0) + ' ' + t('min');
	}
	function renderPeople(data) {
		var list = $('plc-overview-people');
		var section = $('plc-overview-people-section');
		var people = Array.isArray(data.people) ? data.people : [];
		list.innerHTML = '';
		if (!people.length) {
			list.appendChild(el('li', { class: 'plc-hint', text: t('No one is assigned to active cards on your boards.') }));
		}
		people.forEach(function (p) {
			var href = '?view=person&personUid=' + encodeURIComponent(p.uid);
			var counts = p.active + ' ' + t('active') + ' · ' + p.overdue + ' ' + t('overdue') + ' · ' + p.dueSoon + ' ' + t('due soon') + ' · ' + p.noDate + ' ' + t('no date') + minutesText(p);
			var parts = [
				el('a', { class: 'plc-attention-link', href: href, text: p.displayName || p.uid }),
				el('span', { class: 'plc-attention-due', text: counts })
			];
			if (p.overload) parts.push(PLC.badge('warn', t('Overload') + ' · ' + p.active));
			list.appendChild(el('li', { class: 'plc-attention-item' }, parts));
		});
		var countEl = $('plc-overview-people-count');
		if (countEl) countEl.textContent = String(data.peopleTotal || people.length);
		var more = $('plc-overview-people-more');
		var extra = (data.peopleTotal || people.length) - people.length;
		if (extra > 0) {
			more.textContent = '+' + extra + ' ' + t(extra === 1 ? 'more person' : 'more people');
			more.hidden = false;
		} else more.hidden = true;
		section.hidden = false;
	}
	function renderBoards(data) {
		var list = $('plc-overview-boards');
		var section = $('plc-overview-boards-section');
		list.innerHTML = '';
		(Array.isArray(data.boards) ? data.boards : []).forEach(function (b) {
			var counts = b.active + ' ' + t('active') + ' · ' + b.overdue + ' ' + t('overdue') + ' · ' + b.dueSoon + ' ' + t('due soon');
			if (Object.prototype.hasOwnProperty.call(b, 'unassigned')) counts += ' · ' + b.unassigned + ' ' + t('unassigned');
			counts += minutesText(b);
			var parts = [
				el('a', { class: 'plc-attention-link', href: boardUrl(b.boardId), text: b.title || '' }),
				el('span', { class: 'plc-attention-due', text: counts })
			];
			if (b.role) {
				var roleLabels = { owner: 'Owner', editor: 'Editor', manager: 'Manager', viewer: 'Viewer' };
				parts.push(PLC.badge('neutral', t(roleLabels[b.role] || b.role)));
			}
			(Array.isArray(b.wipBreaches) ? b.wipBreaches : []).forEach(function (col) {
				parts.push(PLC.badge('warn', t('WIP limit exceeded') + ': ' + col));
			});
			list.appendChild(el('li', { class: 'plc-attention-item' }, parts));
		});
		var countEl = $('plc-overview-boards-count');
		if (countEl) countEl.textContent = String((data.boards || []).length);
		var arch = $('plc-overview-archived');
		if (data.archivedBoardsHidden > 0) {
			arch.innerHTML = '';
			arch.appendChild(el('span', { text: data.archivedBoardsHidden + ' ' + t(data.archivedBoardsHidden === 1 ? 'archived board hidden' : 'archived boards hidden') + ' ' }));
			arch.appendChild(el('a', { href: PLC.appBase() + '/dashboard', text: t('Dashboard') }));
			arch.hidden = false;
		} else arch.hidden = true;
		section.hidden = false;
	}
	function renderPersonHead(data) {
		var host = $('plc-overview-person-head');
		if (!(view === 'person' && personUid && data.person)) { host.hidden = true; host.innerHTML = ''; return; }
		var p = data.person;
		var parts = [el('span', { class: 'plc-list-head__title', text: (p.displayName || p.uid) + ' — ' + t('tasks') })];
		if (p.overload) parts.push(PLC.badge('warn', t('Overload') + ' · ' + p.active));
		host.innerHTML = '';
		host.appendChild(el('div', { class: 'plc-list-head' }, parts));
		host.hidden = false;
	}
	function renderPills() {
		var host = $('plc-overview-filter-pills');
		host.innerHTML = '';
		[['all', 'All'], ['overdue', 'Overdue'], ['due7', 'Due 7 days'], ['nodate', 'No date']].forEach(function (def) {
			var btn = el('button', {
				type: 'button', class: 'plc-filter', 'aria-pressed': String(filter === def[0]),
				text: t(def[1]),
				onclick: function () { filter = def[0]; renderPills(); setUrl(); if (current) renderGroups(current); }
			});
			host.appendChild(btn);
		});
		var winHost = $('plc-overview-window-pills');
		if (winHost) {
			Array.prototype.forEach.call(winHost.querySelectorAll('[data-window]'), function (btn) {
				btn.setAttribute('aria-pressed', String(parseInt(btn.getAttribute('data-window'), 10) === windowDays));
			});
		}
	}
	function setMode(next) {
		mode = next;
		$('plc-mode-list').setAttribute('aria-pressed', String(mode === 'list'));
		$('plc-mode-horizon').setAttribute('aria-pressed', String(mode === 'horizon'));
		$('plc-overview-window-pills').hidden = mode !== 'horizon';
		$('plc-overview-groups').hidden = mode !== 'list';
		$('plc-overview-horizon').hidden = mode !== 'horizon';
		$('plc-overview-filters').hidden = mode !== 'list' || view === 'boards' || (view === 'person' && !personUid);
		setUrl();
	}
	function renderError(e) {
		var loading = $('plc-overview-loading'); if (loading) loading.hidden = true;
		var host = $('plc-overview-error');
		host.innerHTML = '';
		var msg = (e && e.message) ? String(e.message) : t('Something went wrong.');
		var box = el('div', { class: 'plc-callout plc-callout--danger', role: 'alert', tabindex: '-1' }, [
			el('p', { class: 'plc-callout__title', text: t('Could not load your tasks') }),
			el('p', { text: msg })
		]);
		box.appendChild(el('button', { type: 'button', class: 'plc-btn plc-btn--secondary', text: t('Try again'), onclick: function () { load(); } }));
		host.appendChild(box);
		host.hidden = false;
		try { box.focus({ preventScroll: true }); } catch (err) { box.focus(); }
	}
	function render(data) {
		current = data;
		var loading = $('plc-overview-loading'); if (loading) loading.hidden = true;
		var err = $('plc-overview-error'); if (err) { err.hidden = true; err.innerHTML = ''; }
		var zero = $('plc-overview-zero');
		var empty = $('plc-overview-empty');
		var main = $('plc-overview-main');
		if ((data.boardCount || 0) === 0) {
			zero.hidden = false; empty.hidden = true; main.hidden = true;
			return;
		}
		if (view === 'my' && (data.totalMatching || 0) === 0) {
			zero.hidden = true; empty.hidden = false; main.hidden = true;
			return;
		}
		zero.hidden = true; empty.hidden = true; main.hidden = false;
		['my', 'person', 'boards', 'progress', 'what-changed'].forEach(function (v) {
			var link = $('plc-lens-' + v);
			if (link && v === view) link.setAttribute('aria-current', 'page'); else if (link) link.removeAttribute('aria-current');
		});
		var isProgress = view === 'progress';
		var progressSection = $('plc-overview-progress-section');
		if (progressSection) progressSection.hidden = !isProgress;
		if (isProgress) { renderProgress(data); var groupsHost = $('plc-overview-groups'); if (groupsHost) groupsHost.hidden = true; var horizonHost = $('plc-overview-horizon'); if (horizonHost) horizonHost.hidden = true; return; }
		var groupsHost2 = $('plc-overview-groups'); if (groupsHost2) groupsHost2.hidden = false;
		renderStats(data);
		renderBlocked(data);
		renderPersonHead(data);
		var isPeopleList = view === 'person' && !personUid;
		var isBoards = view === 'boards';
		$('plc-overview-people-section').hidden = !isPeopleList;
		$('plc-overview-boards-section').hidden = !isBoards;
		$('plc-overview-filters').hidden = isPeopleList || isBoards;
		$('plc-overview-mode-row').hidden = isPeopleList || isBoards;
		if (isPeopleList) renderPeople(data);
		if (isBoards) renderBoards(data);
		renderGroups(data);
		renderHorizon(data);
		setMode(mode);
		var trunc = $('plc-overview-truncated');
		if (!isPeopleList && !isBoards && data.truncated) {
			trunc.textContent = t('Showing first 200 of %s — open the board to narrow down', [data.totalMatching]);
			trunc.hidden = false;
		} else trunc.hidden = true;
		var upd = $('plc-overview-updated');
		if (upd && data.generatedAt) upd.textContent = t('Updated') + ' ' + PLC.fmtDateTime(data.generatedAt);
	}
	/* S7 (FM-PV-02): the what-changed lens is its own keyset feed. */
	var wcCursor = null, wcEntries = [], wcLoading = false;
	function loadWhatChanged(more) {
		if (wcLoading) return;
		wcLoading = true;
		var loading = $('plc-overview-loading'); if (loading && !more) loading.hidden = false;
		var err = $('plc-overview-what-changed-error'); if (err) { err.hidden = true; }
		var moreBtn = $('plc-overview-what-changed-more'); if (moreBtn) moreBtn.disabled = true;
		var params = new URLSearchParams(); params.set('limit', '25');
		if (more && wcCursor !== null) params.set('before', String(wcCursor));
		PLC.api('/what-changed?' + params.toString()).then(function (d) {
			var entries = Array.isArray(d.entries) ? d.entries : [];
			wcEntries = more ? wcEntries.concat(entries) : entries;
			wcCursor = (d.nextCursor === null || d.nextCursor === undefined) ? null : d.nextCursor;
			if (loading) loading.hidden = true;
			var main = $('plc-overview-main'); if (main) main.hidden = false;
			var sec = $('plc-overview-what-changed-section'); if (sec) sec.hidden = false;
			var groups = $('plc-overview-groups'); if (groups) groups.hidden = true;
			renderWhatChanged();
			if (moreBtn) { moreBtn.hidden = wcCursor === null; moreBtn.disabled = false; }
		}).catch(function () {
			if (err) { err.textContent = t('Could not load changes.'); err.hidden = false; }
			if (moreBtn) moreBtn.disabled = false;
		}).then(function () { wcLoading = false; });
	}
	function renderWhatChanged() {
		var host = $('plc-overview-what-changed'); if (!host) return;
		host.innerHTML = '';
		var count = $('plc-overview-what-changed-count'); if (count) count.textContent = String(wcEntries.length);
		var empty = $('plc-overview-what-changed-empty'); if (empty) empty.hidden = wcEntries.length > 0;
		var lastDay = null;
		wcEntries.forEach(function (e) {
			var day = String(e.createdAt || '').slice(0, 10);
			if (day !== lastDay) { lastDay = day; host.appendChild(el('h4', { class: 'plc-list-head__title', text: PLC.fmtDate(day) })); }
			var href = PLC.appBase() + '/boards/' + e.boardId + (e.cardId ? '#card-' + e.cardId : '');
			host.appendChild(el('div', { class: 'plc-attention-item' }, [
				el('a', { class: 'plc-attention-link', href: href, text: e.cardTitle || e.boardTitle || '' }),
				el('span', { class: 'plc-attention-due', text: e.actorName + ' · ' + e.boardTitle + ' · ' + String(e.createdAt || '').slice(11, 16) })
			]));
		});
	}
	function load() {
		var loading = $('plc-overview-loading'); if (loading) loading.hidden = false;
		if (view === 'what-changed') { loadWhatChanged(false); return; }
		inflight = PLC.api('/overview?' + qs()).then(function (data) {
			renderPills();
			render(data);
		}).catch(function (e) { renderError(e); });
		return inflight;
	}
	var listBtn = $('plc-mode-list');
	var horizonBtn = $('plc-mode-horizon');
	if (listBtn) listBtn.addEventListener('click', function () { setMode('list'); });
	if (horizonBtn) horizonBtn.addEventListener('click', function () { setMode('horizon'); });
	var winHost = $('plc-overview-window-pills');
	if (winHost) {
		Array.prototype.forEach.call(winHost.querySelectorAll('[data-window]'), function (btn) {
			btn.addEventListener('click', function () {
				windowDays = parseInt(btn.getAttribute('data-window'), 10) || 14;
				setUrl();
				load();
			});
		});
	}
	loadOverviewViews();
	var wcMore = $('plc-overview-what-changed-more');
	if (wcMore) wcMore.addEventListener('click', function () { loadWhatChanged(true); });
	load();
})();
