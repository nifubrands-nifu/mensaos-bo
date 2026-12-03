'use strict';
// Staff app: the screens open with no signal; data is never served from here (the app keeps its own copy of the last home screen).
const VERSION = 'staff-v4';
const SHELL = ['/app/staff/', '/app/staff/brand.css', '/app/staff/ui.js', '/app/staff/app.js', '/app/staff/manifest.webmanifest', '/app/staff/icon-192.png', '/app/staff/mark.png'];
self.addEventListener('install', (e) => { e.waitUntil(caches.open(VERSION).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting())); });
self.addEventListener('activate', (e) => { e.waitUntil(caches.keys().then((ks) => Promise.all(ks.filter((k) => k !== VERSION).map((k) => caches.delete(k)))).then(() => self.clients.claim())); });
self.addEventListener('fetch', (e) => {
  const req = e.request; const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== location.origin || !url.pathname.startsWith('/app/staff/')) return;
  e.respondWith(caches.open(VERSION).then(async (cache) => {
    const hit = await cache.match(req, { ignoreSearch: true });
    const net = fetch(req).then((res) => { if (res.ok) cache.put(req, res.clone()); return res; }).catch(() => null);
    return hit || (await net) || (req.mode === 'navigate' ? cache.match('/app/staff/') : Response.error());
  }));
});
