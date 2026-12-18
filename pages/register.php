<?php
if (!defined('APP_NAME')) { http_response_code(404); exit; }
$pageTitle='新規登録'; $base=appBase(); ?>
<div class="auth-wrapper">
  <div class="auth-card">
    <div class="auth-title">💰 新規登録</div>
    <div class="auth-sub">アカウントを作成します</div>
    <?php if(!empty($error)): ?><div class="flash flash-error"><?= h($error) ?></div><?php endif; ?>
    <form method="POST" action="<?= h($base) ?>index.php?page=register">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <div class="form-group">
        <label>ユーザー名 <span style="color:var(--muted);font-size:.75rem">（3〜50文字）</span></label>
        <input type="text" name="username" required minlength="3" maxlength="50" autocomplete="username" value="<?= h($_POST['username']??'') ?>">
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
      既にアカウントをお持ちの方は <a href="<?= h($base) ?>index.php?page=login" style="color:var(--accent)">ログイン</a>
    </p>
  </div>
</div>
<script>
function togglePw(id, btn){
  const el = document.getElementById(id);
  if (!el) return;
  el.type = (el.type === 'password') ? 'text' : 'password';
  btn.textContent = (el.type === 'password') ? '表示' : '非表示';
}
</script>
