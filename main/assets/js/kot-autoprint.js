/*
 * The kitchen's ticket prints itself.
 *
 * A waiter takes the order at the table on their own phone. A thermal printer only belongs to the
 * one device it is paired with, so that phone cannot reach the printer in the kitchen — and nobody
 * wants to walk to the kitchen to press Print.
 *
 * The kitchen already has a ticket screen open and it already asks the server for new tickets every
 * few seconds. So the kitchen device prints them itself: switch this on once on the device the
 * kitchen printer is attached to, and from then on every new ticket comes out on paper on its own,
 * no matter which phone or counter it was sent from.
 *
 * Per device, like the printer connection itself (localStorage) — the counter and the bar each
 * decide for themselves, and the same login on another device is unaffected.
 *
 * Two screens show tickets and both can do this: the owner dashboard's KOT page and the Kitchen /
 * Bar display a chef logs into. They share the switch and the printed-ticket ledger below, keyed
 * only by restaurant, so a device with both screens open prints each ticket once and not twice.
 * Each screen plugs its own way of printing into attach() — see kds-print.js for the chef's.
 *
 * What it will not do:
 *  - print without a printer connected. With no direct printer set up printing falls back to a
 *    preview dialog, and a dialog popping open by itself every few seconds is worse than no
 *    feature. The toggle says so and stays off.
 *  - print the backlog. Switching it on marks everything already on screen as done, so turning it
 *    on at 8pm does not spit out the whole evening.
 *  - print the same ticket twice, on this device or after a refresh (the printed ids are kept).
 *  - print the bar's tickets on the kitchen printer, or the other way round. The chef's display is
 *    filtered to one station by the login behind it, but the owner's KOT page is handed every
 *    ticket and only filters to draw — so this remembers which board the switch was turned on for
 *    and prints that station only. Flipping to the other tab to look at it changes nothing.
 */
