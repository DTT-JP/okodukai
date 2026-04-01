<?php
$pageTitle  = 'ログイン';
$base       = appBase();
$step       = $_GET['step'] ?? 'login';
$hasPasskey = $_SESSION['login_has_passkey'] ?? false;
$passkeyIds = $_SESSION['login_passkey_ids'] ?? [];
?>
<style>
.auth-method-btn{width:100%;padding:.7rem;border-radius:8px;background:var(--surface2);border:1px solid var(--border);
  color:var(--text);font-size:.875rem;font-family:inherit;cursor:pointer;transition:all .15s;
  display:flex;align-items:center;gap:.6rem;text-align:left;}
.auth-method-btn:hover{border-color:var(--accent);background:rgba(110,231,183,.06);}
.auth-method-btn .m-icon{font-size:1.2rem;flex-shrink:0;}
.auth-method-btn .m-label{font-weight:600;}
.auth-method-btn .m-desc{font-size:.72rem;color:var(--muted);display:block;margin-top:.1rem;}
</style>
<div class="auth-wrapper">
  <div class="auth-card">

<?php if ($step === '2fa' && !empty($_SESSION['pending_2fa'])): ?>
  <!-- 2FA: 手段選択 -->
  <div class="auth-title">🔐 2段階認証</div>
  <div class="auth-sub">認証方法を選んでください</div>
  <?php if (!empty($error)): ?><div class="flash flash-error"><?= h($error) ?></div><?php endif; ?>
  <?php $fl=getFlash(); if($fl): ?><div class="flash flash-<?= h($fl['type']) ?>"><?= h($fl['message']) ?></div><?php endif; ?>

  <div style="display:flex;flex-direction:column;gap:.6rem;margin-bottom:1rem">
    <!-- TOTP -->
    <button class="auth-method-btn" onclick="showStep('totp')">
      <span class="m-icon">📱</span>
      <div><span class="m-label">TOTPコード</span><span class="m-desc">認証アプリの6桁のコード</span></div>
    </button>
    <?php if ($hasPasskey): ?>
    <!-- パスキー -->
    <button class="auth-method-btn" onclick="showStep('passkey')">
      <span class="m-icon">🔑</span>
      <div><span class="m-label">パスキー</span><span class="m-desc">生体認証・PIN（登録済みデバイス）</span></div>
    </button>
    <?php endif; ?>
    <!-- バックアップコード -->
    <button class="auth-method-btn" onclick="showStep('backup')">
      <span class="m-icon">🔒</span>
      <div><span class="m-label">バックアップコード</span><span class="m-desc">緊急用コード（8文字）</span></div>
    </button>
  </div>
  <p style="text-align:center;font-size:.78rem">
    <a href="<?= h($base) ?>index.php?page=logout" style="color:var(--muted)">← ログインに戻る</a>
  </p>

  <!-- TOTPフォーム（hidden） -->
  <div id="step-totp" style="display:none">
    <div style="margin-bottom:.65rem;font-size:.85rem;font-weight:600">📱 TOTPコード入力</div>
    <form method="POST" action="<?= h($base) ?>index.php?page=login&step=2fa_totp">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <div class="form-group">
        <input type="text" name="code" required maxlength="6" inputmode="numeric"
               autocomplete="one-time-code" placeholder="000000"
               style="font-family:'DM Mono',monospace;font-size:1.5rem;text-align:center;letter-spacing:.35em;padding:.7rem">
      </div>
      <div style="display:flex;gap:.5rem">
        <button type="button" class="btn btn-secondary" onclick="showStep(null)">← 戻る</button>
        <button type="submit" class="btn btn-primary" style="flex:1">認証する</button>
      </div>
      <label style="display:flex;align-items:flex-start;gap:.35rem;font-size:.75rem;color:var(--muted);margin-top:.55rem;line-height:1.4">
        <input type="checkbox" name="remember_device" value="1" style="margin-top:.15rem">
        このデバイスを記憶して次回2段階認証をスキップする（非推奨）
      </label>
    </form>
  </div>

  <!-- パスキーフォーム（hidden） -->
  <div id="step-passkey" style="display:none">
    <div style="margin-bottom:.65rem;font-size:.85rem;font-weight:600">🔑 パスキー認証</div>
    <form method="POST" action="<?= h($base) ?>index.php?page=login&step=2fa_passkey" id="pk-2fa-form">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="credential_json" id="pk-2fa-cred">
      <input type="hidden" name="remember_device" id="pk-remember-device-hidden" value="0">
    </form>
    <button class="btn btn-primary" style="width:100%;margin-bottom:.55rem" onclick="passkeyAuth2FA()">🔑 パスキーで認証する</button>
    <div id="pk-status" style="font-size:.8rem;color:var(--muted);text-align:center;margin-bottom:.55rem"></div>
    <label style="display:flex;align-items:flex-start;gap:.35rem;font-size:.75rem;color:var(--muted);margin-bottom:.55rem;line-height:1.4">
      <input type="checkbox" id="pk-remember-device" value="1" style="margin-top:.15rem">
      このデバイスを記憶して次回2段階認証をスキップする（非推奨）
    </label>
    <button type="button" class="btn btn-secondary" style="width:100%" onclick="showStep(null)">← 戻る</button>
  </div>

  <!-- バックアップコードフォーム（hidden） -->
  <div id="step-backup" style="display:none">
    <div style="margin-bottom:.65rem;font-size:.85rem;font-weight:600">🔒 バックアップコード入力</div>
    <form method="POST" action="<?= h($base) ?>index.php?page=login&step=2fa_totp">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <div class="form-group">
        <input type="text" name="code" required maxlength="10" placeholder="例: AABBCCDD"
               style="font-family:'DM Mono',monospace;font-size:1.2rem;text-align:center;letter-spacing:.1em;padding:.65rem">
      </div>
      <div style="display:flex;gap:.5rem">
        <button type="button" class="btn btn-secondary" onclick="showStep(null)">← 戻る</button>
        <button type="submit" class="btn btn-primary" style="flex:1">認証する</button>
      </div>
    </form>
  </div>

