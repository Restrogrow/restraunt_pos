/**
 * Kitchen Order Tickets (KOT page): ticket-style cards and stage chips with counts.
 * script.js displayKOTOrders() hands the loaded tickets to window.rgKotRender(kots).
 * Buttons call the same functions as before: printKOT, updateKOTStatus, completeKOT, cancelKOT.
 * Bar Order Tickets (BOT, station 'bar', config/prep_stations.php) show as BOT cards; a restaurant
 * with a bar (window.rgKotHasBar from get_kot.php has_bar) opens them from the sidebar's BOT link; KOT shows only kitchen tickets.
 */
(function () {
  'use strict';
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var ic = function (n) { return '<span class="material-symbols-rounded">' + n + '</span>'; };
  var STAGE = { Pending: ['New', 'amber', 'fiber_new'], Preparing: ['In kitchen', 'orange', 'skillet'], Ready: ['Ready', 'green', 'check_circle'], Completed: ['Completed', 'done', 'task_alt'], Cancelled: ['Cancelled', 'red', 'block'] };
  var state = { stage: '', station: '', kots: [] };
  try { state.stage = localStorage.getItem('rg_kot_stage') || ''; state.station = localStorage.getItem('rg_kot_station') || ''; } catch (e) {}
  function isBar(k) { return k.station === 'bar'; }

  function statusOf(k) { return k.kot_status || k.status || 'Pending'; }
  function parseTime(s) { var t = new Date(String(s || '').replace(' ', 'T')); return isNaN(t) ? null : t; }
  function age(t) {
    if (!t) return '';
    var m = Math.max(0, Math.round((Date.now() - t) / 60000));
    if (m < 60) return m + ' min';
    if (m < 1440) return Math.floor(m / 60) + ' h ' + (m % 60) + ' min';
    return Math.floor(m / 1440) + ' d ' + Math.floor((m % 1440) / 60) + ' h';
  }
  function ageClass(t, st) {
    if (!t || (st !== 'Pending' && st !== 'Preparing')) return 'calm';
    var m = (Date.now() - t) / 60000;
    return m >= 20 ? 'late' : m >= 10 ? 'warn' : 'ok';
  }
  // add-ons for the whole order (not on a dish) travel in the ticket note: [Add-ons: Raita x2, ...]
  function orderAddons(k) { var m = (k.notes || '').match(/\[Add-ons:\s*([^\]]+)\]/); return m ? m[1].trim() : ''; }
  function pay(k) { var m = (k.notes || '').match(/\[Payment:\s*([^\]]+)\]/); return m ? m[1].trim() : 'Cash'; }

  function card(k, n) {
    var st = statusOf(k), S = STAGE[st] || [st, 'done', 'receipt_long'], bar = isBar(k);
    if (bar && st === 'Preparing') S = ['At the bar', S[1], 'local_bar'];
    var t = parseTime(k.created_at), id = parseInt(k.id, 10);
    var table = k.table_number ? 'Table ' + esc(k.table_number) + (k.area_name ? ' · ' + esc(k.area_name) : '') : 'Takeaway';
    var items = Array.isArray(k.items) ? k.items : [];
    var qty = items.reduce(function (a, it) { return a + (+it.quantity || 0); }, 0);
    var who = k.customer_name && k.customer_name !== 'Table Customer' && k.customer_name !== 'Takeaway' ? k.customer_name : '';
    // One-step kitchens (Settings > Ordering > Kitchen ticket steps) never pass a ticket through
    // "cooking" then "ready" — it goes in and it comes out — so every live ticket gets the one
    // button that finishes it, and the chips for those two states are not drawn at all.
    var main = simpleFlow() && st !== 'Completed' && st !== 'Cancelled'
      ? '<button type="button" class="kt-main done" onclick="completeKOT(' + id + ')">' + ic('done_all') + 'Complete order</button>'
      : st === 'Pending' ? '<button type="button" class="kt-main" onclick="updateKOTStatus(' + id + ', \'Preparing\')">' + ic(bar ? 'local_bar' : 'skillet') + (bar ? 'Start making' : 'Start cooking') + '</button>'
      : st === 'Preparing' ? '<button type="button" class="kt-main go" onclick="updateKOTStatus(' + id + ', \'Ready\')">' + ic('check_circle') + 'Mark as ready</button>'
      : st === 'Ready' ? '<button type="button" class="kt-main done" onclick="completeKOT(' + id + ')">' + ic('done_all') + 'Complete order</button>'
      : '<span class="kt-main flat">' + ic(S[2]) + esc(S[0]) + '</span>';
    return '<div class="kot-order-card kt kt-' + S[1] + (bar ? ' kt-bar' : '') + '" data-status="' + esc(st) + '" data-kot-id="' + id + '">' +
      '<div class="kt-top"><span class="kt-n">' + n + '</span><div class="kt-id"><small>' + (bar ? ic('local_bar') + 'BOT · Bar' : 'KOT') + '</small><b>#' + esc(k.kot_number || k.id) + '</b></div>' +
      '<span class="kt-age ' + ageClass(t, st) + '" data-t="' + (t ? t.getTime() : '') + '" data-st="' + esc(st) + '" title="' + (t ? esc(t.toLocaleString()) : '') + '">' + ic('timer') + '<span>' + age(t) + '</span></span></div>' +
      '<div class="kt-meta"><span class="kt-st">' + esc(S[0]) + '</span><span class="kt-chip">' + ic(k.table_number ? 'table_restaurant' : 'shopping_bag') + table + '</span><span class="kt-chip pay">' + ic(pay(k) === 'Cash' ? 'payments' : 'qr_code_2') + esc(pay(k)) + '</span></div>' +
      (who ? '<div class="kt-who">' + ic('person') + '<span>' + esc(who) + (k.customer_phone ? ' · <a href="tel:' + esc(String(k.customer_phone).replace(/[^0-9+]/g, '')) + '">' + esc(k.customer_phone) + '</a>' : '') + '</span></div>' : '') +
      '<div class="kt-perf" aria-hidden="true"></div>' +
      '<div class="kt-items"><div class="kt-items-h">' + items.length + ' dish' + (items.length === 1 ? '' : 'es') + ' · ' + qty + ' item' + (qty === 1 ? '' : 's') + '</div>' +
      items.map(function (it) {
        var note = it.notes || it.special_instructions;
        var adds = Array.isArray(it.addons) ? it.addons : [];
        return '<div class="kt-item' + (it.addon_name ? ' kt-extra' : '') + '"><span class="kt-q">' + (+it.quantity || 1) + '</span><div><b>' + esc(it.item_name || it.name) + (it.addon_name ? ' <em class="kt-tag">Add-on</em>' : '') + '</b>' +
          (adds.length ? '<em class="kt-add">+ ' + adds.map(function (a) { return esc(a.name); }).join(', ') + '</em>' : '') +
          (note ? '<small>' + ic('edit_note') + esc(note) + '</small>' : '') + '</div></div>';
      }).join('') + (orderAddons(k) ? '<div class="kt-item kt-extra"><span class="kt-q">' + ic('add_circle') + '</span><div><b>Add-ons</b><em class="kt-add">' + esc(orderAddons(k)) + '</em></div></div>' : '') + '</div>' +
      '<div class="kt-foot">' + main + '<button type="button" class="kt-rb" title="Print ' + (bar ? 'BOT' : 'KOT') + '" aria-label="Print ' + (bar ? 'BOT' : 'KOT') + '" onclick="printKOT(' + id + ')">' + ic('print') + '</button>' +
      // The guest's bill for this ticket, for a table that asks to see what it has had before it
      // pays. Only where the ticket knows its order: tickets made before kot.order_id existed get
      // no button rather than one that opens nothing.
      (+k.order_id ? '<button type="button" class="kt-rb" title="Print bill" aria-label="Print bill" onclick="printOrder(' + (+k.order_id) + ')">' + ic('receipt_long') + '</button>' : '') +
      (st !== 'Completed' && st !== 'Cancelled' ? '<button type="button" class="kt-rb red" title="Cancel ' + (bar ? 'BOT' : 'KOT') + '" aria-label="Cancel ' + (bar ? 'BOT' : 'KOT') + '" onclick="cancelKOT(' + id + ')">' + ic('block') + '</button>' : '') + '</div></div>';
  }

  // KOT or BOT: the sidebar's KOT and BOT links (views/dashboard.php, data-kt-station) each open
  // only their own tickets; nothing set yet = the kitchen's
  // Settings > Ordering > Kitchen ticket steps. script.js sets it from get_kot.php on every load.
  function simpleFlow() { return window.rgKotFlow === 'simple'; }
  function station() { return state.station === 'bar' ? 'bar' : 'kitchen'; }
  // Which board this device is on. kot-autoprint.js needs it: rgKotRender below is handed every
  // ticket and only filters to draw, so without this a bar counter with automatic printing on
  // would also spit out the kitchen's tickets.
  window.rgKotStation = station;
  function stationKots() {
    return state.kots.filter(function (k) { return station() === 'bar' ? isBar(k) : !isBar(k); });
  }

  function chips() {
    var bar = document.getElementById('rgKotStages');
    var list = document.getElementById('kotList');
    if (!list) return;
    if (!bar) { bar = document.createElement('div'); bar.id = 'rgKotStages'; bar.className = 'kt-stages'; list.parentNode.insertBefore(bar, list); }
    var pool = stationKots();
    var c = function (v) { return pool.filter(function (k) { return !v || statusOf(k) === v; }).length; };
    var making = station() === 'bar' ? ['At the bar', 'local_bar'] : ['In kitchen', 'skillet'];
    var stages = simpleFlow()
      ? [['', 'All tickets', 'receipt_long'], ['Pending', 'To do', 'fiber_new'], ['Completed', 'Done', 'task_alt']]
      : [['', 'All tickets', 'receipt_long'], ['Pending', 'New', 'fiber_new'], ['Preparing', making[0], making[1]], ['Ready', 'Ready', 'check_circle']];
    // a stage that is no longer offered must not stay selected, or the board looks empty for ever
    if (!stages.some(function (x) { return x[0] === state.stage; })) state.stage = '';
    bar.innerHTML = stages.map(function (x) {
      return '<button type="button" class="kt-stage' + (state.stage === x[0] ? ' on' : '') + (x[0] ? ' s-' + x[0].toLowerCase() : '') + '" data-kt-stage="' + x[0] + '">' + ic(x[2]) + x[1] + '<em>' + c(x[0]) + '</em></button>';
    }).join('');
  }

  // the page title follows the link: KOT (kitchen) or BOT (bar)
  var HEAD = {
    kitchen: ['Kitchen Order Ticket (KOT)', 'View and manage kitchen orders'],
    bar: ['Bar Order Ticket (BOT)', 'Drinks made at the bar, on their own ticket']
  };
  function heading(where) {
    var h = document.querySelector('#kotPage .page-header h1'), p = document.querySelector('#kotPage .page-header p');
    if (h) h.textContent = HEAD[where][0];
    if (p) p.textContent = HEAD[where][1];
  }

  window.rgKotRender = function (kots) {
    state.kots = Array.isArray(kots) ? kots : [];
    var list = document.getElementById('kotList');
    if (!list) return;
    chips();
    var pool = stationKots();
    var shown = pool.filter(function (k) { return !state.stage || statusOf(k) === state.stage; });
    var where = station();
    heading(where);
    var place = { kitchen: ['kitchen', 'the kitchen', 'soup_kitchen'], bar: ['bar', 'the bar', 'local_bar'] }[where];
    // nothing made at the bar yet: say how to send drinks there
    var hint = where === 'bar' && !window.rgKotHasBar ? 'Nothing is made at the bar yet. In Menu › Categories, press <b>Kitchen / Bar</b> on your drinks category and choose Bar.' : 'New orders sent to ' + place[1] + ' show up here.';
    if (!pool.length) { list.innerHTML = '<div class="kt-empty">' + ic(place[2]) + '<b>No ' + place[0] + ' tickets right now</b><span>' + hint + '</span>' + '</div>'; return; }
    if (!shown.length) { list.innerHTML = '<div class="kt-empty">' + ic('filter_alt') + '<b>No ' + esc((STAGE[state.stage] || [state.stage])[0]).toLowerCase() + ' tickets</b><button type="button" data-kt-stage="">Show all ' + pool.length + ' tickets</button></div>'; return; }
    list.innerHTML = shown.map(function (k, i) { return card(k, i + 1); }).join('');
  };

  document.addEventListener('click', function (e) {
    var s = e.target.closest('[data-kt-station]');
    if (s) {
      state.station = s.dataset.ktStation;
      try { localStorage.setItem('rg_kot_station', state.station); } catch (er) {}
      window.rgKotRender(state.kots);
      return;
    }
    var b = e.target.closest('[data-kt-stage]');
    if (!b) return;
    state.stage = b.dataset.ktStage;
    try { localStorage.setItem('rg_kot_stage', state.stage); } catch (er) {}
    window.rgKotRender(state.kots);
  });
  // keep the waiting time fresh without reloading
  setInterval(function () {
    document.querySelectorAll('.kt-age[data-t]').forEach(function (el) {
      var t = +el.dataset.t; if (!t) return;
      el.querySelector('span').textContent = age(new Date(t));
      el.className = 'kt-age ' + ageClass(new Date(t), el.dataset.st);
    });
  }, 30000);
})();

