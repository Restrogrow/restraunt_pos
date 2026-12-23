/*
 * The bill prints itself, on whichever device is set to print bills.
 *
 * Kitchen and bar tickets already worked from anywhere: the screen in the kitchen asks the server
 * for new tickets every few seconds (kot-autoprint.js), so it does not matter which device the
 * order was sent from. Bills did not. showBill() runs only on the device that took the payment,
 * so a counter billing on a PC while the printers hang off a phone printed the bill nowhere at
 * all — the one hole left in "take the order anywhere, the paper comes out where it should".
 *
 * So a device set to print bills (Settings > Printer, "Bills" ticked) asks for recently paid
 * orders and prints the ones it has not printed. Same shape as the ticket version:
 *
 *  - only where it can print without a window. A preview opening by itself on an unattended
 *    screen is worse than no print, so a browser-dialog device is left alone unless its owner
 *    has asked for silent printing ("Print without the preview window").
 *  - never the backlog. The first look marks whatever is already paid as dealt with, so turning
 *    a device on at 8pm does not reel off the whole evening.
 *  - never twice. The device that took the payment prints the bill itself and records it here, so
 *    the poll skips it; the printed ids survive a refresh.
 *  - a failed print goes back in the running, like a ticket, for when the printer was simply off.
 */
(function () {
  'use strict';

  var RID = (window.restaurant_id
    || (window.STAFF && window.STAFF.restaurantId)
    || ((document.getElementById('restaurantId') || {}).textContent || '')).toString().trim() || 'x';
  var K_DONE = 'rgBillAutoPrinted:' + RID;
  var MAX_REMEMBERED = 200;
  var POLL_MS = 12000;
  var MAX_TRIES = 20;

  function get(k, d) { try { var v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } }
  function set(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

  function doneIds() {
    try { var a = JSON.parse(get(K_DONE, '[]')); return Array.isArray(a) ? a : []; } catch (e) { return []; }
  }
  function markDone(ids) {
    var all = doneIds().concat(ids.map(String));
    if (all.length > MAX_REMEMBERED) all = all.slice(all.length - MAX_REMEMBERED);
    set(K_DONE, JSON.stringify(all));
  }
  function undo(id) {
    set(K_DONE, JSON.stringify(doneIds().filter(function (x) { return x !== String(id); })));
  }

  /** The till records the bill it just printed, so this device does not print it a second time. */
  window.rgBillPrinted = function (orderId) { if (orderId) markDone([orderId]); };

  /**
   * Can this device print a bill with nothing opening on screen? A direct printer can; the
   * browser's print dialog cannot, unless silent printing was asked for.
   */
  function canPrintQuietly() {
    try {
      if (!window.rgPrinterForJob || window.rgPrinterForJob('bill') === 0) return false;
      if (window.canDirectPrint && window.canDirectPrint('bill')) return true;
      return !!(window.getPrinterSettings && window.getPrinterSettings().skipPreview);
    } catch (e) { return false; }
  }

  var queue = [], busy = false, seenFirst = false, polling = false, tries = {};

  function pump() {
    if (busy || !queue.length) return;
    busy = true;
    var id = queue.shift();
    var done = function () { busy = false; setTimeout(pump, 600); };
    var failed = function () {
      tries[id] = (tries[id] || 0) + 1;
      if (tries[id] < MAX_TRIES) undo(id);
    };
    try {
      Promise.resolve(window.printOrder(id, null, { background: true }))
        .then(function (ok) { if (ok === false) failed(); else delete tries[id]; }, function (e) { console.warn('bill auto-print', e); failed(); })
        .then(done, done);
    } catch (e) {
      console.warn('bill auto-print', e);
      failed();
      done();
    }
  }

  function offer(orders) {
    if (!Array.isArray(orders)) return;
    // only a bill somebody has actually paid; an unpaid one is still being worked on
    orders = orders.filter(function (o) { return o && o.id && String(o.payment_status || '') === 'Paid'; });
    if (!seenFirst) {
      markDone(orders.map(function (o) { return o.id; }));
      seenFirst = true;
      return;
    }
    var already = doneIds();
    orders.forEach(function (o) {
      if (already.indexOf(String(o.id)) !== -1) return;
      if (queue.indexOf(o.id) !== -1) return;
      markDone([o.id]);          // marked before printing: a failed print must not loop for ever
      queue.push(o.id);
    });
    pump();
  }

  function poll() {
    if (polling || document.hidden || !canPrintQuietly()) return;
    polling = true;
    fetch('../api/get_orders.php?limit=15&payment_status=Paid', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d && d.success) offer(d.orders || []); })
      .catch(function () { /* the next tick tries again */ })
      .then(function () { polling = false; });
  }

  setInterval(poll, POLL_MS);
  setTimeout(poll, 5000);
  window.rgBillAutoPrint = { poll: poll, canPrintQuietly: canPrintQuietly };
})();
