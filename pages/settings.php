<?php
if (!defined('APP_NAME')) { http_response_code(404); exit; }
$pageTitle   = '設定';
$uid         = (int)$_SESSION['user_id'];
$base        = appBase();
$username    = $_SESSION['username'] ?? '';
$tfm         = new TwoFAModel();
$totpInfo    = null;
$totpBroken  = false;
try { $totpInfo = $tfm->getTOTP($uid); } catch (RuntimeException $e) { $totpBroken = true; }
$passkeys    = $tfm->getPasskeys($uid);
$trustedDevices = (new TrustedDeviceModel())->getByUser($uid);
$hasPasskey  = $tfm->hasPasskey($uid);
$trustedDeviceEnabled = $tfm->getTrustedDeviceEnabled($uid);
$wm          = new WalletModel();
$walletReadError = false;
try { $wallets = $wm->getAll($uid); } catch (RuntimeException $e) { $wallets = []; $walletReadError = true; }

$pkRegisterChallenge = Security::ensureChallenge('pk_register');

$showBackup = ($_GET['totp'] ?? '') === 'backup'
    && (string)($_SESSION['totp_backup_nonce'] ?? '') !== ''
    && hash_equals((string)$_SESSION['totp_backup_nonce'], (string)($_GET['k'] ?? ''))
    && (time() - (int)($_SESSION['totp_backup_at'] ?? 0)) <= 600;
// 未確定のTOTP秘密は10分TTLで失効する（GETで即時破棄するとCSRF的に表示機会を奪われるため行わない）
$totpSecret = Auth::totpSetupSecret();
$totpSetup  = $totpSecret !== '';

$backupCodes = [];
if ($showBackup) {
    $rawCodes = Vault::get('totp_backup_codes');
    $decoded  = $rawCodes !== null ? json_decode($rawCodes, true) : null;
    if (is_array($decoded)) $backupCodes = $decoded;
    Vault::forget('totp_backup_codes');
    unset($_SESSION['totp_backup_at'], $_SESSION['totp_backup_nonce']);
} else {
    // 期限切れの一時秘密だけ破棄する（別タブでの表示を奪わない）
    if ((time() - (int)($_SESSION['totp_backup_at'] ?? 0)) > 600) {
        Vault::forget('totp_backup_codes');
        unset($_SESSION['totp_backup_at'], $_SESSION['totp_backup_nonce']);
    }
}

$currentTheme = $_SESSION['theme'] ?? 'system';
try {
    $st = Database::getInstance()->prepare('SELECT theme FROM user_settings WHERE user_id=?');
    $st->execute([$uid]); $row = $st->fetch();
    if ($row) { $currentTheme = $row['theme']; $_SESSION['theme'] = $currentTheme; }
} catch (Exception $e) {}

// 再認証完了フラグ
$reauthDone  = $_GET['reauth_done'] ?? '';
// バックアップ用パスワード（再認証後に生成済み）
$backupPw    = ($reauthDone === 'backup' && Security::reauthValid('backup_full')) ? Auth::backupPassword() : '';
$has2fa      = $totpInfo && $totpInfo['enabled'];
$hasAny2fa   = $has2fa || $totpBroken || $hasPasskey;
// インポート認証完了チェック（アップロードは再認証後に行われる）
// 期限切れの一時ファイルはここで破棄する
if (!empty($_SESSION['import_tmp_path']) && (time() - (int)($_SESSION['import_uploaded_at'] ?? 0)) > 600) {
    $__oldImport = (string)$_SESSION['import_tmp_path'];
    if ($__oldImport !== '' && is_file($__oldImport)) @unlink($__oldImport);
    unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
}
$importReady = !empty($_SESSION['import_tmp_path']) && is_file((string)$_SESSION['import_tmp_path'])
    && (time() - (int)($_SESSION['import_uploaded_at'] ?? 0)) <= 600;
// 再認証後に続行する設定操作の意図。
// 自動実行はせず確認パネルを出す（キャンセル後に別目的で再認証しても勝手に実行しない）。
$settingsIntent     = '';
$settingsIntentData = 0;
$intentAge = time() - (int)($_SESSION['settings_intent_at'] ?? 0);
if ($reauthDone !== '' && $reauthDone !== 'settings_change') {
    // 別目的の再認証が完了 → 待機中の意図は用済み
    unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data'], $_SESSION['settings_intent_at']);
} elseif ($reauthDone === 'settings_change') {
    if (Security::reauthValid('settings_change') && !empty($_SESSION['settings_intent']) && $intentAge <= 600) {
        $settingsIntent     = (string)$_SESSION['settings_intent'];
        $settingsIntentData = (int)($_SESSION['settings_intent_data'] ?? 0);
    }
    unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data'], $_SESSION['settings_intent_at']);
} elseif (!empty($_SESSION['settings_intent']) && $intentAge > 600) {
    unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data'], $_SESSION['settings_intent_at']);
}
?>

<?php if ($settingsIntent !== ''): ?>
<div class="settings-section" style="border-color:rgba(110,231,183,.45)">
  <h3>🔐 認証が完了しました</h3>
  <p style="font-size:.82rem;color:var(--muted);margin-bottom:.7rem">
    <?= h(match($settingsIntent) {
      'setup_totp' => '2段階認証の再設定',
      'disable_totp' => 'TOTP（認証アプリ）の無効化',
      'delete_passkey' => 'パスキーの削除',
      'regenerate_backup_codes' => 'バックアップコードの再生成',
      default => '操作',
    }) ?>を続行しますか？
  </p>
  <form method="POST" action="<?= h($base) ?>index.php?page=settings" style="display:flex;gap:.5rem;flex-wrap:wrap">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="<?= h($settingsIntent) ?>">
    <?php if ($settingsIntent === 'delete_passkey'): ?>
    <input type="hidden" name="passkey_id" value="<?= (int)$settingsIntentData ?>">
    <?php endif; ?>
    <button type="submit" class="btn btn-primary btn-sm">続行する</button>
    <a href="<?= h($base) ?>index.php?page=settings" class="btn btn-secondary btn-sm">キャンセル</a>
  </form>
</div>
<?php endif; ?>

<div class="page-header">
  <h1>⚙️ 設定</h1>
  <p>テーマ・セキュリティ・データ管理</p>
</div>