<?php else: ?>
  <!-- 通常ログイン -->
  <div class="auth-title">💰 <?= h(APP_NAME) ?></div>
  <div class="auth-sub">IDとパスワードでログイン</div>
  <?php if (!empty($error)): ?><div class="flash flash-error"><?= h($error) ?></div><?php endif; ?>
  <?php $fl=getFlash(); if($fl): ?><div class="flash flash-<?= h($fl['type']) ?>"><?= h($fl['message']) ?></div><?php endif; ?>

  <form method="POST" action="<?= h($base) ?>index.php?page=login">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <div class="form-group">
      <label>ユーザー名</label>
      <input type="text" name="username" required autocomplete="username" value="<?= h($_POST['username']??'') ?>">
    </div>
    <div class="form-group">
      <label>パスワード</label>
      <input type="password" name="password" required autocomplete="current-password">
    </div>
    <button type="submit" class="btn btn-primary full-width">ログイン</button>
  </form>
  <p style="text-align:center;margin-top:1rem;font-size:.8rem;color:var(--muted)">
    アカウントをお持ちでない方は <a href="<?= h($base) ?>index.php?page=register" style="color:var(--accent)">新規登録</a>
  </p>
<?php endif; ?>

  </div>
</div>

<script>
function showStep(s){
  ['totp','passkey','backup'].forEach(n=>{
    const el = document.getElementById('step-'+n);
    if(el) el.style.display = (s===n)?'':'none';
  });
  // 手段選択ボタンを隠す/表示
  const btns = document.querySelectorAll('.auth-method-btn');
  const back = document.querySelector('.auth-sub');
  btns.forEach(b=>b.style.display=s?'none':'');
  document.querySelectorAll('.auth-wrapper a').forEach(a=>a.style.display=s?'none':'');
  if(s==='totp') setTimeout(()=>document.querySelector('#step-totp input[name="code"]')?.focus(),50);
}

// ArrayBuffer → Base64（Firefox Android対応・チャンク分割版）
function _bufToBase64Login(buf) {
  if (!buf) return '';
  const bytes = new Uint8Array(buf instanceof ArrayBuffer ? buf : buf);
  let bin = ''; const cs = 4096;
  for (let i = 0; i < bytes.length; i += cs)
    bin += String.fromCharCode.apply(null, bytes.subarray(i, i+cs));
  return btoa(bin);
}

async function passkeyAuth2FA(){
  const st = document.getElementById('pk-status');
  if (!window.PublicKeyCredential) {
    st.textContent = 'このブラウザはパスキーに対応していません。';
    st.style.color = 'var(--danger)'; return;
  }
  st.textContent = '認証中...'; st.style.color = 'var(--muted)';
  try {
    const ch   = crypto.getRandomValues(new Uint8Array(32));
    const rpId = window.location.hostname;
    const opts = {
      publicKey: {
        challenge: ch,
        timeout: 120000,
        userVerification: 'preferred',
        rpId: rpId,
      }
    };
    const ids = <?= json_encode(array_values($passkeyIds)) ?>;
    const allowCredentials = ids.map(id => {
      const buf = _base64AnyToArrayBuffer(id);
      return buf ? { type: 'public-key', id: buf } : null;
    }).filter(Boolean);
    if (allowCredentials.length) opts.publicKey.allowCredentials = allowCredentials;
    const asr = await navigator.credentials.get(opts);
    const data = {
      id:    asr.id,
      rawId: _bufToBase64Login(asr.rawId),
      response: {
        clientDataJSON:    _bufToBase64Login(asr.response.clientDataJSON),
        authenticatorData: _bufToBase64Login(asr.response.authenticatorData),
        signature:         _bufToBase64Login(asr.response.signature),
        userHandle: asr.response.userHandle ? _bufToBase64Login(asr.response.userHandle) : null,
      },
      type: asr.type,
    };
    document.getElementById('pk-2fa-cred').value = JSON.stringify(data);
    document.getElementById('pk-remember-device-hidden').value = document.getElementById('pk-remember-device')?.checked ? '1' : '0';
    document.getElementById('pk-2fa-form').submit();
  } catch(e) {
    const msgs = {
      NotAllowedError:  'キャンセルされました。',
      NotSupportedError:'このデバイスはパスキーに対応していません。',
      SecurityError:    'セキュリティエラー（HTTPSが必要です）。',
      AbortError:       'タイムアウトしました。',
    };
    st.textContent = msgs[e.name] || ('エラー: ' + (e.message || e.name));
    st.style.color = 'var(--danger)';
  }
}

function _base64AnyToArrayBuffer(s){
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

// 旧UIの「デバイス記憶」チェックボックスが残っている場合は強制除去
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('input[name="remember_device"], #pk-remember-device, #pk-remember-device-hidden')
    .forEach(el => el.closest('label') ? el.closest('label').remove() : el.remove());
});
</script>
