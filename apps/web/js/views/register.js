window.Views = window.Views || {};
window.Views.register = function () {
  const html = `
    <div class="auth-wrapper">
      <div class="auth-card">
        <div class="auth-title">💰 新規登録</div>
        <div class="auth-sub">アカウントを作成します</div>
        <div id="register-error" class="flash flash-error" style="display:none"></div>
        <form id="register-form">
          <div class="form-group">
            <label>ユーザー名 <span style="color:var(--muted);font-size:.75rem">（3〜50文字）</span></label>
            <input type="text" name="username" required minlength="3" maxlength="50" autocomplete="username">
          </div>
          <div class="form-group">
            <label>パスワード <span style="color:var(--muted);font-size:.75rem">（8文字以上・1024バイトまで）</span></label>
            <div style="display:flex;gap:.45rem;align-items:center">
              <input type="password" id="register-password" name="password" required minlength="8" autocomplete="new-password">
              <button type="button" class="btn btn-secondary btn-sm" onclick="togglePw('register-password', this)">表示</button>
            </div>
          </div>
          <div class="form-group">
            <label>パスワード（確認）</label>
            <div style="display:flex;gap:.45rem;align-items:center">
              <input type="password" id="register-password-confirm" name="password_confirm" required minlength="8" autocomplete="new-password">
              <button type="button" class="btn btn-secondary btn-sm" onclick="togglePw('register-password-confirm', this)">表示</button>
            </div>
          </div>
          <div style="background:rgba(110,231,183,.06);border:1px solid rgba(110,231,183,.2);border-radius:8px;padding:.65rem;font-size:.78rem;color:var(--muted);margin-bottom:.85rem">
            ⚠️ パスワードは暗号化キーの一部です。<strong style="color:var(--text)">必ず記憶</strong>してください。
          </div>
          <button type="submit" class="btn btn-primary full-width">アカウント作成</button>
        </form>
        <p style="text-align:center;margin-top:1.1rem;font-size:.82rem;color:var(--muted)">
          既にアカウントをお持ちの方は <a href="#/login" style="color:var(--accent)">ログイン</a>
        </p>
      </div>
    </div>`;
  App.renderAuthShell(html, 'register');

  document.getElementById('register-form').addEventListener('submit', async e => {
    e.preventDefault();
    const errEl = document.getElementById('register-error');
    errEl.style.display = 'none';
    const res = await Api.post('register', {
      username: e.target.username.value.trim(),
      password: e.target.password.value,
      password_confirm: e.target.password_confirm.value,
    });
    if (res.data && res.data.ok) {
      App.setFlash('success', res.data.message || 'アカウントを作成しました。');
      App.navigate('login');
    } else {
      errEl.textContent = (res.data && res.data.error) || '登録に失敗しました。';
      errEl.style.display = '';
    }
  });
};