<!-- テーマ -->
<div class="settings-section">
  <h3>🎨 テーマ設定</h3>
  <p style="font-size:.8rem;color:var(--muted);margin-bottom:.75rem">
    「システム連動」は端末のダーク/ライト設定に追従します。選択で即時保存・適用されます。
  </p>
  <div class="radio-group" id="theme-radios">
    <?php foreach (['system'=>'🔆 システム連動','dark'=>'🌙 ダーク','light'=>'☀️ ライト'] as $val=>$label): ?>
    <label class="theme-radio-label" style="cursor:pointer;<?= $currentTheme===$val?'border-color:var(--accent);color:var(--accent)':'' ?>">
      <input type="radio" name="theme_choice" value="<?= $val ?>" <?= $currentTheme===$val?'checked':'' ?>>
      <?= $label ?>
    </label>
    <?php endforeach; ?>
  </div>
  <!-- 保存済みメッセージ（このページ滞在中は表示、離れたら消える） -->
  <div id="theme-save-status" style="margin-top:.55rem;font-size:.78rem;color:var(--income);min-height:1.2em"></div>
</div>

<!-- アカウント設定 -->
<div class="settings-section">
  <h3>👤 アカウント設定</h3>
  <div style="font-size:.85rem;color:var(--muted);margin-bottom:.8rem">
    ユーザー名: <strong style="color:var(--text)"><?= h($username) ?></strong>
  </div>
  <div style="background:var(--surface2);border:1px solid var(--border);border-radius:8px;padding:.85rem;margin-bottom:.8rem">
    <div style="font-size:.8rem;color:var(--muted);margin-bottom:.45rem">パスワード強度チェッカー（入力内容は送信されません）</div>
    <div class="form-group" style="margin-bottom:.5rem">
      <div style="display:flex;gap:.45rem;align-items:center;max-width:460px">
        <input type="password" id="pw-checker" placeholder="強度確認用パスワードを入力" autocomplete="off" style="max-width:360px">
        <button type="button" class="btn btn-secondary btn-sm" onclick="togglePw('pw-checker', this)">表示</button>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:.5rem;margin-bottom:.4rem;max-width:360px">
      <div style="flex:1;height:8px;background:var(--surface);border:1px solid var(--border);border-radius:99px;overflow:hidden">
        <div id="pw-checker-meter" style="height:100%;width:0%;background:var(--danger);transition:width .15s"></div>
      </div>
      <span id="pw-checker-label" style="font-size:.78rem;color:var(--muted);min-width:78px">未入力</span>
    </div>
    <div style="display:flex;gap:.5rem;flex-wrap:wrap">
      <button type="button" class="btn btn-secondary btn-sm" onclick="generateStrongPasswordFor('pw-checker')">🎲 強力なパスワードを生成</button>
      <button type="button" class="btn btn-secondary btn-sm" onclick="copyPasswordValue('pw-checker')">📋 現在のPWをコピー</button>
    </div>
  </div>
  <?php if ($hasAny2fa): ?>
  <button class="btn btn-primary btn-sm"
          onclick="openReauthModal('password_change','','🔐 パスワード変更の認証','パスワード変更のために認証してください。',<?= jse($hasPasskey) ?>)">
    🔑 パスワードを変更する
  </button>
  <?php else: ?>
  <div style="font-size:.82rem;color:var(--muted)">
    パスワード変更には2段階認証（TOTP）またはパスキーの設定が必要です。
  </div>
  <?php endif; ?>

  <?php if ($reauthDone === 'password_change' && Security::reauthValid('password_change')): ?>
  <div style="margin-top:.9rem;background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.3);border-radius:8px;padding:.85rem">
    <p style="font-size:.82rem;font-weight:600;color:var(--income);margin-bottom:.6rem">✅ 認証完了 — 新しいパスワードを設定してください</p>
    <form method="POST" action="<?= h($base) ?>index.php?page=settings">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="change_password">
      <div class="form-group">
        <label>現在のパスワード</label>
        <input type="password" name="current_password" required autocomplete="current-password">
      </div>
      <div class="form-group">
        <label>新しいパスワード（8文字以上・1024バイトまで）</label>
        <div style="display:flex;gap:.45rem;align-items:center;max-width:460px">
          <input type="password" name="new_password" id="new-password" required minlength="8" autocomplete="new-password">
          <button type="button" class="btn btn-secondary btn-sm" onclick="togglePw('new-password', this)">表示</button>
        </div>
      </div>
      <div style="display:flex;align-items:center;gap:.5rem;margin:-.2rem 0 .6rem;max-width:360px">
        <div style="flex:1;height:8px;background:var(--surface);border:1px solid var(--border);border-radius:99px;overflow:hidden">
          <div id="new-password-meter" style="height:100%;width:0%;background:var(--danger);transition:width .15s"></div>
        </div>
        <span id="new-password-label" style="font-size:.78rem;color:var(--muted);min-width:78px">未入力</span>
      </div>
      <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:.7rem">
        <button type="button" class="btn btn-secondary btn-sm" onclick="generateStrongPasswordFor('new-password')">🎲 強力なパスワードを生成</button>
        <button type="button" class="btn btn-secondary btn-sm" onclick="copyPasswordValue('new-password')">📋 現在のPWをコピー</button>
      </div>
      <div class="form-group">
        <label>新しいパスワード（確認）</label>
        <div style="display:flex;gap:.45rem;align-items:center;max-width:460px">
          <input type="password" name="new_password_confirm" id="new-password-confirm" required minlength="8" autocomplete="new-password">
          <button type="button" class="btn btn-secondary btn-sm" onclick="togglePw('new-password-confirm', this)">表示</button>
        </div>
      </div>
      <div class="flex gap-sm">
        <button type="submit" class="btn btn-primary btn-sm">保存する</button>
        <a href="<?= h($base) ?>index.php?page=settings" class="btn btn-secondary btn-sm">キャンセル</a>
      </div>
    </form>
  </div>
  <?php endif; ?>
</div>

<!-- 2FA TOTP -->
<div class="settings-section">
  <h3>🔐 2段階認証（認証アプリ TOTP）</h3>

