// The worker supplies an offline screen for public navigation. The browser
// handles assets directly so it can respect their normal HTTP cache headers.
self.addEventListener('install', (event) => event.waitUntil(self.skipWaiting()));

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => Promise.all(
      keys.filter((key) => key.startsWith('dstack-static-')).map((key) => caches.delete(key))
    )).then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin || request.method !== 'GET' || request.mode !== 'navigate') return;
  if (url.pathname !== '/' && !/^\/(tool\/|category\/)/.test(url.pathname)) return;

  event.respondWith(fetch(request).catch(() => new Response(
            `<!DOCTYPE html>
            <html lang="en">
            <head>
              <meta charset="utf-8">
              <meta name="viewport" content="width=device-width,initial-scale=1">
              <title>Offline · DropshippingStack</title>
              <style>
                body { font-family: system-ui, -apple-system, sans-serif; background: #0D1310; color: #EBF5EE; display: flex; align-items: center; justify-content: center; height: 100vh; margin: 0; text-align: center; padding: 20px; }
                .box { max-width: 400px; padding: 32px; background: #141B17; border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; }
                h1 { font-size: 20px; margin-bottom: 8px; color: #326346; }
                p { font-size: 14px; opacity: 0.8; margin-bottom: 20px; }
                button { background: #326346; color: #fff; border: none; padding: 10px 20px; border-radius: 99px; cursor: pointer; font-weight: 600; }
              </style>
            </head>
            <body>
              <div class="box">
                <h1>You are currently offline</h1>
                <p>Check your internet connection and reload to view verified dropshipping tools.</p>
                <button onclick="window.location.reload()">Retry Connection</button>
              </div>
            </body>
            </html>`,
    { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } }
  )));
});
