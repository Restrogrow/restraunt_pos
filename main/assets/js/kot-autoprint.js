/*
 * The kitchen's ticket prints itself.
 *
 * A waiter takes the order at the table on their own phone. A thermal printer only belongs to the
 * one device it is paired with, so that phone cannot reach the printer in the kitchen — and nobody
 * wants to walk to the kitchen to press Print.
 *
 * The kitchen already has this screen open and it already asks the server for new tickets every few
 * seconds. So the kitchen device prints them itself: switch this on once on the device the kitchen
 * printer is attached to, and from then on every new ticket comes out on paper on its own, no matter
 * which phone or counter it was sent from.
 *
 * Per device, like the printer connection itself (localStorage) — the counter and the bar each
 * decide for themselves, and the same login on another device is unaffected.
 *
 * What it will not do:
 *  - print without a printer connected. With no direct printer set up, printKOT() would open a
 *    preview dialog, and a dialog popping open by itself every few seconds is worse than no
 *    feature. The toggle says so and stays off.
 *  - print the backlog. Switching it on marks everything already on screen as done, so turning it
 *    on at 8pm does not spit out the whole evening.
 *  - print the same ticket twice, on this device or after a refresh (the printed ids are kept).
 *  - print the bar's tickets on the kitchen printer: this screen is already filtered to one
 *    station, so each device only ever sees its own.
 */
(function () {
  'use strict';

  var RID = (window.restaurant_id || ((document.getElementById('restaurantId') || {}).textContent || '')).toString().trim() || 'x';
  var K_ON   = 'rgKotAutoPrint:' + RID;
  var K_DONE = 'rgKotAutoPrinted:' + RID;
  var MAX_REMEMBERED = 300;     // plenty for a day; keeps localStorage small

  function get(k, d) { try { var v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } }
  function set(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

  function isOn() { return get(K_ON, '0') === '1'; }

  function doneIds() {
    try { var a = JSON.parse(get(K_DONE, '[]')); return Array.isArray(a) ? a : []; } catch (e) { return []; }
  }
  function markDone(ids) {
    var all = doneIds().concat(ids.map(String));
    // keep the newest, drop the rest
    if (all.length > MAX_REMEMBERED) all = all.slice(all.length - MAX_REMEMBERED);
    set(K_DONE, JSON.stringify(all));
  }
  function isDone(id) { return doneIds().indexOf(String(id)) !== -1; }

  /** A printer this device can print to without a dialog (assets/js/direct-printer.js). */
  function havePrinter() {
    try {
      var s = window.getPrinterSettings ? window.getPrinterSettings() : null;
      return !!(s && window.isDirectPrintMode && window.isDirectPrintMode(s.mode));
    } catch (e) { return false; }
  }

  function say(msg, kind) {
    if (window.showNotification) window.showNotification(msg, kind || 'info');
    else if (window.SX && SX.notify) SX.notify(msg, kind || 'info');
  }

  // ── printing, one at a time ──────────────────────────────────────────────────
  // printKOT() fetches, builds and sends; firing several at once would interleave the bytes going
  // to one printer. So they queue.
  var queue = [], busy = false;

  function pump() {
    if (busy || !queue.length) return;
    busy = true;
    var id = queue.shift();
    var done = function () { busy = false; setTimeout(pump, 400); };
    try {
      // auto: true — print straight to the printer, never open the preview dialog
      var p = window.printKOT(id, done, { auto: true });
      if (p && typeof p.catch === 'function') p.catch(function (e) { console.warn('auto-print', e); done(); });
    } catch (e) {
      console.warn('auto-print', e);
      done();
    }
  }

  function queueTicket(id) {
    if (isDone(id) || queue.indexOf(id) !== -1) return;
    markDone([id]);          // marked before printing: a failed print must not loop for ever
    queue.push(id);
    pump();
  }

  // ── watching the board ───────────────────────────────────────────────────────
  // rgKotRender(kots) is handed the whole list every time the board draws, which includes every
  // poll — so this sees a new ticket within a few seconds of it being sent.
  var seenFirstRender = false;

  function onTickets(kots) {
    if (!Array.isArray(kots)) return;
    if (!isOn()) { seenFirstRender = true; return; }

    if (!seenFirstRender) {
      // the first look after a page load: whatever is already there has been dealt with by
      // someone, or printed before. Only what arrives from now on is new.
      markDone(kots.map(function (k) { return k.id; }));
      seenFirstRender = true;
      return;
    }
    if (!havePrinter()) return;

    kots.forEach(function (k) {
      var status = k.kot_status || k.status || 'Pending';
      if (status !== 'Pending') return;       // only a ticket nobody has started on
      queueTicket(k.id);
    });
  }

  // wrap the renderer rather than replacing it, so kot-studio.js keeps drawing the board as before
  var render0 = window.rgKotRender;
  Object.defineProperty(window, 'rgKotRender', {
    configurable: true,
    get: function () {
      return function (kots) {
        try { onTickets(kots); } catch (e) { console.warn('auto-print watcher', e); }
        return render0 && render0.apply(this, arguments);
      };
    },
    set: function (f) { render0 = f; }
  });

  // ── the switch ───────────────────────────────────────────────────────────────
  function paint(wrap) {
    var on = isOn(), ready = havePrinter();
    wrap.querySelector('input').checked = on;
    var note = wrap.querySelector('.kap-note');
    note.textContent = !ready
      ? 'Connect this device’s printer first — Settings › Printer.'
      : (on ? 'On. New tickets print here on their own.' : 'Off. Tickets print only when someone taps Print.');
    wrap.classList.toggle('kap-warn', on && !ready);
  }

  function mount() {
    var page = document.getElementById('kotPage');
    if (!page || page.querySelector('.kap')) return;
    // sit next to the Refresh button, where the screen's own controls are
    var host = page.querySelector('[class*="kt-tools"], .page-header, .st-wrap') || page;

    var wrap = document.createElement('label');
    wrap.className = 'kap';
    wrap.innerHTML = '<span class="kap-sw"><input type="checkbox"><i></i></span>' +
      '<span class="kap-txt"><b>Print new tickets on this device</b><small class="kap-note"></small></span>';
    host.insertBefore(wrap, host.firstChild);

    wrap.querySelector('input').addEventListener('change', function (e) {
      if (e.target.checked && !havePrinter()) {
        e.target.checked = false;
        say('Connect a printer to this device first — Settings › Printer.', 'error');
        return;
      }
      set(K_ON, e.target.checked ? '1' : '0');
      if (e.target.checked) {
        // everything on the board right now counts as already handled
        var cards = [].slice.call(document.querySelectorAll('#kotPage [data-kot-id]'));
        markDone(cards.map(function (c) { return c.getAttribute('data-kot-id'); }));
        say('Kitchen tickets will now print here on their own.', 'success');
      } else {
        say('Automatic printing is off on this device.', 'info');
      }
      paint(wrap);
    });
    paint(wrap);
    setInterval(function () { paint(wrap); }, 5000);   // the printer may be connected later
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount);
  else mount();
  // the page is built after login on some screens; try again once things settle
  setTimeout(mount, 1500);
  setTimeout(mount, 4000);
})();