/* ── Kitchen ticket steps (Settings › Ordering) ───────────────────────────────────────────────
   Three states earn their keep in a kitchen with a pass; in a small one they are three presses
   per ticket that nobody makes, and then the board means nothing. Saved on the account rather
   than the device, because the counter and the kitchen screen have to agree on what the button
   on a ticket does. config/kot_flow.php holds it; get_kot.php hands it to the board. */
window.paintKotFlowHint = function () {
  var sel = document.getElementById('kotFlowSelect');
  var hint = document.getElementById('kotFlowHint');
  if (!sel || !hint) return;
  hint.textContent = sel.value === 'simple'
    ? 'A ticket shows one button: Complete order. The "cooking" and "ready" chips are not shown at all.'
    : 'A ticket is taken through Start cooking, then Mark as ready, then Complete order.';
};

window.saveKotFlow = async function (value) {
  // app_settings.php reads $_POST, so form-encoded and not JSON
  var res = await fetch('../api/app_settings.php', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: 'kot_flow=' + encodeURIComponent(value)
  });
  var data = await res.json();
  if (!data || !data.success) throw new Error((data && data.message) || 'Could not save');
  window.rgKotFlow = value;                       // the board redraws to this at once
  if (window.rgKotRender && window.allKOTs) window.rgKotRender(window.allKOTs);
  return true;
};

