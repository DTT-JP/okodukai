/**
 * バックエンド API クライアント
 * すべてのバックエンド通信をこのモジュール経由で行う（完全FE/BE分離）。
 */
(function (global) {
  const BASE = (global.OKODUKAI_CONFIG && global.OKODUKAI_CONFIG.API_BASE_URL)
    ? global.OKODUKAI_CONFIG.API_BASE_URL
    : 'https://api.dttjp.com/okodukai/v1/api.php';

  let csrfToken = '';

  function buildUrl(action, params) {
    const u = new URL(BASE, global.location.href);
    if (action) u.searchParams.set('action', action);
    if (params) {
      Object.entries(params).forEach(([k, v]) => {
        if (v !== undefined && v !== null && v !== '') u.searchParams.set(k, String(v));
      });
    }
    return u.toString();
  }

  function extractFilename(cdHeader, fallback) {
    if (!cdHeader) return fallback;
    const mUtf8 = cdHeader.match(/filename\*=UTF-8''([^;]+)/i);
    if (mUtf8) {
      try { return decodeURIComponent(mUtf8[1]); } catch (e) {}
    }
    const m = cdHeader.match(/filename="([^"]+)"/i) || cdHeader.match(/filename=([^;\s]+)/i);
    return m ? m[1] : fallback;
  }

  async function triggerBlobDownload(res, fallbackName) {
    const blob = await res.blob();
    const fname = extractFilename(res.headers.get('Content-Disposition'), fallbackName);
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = fname;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    return fname;
  }

  const Api = {
    getCsrf() { return csrfToken; },
    setCsrf(t) { if (typeof t === 'string' && t !== '') csrfToken = t; },

    async get(action, params) {
      const res = await fetch(buildUrl(action, params), {
        method: 'GET',
        credentials: 'include',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
      });
      const data = await res.json().catch(() => ({ ok: false, error: '通信エラーが発生しました。' }));
      if (data && data.csrf_token) csrfToken = data.csrf_token;
      return { status: res.status, data };
    },

    async post(action, payload) {
      let body;
      if (payload instanceof FormData) {
        body = payload;
        if (!body.has('csrf_token')) body.append('csrf_token', csrfToken);
      } else {
        body = new URLSearchParams();
        body.set('csrf_token', csrfToken);
        if (payload) {
          Object.entries(payload).forEach(([k, v]) => {
            if (v !== undefined && v !== null) body.set(k, String(v));
          });
        }
      }
      const res = await fetch(buildUrl(action), {
        method: 'POST',
        credentials: 'include',
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-Token': csrfToken,
        },
        body,
      });
      const ct = (res.headers.get('Content-Type') || '').toLowerCase();
      if (ct.includes('text/csv') || ct.includes('application/zip') || ct.includes('text/plain')) {
        if (!res.ok) {
          return { status: res.status, downloaded: false, data: { ok: false, error: 'ダウンロードに失敗しました。' } };
        }
        const fname = await triggerBlobDownload(res, 'download');
        return { status: res.status, downloaded: true, filename: fname, data: { ok: true, downloaded: true, filename: fname } };
      }
      const data = await res.json().catch(() => ({ ok: false, error: '通信エラーが発生しました。' }));
      if (data && data.csrf_token) csrfToken = data.csrf_token;
      if (data && data.session && data.session.csrf_token) csrfToken = data.session.csrf_token;
      return { status: res.status, downloaded: false, data };
    },

    async download(action, payload, fallbackName) {
      const body = new URLSearchParams();
      body.set('csrf_token', csrfToken);
      if (payload) {
        Object.entries(payload).forEach(([k, v]) => {
          if (v !== undefined && v !== null) body.set(k, String(v));
        });
      }
      const res = await fetch(buildUrl(action), {
        method: 'POST',
        credentials: 'include',
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-Token': csrfToken,
        },
        body,
      });
      const ct = (res.headers.get('Content-Type') || '').toLowerCase();
      if (ct.includes('application/json')) {
        const data = await res.json().catch(() => ({ ok: false, error: 'ダウンロードに失敗しました。' }));
        return { ok: false, data };
      }
      if (!res.ok) {
        return { ok: false, data: { ok: false, error: 'ダウンロードに失敗しました。' } };
      }
      const fname = await triggerBlobDownload(res, fallbackName || 'download');
      return { ok: true, filename: fname };
    },
  };

  global.Api = Api;
})(window);
