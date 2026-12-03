'use strict';
// Owner app: the screens open with no signal; data is never served from here. A push shows a notification even when the app is closed.
const VERSION = 'owner-v5';
const SHELL = ['/app/owner/', '/app/owner/brand.css', '/app/owner/ui.js', '/app/owner/mark.png', '/app/owner/app.js', '/app/owner/manifest.webmanifest', '/app/owner/icon-192.png'];
self.addEventListener('install', (e) => { e.waitUntil(caches.open(VERSION).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting())); });
self.addEventListener('activate', (e) => { e.waitUntil(caches.keys().then((ks) => Promise.all(ks.filter((k) => k !== VERSION).map((k) => caches.delete(k)))).then(() => self.clients.claim())); });
self.addEventListener('fetch', (e) => {
  const req = e.request; const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== location.origin || !url.pathname.startsWith('/app/owner/')) return;
  e.respondWith(caches.open(VERSION).then(async (cache) => {
    const hit = await cache.match(req, { ignoreSearch: true });
    const net = fetch(req).then((res) => { if (res.ok) cache.put(req, res.clone()); return res; }).catch(() => null);
    return hit || (await net) || (req.mode === 'navigate' ? cache.match('/app/owner/') : Response.error());
  }));
});
self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (err) { d = { title: 'MensaOS', body: e.data ? e.data.text() : '' }; }
  const t = d.data && d.data.type, id = d.data && d.data.id;
  e.waitUntil(self.registration.showNotification(d.title || 'MensaOS', {
    body: d.body || '', tag: d.id ? 'n' + d.id : undefined, icon: '/app/owner/icon-192.png', badge: '/app/owner/icon-192.png', renotify: true,
    data: { url: ['count', 'po', 'leave', 'exp'].includes(t) && id ? '/app/owner/#/item/' + t + '/' + id : '/app/owner/#/home' },
  }));
});
self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const url = (e.notification.data && e.notification.data.url) || '/app/owner/';
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
    for (const c of list) { if (c.url.includes('/app/owner/')) { c.navigate(url); return c.focus(); } }
    return self.clients.openWindow(url);
  }));
});
