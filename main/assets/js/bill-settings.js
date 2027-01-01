/*
 * Settings > Bill: what the printed receipt shows besides the amounts.
 * Rules and columns in config/bill_display.php; saved one field at a time through
 * api/app_settings.php, the same way Settings > Ordering saves the KOT flow.
 *
 * The page already emitted window.rgBill, so nothing is fetched to draw this - and every save
 * writes straight back into window.rgBill, so the very next bill printed from this screen comes
 * out the new way without a reload.
 */
(function () {
  'use strict';

  function say(msg, type) {
    if (typeof showMessage !== 'undefined') return showMessage(msg, type);
    if (window.showNotification) return window.showNotification(msg, type);
    if (window.SX && window.SX.notify) return window.SX.notify(msg, type);
  }

  function save(field, value) {
    // app_settings.php reads $_POST, so form-encoded and not JSON
    return fetch('../api/app_settings.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: field + '=' + encodeURIComponent(value)
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d || !d.success) throw new Error((d && d.message) || 'Could not save');
      return true;
    });
  }

  // A toggle that writes one boolean. On failure it goes back to where it was, so the screen
  // never claims a setting that the server did not take.
  function wireToggle(id, field, key, onDone) {
    var el = document.getElementById(id);
    if (!el) return;
    el.checked = !!(window.rgBill || {})[key];
    if (onDone) onDone(el.checked);
    el.addEventListener('change', function () {
      var want = el.checked;
      el.disabled = true;
      save(field, want ? '1' : '0')
        .then(function () {
          window.rgBill = window.rgBill || {};
          window.rgBill[key] = want;
          if (onDone) onDone(want);
          say('Saved. Your next bill prints the new way.', 'success');
        })
        .catch(function (e) { el.checked = !want; say(e.message || 'Could not save', 'error'); })
        .then(function () { el.disabled = false; });
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    if (!document.querySelector('[data-st-pane="bill"]')) return;
    var b = window.rgBill || {};

    var emailHint = document.getElementById('billEmailHint');
    wireToggle('billShowEmail', 'bill_show_email', 'show_email', function (on) {
      if (!emailHint) return;
      if (!b.email) {
        emailHint.textContent = 'No email is set on your account yet - add one in Settings > Restaurant profile, or the bill has nothing to print.';
      } else {
        emailHint.textContent = on ? 'The bill will print: Email: ' + b.email : 'Your email stays off the bill.';
      }
    });

    var siteHint = document.getElementById('billWebsiteHint');
    wireToggle('billShowWebsite', 'bill_show_website', 'show_website', function (on) {
      if (!siteHint) return;
      siteHint.textContent = !b.website
        ? 'Your online menu address could not be worked out yet.'
        : (on ? 'The bill will print: Website Menu: ' + b.website : 'Your menu link stays off the bill.');
    });

    // The hint spells out what the bill will actually open with, because "show your name" off
    // is only obeyed when the address carries it - see rgBillNameHtml in script.js.
    var nameHint = document.getElementById('billNameHint');
    var addr = (b.address || '').trim();
    wireToggle('billShowName', 'bill_show_name', 'show_name', function (on) {
      if (!nameHint) return;
      if (on) {
        nameHint.textContent = 'The bill opens with your name, then your address.';
      } else if (!addr) {
        nameHint.textContent = 'Your address is blank, so the name still prints - otherwise the bill would not say who issued it.';
      } else {
        nameHint.textContent = 'The bill opens with your address instead: ' + addr;
      }
    });

    wireToggle('billShowLogo', 'bill_show_logo', 'show_logo');

    // The message is typed, so it saves on its own button rather than on every keystroke.
    var note = document.getElementById('billFooterNote');
    var noteBtn = document.getElementById('billFooterSave');
    if (note && noteBtn) {
      note.value = b.footer_note || '';
      noteBtn.addEventListener('click', function () {
        var want = note.value.trim();
        noteBtn.disabled = true;
        save('bill_footer_note', want)
          .then(function () {
            window.rgBill = window.rgBill || {};
            window.rgBill.footer_note = want;
            say(want ? 'Saved. Bills will end with: ' + want : 'Saved. Bills go back to "Thank You! Visit Again!".', 'success');
          })
          .catch(function (e) { say(e.message || 'Could not save', 'error'); })
          .then(function () { noteBtn.disabled = false; });
      });
    }
  });
})();
