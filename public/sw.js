// GhanaFinePay service worker: lets the app install and shows an offline page.
// Rules: API calls and dynamic pages are NEVER cached (fines and payments must always be live).
const BASE = new URL('./', self.location).pathname;           // folder the app is served from, ends with "/"
const CACHE = 'gfp-php-v5';
const SHELL = [BASE + 'assets/styles.css', BASE + 'offline.html', BASE + 'assets/icons/icon-192.png', BASE + 'assets/icons/icon-512.png'];

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});
self.addEventListener('fetch', (e) => {
  const req = e.request;
  const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== self.location.origin) return;
  if (url.pathname.startsWith(BASE + 'api')) return;

  // Pages: network only; show the offline screen when there is no connection.
  if (req.mode === 'navigate') {
    e.respondWith(fetch(req).catch(() => caches.match(BASE + 'offline.html')));
    return;
  }
  // Static files (CSS, icons): cached copy first, refresh in the background.
  if (!/\.(css|png|svg|webp|js)$/.test(url.pathname)) return;
  e.respondWith(
    caches.match(req).then((cached) => {
      const net = fetch(req).then((res) => {
        if (res.ok) { const copy = res.clone(); caches.open(CACHE).then((c) => c.put(req, copy)); }
        return res;
      }).catch(() => cached);
      return cached || net;
    })
  );
});
