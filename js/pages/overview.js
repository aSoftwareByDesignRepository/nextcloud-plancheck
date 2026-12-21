(function () {
	'use strict';
	if (!window.PLC) return;
	var t = PLC.t, el = PLC.el;
	var $ = function (id) { return document.getElementById(id); };

	var params = new URLSearchParams(location.search);
	var view = params.get('view') || 'my';
	if (['my', 'person', 'boards'].indexOf(view) < 0) view = 'my';
	var personUid = params.get('personUid') || '';
	var windowDays = parseInt(params.get('windowDays') || '14', 10);
	if ([7, 14, 30].indexOf(windowDays) < 0) windowDays = 14;
	var boardIdParam = params.get('boardId') || '';
	var filter = params.get('filter') || 'all';
	var mode = params.get('mode') === 'horizon' ? 'horizon' : 'list';
	var current = null;
	var inflight = null;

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
		if (filter === 'overdue') return key === 'overdue';
		if (filter === 'due7') return key === 'due_today' || key === 'due_soon';
		if (filter === 'nodate') return key === 'no_date';
		return true;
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
		['my', 'person', 'boards'].forEach(function (v) {
			var link = $('plc-lens-' + v);
			if (link && v === view) link.setAttribute('aria-current', 'page'); else if (link) link.removeAttribute('aria-current');
		});
		renderStats(data);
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
	function load() {
		var loading = $('plc-overview-loading'); if (loading) loading.hidden = false;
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
	load();
})();
