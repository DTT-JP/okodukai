<?php
/**
 * 【動作確認専用・一時ファイル】APIキー発行ツール
 *
 * Phase 3 の動作確認のためだけに用意した簡易ページです。
 * ログイン中のセッションを使い、その場で1件だけ APIキーを発行して画面に表示します
 * （画面に出た "sk_live_..." はこの1回しか表示されません。必ずメモしてください）。
 *
 * 【重要】確認が終わったら、このファイル自体をサーバーから削除してください。
 * Phase 5（設定画面）で正式なAPIキー管理UIを実装した後は不要になります。
 */
require_once __DIR__ . '/includes/bootstrap.php';
Auth::requireLogin();

$result = null;
$error  = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    try {
        $keyName     = trim($_POST['key_name'] ?? 'テスト用キー');
        $permissions = ($_POST['permissions'] ?? 'readonly') === 'readwrite' ? 'readwrite' : 'readonly';
        $model  = new ApiKeyModel();
        $result = $model->create((int)$_SESSION['user_id'], $keyName !== '' ? $keyName : 'テスト用キー', $permissions, Encryption::getSessionKey());
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<title>APIキー発行（動作確認用・一時ツール）</title>
<style>
  body { font-family: sans-serif; max-width: 640px; margin: 40px auto; padding: 0 16px; line-height: 1.7; }
  .warn { background: #fff3cd; border: 1px solid #ffe08a; padding: 12px; border-radius: 6px; }
  .key  { background: #eef; border: 1px solid #99c; padding: 12px; border-radius: 6px; word-break: break-all; font-family: monospace; }
  label { display:block; margin-top: 12px; }
  input, select { padding: 6px; width: 100%; box-sizing: border-box; }
  button { margin-top: 16px; padding: 8px 16px; }
</style>
</head>
<body>
<h1>APIキー発行（動作確認用・一時ツール）</h1>
<p class="warn">これは Phase 3 の動作確認のための一時ページです。確認が終わったら <code>api_key_test.php</code> をサーバーから削除してください。</p>

<?php if ($error): ?>
  <p style="color:red;">エラー: <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>

<?php if ($result): ?>
  <h2>発行結果</h2>
  <p>この API キーはこの画面にしか表示されません。コピーして安全な場所に保存してください。</p>
  <div class="key"><?= htmlspecialchars($result['api_key'], ENT_QUOTES, 'UTF-8') ?></div>
  <p>動作確認例（curl）:</p>
  <pre>curl -H "x-api-key: <?= htmlspecialchars($result['api_key'], ENT_QUOTES, 'UTF-8') ?>" <?= htmlspecialchars((defined('APP_BASE_URL') ? APP_BASE_URL : 'https://example.com/'), ENT_QUOTES, 'UTF-8') ?>api/v1/wallets</pre>
<?php endif; ?>

<form method="post">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
  <label>キー名
    <input type="text" name="key_name" value="動作確認用" required>
  </label>
  <label>権限
    <select name="permissions">
      <option value="readonly">readonly（参照のみ）</option>
      <option value="readwrite">readwrite（作成・更新も可）</option>
    </select>
  </label>
  <button type="submit">発行する</button>
</form>
</body>
</html>
