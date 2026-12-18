/**
 * お小遣い帳 — フロントエンド SPA コア
 * 既存の layout.php の見た目・操作感・全機能をそのまま再現する。
 */
(function (global) {
  const THEME_KEY = 'kakeibo_theme';
  let appState = {
    app_name: 'お小遣い帳',
    app_version: '2.0.1',
    theme: 'system',
    auth_state: 'login',
    username: '',
    user_id: 0,
    has_2fa: false,
    totp_error: false,
    has_passkey: false,
    passkey_ids: [],
    reauth_challenge: null,
    rp_id: '',
    require_uv: false,
    login_tf: null,
    login2fa_challenge: null,
    pending_username: '',
  };
  let pendingFlash = null;
  let _calTarget = null;
  let _resizeHandler = null;

  /* ===== サービスワーカー ===== */
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('sw.js').catch(() => {});
  }

  /* ===== テーマ ===== */
  function getSystemTheme() {
    return window.matchMedia('(prefers-color-scheme:dark)').matches ? 'dark' : 'light';
  }
  function resolveTheme(t) { return (t === 'system') ? getSystemTheme() : t; }
  function applyTheme(t, save) {
    document.documentElement.setAttribute('data-theme', resolveTheme(t));
    if (save !== false) {
      try { localStorage.setItem(THEME_KEY, t); } catch (e) {}
    }
  }
  const _mqDark = window.matchMedia('(prefers-color-scheme:dark)');
  if (_mqDark.addEventListener) {
    _mqDark.addEventListener('change', () => {
      let ls = 'system';
      try { ls = localStorage.getItem(THEME_KEY) || 'system'; } catch (e) {}
      const cur = appState.theme === 'system' ? 'system' : ls;
      if (cur === 'system') document.documentElement.setAttribute('data-theme', getSystemTheme());
    });
  }

  /* ===== 共通ユーティリティ ===== */
  function escHtml(s) {
    const d = document.createElement('div');
    d.textContent = (s === null || s === undefined) ? '' : String(s);
    return d.innerHTML;
  }
  function formatMoney(amount) {
    const n = Number(amount || 0);
    return (n < 0 ? '-' : '') + '¥' + Math.abs(n).toLocaleString('ja-JP');
  }
  function walletTypeLabel(type) {
    return ({ cash: '現金', prepaid: 'プリペイド', gift: 'ギフト' })[type] || '不明';
  }
  function walletTypeIcon(type) {
    return ({ cash: '💴', prepaid: '💳', gift: '🎁' })[type] || '💰';
  }
  function formatDateJp(iso) {
    if (!iso) return '';
    const m = String(iso).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!m) return String(iso);
    return `${Number(m[1])}年${Number(m[2])}月${Number(m[3])}日`;
  }
  function formatShortDateDow(iso) {
    if (!iso) return '';
    const m = String(iso).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!m) return String(iso);
    const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
    const dows = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    return `${Number(m[2])}/${Number(m[3])} (${dows[d.getDay()]})`;
  }
  function formatShortDate(iso) {
    if (!iso) return '';
    const m = String(iso).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!m) return String(iso);
    return `${Number(m[2])}/${Number(m[3])}`;
  }
  function formatSlashDate(iso) {
    if (!iso) return '';
    const m = String(iso).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!m) return String(iso);
    return `${m[1]}/${Number(m[2])}/${Number(m[3])}`;
  }
  function formatYmdSlash(ts) {
    if (!ts) return '-';
    const d = new Date(String(ts).replace(' ', 'T'));
    if (isNaN(d.getTime())) return String(ts).slice(0, 10).replace(/-/g, '/');
    return `${d.getFullYear()}/${String(d.getMonth() + 1).padStart(2, '0')}/${String(d.getDate()).padStart(2, '0')}`;
  }
  function localIsoDate(d) {
    d = d || new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  }
  function toDisp(s) { return s ? String(s).replace(/-/g, '/') : ''; }
  function toIso(s) {
    if (!s) return '';
    const m = String(s).match(/^(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})$/);
    if (m) return `${m[1]}-${m[2].padStart(2, '0')}-${m[3].padStart(2, '0')}`;
    return String(s).replace(/\//g, '-');
  }

  function togglePw(id, btn) {
    const el = document.getElementById(id);
    if (!el) return;
    el.type = (el.type === 'password') ? 'text' : 'password';
    if (btn) btn.textContent = (el.type === 'password') ? '表示' : '非表示';
  }

  function kkCopyText(text, okMessage) {
    text = String(text);
    const fallback = () => {
      try {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        const ok = document.execCommand('copy');
        ta.remove();
        alert(ok ? (okMessage || 'コピーしました。') : 'コピーできませんでした。');
      } catch (e) {
        alert('コピーできませんでした。');
      }
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text)
        .then(() => alert(okMessage || 'コピーしました。'))
        .catch(fallback);
    } else {
      fallback();
    }
  }

  function _bufToBase64(buf) {
    if (!buf) return '';
    const bytes = new Uint8Array(buf instanceof ArrayBuffer ? buf : buf);
    let bin = '';
    const cs = 4096;
    for (let i = 0; i < bytes.length; i += cs) {
      bin += String.fromCharCode.apply(null, bytes.subarray(i, i + cs));
    }
    return btoa(bin);
  }
  function _base64AnyToArrayBuffer(s) {
    if (!s) return null;
    try {
      let n = String(s).replace(/-/g, '+').replace(/_/g, '/').replace(/\s+/g, '');
      while (n.length % 4) n += '=';
      const bin = atob(n);
      const out = new Uint8Array(bin.length);
      for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
      return out;
    } catch (e) {
      return null;
    }
  }

  /* ===== フラッシュ ===== */
  function setFlash(type, message) {
    pendingFlash = { type, message };
  }
  function consumeFlash() {
    const f = pendingFlash;
    pendingFlash = null;
    return f;
  }

  /* ===== ルーティング ===== */
  function parseHash() {
    const raw = (location.hash || '').replace(/^#\/?/, '');
    if (!raw) return { page: 'dashboard', params: new URLSearchParams() };
    const [path, qs] = raw.split('?');
    return { page: (path || 'dashboard').replace(/[^a-z_]/g, '') || 'dashboard', params: new URLSearchParams(qs || '') };
  }
  function navigate(route, params) {
    let target = route;
    if (params && typeof params === 'object') {
      const sp = new URLSearchParams();
      Object.entries(params).forEach(([k, v]) => {
        if (v !== undefined && v !== null && v !== '') sp.set(k, String(v));
      });
      const s = sp.toString();
      if (s) target += '?' + s;
    }
    const nextHash = '#/' + target.replace(/^\/+/, '');
    if (location.hash === nextHash) {
      renderCurrentRoute();
    } else {
      location.hash = nextHash;
    }
  }

  function setResizeHandler(fn) {
    if (_resizeHandler) window.removeEventListener('resize', _resizeHandler);
    _resizeHandler = fn || null;
    if (_resizeHandler) window.addEventListener('resize', _resizeHandler);
  }

  async function refreshSession() {
    const res = await Api.get('session');
    if (res.data && res.data.ok) {
      appState = Object.assign({}, appState, res.data);
      if (res.data.theme && res.data.theme !== 'system') {
        applyTheme(res.data.theme, true);
      } else {
        let ls = 'system';
        try { ls = localStorage.getItem(THEME_KEY) || 'system'; } catch (e) {}
        applyTheme(ls, false);
      }
      if (res.data.flash && !pendingFlash) {
        pendingFlash = res.data.flash;
      }
    }
    return appState;
  }

  /* ===== 共通レイアウト描画 ===== */
  const PAGE_TITLES = {
    dashboard: 'ダッシュボード',
    transactions: '収支明細',
    wallets: 'ウォレット管理',
    wallet_detail: 'ウォレット残高推移',
    categories: 'カテゴリ管理',
    settings: '設定',
    login: 'ログイン',
    register: '新規登録',
    login_migrate: 'データ移行中',
  };
  const NAV_ITEMS = [
    ['dashboard', '📊', 'ダッシュボード'],
    ['transactions', '📝', '収支明細'],
    ['wallets', '💳', 'ウォレット'],
    ['categories', '🏷️', 'カテゴリ'],
    ['settings', '⚙️', '設定'],
  ];

  function renderAuthShell(innerHtml, page) {
    document.title = `${appState.app_name || 'お小遣い帳'} | ${PAGE_TITLES[page] || ''}`;
    document.getElementById('app-root').innerHTML = innerHtml;
  }

  function renderAppShell(innerHtml, page, flashOverride) {
    document.title = `${appState.app_name || 'お小遣い帳'} | ${PAGE_TITLES[page] || ''}`;
    const flash = flashOverride !== undefined ? flashOverride : consumeFlash();
    const show2faWarn = (appState.totp_error || (!appState.has_2fa && !appState.has_passkey)) && page !== 'settings';

    const warnHtml = show2faWarn ? `
      <div style="background:rgba(251,146,60,.12);border:1px solid rgba(251,146,60,.4);border-radius:8px;
                  padding:.65rem 1rem;margin-bottom:.9rem;font-size:.82rem;display:flex;align-items:center;
                  justify-content:space-between;gap:.75rem;flex-wrap:wrap">
        <span style="color:#fb923c">${appState.totp_error
          ? '⚠️ <strong>2段階認証のデータを読み取れませんでした。</strong>設定画面から再設定してください。'
          : '⚠️ <strong>2段階認証が設定されていません。</strong>セキュリティのため認証アプリの設定を推奨します。'}</span>
        <a href="#/settings" class="btn btn-sm"
           style="background:rgba(251,146,60,.2);color:#fb923c;border:1px solid rgba(251,146,60,.4);flex-shrink:0">設定を開く</a>
      </div>` : '';

    const flashHtml = flash
      ? `<div class="flash flash-${escHtml(flash.type)}">${escHtml(flash.message)}</div>`
      : '';

    const navHtml = NAV_ITEMS.map(([p, ic, lb]) =>
      `<a href="#/${p}" class="nav-link ${page === p ? 'active' : ''}"><span class="nav-icon">${ic}</span>${escHtml(lb)}</a>`
    ).join('');
    const tabHtml = NAV_ITEMS.map(([p, ic, lb]) =>
      `<a href="#/${p}" class="mobile-tab-link ${page === p ? 'active' : ''}"><span class="ti">${ic}</span><span>${escHtml(lb)}</span></a>`
    ).join('');

    document.getElementById('app-root').innerHTML = `
      <header class="mobile-header">
        <div class="logo">💰 ${escHtml(appState.app_name || 'お小遣い帳')}</div>
        <div style="display:flex;align-items:center;gap:.65rem">
          <span style="font-size:.75rem;color:var(--muted)">👤 ${escHtml(appState.username || '')}</span>
          <a href="#/settings" style="font-size:.9rem;text-decoration:none">⚙️</a>
          <button type="button" id="mobile-logout-btn" style="font-size:.8rem;color:var(--muted);text-decoration:none;background:none;border:none;padding:0;cursor:pointer;font-family:inherit;line-height:1">🚪</button>
        </div>
      </header>
      <div class="app-wrapper">
        <aside class="sidebar">
          <div class="sidebar-logo">💰 ${escHtml(appState.app_name || 'お小遣い帳')}<span>家計管理アプリ</span></div>
          <div class="sidebar-user"><span>👤 ${escHtml(appState.username || '')}</span></div>
          <nav class="sidebar-nav">${navHtml}</nav>
          <div class="nav-bottom">
            <button type="button" id="sidebar-logout-btn" style="color:var(--muted);text-decoration:none;font-size:.8rem;background:none;border:none;padding:0;cursor:pointer;font-family:inherit">🚪 ログアウト</button>
          </div>
        </aside>
        <main class="main">
          <div class="content">
            ${warnHtml}
            ${flashHtml}
            ${innerHtml}
          </div>
        </main>
      </div>
      <div class="mobile-tab"><div class="mobile-tab-nav">${tabHtml}</div></div>
    `;

    const doLogout = async () => {
      await Api.post('logout');
      await refreshSession();
      navigate('login');
    };
    document.getElementById('sidebar-logout-btn')?.addEventListener('click', doLogout);
    document.getElementById('mobile-logout-btn')?.addEventListener('click', doLogout);

    bindCommonInteractions(document.getElementById('app-root'));
  }

  /* ===== モーダル・カテゴリフィルタ・日付ピッカー ===== */
  function filterCategories(scope, type) {
    const sel = (scope instanceof Document ? document : scope).querySelector('select[name="category_id"]');
    if (!sel) return;
    Array.from(sel.options).forEach(opt => {
      if (!opt.value) return;
      const optType = opt.dataset.type;
      if (optType && optType !== type) {
        opt.hidden = true;
        opt.disabled = true;
      } else {
        opt.hidden = false;
        opt.disabled = false;
      }
    });
    const cur = sel.options[sel.selectedIndex];
    if (cur && (cur.hidden || cur.disabled)) sel.value = '';
  }

  function openModal(id, fillData) {
    const modal = document.getElementById(id);
    if (!modal) return;
    modal.classList.add('open');
    initDatePickers(modal);
    if (!fillData) return;
    Object.entries(fillData).forEach(([k, v]) => {
      const radios = modal.querySelectorAll(`input[type=radio][name="${k}"]`);
      if (radios.length) {
        radios.forEach(r => { r.checked = (r.value === String(v)); });
        return;
      }
      const el = modal.querySelector(`[name="${k}"]`);
      if (el) el.value = (v === null || v === undefined) ? '' : v;
    });
    modal.querySelectorAll('.date-hidden').forEach(hd => {
      const wrap = hd.closest('.date-input-wrap');
      const d = wrap?.querySelector('.date-display');
      if (d && hd.value) d.value = hd.value.replace(/-/g, '/');
    });
    const tr = modal.querySelector('input[name="type"]:checked');
    if (tr) filterCategories(modal, tr.value);
  }

  function closeModal(id) {
    document.getElementById(id)?.classList.remove('open');
  }

  function showDetail(data) {
    const typeLabel = data.type === 'income' ? '💰 収入' : '💸 支出';
    const typeColor = data.type === 'income' ? 'var(--income)' : 'var(--expense)';
    const sign = data.type === 'income' ? '+' : '-';
    document.getElementById('detail-body').innerHTML = `
      <div class="detail-row"><span class="detail-label">日付</span><span class="detail-value">${escHtml(data.date)}</span></div>
      <div class="detail-row"><span class="detail-label">種別</span><span class="detail-value" style="color:${typeColor}">${typeLabel}</span></div>
      <div class="detail-row"><span class="detail-label">金額</span><span class="detail-value" style="color:${typeColor};font-family:'DM Mono',monospace;font-size:1.1rem;font-weight:600">${sign}¥${Number(data.amount).toLocaleString('ja-JP')}</span></div>
      <div class="detail-row"><span class="detail-label">カテゴリ</span><span class="detail-value">${escHtml(data.cat_name)}</span></div>
      <div class="detail-row"><span class="detail-label">ウォレット</span><span class="detail-value">${escHtml(data.wallet_icon)} ${escHtml(data.wallet_name)}</span></div>
      <div class="detail-row"><span class="detail-label">内容</span><span class="detail-value">${escHtml(data.description) || '—'}</span></div>
      ${data.notes ? `<div class="detail-row"><span class="detail-label">メモ</span><span class="detail-value" style="white-space:pre-wrap">${escHtml(data.notes)}</span></div>` : ''}
    `;
    document.getElementById('modal-detail').classList.add('open');
  }

  function buildCal(displayEl, hiddenEl) {
    const ex = document.getElementById('kk-cal');
    if (ex) {
      ex.remove();
      if (_calTarget === displayEl) { _calTarget = null; return; }
    }
    _calTarget = displayEl;
    const raw = hiddenEl.value || localIsoDate();
    const [iy, im] = raw.split('-').map(Number);
    let vy = iy || new Date().getFullYear();
    let vm = (im || new Date().getMonth() + 1) - 1;
    const todayStr = localIsoDate();
    const selStr = hiddenEl.value;
    function render() {
      const pop = document.createElement('div');
      pop.id = 'kk-cal';
      pop.className = 'cal-popover';
      const mn = '1月,2月,3月,4月,5月,6月,7月,8月,9月,10月,11月,12月'.split(',');
      pop.innerHTML = `<div class="cal-header"><button class="cal-nav-btn" id="kk-p">&#8249;</button><span>${vy}年 ${mn[vm]}</span><button class="cal-nav-btn" id="kk-n">&#8250;</button></div><div class="cal-grid" id="kk-g"></div>`;
      const g = pop.querySelector('#kk-g');
      '日,月,火,水,木,金,土'.split(',').forEach((d, i) => {
        const c = document.createElement('div');
        c.className = 'cal-dow' + (i === 0 ? ' sun' : i === 6 ? ' sat' : '');
        c.textContent = d;
        g.appendChild(c);
      });
      const first = new Date(vy, vm, 1);
      const sd = first.getDay();
      const dim = new Date(vy, vm + 1, 0).getDate();
      const pd = new Date(vy, vm, 0).getDate();
      for (let i = 0; i < sd; i++) {
        const c = document.createElement('div');
        c.className = 'cal-day other-month';
        c.textContent = pd - sd + 1 + i;
        g.appendChild(c);
      }
      for (let d = 1; d <= dim; d++) {
        const c = document.createElement('div');
        const iso = `${vy}-${String(vm + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
        const dw = (sd + d - 1) % 7;
        c.className = 'cal-day' + (iso === todayStr ? ' today' : '') + (iso === selStr ? ' selected' : '') + (dw === 0 ? ' sun' : dw === 6 ? ' sat' : '');
        c.textContent = d;
        c.addEventListener('click', () => {
          hiddenEl.value = iso;
          displayEl.value = toDisp(iso);
          pop.remove();
          _calTarget = null;
        });
        g.appendChild(c);
      }
      pop.querySelector('#kk-p').addEventListener('click', e => {
        e.stopPropagation(); vm--; if (vm < 0) { vm = 11; vy--; } pop.remove(); render();
      });
      pop.querySelector('#kk-n').addEventListener('click', e => {
        e.stopPropagation(); vm++; if (vm > 11) { vm = 0; vy++; } pop.remove(); render();
      });
      const rect = displayEl.getBoundingClientRect();
      let top = rect.bottom + 6;
      let left = rect.left;
      if (top + 310 > window.innerHeight) top = rect.top - 310;
      if (left + 268 > window.innerWidth) left = window.innerWidth - 276;
      pop.style.top = top + 'px';
      pop.style.left = Math.max(4, left) + 'px';
      document.body.appendChild(pop);
    }
    render();
  }

  function initDatePickers(root) {
    (root || document).querySelectorAll('.date-input-wrap').forEach(wrap => {
      if (wrap._di) return;
      wrap._di = true;
      const disp = wrap.querySelector('.date-display');
      const hid = wrap.querySelector('.date-hidden');
      const btn = wrap.querySelector('.date-cal-btn');
      if (!disp || !hid) return;
      if (hid.value) disp.value = toDisp(hid.value);
      btn?.addEventListener('click', e => { e.stopPropagation(); buildCal(disp, hid); });
      disp.addEventListener('input', () => {
        const iso = toIso(disp.value);
        if (/^\d{4}-\d{2}-\d{2}$/.test(iso)) hid.value = iso;
      });
      disp.addEventListener('keydown', e => {
        if (e.key === 'Enter') {
          e.preventDefault();
          const iso = toIso(disp.value);
          if (/^\d{4}-\d{2}-\d{2}$/.test(iso)) hid.value = iso;
        }
      });
    });
  }

  function bindCommonInteractions(root) {
    if (!root) return;
    root.querySelectorAll('[data-modal-open]').forEach(btn => {
      btn.addEventListener('click', () => {
        let fill = null;
        if (btn.dataset.fill) {
          try { fill = JSON.parse(btn.dataset.fill); } catch (e) {}
        }
        openModal(btn.dataset.modalOpen, fill);
      });
    });
    root.querySelectorAll('[data-modal-close]').forEach(btn => {
      btn.addEventListener('click', () => closeModal(btn.dataset.modalClose));
    });
    root.querySelectorAll('.modal-overlay').forEach(o => {
      o.addEventListener('click', e => { if (e.target === o) o.classList.remove('open'); });
    });
    root.querySelectorAll('input[name="type"]').forEach(r => {
      r.addEventListener('change', () => {
        const scope = r.closest('.modal') || document;
        filterCategories(scope, r.value);
      });
    });
    initDatePickers(root);
  }

  document.addEventListener('click', e => {
    const p = document.getElementById('kk-cal');
    if (p && !p.contains(e.target) && !e.target.classList.contains('date-cal-btn') && !e.target.classList.contains('date-display')) {
      p.remove();
      _calTarget = null;
    }
  });
  // Static modal close/overlay handlers
  document.querySelectorAll('#modal-detail [data-modal-close]').forEach(btn => {
    btn.addEventListener('click', () => closeModal(btn.dataset.modalClose));
  });
  document.querySelectorAll('#modal-detail, #modal-reauth').forEach(o => {
    o.addEventListener('click', e => { if (e.target === o) o.classList.remove('open'); });
  });

  /* ===== 共通再認証モーダル ===== */
  function openReauthModal(purpose, extra, title, desc, hasPasskey, exportParams) {
    exportParams = exportParams || {};
    document.getElementById('reauth-purpose-field').value = purpose || '';
    document.getElementById('reauth-extra-field').value = extra || '';
    document.getElementById('reauth-wallet-id').value = exportParams.wallet_id || '';
    document.getElementById('reauth-period-from').value = exportParams.period_from || '';
    document.getElementById('reauth-period-to').value = exportParams.period_to || '';
    document.getElementById('reauth-title').textContent = title || '🔐 認証が必要です';
    document.getElementById('reauth-desc').textContent = desc || '';
    const errEl = document.getElementById('reauth-error');
    errEl.style.display = 'none';
    errEl.textContent = '';

    const totpWrap = document.getElementById('reauth-totp-btn-wrap');
    if (totpWrap) totpWrap.style.display = appState.has_2fa ? '' : 'none';
    const pkWrap = document.getElementById('reauth-passkey-btn-wrap');
    if (pkWrap) pkWrap.style.display = (hasPasskey && window.PublicKeyCredential) ? '' : 'none';

    document.getElementById('reauth-totp-code').value = '';
    document.getElementById('reauth-pk-status').textContent = '';
    document.getElementById('reauth-step1').style.display = '';
    document.getElementById('reauth-step2-totp').style.display = 'none';
    document.getElementById('reauth-step2-passkey').style.display = 'none';
    document.getElementById('modal-reauth').classList.add('open');
  }
  function closeReauth() {
    document.getElementById('modal-reauth').classList.remove('open');
  }
  function reauthChoose(method) {
    document.getElementById('reauth-method-field').value = method;
    document.getElementById('reauth-step1').style.display = 'none';
    document.getElementById('reauth-error').style.display = 'none';
    if (method === 'totp') {
      document.getElementById('reauth-step2-totp').style.display = '';
      setTimeout(() => document.getElementById('reauth-totp-code')?.focus(), 50);
    } else {
      document.getElementById('reauth-step2-passkey').style.display = '';
    }
  }
  function reauthBack() {
    document.getElementById('reauth-step1').style.display = '';
    document.getElementById('reauth-step2-totp').style.display = 'none';
    document.getElementById('reauth-step2-passkey').style.display = 'none';
    document.getElementById('reauth-error').style.display = 'none';
  }

  function handleReauthResult(res) {
    if (res.downloaded) {
      closeReauth();
      return;
    }
    if (!res.data || !res.data.ok) {
      if (res.data && res.data.reauth_challenge) {
        appState.reauth_challenge = res.data.reauth_challenge;
      }
      const errEl = document.getElementById('reauth-error');
      errEl.textContent = (res.data && res.data.error) || '認証に失敗しました。';
      errEl.style.display = '';
      return;
    }
    closeReauth();
    const d = res.data;
    if (d.confirm_delete) {
      navigate('wallets', { confirm_delete: d.confirm_delete });
    } else if (d.reauth_done) {
      navigate('settings', { reauth_done: d.reauth_done });
    } else if (d.next_route) {
      navigate(d.next_route);
    } else {
      renderCurrentRoute();
    }
  }

  function getReauthPayload() {
    return {
      reauth_purpose: document.getElementById('reauth-purpose-field').value,
      reauth_extra: document.getElementById('reauth-extra-field').value,
      export_wallet_id: document.getElementById('reauth-wallet-id').value,
      export_period_from: document.getElementById('reauth-period-from').value,
      export_period_to: document.getElementById('reauth-period-to').value,
    };
  }

  document.getElementById('reauth-totp-form').addEventListener('submit', async e => {
    e.preventDefault();
    const code = document.getElementById('reauth-totp-code').value.trim();
    const payload = Object.assign({ code }, getReauthPayload());
    const res = await Api.post('reauth_totp_verify', payload);
    handleReauthResult(res);
  });

  async function execPasskeyReauth() {
    const st = document.getElementById('reauth-pk-status');
    if (!window.PublicKeyCredential) {
      st.textContent = 'このブラウザはパスキーに対応していません。';
      st.style.color = 'var(--danger)';
      return;
    }
    st.textContent = 'パスキーを確認中...';
    st.style.color = 'var(--muted)';
    try {
      const ch = _base64AnyToArrayBuffer(appState.reauth_challenge);
      const publicKey = {
        challenge: ch,
        timeout: 120000,
        userVerification: appState.require_uv ? 'required' : 'preferred',
        rpId: appState.rp_id,
      };
      const allowCredentials = (appState.passkey_ids || []).map(id => {
        const buf = _base64AnyToArrayBuffer(id);
        return buf ? { type: 'public-key', id: buf } : null;
      }).filter(Boolean);
      if (allowCredentials.length) publicKey.allowCredentials = allowCredentials;
      const asr = await navigator.credentials.get({ publicKey });
      const data = {
        id: asr.id,
        rawId: _bufToBase64(asr.rawId),
        response: {
          clientDataJSON: _bufToBase64(asr.response.clientDataJSON),
          authenticatorData: _bufToBase64(asr.response.authenticatorData),
          signature: _bufToBase64(asr.response.signature),
          userHandle: asr.response.userHandle ? _bufToBase64(asr.response.userHandle) : null,
        },
        type: asr.type,
      };
      const payload = Object.assign({ credential_json: JSON.stringify(data) }, getReauthPayload());
      const res = await Api.post('reauth_passkey_verify', payload);
      handleReauthResult(res);
    } catch (e) {
      const msgs = {
        NotAllowedError: 'キャンセルされました。',
        NotSupportedError: 'このデバイスはパスキーに対応していません。',
        SecurityError: 'セキュリティエラー（HTTPSが必要です）。',
        AbortError: 'タイムアウトしました。再度お試しください。',
        InvalidStateError: 'パスキーが見つかりません。',
      };
      st.textContent = msgs[e.name] || ('エラー: ' + (e.message || e.name));
      st.style.color = 'var(--danger)';
    }
  }

  /* ===== メインルーター ===== */
  async function renderCurrentRoute() {
    setResizeHandler(null);
    const { page, params } = parseHash();
    await refreshSession();

    const isPublic = (page === 'login' || page === 'register' || page === 'login_migrate');
    if (appState.auth_state === '2fa' && page !== 'login') {
      navigate('login', { step: '2fa' });
      return;
    }
    if (appState.auth_state === 'migrate' && page !== 'login_migrate') {
      navigate('login_migrate');
      return;
    }
    if (appState.auth_state === 'authenticated' && isPublic) {
      navigate('dashboard');
      return;
    }
    if (appState.auth_state === 'login' && !isPublic) {
      navigate('login');
      return;
    }

    if (page === 'login') {
      global.Views.login(params, appState);
    } else if (page === 'register') {
      global.Views.register(params, appState);
    } else if (page === 'login_migrate') {
      global.Views.migrate(params, appState);
    } else if (page === 'dashboard') {
      await global.Views.dashboard(params, appState);
    } else if (page === 'transactions') {
      await global.Views.transactions(params, appState);
    } else if (page === 'wallets') {
      await global.Views.wallets(params, appState);
    } else if (page === 'wallet_detail') {
      await global.Views.wallet_detail(params, appState);
    } else if (page === 'categories') {
      await global.Views.categories(params, appState);
    } else if (page === 'settings') {
      await global.Views.settings(params, appState);
    } else {
      navigate('dashboard');
    }
  }

  global.App = {
    getState: () => appState,
    setState: s => { appState = Object.assign({}, appState, s); },
    refreshSession,
    navigate,
    reload: renderCurrentRoute,
    renderAuthShell,
    renderAppShell,
    setFlash,
    consumeFlash,
    setResizeHandler,
    applyTheme,
    THEME_KEY,
    escHtml,
    formatMoney,
    walletTypeLabel,
    walletTypeIcon,
    formatDateJp,
    formatShortDateDow,
    formatShortDate,
    formatSlashDate,
    formatYmdSlash,
    localIsoDate,
    togglePw,
    kkCopyText,
    bufToBase64: _bufToBase64,
    base64AnyToArrayBuffer: _base64AnyToArrayBuffer,
    openModal,
    closeModal,
    filterCategories,
    showDetail,
    openReauthModal,
    closeReauth,
    initDatePickers,
  };

  // Expose globals for inline handlers matching original markup
  global.togglePw = togglePw;
  global.openReauthModal = openReauthModal;
  global.closeReauth = closeReauth;
  global.reauthChoose = reauthChoose;
  global.reauthBack = reauthBack;
  global.execPasskeyReauth = execPasskeyReauth;
  global.showDetail = showDetail;
  global.escHtml = escHtml;
  global.kkCopyText = kkCopyText;
  global.applyTheme = applyTheme;
  global.filterCategories = filterCategories;
  global.openModal = openModal;
  global._bufToBase64 = _bufToBase64;
  global._base64AnyToArrayBuffer = _base64AnyToArrayBuffer;
  global.Views = global.Views || {};

  window.addEventListener('hashchange', renderCurrentRoute);
  document.addEventListener('DOMContentLoaded', renderCurrentRoute);
})(window);