<?php if ($showBackup && !empty($backupCodes)): ?>
  <div style="background:rgba(251,191,36,.1);border:1px solid rgba(251,191,36,.3);border-radius:10px;padding:1rem;margin-bottom:1rem">
    <p style="font-size:.875rem;font-weight:600;color:#d97706;margin-bottom:.6rem">✅ 2段階認証が有効になりました</p>
    <p style="font-size:.8rem;color:var(--muted);margin-bottom:.8rem">
      ⚠️ 以下のバックアップコードを安全な場所に保存してください。<strong style="color:var(--text)">このページを離れると二度と表示されません。</strong>
    </p>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:.4rem;margin-bottom:.8rem">
      <?php foreach ($backupCodes as $code): ?>
      <code style="background:var(--surface2);border:1px solid var(--border);border-radius:6px;
                   padding:.3rem .6rem;font-family:'DM Mono',monospace;font-size:.88rem;text-align:center;
                   letter-spacing:.1em"><?= h($code) ?></code>
      <?php endforeach; ?>
    </div>
    <div style="display:flex;gap:.5rem;flex-wrap:wrap">
      <button onclick="copyBkCodes()" class="btn btn-secondary btn-sm">📋 コピー</button>
      <button onclick="dlBkCodes()" class="btn btn-secondary btn-sm">⬇️ ダウンロード</button>
    </div>
  </div>
  <script>
  const _bkCodes = <?= jse($backupCodes) ?>;
  const _bkUser  = <?= jse($username) ?>;
  function copyBkCodes(){
    kkCopyText(_bkCodes.join('\n'), 'バックアップコードをコピーしました。');
  }
  function dlBkCodes(){
    const txt = 'お小遣い帳 バックアップコード\nユーザー: '+_bkUser+
                '\n生成日時: '+new Date().toLocaleString('ja-JP')+
                '\n\n'+_bkCodes.join('\n')+
                '\n\n※ 各コードは1回のみ使用できます。大切に保管してください。';
    const blob = new Blob([txt], {type:'text/plain;charset=utf-8'});
    const url  = URL.createObjectURL(blob);
    const a    = document.createElement('a');
    a.href     = url;
    a.download = 'okodukai-'+_bkUser.replace(/[^A-Za-z0-9_\-]/g,'_')+'-backupcode.txt';
    document.body.appendChild(a); a.click();
    document.body.removeChild(a); URL.revokeObjectURL(url);
  }
  </script>

<?php elseif ($totpSetup && $totpSecret): ?>
  <p style="font-size:.85rem;color:var(--muted);margin-bottom:.85rem">
    <strong>Step 1:</strong> 認証アプリ（Google Authenticator / Authy など）でQRコードをスキャン
  </p>

  <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js" integrity="sha384-3zSEDfvllQohrq0PHL1fOXJuC/jSOO34H46t6UQfobFOmxE5BpjjaIJY5F2/bMnU" crossorigin="anonymous"></script>
  <!-- QRコード（クライアント側で描画・外部API送信なし） -->
  <div id="qr-section" style="text-align:center;margin-bottom:.85rem">
    <div id="qr-totp" style="display:inline-block;background:#fff;padding:8px;border-radius:8px"></div>
  </div>

  <!-- 「QRが読めない場合は」折りたたみ -->
  <div style="margin-bottom:.85rem">
    <button type="button" class="btn btn-secondary btn-sm" onclick="toggleManual(this)">
      📱 QRコードが読めない場合は ▼
    </button>
    <div id="manual-info" style="display:none;margin-top:.65rem;background:var(--surface2);border:1px solid var(--border);border-radius:8px;padding:.85rem">
      <p style="font-size:.75rem;color:var(--muted);margin-bottom:.6rem;font-weight:600">認証アプリに手動で入力する情報</p>
      <?php foreach (['発行者' => TOTP::ISSUER, 'アカウント' => $username, 'シークレット' => $totpSecret, '種類' => 'TOTP', 'アルゴリズム' => 'SHA-1', '桁数' => '6', '期間' => '30秒'] as $label => $val): ?>
      <div style="display:flex;gap:.5rem;align-items:baseline;flex-wrap:wrap;margin-bottom:.3rem">
        <span style="font-size:.72rem;color:var(--muted);width:72px;flex-shrink:0"><?= h($label) ?></span>
        <code style="font-family:'DM Mono',monospace;font-size:.82rem;color:var(--accent);word-break:break-all;user-select:all"><?= h($val) ?></code>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <script>
  try {
    new QRCode(document.getElementById('qr-totp'), {
      text: <?= jse(TOTP::getOtpauthUri($username, $totpSecret)) ?>,
      width: 200, height: 200, correctLevel: QRCode.CorrectLevel.M
    });
  } catch (e) {
    // QRライブラリが読めない場合は手動入力情報を開いておく
    const qs = document.getElementById('qr-section'); if (qs) qs.style.display = 'none';
    const mi = document.getElementById('manual-info'); if (mi) mi.style.display = '';
  }
  function toggleManual(btn){
    const el = document.getElementById('manual-info');
    const open = el.style.display !== 'none';
    el.style.display = open ? 'none' : '';
    btn.textContent = open ? '📱 QRコードが読めない場合は ▼' : '📱 QRコードが読めない場合は ▲';
  }
  </script>

  <p style="font-size:.85rem;color:var(--muted);margin-bottom:.75rem"><strong>Step 2:</strong> アプリの6桁コードを入力して有効化</p>
  <p style="font-size:.75rem;color:var(--muted);margin:-.4rem 0 .6rem">※ 直前に認証で使用したコードは再利用できません。その場合は次のコードをお試しください。</p>
  <form method="POST" action="<?= h($base) ?>index.php?page=settings">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="verify_totp">
    <div class="form-group">
      <input type="text" name="code" required maxlength="6" pattern="[0-9]{6}" inputmode="numeric"
             autocomplete="one-time-code" autofocus placeholder="000000"
             style="font-family:'DM Mono',monospace;font-size:1.4rem;text-align:center;letter-spacing:.3em;padding:.65rem">
    </div>
    <div class="flex gap-sm">
      <button type="submit" class="btn btn-primary">有効化</button>
    </div>
  </form>
  <form method="POST" action="<?= h($base) ?>index.php?page=settings" style="margin-top:.5rem">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="cancel_totp_setup">
    <button type="submit" class="btn btn-secondary btn-sm">キャンセル</button>
  </form>

