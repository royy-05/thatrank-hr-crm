// public/sw.js - ThatRank HR Service Worker
const CACHE_NAME = 'thatrank-hr-v3';
const STATIC_ASSETS = [
  './',
  'assets/css/style.css',
  'assets/js/app.js',
  'manifest.json'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => cache.addAll(STATIC_ASSETS))
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(
        keys.map((key) => {
          if (key !== CACHE_NAME) {
            return caches.delete(key);
          }
        })
      )
    )
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  // CRITICAL: NEVER cache /api requests or non-GET requests
  const url = new URL(event.request.url);
  if (event.request.method !== 'GET' || url.pathname.includes('/api/')) {
    return;
  }

  event.respondWith(
    caches.match(event.request).then((cachedResponse) => {
      if (cachedResponse) {
        // Fetch in background to update cache
        fetch(event.request).then((networkResponse) => {
          if (networkResponse && networkResponse.status === 200) {
            caches.open(CACHE_NAME).then((cache) => cache.put(event.request, networkResponse));
          }
        }).catch(() => {});
        return cachedResponse;
      }
      return fetch(event.request).then((networkResponse) => {
        if (!networkResponse || networkResponse.status !== 200 || networkResponse.type !== 'basic') {
          return networkResponse;
        }
        const responseToCache = networkResponse.clone();
        caches.open(CACHE_NAME).then((cache) => cache.put(event.request, responseToCache));
        return networkResponse;
      }).catch(() => {
        return caches.match('./');
      });
    })
  );
});


// ThatRank Tasks browser alerts (free Web Push).
// The server sends an empty push; we ask the app which alert to show.
self.addEventListener('push', (event) => {
  const base = self.registration.scope; // ends with '/'
  event.waitUntil(
    fetch(base + 'api/pm/push/latest', { credentials: 'include', headers: { 'Accept': 'application/json' } })
      .then((r) => r.json())
      .then((data) => {
        const item = data && data.item;
        const title = item ? item.title : 'ThatRank Tasks';
        return self.registration.showNotification(title, {
          body: item && item.body ? item.body : 'You have a new update. Open ThatRank to see it.',
          icon: 'assets/icons/icon-192.png',
          badge: 'assets/icons/icon-192.png',
          tag: item ? 'pm-' + item.id : 'pm-update',
          data: { url: base + '#' + (item ? item.hash : 'inbox') }
        });
      })
      .catch(() => self.registration.showNotification('ThatRank Tasks', {
        body: 'You have a new update. Open ThatRank to see it.',
        icon: 'assets/icons/icon-192.png',
        data: { url: base + '#inbox' }
      }))
  );
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const url = (event.notification.data && event.notification.data.url) || self.registration.scope;
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
      for (const c of list) {
        if (c.url.startsWith(self.registration.scope) && 'focus' in c) {
          c.navigate(url).catch(() => {});
          return c.focus();
        }
      }
      return self.clients.openWindow(url);
    })
  );
});
