/* Ticket check-in app. Scanning needs the network (a ticket must be checked against the sales), so this only makes the app installable and shows a clear message when the signal drops. */
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });
self.addEventListener('fetch', function (e) {
  if (e.request.mode !== 'navigate') { return; }
  e.respondWith(fetch(e.request).catch(function () {
    return new Response('<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:sans-serif;text-align:center;padding:40px"><h2>No connection</h2><p>Check-in needs the internet so each ticket can be checked. Move closer to the Wi-Fi or switch on mobile data, then reload.</p><button onclick="location.reload()" style="font-size:18px;padding:10px 22px">Try again</button></body>', { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
  }));
});