<?php elseif ($has2fa || $totpBroken): ?>
  <div style="display:flex;align-items:center;gap:.75rem;margin-bottom:.85rem">
    <?php if ($totpBroken): ?>
    <span style="color:var(--danger);font-size:.9rem;font-weight:600">⚠️ 2段階認証データを読み取れません。再設定または無効化してください。</span>
    <?php else: ?>
    <span style="color:var(--income);font-size:.9rem;font-weight:600">✅ 有効</span>
    <?php endif; ?>
  </div>
  <form method="POST" action="<?= h($base) ?>index.php?page=settings"
        onsubmit="return confirm('TOTP（認証アプリ）を無効にしますか？パスキーは残りますが、バックアップコードは無効になります。')">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="disable_totp">
    <button type="submit" class="btn btn-danger btn-sm">TOTP（認証アプリ）を無効にする</button>
  </form>
  <form method="POST" action="<?= h($base) ?>index.php?page=settings" style="margin-top:.6rem">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="setup_totp">
    <button type="submit" class="btn btn-secondary btn-sm">2段階認証を再設定する (再認証)</button>
  </form>
  <form method="POST" action="<?= h($base) ?>index.php?page=settings" style="margin-top:.6rem"
        onsubmit="return confirm('バックアップコードを再生成しますか？古いコードは使えなくなります。')">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="regenerate_backup_codes">
    <button type="submit" class="btn btn-secondary btn-sm">🔁 バックアップコードを再生成 (再認証)</button>
  </form>

<?php else: ?>
  <p style="font-size:.85rem;color:var(--muted);margin-bottom:.85rem">
    Google Authenticator・Authy などのTOTPアプリで2段階認証を設定できます。
  </p>
  <form method="POST" action="<?= h($base) ?>index.php?page=settings">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="setup_totp">
    <div class="form-group">
      <label>現在のパスワード</label>
      <input type="password" name="current_password" required autocomplete="current-password" style="max-width:280px">
    </div>
    <button type="submit" class="btn btn-primary btn-sm">2段階認証を設定する</button>
  </form>
<?php endif; ?>
</div>

<!-- パスキー -->
<div class="settings-section">
  <h3>🔑 パスキー（生体認証・PIN）</h3>
  <p style="font-size:.82rem;color:var(--muted);margin-bottom:.85rem">
    ログイン時の2段階認証として、TOTPの代わりにパスキー（指紋・顔・PIN）を使用できます。
  </p>
  <?php if (!empty($passkeys)): ?>
  <div style="margin-bottom:.85rem">
    <?php foreach ($passkeys as $pk): ?>
    <div style="display:flex;align-items:center;justify-content:space-between;padding:.5rem 0;border-bottom:1px solid var(--border);gap:.5rem;flex-wrap:wrap">
      <div>
        <div style="font-size:.875rem">🔑 <?= h($pk['device_name']) ?></div>
        <div style="font-size:.72rem;color:var(--muted)">
          登録: <?= h($pk['created_at'] ? date('Y/m/d', strtotime($pk['created_at'])) : '-') ?>
          <?= $pk['last_used_at'] ? ' / 最終使用: '.h(date('Y/m/d', strtotime($pk['last_used_at']))) : '' ?>
        </div>
      </div>
      <form method="POST" action="<?= h($base) ?>index.php?page=settings" onsubmit="return confirm('削除しますか？')">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="delete_passkey">
        <input type="hidden" name="passkey_id" value="<?= (int)$pk['id'] ?>">
        <button type="submit" class="btn btn-danger btn-sm">削除</button>
      </form>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div class="form-group">
    <label>デバイス名</label>
    <input type="text" id="passkey-device-name" maxlength="50" placeholder="自動取得中..." style="max-width:280px">
  </div>
  <div class="form-group">
    <label>現在のパスワード</label>
    <input type="password" id="passkey-current-password" name="current_password" form="passkey-form"
           required autocomplete="current-password" style="max-width:280px">
  </div>
  <button class="btn btn-primary btn-sm" onclick="registerPasskey()">＋ パスキーを登録</button>
  <div id="passkey-status" style="margin-top:.6rem;font-size:.8rem;color:var(--muted)"></div>
  <form method="POST" action="<?= h($base) ?>index.php?page=settings" id="passkey-form" style="display:none">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="passkey_register_complete">
    <input type="hidden" name="credential_json" id="credential-json">
    <input type="hidden" name="device_name" id="passkey-device-name-hidden">
  </form>
</div>

<!-- 信頼済みデバイス（非推奨） -->
<div class="settings-section">
  <h3>🧩 パスキー非対応デバイス向け（非推奨）</h3>
  <p style="font-size:.8rem;color:var(--muted);margin-bottom:.75rem">
    パスキーが使えない環境向けに、デバイスを記憶して2段階認証をスキップできます。セキュリティ上はパスキー利用を推奨します。
  </p>
  <div style="background:var(--surface2);border:1px solid var(--border);border-radius:8px;padding:.8rem;margin-bottom:.9rem">
    <form method="POST" action="<?= h($base) ?>index.php?page=settings">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="save_trusted_device_enabled">
      <div class="form-group">
        <label>現在のパスワード</label>
        <input type="password" name="current_password" required autocomplete="current-password" style="max-width:280px">
      </div>
      <label style="display:flex;align-items:flex-start;gap:.65rem;cursor:pointer;color:var(--text)">
        <input type="checkbox" name="trusted_device_enabled" value="1" <?= $trustedDeviceEnabled?'checked':'' ?>
               style="width:auto;margin-top:.2rem;flex-shrink:0">
        <div>
          <div style="font-size:.875rem;font-weight:500;margin-bottom:.18rem">信頼済みデバイス機能を有効化</div>
          <div style="font-size:.75rem;color:var(--muted)">有効化中のみ、登録済みデバイスで2段階認証をスキップします</div>
        </div>
      </label>
      <button type="submit" class="btn btn-secondary btn-sm" style="margin-top:.6rem">保存</button>
    </form>
  </div>

  <?php if (!empty($trustedDevices)): ?>
  <div style="margin-bottom:.85rem">
    <?php foreach ($trustedDevices as $td): ?>
    <div style="display:flex;align-items:center;justify-content:space-between;padding:.5rem 0;border-bottom:1px solid var(--border);gap:.5rem;flex-wrap:wrap">
      <div>
        <div style="font-size:.875rem">🖥️ <?= h($td['device_name']) ?></div>
        <div style="font-size:.72rem;color:var(--muted)">
          登録: <?= h($td['created_at'] ? date('Y/m/d', strtotime($td['created_at'])) : '-') ?>
          <?= $td['last_used_at'] ? ' / 最終使用: '.h(date('Y/m/d', strtotime($td['last_used_at']))) : '' ?>
          / 期限: <?= h(date('Y/m/d', strtotime($td['expires_at']))) ?>
        </div>
      </div>
      <form method="POST" action="<?= h($base) ?>index.php?page=settings" onsubmit="return confirm('信頼済みデバイスを削除しますか？')">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="delete_trusted_device">
        <input type="hidden" name="trusted_device_id" value="<?= (int)$td['id'] ?>">
        <button type="submit" class="btn btn-danger btn-sm">削除</button>
      </form>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <form method="POST" action="<?= h($base) ?>index.php?page=settings">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="register_trusted_device">
    <div class="form-group">
      <label>デバイス名</label>
      <input type="text" name="trusted_device_name" id="trusted-device-name" maxlength="80" placeholder="自動取得中..." style="max-width:320px" required>
    </div>
    <div class="form-group">
      <label>現在のパスワード</label>
      <input type="password" name="current_password" required autocomplete="current-password" style="max-width:280px">
    </div>
    <button type="submit" class="btn btn-secondary btn-sm">＋ このデバイスを登録</button>
  </form>
