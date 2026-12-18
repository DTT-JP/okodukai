// Service Worker for お小遣い帳 PWA
const CACHE_NAME = 'kakeibo-v2';
// 同一オリジンの静的アセットのみ先読みする（外部CDNはSRIを固定できないためキャッシュしない）
const STATIC_ASSETS = [
  './manifest.json',
  './assets/icons/icon-192.png',
  './assets/icons/icon-512.png',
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
      // 同一オリジンの別アプリのキャッシュを消さないよう、自分の接頭辞だけ削除する
      Promise.all(keys.filter(k => k !== CACHE_NAME && k.startsWith('kakeibo-')).map(k => caches.delete(k)))
    )
  );
  self.clients.claim();
});

self.addEventListener('fetch', event => {
  // GET以外（POST/PUT等）はService Workerで扱わない（未処理rejection防止・認証付きリクエストをキャッシュしない）
  if (event.request.method !== 'GET') return;
  const url = new URL(event.request.url);
  // 画面遷移（HTML）は常にネットワークのみ（古い認証状態や個人データをキャッシュから返さない）
  if (event.request.mode === 'navigate') {
    event.respondWith(fetch(event.request));
    return;
  }
  // アプリHTML/PHPは常にネットワークのみ（キャッシュ・フォールバック禁止）
  // 古い認証状態や個人データをオフラインで返さないための措置
  if (url.pathname.endsWith('.php') || url.pathname.endsWith('/')) {
    event.respondWith(fetch(event.request));
    return;
  }
  // 他オリジン（CDN等）はキャッシュせず常にネットワーク（SRI無しの資産を固定化しない）
  if (url.origin !== self.location.origin) return;
  // 個人データを将来 GET 配信しても誤ってキャッシュしないよう、対象をこのアプリの静的アセットに限定する
  const scopePath = new URL(self.registration.scope).pathname;
  const cacheable = url.pathname.startsWith(scopePath + 'assets/') || url.pathname === scopePath + 'manifest.json';
  if (!cacheable) return;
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
