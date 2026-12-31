/*
 * Printing on the Kitchen / Bar display (views/chef_dashboard.php).
 *
 * Until now only the owner dashboard could print a ticket: printKOT() lives in script.js, 17k lines
 * of POS that this screen has no business loading. So a chef looking at the display had no way to
 * put a ticket on paper, and automatic printing — the whole point of it, since this is the screen
 * the kitchen actually leaves open — was only available on the owner's KOT page.
 *
 * This screen already holds every ticket it draws, items and all (api/get_kot.php returns them), so
 * there is nothing to fetch: the ESC/POS bytes are built straight from the ticket on screen with
 * the same buildKotEscPos() the POS and the phone app use, and sent with the same printDirect().
 * Same paper, same layout, wherever it was printed from.
 *
 * What this adds to the display:
 *   - a Printer button: pair this device's printer, set the paper width, test print
 *   - a reprint button on every ticket, for the one that jammed or walked off
 *   - the automatic printing switch (kot-autoprint.js holds the logic and the ledger, shared with
 *     the owner's KOT page so one device never prints a ticket twice)
 *   - a screen lock while automatic printing is on, so the tablet does not fall asleep and stop
 *     polling — nothing can print while the page is not running
 *
 * getPrinterSettings / normalizePrinterMode / getPrinterCharWidth / printViaNetwork are script.js's,
 * so this file carries its own copies of those four. They read and write the same localStorage key
 * ('printerSettings') the owner dashboard uses — one device, one printer, set up from either screen.
 */
