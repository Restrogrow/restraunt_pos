/**
 * Order details › Delivery.
 *
 * Two ways a delivery order gets a rider, one card:
 *
 *  1. **A rider booked for you** (top, api/quick_delivery.php, config/quick_delivery.php), for a
 *     restaurant Super Admin switched it on for: Get price, Book rider, Cancel, the live status, the
 *     rider's name and phone, the tracking link — and the restaurant's own settings (which company,
 *     when the rider is booked, how long the food takes, whether the customer pays the fee). When a
 *     booking fails the restaurant is offered Try again / the other company / our own delivery.
 *  2. **Book a delivery app yourself** (below) for everything else. No API: each button copies the drop
 *     (customer, phone, address, map pin, cash to collect) and opens the app. Uber's documented link
 *     (m.uber.com/ul) also fills pickup and drop by itself; the others only open (Android) or their
 *     website, so staff paste the drop there. "Phone QR" shows the same link as a QR so an employee can
 *     book from their own phone. Then the driver's name / phone / the app's tracking link are saved
 *     (api/delivery_partner.php) and the customer's tracking page shows them; "Send rider page" gives
 *     the driver the existing rider page (Picked up → On the way → Delivered) on WhatsApp.
 *
 * A company we book through its API is never also one of these buttons: the server leaves it out of
 * `partners`, so Borzo's button goes once Borzo is set up and one order can't have two riders.
 *
 * script.js puts <div class="rg-book-delivery"> in the Delivery box and calls rgBookDeliveryInit(order).
 */
