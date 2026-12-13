// Proofhound service worker: versioned assets from cache, pages from the network
// with a cached or offline fallback, and the API never cached.
const CACHE = 'proofhound-v10';
const OFFLINE = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline | Proofhound</title><body style="margin:0;background:#0a100d;color:#edf1ef;font:16px/1.5 system-ui,sans-serif;padding:40px 20px"><h1 style="font-size:24px">You are offline</h1><p>Proofhound needs a connection for live CoinGecko and Solana data. Reports you opened before are still available.</p><p><a style="color:#ecd9ac" href="/">Try again</a></p></body></html>';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => {
  e.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin || url.pathname.startsWith('/api/') || url.pathname === '/mcp') return;
  if (url.pathname.startsWith('/assets/')) {
    e.respondWith(caches.match(req).then((hit) => hit || fetch(req).then((res) => {
      if (res.ok) { const copy = res.clone(); caches.open(CACHE).then((c) => c.put(req, copy)); }
      return res;
    })));
    return;
  }
  if (req.mode === 'navigate') {
    e.respondWith(fetch(req).then((res) => {
      if (res.ok && url.pathname.startsWith('/r/')) { const copy = res.clone(); caches.open(CACHE).then((c) => c.put(req, copy)); }
      return res;
    }).catch(() => caches.match(req).then((hit) => hit || new Response(OFFLINE, { headers: { 'Content-Type': 'text/html; charset=utf-8' } }))));
  }
});
