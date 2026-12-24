/**
 * RestroGrow modals for the dashboard (instead of the browser's alert / confirm boxes):
 *   rgModal({ title, text, html, icon, tone, confirmText, cancelText, onConfirm }) -> Promise<{ ok, value }>
 *   rgConfirm(message, { title, confirmText, danger })                              -> Promise<boolean>
 *   rgAlert(message, type)                                                          -> Promise
 *   rgUpdatePayment(orderId)  Update payment window for an order card (method + status)
 * window.alert, showSweetConfirm and showSweetAlert are routed here so every message looks the same.
 */
(function () {
  'use strict';
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var ic = function (n) { return '<span class="material-symbols-rounded">' + n + '</span>'; };
  var TONES = { default: ['help', 'orange'], danger: ['warning', 'red'], success: ['check_circle', 'green'], info: ['info', 'blue'], error: ['error', 'red'], warning: ['warning', 'amber'], question: ['help', 'orange'] };
  var open = [];

  // The .rgm-* rules live in studio-ui.css, which only the owner's dashboard loads. Everywhere
  // else - the waiter till, the manager till - every confirm and alert this file has ever shown
  // came up as bare text stacked at the bottom of the page, below the fold, where a waiter being
  // asked "this dish is already with the kitchen, take it off?" might not even see the question.
  // Carried here and added when the page has not got them, the same way ensurePayCss does below.
  function ensureModalCss() {
    if (document.getElementById('rgModalCss')) return;
    var probe = document.createElement('div');
    probe.className = 'rgm-ov';
    probe.style.cssText = '';
    document.body.appendChild(probe);
    var styled = getComputedStyle(probe).position === 'fixed';
    probe.remove();
    if (styled) return;
    var s = document.createElement('style');
    s.id = 'rgModalCss';
    s.textContent =
      '.rgm-ov{position:fixed;inset:0;z-index:20000;display:grid;place-items:center;padding:16px;background:rgba(17,17,17,.45);opacity:0;transition:opacity .18s}' +
      '.rgm-ov.show{opacity:1}' +
      '.rgm{position:relative;width:100%;max-width:440px;max-height:90vh;overflow-y:auto;padding:26px 24px 20px;border-radius:22px;background:#fff;box-shadow:0 30px 70px -24px rgba(17,17,17,.5);text-align:center;transform:translateY(10px) scale(.97);transition:transform .2s;font-family:inherit}' +
      '.rgm-ov.show .rgm{transform:none}' +
      '.rgm-x{position:absolute;top:12px;right:12px;width:34px;height:34px;display:grid;place-items:center;border:0;border-radius:10px;background:transparent;color:#9ca3af;cursor:pointer}' +
      '.rgm-x:hover{background:#f3f4f6;color:#111}' +
      '.rgm-ic{width:56px;height:56px;margin:0 auto 12px;display:grid;place-items:center;border-radius:18px}' +
      '.rgm-ic .material-symbols-rounded{font-size:30px}' +
      '.rgm-ic.t-orange{background:#fff7ed;color:#f97316;box-shadow:0 0 0 6px #fffbf5}' +
      '.rgm-ic.t-red{background:#fef2f2;color:#dc2626;box-shadow:0 0 0 6px #fff8f8}' +
      '.rgm-ic.t-green{background:#f0fdf4;color:#16a34a;box-shadow:0 0 0 6px #f7fef9}' +
      '.rgm-ic.t-blue{background:#eff6ff;color:#2563eb;box-shadow:0 0 0 6px #f7faff}' +
      '.rgm-ic.t-amber{background:#fffbeb;color:#d97706;box-shadow:0 0 0 6px #fffdf5}' +
      '.rgm h3{margin:0 0 6px;color:#111;font-size:1.2rem;font-weight:800}' +
      '.rgm-text{margin:0 auto 4px;max-width:340px;color:#4b5563;font-size:.92rem;line-height:1.5;white-space:pre-line}' +
      '.rgm-err{margin-top:12px;padding:9px 12px;border-radius:10px;background:#fef2f2;color:#b91c1c;font-size:.84rem;font-weight:600}' +
      '.rgm-foot{display:flex;gap:10px;margin-top:20px}' +
      '.rgm-btn{flex:1;height:46px;border:0;border-radius:13px;font:inherit;font-size:.94rem;font-weight:800;cursor:pointer}' +
      '.rgm-cancel{background:#f3f4f6;color:#374151}.rgm-cancel:hover{background:#e5e7eb}' +
      '.rgm-ok.t-orange{background:#f97316;color:#fff;box-shadow:0 10px 20px -12px rgba(249,115,22,.9)}.rgm-ok.t-orange:hover{background:#ea580c}' +
      '.rgm-ok.t-red{background:#dc2626;color:#fff;box-shadow:0 10px 20px -12px rgba(220,38,38,.8)}.rgm-ok.t-red:hover{background:#b91c1c}' +
      '.rgm-btn:disabled{opacity:.65;cursor:default}' +
      '.rgm-btn .loading-spinner{width:14px;height:14px;margin-right:6px;vertical-align:-2px}';
    document.head.appendChild(s);
  }

  window.rgModal = function (o) {
    o = o || {};
    ensureModalCss();
    return new Promise(function (resolve) {
      var tone = TONES[o.tone] ? o.tone : 'default';
      var ov = document.createElement('div');
      ov.className = 'rgm-ov';
      ov.innerHTML = '<div class="rgm" role="dialog" aria-modal="true" aria-labelledby="rgmT">' +
        '<button type="button" class="rgm-x" aria-label="Close">' + ic('close') + '</button>' +
        (o.icon !== false ? '<span class="rgm-ic t-' + TONES[tone][1] + '">' + ic(o.icon || TONES[tone][0]) + '</span>' : '') +
        '<h3 id="rgmT">' + esc(o.title || 'Are you sure?') + '</h3>' +
        (o.text ? '<p class="rgm-text">' + esc(o.text) + '</p>' : '') + (o.html || '') +
        '<div class="rgm-err" hidden></div>' +
        '<div class="rgm-foot">' + (o.cancelText === null ? '' : '<button type="button" class="rgm-btn rgm-cancel">' + esc(o.cancelText || 'Cancel') + '</button>') +
        '<button type="button" class="rgm-btn rgm-ok t-' + (tone === 'danger' || tone === 'error' ? 'red' : 'orange') + '">' + esc(o.confirmText || 'OK') + '</button></div></div>';
      document.body.appendChild(ov);
      open.push(ov);
      var card = ov.querySelector('.rgm'), ok = ov.querySelector('.rgm-ok'), err = ov.querySelector('.rgm-err');
      requestAnimationFrame(function () { ov.classList.add('show'); });
      var done = false;
      var close = function (res) {
        if (done) return; done = true;
        ov.classList.remove('show');
        open.splice(open.indexOf(ov), 1);
        setTimeout(function () { ov.remove(); }, 180);
        document.removeEventListener('keydown', key, true);
        resolve(res);
      };
      var key = function (e) {
        if (open[open.length - 1] !== ov) return;
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close({ ok: false }); }
        if (e.key === 'Enter' && e.target.tagName !== 'TEXTAREA' && e.target.tagName !== 'BUTTON') { e.preventDefault(); ok.click(); }
      };
      document.addEventListener('keydown', key, true);
      ov.addEventListener('click', function (e) { if (e.target === ov || e.target.closest('.rgm-x') || e.target.closest('.rgm-cancel')) close({ ok: false }); });
      ok.addEventListener('click', function () {
        if (!o.onConfirm) { close({ ok: true }); return; }
        ok.disabled = true; err.hidden = true;
        var label = ok.textContent; ok.innerHTML = '<span class="loading-spinner"></span>' + esc(label);
        Promise.resolve().then(function () { return o.onConfirm(card); }).then(function (v) {
          if (v === false) { ok.disabled = false; ok.textContent = label; return; }
          close({ ok: true, value: v });
        }).catch(function (e2) { ok.disabled = false; ok.textContent = label; err.textContent = (e2 && e2.message) || 'Something went wrong'; err.hidden = false; });
      });
      if (typeof o.onOpen === 'function') o.onOpen(card);
      setTimeout(function () { (card.querySelector('[autofocus]') || ok).focus(); }, 60);
    });
  };
  window.rgConfirm = function (message, opts) {
    opts = opts || {};
    var danger = opts.danger != null ? opts.danger : /cancel|delete|discard|remove|reject|refund/i.test((opts.title || '') + ' ' + message);
    return window.rgModal({ title: opts.title || 'Are you sure?', text: message, tone: danger ? 'danger' : 'default', icon: opts.icon, confirmText: opts.confirmText || (danger ? 'Yes, continue' : 'Yes'), cancelText: opts.cancelText || 'No, go back' })
      .then(function (r) { return !!r.ok; });
  };
  window.rgAlert = function (message, type) {
    var t = /^(success|error|warning|info)$/.test(type) ? type : (/error|fail|could not|cannot|invalid|not found/i.test(String(message)) ? 'error' : /saved|success|updated|done|created|added|sent/i.test(String(message)) ? 'success' : 'info');
    var titles = { success: 'Done', error: 'Something went wrong', warning: 'Please check', info: 'Note' };
    return window.rgModal({ title: titles[t], text: String(message == null ? '' : message), tone: t, confirmText: 'OK', cancelText: null });
  };
  // the browser's alert() becomes the same modal (it never returned anything, so nothing changes for callers)
  window.alert = function (m) { window.rgAlert(m); };
  // the app's SweetAlert helpers show the same modal too (same return values)
  function routeHelpers() {
    window.showSweetConfirm = function (message, title) { return window.rgConfirm(message, { title: title }); };
    window.showSweetAlert = function (message, type) { return window.rgAlert(message, type); };
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', routeHelpers); else routeHelpers();

  /* ── Update payment (order cards): how it was paid + paid / part paid / unpaid / refunded ── */
  var NEXT_PAY = { Pending: ['Paid', 'Partially Paid', 'Refunded'], Paid: ['Refunded', 'Partially Paid'], 'Partially Paid': ['Paid', 'Refunded'], Refunded: [] };
  var PAY_LABEL = { Paid: 'Paid', 'Partially Paid': 'Part paid', Pending: 'Not paid yet', Refunded: 'Refunded' };
  var METHODS = [['Cash', 'payments'], ['UPI', 'qr_code_2'], ['Card', 'credit_card'], ['Online', 'language'], ['Wallet', 'account_balance_wallet']];
  // Nepal has no UPI: its wallets are eSewa and Khalti (api/update_payment_status.php accepts both)
  var METHODS_NP = [['Cash', 'payments'], ['eSewa', 'account_balance_wallet'], ['Khalti', 'account_balance_wallet'], ['Card', 'credit_card'], ['Online', 'language'], ['Wallet', 'account_balance_wallet']];

  function icFor(name) {
    var n = String(name || '').toLowerCase();
    if (/cash/.test(n)) return 'payments';
    if (/upi|qr|fonepay|phonepe|gpay|paytm/.test(n)) return 'qr_code_2';
    if (/card|visa|master/.test(n)) return 'credit_card';
    if (/esewa|khalti|wallet/.test(n)) return 'account_balance_wallet';
    if (/online|net|bank/.test(n)) return 'language';
    return 'payments';
  }

  // The restaurant's own methods (Settings › Payment Methods) — the same list the POS pays with, so
  // a method added there shows up here too instead of this window offering its own fixed five.
  // Falls back to the fixed list if the call fails, so the window always opens.
  var ownMethods = null;
  function loadMethods() {
    if (ownMethods) return Promise.resolve(ownMethods);
    return fetch('../api/get_payment_methods.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        var list = (d && d.success && Array.isArray(d.data) ? d.data : []).filter(function (m) { return +m.is_active === 1; });
        if (!list.length) throw new Error('none');
        ownMethods = list.map(function (m) {
          return { name: m.method_name, icon: icFor(m.method_name), upi: m.upi_id || '', qr: m.qr_code_url || '', payee: m.payee_name || '' };
        });
        return ownMethods;
      })
      .catch(function () {
        var fixed = (window.restaurantCountryCode === 'NP' ? METHODS_NP : METHODS);
        ownMethods = fixed.map(function (m) { return { name: m[0], icon: m[1], upi: '', qr: '', payee: '' }; });
        return ownMethods;
      });
  }
  // The .rgp-* rules live in studio-ui.css, which only the owner dashboard loads — so on the waiter
  // and manager tills this window has always come up as unstyled rows. Carry them and add them when
  // the page has not got them, the same way upi-pay.js does for its sheet.
  function ensurePayCss() {
    if (document.getElementById('rgPayCss')) return;
    var probe = document.createElement('div');
    probe.className = 'rgp-opts';
    document.body.appendChild(probe);
    var styled = getComputedStyle(probe).display === 'grid';
    probe.remove();
    if (styled) return;
    var s = document.createElement('style');
    s.id = 'rgPayCss';
    s.textContent =
      '.rgp-sum{display:flex;justify-content:space-between;gap:12px;padding:11px 13px;border:1px solid #e5e7eb;border-radius:12px;background:#f9fafb;margin-bottom:14px}' +
      '.rgp-sum small{display:block;color:#6b7280;font-size:.72rem;font-weight:600}' +
      '.rgp-sum b{font-size:.95rem;font-weight:800}.rgp-sum .r{text-align:right}' +
      '.rgp-l{margin:12px 0 7px;color:#374151;font-size:.8rem;font-weight:800}' +
      '.rgp-hint{color:#9ca3af;font-size:.72rem;font-weight:600}' +
      '.rgp-opts{display:grid;grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:8px}' +
      '.rgp-opts button{display:inline-flex;align-items:center;justify-content:center;gap:6px;height:42px;padding:0 10px;border:1.5px solid #e5e7eb;border-radius:12px;background:#fff;color:#111;font:inherit;font-size:.86rem;font-weight:700;cursor:pointer}' +
      '.rgp-opts button .material-symbols-rounded{font-size:18px;color:#9ca3af}' +
      '.rgp-opts button.on{border-color:#f97316;background:#fff7ed;color:#c2410c;box-shadow:0 0 0 3px rgba(249,115,22,.14)}' +
      '.rgp-opts button.on .material-symbols-rounded{color:#f97316}' +
      '.rgp-opts button:disabled{opacity:.4;cursor:not-allowed}' +
      '.rgp-amts{display:grid;grid-template-columns:minmax(0,1fr);gap:8px;margin-top:10px}.rgp-amts:empty{display:none}' +
      '.rgp-amt{display:flex;align-items:center;gap:8px}' +
      '.rgp-amt label{flex:0 0 86px;overflow:hidden;color:#374151;font-size:.82rem;font-weight:700;white-space:nowrap;text-overflow:ellipsis}' +
      '.rgp-amt input{flex:1 1 60px;min-width:0;width:100%;height:40px;padding:0 11px;border:1.5px solid #e5e7eb;border-radius:10px;background:#fff;color:#111;font:inherit;font-size:.9rem;font-weight:700}' +
      '.rgp-qr{flex-shrink:0;height:40px;padding:0 12px;border:0;border-radius:10px;background:#0f4c5c;color:#fff;font:inherit;font-size:.78rem;font-weight:700;white-space:nowrap;cursor:pointer}' +
      '.rgp-bal{margin-top:8px;font-size:.82rem;font-weight:700}.rgp-bal:empty{display:none}' +
      '.rgp-bal .ok{color:#15803d}.rgp-bal .bad{color:#b45309}' +
      '.rgp-note{margin:14px 0 0;color:#6b7280;font-size:.8rem;line-height:1.45}.rgp-note b{color:#111}';
    document.head.appendChild(s);
  }

  /** opts.preset — the payment status to open with already picked ("Mark paid" opens on Paid). */
  window.rgUpdatePayment = function (orderId, opts) {
    ensurePayCss();
    loadMethods().then(function (mm) { openPayment(orderId, mm, opts || {}); });
  };

  function openPayment(orderId, own, opts) {
    var o = (window._rgOrders || {})[orderId];
    // A silent return is how this went unnoticed: the button looked dead rather than broken. Say so.
    if (!o) {
      if (window.showNotification) window.showNotification('Could not read that order — refresh the list and try again.', 'error');
      return;
    }
    var cur = o.payment_status || 'Pending', method = o.payment_method || 'Cash';
    // An unsettled order carries "Due" as its method — a placeholder for "nothing collected
    // yet", not a way to pay. The window opened on it, so settling a cash sale meant switching
    // off Due first. Open on cash instead. This only changes what starts selected: "method"
    // still holds what the order says, so Due stays among the choices, and the save still
    // compares against it to notice that the method has changed.
    var openOn = method;
    if (!openOn || openOn === 'Due') {
      var cashM = own.filter(function (m) { return /^cash$/i.test(m.name || ''); })[0];
      openOn = cashM ? cashM.name : (own[0] ? own[0].name : 'Cash');
    }
    // what the status buttons open on — the order's own state unless the caller asked for another
    var preset = (opts && opts.preset) || cur;
    var total = Math.max(+o.total || 0, 0);
    var fmt = function (n) { return typeof window.formatCurrency === 'function' ? window.formatCurrency(n) : '₹' + (+n || 0).toFixed(2); };
    var money = fmt(o.total);
    var statuses = [cur].concat(NEXT_PAY[cur] || []);
    var mList = own.slice();
    if (!mList.some(function (m) { return m.name === method; })) mList.push({ name: method, icon: icFor(method), upi: '', qr: '', payee: '' });

    // How much is being collected, per method. The whole bill starts on whichever method the order
    // already names, so the common case — one method, the full amount — is one tap and done.
    var due = total;
    var amt = {};        // method name -> amount
    var touched = {};    // the cashier typed this one themselves, so stop auto-filling it
    amt[openOn] = due;

    var html = '<div class="rgp">' +
      '<div class="rgp-sum"><div><small>Order</small><b>#' + esc(o.order_number || o.id) + '</b></div><div class="r"><small>Total</small><b>' + esc(money) + '</b></div></div>' +
      '<div class="rgp-l">Paid by <span class="rgp-hint">tap more than one to split the bill</span></div>' +
      '<div class="rgp-opts" data-g="m">' + mList.map(function (m) { return '<button type="button" data-v="' + esc(m.name) + '"' + (m.name === openOn ? ' class="on"' : '') + '>' + ic(m.icon) + esc(m.name) + '</button>'; }).join('') + '</div>' +
      '<div class="rgp-amts" data-g="amts"></div>' +
      '<div class="rgp-bal" data-g="bal"></div>' +
      '<div class="rgp-l">Payment</div><div class="rgp-opts" data-g="s">' + ['Paid', 'Partially Paid', 'Pending', 'Refunded'].map(function (s) {
        var allowed = statuses.indexOf(s) >= 0;
        return '<button type="button" data-v="' + s + '"' + (s === preset && allowed ? ' class="on"' : '') + (allowed ? '' : ' disabled title="Not possible from ' + esc(PAY_LABEL[cur]) + '"') + '>' + ic({ Paid: 'check_circle', 'Partially Paid': 'pending', Pending: 'schedule', Refunded: 'undo' }[s]) + PAY_LABEL[s] + '</button>';
      }).join('') + '</div>' +
      '<p class="rgp-note">Now: <b>' + esc(PAY_LABEL[cur] || cur) + ' · ' + esc(method) + '</b>. A paid order can be refunded but not set back to unpaid.</p></div>';
    window.rgModal({
      title: 'Update payment', icon: 'payments', html: html, confirmText: 'Save', cancelText: 'Cancel',
      onOpen: function (card) {
        var amtsBox = card.querySelector('[data-g=amts]'), balBox = card.querySelector('[data-g=bal]');
        var byName = {};
        mList.forEach(function (m) { byName[m.name] = m; });

        function chosen() {
          return Array.prototype.map.call(card.querySelectorAll('[data-g=m] button.on'), function (b) { return b.dataset.v; });
        }
        function statusNow() {
          var s = card.querySelector('[data-g=s] .on');
          return s ? s.dataset.v : cur;
        }

        /**
         * Spreads what is left over the methods the cashier has not typed into. Type 300 against
         * Cash on a 599 bill and the QR beside it becomes 299 by itself — which is the whole point:
         * nobody should be doing that subtraction at a counter with a queue.
         */
        function balance(skip) {
          var picked = chosen();
          var used = 0;
          picked.forEach(function (n) { if (n !== skip && touched[n]) used += (+amt[n] || 0); });
          if (skip) used += (+amt[skip] || 0);
          var open = picked.filter(function (n) { return n !== skip && !touched[n]; });
          var left = Math.round((due - used) * 100) / 100;
          if (open.length) {
            var each = Math.round((left / open.length) * 100) / 100;
            open.forEach(function (n, i) { amt[n] = i === open.length - 1 ? Math.round((left - each * (open.length - 1)) * 100) / 100 : each; });
          }
          picked.forEach(function (n) { if (!(n in amt)) amt[n] = 0; });
          Object.keys(amt).forEach(function (n) { if (picked.indexOf(n) === -1) { delete amt[n]; delete touched[n]; } });
        }

        function paint() {
          var picked = chosen();
          var split = picked.length > 1;
          // one method taking the whole bill needs no amount box — that is the usual case
          amtsBox.innerHTML = (!split && !touched[picked[0]]) ? '' : picked.map(function (n) {
            var m = byName[n] || { name: n }, v = (+amt[n] || 0).toFixed(2);
            return '<div class="rgp-amt"><label>' + esc(n) + '</label>' +
              '<input type="number" step="0.01" min="0" inputmode="decimal" data-amt="' + esc(n) + '" value="' + v + '">' +
              ((m.upi || m.qr) ? '<button type="button" class="rgp-qr" data-qr="' + esc(n) + '">Show QR</button>' : '') +
              '</div>';
          }).join('');

          var entered = picked.reduce(function (t, n) { return t + (+amt[n] || 0); }, 0);
          var diff = Math.round((due - entered) * 100) / 100;
          if (!split && !touched[picked[0]]) balBox.innerHTML = '';
          else if (Math.abs(diff) < 0.01) balBox.innerHTML = '<span class="ok">Adds up to ' + esc(fmt(due)) + '</span>';
          else if (diff > 0) balBox.innerHTML = '<span class="bad">' + esc(fmt(diff)) + ' still to put somewhere</span>';
          else balBox.innerHTML = '<span class="bad">' + esc(fmt(-diff)) + ' more than the bill</span>';
        }

        card.addEventListener('click', function (e) {
          var qr = e.target.closest('.rgp-qr');
          if (qr) {
            var n = qr.dataset.qr, m = byName[n] || {};
            if (!window.rgUpiPay) return;
            window.rgUpiPay.show({
              upi: m.upi, name: m.payee || '', amount: +amt[n] || 0,
              note: 'Order ' + (o.order_number || o.id), ref: String(o.order_number || o.id),
              currency: 'INR', symbol: fmt(0).replace(/[\d.,\s]/g, ''), label: n,
              qrImage: m.qr ? '../' + m.qr : ''
            });
            return;
          }
          var b = e.target.closest('.rgp-opts button');
          if (!b || b.disabled) return;
          if (b.parentNode.dataset.g === 'm') {
            // methods multi-select, so a bill can be split; never leave zero picked
            b.classList.toggle('on');
            if (!chosen().length) b.classList.add('on');
            balance(null);
          } else {
            b.parentNode.querySelectorAll('button').forEach(function (x) { x.classList.toggle('on', x === b); });
          }
          paint();
        });

        card.addEventListener('input', function (e) {
          var box = e.target.closest('[data-amt]');
          if (!box) return;
          var n = box.dataset.amt;
          touched[n] = true;
          amt[n] = Math.max(parseFloat(box.value) || 0, 0);
          balance(n);
          // redraw the others without stealing the cursor from the box being typed in
          Array.prototype.forEach.call(card.querySelectorAll('[data-amt]'), function (i) {
            if (i !== box) i.value = (+amt[i.dataset.amt] || 0).toFixed(2);
          });
          var picked = chosen();
          var entered = picked.reduce(function (t, k) { return t + (+amt[k] || 0); }, 0);
          var diff = Math.round((due - entered) * 100) / 100;
          balBox.innerHTML = Math.abs(diff) < 0.01 ? '<span class="ok">Adds up to ' + esc(fmt(due)) + '</span>'
            : diff > 0 ? '<span class="bad">' + esc(fmt(diff)) + ' still to put somewhere</span>'
            : '<span class="bad">' + esc(fmt(-diff)) + ' more than the bill</span>';
          Array.prototype.forEach.call(card.querySelectorAll('.rgp-qr'), function (q) {
            q.textContent = 'Show QR' + ((+amt[q.dataset.qr] || 0) > 0 ? ' · ' + fmt(amt[q.dataset.qr]) : '');
          });
        });

        paint();
      },
      onConfirm: function (card) {
        var picked = Array.prototype.map.call(card.querySelectorAll('[data-g=m] button.on'), function (b) { return b.dataset.v; });
        var s = (card.querySelector('[data-g=s] .on') || {}).dataset;
        var nm = picked[0] || method, ns = s ? s.v : cur;
        var split = picked.length > 1;
        if (!split && nm === method && ns === cur) return true;

        var body = new URLSearchParams({ orderId: String(orderId), status: ns });
        if (nm !== method) body.append('payment_method', nm);
        if (split && ns === 'Paid') {
          var rows = picked.map(function (n) { return { method: n, amount: Math.round((+amt[n] || 0) * 100) / 100 }; })
                           .filter(function (r) { return r.amount > 0; });
          var sum = rows.reduce(function (t, r) { return t + r.amount; }, 0);
          if (Math.abs(sum - due) > 0.01) {
            throw new Error('The amounts add up to ' + fmt(sum) + ', but the bill is ' + fmt(due) + '.');
          }
          body.append('splits', JSON.stringify(rows));
        }
        return fetch('../api/update_payment_status.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (!d.success) {
              // part of this bill was already paid — put the real figure in and let them retry
              if (typeof d.due === 'number') { due = d.due; touched = {}; }
              throw new Error(d.message || 'Could not update the payment');
            }
            if (typeof window.showNotification === 'function') window.showNotification('Payment updated: ' + (PAY_LABEL[ns] || ns) + ' · ' + nm, 'success');
            if (document.getElementById('onlineOrdersList') && typeof window.loadOnlineOrders === 'function') window.loadOnlineOrders();
            if (document.getElementById('ordersList') && typeof window.loadOrders === 'function') window.loadOrders();
            return true;
          });
      }
    });
  };
})();
