window.Views = window.Views || {};
window.Views.login = function (params, state) {
  const esc = App.escHtml;
  const step = params.get('step') || 'login';
  const isPending2fa = (step.startsWith('2fa') && state.auth_state === '2fa');
  const tf = state.login_tf || { has_passkey: false, has_totp: true, passkey_ids: [] };
  const flash = App.consumeFlash();
  const flashHtml = flash ? `<div class="flash flash-${esc(flash.type)}">${esc(flash.message)}</div>` : '';

  if (isPending2fa) {
    const html = `
      <div class="auth-wrapper">
        <div class="auth-card">
          <div class="auth-title">🔐 2段階認証</div>
          <div class="auth-sub">認証方法を選んでください</div>
          <div id="login-error" class="flash flash-error" style="display:none"></div>
          ${flashHtml}
          <div style="display:flex;flex-direction:column;gap:.6rem;margin-bottom:1rem">
            ${tf.has_totp ? `
            <button class="auth-method-btn" type="button" data-2fa-step="totp">
              <span class="m-icon">📱</span>
              <div><span class="m-label">TOTPコード</span><span class="m-desc">認証アプリの6桁のコード</span></div>
            </button>` : ''}
            ${tf.has_passkey ? `
            <button class="auth-method-btn" type="button" data-2fa-step="passkey">
              <span class="m-icon">🔑</span>
              <div><span class="m-label">パスキー</span><span class="m-desc">生体認証・PIN（登録済みデバイス）</span></div>
            </button>` : ''}
            ${tf.has_totp ? `
            <button class="auth-method-btn" type="button" data-2fa-step="backup">
              <span class="m-icon">🔒</span>
              <div><span class="m-label">バックアップコード</span><span class="m-desc">緊急用コード</span></div>
            </button>` : ''}
          </div>
          <p style="text-align:center;font-size:.78rem" id="back-to-login-wrap">
            <a href="#/login" style="color:var(--muted)" id="back-to-login-link">← ログインに戻る</a>
          </p>

          <div id="step-totp" style="display:none">
            <div style="margin-bottom:.65rem;font-size:.85rem;font-weight:600">📱 TOTPコード入力</div>
            <form id="form-2fa-totp">
              <div class="form-group">
                <input type="text" name="code" required maxlength="6" inputmode="numeric"
                       autocomplete="one-time-code" placeholder="000000"
                       style="font-family:'DM Mono',monospace;font-size:1.5rem;text-align:center;letter-spacing:.35em;padding:.7rem">
              </div>
              <div style="display:flex;gap:.5rem">
                <button type="button" class="btn btn-secondary" data-2fa-step="">← 戻る</button>
                <button type="submit" class="btn btn-primary" style="flex:1">認証する</button>
              </div>
            </form>
          </div>

          <div id="step-passkey" style="display:none">
            <div style="margin-bottom:.65rem;font-size:.85rem;font-weight:600">🔑 パスキー認証</div>
            <button class="btn btn-primary" type="button" style="width:100%;margin-bottom:.55rem" id="btn-2fa-pk">🔑 パスキーで認証する</button>
            <div id="pk-status" style="font-size:.8rem;color:var(--muted);text-align:center;margin-bottom:.55rem"></div>
            <button type="button" class="btn btn-secondary" style="width:100%" data-2fa-step="">← 戻る</button>
          </div>

          <div id="step-backup" style="display:none">
            <div style="margin-bottom:.65rem;font-size:.85rem;font-weight:600">🔒 バックアップコード入力</div>
            <form id="form-2fa-backup">
              <div class="form-group">
                <input type="text" name="code" required maxlength="32" placeholder="例: AABBCCDD"
                       style="font-family:'DM Mono',monospace;font-size:1.2rem;text-align:center;letter-spacing:.1em;padding:.65rem">
              </div>
              <div style="display:flex;gap:.5rem">
                <button type="button" class="btn btn-secondary" data-2fa-step="">← 戻る</button>
                <button type="submit" class="btn btn-primary" style="flex:1">認証する</button>
              </div>
            </form>
          </div>
        </div>
      </div>`;
    App.renderAuthShell(html, 'login');

    const showErr = msg => {
      const el = document.getElementById('login-error');
      el.textContent = msg;
      el.style.display = '';
    };
    const showStep = s => {
      ['totp', 'passkey', 'backup'].forEach(n => {
        const el = document.getElementById('step-' + n);
        if (el) el.style.display = (s === n) ? '' : 'none';
      });
      document.querySelectorAll('.auth-method-btn').forEach(b => { b.style.display = s ? 'none' : ''; });
      const backWrap = document.getElementById('back-to-login-wrap');
      if (backWrap) backWrap.style.display = s ? 'none' : '';
      if (s === 'totp') setTimeout(() => document.querySelector('#step-totp input[name="code"]')?.focus(), 50);
    };
    document.querySelectorAll('[data-2fa-step]').forEach(btn => {
      btn.addEventListener('click', () => showStep(btn.dataset['2faStep'] || null));
    });
    document.getElementById('back-to-login-link')?.addEventListener('click', async e => {
      e.preventDefault();
      await Api.post('logout');
      App.navigate('login');
    });

    const submitOtp = async code => {
      const res = await Api.post('login_2fa_totp', { code });
      if (res.data && res.data.ok) {
        if (res.data.session) App.setState(res.data.session);
        App.navigate(res.data.next_route || 'dashboard');
      } else {
        showErr((res.data && res.data.error) || '認証に失敗しました。');
        if (res.data && res.data.auth_state === 'login') App.navigate('login');
      }
    };
    document.getElementById('form-2fa-totp')?.addEventListener('submit', e => {
      e.preventDefault();
      submitOtp(e.target.code.value);
    });
    document.getElementById('form-2fa-backup')?.addEventListener('submit', e => {
      e.preventDefault();
      submitOtp(e.target.code.value);
    });
    document.getElementById('btn-2fa-pk')?.addEventListener('click', async () => {
      const st = document.getElementById('pk-status');
      if (!window.PublicKeyCredential) {
        st.textContent = 'このブラウザはパスキーに対応していません。';
        st.style.color = 'var(--danger)';
        return;
      }
      st.textContent = '認証中...';
      st.style.color = 'var(--muted)';
      try {
        const ch = App.base64AnyToArrayBuffer(state.login2fa_challenge);
        const opts = {
          publicKey: {
            challenge: ch,
            timeout: 120000,
            userVerification: state.require_uv ? 'required' : 'preferred',
            rpId: state.rp_id,
          },
        };
        const allowCredentials = (tf.passkey_ids || []).map(id => {
          const buf = App.base64AnyToArrayBuffer(id);
          return buf ? { type: 'public-key', id: buf } : null;
        }).filter(Boolean);
        if (allowCredentials.length) opts.publicKey.allowCredentials = allowCredentials;
        const asr = await navigator.credentials.get(opts);
        const data = {
          id: asr.id,
          rawId: App.bufToBase64(asr.rawId),
          response: {
            clientDataJSON: App.bufToBase64(asr.response.clientDataJSON),
            authenticatorData: App.bufToBase64(asr.response.authenticatorData),
            signature: App.bufToBase64(asr.response.signature),
            userHandle: asr.response.userHandle ? App.bufToBase64(asr.response.userHandle) : null,
          },
          type: asr.type,
        };
        const res = await Api.post('login_2fa_passkey', { credential_json: JSON.stringify(data) });
        if (res.data && res.data.ok) {
          if (res.data.session) App.setState(res.data.session);
          App.navigate(res.data.next_route || 'dashboard');
        } else {
          if (res.data && res.data.session) state.login2fa_challenge = res.data.session.login2fa_challenge;
          st.textContent = (res.data && res.data.error) || 'パスキー認証に失敗しました。';
          st.style.color = 'var(--danger)';
        }
      } catch (e) {
        const msgs = {
          NotAllowedError: 'キャンセルされました。',
          NotSupportedError: 'このデバイスはパスキーに対応していません。',
          SecurityError: 'セキュリティエラー（HTTPSが必要です）。',
          AbortError: 'タイムアウトしました。',
        };
        st.textContent = msgs[e.name] || ('エラー: ' + (e.message || e.name));
        st.style.color = 'var(--danger)';
      }
    });
    return;
  }

  const html = `
    <div class="auth-wrapper">
      <div class="auth-card">
        <div class="auth-title">💰 ${esc(state.app_name || 'お小遣い帳')}</div>
        <div class="auth-sub">IDとパスワードでログイン</div>
        <div id="login-error" class="flash flash-error" style="display:none"></div>
        ${flashHtml}
        <form id="login-form">
          <div class="form-group">
            <label>ユーザー名</label>
            <input type="text" name="username" required autocomplete="username">
          </div>
          <div class="form-group">
            <label>パスワード</label>
            <div style="display:flex;gap:.45rem;align-items:center">
              <input type="password" id="login-password" name="password" required autocomplete="current-password">
              <button type="button" class="btn btn-secondary btn-sm" onclick="togglePw('login-password', this)">表示</button>
            </div>
          </div>
          <button type="submit" class="btn btn-primary full-width">ログイン</button>
        </form>
        <p style="text-align:center;margin-top:1rem;font-size:.8rem;color:var(--muted)">
          アカウントをお持ちでない方は <a href="#/register" style="color:var(--accent)">新規登録</a>
        </p>
      </div>
    </div>`;
  App.renderAuthShell(html, 'login');

  document.getElementById('login-form').addEventListener('submit', async e => {
    e.preventDefault();
    const errEl = document.getElementById('login-error');
    errEl.style.display = 'none';
    const res = await Api.post('login', {
      username: e.target.username.value.trim(),
      password: e.target.password.value,
    });
    if (res.data && res.data.ok) {
      if (res.data.session) App.setState(res.data.session);
      App.navigate(res.data.next_route || 'dashboard');
    } else {
      errEl.textContent = (res.data && res.data.error) || 'ログインに失敗しました。';
      errEl.style.display = '';
    }
  });
};