(function () {
  'use strict';

  var RID = (window.restaurant_id
    || (window.STAFF && window.STAFF.restaurantId)
    || ((document.getElementById('restaurantId') || {}).textContent || '')).toString().trim() || 'x';
  var K_ON   = 'rgKotAutoPrint:' + RID;
  var K_DONE = 'rgKotAutoPrinted:' + RID;
  var K_STN  = 'rgKotAutoPrintStation:' + RID;   // 'kitchen' | 'bar' — the board it was switched on for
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
  /** Put a ticket back in the running: the printer was off, not the ticket dealt with. */
  function undo(id) {
    set(K_DONE, JSON.stringify(doneIds().filter(function (x) { return x !== String(id); })));
  }

  /**
   * One screen's wiring. cfg:
   *   havePrinter()        true when this device can print with no dialog
   *   print(ticket, done)  send one ticket to the printer; call done() when it is out of the way
   *   say(msg, kind)       tell the user
   *   onScreenIds()        ids of the tickets drawn right now (marked handled when switching on)
   *   station()            optional: 'kitchen' | 'bar' — the board this screen is showing. Given,
   *                        the switch locks onto it and only that station's tickets ever print.
   */
  function attach(cfg) {
    var queue = [], busy = false, seenFirst = false;
    // how many times this device has tried each ticket. A printer that is off, asleep or out of
    // range fails the send; the ticket is not lost for that — it goes back in the running and the
    // next poll tries again, while direct-printer.js is quietly reconnecting in the background.
    // Capped so a ticket the printer will never accept cannot be retried for the rest of the day.
    var tries = {}, MAX_TRIES = 20;

    // printing one at a time: firing several at once would interleave the bytes going to one printer
    function pump() {
      if (busy || !queue.length) return;
      busy = true;
      var t = queue.shift();
      var done = function () { busy = false; setTimeout(pump, 400); };
      var failed = function () {
        tries[t.id] = (tries[t.id] || 0) + 1;
        if (tries[t.id] < MAX_TRIES) undo(t.id);
      };
      try {
        var p = cfg.print(t, done);
        if (p && typeof p.then === 'function') {
          p.then(function (ok) { if (ok === false) failed(); else delete tries[t.id]; },
                 function (e) { console.warn('auto-print', e); failed(); done(); });
        }
      } catch (e) {
        console.warn('auto-print', e);
        failed();
        done();
      }
    }

    function queueTicket(t) {
      if (isDone(t.id)) return;
      for (var i = 0; i < queue.length; i++) if (String(queue[i].id) === String(t.id)) return;
      markDone([t.id]);        // marked before printing: a failed print must not loop for ever
      queue.push(t);
      pump();
    }

    // The station this device prints, fixed when the switch went on. Only set where the screen can
    // show more than one board (the owner's KOT page); the chef's display has no choice to make.
    // 'all' is stored on purpose when the switch went on with both boards showing, so it can be
    // told apart from "nothing stored yet" — otherwise the lock would follow the tab around.
    function lockedStation() {
      if (!cfg.station) return '';
      var s = get(K_STN, '');
      if (s === 'all') return '';
      return s || cfg.station();
    }
    function mine(t) {
      var want = lockedStation();
      if (!want) return true;
      return (String(t.station || '') === 'bar') === (want === 'bar');
    }

    /** Every ticket the screen is showing, handed over on every poll. */
    function offer(tickets) {
      if (!Array.isArray(tickets)) return;
      // the owner's KOT page is handed both boards' tickets, so cut it to this device's own first
      tickets = tickets.filter(mine);
      if (!isOn()) { seenFirst = true; return; }

      if (!seenFirst) {
        // the first look after a page load: whatever is already there has been dealt with by
        // someone, or printed before. Only what arrives from now on is new.
        markDone(tickets.map(function (k) { return k.id; }));
        seenFirst = true;
        return;
      }
      if (!cfg.havePrinter()) return;

      tickets.forEach(function (k) {
        var status = k.kot_status || k.status || 'Pending';
        if (String(status).toLowerCase() !== 'pending') return;   // only a ticket nobody has started
        queueTicket(k);
      });
    }

    // ── the switch ─────────────────────────────────────────────────────────────
    function what() {
      var s = lockedStation();
      return s === 'bar' ? 'bar' : s === 'kitchen' ? 'kitchen' : '';
    }
    function paint(wrap) {
      var on = isOn(), ready = cfg.havePrinter(), w = what();
      wrap.querySelector('input').checked = on;
      wrap.querySelector('b').textContent = 'Print new ' + (w ? w + ' ' : '') + 'tickets on this device';
      var note = wrap.querySelector('.kap-note');
      note.textContent = !ready
        ? (cfg.connectHint || 'Connect this device’s printer first — Settings › Printer.')
        : on ? 'On. New ' + (w || '') + ' tickets print here on their own' + (w ? ' — only ' + w + ' ones, whichever board you are looking at.' : '.')
        : 'Off. Tickets print only when someone taps Print.';
      wrap.classList.toggle('kap-warn', on && !ready);
    }

    /** Builds the toggle inside host. Returns it, or null when one is already there. */
    function mount(host) {
      if (!host || host.querySelector('.kap')) return null;

      var wrap = document.createElement('label');
      wrap.className = 'kap';
      wrap.innerHTML = '<span class="kap-sw"><input type="checkbox"><i></i></span>' +
        '<span class="kap-txt"><b>Print new tickets on this device</b><small class="kap-note"></small></span>';
      host.insertBefore(wrap, host.firstChild);

      wrap.querySelector('input').addEventListener('change', function (e) {
        if (e.target.checked && !cfg.havePrinter()) {
          e.target.checked = false;
          cfg.say(cfg.connectHint || 'Connect a printer to this device first — Settings › Printer.', 'error');
          paint(wrap);   // the line under it must say why, not keep the text from before
          return;
        }
        if (e.target.checked) {
          // locked to the board that was open when it was switched on, so flipping to the other
          // tab later cannot start printing the other station's tickets on this printer
          if (cfg.station) set(K_STN, cfg.station() || 'all');
          set(K_ON, '1');
          // everything on the board right now counts as already handled
          markDone(cfg.onScreenIds ? cfg.onScreenIds() : []);
          seenFirst = true;
          var w = what();
          cfg.say((w ? w.charAt(0).toUpperCase() + w.slice(1) : 'Kitchen') + ' tickets will now print here on their own.', 'success');
        } else {
          set(K_ON, '0');
          set(K_STN, '');
          cfg.say('Automatic printing is off on this device.', 'info');
        }
        paint(wrap);
      });
      paint(wrap);
      setInterval(function () { paint(wrap); }, 5000);   // the printer may be connected later
      return wrap;
    }

    return { offer: offer, mount: mount, isOn: isOn };
  }

  window.rgAutoPrint = { attach: attach, isOn: isOn };

  // ── the owner dashboard's KOT page ──────────────────────────────────────────
  // Only that page has #kotPage; the chef's display wires itself up in kds-print.js.
  (function ownerScreen() {
    function havePrinter() {
      try {
        // the kitchen printer counts even when bills go through the browser's print dialog
        return !!(window.canDirectPrint && window.canDirectPrint('kot'));
      } catch (e) { return false; }
    }
    var ap = attach({
      havePrinter: havePrinter,
      // background: nobody is standing at this screen, so no window and no message ever opens
      // here. The POS sets auto too when somebody presses KOT, and there a preview is right.
      print: function (t, done) { return window.printKOT(t.id, done, { auto: true, background: true }); },
      say: function (msg, kind) {
        if (window.showNotification) window.showNotification(msg, kind || 'info');
        else if (window.SX && window.SX.notify) window.SX.notify(msg, kind || 'info');
      },
      // the KOT page has a Kitchen board and a Bar board; kot-studio.js says which is open
      station: function () { return window.rgKotStation ? window.rgKotStation() : 'kitchen'; },
      onScreenIds: function () {
        return [].slice.call(document.querySelectorAll('#kotPage [data-kot-id]'))
          .map(function (c) { return c.getAttribute('data-kot-id'); });
      }
    });

    // rgKotRender(kots) is handed the whole list every time the board draws, which includes every
    // poll — so this sees a new ticket within a few seconds of it being sent. Wrapped rather than
    // replaced, so kot-studio.js keeps drawing the board as before.
    var render0 = window.rgKotRender;
    Object.defineProperty(window, 'rgKotRender', {
      configurable: true,
      get: function () {
        return function (kots) {
          try { ap.offer(kots); } catch (e) { console.warn('auto-print watcher', e); }
          return render0 && render0.apply(this, arguments);
        };
      },
      set: function (f) { render0 = f; }
    });

    /*
     * Printing on its own used to need the KOT board to be the page on screen. rgKotRender only
     * runs while that page draws, and the dashboard's poller gives up the moment another page is
     * active — so a counter sitting on the POS, which is exactly where a counter sits, printed
     * nothing at all however many tickets came in. Switching to POS looked like switching the
     * printer off, with nothing to say so.
     *
     * The switch means "this device prints these tickets", not "…while somebody is looking at the
     * board". So it fetches them itself, whatever page is open, and it no longer matters which
     * device the order was sent from: the bar's till prints the bar's tickets and the kitchen's
     * screen prints the kitchen's, whoever took the order and wherever they took it.
     */
    var POLL_MS = 10000, polling = false;
    function pollTickets() {
      if (polling || document.hidden || !ap.isOn() || !havePrinter()) return;
      // the KOT page is already polling for itself; two would only double the requests
      var open = document.getElementById('kotPage');
      if (open && open.classList.contains('active')) return;
      polling = true;
      fetch('../api/get_kot.php', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (d) { if (d && d.success) ap.offer(d.kots || []); })
        .catch(function () { /* the next tick tries again */ })
        .then(function () { polling = false; });
    }
    setInterval(pollTickets, POLL_MS);

    function mount() {
      var page = document.getElementById('kotPage');
      if (!page) return;
      // sit next to the Refresh button, where the screen's own controls are
      ap.mount(page.querySelector('[class*="kt-tools"], .page-header, .st-wrap') || page);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount);
    else mount();
    // the page is built after login on some screens; try again once things settle
    setTimeout(mount, 1500);
    setTimeout(mount, 4000);
  })();
})();