</div>

<!-- データエクスポート -->
<div class="settings-section">
  <h3>📤 データエクスポート</h3>
  <?php if ($walletReadError): ?>
  <div class="flash flash-error" style="margin-bottom:.75rem">
    一部のウォレットを復号できませんでした。ウォレット別エクスポートの一覧に表示されない場合があります。
  </div>
  <?php endif; ?>
  <p style="font-size:.8rem;color:var(--muted);margin-bottom:.75rem"></p>
  <div style="display:flex;flex-direction:column;gap:1rem">
    <!-- ウォレット別 -->
    <div>
      <p style="font-size:.8rem;color:var(--muted);margin-bottom:.55rem">ウォレット別取引履歴</p>
      <div style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:flex-end">
        <div style="flex:1;min-width:160px">
          <select id="export-wallet-select">
            <option value="">ウォレットを選択</option>
            <?php foreach ($wallets as $w): ?>
            <option value="<?= (int)$w['id'] ?>"><?= walletTypeIcon($w['type']) ?> <?= h($w['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php if ($hasAny2fa): ?>
        <button class="btn btn-secondary btn-sm" onclick="startExportWallet()">📥 CSVダウンロード</button>
        <?php else: ?>
        <span style="font-size:.78rem;color:var(--muted)">エクスポートには2段階認証またはパスキーが必要です。</span>
        <?php endif; ?>
      </div>
    </div>
    <!-- 期間指定 -->
    <div>
      <p style="font-size:.8rem;color:var(--muted);margin-bottom:.55rem">期間指定</p>
      <div style="display:flex;gap:.6rem;flex-wrap:wrap;align-items:flex-end">
        <div>
          <label style="font-size:.75rem;display:block;margin-bottom:.25rem">開始日</label>
          <div class="date-input-wrap">
            <input class="date-display" id="exp-from-disp" type="text" placeholder="yyyy/mm/dd" autocomplete="off" maxlength="10" style="width:140px">
            <input class="date-hidden" id="exp-from-val" type="hidden">
            <button type="button" class="date-cal-btn">📅</button>
          </div>
        </div>
        <div>
          <label style="font-size:.75rem;display:block;margin-bottom:.25rem">終了日</label>
          <div class="date-input-wrap">
            <input class="date-display" id="exp-to-disp" type="text" placeholder="yyyy/mm/dd" autocomplete="off" maxlength="10" style="width:140px">
            <input class="date-hidden" id="exp-to-val" type="hidden">
            <button type="button" class="date-cal-btn">📅</button>
          </div>
        </div>
        <?php if ($hasAny2fa): ?>
        <button class="btn btn-secondary btn-sm" style="align-self:flex-end" onclick="startExportPeriod()">📥 CSVダウンロード</button>
        <?php else: ?>
        <span style="font-size:.78rem;color:var(--muted)">エクスポートには2段階認証またはパスキーが必要です。</span>
        <?php endif; ?>
      </div>
    </div>
    <!-- バックアップ -->
    <div>
      <p style="font-size:.8rem;color:var(--muted);margin-bottom:.55rem">家計簿データのバックアップ（パスワード付きZIP）</p>
      <?php if (!empty($backupPw)): ?>
      <div style="background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.3);border-radius:8px;padding:.85rem;margin-bottom:.75rem">
        <p style="font-size:.82rem;font-weight:600;color:var(--income);margin-bottom:.55rem">✅ 認証完了 — バックアップの準備ができました</p>
        <p style="font-size:.8rem;color:var(--muted);margin-bottom:.55rem">以下のパスワードでZIPを保護します。メモしてください。</p>
        <div style="display:flex;gap:.5rem;align-items:center;margin-bottom:.75rem;flex-wrap:wrap">
          <code style="font-family:'DM Mono',monospace;font-size:1.05rem;letter-spacing:.1em;background:var(--surface2);padding:.35rem .7rem;border-radius:6px;border:1px solid var(--border)"><?= h($backupPw) ?></code>
          <button class="btn btn-secondary btn-sm" data-copy="<?= h(jse($backupPw)) ?>">📋 コピー</button>
          <form method="POST" action="<?= h($base) ?>index.php?page=settings" style="display:inline">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="backup_pw_download">
            <button type="submit" class="btn btn-secondary btn-sm">⬇️ PW.txt</button>
          </form>
        </div>
        <form method="POST" action="<?= h($base) ?>index.php?page=settings">
          <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
          <input type="hidden" name="action" value="backup_download">
          <button type="submit" class="btn btn-primary btn-sm">📦 バックアップZIPをダウンロード</button>
        </form>
      </div>
      <?php elseif ($hasAny2fa): ?>
      <button class="btn btn-secondary btn-sm"
              onclick="openReauthModal('backup_full','','🔐 バックアップの認証','バックアップを開始するために認証してください。',<?= jse($hasPasskey) ?>)">
        📦 バックアップZIPを作成
      </button>
      <?php else: ?>
      <div style="font-size:.82rem;color:var(--muted)">バックアップには2段階認証（TOTP）またはパスキーの設定が必要です。</div>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- インポート -->
<div class="settings-section">
  <h3>📥 データインポート</h3>
  <p style="font-size:.8rem;color:var(--muted);margin-bottom:.75rem">
    バックアップZIP内の <code style="font-size:.8rem">transactions.csv</code> またはエクスポートしたCSVを読み込みます。認証が必要です。
  </p>
  <?php if ($importReady): ?>
  <!-- 認証済み: 実行ボタン -->
  <div style="background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.3);border-radius:8px;padding:.85rem;margin-bottom:.75rem">
    <p style="font-size:.82rem;font-weight:600;color:var(--income);margin-bottom:.55rem">✅ 認証完了 — インポートの準備ができました</p>
    <p style="font-size:.8rem;color:var(--muted);margin-bottom:.55rem">対象ファイル: <strong style="color:var(--text)"><?= h($_SESSION['import_tmp_name'] ?? '') ?></strong></p>
    <form method="POST" action="<?= h($base) ?>index.php?page=settings">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <div style="display:flex;gap:.5rem;flex-wrap:wrap">
        <button type="submit" name="action" value="import_csv" class="btn btn-primary btn-sm"
                onclick="return confirm('CSVをインポートしますか？')">インポート実行</button>
        <button type="submit" name="action" value="cancel_import" formnovalidate class="btn btn-secondary btn-sm">キャンセル</button>
      </div>
    </form>
  </div>
  <?php elseif ($hasAny2fa): ?>
  <?php if (Security::reauthValid('import')): ?>
  <!-- 再認証済み: ファイルを選択してアップロード -->
  <form method="POST" action="<?= h($base) ?>index.php?page=settings" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="import_upload">
    <div class="form-group">
      <label>CSVファイルを選択</label>
      <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
        <label style="display:inline-flex;align-items:center;gap:.4rem;padding:.5rem .9rem;
                      background:var(--surface2);border:1px solid var(--border);border-radius:8px;
                      cursor:pointer;font-size:.875rem;color:var(--text);margin:0;transition:border-color .15s"
               onmouseover="this.style.borderColor='var(--accent)'" onmouseout="this.style.borderColor='var(--border)'">
          📂 ファイルを選択
          <input type="file" name="csv_file" accept=".csv" required style="display:none"
                 onchange="document.getElementById('csv-fname').textContent=this.files[0]?.name||'選択なし'">
        </label>
        <span id="csv-fname" style="font-size:.82rem;color:var(--muted)">選択なし</span>
      </div>
    </div>
    <button type="submit" class="btn btn-primary btn-sm">アップロードする</button>
  </form>
  <?php else: ?>
  <!-- 先に再認証してからアップロード -->
  <button class="btn btn-primary btn-sm"
          onclick="openReauthModal('import','','🔐 インポートの認証','CSVをインポートするために認証してください。',<?= jse($hasPasskey) ?>)">
    🔐 認証してファイルを選択
  </button>
  <?php endif; ?>
  <?php else: ?>
  <div style="font-size:.82rem;color:var(--muted)">インポートには2段階認証（TOTP）またはパスキーの設定が必要です。</div>
  <?php endif; ?>
</div>

<!-- 家計簿データ削除（共通認証フロー） -->
<div class="settings-section danger-zone">
  <h3 style="color:var(--danger)">🗑️ 家計簿データ削除</h3>
  <p style="font-size:.8rem;color:var(--muted);margin-bottom:.75rem">
    取引・ウォレット・カテゴリを含む<strong style="color:var(--danger)">家計簿データ</strong>を削除します（2段階認証・パスキー・設定は残ります）。元に戻せません。
  </p>
  <?php if ($reauthDone === 'delete_all' && Security::reauthValid('delete_all')): ?>
  <div style="background:rgba(248,113,113,.1);border:1px solid rgba(248,113,113,.3);border-radius:8px;padding:.85rem">
    <p style="font-size:.85rem;color:var(--danger);font-weight:600;margin-bottom:.65rem">⚠️ 認証完了 — 最終確認</p>
    <form method="POST" action="<?= h($base) ?>index.php?page=settings"
          onsubmit="return confirm('本当に家計簿データを削除しますか？')">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="delete_all_confirmed">
      <div class="form-group">
        <label>確認のため <strong>DELETE</strong> と入力</label>
        <input type="text" name="confirm_text" required placeholder="DELETE" style="max-width:180px">
      </div>
      <div class="flex gap-sm">
        <button type="submit" class="btn btn-danger">家計簿データを削除する</button>
        <a href="<?= h($base) ?>index.php?page=settings" class="btn btn-secondary">キャンセル</a>
      </div>
    </form>
  </div>
  <?php elseif ($hasAny2fa): ?>
  <button class="btn btn-danger btn-sm"
          onclick="openReauthModal('delete_all','','🔐 家計簿データ削除の認証','家計簿データを削除するために認証してください。',<?= jse($hasPasskey) ?>)">
    🗑️ 家計簿データを削除する
  </button>
  <?php else: ?>
  <div style="font-size:.82rem;color:var(--muted)">
    家計簿データ削除には2段階認証（TOTP）またはパスキーの設定が必要です。
    <a href="<?= h($base) ?>index.php?page=settings" style="color:var(--accent)">設定する</a>
  </div>
  <?php endif; ?>
</div>

<div style="text-align:center;color:var(--muted);font-size:.76rem;margin-top:1.2rem;opacity:.9">
  現在のバージョン: v<?= h(APP_VERSION) ?>
</div>

<script>
const _pkRegisterChallenge = <?= jse($pkRegisterChallenge) ?>;

function togglePw(id, btn){
  const el = document.getElementById(id);
  if (!el) return;
  el.type = (el.type === 'password') ? 'text' : 'password';
  if (btn) btn.textContent = (el.type === 'password') ? '表示' : '非表示';
}

function evaluatePasswordStrength(pw){
  let score = 0;
  if (!pw) return {score:0,label:'未入力',color:'var(--muted)'};
  if (pw.length >= 8) score++;
  if (pw.length >= 12) score++;
  if (/[a-z]/.test(pw) && /[A-Z]/.test(pw)) score++;
  if (/\d/.test(pw)) score++;
  if (/[^A-Za-z0-9]/.test(pw)) score++;
  const pct = Math.min(100, score * 20);
  if (pct >= 80) return {score:pct,label:'強い',color:'var(--income)'};
  if (pct >= 60) return {score:pct,label:'普通',color:'#f59e0b'};
  return {score:pct,label:'弱い',color:'var(--danger)'};
}

function bindPasswordStrength(inputId, meterId, labelId){
  const inp = document.getElementById(inputId);
  const meter = document.getElementById(meterId);
  const label = document.getElementById(labelId);
  if (!inp || !meter || !label) return;
  const apply = ()=>{
    const r = evaluatePasswordStrength(inp.value || '');
    meter.style.width = `${r.score}%`;
    meter.style.background = r.color;
    label.textContent = r.label;
    label.style.color = r.color;
  };
  inp.addEventListener('input', apply);
  apply();
}

function generateStrongPasswordFor(inputId){
  const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*()-_=+[]{}';
  const limit = 256 - (256 % chars.length); // 剰余バイアスを避ける（棄却サンプリング）
  let out = '';
  const inp = document.getElementById(inputId);
  if (!inp) return;
  if (window.crypto?.getRandomValues) {
    while (out.length < 20) {
      const bytes = new Uint8Array(32);
      crypto.getRandomValues(bytes);
      for (const b of bytes) {
        if (b < limit) {
          out += chars[b % chars.length];
          if (out.length >= 20) break;
        }
      }
    }
  } else {
    alert('このブラウザでは安全な乱数を利用できないため、パスワードを生成できません。');
    return;
  }
  inp.value = out;
  inp.dispatchEvent(new Event('input'));
  inp.focus();
  inp.select();
}

function copyPasswordValue(inputId){
  const inp = document.getElementById(inputId);
  if (!inp || !inp.value) { alert('コピーするパスワードがありません。'); return; }
  kkCopyText(inp.value, 'パスワードをコピーしました。');
}

bindPasswordStrength('pw-checker', 'pw-checker-meter', 'pw-checker-label');
bindPasswordStrength('new-password', 'new-password-meter', 'new-password-label');

// data-copy 属性のワンクリックコピー（バックアップパスワード用）
document.querySelectorAll('[data-copy]').forEach(el=>{
  el.addEventListener('click', ()=>{
    try { kkCopyText(JSON.parse(el.dataset.copy)); } catch (e) { alert('コピーできませんでした。'); }
  });
});

// テーマ：クリックで即時保存・適用
const THEME_NAMES = {system:'システム連動', dark:'ダーク', light:'ライト'};
document.querySelectorAll('#theme-radios .theme-radio-label').forEach(lbl=>{
  const r = lbl.querySelector('input');
  function upd(){ lbl.style.borderColor=r.checked?'var(--accent)':''; lbl.style.color=r.checked?'var(--accent)':''; }
  upd();
  r.addEventListener('change', async ()=>{
    document.querySelectorAll('#theme-radios .theme-radio-label').forEach(l=>{
      const ri=l.querySelector('input');
      l.style.borderColor=ri.checked?'var(--accent)':''; l.style.color=ri.checked?'var(--accent)':'';
    });
    applyTheme(r.value, true);
    const st = document.getElementById('theme-save-status');
    st.textContent = '保存中...'; st.style.color = 'var(--muted)';
    try {
      const fd = new FormData();
      fd.append('csrf_token', <?= jse($_SESSION['csrf_token'] ?? '') ?>);
      fd.append('action', 'save_theme');
      fd.append('theme', r.value);
      const res = await fetch(<?= jse($base.'index.php?page=settings') ?>, {
        method:'POST', body:fd, headers:{'X-Requested-With':'XMLHttpRequest'}, credentials:'same-origin'
      });
      const json = await res.json();
      if (json.ok) {
        const msg = `${THEME_NAMES[r.value]||r.value}：保存しました`;
        st.textContent = msg; st.style.color = 'var(--income)';
        // sessionStorageに保存（タブ内ナビゲーション中は維持、タブ閉じで消える）
        try { sessionStorage.setItem('kk_theme_saved', msg); } catch (e) {}
      } else {
        st.textContent = '保存に失敗しました'; st.style.color = 'var(--danger)';
        try { sessionStorage.removeItem('kk_theme_saved'); } catch (e) {}
      }
    } catch(e) {
      st.textContent = '保存に失敗しました'; st.style.color = 'var(--danger)';
    }
  });
});
// ページ読み込み時にsessionStorageのメッセージを復元（タブ内遷移で設定画面に戻った時）
(function(){
  let msg = null; try { msg = sessionStorage.getItem('kk_theme_saved'); } catch (e) {}
  if (msg) {
    const st = document.getElementById('theme-save-status');
    if (st) { st.textContent = msg; st.style.color = 'var(--income)'; }
  }
})();

// デバイス名自動取得（OS名だけでなく機種名を優先）
(async function(){
  const passkeyInp = document.getElementById('passkey-device-name');
  const trustedInp = document.getElementById('trusted-device-name');
  if (!passkeyInp && !trustedInp) return;

  const ua = navigator.userAgent || '';
  let os = '';
  if      (/iPhone/.test(ua))    os='iPhone';
  else if (/iPad/.test(ua))      os='iPad';
  else if (/Android/.test(ua))   os='Android';
  else if (/Macintosh/.test(ua)) os='Mac';
  else if (/Windows/.test(ua))   os='Windows';
  else if (/Linux/.test(ua))     os='Linux';
  else os='デバイス';

  let model = '';
  try {
    if (navigator.userAgentData?.getHighEntropyValues) {
      const v = await navigator.userAgentData.getHighEntropyValues(['model','platform']);
      model = (v.model || '').trim();
      if (!os && v.platform) os = v.platform;
    }
  } catch (e) {}

  // Android等で userAgentData model が空の場合、UAから簡易推定
  if (!model) {
    const m = ua.match(/Android\s[\d.]+;\s*([^;)]+)[;)]/i);
    if (m && m[1]) model = m[1].trim();
  }
  const name = model ? `${model} (${os})` : os;
  if (passkeyInp && !passkeyInp.value) passkeyInp.value = name;
  if (trustedInp && !trustedInp.value) trustedInp.value = name;
})();

