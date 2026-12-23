// Service worker : cache hors-ligne du set ouvert et de ses partitions.
// Stratégie : réseau d'abord, cache en secours. Chaque page de set et chaque
// fiche en mode Jouer visitée est mise en cache ; en salle sans réseau, le
// concert continue sur la copie locale. Les POST ne sont jamais mis en cache.
var CACHE = 'partitions-v56';
var CORE = ['/assets/style.css', '/assets/play.js', '/assets/set-song-picker.js', '/manifest.webmanifest'];

self.addEventListener('install', function (e) {
  e.waitUntil(caches.open(CACHE).then(function (c) { return c.addAll(CORE); }));
  self.skipWaiting();
});
self.addEventListener('activate', function (e) {
  e.waitUntil(caches.keys().then(function (keys) {
    return Promise.all(keys.filter(function (k) { return k !== CACHE; })
      .map(function (k) { return caches.delete(k); }));
  }));
  self.clients.claim();
});
self.addEventListener('fetch', function (e) {
  if (e.request.method !== 'GET') return;
  var url = new URL(e.request.url);
  if (url.origin !== location.origin) return;
  e.respondWith(
    fetch(e.request).then(function (res) {
      if (res.ok && (url.pathname.indexOf('/sets/') === 0
          || url.pathname.indexOf('/songs/') === 0
          || CORE.indexOf(url.pathname) !== -1)) {
        var copy = res.clone();
        caches.open(CACHE).then(function (c) { c.put(e.request, copy); });
      }
      return res;
    }).catch(function () {
      return caches.match(e.request).then(function (hit) {
        return hit || new Response('Hors-ligne : cette page n’a pas été mise en cache.',
          { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' } });
      });
    })
  );
});