(function () {
  var APPS = [
    { id: 'uber', t: 'Uber', c: '#000000', pkg: 'com.ubercab', web: 'https://m.uber.com/' },
    { id: 'rapido', t: 'Rapido', c: '#f9c933', ink: '#111', pkg: 'com.rapido.passenger', web: 'https://www.rapido.bike/' },
    { id: 'porter', t: 'Porter', c: '#1b4dd4', pkg: 'com.theporter.android.customerapp', web: 'https://porter.in/' },
    { id: 'borzo', t: 'Borzo', c: '#e5195f', pkg: 'in.wefast', web: 'https://borzodelivery.com/in/' },
    { id: 'ola', t: 'Ola', c: '#1c8c3c', pkg: 'com.olacabs.customer', web: 'https://www.olacabs.com/' }
  ];
  var orders = {};
  // only the apps the server still offers by hand (a company we book through its API drops out)
  function apps(partners) { return APPS.filter(function (a) { return !partners || partners[a.id]; }); }

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function num(v) { var n = parseFloat(v); return isFinite(n) && n !== 0 ? n : null; }
  function isAndroid() { return /Android/i.test(navigator.userAgent || ''); }
  // window.currencySymbol can be the page's #currencySymbol field (an element), not the symbol
  function money(v) { var s = window.currencySymbol; return (typeof s === 'string' && s ? s : (s && s.value) || '₹') + Math.round(parseFloat(v) || 0); }

  function points(o) {
    return { rLat: num(window.restaurantLat), rLng: num(window.restaurantLng), cLat: num(o.address_lat), cLng: num(o.address_lng) };
  }
  function dropAddress(o) { return [o.customer_address, o.landmark ? 'Landmark: ' + o.landmark : ''].filter(Boolean).join(', '); }
  function pinLink(o) {
    var p = points(o);
    return p.cLat ? 'https://maps.google.com/?q=' + p.cLat + ',' + p.cLng : 'https://maps.google.com/?q=' + encodeURIComponent(o.customer_address || '');
  }
  function cashToCollect(o) {
    return String(o.payment_status || '') !== 'Paid' ? Math.max(0, (parseFloat(o.total) || 0) - (parseFloat(o.wallet_paid) || 0)) : 0;
  }
  // what gets copied before an app opens: paste it into the app's drop / notes
  function dropText(o) {
    var cash = cashToCollect(o);
    return [
      'Order ' + (o.order_number || ''),
      'Pickup: ' + (window.restaurantName || '') + (window.restaurantAddressText ? ', ' + window.restaurantAddressText : ''),
      'Drop: ' + (o.customer_name || 'Customer') + (o.customer_phone ? ' · ' + o.customer_phone : ''),
      dropAddress(o),
      'Map: ' + pinLink(o),
      cash ? 'Cash to collect: ' + money(cash) : 'Paid online — collect nothing'
    ].filter(Boolean).join('\n');
  }

  // Uber's documented universal link: pickup + drop filled in (https://developer.uber.com/docs/deep-linking)
  function uberLink(o) {
    var p = points(o), q = ['action=setPickup'];
    if (p.rLat) q.push('pickup[latitude]=' + p.rLat, 'pickup[longitude]=' + p.rLng, 'pickup[nickname]=' + encodeURIComponent(window.restaurantName || 'Restaurant'));
    else q.push('pickup=my_location');
    if (p.cLat) q.push('dropoff[latitude]=' + p.cLat, 'dropoff[longitude]=' + p.cLng);
    q.push('dropoff[nickname]=' + encodeURIComponent((o.customer_name || 'Customer') + ' ' + (o.order_number || '')));
    if (o.customer_address) q.push('dropoff[formatted_address]=' + encodeURIComponent(dropAddress(o)));
    return 'https://m.uber.com/ul/?' + q.join('&');
  }
  // the others publish no link with addresses: open the Android app (or its website)
  function appLink(app, o) {
    if (app.id === 'uber') return uberLink(o);
    if (isAndroid()) return 'intent://#Intent;package=' + app.pkg + ';S.browser_fallback_url=' + encodeURIComponent(app.web) + ';end';
    return app.web;
  }
  // the QR is scanned by a phone camera, which can't follow intent:// links: Uber gets its link,
  // the others the drop pin so the employee can share it into the app
  function qrLink(app, o) { return app.id === 'uber' ? uberLink(o) : pinLink(o); }

  function copy(text) {
    if (navigator.clipboard && navigator.clipboard.writeText) return navigator.clipboard.writeText(text).catch(fallbackCopy.bind(null, text));
    fallbackCopy(text);
    return Promise.resolve();
  }
  function fallbackCopy(text) {
    var ta = document.createElement('textarea');
    ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
    document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); } catch (e) {}
    ta.remove();
  }
  function qrSvg(text) {
    if (typeof window.qrcode !== 'function') return '<a href="' + esc(text) + '" target="_blank" rel="noopener">' + esc(text) + '</a>';
    var q = window.qrcode(0, 'M'); q.addData(text); q.make();
    return q.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
  }

  function box(o) { return document.querySelector('.rg-book-delivery[data-order="' + o.id + '"]'); }

  function render(o, saved, partners) {
    var el = box(o);
    if (!el) return;
    var p = points(o);
    var btn = 'display:inline-flex;align-items:center;gap:6px;border:0;border-radius:8px;padding:7px 12px;font:600 0.82rem Poppins,sans-serif;cursor:pointer;';
    var field = 'width:100%;padding:7px 9px;border:1px solid #d1d5db;border-radius:7px;font:0.85rem Poppins,sans-serif;box-sizing:border-box;';
    var opts = Object.keys(partners).map(function (k) { return '<option value="' + k + '"' + (saved.partner === k ? ' selected' : '') + '>' + esc(partners[k]) + '</option>'; }).join('');
    var list = apps(partners);
    el.innerHTML = '<div data-qd-box></div>' +
      '<div style="margin-top:0.75rem;padding:0.75rem;background:#fff;border:1px solid #bbf7d0;border-radius:8px;">' +
        '<strong style="font-size:0.9rem;color:#14532d;">' + (quick[o.id] ? 'Or book a delivery app yourself' : 'Book a delivery partner') + '</strong>' +
        '<p style="margin:4px 0 8px;font-size:0.78rem;color:#4b5563;">Tap an app: the drop details are copied, then the app opens. ' +
          (p.rLat && p.cLat ? '<b>Uber</b> opens with pickup and drop already filled in.' : '<b>Uber</b> fills the drop' + (p.rLat ? '' : ' (set your location in Settings › Location for the pickup)') + '.') +
          ' In the others, paste the drop.</p>' +
        '<div style="display:flex;flex-wrap:wrap;gap:6px;">' + list.map(function (a) {
          return '<button type="button" data-bd-open="' + a.id + '" style="' + btn + 'background:' + a.c + ';color:' + (a.ink || '#fff') + ';">' + esc(a.t) + '</button>';
        }).join('') +
          '<button type="button" data-bd-copy style="' + btn + 'background:#f1f5f9;color:#111827;"><span class="material-symbols-rounded" style="font-size:16px;">content_copy</span>Copy drop</button>' +
        '</div>' +
        '<div style="margin-top:8px;display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:0.78rem;color:#4b5563;">Phone QR:' + list.map(function (a) {
          return '<button type="button" data-bd-qr="' + a.id + '" style="border:1px solid #d1d5db;background:#fff;border-radius:6px;padding:3px 8px;font:500 0.75rem Poppins,sans-serif;cursor:pointer;">' + esc(a.t) + '</button>';
        }).join('') + '</div>' +
        '<div data-bd-qrbox style="display:none;margin-top:8px;text-align:center;"></div>' +
        '<div style="margin-top:10px;padding-top:10px;border-top:1px dashed #d1d5db;">' +
          '<div style="font-size:0.82rem;font-weight:600;color:#14532d;margin-bottom:6px;">After booking: who is delivering?</div>' +
          (saved.own_rider ? '<p style="margin:0;font-size:0.8rem;color:#92400e;">One of your own riders has this order.</p>' :
          saved.booked_ride ? '<p style="margin:0;font-size:0.8rem;color:#4b5563;">A ' + esc(saved.booked_name || 'booked') + ' rider has this order (above).</p>' :
          '<div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;">' +
            '<select data-bd-f="partner" style="' + field + '"><option value="">— App —</option>' + opts + '</select>' +
            '<input data-bd-f="rider_name" placeholder="Driver name" value="' + esc(saved.partner ? saved.rider_name : '') + '" style="' + field + '">' +
            '<input data-bd-f="rider_phone" placeholder="Driver phone" inputmode="tel" value="' + esc(saved.partner ? saved.rider_phone : '') + '" style="' + field + '">' +
            '<input data-bd-f="track_url" placeholder="Tracking link from the app (optional)" value="' + esc(saved.track_url) + '" style="' + field + '">' +
          '</div>' +
          '<div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px;">' +
            '<button type="button" data-bd-save style="' + btn + 'background:#16a34a;color:#fff;">Save</button>' +
            '<button type="button" data-bd-wa style="' + btn + 'background:#25d366;color:#fff;" title="The driver gets the rider page to tap Picked up → On the way → Delivered">Send rider page on WhatsApp</button>' +
            (saved.partner ? '<button type="button" data-bd-clear style="' + btn + 'background:#fff;color:#b91c1c;border:1px solid #fecaca;">Remove</button>' : '') +
          '</div>') +
          '<p data-bd-msg style="margin:6px 0 0;font-size:0.78rem;color:#166534;">' + (saved.partner && !saved.booked_ride ? 'Sent with ' + esc(partners[saved.partner] || saved.partner) + '. The customer sees the driver on their tracking page.' : '') + '</p>' +
        '</div>' +
      '</div>';
  }

  function msg(el, text, bad) { var m = el.querySelector('[data-bd-msg]'); if (m) { m.textContent = text; m.style.color = bad ? '#b91c1c' : '#166534'; } }
  function val(el, k) { var f = el.querySelector('[data-bd-f="' + k + '"]'); return f ? f.value.trim() : ''; }

  function save(o, el, clear) {
    var body = clear ? { order_id: o.id, partner: '' } : { order_id: o.id, partner: val(el, 'partner'), rider_name: val(el, 'rider_name'), rider_phone: val(el, 'rider_phone'), track_url: val(el, 'track_url') };
    if (!clear && !body.partner) { msg(el, 'Pick which app is delivering.', true); return Promise.resolve(false); }
    return fetch('../api/delivery_partner.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify(body) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.success) { msg(el, d.message || 'Could not save', true); return false; }
        load(o);
        return true;
      })
      .catch(function () { msg(el, 'Could not save. Check the internet.', true); return false; });
  }

  // the existing rider page (api/generate_delivery_qr.php) on the driver's WhatsApp
  function sendRiderPage(o, el) {
    var phone = val(el, 'rider_phone').replace(/[^\d]/g, '');
    if (!phone) { msg(el, "Type the driver's phone first.", true); return; }
    if (phone.length === 10) phone = '91' + phone;
    var win = window.open('', '_blank');
    save(o, el).then(function (ok) {
      if (!ok) { if (win) win.close(); return; }
      return fetch('../api/generate_delivery_qr.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, credentials: 'same-origin', body: 'order_id=' + o.id })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d.success) { if (win) win.close(); msg(el, d.message || 'Could not make the rider page', true); return; }
          var text = 'Order ' + (o.order_number || '') + ' — ' + (window.restaurantName || '') + '\n' + dropText(o).split('\n').slice(2).join('\n') +
            '\n\nTap here at pickup and when delivered:\n' + d.qr_url;
          var url = 'https://wa.me/' + phone + '?text=' + encodeURIComponent(text);
          if (win) win.location = url; else window.open(url, '_blank');
        });
    });
  }

  function wire(o) {
    var el = box(o);
    if (!el || el.dataset.wired) return;
    el.dataset.wired = '1';
    el.addEventListener('click', function (ev) {
      var b = ev.target.closest('button');
      if (!b) return;
      var app = APPS.filter(function (a) { return a.id === (b.getAttribute('data-bd-open') || b.getAttribute('data-bd-qr')); })[0];
      if (b.hasAttribute('data-bd-open') && app) {
        var link = appLink(app, o);
        copy(dropText(o)).then(function () {
          msg(el, 'Drop details copied. ' + (app.id === 'uber' ? 'Check pickup and drop in Uber.' : 'Paste them in ' + app.t + '.'));
          var sel = el.querySelector('[data-bd-f="partner"]'); if (sel && !sel.value) sel.value = app.id;
          if (/^intent:/.test(link)) window.location.href = link; else window.open(link, '_blank', 'noopener');
        });
      } else if (b.hasAttribute('data-bd-copy')) {
        copy(dropText(o)).then(function () { msg(el, 'Drop details copied.'); });
      } else if (b.hasAttribute('data-bd-qr') && app) {
        var qb = el.querySelector('[data-bd-qrbox]');
        if (qb.style.display !== 'none' && qb.dataset.app === app.id) { qb.style.display = 'none'; return; }
        qb.dataset.app = app.id;
        qb.style.display = '';
        qb.innerHTML = '<div style="width:180px;margin:0 auto;">' + qrSvg(qrLink(app, o)) + '</div>' +
          '<p style="margin:4px 0 0;font-size:0.75rem;color:#4b5563;">' + (app.id === 'uber' ? 'Scan with the phone camera: Uber opens with pickup and drop.' : 'Scan to get the drop pin, then share it into ' + esc(app.t) + '.') + '</p>';
      } else if (b.hasAttribute('data-bd-save')) {
        save(o, el);
      } else if (b.hasAttribute('data-bd-clear')) {
        save(o, el, true);
      } else if (b.hasAttribute('data-bd-wa')) {
        sendRiderPage(o, el);
      }
    });
  }

  // ── a rider booked for you (api/quick_delivery.php, config/quick_delivery.php) ──
  var quick = {};   // order id => last GET answer, when switched on for the restaurant
  var quickNote = {};   // order id => [message, is an error] shown once after the card is redrawn
  function qdBox(o) { var el = box(o); return el ? el.querySelector('[data-qd-box]') : null; }
  function qdPost(body) {
    return fetch('../api/quick_delivery.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }
  // the company that isn't the one being used now, so a failed booking can be retried elsewhere
  function otherProvider(d) {
    var keys = Object.keys(d.providers || {});
    for (var i = 0; i < keys.length; i++) if (keys[i] !== d.provider) return keys[i];
    return '';
  }
  /** Which company, when the rider is booked, how long the food takes, who pays the fee. */
  function qdSettingsPanel(d) {
    if (!d.can_change) return '';
    var sel = 'padding:4px 6px;border:1px solid #d1d5db;border-radius:6px;font:0.75rem Poppins,sans-serif;max-width:100%;';
    var lab = 'font-size:0.75rem;color:#4b5563;display:flex;align-items:center;gap:6px;flex-wrap:wrap;';
    var many = Object.keys(d.providers || {}).length > 1;
    return '<details style="margin-top:8px;">' +
      '<summary style="cursor:pointer;font-size:0.78rem;color:#5b21b6;font-weight:600;">Delivery settings</summary>' +
      '<div style="display:flex;flex-wrap:wrap;gap:10px 16px;margin-top:8px;">' +
        (many ? '<label style="' + lab + '">Company' +
          '<select data-qd-set="provider" style="' + sel + '"><option value="">Whichever is available</option>' +
          Object.keys(d.providers).map(function (k) { return '<option value="' + k + '"' + (d.provider_set === k ? ' selected' : '') + '>' + esc(d.providers[k]) + '</option>'; }).join('') +
          '</select></label>' +
        '<label style="' + lab + '">If it finds no rider' +
          '<select data-qd-set="fallback_provider" style="' + sel + '"><option value="">Tell me instead</option>' +
          Object.keys(d.providers).map(function (k) { return '<option value="' + k + '"' + (d.fallback_provider === k ? ' selected' : '') + '>Try ' + esc(d.providers[k]) + '</option>'; }).join('') +
          '</select></label>' : '') +
        '<label style="' + lab + '">Book the rider' +
          '<select data-qd-set="auto_mode" style="' + sel + '">' +
          Object.keys(d.auto_modes || {}).map(function (k) { return '<option value="' + k + '"' + (d.auto_mode === k ? ' selected' : '') + '>' + esc(d.auto_modes[k]) + '</option>'; }).join('') +
          '</select></label>' +
        '<label style="' + lab + '">Food takes' +
          '<input data-qd-set="prep_minutes" type="number" min="0" max="' + (d.prep_max || 120) + '" step="5" value="' + (d.prep_minutes || 0) + '" style="' + sel + 'width:64px;"> min' +
        '</label>' +
        '<label style="' + lab + '"><input data-qd-set="pass_charge" type="checkbox"' + (d.pass_charge ? ' checked' : '') + '> The customer pays the rider\'s fee</label>' +
        (d.pass_charge ? '<label style="' + lab + '">plus' +
          '<input data-qd-set="markup_pct" type="number" min="0" max="200" step="1" value="' + (d.markup_pct || 0) + '" style="' + sel + 'width:60px;"> %' +
        '</label>' : '') +
        '<label style="' + lab + '">The rider asks for' +
          '<input data-qd-set="pickup_contact_name" type="text" placeholder="Counter" value="' + esc(d.pickup_contact_name || '') + '" style="' + sel + 'width:110px;">' +
          '<input data-qd-set="pickup_phone" type="tel" placeholder="Pickup phone" value="' + esc(d.pickup_phone || '') + '" style="' + sel + 'width:120px;">' +
        '</label>' +
      '</div>' +
      '<p style="margin:6px 0 0;font-size:0.72rem;color:#6b7280;">"Food takes" is when the rider is asked to arrive, so they are not waiting at your counter. ' +
        'The pickup address and map pin come from Settings › Location.</p>' +
    '</details>';
  }
  function qdRender(o, d, note, bad) {
    if (note === undefined && quickNote[o.id]) { note = quickNote[o.id][0]; bad = quickNote[o.id][1]; delete quickNote[o.id]; }
    var el = qdBox(o);
    if (!el || !d || !d.enabled) { if (el) el.innerHTML = ''; return; }
    var b = d.booking, live = b && ['booking', 'booked', 'picked_up', 'on_the_way'].indexOf(b.status) > -1;
    var name = (b && b.provider_name) || d.provider_name || 'Delivery';
    var other = otherProvider(d);
    var btn = 'display:inline-flex;align-items:center;gap:6px;border:0;border-radius:8px;padding:7px 12px;font:600 0.82rem Poppins,sans-serif;cursor:pointer;';
    var ic = function (n) { return '<span class="material-symbols-rounded" style="font-size:16px;vertical-align:middle;">' + n + '</span>'; };
    var head = '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">' +
      '<strong style="font-size:0.9rem;color:#4c1d95;display:flex;align-items:center;gap:6px;">' + ic('two_wheeler') + esc(name) + ' rider</strong>' +
      '</div>';
    var body = '';
    if (live) {
      body = '<div style="margin-top:8px;font-size:0.85rem;color:#111827;"><b>' + esc(b.label) + '</b>' + (b.provider_status && b.provider_status !== b.label ? ' · ' + esc(b.provider_status) : '') +
        (b.rate ? ' · ' + money(b.rate) : '') + (b.auto ? ' · booked automatically' : '') + '</div>' +
        (b.rider_name || b.rider_phone ? '<div style="margin-top:4px;font-size:0.82rem;color:#374151;">' + ic('person') + ' ' + esc(b.rider_name || 'Rider') +
          (b.rider_phone ? ' · <a href="tel:' + esc(b.rider_phone) + '" style="color:#4c1d95;font-weight:600;">' + esc(b.rider_phone) + '</a>' : '') + '</div>' : '') +
        '<div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px;">' +
          (b.track_url ? '<a href="' + esc(b.track_url) + '" target="_blank" rel="noopener" style="' + btn + 'background:#ede9fe;color:#4c1d95;text-decoration:none;">' + ic('location_on') + 'Track</a>' : '') +
          '<button type="button" data-qd-refresh style="' + btn + 'background:#f1f5f9;color:#111827;">' + ic('refresh') + 'Refresh</button>' +
          (b.can_cancel ? '<button type="button" data-qd-cancel style="' + btn + 'background:#fff;color:#b91c1c;border:1px solid #fecaca;">Cancel rider</button>' : '') +
        '</div>';
    } else if (b && b.status === 'delivered') {
      body = '<p style="margin:8px 0 0;font-size:0.85rem;color:#166534;">' + ic('task_alt') + ' Delivered by the ' + esc(name) + ' rider' + (b.rate ? ' (' + money(b.rate) + ')' : '') + '.</p>';
    } else if (d.blocker) {
      body = '<p style="margin:8px 0 0;font-size:0.8rem;color:#6b7280;">' + esc(d.blocker) + '</p>';
    } else {
      var failed = b && b.status === 'failed';
      body = (failed && b.error ? '<p style="margin:8px 0 0;font-size:0.8rem;color:#b91c1c;">' + ic('error') + ' ' + esc(b.error) + '</p>' :
          b && b.status === 'cancelled' ? '<p style="margin:8px 0 0;font-size:0.8rem;color:#6b7280;">The last rider was cancelled' + (b.provider_status ? ' (' + esc(b.provider_status) + ')' : '') +
            (b.cancel_fee ? '. ' + esc(name) + ' charged ' + money(b.cancel_fee) + ' for cancelling that late' : '') + '.</p>' : '') +
        '<p style="margin:8px 0 0;font-size:0.78rem;color:#4b5563;">A nearby rider picks up the food and delivers it; the customer sees the ride on their tracking page.' +
          (cashToCollect(o) ? ' The rider collects ' + money(cashToCollect(o)) + ' in cash.' : '') + '</p>' +
        '<div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px;">' +
          '<button type="button" data-qd-quote style="' + btn + 'background:#f1f5f9;color:#111827;">' + ic('sell') + 'Get price</button>' +
          '<button type="button" data-qd-book style="' + btn + 'background:#7c3aed;color:#fff;">' + ic('two_wheeler') + (failed ? 'Try ' + esc(name) + ' again' : 'Book rider') + '</button>' +
          // a failed booking: the other company, or hand it to the restaurant's own people
          (failed && other ? '<button type="button" data-qd-book-other="' + esc(other) + '" style="' + btn + 'background:#fff;color:#4c1d95;border:1px solid #ddd6fe;">' + ic('swap_horiz') + 'Use ' + esc(d.providers[other]) + '</button>' : '') +
          (failed ? '<button type="button" data-qd-own style="' + btn + 'background:#fff;color:#374151;border:1px solid #d1d5db;">' + ic('directions_bike') + 'Our own delivery</button>' : '') +
        '</div>';
    }
    el.innerHTML = '<div style="margin-top:0.75rem;padding:0.75rem;background:#faf5ff;border:1px solid #ddd6fe;border-radius:8px;">' + head + body +
      '<p data-qd-msg style="margin:6px 0 0;font-size:0.78rem;color:' + (bad ? '#b91c1c' : '#5b21b6') + ';">' + esc(note || '') + '</p>' +
      qdSettingsPanel(d) + '</div>';
  }
  function qdLoad(o, note, bad) {
    return fetch('../api/quick_delivery.php?order_id=' + encodeURIComponent(o.id), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        var was = quick[o.id] !== undefined && !!quick[o.id];
        quick[o.id] = d && d.success && d.enabled ? d : null;
        if (was !== !!quick[o.id]) return load(o);   // the box appears or goes: redraw the whole card
        qdRender(o, quick[o.id], note, bad);
      })
      .catch(function () {});
  }
  function qdWire(o) {
    var el = box(o);
    if (!el || el.dataset.qdWired) return;
    el.dataset.qdWired = '1';
    var busy = false;
    var say = function (t, bad) { var m = el.querySelector('[data-qd-msg]'); if (m) { m.textContent = t; m.style.color = bad ? '#b91c1c' : '#5b21b6'; } };
    // one settings control changed: send only that one, so two people editing don't overwrite each other
    var saveSetting = function (f) {
      var key = f.getAttribute('data-qd-set');
      var body = { action: 'settings' };
      body[key] = f.type === 'checkbox' ? (f.checked ? 1 : 0) : f.value;
      qdPost(body).then(function (d) {
        if (!d.success) { say(d.message || 'Could not save', true); return; }
        say('Saved.');
        // the panel itself changes with these two (the mark-up box appears, the company list reorders)
        if (key === 'pass_charge' || key === 'provider') { delete quick[o.id]; return qdLoad(o, 'Saved.'); }
      }).catch(function () { say('Could not save. Check the internet.', true); });
    };
    el.addEventListener('change', function (ev) {
      var f = ev.target.closest('[data-qd-set]');
      if (f) return void saveSetting(f);
      var s = ev.target.closest('[data-qd-auto]');   // the old single dropdown, still honoured
      if (s) qdPost({ action: 'settings', auto_mode: s.value }).then(function (d) { say(d.success ? 'Saved.' : d.message, !d.success); }).catch(function () { say('Could not save. Check the internet.', true); });
    });
    el.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-qd-quote],[data-qd-book],[data-qd-book-other],[data-qd-cancel],[data-qd-refresh],[data-qd-own]');
      if (!b || busy) return;
      if (b.hasAttribute('data-qd-refresh')) { qdLoad(o); return; }
      // "our own delivery": the order goes back to the riders board, where it can be assigned by hand
      if (b.hasAttribute('data-qd-own')) {
        busy = true; b.disabled = true;
        say('Leaving this one to your own riders…');
        quickNote[o.id] = ['This delivery is yours to assign — see Delivery › Riders, or book an app below.', false];
        delete quick[o.id];
        load(o).then(function () { busy = false; });
        return;
      }
      var d = quick[o.id] || {};
      var provider = b.getAttribute('data-qd-book-other') || '';
      var action = b.hasAttribute('data-qd-quote') ? 'quote' : b.hasAttribute('data-qd-cancel') ? 'cancel' : 'book';
      var who = provider ? (d.providers || {})[provider] : ((d.booking && d.booking.provider_name) || d.provider_name || 'the delivery company');
      busy = true; b.disabled = true;
      say(action === 'quote' ? 'Asking ' + who + '…' : action === 'book' ? 'Booking a rider with ' + who + '… (this can take a few seconds)' : 'Cancelling…');
      var body = { action: action, order_id: o.id };
      if (provider) body.provider = provider;
      qdPost(body).then(function (r) {
        if (action === 'quote') { say(r.message || '', !r.success); return; }
        // booked or cancelled: redraw the whole card (the delivery-app part changes too), keeping the message
        quickNote[o.id] = [r.message || '', !r.success];
        delete quick[o.id];
        return load(o);
      }).catch(function () { say('Could not reach the server. Check the internet.', true); })
        .then(function () { busy = false; b.disabled = false; });
    });
  }

  function load(o) {
    return fetch('../api/delivery_partner.php?order_id=' + encodeURIComponent(o.id), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.success) { var el = box(o); if (el) el.innerHTML = ''; return; }   // no permission: show nothing
        render(o, d.delivery || {}, d.partners || {});
        wire(o);
        qdWire(o);
        if (quick[o.id] !== undefined) qdRender(o, quick[o.id]); else qdLoad(o);
      })
      .catch(function () {});
  }

  window.rgBookDeliveryInit = function (order) {
    if (!order || order.order_type !== 'Delivery' || ['Cancelled', 'Rejected'].indexOf(order.order_status) > -1) return;
    orders[order.id] = order;
    load(order);
  };
})();