// パスキー登録（Firefox+Android対応版）
async function registerPasskey(){
  const st = document.getElementById('passkey-status');
  if (!window.PublicKeyCredential) {
    st.textContent = 'このブラウザはパスキーに対応していません。'; st.style.color = 'var(--danger)'; return;
  }
  st.textContent = '登録中...'; st.style.color = 'var(--muted)';
  try {
    const uid  = new Uint8Array(<?= jse(array_values(unpack('C*', pack('N', $uid)))) ?>);
    const ch   = _base64AnyToArrayBuffer(_pkRegisterChallenge);
    const rpId = <?= jse(WebAuthn::rpId()) ?>;
    const cred = await navigator.credentials.create({ publicKey: {
      challenge: ch,
      rp: { name: 'お小遣い帳', id: rpId },
      user: {
        id: uid,
        name: <?= jse($username) ?>,
        displayName: <?= jse($username) ?>,
      },
      // alg: -7 (ES256), -257 (RS256) の順で優先（サーバ側で検証できる方式のみ）
      pubKeyCredParams: [
        { type: 'public-key', alg: -7   },
        { type: 'public-key', alg: -257 },
      ],
      authenticatorSelection: {
        userVerification: <?= jse(WebAuthn::requireUv() ? 'required' : 'preferred') ?>,
        // Firefox Android は residentKey: 'required' が通らない場合がある
        residentKey: 'preferred',
        requireResidentKey: false,
        // authenticatorAttachment を指定しない = platform/cross-platform 両対応
      },
      timeout: 120000,
      attestation: 'none',
      // extensions は指定しない（Firefox互換性向上）
    }});

    // 公開鍵の取得（Firefox は getPublicKey() 未対応のためフォールバック）
    let pubKey = '';
    try {
      if (typeof cred.response.getPublicKey === 'function') {
        const pkBuf = cred.response.getPublicKey();
        if (pkBuf) pubKey = _bufToBase64(pkBuf);
      }
    } catch(e) {}
    // getPublicKey が使えなければ attestationObject を代用
    if (!pubKey) {
      try { pubKey = _bufToBase64(cred.response.attestationObject); } catch(e) {}
    }

    const data = {
      id:    cred.id,
      rawId: _bufToBase64(cred.rawId),
      response: {
        publicKey:         pubKey,
        clientDataJSON:    _bufToBase64(cred.response.clientDataJSON),
        attestationObject: _bufToBase64(cred.response.attestationObject),
      },
      type: cred.type,
    };
    document.getElementById('credential-json').value = JSON.stringify(data);
    document.getElementById('passkey-device-name-hidden').value = document.getElementById('passkey-device-name').value;
    document.getElementById('passkey-form').submit();
  } catch(e) {
    const msgs = {
      NotAllowedError:  'キャンセルされました。',
      NotSupportedError:'このデバイスはパスキー登録に対応していません。',
      InvalidStateError:'このデバイスは既に登録されています。',
      SecurityError:    'セキュリティエラー（HTTPSが必要です）。',
      AbortError:       'タイムアウトしました。再度お試しください。',
    };
    st.textContent = msgs[e.name] || ('エラー: ' + (e.message || e.name));
    st.style.color = 'var(--danger)';
  }
}

