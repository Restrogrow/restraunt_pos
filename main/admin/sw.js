// Service Worker for RestroGrow Admin PWA
// Handles push notifications and caching

self.addEventListener('install', function(event) {
  event.waitUntil(Promise.resolve().then(function() {
    self.skipWaiting();
  }));
});

self.addEventListener('activate', function(event) {
  // Deliberately does NOT clear caches.
  //
  // This used to delete every cache it could find. caches.delete() works on the whole origin, not
  // on this worker's scope, so opening the login page wiped 'rg-shell' — the copy of the dashboard
  // that website/sw.js keeps so the POS opens with no internet. Anyone logging in, or a second
  // member of staff signing in on the same tablet, silently took offline billing away from the
  // till. That is exactly the moment it is needed and nobody would know until it was.
  //
  // This worker exists for push notifications and TWA install. It owns no cache of its own.
  event.waitUntil(self.clients.claim());
});

// No fetch handler on purpose. The one here answered every request with
// fetch().catch(() => 'Offline. Please check your connection.'), which cached nothing, helped
// nothing, and replaced real network errors with a page saying the opposite of what had happened.
// Without one, pages under this scope go to the network normally, and the dashboard stays with
// website/sw.js, which does have a proper offline strategy.

// ===== PUSH NOTIFICATIONS =====
self.addEventListener('push', function(event) {
  var data = {};
  try {
    if (event.data) {
      data = event.data.json();
    }
  } catch(e) {
    data = { title: 'RestroGrow Admin', body: event.data ? event.data.text() : 'New update' };
  }

  var title = data.title || 'RestroGrow Admin';
  var options = {
    body: data.body || 'You have a new notification',
    icon: data.icon || '../assets/images/logo-transparent.png',
    badge: '../assets/images/logo-transparent.png',
    vibrate: [200, 100, 200],
    tag: data.tag || 'default',
    renotify: true,
    requireInteraction: true,
    data: {
      url: data.url || '../views/dashboard.php',
      orderId: data.orderId || null,
      type: data.type || 'general'
    },
    actions: data.actions || []
  };

  event.waitUntil(
    self.registration.showNotification(title, options)
  );
});

self.addEventListener('notificationclick', function(event) {
  event.notification.close();
  if (event.action === 'dismiss') return;
  var d = event.notification.data || {};
  // The link is relative to this file (e.g. ../views/dashboard.php), so compare full paths:
  // matching the relative text against an open tab's address never found it before.
  var target = new URL(d.url || '../views/dashboard.php', self.location.href);
  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function(clientList) {
      for (var i = 0; i < clientList.length; i++) {
        var client = clientList[i];
        if (new URL(client.url).pathname === target.pathname && 'focus' in client) {
          if (d.orderId) client.postMessage({ type: 'rg-open-order', orderId: d.orderId });
          var page = target.searchParams.get('page');   // e.g. a low-stock alert opens Inventory
          if (page) client.postMessage({ type: 'rg-open-page', page: page });
          return client.focus();
        }
      }
      if (clients.openWindow) {
        return clients.openWindow(target.href + (d.orderId ? (target.search ? '&' : '?') + 'open_order=' + encodeURIComponent(d.orderId) : ''));
      }
    })
  );
});

self.addEventListener('notificationclose', function(event) {
  // Optional: track when user dismisses notification
});
