<?php
/**
 * migrate_aad.php
 * ============================================================
 *  旧形式 (AES-256-GCM "base64(iv):base64(tag):base64(ct)" / AAD無し)
 *  → 新形式 ("v2:base64(iv):base64(tag):base64(ct)" + セル単位AAD)
 *
 *  AAD形式: "sec1|テーブル|行ID|フィールド|ユーザーID"
 *  （ includes/encryption.php の Encryption::aad() と同一）
 *
 *  使い方:
 *    1. このファイルを index.php と同じディレクトリに置く
 *    2. ブラウザで migrate_aad.php にアクセス
 *    3. 現在のパスワードを入力 → プログレスバーで移行が進む
 *    4. 完了後、ページから「このファイルを削除」を押して終了
 *
 *  安全設計:
 *    - ログイン中セッション（Auth::check()）+ CSRFトークン必須
 *    - 開始時に現在のパスワードを検証
 *    - 既に v2 形式のセルはスキップ（何度実行しても冪等）
 *    - 各セルは独立して処理（途中で中断しても再実行で続きから）
 *    - 1セルごとに「再暗号化→書込み→再読込→検証」を実施
 *    - アプリ本体 (models.php / auth.php) は旧形式・新形式の
 *      どちらの行も復号できるため、移行はいつでも差し支えない
 * ============================================================
 */

require_once __DIR__ . '/includes/bootstrap.php';

if (!Auth::check()) {
    http_response_code(403);
    echo '<!doctype html><meta charset="UTF-8"><title>403</title>'
        .'<body style="font-family:sans-serif;text-align:center;padding:3rem">'
        .'<h1>ログインが必要です</h1>'
        .'<p>先に index.php からログインし、再度このページを開いてください。</p>'
        .'<p><a href="index.php?page=login">ログインページへ</a></p></body>';
    exit;
}

$uid = (int)$_SESSION['user_id'];
$key = Encryption::getSessionKey();
if ($key === null) {
    http_response_code(500);
    exit('暗号化キーが取得できません。再ログインしてください。');
}

/* ============================================================
 * 移行対象の定義（auth.php::reencryptTableColumn と同一体系）
 * [テーブル, フィールド(key), カラム, NULL許可]
 * ============================================================ */
$SPEC = [
    ['wallets',             'name',         'name_enc',         false],
    ['wallets',             'gift_number',  'gift_number_enc',  true ],
    ['categories',          'name',         'name_enc',         false],
    ['transactions',        'amount',       'amount_enc',       false],
    ['transactions',        'description',  'description_enc',  false],
    ['transactions',        'notes',        'notes_enc',        true ],
    ['user_2fa',            'secret',       'secret_enc',       false],
    ['user_2fa',            'backup_codes', 'backup_codes_enc', true ],
    ['user_passkeys',       'device_name',  'device_name_enc',  true ],
    ['user_trusted_devices','device_name',  'device_name_enc',  true ],
];
const BATCH = 60;

$pdo = Database::getInstance();