// ArrayBuffer → Base64 変換（Firefox対応）
// ArrayBuffer → Base64（Firefox Android対応・apply版）
function _bufToBase64(buf) {
  if (!buf) return '';
  const bytes = new Uint8Array(buf instanceof ArrayBuffer ? buf : buf);
  let bin = '';
  const cs = 4096;
  for (let i = 0; i < bytes.length; i += cs)
    bin += String.fromCharCode.apply(null, bytes.subarray(i, i + cs));
  return btoa(bin);
}

// エクスポート起動（ウォレット別）
function startExportWallet(){
  const sel = document.getElementById('export-wallet-select');
  if(!sel||!sel.value){alert('ウォレットを選択してください。');return;}
  const hp = <?= jse($hasPasskey) ?>;
  openReauthModal('backup_wallet','',
    '🔐 エクスポートの認証',
    'ウォレット別CSVをエクスポートするために認証してください。',
    hp, {wallet_id: sel.value});
}

// エクスポート起動（期間別）
function startExportPeriod(){
  const from = document.getElementById('exp-from-val')?.value || '';
  const to   = document.getElementById('exp-to-val')?.value   || '';
  const hp   = <?= jse($hasPasskey) ?>;
  openReauthModal('backup_period','',
    '🔐 エクスポートの認証',
    '期間別CSVをエクスポートするために認証してください。',
    hp, {period_from: from, period_to: to});
}