(function () {
  'use strict';

  var S = window.StaffUI;
  var NET_API = '../api/print_network.php';

  function say(msg, kind) { if (S && S.toast) S.toast(msg, kind || 'info'); }

  /* ── the four helpers that otherwise live in script.js ───────────────────────── */

  if (!window.normalizePrinterMode) {
    window.normalizePrinterMode = function (mode) {
      return ['network', 'bluetooth', 'serial'].indexOf(mode) !== -1 ? mode : 'browser';
    };
  }
  if (!window.printerModeLabel) {
    window.printerModeLabel = function (mode) {
      return { network: 'Network Printer', bluetooth: 'Bluetooth Printer', serial: 'USB Printer' }[mode] || 'Browser / System';
    };
  }
  if (!window.getPrinterCharWidth) {
    window.getPrinterCharWidth = function (widthMM) { return widthMM === 58 ? 32 : 48; };
  }
  if (!window.getPrinterSettings) {
    // The same shape script.js uses — two printers and what each one prints. A kitchen screen
    // normally has one printer and prints only KOTs, but printDirect reads these fields to route.
    var DEFAULTS = {
      mode: 'browser', networkIp: '', networkPort: 9100, serialBaud: 9600, widthMM: 80,
      mode2: 'serial', networkIp2: '', networkPort2: 9100, serialBaud2: 9600, widthMM2: 80,
      billTo: 1, kotTo: 1, botTo: 1
    };
    window.getPrinterSettings = function () {
      try {
        var raw = JSON.parse(localStorage.getItem('printerSettings') || '{}');
        // settings written before printers were listed by what they print
        if (raw.billTo === undefined && raw.kotPrint !== undefined) {
          var second = raw.kotPrint === 'device' || raw.kotPrint === 'network';
          raw.billTo = 1;
          raw.kotTo = second ? 2 : 1;
          raw.botTo = raw.barPrint === 'none' ? 0 : raw.kotTo;
          if (second) {
            raw.mode2 = raw.kotPrint === 'network' ? 'network' : (raw.kotMode === 'bluetooth' ? 'bluetooth' : 'serial');
            raw.networkIp2 = raw.kotNetworkIp || '';
            raw.networkPort2 = raw.kotNetworkPort || 9100;
            raw.serialBaud2 = raw.kotSerialBaud || 9600;
            raw.widthMM2 = raw.kotWidthMM || 80;
          }
        }
        var m = Object.assign({}, DEFAULTS, raw);
        var width = function (v) { return parseInt(v, 10) === 58 ? 58 : 80; };
        var to = function (v) { v = parseInt(v, 10); return v === 2 ? 2 : v === 0 ? 0 : 1; };
        m.mode = window.normalizePrinterMode(m.mode);
        m.mode2 = window.normalizePrinterMode(m.mode2);
        m.widthMM = width(m.widthMM); m.widthMM2 = width(m.widthMM2);
        m.networkPort = parseInt(m.networkPort, 10) || 9100;
        m.networkPort2 = parseInt(m.networkPort2, 10) || 9100;
        m.serialBaud = parseInt(m.serialBaud, 10) || 9600;
        m.serialBaud2 = parseInt(m.serialBaud2, 10) || 9600;
        m.billTo = to(m.billTo); m.kotTo = to(m.kotTo); m.botTo = to(m.botTo);
        return m;
      } catch (e) { return DEFAULTS; }
    };
  }
  // A network printer is not reachable from a browser (no raw sockets), so the server opens the
  // socket for us. Only works for a printer the server can actually route to.
  if (!window.printViaNetwork) {
    window.printViaNetwork = function (builder, target) {
      var s = target ? { networkIp: target.ip, networkPort: parseInt(target.port, 10) || 9100 } : window.getPrinterSettings();
      if (!s.networkIp) { say('No network printer address set. Add one under Printer.', 'error'); return Promise.resolve(false); }
      if (!window.rgEscPosBase64) { say('Could not prepare the print job.', 'error'); return Promise.resolve(false); }
      return fetch(NET_API, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ ip: s.networkIp, port: s.networkPort, data: window.rgEscPosBase64(builder) })
      }).then(function (r) { return r.json(); }).then(function (d) {
        if (!d || !d.success) { say((d && d.message) || 'Could not reach the network printer.', 'error'); return false; }
        return true;
      }).catch(function () { say('Could not reach the network printer.', 'error'); return false; });
    };
  }
  // direct-printer.js reports through showMessage/showNotification; send those to the staff toast
  if (!window.showNotification) window.showNotification = say;

  function savePrinterSettings(patch) {
    var s = Object.assign({}, window.getPrinterSettings(), patch);
    try { localStorage.setItem('printerSettings', JSON.stringify(s)); } catch (e) {}
    return s;
  }

  function havePrinter() {
    try {
      // canDirectPrint knows about the kitchen printer, which may be set up even when the bills
      // on this device go through the browser's print dialog
      if (window.canDirectPrint) return !!window.canDirectPrint('kot');
      var s = window.getPrinterSettings();
      return !!(window.isDirectPrintMode && window.isDirectPrintMode(s.mode));
    } catch (e) { return false; }
  }

  /* ── one ticket, as ESC/POS ──────────────────────────────────────────────────── */

  function orderAddons(kot) {
    var m = String((kot && kot.notes) || '').match(/\[Add-ons:\s*([^\]]+)\]/);
    return m ? m[1].trim() : '';
  }

  function addonNames(it) {
    return (it.addons || []).map(function (x) {
      return typeof x === 'string' ? x : (x && (x.name || x.addon_name || x.title || x.label)) || '';
    }).filter(Boolean).join(', ');
  }

  /**
   * Which printer this ticket belongs on. A bar ticket set to "Don't print" still prints when
   * someone taps the button here, so it falls back to wherever kitchen tickets go.
   */
  function jobFor(kot) {
    var job = kot.station === 'bar' ? 'bot' : 'kot';
    if (job === 'bot' && window.rgPrintTarget && window.rgPrintTarget('bot').kind === 'none') job = 'kot';
    return job;
  }

  function build(kot) {
    if (!window.buildKotEscPos) return null;
    var s = window.getPrinterSettings();
    var job = jobFor(kot);
    var add = orderAddons(kot);
    return window.buildKotEscPos({
      charWidth: window.getPrinterCharWidth(window.getPrintWidthMM ? window.getPrintWidthMM(job) : s.widthMM),
      restaurantName: window.rgRestaurantName || '',
      bar: kot.station === 'bar',
      kotNumber: kot.kot_number || kot.id,
      createdAt: kot.created_at,
      table: kot.table_number
        ? 'Table ' + kot.table_number + (kot.area_name ? ' - ' + kot.area_name : '')
        : (kot.order_type || 'Takeaway'),
      items: (kot.items || []).map(function (it) {
        var names = addonNames(it), note = it.notes || it.special_instructions;
        return {
          name: (it.item_name || it.name || 'Item') + (it.addon_name ? ' (add-on)' : ''),
          quantity: it.quantity,
          sub: [names ? '+ ' + names : '', note ? '* ' + note : ''].filter(Boolean).join(' ')
        };
      }),
      notes: add ? ['Add-ons: ' + add] : []
    });
  }

  /** The same ticket as a page, for a device with no thermal printer of its own. */
  function preview(kot) {
    var bar = kot.station === 'bar', tag = (bar ? 'BOT' : 'KOT') + ' #' + (kot.kot_number || kot.id);
    var esc = S.esc;
    var rows = (kot.items || []).map(function (it) {
      var names = addonNames(it), note = it.notes || it.special_instructions;
      return '<tr><td class="q">' + esc(it.quantity || 1) + '×</td><td><b>' + esc(it.item_name || it.name || 'Item') + '</b>' +
        (names ? '<div class="s">+ ' + esc(names) + '</div>' : '') +
        (note ? '<div class="s">* ' + esc(note) + '</div>' : '') + '</td></tr>';
    }).join('');
    var count = (kot.items || []).reduce(function (n, it) { return n + (Number(it.quantity) || 0); }, 0);
    var w = window.open('', '_blank', 'width=400,height=640');
    if (!w) { say('Allow pop-ups to print from this device.', 'error'); return; }
    w.document.write('<!DOCTYPE html><html><head><title>' + tag + '</title><meta charset="utf-8"><style>' +
      '*{box-sizing:border-box}body{font:13px/1.45 "Courier New",monospace;margin:0;padding:10px;color:#000}' +
      'h1{font-size:17px;text-align:center;margin:0 0 2px}.m{text-align:center;font-size:12px;margin-bottom:8px}' +
      '.r{text-align:center;font-weight:700;font-size:14px;margin:0 0 4px;padding-bottom:4px;border-bottom:1px dashed #000}' +
      'hr{border:0;border-top:1px dashed #000;margin:7px 0}table{width:100%;border-collapse:collapse}' +
      'td{padding:3px 0;vertical-align:top}.q{width:38px;font-weight:700}.s{font-size:11px;padding-left:2px}' +
      '.t{font-weight:700;margin-top:6px}@media print{body{padding:0}}</style></head><body>' +
      (window.rgRestaurantName ? '<div class="r">' + esc(String(window.rgRestaurantName).toUpperCase()) + '</div>' : '') +
      '<h1>' + esc(bar ? 'BAR ORDER TICKET' : 'KITCHEN ORDER TICKET') + '</h1>' +
      '<div class="m">' + esc(tag) + '<br>' + esc(kot.table_number ? 'Table ' + kot.table_number + (kot.area_name ? ' – ' + kot.area_name : '') : (kot.order_type || 'Takeaway')) + '</div>' +
      '<hr><table>' + rows + '</table><hr><div class="t">Total Items: ' + count + '</div>' +
      '</body></html>');
    w.document.close();
    setTimeout(function () { try { w.focus(); w.print(); } catch (e) {} }, 250);
  }

  /**
   * Prints one ticket. opts.auto — sent by itself, so never open a preview window and never ask to
   * pair a printer: a dialog nobody asked for is worse than no print.
   */
  function printTicket(kot, opts) {
    opts = opts || {};
    var builder = build(kot);
    if (!builder) {
      if (!opts.auto) preview(kot);
      return Promise.resolve(false);
    }
    if (!window.printDirect) { if (!opts.auto) preview(kot); return Promise.resolve(false); }
    // printDirect picks the printer for the job — the kitchen's, the bar's own, or this device's.
    // quiet (a ticket printing by itself): no window, no message, and it waits for the real answer
    // so a failed one can be tried again when the printer comes back.
    var fallback = opts.auto ? null : function () { preview(kot); };
    return Promise.resolve(window.printDirect(builder, fallback, { interactive: !opts.auto, quiet: !!opts.auto, job: jobFor(kot) }))
      .catch(function (e) { console.warn('print', e); if (!opts.auto) preview(kot); return false; });
  }

  function byId(id) {
    return (window.allKOTs || []).filter(function (k) { return String(k.id) === String(id); })[0];
  }

  /* ── automatic printing ──────────────────────────────────────────────────────── */

  var ap = window.rgAutoPrint ? window.rgAutoPrint.attach({
    havePrinter: havePrinter,
    print: function (t, done) {
      // reread it: the queue may have held the ticket for a few seconds
      var kot = byId(t.id) || t;
      // the answer goes back to kot-autoprint.js, which puts a failed ticket back in the running
      return printTicket(kot, { auto: true }).then(
        function (ok) { done(); return ok !== false; },
        function () { done(); return false; }
      );
    },
    say: say,
    // the board this screen is on (staff-kds.js); '' on All, which prints whatever it shows
    station: function () { return (window.rgKdsStation && window.rgKdsStation()) || ''; },
    connectHint: 'Pair this device’s printer first — tap Printer.',
    onScreenIds: function () {
      return [].slice.call(document.querySelectorAll('.kds-board [data-id]'))
        .map(function (c) { return c.getAttribute('data-id'); });
    }
  }) : null;

  // StaffKDS hands over the tickets this device is showing on every poll (station already filtered,
  // so the bar's display can never print on the kitchen's printer).
  window.rgKdsOnList = function (list) { if (ap) ap.offer(list); };

  /* ── the tablet must stay awake ──────────────────────────────────────────────── */
  // Nothing can print while the page is not running: a sleeping tablet stops polling, so it never
  // learns about the ticket. While automatic printing is on, ask the browser to keep the screen on.
  var lock = null;
  function holdScreen() {
    if (!navigator.wakeLock || !ap || !ap.isOn() || lock || document.visibilityState !== 'visible') return;
    navigator.wakeLock.request('screen').then(function (l) {
      lock = l;
      l.addEventListener('release', function () { lock = null; });
    }).catch(function () { /* not allowed here; the Printer sheet warns instead */ });
  }
  function dropScreen() { if (lock) { try { lock.release(); } catch (e) {} lock = null; } }
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') holdScreen(); else dropScreen();
  });
  setInterval(function () { if (ap && ap.isOn()) holdScreen(); else dropScreen(); }, 10000);

  /* ── the Printer sheet ───────────────────────────────────────────────────────── */

  function sheet() {
    var s = window.getPrinterSettings();
    var sup = (window.rgPrinter && window.rgPrinter.supported) || {};
    var info = (window.rgPrinter && window.rgPrinter.info()) || {};

    var m = document.createElement('div');
    m.className = 'st-modal';
    var opt = function (v, label, ok) {
      return '<label class="kdp-opt' + (s.mode === v ? ' on' : '') + (ok ? '' : ' off') + '">' +
        '<input type="radio" name="kdpMode" value="' + v + '"' + (s.mode === v ? ' checked' : '') + (ok ? '' : ' disabled') + '>' +
        '<b>' + label + '</b>' + (ok ? '' : '<small>Not available in this browser</small>') + '</label>';
    };
    m.innerHTML = '<div class="st-sheet kdp-sheet" role="dialog" aria-modal="true" aria-label="Printer">' +
      '<h3>Printer on this device</h3>' +
      '<p class="kdp-sub">' + (info.name ? 'Connected: <b>' + S.esc(info.name) + '</b>' : 'No printer paired yet') + '</p>' +
      '<div class="kdp-opts">' +
        opt('bluetooth', 'Bluetooth printer', !!sup.bluetooth) +
        opt('serial', 'USB printer', !!sup.serial) +
        opt('network', 'Network printer (IP)', true) +
        opt('browser', 'No printer — show a preview', true) +
      '</div>' +
      '<div class="kdp-net"' + (s.mode === 'network' ? '' : ' hidden') + '>' +
        '<label>Printer IP<input type="text" id="kdpIp" value="' + S.esc(s.networkIp || '') + '" placeholder="192.168.1.50" inputmode="decimal"></label>' +
        '<label>Port<input type="text" id="kdpPort" value="' + S.esc(s.networkPort) + '" inputmode="numeric"></label>' +
        '<small>Only works if the printer is reachable from the Restro Grow server, not just from this shop’s wi-fi.</small>' +
      '</div>' +
      '<div class="kdp-w"><span>Paper</span>' +
        '<label class="kdp-chip' + (s.widthMM === 80 ? ' on' : '') + '"><input type="radio" name="kdpW" value="80"' + (s.widthMM === 80 ? ' checked' : '') + '>80 mm</label>' +
        '<label class="kdp-chip' + (s.widthMM === 58 ? ' on' : '') + '"><input type="radio" name="kdpW" value="58"' + (s.widthMM === 58 ? ' checked' : '') + '>58 mm</label>' +
      '</div>' +
      '<p class="kdp-foot"><span class="material-symbols-rounded">info</span>' +
        'Automatic printing needs this screen left open on the device the printer is plugged into. ' +
        'Put it on full screen and it will keep itself awake.' +
        (navigator.wakeLock ? '' : ' This browser can let the device sleep — set the screen timeout to Never.') +
      '</p>' +
      '<div class="kdp-act">' +
        '<button type="button" class="st-btn ghost" data-kdp="close">Close</button>' +
        '<button type="button" class="st-btn ghost" data-kdp="test">Test print</button>' +
        '<button type="button" class="st-btn" data-kdp="pair">Pair printer</button>' +
      '</div></div>';
    document.body.appendChild(m);

    var close = function () { m.remove(); };
    m.addEventListener('click', function (e) { if (e.target === m) close(); });

    m.querySelectorAll('[name=kdpMode]').forEach(function (r) {
      r.addEventListener('change', function () {
        savePrinterSettings({ mode: r.value });
        m.querySelectorAll('.kdp-opt').forEach(function (l) { l.classList.toggle('on', l.contains(r) ); });
        m.querySelector('.kdp-net').hidden = r.value !== 'network';
        m.querySelector('[data-kdp=pair]').hidden = (r.value === 'network' || r.value === 'browser');
      });
    });
    m.querySelectorAll('[name=kdpW]').forEach(function (r) {
      r.addEventListener('change', function () {
        savePrinterSettings({ widthMM: parseInt(r.value, 10) });
        m.querySelectorAll('.kdp-chip').forEach(function (l) { l.classList.toggle('on', l.contains(r)); });
      });
    });
    var ip = m.querySelector('#kdpIp'), port = m.querySelector('#kdpPort');
    ip.addEventListener('change', function () { savePrinterSettings({ networkIp: ip.value.trim() }); });
    port.addEventListener('change', function () { savePrinterSettings({ networkPort: parseInt(port.value, 10) || 9100 }); });
    m.querySelector('[data-kdp=pair]').hidden = (s.mode === 'network' || s.mode === 'browser');

    m.addEventListener('click', function (e) {
      var b = e.target.closest('[data-kdp]');
      if (!b) return;
      var what = b.getAttribute('data-kdp');
      if (what === 'close') return close();
      if (what === 'pair') {
        if (!window.rgPrinter) return say('Printing is not available on this device.', 'error');
        // the browser only opens its printer list during a tap, so this runs straight off the click
        window.rgPrinter.pick(window.getPrinterSettings().mode).then(function (ok) {
          if (ok) { close(); say('Printer paired. Tickets can print here now.', 'success'); }
        });
        return;
      }
      if (what === 'test') {
        var t = (window.allKOTs || [])[0];
        if (t) printTicket(t, {});
        else say('No ticket to print yet — send one from the counter first.', 'info');
      }
    });
  }

  /* ── buttons on the page ─────────────────────────────────────────────────────── */

  /**
   * A dot on the Printer button, so a kitchen can see without asking: green = ready, amber =
   * reconnecting, red = dropped (tap it), nothing = no printer set up on this device.
   *
   * It matters most right after a reload. A browser only reopens a Bluetooth printer on its own
   * where navigator.bluetooth.getDevices() exists — Chrome has it behind
   * chrome://flags/#enable-web-bluetooth-new-permissions-backend, and without it the first
   * reconnect after a page load needs one tap. The dot is what tells the kitchen that.
   */
  function paintDot() {
    var dot = document.querySelector('.kdp-dot');
    if (!dot) return;
    var p = window.rgPrinter;
    var info = p ? p.info() : null;
    if (!p || !p.remembered() || !window.isDirectPrintMode || !window.isDirectPrintMode(info && info.mode)) {
      dot.className = 'kdp-dot';
      dot.title = '';
      return;
    }
    var on = p.isConnected(p.mode());
    var state = on ? 'ok' : info.state === 'connecting' ? 'busy' : 'off';
    dot.className = 'kdp-dot ' + state;
    dot.title = on ? (info.name || 'Printer') + ' ready'
      : state === 'busy' ? 'Reconnecting…'
      : (info.name || 'Printer') + ' is not connected — tap to reconnect';
  }

  function mount() {
    var bar = document.querySelector('.kds-toolbar');
    if (!bar) return;

    if (!bar.querySelector('[data-kdp-open]')) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'st-btn ghost kdp-btn';
      btn.setAttribute('data-kdp-open', '1');
      btn.innerHTML = '<span class="material-symbols-rounded">print</span>Printer<i class="kdp-dot"></i>';
      // Tapping a printer that has dropped reconnects it rather than opening the sheet: the browser
      // only lets a page reopen a Bluetooth printer by itself in some versions (see paintDot), and
      // where it does not, this one tap is all it takes — no picker, no pairing again.
      btn.addEventListener('click', function () {
        var p = window.rgPrinter;
        if (!p || !p.remembered() || p.isConnected(p.mode())) return sheet();
        say('Reconnecting the printer…', 'info');
        p.reconnect().then(function (ok) {
          if (ok) say('Printer connected.', 'success');
          else if (navigator.userActivation && navigator.userActivation.isActive) p.pick(p.mode());
          else sheet();
        });
      });
      bar.appendChild(btn);
      paintDot();
      setInterval(paintDot, 3000);
      if (window.rgPrinter) window.rgPrinter.onChange(paintDot);
    }
    // the switch goes under the toolbar, where there is room for its explanation
    var host = document.querySelector('.kds-stats');
    if (ap && host && !document.querySelector('.kap')) {
      var row = document.createElement('div');
      row.className = 'kdp-auto';
      host.parentNode.insertBefore(row, host);
      ap.mount(row);
    }
  }

  // a reprint button on each ticket, for the one that jammed or walked off. Added as the board
  // redraws rather than inside StaffKDS's own markup, so the display keeps working without this file.
  function addReprints() {
    document.querySelectorAll('.kds-board .kds-t:not([data-kdp])').forEach(function (card) {
      card.setAttribute('data-kdp', '1');
      var top = card.querySelector('.kds-t-top');
      if (!top) return;
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'kdp-re';
      b.title = 'Print this ticket';
      b.setAttribute('aria-label', 'Print this ticket');
      b.innerHTML = '<span class="material-symbols-rounded">print</span>';
      b.addEventListener('click', function (e) {
        e.stopPropagation();
        var kot = byId(card.getAttribute('data-id'));
        if (!kot) return say('Ticket not loaded yet.', 'error');
        printTicket(kot, {});
      });
      top.appendChild(b);
    });
  }

  function start() {
    mount();
    addReprints();
    var board = document.querySelector('.kds-board');
    if (board) new MutationObserver(addReprints).observe(board, { childList: true, subtree: true });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();

  window.rgKdsPrint = { print: printTicket, settings: sheet, havePrinter: havePrinter };
})();
