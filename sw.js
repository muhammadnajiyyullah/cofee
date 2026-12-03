/* Service worker KOPI NUSA — hanya aset statis yang di-cache.
 * Halaman PHP, API, manifest dinamis, dan data transaksi selalu diambil
 * langsung dari server agar identitas cafe dan angka kasir tidak basi. */
const CACHE = 'kopinusa-static-v2';
const PRECACHE = [
  './assets/css/style.css',
  './assets/js/app.js',
  './assets/img/favicon.svg',
  './assets/img/icon-192.png',
  './assets/img/icon-512.png'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE)
      .then((cache) => cache.addAll(PRECACHE).catch(() => undefined))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;
  // Jangan pernah menyentuh halaman dinamis, API, atau berkas unggahan.
  if (!/\.(css|js|svg|png|jpe?g|webp|woff2?)$/i.test(url.pathname)) return;

  event.respondWith(
    fetch(request)
      .then((response) => {
        if (response && response.ok) {
          const copy = response.clone();
          caches.open(CACHE).then((cache) => cache.put(request, copy)).catch(() => undefined);
        }
        return response;
      })
      .catch(() => caches.match(request))
  );
});
