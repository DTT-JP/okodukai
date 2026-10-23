// Service Worker for お小遣い帳 PWA
const CACHE_NAME = 'kakeibo-v1';
const STATIC_ASSETS = [
  'https://fonts.googleapis.com/css2?family=Noto+Sans+JP:wght@300;400;500;700&family=DM+Mono:wght@400;500&display=swap',
  'https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js',
];

self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_NAME).then(cache => cache.addAll(STATIC_ASSETS).catch(() => {}))
  );
  self.skipWaiting();
});

self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(keys =>
      Promise.all(keys.filter(k => k !== CACHE_NAME).map(k => caches.delete(k)))
    )
  );
  self.clients.claim();
});

self.addEventListener('fetch', event => {
  // GET以外（POST/PUT等）はService Workerで扱わない（未処理rejection防止・認証付きリクエストをキャッシュしない）
  if (event.request.method !== 'GET') return;
  const url = new URL(event.request.url);
  // アプリHTML/PHPは常にネットワークのみ（キャッシュ・フォールバック禁止）
  // 古い認証状態や個人データをオフラインで返さないための措置
  if (url.pathname.endsWith('.php') || url.pathname.endsWith('/')) {
    event.respondWith(fetch(event.request));
    return;
  }
  // 他オリジン（CDN等）はキャッシュせず常にネットワーク（SRI無しの資産を固定化しない）
  if (url.origin !== self.location.origin) return;
  // 同一オリジンの静的アセットはキャッシュ優先
  event.respondWith(
    caches.match(event.request).then(cached => {
      if (cached) return cached;
      return fetch(event.request).then(response => {
        if (response.ok) {
          const clone = response.clone();
          caches.open(CACHE_NAME).then(cache => cache.put(event.request, clone));
        }
        return response;
      });
    })
  );
});
