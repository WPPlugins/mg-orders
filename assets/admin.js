/* MG Orders – admin page: board (drag and drop), quick view, pick list, list bulk actions, FAQ search. */
(function () {
	'use strict';

	var D = window.mgomsOrdersData || {};
	var T = D.i18n || {};
	var changed = false;

	/* ---------------------------------------------------------------- helpers */

	function fmt(s) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(s || '').replace(/%(\d+\$)?[sd]/g, function (m, pos) {
			var v = pos ? args[parseInt(pos, 10) - 1] : args[i++];
			return v === undefined ? '' : String(v);
		});
	}

	function post(action, data) {
		var body = new FormData();
		body.append('action', 'mgoms_orders_' + action);
		body.append('_ajax_nonce', D.nonce);
		Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
		return fetch(D.ajax, { method: 'POST', body: body, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (r) {
				if (!r || !r.success) {
					throw new Error(r && r.data && r.data.message ? r.data.message : T.error);
				}
				return r.data;
			});
	}

	function el(tag, attrs, children) {
		var e = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') { e.textContent = attrs[k]; } else if (k === 'class') { e.className = attrs[k]; } else { e.setAttribute(k, attrs[k]); }
		});
		(children || []).forEach(function (c) { if (c) { e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
		return e;
	}

	var toastBox = document.querySelector('[data-mgoms-orders-toast]');
	function toast(text, undo) {
		if (!toastBox) { return; }
		toastBox.textContent = text + ' ';
		if (undo) {
			var b = el('button', { type: 'button', class: 'button-link', text: T.undo });
			b.addEventListener('click', function () { toastBox.textContent = ''; undo(); });
			toastBox.appendChild(b);
		}
	}

	/* ---------------------------------------------------------------- status change (board and quick view) */

	var board = document.querySelector('[data-mgoms-orders-board]');

	function updateCounts() {
		if (!board) { return; }
		board.querySelectorAll('[data-mgoms-orders-column]').forEach(function (col) {
			var count = col.querySelector('[data-mgoms-orders-count]');
			var before = parseInt(count.getAttribute('data-base') || count.textContent, 10) || 0;
			if (!count.hasAttribute('data-base')) { count.setAttribute('data-base', before); count.setAttribute('data-cards', col.querySelectorAll('[data-mgoms-orders-card]').length); }
			var diff = col.querySelectorAll('[data-mgoms-orders-card]').length - parseInt(count.getAttribute('data-cards'), 10);
			count.textContent = Math.max(0, parseInt(count.getAttribute('data-base'), 10) + diff);
		});
	}
	if (board) { updateCounts(); }

	/** Preview first; when WooCommerce would e-mail the customer, ask. Resolves with the change or null. */
	function changeStatus(id, status, skipConfirm) {
		return post('status', { id: id, status: status, dry_run: 1 }).then(function (r) {
			var c = r.changes[0];
			if (!skipConfirm && c.emails && c.emails.length && !window.confirm(fmt(T.confirmEmails, c.number, c.from_label, c.to_label, c.emails.join(', ')))) {
				return null;
			}
			return post('status', { id: id, status: status }).then(function (done) {
				changed = true;
				return done.changes[0];
			});
		});
	}

	function moveCard(id, status) {
		if (!board) { return; }
		var card = board.querySelector('[data-mgoms-orders-card="' + id + '"]');
		var col = board.querySelector('[data-mgoms-orders-column="' + status + '"] [data-mgoms-orders-cards]');
		if (card && col) {
			col.insertBefore(card, col.firstChild);
			card.classList.toggle('is-overdue', false);
		} else if (card) {
			card.parentNode.removeChild(card); // Status without a column on the board.
		}
		var empty = board.querySelectorAll('.mgoms-orders-column-empty');
		empty.forEach(function (p) { p.hidden = !!p.parentNode.querySelector('[data-mgoms-orders-card]'); });
		updateCounts();
	}

	function applyStatus(id, status, skipConfirm) {
		return changeStatus(id, status, skipConfirm).then(function (c) {
			if (!c) { return null; }
			moveCard(id, c.to);
			toast(fmt(T.moved, c.number, c.to_label), function () {
				applyStatus(id, c.from).then(function () { if (drawerId === id) { openView(id); } }).catch(function (e) { window.alert(e.message); });
			});
			return c;
		});
	}

	if (board) {
		var dragged = null;
		board.addEventListener('dragstart', function (e) {
			var card = e.target.closest && e.target.closest('[data-mgoms-orders-card]');
			if (!card) { return; }
			dragged = card;
			card.classList.add('is-dragging');
			e.dataTransfer.effectAllowed = 'move';
			e.dataTransfer.setData('text/plain', card.getAttribute('data-mgoms-orders-card'));
		});
		board.addEventListener('dragend', function () {
			if (dragged) { dragged.classList.remove('is-dragging'); }
			board.querySelectorAll('.is-over').forEach(function (c) { c.classList.remove('is-over'); });
		});
		board.addEventListener('dragover', function (e) {
			var col = e.target.closest && e.target.closest('[data-mgoms-orders-column]');
			if (!col || !dragged) { return; }
			e.preventDefault();
			board.querySelectorAll('.is-over').forEach(function (c) { if (c !== col) { c.classList.remove('is-over'); } });
			col.classList.add('is-over');
		});
		board.addEventListener('drop', function (e) {
			var col = e.target.closest && e.target.closest('[data-mgoms-orders-column]');
			if (!col || !dragged) { return; }
			e.preventDefault();
			col.classList.remove('is-over');
			var card = dragged;
			dragged = null;
			var to = col.getAttribute('data-mgoms-orders-column');
			if (card.closest('[data-mgoms-orders-column]') === col) { return; }
			card.classList.add('is-busy');
			applyStatus(card.getAttribute('data-mgoms-orders-card'), to)
				.catch(function (err) { window.alert(err.message); })
				.then(function () { card.classList.remove('is-busy'); });
		});
		board.addEventListener('change', function (e) {
			if (e.target.matches('[data-mgoms-orders-column-all]')) {
				e.target.closest('[data-mgoms-orders-column]').querySelectorAll('[data-mgoms-orders-pick]').forEach(function (c) { c.checked = e.target.checked; });
			}
		});
	}

	/* ---------------------------------------------------------------- pick list */

	function openPickList(ids) {
		if (!ids.length) { window.alert(T.chooseOrders); return; }
		window.open(D.pickUrl + '&ids=' + ids.join(','), '_blank', 'noopener');
	}
	function openSlips(ids) {
		if (!ids.length) { window.alert(T.chooseOrders); return; }
		window.open(D.slipUrl + '&ids=' + ids.join(','), '_blank', 'noopener');
	}
	var slipButton = document.querySelector('[data-mgoms-orders-slip-selected]');
	if (slipButton) {
		slipButton.addEventListener('click', function () {
			openSlips(Array.prototype.map.call(document.querySelectorAll('[data-mgoms-orders-pick]:checked'), function (c) { return c.value; }));
		});
	}
	var pickButton = document.querySelector('[data-mgoms-orders-pick-selected]');
	if (pickButton) {
		pickButton.addEventListener('click', function () {
			openPickList(Array.prototype.map.call(document.querySelectorAll('[data-mgoms-orders-pick]:checked'), function (c) { return c.value; }));
		});
	}

	/* ---------------------------------------------------------------- quick view */

	var drawer = document.querySelector('[data-mgoms-orders-drawer]');
	var drawerId = null;

	function closeView() {
		if (!drawer) { return; }
		drawer.hidden = true;
		drawerId = null;
		if (changed && !board) { window.location.reload(); } // The list shows the new status after a reload.
	}

	function section(title, children) {
		return el('section', { class: 'mgoms-orders-drawer-section' }, [el('h3', { text: title })].concat(children));
	}

	function lines(arr) {
		return el('p', {}, (arr || []).reduce(function (out, line, i) {
			if (i) { out.push(el('br')); }
			out.push(line);
			return out;
		}, []));
	}

	function renderView(o) {
		drawer.textContent = '';
		var head = el('header', { class: 'mgoms-orders-drawer-head' }, [
			el('h2', { text: T.order + ' #' + o.number }),
			el('button', { type: 'button', class: 'button-link mgoms-orders-drawer-close', 'aria-label': T.close, text: '×' })
		]);
		head.querySelector('button').addEventListener('click', closeView);
		drawer.appendChild(head);
		drawer.appendChild(el('p', { class: 'mgoms-orders-drawer-sub' }, [
			o.date + ' · ',
			el('span', { class: 'mgoms-orders-source mgoms-orders-source-' + (o.source || 'unknown'), text: o.source_label }),
			o.overdue ? ' ' : '',
			o.overdue ? el('span', { class: 'mgoms-orders-tag is-warn', text: T.overdue }) : null,
			' ',
			el('a', { href: o.edit_url, text: T.open })
		]));

		/* status */
		var select = el('select', { 'aria-label': T.status });
		Object.keys(D.statuses).forEach(function (k) {
			var opt = el('option', { value: k, text: D.statuses[k] });
			if (k === o.status) { opt.selected = true; }
			select.appendChild(opt);
		});
		var statusBtn = el('button', { type: 'button', class: 'button button-primary', text: T.saveStatus });
		statusBtn.addEventListener('click', function () {
			if (select.value === o.status) { return; }
			statusBtn.disabled = true;
			applyStatus(o.id, select.value).then(function (c) {
				if (c) { openView(o.id); } else { statusBtn.disabled = false; select.value = o.status; }
			}).catch(function (e) { window.alert(e.message); statusBtn.disabled = false; });
		});
		drawer.appendChild(section(T.status, [el('div', { class: 'mgoms-orders-drawer-row' }, [select, statusBtn])]));

		/* products */
		var rows = o.items.map(function (it) {
			var codes = [it.location ? T.location + ': ' + it.location : '', it.sku ? 'SKU ' + it.sku : '', it.ean ? 'EAN ' + it.ean : ''].filter(Boolean).join(' · ');
			return el('tr', {}, [
				el('td', { class: 'mgoms-orders-num', text: String(it.qty) }),
				el('td', {}, [it.name, codes ? el('small', { text: codes }) : null]),
				el('td', { class: 'mgoms-orders-num', text: it.total })
			]);
		});
		rows.push(el('tr', { class: 'mgoms-orders-total' }, [el('td'), el('td', { text: T.total }), el('td', { class: 'mgoms-orders-num', text: o.total })]));
		drawer.appendChild(section(T.products, [el('table', { class: 'mgoms-orders-items' }, [
			el('thead', {}, [el('tr', {}, [el('th', { class: 'mgoms-orders-num', text: T.qty }), el('th', { text: T.products }), el('th', { class: 'mgoms-orders-num', text: T.total })])]),
			el('tbody', {}, rows)
		])]));

		/* customer */
		var contact = [o.customer, o.email, o.phone].filter(Boolean);
		drawer.appendChild(section(T.customer, [
			lines(contact),
			el('h4', { text: T.billing }), lines(o.billing),
			el('h4', { text: T.shipping }), o.shipping.length ? lines(o.shipping) : el('p', { text: T.sameAddress }),
			o.note ? el('h4', { text: T.customerNote }) : null,
			o.note ? el('p', { class: 'mgoms-orders-customer-note', text: o.note }) : null
		]));
		drawer.appendChild(section(T.payment + ' · ' + T.delivery, [
			el('p', { text: (o.payment || '—') + ' (' + (o.paid ? T.paid : T.notPaid) + ')' }),
			el('p', { text: o.methods.join(', ') || '—' })
		]));

		/* shipments of shipping plugins (Furgonetka, InPost, Apaczka…) and "Ship in …" links */
		if ((o.shipments && o.shipments.length) || (o.send && o.send.length)) {
			var shipList = (o.shipments || []).map(function (s) {
				return el('li', {}, [
					(s.carrier ? s.carrier + ' ' : ''),
					s.url ? el('a', { href: s.url, target: '_blank', rel: 'noopener', text: s.number }) : s.number,
					s.status_label ? el('span', { class: 'mgoms-orders-tag', text: s.status_label }) : null,
					s.source_label && s.source_label !== s.carrier ? el('small', { text: ' ' + T.from + ' ' + s.source_label }) : null
				]);
			});
			var sendBtns = (o.send || []).map(function (l) {
				return el('a', { class: 'button', href: l.url, text: T.shipIn.replace('%s', l.label) });
			});
			drawer.appendChild(section(T.shipments, [
				shipList.length ? el('ul', { class: 'mgoms-orders-shipments' }, shipList) : null,
				sendBtns.length ? el('p', { class: 'mgoms-orders-drawer-row' }, sendBtns) : null,
				sendBtns.length ? el('p', { class: 'mgoms-orders-admin-muted', text: T.shipHint }) : null
			]));
		}

		/* tracking */
		var t = o.tracking || {};
		var carrier = el('select', { 'aria-label': T.carrier });
		D.carriers.forEach(function (c) {
			var opt = el('option', { value: c.id, text: c.label });
			if (c.id === t.carrier) { opt.selected = true; }
			carrier.appendChild(opt);
		});
		var number = el('input', { type: 'text', value: t.number || '', 'aria-label': T.tracking, placeholder: T.tracking, maxlength: '64' });
		var url = el('input', { type: 'url', value: t.carrier === 'other' ? (t.url || '') : '', 'aria-label': T.trackingUrl, placeholder: T.trackingUrl });
		var showUrl = function () {
			var c = D.carriers.filter(function (x) { return x.id === carrier.value; })[0];
			url.hidden = !(c && c.custom);
		};
		carrier.addEventListener('change', showUrl);
		showUrl();
		var trackBtn = el('button', { type: 'button', class: 'button', text: T.saveTracking });
		trackBtn.addEventListener('click', function () {
			trackBtn.disabled = true;
			post('tracking', { id: o.id, carrier: carrier.value, number: number.value, url: url.hidden ? '' : url.value })
				.then(function (fresh) { changed = true; renderView(fresh); toast(T.saved); })
				.catch(function (e) { window.alert(e.message); trackBtn.disabled = false; });
		});
		var current = t.number ? el('p', {}, [t.label + ' ', t.url ? el('a', { href: t.url, target: '_blank', rel: 'noopener', text: t.number }) : t.number]) : null;
		drawer.appendChild(section(T.tracking, [current, el('div', { class: 'mgoms-orders-drawer-row' }, [carrier, number]), url, trackBtn, el('p', { class: 'mgoms-orders-admin-muted', text: T.trackingHint })]));

		/* notes */
		var noteText = el('textarea', { rows: '3', 'aria-label': T.addNote });
		var noteCustomer = el('input', { type: 'checkbox' });
		var noteBtn = el('button', { type: 'button', class: 'button', text: T.addNote });
		noteBtn.addEventListener('click', function () {
			noteBtn.disabled = true;
			post('note', { id: o.id, note: noteText.value, customer: noteCustomer.checked ? 1 : '' })
				.then(function (fresh) { renderView(fresh); toast(T.saved); })
				.catch(function (e) { window.alert(e.message); noteBtn.disabled = false; });
		});
		var list = o.notes.length ? el('ul', { class: 'mgoms-orders-notes' }, o.notes.map(function (n) {
			return el('li', { class: n.customer ? 'is-customer' : '' }, [
				el('p', { text: n.text }),
				el('small', { text: n.date + (n.author ? ' · ' + n.author : '') + (n.customer ? ' · ' + T.toCustomer : '') })
			]);
		})) : el('p', { class: 'mgoms-orders-admin-muted', text: T.noNotes });
		drawer.appendChild(section(T.notes, [
			noteText,
			el('label', { class: 'mgoms-orders-check' }, [noteCustomer, ' ' + T.forCustomer]),
			noteBtn,
			list
		]));

		/* history (MG Orders log) */
		var hist = (o.history || []).length ? el('ul', { class: 'mgoms-orders-notes mgoms-orders-history' }, o.history.map(function (h) {
			return el('li', {}, [
				el('p', {}, [el('strong', { text: h.type + ': ' }), h.text]),
				el('small', { text: h.date + ' · ' + h.who })
			]);
		})) : el('p', { class: 'mgoms-orders-admin-muted', text: T.noHistory });
		drawer.appendChild(section(T.history, [hist, el('p', {}, [el('a', { href: D.logUrl + '&order=' + encodeURIComponent(o.id), text: T.fullHistory })])]));

		var pick = el('button', { type: 'button', class: 'button', text: T.pickOne });
		pick.addEventListener('click', function () { openPickList([o.id]); });
		var slip = el('button', { type: 'button', class: 'button', text: T.slipOne });
		slip.addEventListener('click', function () { openSlips([o.id]); });
		var packLink = el('a', { class: 'button button-primary', href: D.packUrl + '&order=' + encodeURIComponent(o.id), text: T.packOne });
		drawer.appendChild(el('p', { class: 'mgoms-orders-drawer-foot' }, [packLink, ' ', slip, ' ', pick]));
	}

	function openView(id) {
		if (!drawer) { return; }
		drawerId = id;
		drawer.hidden = false;
		drawer.textContent = T.loading;
		post('view', { id: id }).then(function (o) {
			if (drawerId === id) { renderView(o); drawer.focus(); }
		}).catch(function (e) { drawer.textContent = e.message; });
	}

	if (drawer) {
		drawer.setAttribute('tabindex', '-1');
		document.addEventListener('click', function (e) {
			var link = e.target.closest && e.target.closest('[data-mgoms-orders-view]');
			if (!link || e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) { return; }
			e.preventDefault();
			openView(link.getAttribute('data-mgoms-orders-view'));
		});
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && !drawer.hidden) { closeView(); }
		});
	}

	/* ---------------------------------------------------------------- list */

	document.querySelectorAll('[data-mgoms-orders-check-all]').forEach(function (all) {
		all.addEventListener('change', function () {
			all.closest('table').querySelectorAll('tbody input[type="checkbox"]').forEach(function (c) { c.checked = all.checked; });
		});
	});
	var bulk = document.querySelector('[data-mgoms-orders-bulk-status]');
	if (bulk) {
		bulk.addEventListener('click', function (e) {
			var form = bulk.closest('form');
			var n = form.querySelectorAll('tbody input[type="checkbox"]:checked').length;
			if (!n) { e.preventDefault(); window.alert(T.chooseOrders); } // The status change itself shows a preview first.
		});
	}

	/* ---------------------------------------------------------------- packing with a barcode scanner */

	var pack = document.querySelector('[data-mgoms-orders-pack]');
	if (pack) {
		var findForm = pack.querySelector('[data-mgoms-orders-pack-find]');
		var refInput = pack.querySelector('[data-mgoms-orders-pack-ref]');
		var statusSel = pack.querySelector('[data-mgoms-orders-pack-status]');
		var packBox = pack.querySelector('[data-mgoms-orders-pack-order]');
		var nextBox = pack.querySelector('[data-mgoms-orders-pack-next]');
		var cur = null;
		var audio = null;

		// Short sound: high = good scan, low = wrong product (the packer looks at the parcel, not at the screen).
		var beep = function (ok) {
			try {
				audio = audio || new (window.AudioContext || window.webkitAudioContext)();
				var o = audio.createOscillator();
				var g = audio.createGain();
				o.type = ok ? 'sine' : 'square';
				o.frequency.value = ok ? 880 : 200;
				g.gain.value = 0.08;
				o.connect(g);
				g.connect(audio.destination);
				o.start();
				o.stop(audio.currentTime + (ok ? 0.08 : 0.35));
			} catch (e) { /* no sound: the message on the screen is enough */ }
		};
		// Same rules as MGOMS_Orders_Packing::normalize(): no spaces, upper case, digits without leading zeros.
		var norm = function (c) {
			c = String(c || '').replace(/\s+/g, '').toUpperCase();
			return /^\d+$/.test(c) ? c.replace(/^0+/, '') : c;
		};
		var num = function (n) { return String(Math.round(n * 1000) / 1000); };

		var refresh = function () {
			var need = 0;
			var done = 0;
			cur.rows.forEach(function (r) {
				var have = r.scanned + r.manual;
				need += r.item.qty;
				done += have;
				r.count.textContent = num(have) + ' / ' + num(r.item.qty);
				r.tr.classList.toggle('is-done', have >= r.item.qty);
				r.minus.disabled = have <= 0;
				r.plus.disabled = have >= r.item.qty;
			});
			cur.progress.textContent = fmt(T.packProgress, num(done), num(need));
			cur.finish.disabled = done < need;
			if (done >= need && need > 0) { cur.say(T.packAllDone, 'ok'); }
		};

		var scan = function (code) {
			var c = norm(code);
			if (!c || !cur) { return; }
			var hits = cur.rows.filter(function (r) { return r.item.codes.indexOf(c) !== -1; });
			if (!hits.length) { beep(false); cur.say(fmt(T.scanUnknown, code), 'error'); return; }
			var r = hits.filter(function (x) { return x.scanned + x.manual < x.item.qty; })[0];
			if (!r) { beep(false); cur.say(fmt(T.scanTooMany, hits[0].item.name), 'error'); return; }
			r.scanned += 1;
			beep(true);
			cur.say(fmt(T.scanOk, r.item.name), 'ok');
			r.tr.classList.add('is-hit');
			window.setTimeout(function () { r.tr.classList.remove('is-hit'); }, 500);
			refresh();
		};

		var closeOrder = function () {
			cur = null;
			packBox.hidden = true;
			packBox.textContent = '';
			if (nextBox) { nextBox.hidden = false; }
			refInput.value = '';
			refInput.focus();
		};

		var renderOrder = function (o) {
			packBox.textContent = '';
			var msg = el('p', { class: 'mgoms-orders-pack-msg', role: 'alert' });
			var input = el('input', { type: 'text', class: 'mgoms-orders-pack-scan', autocomplete: 'off', placeholder: T.scanHere, 'aria-label': T.scanHere });
			var rows = [];
			var tbody = el('tbody');
			o.items.forEach(function (it) {
				var r = { item: it, scanned: 0, manual: 0 };
				r.count = el('strong', { class: 'mgoms-orders-pack-count' });
				r.minus = el('button', { type: 'button', class: 'button', 'aria-label': T.packMinus, title: T.packMinus, text: '−' });
				r.plus = el('button', { type: 'button', class: 'button', 'aria-label': T.packPlus, title: T.packPlus, text: '+' });
				r.minus.addEventListener('click', function () {
					if (r.manual > 0) { r.manual -= 1; } else if (r.scanned > 0) { r.scanned -= 1; }
					refresh();
					input.focus();
				});
				r.plus.addEventListener('click', function () {
					if (r.scanned + r.manual < r.item.qty) { r.manual += 1; }
					refresh();
					input.focus();
				});
				var codes = [it.location ? T.location + ': ' + it.location : '', it.sku ? 'SKU ' + it.sku : '', it.ean ? 'EAN ' + it.ean : ''].filter(Boolean).join(' · ');
				r.tr = el('tr', {}, [
					el('td', { class: 'mgoms-orders-pack-img' }, [it.image ? el('img', { src: it.image, alt: '', loading: 'lazy' }) : null]),
					el('td', {}, [it.name, el('small', { text: codes || T.packNoCode })]),
					el('td', { class: 'mgoms-orders-num' }, [r.count]),
					el('td', { class: 'mgoms-orders-pack-buttons' }, [r.minus, ' ', r.plus])
				]);
				tbody.appendChild(r.tr);
				rows.push(r);
			});
			var finish = el('button', { type: 'button', class: 'button button-primary button-hero', text: T.packFinish });
			var slip = el('button', { type: 'button', class: 'button', text: T.slipOne });
			var back = el('button', { type: 'button', class: 'button', text: T.packCancel });
			var progress = el('strong', { class: 'mgoms-orders-pack-progress' });
			cur = {
				order: o,
				rows: rows,
				finish: finish,
				progress: progress,
				say: function (text, kind) { msg.textContent = text; msg.className = 'mgoms-orders-pack-msg is-' + kind; }
			};
			packBox.appendChild(el('header', { class: 'mgoms-orders-pack-head' }, [
				el('h3', { text: T.order + ' #' + o.number }),
				el('span', { class: 'mgoms-orders-status', text: D.statuses[o.status] || o.status }),
				el('p', { text: [o.customer, o.methods.join(', ')].filter(Boolean).join(' · ') })
			]));
			if (o.packed) { packBox.appendChild(el('p', { class: 'mgoms-orders-pack-msg is-warn', text: fmt(T.packedBefore, o.packed.date, o.packed.user) })); }
			if (o.note) { packBox.appendChild(el('p', { class: 'mgoms-orders-customer-note' }, [el('strong', { text: T.customerNote + ': ' }), o.note])); }
			packBox.appendChild(input);
			packBox.appendChild(msg);
			packBox.appendChild(el('table', { class: 'mgoms-orders-queue-table mgoms-orders-pack-items' }, [
				el('thead', {}, [el('tr', {}, [el('th'), el('th', { text: T.products }), el('th', { class: 'mgoms-orders-num', text: T.qty }), el('th')])]),
				tbody
			]));
			packBox.appendChild(el('p', { class: 'mgoms-orders-pack-foot' }, [progress, ' ', finish, ' ', slip, ' ', back]));

			input.addEventListener('keydown', function (e) {
				if (e.key !== 'Enter') { return; }
				e.preventDefault();
				scan(input.value);
				input.value = '';
			});
			packBox.onclick = function (e) {
				if (!e.target.closest('button, a, input, select, textarea')) { input.focus(); } // A scan must never land elsewhere.
			};
			slip.addEventListener('click', function () { openSlips([o.id]); input.focus(); });
			back.addEventListener('click', closeOrder);
			finish.addEventListener('click', function () {
				var counts = {};
				rows.forEach(function (r) { counts[r.item.item_id] = { scanned: r.scanned, manual: r.manual }; });
				var status = statusSel ? statusSel.value : '';
				var save = function () {
					return post('pack_done', { id: o.id, status: status, expect: o.status, counts: JSON.stringify(counts) });
				};
				finish.disabled = true;
				var run = status && status !== o.status
					? post('status', { id: o.id, status: status, dry_run: 1 }).then(function (r) {
						var c = r.changes[0];
						if (c && c.emails && c.emails.length && !window.confirm(fmt(T.confirmEmails, c.number, c.from_label, c.to_label, c.emails.join(', ')))) { return null; }
						return save();
					})
					: save();
				run.then(function (res) {
					if (!res) { finish.disabled = false; return; }
					toast(fmt(T.packedDone, res.number));
					var li = nextBox && nextBox.querySelector('[data-mgoms-orders-pack-item="' + o.id + '"]');
					if (li) { li.parentNode.removeChild(li); }
					closeOrder();
				}).catch(function (e) { beep(false); if (cur) { cur.say(e.message, 'error'); } finish.disabled = false; });
			});
			if (nextBox) { nextBox.hidden = true; }
			packBox.hidden = false;
			refresh();
			if (!o.packed && cur.finish.disabled) { cur.say(T.scanHere, 'info'); }
			input.focus();
		};

		var load = function (ref) {
			if (!String(ref || '').trim()) { return; }
			post('pack_load', { ref: ref }).then(renderOrder).catch(function (e) {
				beep(false);
				window.alert(e.message);
				refInput.select();
			});
		};
		findForm.addEventListener('submit', function (e) { e.preventDefault(); load(refInput.value); });
		pack.addEventListener('click', function (e) {
			var b = e.target.closest && e.target.closest('[data-mgoms-orders-pack-open]');
			if (b) { load(b.getAttribute('data-mgoms-orders-pack-open')); }
		});
		if (parseInt(pack.getAttribute('data-open'), 10)) { load(pack.getAttribute('data-open')); }
	}

	/* ---------------------------------------------------------------- FAQ search */

	var faq = document.querySelector('[data-mgoms-orders-faq]');
	if (!faq) { return; }
	var input = faq.querySelector('[data-mgoms-orders-faq-search]');
	var empty = faq.querySelector('[data-mgoms-orders-faq-empty]');
	var norm = function (s) { return s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ł/g, 'l'); };
	input.addEventListener('input', function () {
		var q = norm(input.value.trim());
		var any = false;
		faq.querySelectorAll('[data-mgoms-orders-faq-group]').forEach(function (group) {
			var groupHit = false;
			group.querySelectorAll('[data-mgoms-orders-faq-item]').forEach(function (item) {
				var hit = !q || norm(item.textContent).indexOf(q) !== -1;
				item.hidden = !hit;
				item.open = !!q && hit;
				groupHit = groupHit || hit;
			});
			group.hidden = !groupHit;
			any = any || groupHit;
		});
		empty.hidden = any;
	});

})();

/* ---------------------------------------------------------------- Statuses tab: confirm deleting */
(function () {
	'use strict';
	document.addEventListener('click', function (e) {
		var btn = e.target.closest && e.target.closest('[data-mgoms-orders-confirm]');
		if (btn && !window.confirm(btn.getAttribute('data-mgoms-orders-confirm'))) { e.preventDefault(); }
	});

	// Rules: the status field for "Order gets the status…" and "waits in the status…", the days only for the second one.
	document.addEventListener('change', function (e) {
		if (!e.target.matches || !e.target.matches('[data-mgoms-orders-event]')) { return; }
		var form = e.target.closest('form');
		var box = form.querySelector('[data-mgoms-orders-event-status]');
		var days = form.querySelector('[data-mgoms-orders-event-days]');
		if (box) { box.hidden = ['status', 'stale'].indexOf(e.target.value) < 0; }
		if (days) { days.hidden = 'stale' !== e.target.value; }
	});
})();