document.addEventListener('DOMContentLoaded', function () {
  var sel = document.getElementById('kotFlowSelect');
  if (!sel) return;
  // what the account is set to, straight from the tickets call the board already makes
  fetch('../api/get_kot.php', { credentials: 'same-origin', cache: 'no-store' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (d && d.success) { sel.value = d.kot_flow === 'simple' ? 'simple' : 'full'; window.rgKotFlow = sel.value; }
      window.paintKotFlowHint();
      if (window.stSyncMirrors) window.stSyncMirrors();
    })
    .catch(function () { window.paintKotFlowHint(); });

  sel.addEventListener('change', function () {
    var showMsg = typeof showMessage !== 'undefined' ? showMessage : (window.showNotification || alert);
    window.paintKotFlowHint();
    window.saveKotFlow(sel.value)
      .then(function () { showMsg(sel.value === 'simple' ? 'Kitchen tickets now take one step.' : 'Kitchen tickets now take three steps.', 'success'); })
      .catch(function (e) { showMsg(e.message || 'Could not save', 'error'); });
  });
});

/* ── After a ticket goes to the kitchen (Settings › Ordering) ─────────────────────────────────
   A counter till wants the bill still in front of it to add to and settle; a waiter walking the
   floor wants the screen free for the next table. Neither is right everywhere, so it is a
   setting. Kept on the account, not the device, so the counter and the floor agree.
   config/pos_cart_rules.php holds it; the dashboards emit it as window.rgPosAfterKot. */