// reauth_step=auth の場合は自動でモーダルを開く（インポート等で認証が必要な場合）
<?php
$reauthStep    = $_GET['reauth_step'] ?? '';
$reauthPurpose = $_GET['purpose']    ?? $_SESSION['reauth_purpose'] ?? '';
$reauthTitles  = [
  'import'       => ['🔐 インポートの認証',    'CSVをインポートするために認証してください。'],
  'backup_full'  => ['🔐 バックアップの認証',  'バックアップを開始するために認証してください。'],
  'backup_wallet'=> ['🔐 エクスポートの認証', 'ウォレット別CSVをエクスポートするために認証してください。'],
  'backup_period'=> ['🔐 エクスポートの認証', '期間別CSVをエクスポートするために認証してください。'],
  'delete_all'   => ['🔐 家計簿データ削除の認証', '家計簿データを削除するために認証してください。'],
  'password_change' => ['🔐 パスワード変更の認証', 'パスワードを変更するために認証してください。'],
  'delete_wallet'   => ['🔐 ウォレット削除の認証', 'ウォレットを削除するために認証してください。'],
  'settings_change' => ['🔐 設定変更の認証', '設定を変更するために認証してください。'],
];
if ($reauthStep === 'auth' && $reauthPurpose && isset($reauthTitles[$reauthPurpose])):
    [$rtitle, $rdesc] = $reauthTitles[$reauthPurpose];
?>
(function(){
  // DOM構築後にモーダルを自動オープン
  document.addEventListener('DOMContentLoaded', function(){
    openReauthModal(
      <?= jse($reauthPurpose) ?>,
      <?= jse($_SESSION['reauth_extra'] ?? '') ?>,
      <?= jse($rtitle) ?>,
      <?= jse($rdesc) ?>,
      <?= jse($hasPasskey) ?>,
      {
        wallet_id: <?= jse((string)($_SESSION['reauth_export_wallet_id'] ?? '')) ?>,
        period_from: <?= jse((string)($_SESSION['reauth_export_period_from'] ?? '')) ?>,
        period_to: <?= jse((string)($_SESSION['reauth_export_period_to'] ?? '')) ?>
      }
    );
  });
})();
<?php endif; ?>
</script>
