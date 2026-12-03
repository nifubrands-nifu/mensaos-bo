'use strict';
// Stock count app: the screens open with no signal (stock rooms are often dead zones); data is never served from here.
const VERSION = 'stock-v3';
const SHELL = ['/app/stock/', '/app/stock/brand.css', '/app/stock/ui.js', '/app/stock/mark.png', '/app/stock/app.js', '/app/stock/manifest.webmanifest', '/app/stock/icon-192.png'];
self.addEventListener('install', (e) => { e.waitUntil(caches.open(VERSION).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting())); });
self.addEventListener('activate', (e) => { e.waitUntil(caches.keys().then((ks) => Promise.all(ks.filter((k) => k !== VERSION).map((k) => caches.delete(k)))).then(() => self.clients.claim())); });
self.addEventListener('fetch', (e) => {
  const req = e.request; const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== location.origin || !url.pathname.startsWith('/app/stock/')) return;
  e.respondWith(caches.open(VERSION).then(async (cache) => {
    const hit = await cache.match(req, { ignoreSearch: true });
    const net = fetch(req).then((res) => { if (res.ok) cache.put(req, res.clone()); return res; }).catch(() => null);
    return hit || (await net) || (req.mode === 'navigate' ? cache.match('/app/stock/') : Response.error());
  }));
});
