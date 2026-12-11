/**
 * The floating AI manager button. Markup and look: views/dashboard.php (.rg-aim).
 *
 * Drag it anywhere — it snaps to the nearer side and stays there on this device. The × on it puts it
 * away, and Settings › Navigation style switches it back on.
 *
 * Where it sits when nobody has moved it: the bottom-right corner, unless something already owns that
 * corner — POS's Pay / Hold / KOT, the Add item button, the bottom dock, the round menu, a save bar —
 * in which case it takes the bottom-left corner, clear of the sidebar, and rises above anything that
 * runs the whole way across the bottom. That is why it no longer lands on the KOT button.
 *
 * Kept on this device only (localStorage), like the navigation style: rgAiFabOff, rgAiFabPos.
 */
(function () {
  'use strict';

  var K_OFF = 'rgAiFabOff', K_POS = 'rgAiFabPos';
  var fab = document.getElementById('rgAiManagerFab');
  if (!fab) return;

  var hideBtn = document.getElementById('rgAiManagerHide');
  var aiPage = document.getElementById('ownerManagerPage');

  // already owns a corner, or a strip along the bottom
  var BLOCK = [
    '.mobile-pos-bottom-actions',          // POS on a phone: Pay / Hold / KOT across the bottom
    '.mobile-pos-bill-summary',            //   and the bill total card just above them
    '.mobile-add-item-btn',                // POS on a phone: Add item, the very same corner
    '#posPage.active .pos-cart-actions',   // POS on a computer: the three buttons under the bill
    '.rgnav-dock', '.rgnav-fab',           // bottom dock / round menu (Settings › Navigation style)
    '.st-savebar',                         // Settings: the Save changes bar
    '.rg-alert-chip'
  ];
  var HIDE_FOR = ['.sort-bar'];            // the menu's reorder bar is fixed across the same corner
  var BARS = ['.mobile-pos-bottom-actions', '.rgnav-dock'];   // full-width: never park under these

  function read(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function store(k, v) { try { v === null ? localStorage.removeItem(k) : localStorage.setItem(k, v); } catch (e) {} }

  function vis(el) {
    if (!el) return null;
    var r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) return null;
    var cs = getComputedStyle(el);
    if (cs.display === 'none' || cs.visibility === 'hidden' || parseFloat(cs.opacity) === 0) return null;
    return r;
  }
  // a graze at the very corner (an alert chip reaching past the middle, say) is not worth moving for
  function hits(a, b) {
    return Math.min(a.right, b.right) - Math.max(a.left, b.left) > 24 &&
           Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 12;
  }

  // ── where it sits ──

  function moved() {
    try { var p = JSON.parse(read(K_POS) || 'null'); return p && (p.side === 'left' || p.side === 'right') ? p : null; } catch (e) { return null; }
  }

  // left edge of the free space: past the sidebar when one is actually on screen
  function gutter() {
    var r = vis(document.querySelector('.sidebar'));
    return (r && r.left >= 0 && r.right < window.innerWidth / 2) ? Math.round(r.right) + 16 : 16;
  }

  // how far anything across the bottom reaches up
  function barTop() {
    var up = 0;
    BARS.forEach(function (sel) {
      document.querySelectorAll(sel).forEach(function (el) {
        var r = vis(el);
        if (r && r.width > window.innerWidth / 2) up = Math.max(up, Math.round(window.innerHeight - r.top) + 8);
      });
    });
    return up;
  }

  // how far it must rise from where it is now to clear what is already there
  function lift() {
    var me = fab.getBoundingClientRect(), up = 0;
    BLOCK.forEach(function (sel) {
      document.querySelectorAll(sel).forEach(function (el) {
        if (el === fab || fab.contains(el)) return;
        var r = vis(el);
        if (r && hits(me, r)) up = Math.max(up, Math.round(me.bottom - r.top) + 12);
      });
    });
    return up;
  }

  // rising clear of one thing can land it on the next (POS's bill total sits right on top of its
  // Pay / Hold / KOT bar), so keep going until nothing is in the way
  function liftClear() {
    var up = 0, step;
    for (var i = 0; i < 4; i++) {
      step = lift();
      if (!step) break;
      up += step;
      fab.style.setProperty('--rg-aim-lift', up + 'px');
    }
    return up;
  }

  /**
   * What the page has put on screen that the button must not sit on. The BLOCK list above only knows
   * the furniture that is always in a corner; a card's Edit, a table row's Delete or a staff card's
   * buttons land wherever the page puts them.
   *
   * Each control is widened to the card or row it belongs to. Avoiding the buttons alone was not
   * enough: a card's buttons are at its foot, so the one band on a card with no button in it is the
   * band holding its name — and that is exactly where this button kept parking. Measured across the
   * dashboard it was sitting on a customer's name, a table's number, a category's dish count and the
   * sales chart, on eight screens out of twelve. Where there is no card it falls back to the
   * control's own box, as before.
   *
   * Widening also makes the list shorter, not longer: a card with six buttons now contributes one
   * box. That matters, because asking a busy page for every button's box six times over was the most
   * expensive thing this script did. Measured once per placement and handed to each attempt — the
   * button is fixed, so moving it does not move them. getClientRects() answers "is it on screen"
   * without the style lookup vis() needs.
   */
  var CARD = '.menu-card, .menu-item-card, .ms-card, .card, [class*="-card"], tr, li, .rg-card';

  // small enough to be one card rather than the whole screen
  function fits(el) { return el.getBoundingClientRect().height < window.innerHeight * 0.8; }

  function controlBoxes() {
    var page = document.querySelector('.main-content > .page.active');
    if (!page) return [];
    var list = page.querySelectorAll('button, a[href], select, input, textarea, [onclick], [role="button"]');
    var out = [], seen = [];
    for (var i = 0; i < list.length; i++) {
      var el = list[i];
      if (!el.getClientRects().length) continue;
      var card = el.closest ? el.closest(CARD) : null;
      // Climb to the outermost card. A card's buttons usually sit in an inner wrapper of their own
      // — on the category page it is .menu-actions-card inside .menu-card — and stopping at that
      // wrapper left the band above it, the one holding the card's name, looking free. That is the
      // exact band the button kept parking in.
      if (card) {
        var up = card.parentElement ? card.parentElement.closest(CARD) : null;
        while (up && up !== page && page.contains(up) && fits(up)) {
          card = up;
          up = up.parentElement ? up.parentElement.closest(CARD) : null;
        }
      }
      // a card that fills the page is the page, not a card: avoiding it would leave nowhere to go
      if (card && card !== page && page.contains(card) && fits(card)) {
        if (seen.indexOf(card) !== -1) continue;
        seen.push(card);
        el = card;
      }
      var r = el.getBoundingClientRect();
      if (r.width > 1 && r.height > 1) out.push(r);
    }
    return out;
  }

  function onAControl(boxes) {
    var me = fab.getBoundingClientRect();
    for (var i = 0; i < boxes.length; i++) if (hits(me, boxes[i])) return true;
    return false;
  }

  function place() {
    var p = moved();
    fab.classList.toggle('rg-aim-free', !!p);
    if (p) {
      var w = fab.offsetWidth, h = fab.offsetHeight;
      // left means the left of the room it has: dropping it on the sidebar would bury the nav links
      fab.style.left = (p.side === 'left' ? gutter() : Math.max(16, window.innerWidth - w - 16)) + 'px';
      fab.style.top = Math.min(Math.max(8, p.top), Math.max(8, window.innerHeight - h - 8 - barTop())) + 'px';
      return;
    }
    fab.style.left = fab.style.top = '';
    fab.style.setProperty('--rg-aim-gut', gutter() + 'px');
    fab.classList.remove('rg-aim-left', 'rg-aim-tight');
    fab.style.setProperty('--rg-aim-lift', '0px');

    var boxes = controlBoxes();
    if (!lift() && !onAControl(boxes)) return;  // the usual corner is free
    fab.classList.add('rg-aim-left');           // busy: try the other one
    var up = liftClear();
    if (!onAControl(boxes)) return;

    // Both corners have something under them. On a wide screen, step up a little — on a page of
    // cards there is usually a gap between two rows — but only so far: past that it stops looking
    // like a corner button.
    //
    // On a phone there is no such gap. Every row runs the full width, so the walk never finds a
    // clear spot and just carries the button up the middle of the screen — on a 760px-tall phone
    // it ended up 338px off the bottom, sitting over a customer's Delete, which is both in the way
    // and plainly odd-looking. A floating button belongs in its corner; one that overlaps a list it
    // scrolls past is ordinary and expected, one parked halfway up is not. So on a narrow screen,
    // skip the search and go straight to the compact icon in the corner below.
    var roomToHunt = window.innerWidth >= 700;
    for (var i = 0; roomToHunt && i < 3; i++) {
      up += 58;
      fab.style.setProperty('--rg-aim-lift', up + 'px');
      if (!lift() && !onAControl(boxes)) return;
    }
    if (!roomToHunt) fab.style.setProperty('--rg-aim-lift', '0px');

    // Nowhere on this page is clear. Back to the corner it belongs in, as the round icon alone: a
    // third of the width has a third of the chance of sitting on something, and the words are the
    // part that was doing the covering.
    fab.classList.remove('rg-aim-left');
    fab.classList.add('rg-aim-tight');
    fab.style.setProperty('--rg-aim-lift', '0px');
    liftClear();
    if (!onAControl(boxes)) return;
    fab.classList.add('rg-aim-left');
    liftClear();
  }

  // ── on and off ──

  function isOn() { return read(K_OFF) !== '1'; }

  function setOn(on) {
    store(K_OFF, on ? null : '1');
    document.documentElement.classList.toggle('rg-aim-off', !on);
    syncSettings();
    if (on) place();
  }

  // ── dragging ──

  var grab = null, dragged = false;

  fab.addEventListener('pointerdown', function (e) {
    if (e.pointerType === 'mouse' && e.button !== 0) return;
    if (hideBtn && hideBtn.contains(e.target)) return;
    var r = fab.getBoundingClientRect();
    grab = { id: e.pointerId, x: e.clientX, y: e.clientY, dx: e.clientX - r.left, dy: e.clientY - r.top, w: r.width, h: r.height };
    dragged = false;
    // the pointer has to be captured right away, or the moves stop arriving the moment it leaves the
    // button. That sends the click here too, which is why the click is handled on this same element.
    try { fab.setPointerCapture(e.pointerId); } catch (err) {}
  });

  fab.addEventListener('pointermove', function (e) {
    if (!grab) return;
    if (!dragged && Math.abs(e.clientX - grab.x) < 6 && Math.abs(e.clientY - grab.y) < 6) return;
    if (!dragged) { dragged = true; fab.classList.add('rg-aim-free', 'rg-aim-drag'); }
    e.preventDefault();
    fab.style.left = Math.min(Math.max(8, e.clientX - grab.dx), window.innerWidth - grab.w - 8) + 'px';
    fab.style.top = Math.min(Math.max(8, e.clientY - grab.dy), window.innerHeight - grab.h - 8 - barTop()) + 'px';
  });

  function drop(e) {
    if (!grab) return;
    grab = null;
    fab.classList.remove('rg-aim-drag');
    try { fab.releasePointerCapture(e.pointerId); } catch (err) {}
    if (!dragged) return;                                     // a plain tap: the click below opens it
    var r = fab.getBoundingClientRect();
    store(K_POS, JSON.stringify({ side: r.left + r.width / 2 < window.innerWidth / 2 ? 'left' : 'right', top: Math.round(r.top) }));
    place();
    syncSettings();
    setTimeout(function () { dragged = false; }, 0);          // after the click this pointerup fires
  }
  fab.addEventListener('pointerup', drop);
  fab.addEventListener('pointercancel', drop);

  // ── opening, hiding ──

  // on the wrapper, so a click still lands even if the pointer was captured mid-drag
  fab.addEventListener('click', function (e) {
    if (dragged) { e.preventDefault(); return; }
    if (hideBtn && hideBtn.contains(e.target)) return;
    if (window.showPage) { window.showPage('ownerManagerPage'); return; }
    // script.js is deferred; before it lands, the sidebar's own link still works
    var link = document.querySelector('.sidebar [data-page="ownerManagerPage"]');
    if (link) link.click();
  });

  if (hideBtn) hideBtn.addEventListener('click', function (e) {
    e.stopPropagation();
    setOn(false);
    if (window.RGNotify) try { RGNotify.info('Button hidden. Settings › Navigation style brings it back.'); } catch (err) {}
  });

  // ── Settings › Navigation style ──

  function syncSettings() {
    var t = document.getElementById('rgAiFabToggle');
    if (t) t.checked = isOn();
    var r = document.getElementById('rgAiFabReset');
    if (r) r.disabled = !moved();
  }

  document.addEventListener('change', function (e) {
    if (!e.target || e.target.id !== 'rgAiFabToggle') return;
    var on = e.target.checked;
    setOn(on);
    if (window.RGNotify) try { RGNotify[on ? 'success' : 'info'](on ? 'The AI manager button is back' : 'The AI manager button is off on this device'); } catch (err) {}
  });

  document.addEventListener('click', function (e) {
    if (!e.target.closest || !e.target.closest('#rgAiFabReset')) return;
    store(K_POS, null);
    place();
    syncSettings();
    if (window.RGNotify) try { RGNotify.success('Back in its own corner'); } catch (err) {}
  });

  // ── keeping up with the page ──

  var watch = new MutationObserver(function () { dirty = true; clearTimeout(timer); timer = setTimeout(sync, 300); });
  var timer = 0, dirty = true, quiet = 0;

  function observe() {
    // the dock, the round menu and the alert chip are built later, so this is called on every sync;
    // observing a node twice with the same options only replaces its registration
    var nodes = [].slice.call(document.querySelectorAll('.main-content > .page'))
      .concat([].slice.call(document.querySelectorAll(HIDE_FOR.concat(BLOCK).join(','))))
      .concat([document.documentElement, document.querySelector('.sidebar')]);
    nodes.forEach(function (el) { if (el) watch.observe(el, { attributes: true, attributeFilter: ['class', 'style', 'hidden'] }); });
    watch.observe(document.body, { childList: true });   // chips and bars appended straight to the body

    // The one that matters most: a page's cards arrive from a fetch a moment after the page opens,
    // and watching only its attributes meant nothing marked the button dirty when they did. It kept
    // the spot it had worked out against an empty page — which is always clear — and sat there on
    // whatever landed under it until the twelve-second sweep came round. That is why it was found
    // on a customer's name, a table's number and a category's dish count. Debounced by the 300ms
    // above, and the handler only sets a flag, so a page filling in costs one placement, not one
    // per row.
    var active = document.querySelector('.main-content > .page.active');
    if (active) watch.observe(active, { childList: true, subtree: true });
  }

  // A page draws its header first and loads its cards a moment later, so where the corner is free
  // changes twice while it settles. Without these the button sat in the old page's spot for a
  // second, then hopped — visible, and on a card page it hopped onto a button.
  var lastPage = '';
  function onPageChange() {
    var now = document.querySelector('.main-content > .page.active');
    var id = now ? now.id : '';
    if (id === lastPage) return;
    lastPage = id;
    setTimeout(sync, 250);
    setTimeout(sync, 700);
  }

  function sync() {
    dirty = false;
    if (!isOn()) return;        // switched off: measure nothing, there is nothing to place
    observe();
    onPageChange();
    var busy = !!(aiPage && aiPage.classList.contains('active'));
    if (!busy) busy = HIDE_FOR.some(function (sel) {
      return [].some.call(document.querySelectorAll(sel), function (el) { return !!vis(el); });
    });
    fab.classList.toggle('rg-aim-hide', busy);
    if (!busy) place();
  }

  window.addEventListener('resize', function () { dirty = true; clearTimeout(timer); timer = setTimeout(sync, 120); });

  // A backstop, for the few things the observers above cannot see — but a cheap one. Re-measuring
  // every button on the page once a second forever is exactly the kind of work that makes a
  // dashboard feel heavy on a cheap tablet, so this only does anything when something has actually
  // changed since the last look, with one unconditional sweep every twelve seconds in case it has
  // not. Nothing at all while the tab is in the background or while the button is being dragged.
  setInterval(function () {
    if (grab || document.hidden) return;
    if (!dirty && ++quiet < 10) return;
    quiet = 0;
    sync();
  }, 1200);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { dirty = true; sync(); } });

  function start() {
    document.documentElement.classList.toggle('rg-aim-off', !isOn());
    syncSettings();
    sync();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();

  window.rgAiFab = {
    show: function () { setOn(true); },
    hide: function () { setOn(false); },
    reset: function () { store(K_POS, null); place(); syncSettings(); },
    isOn: isOn
  };
})();
