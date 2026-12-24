// Direct printing to a thermal printer from the browser, no print dialog:
//  - 'bluetooth': Bluetooth (BLE) printers through Web Bluetooth. Chrome / Edge on
//    Android, Windows, Mac and ChromeOS. Not on iPhone / iPad (no Web Bluetooth there).
//  - 'serial': USB printers and Bluetooth printers paired in Windows (they show up as
//    a COM port) through Web Serial. Chrome / Edge on a computer.
// The printer picked once is remembered on this device and reconnected on its own when
// the dashboard opens, so the POS just prints. Bytes come from escpos.js.
//
// TWO printers on one computer. A counter with a bill printer at the till and a second
// printer in the kitchen is the normal shop, and both can be plugged into the same PC:
// the module keeps one independent connection per slot —
//   'bill'  the printer from Settings › Printer. Bills, invoices, and tickets when no
//           kitchen printer is set up. window.rgPrinter, as before.
//   'kot'   the kitchen printer from Settings › Printer › Kitchen tickets, when that is
//           set to "its own printer on this device".
// Each slot remembers its own device and reconnects on its own. Two ports are never
// fought over: a port one slot holds is skipped by the other (claimed[] below), which
// also matters because Web Serial cannot open the same port twice.
//
// window.printDirect(builder, onFail, { job }) is what the POS calls for every direct mode
// (network too); `job` ('bill' | 'kot' | 'bot') picks which printer it goes to.
(function (global) {
  var SPP = '00001101-0000-1000-8000-00805f9b34fb';
  // services thermal printers use for their "write bytes here" channel
  var BLE_SERVICES = [
    '000018f0-0000-1000-8000-00805f9b34fb',
    'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
    '49535343-fe7d-4ae5-8fa9-9fafd205e455',
    '0000ff00-0000-1000-8000-00805f9b34fb',
    '0000ffe0-0000-1000-8000-00805f9b34fb',
    '0000ae30-0000-1000-8000-00805f9b34fb',
    '0000fee7-0000-1000-8000-00805f9b34fb',
    '0000ae00-0000-1000-8000-00805f9b34fb',
    '6e400001-b5a3-f393-e0a9-e50e24dcca9e',
    '0000fff0-0000-1000-8000-00805f9b34fb',
    '0000ffe5-0000-1000-8000-00805f9b34fb',
    '0000ffb0-0000-1000-8000-00805f9b34fb',
    '0000ff10-0000-1000-8000-00805f9b34fb',
    '0000ff80-0000-1000-8000-00805f9b34fb',
    '0000fee9-0000-1000-8000-00805f9b34fb',
    'bef8d6c9-9c21-4c9e-b632-bd58c1009f9f'
  ];

  var supported = {
    bluetooth: !!(global.navigator && navigator.bluetooth && global.isSecureContext),
    serial: !!(global.navigator && navigator.serial && global.isSecureContext)
  };

  // channels thermal printers print through, best first (PT-210 / MTP-II style printers offer
  // several; on a PT-210 only 49535343-8841 printed). Anything else that takes writes is tried last.
  var PRINT_CHARS = [
    '49535343-8841-43f4-a8d4-ecbe34729bb3',
    'bef8d6c9-9c21-4c9e-b632-bd58c1009f9f',
    '00002af1-0000-1000-8000-00805f9b34fb',
    '0000ff02-0000-1000-8000-00805f9b34fb',
    '0000fff2-0000-1000-8000-00805f9b34fb',
    '0000ffe1-0000-1000-8000-00805f9b34fb',
    '0000ae01-0000-1000-8000-00805f9b34fb',
    '6e400002-b5a3-f393-e0a9-e50e24dcca9e'
  ];
  // never print channels: settings / WeChat pairing (writing there can freeze the printer)
  var SKIP_SERVICES = ['0000fee7-0000-1000-8000-00805f9b34fb'];
  var SKIP_CHARS = ['0000ff03-0000-1000-8000-00805f9b34fb'];

  function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
  function withTimeout(p, ms, msg) {
    return Promise.race([p, new Promise(function (_, rej) { setTimeout(function () { rej(new Error(msg || 'Timed out')); }, ms); })]);
  }
  function say(msg, type) {
    var fn = typeof global.showMessage === 'function' ? global.showMessage : global.showNotification;
    if (typeof fn === 'function') fn(msg, type || 'info'); else console.log('[printer]', msg);
  }
  function settings() { return global.getPrinterSettings ? global.getPrinterSettings() : { mode: 'browser' }; }
  function escHtml(t) { return String(t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

  // every step goes to the console as [printer] ..., so a printer that won't print can be traced
  // ...and onto Settings > Printer > Printer log, so it can be read without the console.
  // One log for both printers, each line tagged with the printer it came from.
  var logLines = [];
  function pushLog(tag, parts) {
    console.info.apply(console, ['[printer' + (tag === 'bill' ? '' : ':' + tag) + ']'].concat(parts));
    logLines.push(new Date().toTimeString().slice(0, 8) + '  ' + (tag === 'bill' ? '' : 'kitchen: ') + parts.join(' '));
    if (logLines.length > 120) logLines.shift();
    var el = document.getElementById('printerLog');
    if (el) { el.textContent = logLines.join('\n'); el.scrollTop = el.scrollHeight; }
  }

  // Ports and BLE devices a slot is holding, so the other slot never grabs the same printer
  // (and never tries to open a COM port that is already open — Web Serial refuses that).
  var claimed = [];
  function claim(slot, thing) { release(slot); if (thing) claimed.push({ slot: slot, thing: thing }); }
  function release(slot) { claimed = claimed.filter(function (c) { return c.slot !== slot; }); }
  // Two calls to requestDevice()/getDevices() hand back DIFFERENT JavaScript objects for the same
  // physical printer, so comparing with === never matched and this guard never fired: both slots
  // could be pointed at one printer, and a bill and a ticket printing together then interleaved
  // their bytes down the one channel and came out as nothing. Compare by the device id, which is
  // stable per printer. Not by name — two of the same model share a name ("58Printer" twice) and
  // are genuinely two printers.
  function sameThing(a, c) {
    if (a === c) return true;
    if (!a || !c) return false;
    return typeof a.id === 'string' && a.id !== '' && a.id === c.id;
  }
  function heldBy(thing) { var c = claimed.filter(function (x) { return sameThing(x.thing, thing); })[0]; return c ? c.slot : null; }

  /**
   * One printer. cfg:
   *   key      localStorage key the picked device is remembered under
   *   what     what this printer prints, for messages ('printer' / 'kitchen printer')
   *   mode()   'bluetooth' | 'serial' — how this printer is attached
   *   active() true when this printer is configured to be used at all
   *   baud()   speed for USB / COM
   */
  // Paper width defaults to 80mm, because anything that is not exactly 58 is read as 80. A 58mm
  // printer set to 80 is sent a raster 576 dots wide when it can only lay down 384, and the usual
  // answer to that is a blank slip — the printer connects, the job goes, and nothing comes out.
  // Cheap 58mm printers almost all say so in their own name ("58Printer", "MTP-58", "BT-58"), so
  // when one of those connects while the width is still at the default, take the printer at its
  // word. Only ever narrows, and only from the default, so a width somebody chose is left alone.
  function widthFromName(n, name) {
    if (!/(^|[^0-9])58([^0-9]|$)/.test(String(name || ''))) return;
    var key = n === 2 ? 'widthMM2' : 'widthMM';
    var raw;
    try { raw = JSON.parse(localStorage.getItem('printerSettings') || '{}'); } catch (e) { return; }
    if (parseInt(raw[key], 10) === 58) return;            // already 58
    // A printer calling itself 58 while the width says 80 is the broken case, not a choice: nobody
    // running 80mm paper owns a printer named "58Printer". So correct it even when 80 is stored —
    // but only once per printer. If it is put back to 80 after this, that IS a choice, and the
    // marker below means this never argues with it again.
    var done = 'rgWidthFromName:' + key + ':' + name;
    try { if (localStorage.getItem(done)) return; localStorage.setItem(done, '1'); } catch (e) { return; }
    raw[key] = 58;
    try { localStorage.setItem('printerSettings', JSON.stringify(raw)); } catch (e) { return; }
    pushLog(n === 2 ? 'kot' : 'bill', ['paper width set to 58mm — the printer calls itself', String(name)]);
    if (global.showNotification) global.showNotification('Paper set to 58mm for ' + name + '. Change it in Settings > Printer if the paper is 80mm.', 'info');
  }

  function makeChannel(slot, cfg) {
    var state = 'idle';          // idle | connecting | connected | disconnected
    var kind = null;             // which transport is open: 'bluetooth' | 'serial'
    var device = null, channel = null, routes = [], routeIdx = 0;
    var port = null;
    var listeners = [];
    var queue = Promise.resolve();
    var connecting = null;
    var lastError = '';
    var restarting = false;      // set while this code reconnects on purpose, so the auto-reconnect stays out

    function log() { pushLog(slot, [].slice.call(arguments).map(function (x) { return typeof x === 'string' ? x : String(x); })); }
    function saved() { try { return JSON.parse(localStorage.getItem(cfg.key) || 'null'); } catch (e) { return null; } }
    function remember(info) { if (info) localStorage.setItem(cfg.key, JSON.stringify(info)); else localStorage.removeItem(cfg.key); }
    function setState(s) { state = s; listeners.forEach(function (fn) { try { fn(api.info()); } catch (e) {} }); }

    /* ── Bluetooth (BLE) ── */
    // A "route" is one way of sending: which channel, and with or without the printer's answer per
    // piece. Printers differ, so each one is tried until one prints; the one that works is
    // remembered for this printer.
    async function bleOpen(dev) {
      var services = [];
      for (var attempt = 1; attempt <= 2; attempt++) {
        log('connecting to', dev.name || dev.id);
        var server = await withTimeout(dev.gatt.connect(), 8000, 'The printer did not answer. Is it on, close by, and not connected to another phone?');
        try { services = await server.getPrimaryServices(); break; }
        catch (e) {
          // the printer dropped right after connecting: give it a moment and connect again once
          log('service list failed', e && e.message);
          if (attempt === 2) throw new Error('The printer keeps dropping the connection. Turn it off and on, then connect again.');
          try { dev.gatt.disconnect(); } catch (x) {}
          await sleep(1200);
        }
      }
      log('services:', services.map(function (x) { return x.uuid; }).join(', ') || 'none');
      var found = [];
      for (var i = 0; i < services.length; i++) {
        var chars = [];
        try { chars = await services[i].getCharacteristics(); } catch (e) { continue; }
        log('  ' + services[i].uuid + ':', chars.map(function (ch) { var u = String(ch.uuid || '?'); return (/^0000....-0000-1000-8000-00805f9b34fb$/.test(u) ? u.slice(4, 8) : u) + (ch.properties.write ? ' w' : '') + (ch.properties.writeWithoutResponse ? ' wnr' : ''); }).join(', ') || 'nothing');
        if (SKIP_SERVICES.indexOf(services[i].uuid) !== -1) continue;
        chars.forEach(function (ch) {
          if ((ch.properties.write || ch.properties.writeWithoutResponse) && SKIP_CHARS.indexOf(ch.uuid) === -1) found.push(ch);
        });
      }
      var rank = function (ch) { var r = PRINT_CHARS.indexOf(ch.uuid); return r < 0 ? 99 : r; };
      found.sort(function (a, b) { return rank(a) - rank(b); });
      var list = [];
      found.forEach(function (ch, n) {
        var id = String(ch.uuid || n);
        // known print channels: both ways; unknown ones: one try each, after all the known ones
        if (ch.properties.writeWithoutResponse) list.push({ ch: ch, key: id + '|wnr|20', resp: false, size: 20, known: rank(ch) < 99 });
        if (ch.properties.write && (rank(ch) < 99 || !ch.properties.writeWithoutResponse)) list.push({ ch: ch, key: id + '|wr|20', resp: true, size: 20, known: rank(ch) < 99 });
      });
      if (!list.length) {
        try { dev.gatt.disconnect(); } catch (e) {}
        throw new Error('Connected to ' + (dev.name || 'the device') + ', but it has no print channel this website knows. Is it the receipt printer?');
      }
      return list;
    }

    function useRoute(i) {
      routeIdx = Math.max(0, Math.min(i, routes.length - 1));
      channel = routes[routeIdx].ch;
      var s = saved();
      if (s && s.kind === 'bluetooth') { s.route = routes[routeIdx].key; remember(s); }
      log('sending through', routes[routeIdx].key, '(way ' + (routeIdx + 1) + ' of ' + routes.length + ')');
    }

    function bleAttach(dev, list) {
      device = dev; routes = list; kind = 'bluetooth';
      claim(slot, dev);
      if (!dev._rgWatched) {
        dev._rgWatched = true;
        dev.addEventListener('gattserverdisconnected', function () {
          if (device !== dev || restarting) return;
          log('printer disconnected');
          channel = null; setState('disconnected');
          // printer switched off or out of range for a moment: try to get it back quietly
          setTimeout(function () { if (device === dev && state === 'disconnected' && !restarting) api.reconnect(); }, 2000);
        });
      }
      var prev = saved();
      var keep = prev && prev.kind === 'bluetooth' && prev.id === dev.id ? prev.route : null;
      remember({ kind: 'bluetooth', id: dev.id, name: dev.name || 'Bluetooth printer', route: keep || null });
      widthFromName(slot === 'kot' ? 2 : 1, dev.name);
      var at = keep ? list.findIndex(function (r) { return r.key === keep; }) : -1;
      useRoute(at < 0 ? 0 : at);
      setState('connected');
    }

    async function blePick() {
      // A machine with Bluetooth switched off, or none at all, still opens an empty picker and then
      // throws the same NotFoundError as "the person pressed Cancel" — so ask first and say so plainly.
      if (navigator.bluetooth.getAvailability) {
        var has = true;
        try { has = await navigator.bluetooth.getAvailability(); } catch (e) {}
        if (!has) { var off = new Error('Bluetooth is off, or this computer has none. Switch it on and try again.'); off.name = 'RgBluetoothOff'; throw off; }
      }
      var dev = await navigator.bluetooth.requestDevice({ acceptAllDevices: true, optionalServices: BLE_SERVICES });
      var other = heldBy(dev);
      if (other && other !== slot) throw new Error('That is the printer already set as the ' + (other === 'bill' ? 'bill printer' : 'kitchen printer') + '. Pick the other one, so each printer has its own job.');
      setState('connecting');
      bleAttach(dev, await bleOpen(dev));
    }

    async function bleReconnect(info) {
      var dev = device;
      if (!dev && navigator.bluetooth.getDevices) {
        var list = await navigator.bluetooth.getDevices();
        // a device the other slot is holding is not this slot's printer
        list = list.filter(function (d) { var o = heldBy(d); return !o || o === slot; });
        dev = list.find(function (d) { return d.id === info.id; }) || list.find(function (d) { return d.name && d.name === info.name; });
      }
      if (!dev) return false;  // this browser can only reopen it after a tap
      if (!dev.gatt.connected && dev.watchAdvertisements) {
        // wait until the printer is in range before connecting
        try {
          await withTimeout(new Promise(function (res, rej) {
            dev.addEventListener('advertisementreceived', function h() { dev.removeEventListener('advertisementreceived', h); res(); });
            dev.watchAdvertisements().catch(rej);
          }), 3000);
        } catch (e) {}
      }
      bleAttach(dev, await bleOpen(dev));
      return true;
    }

    async function bleSend(bytes, r) {
      for (var i = 0; i < bytes.length; i += r.size) {
        var part = bytes.slice(i, i + r.size);
        var w = r.resp ? (r.ch.writeValueWithResponse ? r.ch.writeValueWithResponse(part) : r.ch.writeValue(part)) : r.ch.writeValueWithoutResponse(part);
        // a printer that stops answering must not hold every later print
        await withTimeout(w, 3000, 'The printer stopped answering');
        if (!r.resp) await sleep(20);
      }
    }

    async function bleWrite(bytes) {
      log('sending', bytes.length, 'bytes over Bluetooth');
      var tried = 0;
      for (;;) {
        try { await bleSend(bytes, routes[routeIdx]); return; }
        catch (e) {
          log('way', routes[routeIdx].key, 'failed:', e && e.message);
          if (++tried >= routes.length) throw e;
          // start clean (a stuck write blocks the next one), then the next way on another channel
          var cur = routes[routeIdx], next = (routeIdx + 1) % routes.length;
          while (next !== routeIdx && routes[next].ch === cur.ch) { next = (next + 1) % routes.length; tried++; }
          if (next === routeIdx || tried >= routes.length) throw e;
          await bleRestart();
          useRoute(next);
        }
      }
    }

    async function bleRestart() {
      var dev = device;
      restarting = true;
      try {
        try { dev.gatt.disconnect(); } catch (x) {}
        await sleep(800);
        bleAttach(dev, await bleOpen(dev));
      } finally { restarting = false; }
    }

    /* ── USB / COM port ── */
    function baud() { return parseInt(cfg.baud(), 10) || 9600; }
    function portId(p) { var i = p && p.getInfo ? p.getInfo() : {}; return { vendor: i.usbVendorId || null, product: i.usbProductId || null, bt: !!i.bluetoothServiceClassId }; }
    function sameModel(p, info) {
      var i = portId(p);
      if (!info.vendor) return !i.vendor;            // a COM port with no USB id
      return i.vendor === info.vendor && i.product === info.product;
    }

    async function serialOpen(p, at) {
      // speed changed in Printer settings: reopen at the new one
      if (p.writable && p._rgBaud !== baud()) { try { await p.close(); } catch (e) {} }
      if (!p.readable && !p.writable) { await p.open({ baudRate: baud() }); p._rgBaud = baud(); }
      port = p; kind = 'serial';
      claim(slot, p);
      var id = portId(p);
      var prev = saved();
      remember({
        kind: 'serial', vendor: id.vendor, product: id.product,
        // which of the granted ports this is. Two printers of the same model look identical to the
        // browser (no serial number anywhere), so this index is the only thing that tells them apart
        // after a reload — Settings › Printer has a "Swap the two printers" button for when it is wrong.
        at: at != null ? at : (prev && prev.at != null ? prev.at : null),
        name: id.bt ? 'Bluetooth printer (COM)' : id.vendor ? 'USB printer' : 'Printer on COM port'
      });
      setState('connected');
    }

    async function serialPick() {
      var p = await navigator.serial.requestPort({ allowedBluetoothServiceClassIds: [SPP] });
      var other = heldBy(p);
      if (other && other !== slot) throw new Error('That is the printer already set as the ' + (other === 'bill' ? 'bill printer' : 'kitchen printer') + '. Pick the other port, so each printer has its own job.');
      setState('connecting');
      var ports = [];
      try { ports = await navigator.serial.getPorts(); } catch (e) {}
      await serialOpen(p, ports.indexOf(p));
    }

    async function serialReconnect(info) {
      if (port) { await serialOpen(port); return true; }
      var ports = await navigator.serial.getPorts();
      // never take the port the other printer is on
      var free = ports.filter(function (p) { var o = heldBy(p); return !o || o === slot; });
      var p = null;
      if (info.at != null && ports[info.at] && free.indexOf(ports[info.at]) !== -1 && sameModel(ports[info.at], info)) p = ports[info.at];
      if (!p) {
        var same = free.filter(function (x) { return sameModel(x, info); });
        p = same.length === 1 ? same[0] : (same[0] || (free.length === 1 ? free[0] : null));
      }
      if (!p) return false;
      await serialOpen(p, ports.indexOf(p));
      return true;
    }

    async function serialWrite(bytes) {
      log('sending', bytes.length, 'bytes over USB / COM at', port._rgBaud);
      var w = port.writable.getWriter();
      try {
        await withTimeout(w.write(bytes), 8000, 'The printer did not take the data. Check the cable / pairing and the Speed setting');
      } catch (e) {
        try { await w.abort(); } catch (x) {}
        try { w.releaseLock(); } catch (x) {}
        var p = port; port = null; release(slot);
        try { await p.close(); } catch (x) {}
        setState('disconnected');
        throw e;
      }
      w.releaseLock();
    }

    if (supported.serial) {
      navigator.serial.addEventListener('disconnect', function (e) {
        if (e.target === port) { port = null; release(slot); setState('disconnected'); }
      });
      navigator.serial.addEventListener('connect', function () {
        if (state !== 'connected' && cfg.active() && cfg.mode() === 'serial') api.reconnect();
      });
    }

    /* ── public ── */
    var api = {
      slot: slot,
      supported: supported,
      mode: function () { return cfg.mode(); },
      active: function () { return !!cfg.active(); },
      info: function () {
        var s = saved();
        return { slot: slot, state: state, kind: kind, name: s ? s.name : null, savedKind: s ? s.kind : null, mode: cfg.mode(), active: !!cfg.active(), lastError: lastError };
      },
      onChange: function (fn) { listeners.push(fn); },
      isConnected: function (want) {
        if (state !== 'connected' || (want && kind !== want)) return false;
        return kind === 'bluetooth' ? !!(channel && device && device.gatt.connected) : !!(port && port.writable && port._rgBaud === baud());
      },

      // Opens the browser's printer picker. Needs a click (browsers only show it then).
      pick: async function (want) {
        want = want || cfg.mode();
        if (!supported[want]) { say(want === 'serial' ? 'Use Chrome or Edge on a computer to print over USB.' : 'This browser can\'t reach Bluetooth printers. Use Chrome or Edge (not on iPhone / iPad).', 'error'); return false; }
        await api.disconnect(true);
        try {
          if (want === 'bluetooth') await blePick(); else await serialPick();
          lastError = '';
          say((slot === 'kot' ? 'Kitchen printer' : 'Printer') + ' connected: ' + api.info().name, 'success');
          return true;
        } catch (e) {
          log('connect failed:', e && e.name, e && e.message);
          setState(saved() ? 'disconnected' : 'idle');
          // The picker opened too long after the tap, or was dismissed by the page: not worth a window.
          if (e && (e.name === 'AbortError' || e.name === 'SecurityError')) return false;
          // NotFoundError means one of two very different things and the browser will not say which:
          // the person pressed Cancel, or the list was empty and there was nothing to press. Staying
          // silent is right for the first and is why the second looked like the button did nothing —
          // which is what a receipt printer speaking only classic Bluetooth does here, because Web
          // Bluetooth only ever sees BLE. Say it once, quietly, with what actually works instead.
          if (e && e.name === 'NotFoundError') {
            if (want === 'bluetooth') {
              say('No printer was picked. If yours never appeared in the list, it is probably a classic-Bluetooth printer, which a website cannot see — pair it in Windows Bluetooth settings, then choose USB printer in Settings › Printer.', 'error');
            } else {
              // Same two meanings, and the serial half used to say nothing at all — so an empty
              // list looked exactly like the button doing nothing. An empty list is the common
              // case: a thermal printer installed with only a Windows driver has no COM port for
              // a website to open, however well it prints from Notepad.
              say('No printer was picked. If the list was empty, Windows has not given this printer a COM port — check Device Manager › Ports (COM & LPT). Many thermal printers need "virtual COM port" switched on in their own driver; until then use Browser / system printer.', 'error');
            }
            return false;
          }
          lastError = e && e.message ? e.message : 'Could not connect to the printer';
          setState(state);
          await showProblem('Printer did not connect', lastError, want);
          return false;
        }
      },

      // Quietly reopens the printer picked before. No picker, no click needed.
      reconnect: function () {
        if (connecting) return connecting;
        var info = saved(), mode = cfg.mode();
        if (!cfg.active() || !info || info.kind !== mode || !supported[mode]) return Promise.resolve(false);
        if (api.isConnected(mode)) return Promise.resolve(true);
        setState('connecting');
        connecting = (mode === 'bluetooth' ? bleReconnect(info) : serialReconnect(info))
          .catch(function (e) { log('reconnect failed:', e && e.message); return false; })
          .then(function (ok) { connecting = null; if (!ok) setState('disconnected'); return ok; });
        return connecting;
      },

      disconnect: async function (keep) {
        var d = device, p = port;
        device = channel = port = null; kind = null;
        release(slot);
        if (d) { try { d.gatt.disconnect(); } catch (e) {} }
        if (p) { try { await p.close(); } catch (e) {} }
        if (!keep) setState(saved() ? 'disconnected' : 'idle');
      },

      forget: async function () {
        var d = device, p = port;
        await api.disconnect(true);
        if (d && d.forget) { try { await d.forget(); } catch (e) {} }
        if (p && p.forget) { try { await p.forget(); } catch (e) {} }
        remember(null);
        setState('idle');
      },

      // The granted-port index this printer is on, and a way to change it: two printers of the same
      // model are told apart by nothing else (see serialOpen).
      portIndex: function () { var s = saved(); return s && s.kind === 'serial' ? s.at : null; },
      setPortIndex: function (at) { var s = saved(); if (s && s.kind === 'serial') { s.at = at; remember(s); } },

      // is a printer picked for this slot at all (even if it is off right now)
      remembered: function () { return !!saved(); },

      logText: function () { return logLines.join('\n'); },

      // How many ways of sending this printer has, and which one is in use (Test print steps through them).
      route: function () { return kind === 'bluetooth' && routes.length ? { at: routeIdx + 1, of: routes.length, key: routes[routeIdx].key } : null; },
      nextRoute: async function () {
        if (kind !== 'bluetooth' || routes.length < 2 || !device) return false;
        var next = routeIdx + 1;
        if (next >= routes.length) return false;
        try { if (!device.gatt.connected) await bleRestart(); } catch (e) { log('reconnect failed:', e && e.message); return false; }
        useRoute(next);
        return true;
      },
      firstRoute: function () { if (kind === 'bluetooth' && routes.length) useRoute(0); },

      // Sends bytes; jobs wait their turn so a KOT and a bill never mix on paper.
      write: function (bytes) {
        var job = queue.then(async function () {
          var mode = cfg.mode();
          if (!api.isConnected(mode) && !(await api.quickReconnect())) throw new Error('Printer not connected');
          if (kind === 'bluetooth') await bleWrite(bytes); else await serialWrite(bytes);
        });
        queue = job.catch(function () {});
        return job;
      },

      // A printer that's off shouldn't hold up the till: give a reconnect 3 seconds, then move on
      // (it carries on in the background and the POS pill turns green when it's back).
      quickReconnect: function () {
        return Promise.race([api.reconnect(), sleep(3000).then(function () { return false; })]);
      },

      noteFailure: function (msg) {
        lastError = msg;
        if (state === 'connected') setState('disconnected'); else setState(state);
      }
    };

    return api;
  }

  /* ── the two printers ── */
  // slot 'bill' is printer 1 and slot 'kot' is printer 2 — the names are what the saved device keys
  // have always been, so they stay; what each one prints is settings' billTo / kotTo / botTo now.
  function printerCfg(n, key) {
    return {
      key: key,
      what: 'printer ' + n,
      mode: function () { var m = global.getPrinterN(n).mode; return m === 'bluetooth' ? 'bluetooth' : 'serial'; },
      // used at all: something is routed to it, and it is attached rather than on the network
      active: function () {
        var s = settings(), m = global.getPrinterN(n, s).mode;
        if (m !== 'bluetooth' && m !== 'serial') return false;
        return s.billTo === n || s.kotTo === n || s.botTo === n;
      },
      baud: function () { return global.getPrinterN(n).serialBaud; }
    };
  }
  // One printer saved into BOTH slots is a setup that can never work: the two slots open the one
  // channel, and a bill and a ticket printing together interleave down it and come out as nothing.
  // It could be reached before heldBy() compared ids, so repair it rather than leave the till
  // silently not printing: everything the second slot was printing moves to the first, and the
  // second is cleared. Only when the ids match, so two printers of the same model are untouched.
  function foldDuplicatePrinter() {
    var a, c;
    try {
      a = JSON.parse(localStorage.getItem('printerDevice') || 'null');
      c = JSON.parse(localStorage.getItem('printerDevice:kot') || 'null');
    } catch (e) { return; }
    if (!a || !c || a.kind !== 'bluetooth' || c.kind !== 'bluetooth') return;
    if (!a.id || a.id !== c.id) return;
    var raw;
    try { raw = JSON.parse(localStorage.getItem('printerSettings') || '{}'); } catch (e) { return; }
    ['billTo', 'kotTo', 'botTo'].forEach(function (k) { if (parseInt(raw[k], 10) === 2) raw[k] = 1; });
    try {
      localStorage.setItem('printerSettings', JSON.stringify(raw));
      localStorage.removeItem('printerDevice:kot');
    } catch (e) { return; }
    pushLog('bill', ['one printer was saved in both slots — everything now prints on', String(a.name || 'it')]);
    if (global.showNotification) global.showNotification('Both printer slots held the same printer, so everything now prints on ' + (a.name || 'it') + '. Add a second printer in Settings > Printer if you have one.', 'info');
  }
  try { foldDuplicatePrinter(); } catch (e) {}

  var channels = {
    bill: makeChannel('bill', printerCfg(1, 'printerDevice')),
    kot: makeChannel('kot', printerCfg(2, 'printerDevice:kot'))
  };

  global.rgPrinter = channels.bill;     // the bill printer, as before
  global.rgPrinters = channels;
  global.rgKitchenPrinter = channels.kot;

  // Two printers of the same model cannot be told apart by the browser, so after a reload the bills
  // may come out in the kitchen. This exchanges which COM port each one uses.
  global.rgSwapPrinters = async function () {
    var a = channels.bill, b = channels.kot;
    var ia = a.portIndex(), ib = b.portIndex();
    await a.disconnect(true);
    await b.disconnect(true);
    a.setPortIndex(ib);
    b.setPortIndex(ia);
    await a.reconnect();
    await b.reconnect();
    return true;
  };

  /* ── keeping the printer connected ──────────────────────────────────────────
   * A thermal printer drops its link whenever it is switched off, goes out of range, or is simply
   * left idle — and on a kitchen screen nobody finds out until a ticket does not come out. Until
   * now the only things that reopened it were loading the page, the printer announcing its own
   * disconnect once, and the next print, so a printer that was off for a minute stayed off and the
   * screen started asking to connect again.
   *
   * So every printer that is set up but not connected is quietly reopened in the background. No
   * picker, no prompt, nothing on screen: the browser only needs a tap for the FIRST pairing, and
   * after that reconnecting is allowed on its own.
   *
   * Backs off 15s → 30s → 60s while it keeps failing (a printer switched off for the night must
   * not sit there draining a tablet's battery), and goes back to 15s the moment one succeeds.
   * Paused while the page is hidden — it cannot print then anyway. */
  var KEEP_MIN = 15000, KEEP_MAX = 60000;
  var retry = {};    // slot -> { at: when to try again, wait: how long to leave it after a failure }
  function keepAlive() {
    if (document.hidden) return;
    var now = Date.now();
    Object.keys(channels).forEach(function (slot) {
      var ch = channels[slot];
      var r = retry[slot] || (retry[slot] = { at: 0, wait: KEEP_MIN });
      // nothing to do: not set up, never paired, or already connected
      if (!ch.active() || !ch.remembered() || ch.isConnected(ch.mode())) { r.at = 0; r.wait = KEEP_MIN; return; }
      if (now < r.at) return;
      r.at = now + r.wait;
      ch.reconnect().then(function (ok) {
        if (ok) { r.at = 0; r.wait = KEEP_MIN; }
        else r.wait = Math.min(KEEP_MAX, r.wait * 2);
      });
    });
  }
  setInterval(keepAlive, 5000);
  // back from the lock screen or another tab: try at once rather than waiting out the backoff
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { retry = {}; keepAlive(); } });

  /* ── telling the server what this device has ────────────────────────────────
   * Printer settings stay in this browser — a USB printer belongs to the machine it is plugged
   * into. But that left nobody able to answer "is the kitchen printer on?" from anywhere else:
   * the same account on another computer shows that computer's printers. So each device reports
   * itself, and the owner's Settings page can show the lot (api/device_printers.php).
   * It is a report and nothing more: no setting travels, nothing prints because of it. */
  var DEV_KEY = 'rgDeviceId';
  function deviceId() {
    var id;
    try { id = localStorage.getItem(DEV_KEY); } catch (e) { return ''; }
    if (!id) {
      id = (global.crypto && crypto.randomUUID) ? crypto.randomUUID()
        : 'd' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
      try { localStorage.setItem(DEV_KEY, id); } catch (e) {}
    }
    return id;
  }

  /** How printer n is doing, in the words api/device_printers.php understands. */
  function printerReport(n) {
    var s = settings(), p = global.getPrinterN(n, s);
    var jobs = [];
    if (s.billTo === n) jobs.push('bill');
    if (s.kotTo === n) jobs.push('kot');
    if (s.botTo === n) jobs.push('bot');
    var out = { n: n, mode: p.mode, width: p.widthMM, jobs: jobs, name: '', state: 'none' };
    if (!jobs.length) return out;                       // nothing goes to it: nothing to report
    if (p.mode === 'network') { out.state = p.networkIp ? 'net' : 'none'; out.name = p.networkIp ? p.networkIp + ':' + p.networkPort : ''; return out; }
    if (p.mode === 'browser') { out.state = 'dialog'; return out; }
    var ch = channels[p.slot];
    if (!ch || !ch.remembered()) return out;
    out.name = ch.info().name || '';
    out.state = ch.isConnected(ch.mode()) ? 'ok' : 'off';
    return out;
  }

  var lastSent = '', sending = false;
  function report(force) {
    if (sending || !global.fetch) return;
    var id = deviceId();
    if (!id) return;
    var body = {
      device_id: id,
      name: (function () { try { return localStorage.getItem('rgDeviceName') || ''; } catch (e) { return ''; } })(),
      // which screen this is, so the list reads "Kitchen display" rather than a bare id
      screen: (global.rgDeviceScreen || (document.querySelector('.kds-board') ? 'Kitchen display' : 'Dashboard')),
      printers: [printerReport(1), printerReport(2)]
    };
    var json = JSON.stringify(body);
    // only when something actually changed, or on the slow heartbeat
    if (!force && json === lastSent) return;
    sending = true;
    fetch('../api/device_printers.php', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: json
    }).then(function () { lastSent = json; }).catch(function () {})
      .then(function () { sending = false; });
  }
  global.rgReportPrinters = report;

  // on a change, and a heartbeat so "last seen" stays meaningful while nothing changes
  channels.bill.onChange(function () { report(false); });
  channels.kot.onChange(function () { report(false); });
  setInterval(function () { if (!document.hidden) report(true); }, 60000);
  setTimeout(function () { report(true); }, 4000);

  global.isDirectPrintMode = function (mode) {
    mode = mode || settings().mode;
    return mode === 'network' || mode === 'bluetooth' || mode === 'serial';
  };

  /**
   * Printer 1 or printer 2, flattened the same way whichever it is. Lives here rather than in
   * script.js because the Kitchen display never loads script.js and still has to route a ticket.
   */
  global.getPrinterN = function (n, s) {
    s = s || settings();
    return n === 2
      ? { n: 2, slot: 'kot', mode: s.mode2, networkIp: s.networkIp2, networkPort: s.networkPort2, serialBaud: s.serialBaud2, widthMM: s.widthMM2 }
      : { n: 1, slot: 'bill', mode: s.mode, networkIp: s.networkIp, networkPort: s.networkPort, serialBaud: s.serialBaud, widthMM: s.widthMM };
  };

  /** Which printer (1 or 2) a kind of ticket comes out of; 0 when this device does not print it. */
  global.rgPrinterForJob = function (job) {
    var s = settings();
    return job === 'bot' ? s.botTo : job === 'kot' ? s.kotTo : s.billTo;
  };

  // The paper width this job prints on. Two printers can take two different rolls, and the ESC/POS
  // layout is built to a character count, so it has to be asked per job and not read off printer 1.
  global.getPrintWidthMM = function (job) {
    var n = global.rgPrinterForJob(job);
    var p = global.getPrinterN(n || 1);
    return p.widthMM === 58 ? 58 : 80;
  };

  /**
   * Which printer a job goes to. job: 'bill' (default) | 'kot' | 'bot'.
   *   { kind: 'device',  slot, mode, widthMM }  a Bluetooth / USB printer on this device
   *   { kind: 'network', ip, port, name, widthMM }
   *   { kind: 'browser' }  nothing direct is set up: the print preview
   *   { kind: 'none' }     this device does not print this kind of ticket at all
   */
  global.rgPrintTarget = function (job) {
    var n = global.rgPrinterForJob(job);
    if (!n) return { kind: 'none' };
    var p = global.getPrinterN(n);
    var name = 'printer ' + n;
    if (p.mode === 'network') {
      return p.networkIp
        ? { kind: 'network', ip: p.networkIp, port: p.networkPort, name: name, widthMM: p.widthMM }
        : { kind: 'browser', widthMM: p.widthMM };
    }
    if (p.mode === 'bluetooth' || p.mode === 'serial') return { kind: 'device', slot: p.slot, mode: p.mode, widthMM: p.widthMM };
    return { kind: 'browser', widthMM: p.widthMM };
  };

  // True when this job can print with no dialog. Use this instead of isDirectPrintMode() for KOTs:
  // the kitchen printer may be set up even when bills go through the browser's print dialog.
  global.canDirectPrint = function (job) {
    var k = global.rgPrintTarget(job || 'bill').kind;
    return k === 'device' || k === 'network';
  };

  // Prints an EscPosBuilder on the printer for this job. Returns true when the print is on its way
  // (it's sent in the background, so the POS never waits for the paper), false when the caller
  // should show the normal print preview instead. If sending fails later, onFail runs (callers pass
  // "show the preview").
  // Bills and KOTs never open the browser's pairing window: not connected means the preview
  // straight away. Only Test print (opts.interactive) may open it.
  global.printDirect = async function (builder, onFail, opts) {
    opts = opts || {};
    var target = global.rgPrintTarget(opts.job || 'bill');
    if (target.kind === 'none') return false;   // callers decide what a never-printed ticket does
    if (target.kind === 'network') {
      var netOk = await global.printViaNetwork(builder, { ip: target.ip, port: target.port, name: target.name });
      if (!netOk && typeof onFail === 'function') onFail();
      return netOk;
    }
    if (target.kind !== 'device') {
      // browser mode: always show the preview
      if (typeof onFail === 'function') onFail();
      return false;
    }
    var api = channels[target.slot], mode = target.mode;
    var bytes = global.rgEscPosBytes ? global.rgEscPosBytes(builder) : builder.toUint8Array();
    if (!api.isConnected(mode)) {
      var ok = await api.quickReconnect();
      if (!ok && opts.interactive) {
        // still a click going on: the printer list can open straight away; otherwise ask first
        ok = navigator.userActivation && navigator.userActivation.isActive ? await api.pick(mode) : false;
        if (!ok) ok = (await askToConnect(mode, api)) && (await api.pick(mode));
      }
      if (!ok) {
        pushLog(target.slot, ['not connected' + (opts.quiet ? '' : ': showing the preview')]);
        // opts.quiet: a ticket printing by itself on a kitchen screen. Nobody is standing there to
        // read a message or close a window, and the keep-alive above will have the printer back in
        // a moment — so say nothing and let the caller try again later.
        if (!opts.interactive && !opts.quiet) say((target.slot === 'kot' ? 'The kitchen printer is' : 'Printer') + ' not connected, so here is the preview. Tap the printer button on the POS to connect it.', 'info');
        if (typeof onFail === 'function') onFail();
        return false;
      }
    }
    // bills and KOTs say which printer they went to (Test print has its own message)
    if (!opts.wait && !opts.quiet) say('Printing on ' + (api.info().name || 'your printer'), 'success');
    var job = api.write(bytes).then(function () { pushLog(target.slot, ['sent', String(bytes.length), 'bytes']); return true; }).catch(function (e) {
      pushLog(target.slot, ['send failed:', String(e && e.name), String(e && e.message)]);
      api.noteFailure('Printing failed: ' + (e && e.message ? e.message : 'printer did not respond'));
      if (!opts.quiet) say('Printing failed: ' + (e && e.message ? e.message : 'printer did not respond') + '.' + (onFail ? ' Showing preview instead.' : ''), 'error');
      if (typeof onFail === 'function') onFail();
      return false;
    });
    // a ticket printing by itself waits for the answer, so a failure can be tried again
    return (opts.wait || opts.quiet) ? job : true;
  };

  // A connect that went wrong gets a window that stays until it's read, with what to try next.
  async function showProblem(title, msg, mode) {
    var tips = mode === 'serial'
      ? ['Check the USB cable, or that the printer is paired in Windows Bluetooth settings.', 'If the receipt comes out as symbols, change Speed in Settings > Printer.']
      : ['If the printer never appears in the list, it almost certainly speaks only classic Bluetooth, which no website can see. On Windows: pair it in Bluetooth settings, then pick USB printer in Settings › Printer — Windows gives it a COM port and that route works. Most counter-top receipt printers (ZKTeco, Epson, TVS and the rest) are this kind.',
         'Turn the printer off and on, and keep it close.',
         'Disconnect it from any other phone or app — a printer takes one connection at a time.',
         'If the list shows two names for it, try the other one.'];
    if (global.Swal) {
      await global.Swal.fire({
        title: title, icon: 'error', confirmButtonText: 'OK', confirmButtonColor: '#2563eb',
        html: '<p style="margin:0 0 10px;">' + escHtml(msg) + '</p><ul style="text-align:left;margin:0;padding-left:18px;font-size:.88em;line-height:1.5;">' +
          tips.map(function (t) { return '<li>' + escHtml(t) + '</li>'; }).join('') + '</ul>'
      });
    } else say(msg, 'error');
  }

  async function askToConnect(mode, api) {
    if (!supported[mode]) { say('This browser can\'t reach the printer directly. Showing preview instead.', 'error'); return false; }
    var name = api.info().name;
    var text = name ? name + ' is not connected. Turn it on, then connect.' : 'No ' + (mode === 'bluetooth' ? 'Bluetooth' : 'USB') + ' printer is connected on this device yet.';
    if (global.Swal) {
      var r = await global.Swal.fire({
        title: 'Connect the printer?', text: text, icon: 'info',
        showCancelButton: true, confirmButtonText: 'Connect and print', cancelButtonText: 'Show preview',
        confirmButtonColor: '#2563eb', cancelButtonColor: '#6b7280', reverseButtons: true
      });
      return !!r.isConfirmed;
    }
    return global.confirm(text + '\n\nConnect and print?');
  }

  /* ── printer pill(s) on the POS, beside "Point of Sale" ── */
  // One per printer in use, so a counter with a kitchen printer can see at a glance that both are
  // on. With a single printer this is exactly the one pill it has always been.
  function paintPill(slot) {
    var head = document.querySelector('#posPage .page-header');
    var api = channels[slot], info = api.info();
    var id = slot === 'bill' ? 'rgPrinterPill' : 'rgPrinterPillKot';
    var p = document.getElementById(id);
    if (!head || !info.active) { if (p) p.remove(); return; }
    if (!p) {
      p = document.createElement('button'); p.type = 'button'; p.id = id;
      p.setAttribute('data-rg-slot', slot);
      head.classList.add('po-head'); head.appendChild(p);
    }
    var what = slot === 'kot' ? 'Kitchen' : '';
    var cls = info.state === 'connected' ? 'on' : info.state === 'connecting' ? 'sync' : 'off';
    p.className = 'po-pill rg-printer-pill ' + cls;
    p.innerHTML = '<span class="material-symbols-rounded">' + (info.state === 'connecting' ? 'sync' : 'print') + '</span>' +
      (info.state === 'connected' ? [what, (info.name || 'printer') + ' ready'].filter(Boolean).join(' · ')
        : info.state === 'connecting' ? 'Connecting ' + (what ? what.toLowerCase() + ' ' : '') + (info.name || 'printer') + '…'
        : info.name ? [what, info.name].filter(Boolean).join(' · ') + ' off · tap to connect'
        : 'Connect ' + (what ? 'kitchen printer' : 'printer'));
    p.title = info.name ? (what ? what + ': ' : '') + info.name : 'Connect your ' + (what ? 'kitchen printer' : 'receipt printer');
  }
  function paintPills() { paintPill('bill'); paintPill('kot'); }

  document.addEventListener('click', function (e) {
    var pill = e.target.closest('.rg-printer-pill');
    if (!pill) return;
    var api = channels[pill.getAttribute('data-rg-slot')] || channels.bill;
    if (api.isConnected(api.mode())) { say('Printing to ' + (api.info().name || 'your printer'), 'success'); return; }
    // the click lets the picker open if the quiet reconnect can't find it; the browser only
    // allows that for a few seconds after the tap, so don't wait long for the reconnect
    Promise.race([api.reconnect(), sleep(2000).then(function () { return false; })]).then(function (ok) { if (!ok) api.pick(); });
  });

  channels.bill.onChange(paintPills);
  channels.kot.onChange(paintPills);

  document.addEventListener('DOMContentLoaded', function () {
    paintPills();
    // the kitchen printer second: the bill printer claims its port first, so two printers of the
    // same model keep the order they were set up in
    if (supported.bluetooth || supported.serial) {
      channels.bill.reconnect().then(function () { channels.kot.reconnect(); });
    }
    // the POS header may be drawn after load; repaint when pages switch
    document.addEventListener('click', function () { setTimeout(paintPills, 0); });
  });
})(window);