/* ---------- AJAXバッチ処理 ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') !== '') {
    header('Content-Type: application/json; charset=UTF-8');

    $step = (string)$_POST['step'];
    // AJAXはJSONで応答するため、CSRF検証もJSONエラーで返す
    if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        echo json_encode(['ok' => false, 'error' => 'CSRFトークンが不正です。']);
        exit;
    }

    // 開始: パスワード確認（セッション認証はあるが、誤操作防止の二重確認）
    if ($step === 'start') {
        if ($uid <= 0 || !Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''))) {
            echo json_encode(['ok' => false, 'error' => 'パスワードが正しくありません。']);
            exit;
        }
        $_SESSION['aad_mig_authorized_at'] = time();
        echo json_encode(['ok' => true]);
        exit;
    }

    // 以降のステップは直近10分以内にパスワード確認済みであること
    if (time() - (int)($_SESSION['aad_mig_authorized_at'] ?? 0) > 600) {
        echo json_encode(['ok' => false, 'error' => '操作がタイムアウトしました。ページを再読み込みしてください。']);
        exit;
    }

    if ($step === 'init') {
        $totals = [];
        foreach ($SPEC as [$tbl, $field, $col, $nullable]) {
            $st = $pdo->prepare(
                "SELECT COUNT(*) FROM {$tbl} WHERE user_id=? AND ({$col} IS NOT NULL AND {$col} <> '' AND {$col} NOT LIKE 'v2:%')"
            );
            $st->execute([$uid]);
            $totals["{$tbl}.{$field}"] = (int)$st->fetchColumn();
        }
        $_SESSION['aad_mig_done'] = [];
        echo json_encode(['ok' => true, 'totals' => $totals]);
        exit;
    }

    if ($step === 'batch') {
        $done     = $_SESSION['aad_mig_done'] ?? [];
        $migrated = 0;
        $errors   = [];
        $complete = true;

        foreach ($SPEC as [$tbl, $field, $col, $nullable]) {
            $k = "{$tbl}.{$field}";
            $off = (int)($done[$k] ?? 0);
            $aadt = static fn(int $rid): string => Encryption::aad($tbl, $rid, $field, $uid);

            $st = $pdo->prepare(
                "SELECT id, {$col} AS enc_val FROM {$tbl}
                 WHERE user_id=? AND ({$col} IS NOT NULL AND {$col} <> '' AND {$col} NOT LIKE 'v2:%')
                 ORDER BY id LIMIT " . BATCH . ' OFFSET ' . $off
            );
            $st->execute([$uid]);
            $rows = $st->fetchAll();
            if ($rows) $complete = false;

            foreach ($rows as $r) {
                $rid = (int)$r['id'];
                $enc = (string)$r['enc_val'];
                try {
                    $plain = Encryption::decryptWithAad($enc, $key, $aadt($rid));
                    if ($plain === null) {
                        throw new RuntimeException('復号失敗');
                    }
                    $newEnc = Encryption::encrypt($plain, $key, $aadt($rid));
                    $pdo->prepare("UPDATE {$tbl} SET {$col}=? WHERE id=? AND user_id=?")
                        ->execute([$newEnc, $rid, $uid]);
                    // 書込み検証（読み戻してAAD照合）
                    $chk = $pdo->prepare("SELECT {$col} AS enc_val FROM {$tbl} WHERE id=? AND user_id=?");
                    $chk->execute([$rid, $uid]);
                    $reEnc = (string)($chk->fetchColumn() ?: '');
                    if ($reEnc !== $newEnc || Encryption::decryptWithAad($reEnc, $key, $aadt($rid)) !== $plain) {
                        throw new RuntimeException('書込み検証失敗');
                    }
                    $migrated++;
                    $off++;
                    $done[$k] = $off;
                } catch (Throwable $e) {
                    // エラー行はスキップして次バッチへ（オフセットは進める）
                    $off++;
                    $done[$k] = $off;
                    $errors[] = "{$k}#{$rid}: " . $e->getMessage();
                    if (count($errors) >= 20) break 2;
                    continue;
                }
            }
        }
        $_SESSION['aad_mig_done'] = $done;

        $totalRemaining = 0;
        foreach ($SPEC as [$tbl, $field, $col, $nullable]) {
            $st = $pdo->prepare(
                "SELECT COUNT(*) FROM {$tbl} WHERE user_id=? AND ({$col} IS NOT NULL AND {$col} <> '' AND {$col} NOT LIKE 'v2:%')"
            );
            $st->execute([$uid]);
            $totalRemaining += (int)$st->fetchColumn();
        }
        echo json_encode([
            'ok'        => true,
            'migrated'  => $migrated,
            'errors'    => $errors,
            'remaining' => $totalRemaining,
            'complete'  => $complete && $totalRemaining === 0,
        ]);
        exit;
    }

    if ($step === 'selfdestruct') {
        $self = __FILE__;
        if (@unlink($self)) {
            echo json_encode(['ok' => true]);
        } else {
            echo json_encode(['ok' => false, 'error' => 'ファイルを削除できませんでした（パーミッション）。手動で削除してください。']);
        }
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => '不明なステップです。']);
    exit;
}

unset($_SESSION['aad_mig_authorized_at']);
?>
<!doctype html>
<html lang="ja" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>AAD移行ツール</title>
<style>
  :root { --bg:#f4f5f7; --card:#fff; --tx:#23262d; --mut:#6b7280; --pri:#2563eb; --ok:#16a34a; --ng:#dc2626; --warn:#b45309; }
  * { box-sizing:border-box; margin:0; }
  body { font-family:"Hiragino Kaku Gothic ProN","Yu Gothic",sans-serif; background:var(--bg); color:var(--tx); padding:2rem; }
  .card { max-width:640px; margin:0 auto; background:var(--card); border-radius:14px; padding:1.6rem; box-shadow:0 4px 16px rgb(0 0 0 / .08); }
  h1 { font-size:1.15rem; margin-bottom:.6rem; }
  p.lead { font-size:.86rem; color:var(--mut); line-height:1.7; margin-bottom:1.2rem; }
  .pw-form input { width:100%; padding:.7rem .8rem; border:1px solid #d6d9e0; border-radius:8px; font-size:.95rem; }
  .pw-form button { margin-top:.7rem; width:100%; padding:.75rem; border:0; border-radius:8px; background:var(--pri); color:#fff; font-size:.95rem; cursor:pointer; }
  .progress-wrap { display:none; margin-top:1.2rem; }
  .bar { height:14px; background:#e5e7eb; border-radius:99px; overflow:hidden; }
  .bar > div { height:100%; width:0; background:linear-gradient(90deg,#2563eb,#3b82f6); transition:width .35s; }
  .stat { display:flex; justify-content:space-between; font-size:.8rem; color:var(--mut); margin-top:.45rem; }
  .errorMsg { color:var(--ng); font-size:.8rem; margin-top:.6rem; display:none; white-space:pre-wrap; max-height:9rem; overflow:auto; }
  .log { margin-top:.8rem; font-family:monospace; font-size:.72rem; color:var(--mut); max-height:7rem; overflow:auto; white-space:pre-wrap; }
  .done-box { display:none; margin-top:1rem; padding:.9rem; border-radius:10px; background:#eafbe7; color:var(--ok); font-size:.9rem; }
  .done-box.err { background:#fdeceb; color:var(--ng); }
  .btn-danger { margin-top:.7rem; width:100%; padding:.7rem; border:0; border-radius:8px; background:var(--ng); color:#fff; cursor:pointer; font-size:.9rem; }
</style>
</head>
<body>
<div class="card">
  <h1>🔐 暗号化データの AAD 移行ツール</h1>
  <p class="lead">
    旧形式（AAD無し）で暗号化されたデータを、改ざん検知が有効な新形式（v2 + セル単位AAD）に移行します。<br>
    何度実行しても安全です（未移行セルのみ処理）。完了後は必ず「このファイルを削除」を実行してください。
  </p>

  <div class="pw-form" id="startBox">
    <input type="password" id="pw" placeholder="現在のパスワード" autocomplete="current-password" required>
    <button id="startBtn">移行を開始する</button>
  </div>

  <div class="progress-wrap" id="progressWrap">
    <div class="bar"><div id="fill"></div></div>
    <div class="stat">
      <span id="countText">0 / 0 セル</span>
      <span id="pctText">0%</span>
    </div>
    <div class="log" id="log"></div>
    <div class="errorMsg" id="errBox"></div>
    <div class="done-box" id="doneBox"></div>
    <button class="btn-danger" id="destructBtn" style="display:none">🗑 この移行スクリプト (migrate_aad.php) をサーバから削除する</button>
  </div>
</div>

<script>
const csrfToken = <?= jse($_SESSION['csrf_token'] ?? '') ?>;
const $ = id => document.getElementById(id);
const log = (m) => { $('log').textContent += m + "\n"; $('log').scrollTop = 1e9; };

async function post(params) {
  const body = new URLSearchParams({ csrf_token: csrfToken, ...params });
  const res = await fetch(location.pathname, { method:'POST', credentials:'same-origin', body });
  return await res.json();
}

let totals = {}; let totalPending = 0;

function updateBar(doneCount, errCount) {
  const total = Math.max(1, totalPending);
  const pct = Math.min(100, Math.round(doneCount / total * 100));
  $('fill').style.width = pct + '%';
  $('pctText').textContent = pct + '%';
  $('countText').textContent = doneCount + ' / ' + total + ' セル' + (errCount ? '（エラー ' + errCount + '）' : '');
}

$('startBtn').onclick = async () => {
  $('startBtn').disabled = true;
  const r = await post({ step:'start', current_password: $('pw').value });
  if (!r.ok) { alert(r.error || 'エラー'); $('startBtn').disabled = false; return; }
  const init = await post({ step:'init' });
  if (!init.ok) { alert('初期化に失敗しました'); return; }
  totals = init.totals;
  totalPending = Object.values(totals).reduce((a,b)=>a+b,0);
  log('移行対象: ' + totalPending + ' セル');
  Object.entries(totals).forEach(([k,v]) => log('  ' + k + ': ' + v + ' 件'));
  if (totalPending === 0) {
    $('startBox').style.display = 'none';
    $('progressWrap').style.display = 'block';
    updateBar(0, 0);
    finish(true, 0);
    return;
  }
  $('startBox').style.display = 'none';
  $('progressWrap').style.display = 'block';
  runBatches(0, 0);
};

async function runBatches(doneSoFar, errTotal) {
  const r = await post({ step:'batch' });
  if (!r.ok) {
    log('\nエラー: ' + (r.error || '不明なエラー'));
    finish(false, doneSoFar, errTotal, r.error);
    return;
  }
  doneSoFar += r.migrated;
  errTotal  += r.errors.length;
  r.errors.forEach(e => log('⚠ ' + e));
  updateBar(doneSoFar, errTotal);
  if (r.complete) { finish(errTotal === 0, doneSoFar, errTotal); return; }
  runBatches(doneSoFar, errTotal);
}

function finish(ok, done, errs, extra) {
  const box = $('doneBox');
  if (ok) {
    box.className = 'done-box';
    box.textContent = '✅ 移行完了: ' + done + ' セルを新形式 (v2 + AAD) に変換しました。';
  } else {
    box.className = 'done-box err';
    box.textContent = '⚠ 一部でエラーがありました（' + errs + ' 件）。再実行すると続行できます。' + (extra ? '\n' + extra : '');
  }
  box.style.display = 'block';
  $('destructBtn').style.display = 'block';
}

$('destructBtn').onclick = async () => {
  if (!confirm('migrate_aad.php をサーバから本当に削除しますか？')) return;
  const r = await post({ step:'selfdestruct' });
  if (r.ok) {
    $('destructBtn').textContent = '✔ 削除しました。ページを再読み込みすると404になります。';
    setTimeout(() => location.href = 'index.php?page=settings', 2500);
  } else {
    alert(r.error || '削除に失敗しました');
  }
};
</script>
</body>
</html>