window.paintPosAfterKotHint = function () {
  var sel = document.getElementById('posAfterKotSelect');
  var hint = document.getElementById('posAfterKotHint');
  if (!sel || !hint) return;
  hint.textContent = sel.value === 'clear'
    ? 'The cart empties as soon as the ticket goes. The bill stays open and unpaid in Open bills, where it can be added to, printed and settled.'
    : 'The dishes stay in the cart marked "In kitchen". Pay, Bill and a second KOT all work off the same cart.';
};

window.savePosAfterKot = async function (value) {
  // app_settings.php reads $_POST, so form-encoded and not JSON
  var res = await fetch('../api/app_settings.php', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: 'pos_after_kot=' + encodeURIComponent(value)
  });
  var data = await res.json();
  if (!data || !data.success) throw new Error((data && data.message) || 'Could not save');
  window.rgPosAfterKot = value;                   // the till behaves this way from the next KOT on
  return true;
};

document.addEventListener('DOMContentLoaded', function () {
  var sel = document.getElementById('posAfterKotSelect');
  if (!sel) return;
  // the page already emitted what the account is set to, so there is nothing to fetch
  sel.value = window.rgPosAfterKot === 'clear' ? 'clear' : 'keep';
  window.paintPosAfterKotHint();
  if (window.stSyncMirrors) window.stSyncMirrors();

  sel.addEventListener('change', function () {
    var showMsg = typeof showMessage !== 'undefined' ? showMessage : (window.showNotification || alert);
    window.paintPosAfterKotHint();
    window.savePosAfterKot(sel.value)
      .then(function () { showMsg(sel.value === 'clear' ? 'The cart will clear once a ticket goes to the kitchen.' : 'The cart will stay on screen after a ticket goes.', 'success'); })
      .catch(function (e) { showMsg(e.message || 'Could not save', 'error'); });
  });
});
