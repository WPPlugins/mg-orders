/* MG Orders – admin page: orders list (drag onto a status), quick view, pick list, list bulk actions, FAQ search. */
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
					var err = new Error(r && r.data && r.data.message ? r.data.message : T.error);
					err.code = r && r.data && r.data.code ? r.data.code : '';
					throw err;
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

	/* ---------------------------------------------------------------- status change (list and quick view) */

	var list = document.querySelector('[data-mgoms-orders-list]');
	var panel = document.querySelector('.mgoms-orders-panel');

	/** Preview first; when WooCommerce would e-mail the customer (or another plugin acts), ask. Resolves with the change or null. */
	function changeStatus(id, status, skipConfirm) {
		return post('status', { id: id, status: status, dry_run: 1 }).then(function (r) {
			var c = r.changes[0];
			var warn = (c.warnings || []).join(' ');
			if (!skipConfirm && ((c.emails && c.emails.length) || warn) && !window.confirm((c.emails && c.emails.length ? fmt(T.confirmEmails, c.number, c.from_label, c.to_label, c.emails.join(', ')) : fmt(T.confirmChange, c.number, c.from_label, c.to_label)) + (warn ? '\n\n' + warn : ''))) {
				return null;
			}
			return post('status', { id: id, status: status }).then(function (done) {
				return done.changes[0];
			});
		});
	}

	/** The row and the counters of the side panel show the new status at once (no reload). */
	function showStatus(id, c) {
		var row = list && list.querySelector('[data-mgoms-orders-row="' + id + '"]');
		if (row) {
			var pill = row.querySelector('[data-mgoms-orders-row-status]');
			if (pill) {
				pill.textContent = c.to_label;
				pill.style.setProperty('--mgoms-orders-status', (D.statusColors || {})[c.to] || '#64748b');
			}
			row.setAttribute('data-status', c.to);
			row.classList.remove('is-overdue');
			row.querySelectorAll('.mgoms-orders-row-dates .mgoms-orders-tag.is-warn').forEach(function (t) { t.remove(); }); // "Waiting too long" is about "Processing".
		}
		if (panel) {
			[[c.from, -1], [c.to, 1]].forEach(function (p) {
				var n = panel.querySelector('[data-mgoms-orders-drop="' + p[0] + '"] [data-mgoms-orders-panel-count]');
				if (n) { n.textContent = Math.max(0, (parseInt(n.textContent, 10) || 0) + p[1]); }
			});
		}
	}

	function applyStatus(id, status, skipConfirm) {
		return changeStatus(id, status, skipConfirm).then(function (c) {
			if (!c) { return null; }
			showStatus(id, c);
			toast(fmt(T.moved, c.number, c.to_label), function () {
				applyStatus(id, c.from).then(function () { if (drawerId === id) { openView(id); } }).catch(function (e) { window.alert(e.message); });
			});
			return c;
		});
	}

	/* Drag an order (or the ticked ones) onto a status in the side panel. One order: the change with its preview right here;
	   several ticked orders: the bulk change with its preview page (and "Undo…"), like the button above the list. */
	if (list && panel) {
		var dragged = null;
		list.addEventListener('dragstart', function (e) {
			var grip = e.target.closest && e.target.closest('.mgoms-orders-grip');
			var row = grip && grip.closest('[data-mgoms-orders-row]');
			if (!row) { return; }
			dragged = row;
			row.classList.add('is-dragging');
			panel.classList.add('is-drop-ready');
			e.dataTransfer.effectAllowed = 'move';
			e.dataTransfer.setData('text/plain', row.getAttribute('data-mgoms-orders-row'));
		});
		list.addEventListener('dragend', function () {
			list.querySelectorAll('.is-dragging').forEach(function (r) { r.classList.remove('is-dragging'); }); // Also after a drop (dragged is cleared there).
			panel.classList.remove('is-drop-ready');
			panel.querySelectorAll('.is-over').forEach(function (t) { t.classList.remove('is-over'); });
		});
		panel.addEventListener('dragover', function (e) {
			var target = e.target.closest && e.target.closest('[data-mgoms-orders-drop]');
			if (!target || !dragged) { return; }
			e.preventDefault();
			panel.querySelectorAll('.is-over').forEach(function (t) { if (t !== target) { t.classList.remove('is-over'); } });
			target.classList.add('is-over');
		});
		panel.addEventListener('dragleave', function (e) {
			var target = e.target.closest && e.target.closest('[data-mgoms-orders-drop]');
			if (target && !target.contains(e.relatedTarget)) { target.classList.remove('is-over'); }
		});
		panel.addEventListener('drop', function (e) {
			var target = e.target.closest && e.target.closest('[data-mgoms-orders-drop]');
			if (!target || !dragged) { return; }
			e.preventDefault();
			target.classList.remove('is-over');
			panel.classList.remove('is-drop-ready');
			var row = dragged;
			dragged = null;
			row.classList.remove('is-dragging');
			var to = target.getAttribute('data-mgoms-orders-drop');
			var box = row.querySelector('input[name="ids[]"]');
			var ticked = list.querySelectorAll('input[name="ids[]"]:checked');
			if (box && box.checked && ticked.length > 1) {
				var form = list.closest('form');
				var sel = form.querySelector('[data-mgoms-orders-bulk-select]');
				var btn = form.querySelector('[data-mgoms-orders-bulk-status]');
				if (sel && btn) {
					sel.value = to;
					btn.click(); // Preview page of the bulk change: nothing changes before "Confirm".
				}
				return;
			}
			if (row.getAttribute('data-status') === to) { return; }
			row.classList.add('is-busy');
			applyStatus(row.getAttribute('data-mgoms-orders-row'), to)
				.catch(function (err) { window.alert(err.message); })
				.then(function () { row.classList.remove('is-busy'); });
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

	/* ---------------------------------------------------------------- quick view */

	var drawer = document.querySelector('[data-mgoms-orders-drawer]');
	var drawerId = null;

	function closeView() {
		if (!drawer) { return; }
		drawer.hidden = true;
		drawerId = null;
		markViewed(null);
		if (changed && list) { window.location.reload(); } // Changes made in the quick view: the list shows them after a reload.
	}

	/* 1.0: one line icon of the set of the plugin (D.icons: fixed markup from PHP, never data). */
	function ico(name, size) {
		var s = String(size || 18);
		var box = document.createElement('span');
		box.innerHTML = '<svg class="mgoms-orders-i" width="' + s + '" height="' + s + '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' + ((D.icons || {})[name] || '') + '</svg>';
		return box.firstChild;
	}

	/* 1.0: a framed section with a coloured header (icon in a full colour square, title, a short note on the right). */
	function section(title, children, tone, icon, note) {
		return el('section', { class: 'mgoms-orders-box is-' + (tone || 'grey') }, [
			el('div', { class: 'mgoms-orders-box-h' }, [
				el('span', { class: 'mgoms-orders-sq' }, [ico(icon || 'info', 15)]),
				el('h3', { text: title }),
				note ? el('small', {}, [note]) : null
			]),
			el('div', { class: 'mgoms-orders-box-b' }, children)
		]);
	}

	/* "Name: value" in a compact grid of two columns; empty values are left out. */
	function kv(pairs) {
		return el('div', { class: 'mgoms-orders-kv' }, pairs.filter(function (p) { return p[1] && (!p[1].length || p[1].length > 0); }).map(function (p) {
			return el('div', {}, [el('small', { text: p[0] }), Array.isArray(p[1]) ? lines(p[1]) : el('span', {}, [p[1]])]);
		}));
	}

	function lines(arr) {
		return el('span', { class: 'mgoms-orders-lines' }, (arr || []).reduce(function (out, line, i) {
			if (i) { out.push(el('br')); }
			out.push(line);
			return out;
		}, []));
	}

	/**
	 * A button with a confirmation on the page (never a dialog a scanner's Enter could answer): the first click shows what
	 * will happen (preview from the server), the second click does it.
	 */
	/**
	 * Two-click confirm on the page: the first click shows the preview from the server, the second does exactly what was
	 * previewed (the data is taken once, at the preview). Any change in `watch` (the form) asks for a new preview.
	 * After an error of the change itself the button stays off: the change may have been done (e.g. a refund at the
	 * gateway with a lost answer), so the order is checked before trying again.
	 */
	function confirmButton(label, build, preview, describe, run, done, watch) {
		var wrap = el('span', { class: 'mgoms-orders-confirm' });
		var btn = el('button', { type: 'button', class: 'button', text: label });
		var msg = el('span', { class: 'mgoms-orders-confirm-msg', role: 'status' });
		var armed = false;
		var snap = null;
		var disarm = function () {
			armed = false;
			snap = null;
			btn.textContent = label;
			btn.className = 'button';
			msg.textContent = '';
		};
		if (watch) {
			watch.addEventListener('input', disarm);
			watch.addEventListener('change', disarm);
		}
		btn.addEventListener('click', function () {
			btn.disabled = true;
			if (!armed) {
				var data = build();
				preview(data).then(function (p) {
					armed = true;
					snap = data;
					msg.textContent = describe(p);
					btn.textContent = T.confirm;
					btn.className = 'button button-primary';
					btn.disabled = false;
				}).catch(function (e) { msg.textContent = e.message; btn.disabled = false; });
				return;
			}
			run(snap).then(done).catch(function (e) {
				disarm();
				msg.textContent = e.message + ' ' + T.checkFirst;
				btn.disabled = true;
				changed = true;
			});
		});
		wrap.appendChild(btn);
		wrap.appendChild(msg);
		return wrap;
	}

	/** Name of a customer field for previews: "Billing · City", "Account". */
	function fieldName(f) {
		if (f === 'customer_user') { return T.account; }
		var labels = D.addressFields || {};
		var m = /^(billing|shipping)_(.+)$/.exec(f);
		return m ? (m[1] === 'billing' ? T.billing : T.shipping) + ' · ' + (labels[m[2]] || m[2]) : f;
	}

	/** Refund form in the quick view: preview first, then the refund (the amount is always counted on the server). */
	function refundForm(o, r, box) {
		box.textContent = '';
		var qtys = {};
		var rows = r.lines.map(function (l) {
			var q = el('input', { type: 'number', min: '0', max: String(l.left), step: '1', value: '0', class: 'small-text', 'aria-label': T.qty + ': ' + l.name });
			qtys[l.item_id] = q;
			if (!l.left) { q.disabled = true; }
			return el('tr', {}, [el('td', {}, [q, ' / ' + l.left]), el('td', {}, [l.name, el('small', { text: l.price })])]);
		});
		var ship = el('input', { type: 'checkbox' });
		var extra = el('input', { type: 'text', inputmode: 'decimal', value: '', placeholder: '0', class: 'small-text', 'aria-label': T.refundExtra });
		var reason = el('input', { type: 'text', maxlength: '200', placeholder: T.refundReason, 'aria-label': T.refundReason });
		var restock = el('input', { type: 'checkbox', checked: 'checked' });
		var viaGateway = el('input', { type: 'checkbox' });
		if (r.gateway) { viaGateway.checked = true; }
		var data = function () {
			var q = {};
			Object.keys(qtys).forEach(function (k) { if (parseFloat(qtys[k].value) > 0) { q[k] = parseFloat(qtys[k].value); } });
			return JSON.stringify({ qty: q, shipping: ship.checked ? 1 : 0, extra: extra.value, reason: reason.value, restock: restock.checked ? 1 : 0, gateway: viaGateway.checked ? 1 : 0 });
		};
		box.appendChild(el('table', { class: 'mgoms-orders-items' }, [el('tbody', {}, rows)]));
		box.appendChild(el('label', { class: 'mgoms-orders-check' }, [ship, ' ' + T.refundShipping + ' (' + r.shipping + ')']));
		box.appendChild(el('p', {}, [T.refundExtra + ' ', extra]));
		box.appendChild(el('p', {}, [reason]));
		box.appendChild(el('label', { class: 'mgoms-orders-check' }, [restock, ' ' + T.restock]));
		if (r.gateway) { box.appendChild(el('label', { class: 'mgoms-orders-check' }, [viaGateway, ' ' + fmt(T.refundGateway, r.gateway)])); } else { box.appendChild(el('p', { class: 'mgoms-orders-admin-muted', text: T.refundManualOnly })); }
		box.appendChild(el('p', { class: 'mgoms-orders-admin-muted', text: T.refundRemaining + ': ' + r.remaining }));
		box.appendChild(confirmButton(T.refundPreview, data, function (d) { return post('refund', { id: o.id, data: d, dry_run: 1 }); }, function (p) {
			return fmt(p.gateway ? T.refundConfirmGateway : T.refundConfirmManual, p.amount_text) + (p.restock ? ' ' + T.refundRestockNote : '') + (p.emails && p.emails.length ? ' ' + fmt(T.refundEmail, p.emails.join(', ')) : '');
		}, function (d) { return post('refund', { id: o.id, data: d }); }, function (p) { changed = true; toast(fmt(T.refundDone, p.amount_text)); openView(o.id); }, box));
		if (r.refunds.length) {
			box.appendChild(el('h4', { text: T.refunds }));
			box.appendChild(el('ul', { class: 'mgoms-orders-notes' }, r.refunds.map(function (f) { return el('li', {}, [el('p', { text: f.amount + (f.reason ? ' · ' + f.reason : '') }), el('small', { text: f.date + (f.by ? ' · ' + f.by : '') })]); })));
		}
	}

	/** Customer data and addresses form: preview of the changed fields, then the change; the last change can be undone. */
	function customerForm(o, c, box) {
		box.textContent = '';
		var inputs = { billing: {}, shipping: {} };
		var labels = D.addressFields || {};
		['billing', 'shipping'].forEach(function (type) {
			box.appendChild(el('h4', { text: type === 'billing' ? T.billing : T.shipping }));
			var grid = el('div', { class: 'mgoms-orders-form-grid' });
			Object.keys(c[type]).forEach(function (f) {
				var i = el('input', { type: f === 'email' ? 'email' : 'text', value: c[type][f] });
				inputs[type][f] = i;
				grid.appendChild(el('label', {}, [el('span', { text: labels[f] || f }), i]));
			});
			box.appendChild(grid);
		});
		var account = el('input', { type: 'email', value: c.account, placeholder: T.accountHint });
		box.appendChild(el('label', { class: 'mgoms-orders-form-grid' }, [el('span', { text: T.account }), account]));
		var data = function () {
			var out = { billing: {}, shipping: {}, account: account.value };
			['billing', 'shipping'].forEach(function (t) { Object.keys(inputs[t]).forEach(function (f) { out[t][f] = inputs[t][f].value; }); });
			return JSON.stringify(out);
		};
		var describeChanges = function (p) {
			var text = p.changes.length ? fmt(T.customerChanges, p.changes.map(function (x) { return fieldName(x.field) + ': ' + (x.before || '—') + ' → ' + (x.after || '—'); }).join('; ')) : T.customerNoChanges;
			return text + (p.skipped && p.skipped.length ? ' ' + fmt(T.undoSkipped, p.skipped.map(fieldName).join(', ')) : '');
		};
		var form = el('div');
		box.appendChild(form);
		while (box.firstChild !== form) { form.appendChild(box.firstChild); }
		box.appendChild(confirmButton(T.customerPreview, data, function (d) { return post('customer_save', { id: o.id, data: d, dry_run: 1 }); }, describeChanges, function (d) { return post('customer_save', { id: o.id, data: d }); }, function () { changed = true; toast(T.saved); openView(o.id); }, form));
		if (c.undo) {
			box.appendChild(el('p', {}, [confirmButton(T.customerUndo, function () { return null; }, function () { return post('customer_undo', { id: o.id, dry_run: 1 }); }, describeChanges, function () { return post('customer_undo', { id: o.id }); }, function () { changed = true; toast(T.saved); openView(o.id); })]));
		}
	}

	function renderView(o) {
		drawer.textContent = '';
		var close = el('button', { type: 'button', class: 'mgoms-orders-row-act mgoms-orders-drawer-close', 'aria-label': T.close, title: T.close }, [ico('x')]);
		close.addEventListener('click', closeView);
		drawer.appendChild(el('header', { class: 'mgoms-orders-drawer-head' }, [
			el('h2', { text: T.order + ' #' + o.number }),
			o.channel ? el('span', { class: 'mgoms-orders-channel' + (o.channel.solid ? ' is-solid' : ''), style: '--mgoms-orders-channel: ' + o.channel.color, text: o.channel.name }) : null,
			!o.channel || String(o.channel.name).toLowerCase() !== String(o.source_label).toLowerCase() ? el('span', { class: 'mgoms-orders-source mgoms-orders-source-' + (o.source || 'unknown'), text: o.source_label }) : null,
			close
		]));
		drawer.appendChild(el('p', { class: 'mgoms-orders-drawer-sub' }, [
			o.date + ' · ',
			el('a', { href: o.edit_url }, [T.open + ' ', ico('ext', 13)]),
			o.overdue ? ' ' : '',
			o.overdue ? el('span', { class: 'mgoms-orders-tag is-warn', text: T.overdue }) : null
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
		drawer.appendChild(section(T.status, [el('div', { class: 'mgoms-orders-drawer-row' }, [select, statusBtn])], 'teal', 'bolt', D.statuses[o.status] || ''));

		/* products: picture with the quantity, name (2 lines), codes, line total */
		var items = o.items.map(function (it) {
			var codes = [it.location ? T.location + ': ' + it.location : '', it.sku ? 'SKU ' + it.sku : '', it.ean ? 'EAN ' + it.ean : ''].filter(Boolean).join(' · ');
			var pic = el('span', { class: 'mgoms-orders-thumb' }, [it.image ? el('img', { src: it.image, alt: '', width: '60', height: '60', loading: 'lazy' }) : ico('image', 22), Number(it.qty) > 1 ? el('b', { text: String(it.qty) }) : null]);
			return el('div', { class: 'mgoms-orders-row-item' }, [
				pic,
				el('span', { class: 'mgoms-orders-row-item-t' }, [el('span', { text: it.qty + '× ' + it.name }), codes ? el('small', { text: codes }) : null]),
				el('b', { class: 'mgoms-orders-item-total', text: it.total })
			]);
		});
		items.push(el('div', { class: 'mgoms-orders-items-sum' }, [el('span', { text: T.total }), el('b', { text: o.total })]));
		drawer.appendChild(section(T.products, [el('div', { class: 'mgoms-orders-items-list' }, items)], 'grey', 'box', o.total));

		/* customer */
		var custBox = el('div');
		var custEdit = el('button', { type: 'button', class: 'button-link', text: T.customerEdit });
		custEdit.addEventListener('click', function () {
			custEdit.disabled = true;
			post('customer', { id: o.id }).then(function (c) { custEdit.hidden = true; custShow.hidden = true; customerForm(o, c, custBox); }).catch(function (e) { custEdit.disabled = false; window.alert(e.message); });
		});
		var af = D.addressFields || {};
		var custShow = el('div', {}, [kv([
			[T.customer, o.customer],
			[af.phone || 'Phone', o.phone],
			[T.shipping, o.shipping.length ? o.shipping : T.sameAddress],
			[af.email || 'Email', o.email],
			[T.billing, o.billing]
		])]);
		drawer.appendChild(section(T.customer, [
			custBox,
			custShow,
			o.note ? el('h4', { text: T.customerNote }) : null,
			o.note ? el('p', { class: 'mgoms-orders-customer-note', text: o.note }) : null
		], 'violet', 'user', custEdit));

		/* payment and delivery: transaction, payment link of an unpaid order (like the WooCommerce order screen) */
		var pay = o.payment_info || {};
		var payParts = [kv([
			[T.payment, o.payment || '—'],
			[T.delivery, o.methods.join(', ') || '—'],
			[T.transaction, pay.transaction_id || '']
		])];
		if (pay.pay_url) {
			var payInput = el('input', { type: 'text', readonly: 'readonly', value: pay.pay_url, 'aria-label': T.payLink });
			var copyBtn = el('button', { type: 'button', class: 'button' }, [ico('copy', 16), T.copy]);
			copyBtn.addEventListener('click', function () {
				payInput.select();
				try { (navigator.clipboard ? navigator.clipboard.writeText(pay.pay_url) : Promise.reject()).then(function () { toast(T.copied); }).catch(function () { document.execCommand('copy'); toast(T.copied); }); } catch (e) { /* the link stays selected */ }
			});
			payParts.push(el('h4', { text: T.payLink }), el('div', { class: 'mgoms-orders-drawer-row' }, [payInput, copyBtn]));
			if (o.actions && o.actions.send_order_details) {
				payParts.push(confirmButton(T.paySend, function () { return 'send_order_details'; }, function (a) { return post('order_action', { id: o.id, order_action: a, dry_run: 1 }); }, function (p) { return fmt(T.actionConfirm, p.label, p.recipient || '—'); }, function (a) { return post('order_action', { id: o.id, order_action: a }); }, function () { toast(T.saved); openView(o.id); }));
			}
		}
		if (o.refunded) { payParts.push(el('p', { class: 'mgoms-orders-tag is-warn', text: T.refunded + ': ' + o.refunded })); }
		drawer.appendChild(section(T.payment + ' · ' + T.delivery, payParts, o.paid ? 'ok' : 'warn', 'coin', (o.paid ? '✓ ' + T.paid : T.notPaid)));

		/* Empik (read only, from the Empik plugin) */
		if (o.empik) {
			var ek = o.empik;
			drawer.appendChild(section('Empik', [kv([
				[T.empikNumber, ek.number],
				[T.delivery, ek.delivery || ''],
				[T.empikPoint, ek.point || ''],
				['NIP', ek.nip || ''],
				[T.empikTracking, ek.tracking ? ek.tracking.number : T.empikNoTracking]
			]), ek.cod ? el('p', { class: 'mgoms-orders-tag is-warn', text: T.empikCod }) : null], 'grey', 'tag'));
		}

		/* refund: products and quantities, shipping, an amount; through the gateway or by hand; back on stock */
		var refundBox = el('div');
		var refundOpen = el('button', { type: 'button', class: 'button', text: T.refundStart });
		refundOpen.addEventListener('click', function () {
			refundOpen.disabled = true;
			post('refund_info', { id: o.id }).then(function (r) { refundOpen.hidden = true; refundForm(o, r, refundBox); }).catch(function (e) { refundOpen.disabled = false; window.alert(e.message); });
		});
		if (o.can_refund) { drawer.appendChild(section(T.refund, [refundOpen, refundBox], 'err', 'undo')); }

		/* order actions of WooCommerce and other plugins (e-mails again, download permissions) */
		var actKeys = Object.keys(o.actions || {});
		if (actKeys.length) {
			var actSel = el('select', { 'aria-label': T.orderActions }, actKeys.map(function (k) { return el('option', { value: k, text: o.actions[k] }); }));
			var actRow = el('div', { class: 'mgoms-orders-drawer-row' }, [actSel]);
			actRow.appendChild(confirmButton(T.run, function () { return actSel.value; }, function (a) { return post('order_action', { id: o.id, order_action: a, dry_run: 1 }); }, function (p) { return p.recipient ? fmt(T.actionConfirm, p.label, p.recipient) : fmt(T.actionConfirmNoMail, p.label); }, function (a) { return post('order_action', { id: o.id, order_action: a }); }, function () { toast(T.saved); openView(o.id); }, actRow));
			drawer.appendChild(section(T.orderActions, [actRow], 'grey', 'mail'));
		}


		/* packing assistant: who packs the order now, who packed it and how long it took */
		var pk = o.packing || {};
		if (pk.lock || pk.last) {
			var pkLines = [];
			if (pk.lock) { pkLines.push(el('p', { class: 'mgoms-orders-tag is-lock', text: pk.lock.mine ? fmt(T.packMine, pk.lock.time) : fmt(T.packBy, pk.lock.name, pk.lock.time) })); }
			if (pk.last) {
				var secs = pk.last.seconds === null || pk.last.seconds === undefined ? '' : Math.floor(pk.last.seconds / 60) + ':' + ('0' + (pk.last.seconds % 60)).slice(-2);
				pkLines.push(el('p', { text: fmt(T.packedBy, pk.last.user, secs || '–', [pk.last.date, pk.last.station].filter(Boolean).join(', ')) }));
			}
			drawer.appendChild(section(T.packing, pkLines, 'blue', 'scan'));
		}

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
				if (l.disabled) {
					return el('span', { class: 'button mgoms-orders-send is-disabled', 'aria-disabled': 'true', title: l.hint || '', text: l.text || T.shipIn.replace('%s', l.label) });
				}
				var b = el('a', { class: 'button mgoms-orders-send' + (l.color ? ' has-color' : ''), href: l.url, text: l.text || T.shipIn.replace('%s', l.label) });
				if (l.color) {
					b.style.setProperty('--mgoms-orders-send-bg', l.color);
					b.style.setProperty('--mgoms-orders-send-fg', l.text_color || '#1d2327');
				}
				if (l.hint) { b.title = l.hint; }
				return b;
			});
			drawer.appendChild(section(T.shipments, [
				shipList.length ? el('ul', { class: 'mgoms-orders-shipments' }, shipList) : null,
				sendBtns.length ? el('p', { class: 'mgoms-orders-drawer-row' }, sendBtns) : null,
				(o.send || []).some(function (l) { return !l.disabled; }) ? el('p', { class: 'mgoms-orders-admin-muted', text: T.shipHint }) : null
			], 'teal', 'truck'));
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
		drawer.appendChild(section(T.tracking, [current, el('div', { class: 'mgoms-orders-drawer-row' }, [carrier, number]), url, trackBtn, el('p', { class: 'mgoms-orders-admin-muted', text: T.trackingHint })], 'teal', 'pin'));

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
		], 'grey', 'chat'));

		/* history (MG Orders log) */
		var hist = (o.history || []).length ? el('ul', { class: 'mgoms-orders-notes mgoms-orders-history' }, o.history.map(function (h) {
			return el('li', {}, [
				el('p', {}, [el('strong', { text: h.type + ': ' }), h.text]),
				el('small', { text: h.date + ' · ' + h.who })
			]);
		})) : el('p', { class: 'mgoms-orders-admin-muted', text: T.noHistory });
		drawer.appendChild(section(T.history, [hist, el('p', {}, [el('a', { href: D.logUrl + '&order=' + encodeURIComponent(o.id), text: T.fullHistory })])], 'grey', 'log'));

		var pick = el('button', { type: 'button', class: 'button' }, [ico('print', 16), T.pickOne]);
		pick.addEventListener('click', function () { openPickList([o.id]); });
		var slip = el('button', { type: 'button', class: 'button' }, [ico('slip', 16), T.slipOne]);
		slip.addEventListener('click', function () { openSlips([o.id]); });
		var packLink = el('a', { class: 'button button-primary', href: D.packUrl + '&order=' + encodeURIComponent(o.id) }, [ico('scan', 16), T.packOne]);
		drawer.appendChild(el('div', { class: 'mgoms-orders-drawer-foot' }, [packLink, slip, pick]));
	}

	/* The row of the order open in the quick view stays highlighted (also when opened from its number or by keyboard). */
	function markViewed(id) {
		if (!list) { return; }
		list.querySelectorAll('tr.is-viewed').forEach(function (r) { r.classList.remove('is-viewed'); });
		var row = id ? list.querySelector('tr[data-mgoms-orders-row="' + String(id).replace(/[^0-9]/g, '') + '"]') : null;
		if (row) { row.classList.add('is-viewed'); }
	}

	function openView(id) {
		if (!drawer) { return; }
		drawerId = id;
		markViewed(id);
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

	/* Click anywhere on an order row opens the quick view (not on the tick box, the drag handle, links or buttons,
	   and not when text was being selected). */
	if (list && drawer) {
		list.addEventListener('click', function (e) {
			var row = e.target.closest && e.target.closest('tr[data-mgoms-orders-row]');
			if (!row || e.target.closest('a, button, input, select, textarea, label, .check-column')) { return; }
			var sel = window.getSelection && window.getSelection();
			if (sel && String(sel).trim() && row.contains(sel.anchorNode)) { return; }
			openView(row.getAttribute('data-mgoms-orders-row'));
		});
	}

	/* Bigger product picture on hover over a thumbnail. */
	if (list) {
		var zoom = null;
		var hideZoom = function () { if (zoom) { zoom.hidden = true; } };
		list.addEventListener('mouseover', function (e) {
			var th = e.target.closest && e.target.closest('[data-mgoms-orders-zoom]');
			if (!th) { return; }
			if (!zoom) {
				zoom = el('div', { class: 'mgoms-orders-zoom', 'aria-hidden': 'true' }, [el('img', { alt: '' })]);
				document.body.appendChild(zoom);
			}
			zoom.firstChild.removeAttribute('src'); // No flash of the previous picture.
			zoom.firstChild.src = th.getAttribute('data-mgoms-orders-zoom');
			var r = th.getBoundingClientRect();
			var left = r.right + 10;
			if (left + 260 > window.innerWidth) { left = Math.max(8, r.left - 260); }
			zoom.style.left = left + 'px';
			zoom.style.top = Math.max(40, Math.min(r.top - 100, window.innerHeight - 260)) + 'px';
			zoom.hidden = false;
		});
		list.addEventListener('mouseout', function (e) {
			var th = e.target.closest && e.target.closest('[data-mgoms-orders-zoom]');
			if (th && !th.contains(e.relatedTarget)) { hideZoom(); }
		});
		window.addEventListener('scroll', hideZoom, { passive: true, capture: true }); // Also scrolling inside the table box.
	}

	/* Hide or show the side panel with statuses; remembered on this computer. Narrow screens start with it hidden. */
	var panelToggle = document.querySelector('[data-mgoms-orders-panel-toggle]');
	var layout = panel && panel.closest('.mgoms-orders-layout');
	if (panelToggle && layout) {
		var setPanel = function (show, remember) {
			layout.classList.toggle('is-panel-hidden', !show);
			panelToggle.setAttribute('aria-expanded', show ? 'true' : 'false');
			(panelToggle.querySelector('[data-mgoms-orders-panel-toggle-label]') || panelToggle.lastElementChild).textContent = panelToggle.getAttribute(show ? 'data-hide' : 'data-show');
			if (remember) { try { window.localStorage.setItem('mgomsOrdersPanel', show ? '1' : '0'); } catch (err) {} }
		};
		var saved = null;
		try { saved = window.localStorage.getItem('mgomsOrdersPanel'); } catch (err) {}
		setPanel(null === saved ? !window.matchMedia('(max-width: 1100px)').matches : '1' === saved, false);
		panelToggle.setAttribute('data-mgoms-orders-ready', '1');
		panelToggle.addEventListener('click', function () { setPanel(layout.classList.contains('is-panel-hidden'), true); });
	}

	/* 1.0: the navy action bar at the bottom counts the ticked orders. */
	var actbar = document.querySelector('[data-mgoms-orders-actbar]');
	var countTicked = function () {
		if (!actbar) { return; }
		var n = actbar.closest('form').querySelectorAll('tbody input[type="checkbox"]:checked').length;
		actbar.querySelector('[data-mgoms-orders-ticked]').textContent = n;
		actbar.classList.toggle('has-ticked', n > 0);
	};
	if (actbar) {
		actbar.closest('form').addEventListener('change', countTicked);
		countTicked(); // After "Back" the browser may keep the ticks.
	}
	document.querySelectorAll('[data-mgoms-orders-check-all]').forEach(function (all) {
		all.addEventListener('change', function () {
			all.closest('table').querySelectorAll('tbody input[type="checkbox"]').forEach(function (c) { c.checked = all.checked; });
			countTicked();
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

	/* ---------------------------------------------------------------- packing assistant (barcode scanner) */

	var pack = document.querySelector('[data-mgoms-orders-pack]');
	if (pack) {
		var findForm = pack.querySelector('[data-mgoms-orders-pack-find]');
		var refInput = pack.querySelector('[data-mgoms-orders-pack-ref]');
		var statusSel = pack.querySelector('[data-mgoms-orders-pack-status]');
		var packBox = pack.querySelector('[data-mgoms-orders-pack-order]');
		var listBox = pack.querySelector('[data-mgoms-orders-pack-list]');
		var countBox = pack.querySelector('[data-mgoms-orders-pack-count]');
		var nextBtn = pack.querySelector('[data-mgoms-orders-pack-nextbtn]');
		var shipSel = pack.querySelector('[data-mgoms-orders-pack-shipping]');
		var stationIn = pack.querySelector('[data-mgoms-orders-pack-station]');
		var autoNext = pack.querySelector('[data-mgoms-orders-pack-autonext]');
		var bottom = pack.querySelector('[data-mgoms-orders-pack-bottom]');
		var commands = D.commands || {};
		var cur = null;
		var audio = null;
		var lastTouch = 0;
		var qty = 0;

		// Screen settings of this computer (station name, next order, packed to the bottom); nothing important is kept here.
		var store = function (key, value) {
			try {
				if (value === undefined) { return window.localStorage.getItem('mgomsOrdersPack.' + key); }
				window.localStorage.setItem('mgomsOrdersPack.' + key, value);
			} catch (e) { /* private mode: the screen works without remembering */ }
			return null;
		};
		stationIn.value = store('station') || '';
		autoNext.checked = store('next') === '1';
		bottom.checked = store('bottom') === '1';
		stationIn.addEventListener('change', function () { store('station', stationIn.value.trim()); });
		autoNext.addEventListener('change', function () { store('next', autoNext.checked ? '1' : '0'); });
		bottom.addEventListener('change', function () { store('bottom', bottom.checked ? '1' : '0'); if (cur) { refresh(); } });
		var station = function () { return stationIn.value.trim(); };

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

		var queueReq = 0;
		var renderQueue = function (rows) {
			rows = rows.filter(function (r) { return !r.packed; }); // Packed with the status kept: not waiting any more.
			listBox.textContent = '';
			countBox.textContent = rows.length ? '(' + rows.length + ')' : '';
			if (!rows.length) { listBox.appendChild(el('li', { class: 'is-empty', text: T.packEmpty })); return; }
			rows.forEach(function (r) {
				var other = r.lock && !r.lock.mine;
				listBox.appendChild(el('li', { class: 'mgoms-orders-pack-q' + (r.overdue ? ' is-overdue' : '') + (other ? ' is-locked' : '') + (cur && cur.order.id === r.id ? ' is-current' : '') }, [
					el('button', { type: 'button', class: 'button-link', 'data-mgoms-orders-pack-open': String(r.id) }, [el('strong', { text: '#' + r.number }), ' ' + (r.customer || '')]),
					el('small', { text: [r.shipping, r.overdue ? T.overdue : ''].filter(Boolean).join(' · ') }),
					r.lock ? el('small', { class: 'mgoms-orders-pack-q-lock', text: r.lock.mine ? fmt(T.packMine, r.lock.time) : fmt(T.packBy, r.lock.name, r.lock.time) }) : null
				]));
			});
		};
		var loadQueue = function () {
			var req = ++queueReq; // Only the newest answer is drawn (filter changes, refresh every minute).
			return post('pack_queue', { shipping: shipSel.value }).then(function (rows) { if (req === queueReq) { renderQueue(rows); } }).catch(function () { /* the queue comes back with the next refresh */ });
		};

		var refresh = function () {
			var need = 0;
			var done = 0;
			cur.rows.forEach(function (r) {
				var have = r.item.virtual ? r.item.qty : r.scanned + r.manual;
				need += r.item.qty;
				done += have;
				r.count.textContent = num(have) + ' / ' + num(r.item.qty);
				r.tr.classList.toggle('is-done', have >= r.item.qty);
				r.minus.disabled = r.item.virtual || have <= 0;
				r.plus.disabled = r.item.virtual || have >= r.item.qty;
			});
			if (bottom.checked) {
				cur.rows.filter(function (r) { return !r.tr.classList.contains('is-done'); }).concat(cur.rows.filter(function (r) { return r.tr.classList.contains('is-done'); }))
					.forEach(function (r) { cur.tbody.appendChild(r.tr); });
			} else {
				cur.rows.forEach(function (r) { cur.tbody.appendChild(r.tr); });
			}
			cur.progress.textContent = fmt(T.packProgress, num(done), num(need));
			cur.bar.style.width = (need ? Math.round(100 * done / need) : 0) + '%';
			cur.bar.parentNode.setAttribute('aria-valuenow', String(need ? Math.round(100 * done / need) : 0));
			cur.finish.disabled = done < need;
			if (done >= need && need > 0) { cur.say(T.packAllDone, 'ok'); }
		};

		// Keeps the "being packed by" marker alive while the packer scans (at most once a minute).
		var touch = function () {
			if (!cur || Date.now() - lastTouch < 55000) { return; }
			lastTouch = Date.now();
			post('pack_touch', { id: cur.order.id }).catch(function () { /* the next scan tries again */ });
		};

		var command = function (name) {
			qty = 0;
			if ('next' === name) { goNext(); return; }
			if (!cur) { return; }
			if ('stop' === name) { stopOrder(); return; }
			if ('finish' === name) { if (cur.finish.disabled) { beep(false); cur.say(cur.progress.textContent, 'error'); } else { cur.finish.click(); } return; }
			if ('label' === name) {
				var l = (cur.order.send || []).filter(function (x) { return !x.disabled && x.url; })[0];
				if (l) { window.open(l.url, '_blank', 'noopener'); } else { beep(false); cur.say(T.packLabelNone, 'error'); }
			}
		};

		var scan = function (code) {
			var raw = String(code || '').trim();
			var c = norm(raw);
			if (!c || !cur) { return; }
			if (commands[raw.toUpperCase()]) { command(commands[raw.toUpperCase()]); return; }
			var hits = cur.rows.filter(function (r) { return !r.item.virtual && r.item.codes.indexOf(c) !== -1; });
			// A short number that is not a product code is a quantity for the next scan.
			if (!hits.length && /^\d{1,3}$/.test(raw) && parseInt(raw, 10) > 0) {
				qty = parseInt(raw, 10);
				cur.say(fmt(T.packQty, qty), 'info');
				return;
			}
			if (!hits.length) { qty = 0; beep(false); cur.say(fmt(T.scanUnknown, raw), 'error'); return; }
			var r = hits.filter(function (x) { return x.scanned + x.manual < x.item.qty; })[0];
			if (!r) { qty = 0; beep(false); cur.say(fmt(T.scanTooMany, hits[0].item.name), 'error'); return; }
			var n = qty || 1;
			var left = r.item.qty - r.scanned - r.manual;
			qty = 0;
			if (n > left) { beep(false); cur.say(fmt(T.packQtyTooMany, num(left), r.item.name), 'error'); return; }
			r.scanned += n;
			if (n > 1) { r.entered += n; }
			beep(true);
			cur.say(fmt(T.scanOk, (n > 1 ? n + ' × ' : '') + r.item.name), 'ok');
			r.tr.classList.add('is-hit');
			window.setTimeout(function () { r.tr.classList.remove('is-hit'); }, 500);
			refresh();
			touch();
		};

		var closeOrder = function () {
			cur = null;
			qty = 0;
			packBox.hidden = true;
			packBox.textContent = '';
			refInput.value = '';
			refInput.focus();
			loadQueue();
		};

		var stopOrder = function () {
			if (!cur) { return; }
			var id = cur.order.id;
			post('pack_stop', { id: id }).catch(function () { /* the marker ends by itself after 30 minutes */ }).then(closeOrder);
		};

		var renderOrder = function (o) {
			packBox.textContent = '';
			qty = 0;
			lastTouch = Date.now();
			var msg = el('p', { class: 'mgoms-orders-pack-msg', role: 'alert' });
			var input = el('input', { type: 'text', class: 'mgoms-orders-pack-scan', autocomplete: 'off', placeholder: T.scanHere, 'aria-label': T.scanHere });
			var rows = [];
			var tbody = el('tbody');
			var hasLoc = o.items.some(function (it) { return !!it.location; }); // Without MG Magazyn: no location column.
			o.items.forEach(function (it) {
				var r = { item: it, scanned: 0, manual: 0, entered: 0 };
				r.count = el('strong', { class: 'mgoms-orders-pack-count' });
				r.minus = el('button', { type: 'button', class: 'button', 'aria-label': T.packMinus, title: T.packMinus, text: '−' });
				r.plus = el('button', { type: 'button', class: 'button', 'aria-label': T.packPlus, title: T.packPlus, text: '+' });
				r.minus.addEventListener('click', function () {
					qty = 0;
					if (r.manual > 0) { r.manual -= 1; } else if (r.scanned > 0) { r.scanned -= 1; r.entered = Math.min(r.entered, r.scanned); }
					refresh();
					touch();
					input.focus();
				});
				r.plus.addEventListener('click', function () {
					qty = 0;
					if (r.scanned + r.manual < r.item.qty) { r.manual += 1; }
					refresh();
					touch();
					input.focus();
				});
				var codes = [it.sku ? 'SKU ' + it.sku : '', it.ean ? 'EAN ' + it.ean : ''].filter(Boolean).join(' · ');
				r.tr = el('tr', { class: it.virtual ? 'is-virtual' : '' }, [
					el('td', { class: 'mgoms-orders-pack-img' }, [it.image ? el('img', { src: it.image, alt: '', loading: 'lazy' }) : null]),
					el('td', {}, [it.name, el('small', { text: it.virtual ? T.packNoShip : (codes || T.packNoCode) })]),
					hasLoc ? el('td', {}, [it.location ? el('span', { class: 'mgoms-orders-pack-loc', text: it.location }) : null]) : null,
					el('td', { class: 'mgoms-orders-num' }, [r.count]),
					el('td', { class: 'mgoms-orders-pack-buttons' }, [r.minus, ' ', r.plus])
				]);
				rows.push(r);
			});
			var finish = el('button', { type: 'button', class: 'button button-primary button-hero', text: T.packFinish });
			var slip = el('button', { type: 'button', class: 'button', text: T.slipOne });
			var stop = el('button', { type: 'button', class: 'button', text: T.packStop });
			var progress = el('strong', { class: 'mgoms-orders-pack-progress' });
			var bar = el('span');
			cur = {
				order: o,
				rows: rows,
				tbody: tbody,
				finish: finish,
				progress: progress,
				bar: bar,
				say: function (text, kind) { msg.textContent = text; msg.className = 'mgoms-orders-pack-msg is-' + kind; }
			};
			packBox.appendChild(el('header', { class: 'mgoms-orders-pack-head' }, [
				el('h3', { text: T.order + ' #' + o.number }),
				el('span', { class: 'mgoms-orders-status', text: D.statuses[o.status] || o.status }),
				o.lock ? el('span', { class: 'mgoms-orders-tag is-lock', text: fmt(T.packMine, o.lock.time) }) : null,
				el('p', { text: [o.customer, o.methods.join(', ')].filter(Boolean).join(' · ') })
			]));
			if (o.packed) { packBox.appendChild(el('p', { class: 'mgoms-orders-pack-msg is-warn', text: fmt(T.packedBefore, o.packed.date, o.packed.user) })); }
			if (o.note) { packBox.appendChild(el('p', { class: 'mgoms-orders-customer-note' }, [el('strong', { text: T.customerNote + ': ' }), o.note])); }
			packBox.appendChild(el('p', { class: 'mgoms-orders-pack-bar', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-label': T.packing }, [bar]));
			packBox.appendChild(input);
			packBox.appendChild(msg);
			packBox.appendChild(el('table', { class: 'mgoms-orders-queue-table mgoms-orders-pack-items' }, [
				el('thead', {}, [el('tr', {}, [el('th'), el('th', { text: T.products }), hasLoc ? el('th', { text: T.location }) : null, el('th', { class: 'mgoms-orders-num', text: T.qty }), el('th')])]),
				tbody
			]));
			var sendBtns = (o.send || []).map(function (l) {
				if (l.disabled) { return el('span', { class: 'button mgoms-orders-send is-disabled', 'aria-disabled': 'true', title: l.hint || '', text: l.text }); }
				var b = el('a', { class: 'button mgoms-orders-send' + (l.color ? ' has-color' : ''), href: l.url, target: '_blank', rel: 'noopener', text: l.text });
				if (l.color) { b.style.setProperty('--mgoms-orders-send-bg', l.color); b.style.setProperty('--mgoms-orders-send-fg', l.text_color || '#1d2327'); }
				if (l.hint) { b.title = l.hint; }
				return b;
			});
			packBox.appendChild(el('p', { class: 'mgoms-orders-pack-foot' }, [progress, ' ', finish, ' ', slip, ' ', stop].concat(sendBtns.length ? [' '].concat(sendBtns) : [])));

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
			stop.addEventListener('click', stopOrder);
			finish.addEventListener('click', function () {
				var counts = {};
				rows.forEach(function (r) { if (!r.item.virtual) { counts[r.item.item_id] = { scanned: r.scanned, manual: r.manual, entered: r.entered }; } });
				var status = statusSel ? statusSel.value : '';
				var save = function () {
					return post('pack_done', { id: o.id, status: status, expect: o.status, counts: JSON.stringify(counts), station: station() });
				};
				finish.disabled = true;
				// E-mails to the customer are confirmed on the page with a second "Finish" (click or command card), never by a dialog
				// a scanner's Enter could answer.
				var run = status && status !== o.status && cur.confirmed !== status
					? post('status', { id: o.id, status: status, dry_run: 1 }).then(function (r) {
						var c = r.changes[0];
						var warn = c && c.warnings && c.warnings.length ? c.warnings.join(' ') : '';
						if (c && ((c.emails && c.emails.length) || warn)) {
							cur.confirmed = status;
							beep(false);
							cur.say((c.emails && c.emails.length ? fmt(T.packEmails, c.emails.join(', ')) + ' ' : '') + warn + (c.emails && c.emails.length ? '' : ' ' + T.finishAgain), 'warn');
							return null;
						}
						return save();
					})
					: save();
				run.then(function (res) {
					if (!res) { finish.disabled = false; return; }
					toast(res.warning ? res.warning : fmt(T.packedDone, res.number));
					if (autoNext.checked) { cur = null; goNext(); } else { closeOrder(); }
				}).catch(function (e) { beep(false); if (cur) { cur.say(e.message, 'error'); } finish.disabled = false; });
			});
			packBox.hidden = false;
			refresh();
			if (!o.packed && cur.finish.disabled) { cur.say(T.scanHere, 'info'); }
			input.focus();
			loadQueue();
		};

		// A started order is never left by accident: finish or stop it first; an untouched one is released before the next opens.
		var leave = function (nextId) {
			if (!cur || String(cur.order.id) === String(nextId || '')) { return Promise.resolve(true); }
			var started = cur.rows.some(function (r) { return r.scanned + r.manual > 0; });
			if (started) { beep(false); cur.say(T.packLeave, 'error'); return Promise.resolve(false); }
			var id = cur.order.id;
			return post('pack_stop', { id: id }).catch(function () { return null; }).then(function () { return true; });
		};
		var failed = function (e, data) {
			beep(false);
			var box = el('p', { class: 'mgoms-orders-pack-msg is-error', role: 'alert' }, [e.message]);
			if (e.code === 'mgoms_orders_pack_locked' && D.canTake) {
				var takeBtn = el('button', { type: 'button', class: 'button', text: T.packTake });
				takeBtn.addEventListener('click', function () { box.remove(); openWith(Object.assign({}, data, { take: 1 })); });
				box.appendChild(document.createTextNode(' '));
				box.appendChild(takeBtn);
			}
			if (cur) { cur.say(e.message, 'error'); } else { packBox.hidden = false; packBox.textContent = ''; packBox.appendChild(box); }
			refInput.select();
			loadQueue();
		};
		var openWith = function (data) {
			leave(data.id).then(function (ok) {
				if (!ok) { return; }
				post('pack_load', Object.assign({ station: station() }, data)).then(renderOrder).catch(function (e) { failed(e, data); });
			});
		};
		var open = function (ref) { if (String(ref || '').trim()) { openWith({ ref: ref }); } };
		var openId = function (id) { openWith({ id: id }); };
		var goNext = function () {
			leave(null).then(function (ok) {
				if (!ok) { return; }
				post('pack_next', { shipping: shipSel.value, station: station() }).then(renderOrder).catch(function (e) {
					beep(false);
					if (cur) { cur.say(e.message, 'error'); } else { closeOrder(); toast(e.message); }
				});
			});
		};
		findForm.addEventListener('submit', function (e) {
			e.preventDefault();
			var v = refInput.value.trim();
			if (commands[v.toUpperCase()]) { refInput.value = ''; command(commands[v.toUpperCase()]); return; }
			open(v);
		});
		nextBtn.addEventListener('click', goNext);
		shipSel.addEventListener('change', loadQueue);
		pack.addEventListener('click', function (e) {
			var b = e.target.closest && e.target.closest('[data-mgoms-orders-pack-open]');
			if (b) { openId(b.getAttribute('data-mgoms-orders-pack-open')); }
		});
		loadQueue();
		window.setInterval(function () {
			if (document.hidden) { return; }
			loadQueue();
			touch(); // The marker stays while the order is open, also when products are confirmed by hand.
		}, 60000);
		if (parseInt(pack.getAttribute('data-open'), 10)) { openId(pack.getAttribute('data-open')); }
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
