/**
 * "Pay by UPI" for the counter: a QR the customer scans, and a link that opens their UPI app with
 * the bill amount already in it. Mirrors main/config/upi_link.php — keep the two in step.
 *
 *   rgUpiPay.show({ upi: 'spicegarden@okhdfcbank', name: 'Spice Garden',
 *                   amount: 450, note: 'Order ORD-20261109-0042', ref: 'ORD202611090042' });
 *
 * Why it shows the QR, the link and the UPI ID all three:
 *
 *  - The **QR** is the one that always works. The customer scans it with their own phone, which is
 *    the phone that has the UPI app — the counter's screen usually does not.
 *  - The **link** is for when this is already the customer's phone (a waiter's handset, or the
 *    customer tapping it themselves). On a desktop browser `upi://` does nothing at all, so the
 *    button says where it goes rather than pretending.
 *  - The **UPI ID as text** is the fallback for a phone that will not scan and will not follow the
 *    link. It can be copied.
 *
 * Nothing here tells the till that money arrived — UPI has no callback to us. The cashier still
 * marks the bill paid, which is why the reference is in the link and on screen: it reaches the bank
 * statement, and that is what makes the two sides matchable later.
 */
(function () {
  'use strict';

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  /**
   * A UPI ID, cleaned up, or '' if it is not one. Same rule as rgUpiId() in PHP.
   *
   * Trimmed, never rewritten in the middle: stripping the spaces out of "has space@ybl" would make
   * it a different, possibly real, UPI ID and send money there without a word.
   */
  function cleanId(raw) {
    var v = String(raw == null ? '' : raw).trim();
    return /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}@[A-Za-z][A-Za-z0-9.-]{1,32}$/.test(v) ? v.toLowerCase() : '';
  }

  /** Letters and digits only, 35 at most — all `tr` reliably carries. */
  function cleanRef(raw) {
    return String(raw == null ? '' : raw).replace(/[^A-Za-z0-9]/g, '').toUpperCase().slice(0, 35);
  }

  function buildLink(o) {
    var upi = cleanId(o && o.upi);
    if (!upi) return '';
    var q = ['pa=' + encodeURIComponent(upi)];
    var name = String((o && o.name) || '').trim();
    if (name) q.push('pn=' + encodeURIComponent(name.slice(0, 50)));
    var amount = Math.round((parseFloat(o && o.amount) || 0) * 100) / 100;
    if (amount > 0) q.push('am=' + amount.toFixed(2));
    q.push('cu=' + encodeURIComponent(String((o && o.currency) || 'INR').toUpperCase()));
    var note = String((o && o.note) || '').trim();
    if (note) q.push('tn=' + encodeURIComponent(note.slice(0, 50)));
    var ref = cleanRef(o && o.ref);
    if (ref) q.push('tr=' + ref);
    return 'upi://pay?' + q.join('&');
  }

  /**
   * A plain wallet id (eSewa / Khalti and the like), cleaned up, or ''. Mirrors rgWalletId() in PHP.
   * Not usable in a `upi://` link — it only gets shown and copied — so the shape is all we check.
   */
  function cleanWallet(raw) {
    var v = String(raw == null ? '' : raw).trim();
    return cleanId(v) || (/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$/.test(v) ? v : '');
  }

  // The sheet's styling lives in studio-ui.css, which only the owner dashboard loads. The staff
  // POS screens have their own stylesheet, so carry the rules here and add them once if the page
  // has not already got them — an unstyled full-screen overlay at the till is unusable.
  function ensureCss() {
    if (document.getElementById('rgUpiPayCss')) return;
    try {
      var probe = document.createElement('div');
      probe.className = 'rg-upi-ov';
      probe.style.cssText = '';
      document.body.appendChild(probe);
      var styled = getComputedStyle(probe).position === 'fixed';
      probe.remove();
      if (styled) return;
    } catch (e) { /* fall through and add them */ }
    var s = document.createElement('style');
    s.id = 'rgUpiPayCss';
    s.textContent =
      // 100000, the same as studio-ui.css: the POS pay dialog this opens from sits at 99999, and
      // anything lower leaves the QR stranded behind it where nobody can scan it.
      '.rg-upi-ov{position:fixed;inset:0;z-index:100000;display:grid;place-items:center;padding:16px;background:rgba(17,24,39,.55);backdrop-filter:blur(3px);box-sizing:border-box}' +
      '.rg-upi-card{width:min(390px,100%);max-height:calc(100vh - 32px);overflow:auto;padding:18px;border-radius:18px;background:#fff;color:#111827;font-family:inherit;box-shadow:0 30px 60px -20px rgba(0,0,0,.45)}' +
      '.rg-upi-h{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:12px}' +
      '.rg-upi-h b{font-size:1.02rem;font-weight:800}' +
      '.rg-upi-x{border:0;background:none;font-size:1.5rem;line-height:1;color:#6b7280;cursor:pointer;padding:0 4px}' +
      '.rg-upi-qr{display:grid;place-items:center;min-height:180px;padding:10px;border:1px solid #e5e7eb;border-radius:14px;background:#fff}' +
      '.rg-upi-qr svg,.rg-upi-qr img{width:100%;max-width:230px;height:auto;display:block}' +
      '.rg-upi-amt{margin:12px 0 0;text-align:center;font-size:1.45rem;font-weight:800;letter-spacing:-.02em}' +
      '.rg-upi-note{margin:10px 0 0;color:#6b7280;font-size:.82rem;line-height:1.5}' +
      '.rg-upi-small{font-size:.74rem}' +
      '.rg-upi-warn{margin:10px 0 0;padding:9px 11px;border-radius:10px;background:#fffbeb;border:1px solid #fcd34d;color:#92400e;font-size:.8rem;line-height:1.5}' +
      '.rg-upi-id{display:flex;align-items:center;gap:8px;margin-top:10px;padding:9px 11px;border:1px solid #e5e7eb;border-radius:10px}' +
      '.rg-upi-id span{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:700;font-size:.88rem}' +
      '.rg-upi-copy{flex-shrink:0;border:1px solid #e5e7eb;border-radius:8px;background:#f9fafb;padding:5px 10px;font:inherit;font-size:.78rem;font-weight:700;cursor:pointer}' +
      '.rg-upi-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}' +
      '.rg-upi-btn{flex:1 1 150px;display:inline-flex;align-items:center;justify-content:center;padding:11px 14px;border:0;border-radius:11px;background:#0f4c5c;color:#fff;font:inherit;font-weight:700;font-size:.86rem;text-align:center;text-decoration:none;cursor:pointer}' +
      '.rg-upi-ghost{background:#f3f4f6;color:#111827}';
    document.head.appendChild(s);
  }

  function qrSvg(text) {
    if (typeof window.qrcode !== 'function') return '';
    try {
      var q = window.qrcode(0, 'M');
      q.addData(text);
      q.make();
      return q.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
    } catch (e) {
      return '';
    }
  }

  /**
   * Shows the dialog. Returns a promise that resolves when it is closed — true if the cashier
   * pressed "Payment received", false if they just closed it, so the caller can decide whether to
   * mark the bill paid. It never decides that itself: nothing here knows whether money arrived.
   */
  function show(o) {
    o = o || {};
    var link = buildLink(o);
    var upi = cleanId(o.upi);
    var wallet = cleanWallet(o.upi);           // eSewa / Khalti and the like: shown, never linked
    var symbol = o.symbol || (o.currency === 'INR' || !o.currency ? '₹' : '');
    var amount = parseFloat(o.amount) || 0;
    var ref = cleanRef(o.ref);
    var img = String(o.qrImage || '').trim();  // the merchant QR the restaurant uploaded
    var label = String(o.label || '').trim() || (upi ? 'UPI' : 'wallet');
    var money = symbol + amount.toFixed(2);

    ensureCss();

    return new Promise(function (resolve) {
      var old = document.getElementById('rgUpiPayOverlay');
      if (old) old.remove();

      var ov = document.createElement('div');
      ov.id = 'rgUpiPayOverlay';
      ov.className = 'rg-upi-ov';

      if (!upi && img) {
        // No UPI-style id, but the restaurant has uploaded its own QR — the normal case outside
        // India, where eSewa / Khalti / FonePay issue the merchant a fixed QR. A fixed QR cannot
        // carry an amount, so the amount is put on screen in big type instead and the customer
        // types it. Saying so plainly beats a cashier wondering why nothing was filled in.
        ov.innerHTML =
          '<div class="rg-upi-card" role="dialog" aria-label="Scan to pay">' +
            '<div class="rg-upi-h">' +
              '<b>Scan to pay · ' + esc(label) + '</b>' +
              '<button type="button" class="rg-upi-x" aria-label="Close">&times;</button>' +
            '</div>' +
            '<div class="rg-upi-qr"><img src="' + esc(img) + '" alt="' + esc(label) + ' QR code"></div>' +
            (amount > 0 ? '<p class="rg-upi-amt">' + esc(money) + '</p>' : '') +
            (amount > 0 ? '<p class="rg-upi-warn">This QR is your fixed shop QR, so it cannot carry the amount — ask the customer to type <b>' + esc(money) + '</b> before paying.</p>' : '') +
            (wallet ? '<div class="rg-upi-id"><span>' + esc(wallet) + '</span><button type="button" class="rg-upi-copy" data-copy="' + esc(wallet) + '">Copy</button></div>' : '') +
            '<div class="rg-upi-actions">' +
              '<button type="button" class="rg-upi-btn rg-upi-ghost rg-upi-close">Close</button>' +
              '<button type="button" class="rg-upi-btn rg-upi-done">Payment received</button>' +
            '</div>' +
            '<p class="rg-upi-note rg-upi-small">The wallet does not tell us when a payment lands, so check your own app before pressing <b>Payment received</b>.</p>' +
          '</div>';
      } else if (!upi) {
        // Nothing to show at all: say what to do about it rather than showing an empty box.
        ov.innerHTML =
          '<div class="rg-upi-card" role="dialog" aria-label="Nothing to scan yet">' +
            '<div class="rg-upi-h"><b>Nothing to scan yet</b><button type="button" class="rg-upi-x" aria-label="Close">&times;</button></div>' +
            '<p class="rg-upi-note">In <b>Settings › Payment Methods</b>, add this method’s ID or upload its QR code, and the counter will show the customer a QR to scan with the bill amount beside it.</p>' +
            '<div class="rg-upi-actions"><button type="button" class="rg-upi-btn rg-upi-ghost rg-upi-close">Close</button></div>' +
          '</div>';
      } else {
        var svg = qrSvg(link);
        ov.innerHTML =
          '<div class="rg-upi-card" role="dialog" aria-label="Pay by UPI">' +
            '<div class="rg-upi-h">' +
              '<b>Pay by UPI' + (amount > 0 ? ' · ' + esc(money) : '') + '</b>' +
              '<button type="button" class="rg-upi-x" aria-label="Close">&times;</button>' +
            '</div>' +
            '<div class="rg-upi-qr">' + (svg || '<span class="rg-upi-note">QR code could not be drawn — use the UPI ID below.</span>') + '</div>' +
            '<p class="rg-upi-note">Ask the customer to scan this with GPay, PhonePe, Paytm or any UPI app. The amount is already in it.</p>' +
            '<div class="rg-upi-id">' +
              '<span>' + esc(upi) + '</span>' +
              '<button type="button" class="rg-upi-copy" data-copy="' + esc(upi) + '">Copy</button>' +
            '</div>' +
            (ref ? '<p class="rg-upi-note">Reference <b>' + esc(ref) + '</b> — it shows up in your bank statement.</p>' : '') +
            '<div class="rg-upi-actions">' +
              '<a class="rg-upi-btn rg-upi-ghost" href="' + esc(link) + '">Open a UPI app on this device</a>' +
              '<button type="button" class="rg-upi-btn rg-upi-done">Payment received</button>' +
            '</div>' +
            '<p class="rg-upi-note rg-upi-small">UPI does not tell us when a payment lands, so check your own UPI app or bank message before pressing <b>Payment received</b>.</p>' +
          '</div>';
      }

      document.body.appendChild(ov);

      var done = false;
      function finish(paid) {
        if (done) return;
        done = true;
        document.removeEventListener('keydown', onKey);
        ov.remove();
        resolve(!!paid);
      }
      function onKey(e) { if (e.key === 'Escape') finish(false); }
      document.addEventListener('keydown', onKey);

      ov.addEventListener('click', function (e) {
        if (e.target === ov || e.target.closest('.rg-upi-x, .rg-upi-close')) return finish(false);
        if (e.target.closest('.rg-upi-done')) return finish(true);
        var copy = e.target.closest('.rg-upi-copy');
        if (copy) {
          var val = copy.getAttribute('data-copy') || '';
          var say = function () { copy.textContent = 'Copied'; setTimeout(function () { copy.textContent = 'Copy'; }, 1500); };
          if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(val).then(say, function () {});
          } else {
            var t = document.createElement('textarea');
            t.value = val; t.style.position = 'fixed'; t.style.opacity = '0';
            document.body.appendChild(t); t.select();
            try { document.execCommand('copy'); say(); } catch (err) {}
            t.remove();
          }
        }
      });
    });
  }

  window.rgUpiPay = { show: show, link: buildLink, cleanId: cleanId, cleanWallet: cleanWallet, cleanRef: cleanRef, qrSvg: qrSvg };
})();
