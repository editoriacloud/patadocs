/* PATADOCS service worker: makes repeat visits fast (CSS/JS/fonts/icons from the cache) and shows a friendly page
   when the phone is offline. It NEVER caches pages, payments, downloads, the reader or AJAX — those always go to the server. */
var CACHE = 'pd-static-v1';
self.addEventListener('install', function (e) { self.skipWaiting(); });
self.addEventListener('activate', function (e) {
    e.waitUntil(caches.keys().then(function (keys) { return Promise.all(keys.filter(function (k) { return k !== CACHE; }).map(function (k) { return caches.delete(k); })); }).then(function () { return self.clients.claim(); }));
});
self.addEventListener('fetch', function (e) {
    var req = e.request;
    if (req.method !== 'GET') { return; }
    var url = new URL(req.url);
    if (url.origin !== self.location.origin) { return; }
    if (/\/assets\/(css|js|fonts|images)\//.test(url.pathname)) {          // versioned (?v=…) static files: cache first
        e.respondWith(caches.open(CACHE).then(function (c) {
            return c.match(req).then(function (hit) {
                return hit || fetch(req).then(function (res) { if (res.ok) { c.put(req, res.clone()); } return res; });
            });
        }));
        return;
    }
    if (req.mode === 'navigate') {                                          // pages: always the network; a notice when offline
        e.respondWith(fetch(req).catch(function () {
            return new Response('<!DOCTYPE html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline</title>'
                + '<body style="font-family:Tahoma,sans-serif;background:#c0c0c0;text-align:center;padding:50px 16px"><div style="max-width:480px;margin:auto;background:#d8d8d8;border:2px solid #808080;border-radius:4px">'
                + '<div style="background:#000080;color:#fff;padding:12px;font-weight:bold">YOU ARE OFFLINE</div><div style="padding:20px"><p>Check your data or Wi-Fi and try again.</p>'
                + '<p>Documents you already downloaded are in your phone’s <b>Files → Downloads</b>.</p><p><a href="">Try again</a></p></div></div></body></html>',
                { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
        }));
    }
});
