<?php
/**
 * お小遣い帳アプリ — バックエンド REST/JSON API エントリポイント
 * HTML描画・CSS・JSを一切含まない純粋な API サーバ。
 * 暗号化（AES-256-GCM + AAD）・認証（Argon2id / 2FA / パスキー / 信頼済みデバイス）・
 * レート制限・CSRF・ユーザー単位書込ロックは従来と完全に同一。
 */

define('OKODUKAI_API_MODE', true);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/webauthn.php';
require_once __DIR__ . '/includes/migration.php';
require_once __DIR__ . '/includes/device_session.php';

/** JSON応答して終了 */
function jsonOut(array $data, int $status = 200): never {
    while (ob_get_level() > 0) @ob_end_clean();
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, private');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** JSON入力を安全に文字列へ（配列・オブジェクトは空文字。ネスト配列による500を防ぐ） */
function jsonStr(mixed $v): string {
    if (is_string($v)) return $v;
    if (is_int($v) || is_float($v)) return (string)$v;
    return '';
}

/** パスワード検証失敗時のメッセージ（レート制限中は別メッセージ） */
function pwFailMessage(): string {
    return Auth::$lastVerifyBlocked
        ? '試行回数が多すぎます。しばらく経ってから再度お試しください。'
        : '現在のパスワードが正しくありません。';
}

/** 現在の認証状態と共通ブートストラップ情報を返す */
function buildSessionPayload(): array {
    $isAuthed   = Auth::check();
    $is2fa      = Auth::isPending2FA();
    $isMigrate  = Auth::isPendingMigration();
    $authState  = $isAuthed ? 'authenticated' : ($is2fa ? '2fa' : ($isMigrate ? 'migrate' : 'login'));
    $uid        = $isAuthed ? (int)($_SESSION['user_id'] ?? 0) : 0;

    $reauthPasskeyIds = [];
    $reauthHasTotp    = false;
    $totpError        = false;
    if ($isAuthed && $uid > 0) {
        $tfm = new TwoFAModel();
        try {
            $reauthPasskeyIds = array_values($tfm->getCredentialIds($uid));
        } catch (Throwable $e) {
            $reauthPasskeyIds = [];
        }
        try {
            $t = $tfm->getTOTP($uid);
            $reauthHasTotp = (bool)($t && $t['enabled']);
        } catch (Throwable $e) {
            $reauthHasTotp = true;
            $totpError     = true;
        }
    }

    $serverTheme = (string)($_SESSION['theme'] ?? 'system');
    $flash = getFlash();

    $payload = [
        'ok'                 => true,
        'app_name'           => APP_NAME,
        'app_version'        => OKODUKAI_RELEASE_VERSION,
        'api_version'        => OKODUKAI_API_VERSION,
        'api_legacy_versions' => array_values(array_filter(explode(',', OKODUKAI_API_LEGACY_VERSIONS))),
        'csrf_token'         => (string)($_SESSION['csrf_token'] ?? ''),
        'theme'              => $serverTheme,
        'auth_state'         => $authState,
        'flash'              => $flash,
        'username'           => $isAuthed ? (string)($_SESSION['username'] ?? '') : '',
        'user_id'            => $uid,
        'has_2fa'            => $reauthHasTotp,
        'totp_error'         => $totpError,
        'has_passkey'        => !empty($reauthPasskeyIds),
        'passkey_ids'        => $reauthPasskeyIds,
        'reauth_challenge'   => $isAuthed ? Security::ensureChallenge('reauth') : null,
        'rp_id'              => WebAuthn::rpId(),
        'require_uv'         => WebAuthn::requireUv(),
    ];

    if ($is2fa) {
        $tf = $_SESSION['login_tf'] ?? ['has_passkey' => false, 'has_totp' => true, 'passkey_ids' => []];
        $hasPk = (bool)($tf['has_passkey'] ?? false);
        $payload['login_tf'] = [
            'has_passkey' => $hasPk,
            'has_totp'    => (bool)($tf['has_totp'] ?? true),
            'passkey_ids' => is_array($tf['passkey_ids'] ?? null) ? array_values($tf['passkey_ids']) : [],
        ];
        $payload['login2fa_challenge'] = $hasPk ? Security::ensureChallenge('login2fa') : null;
    }

    if ($isMigrate) {
        $payload['pending_username'] = (string)($_SESSION['pending_username'] ?? '');
    }

    return $payload;
}

/** 指定日末時点の総資産（非表示ウォレット除外） */
function calcAssetsAt(int $uid, string $dateStr): int {
    $db   = Database::getInstance();
    $key  = Encryption::getSessionKey();
    $stmt = $db->prepare('SELECT id,wallet_id,category_id,t_date,type,amount_enc FROM transactions WHERE user_id=? AND t_date<=?'.TransactionModel::ACTIVE_WALLET_SQL);
    $stmt->execute([$uid, $dateStr, $uid]);
    $bal = [];
    foreach ($stmt->fetchAll() as $r) {
        $p = Encryption::decrypt($r['amount_enc'], $key, TransactionModel::aadFor($r, 'amount', $uid));
        if ($p === null) throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
        $a = (int)$p;
        $bal[$r['wallet_id']] = ($bal[$r['wallet_id']] ?? 0) + ($r['type']==='income' ? $a : -$a);
    }
    return array_sum($bal);
}

/** reauth_verify POSTのexportパラメータをセッションへ固定化（TOTP/パスキー兼用） */
function self_bind_reauth_params(): void {
    if (isset($_POST['reauth_extra'])) {
        $_SESSION['reauth_extra'] = trim((string)$_POST['reauth_extra']);
    }
    if (isset($_POST['export_wallet_id'])) {
        $_SESSION['reauth_export_wallet_id'] = (int)$_POST['export_wallet_id'];
    }
    if (isset($_POST['export_period_from'])) {
        $_SESSION['reauth_export_period_from'] = trim((string)$_POST['export_period_from']);
    }
    if (isset($_POST['export_period_to'])) {
        $_SESSION['reauth_export_period_to'] = trim((string)$_POST['export_period_to']);
    }
}

/** 再認証成功処理（JSONまたはCSVダウンロードを返す） */
function doReauthSuccessApi(int $uid, string $purpose): never {
    Security::grantReauth($purpose);
    unset($_SESSION['reauth_purpose'], $_SESSION['reauth_method']);

    switch ($purpose) {
        case 'backup_full':
            if (!Auth::setBackupPassword(bin2hex(random_bytes(20)))) {
                jsonOut(['ok' => false, 'error' => 'バックアップの準備に失敗しました。再度認証してください。'], 500);
            }
            jsonOut(['ok' => true, 'purpose' => $purpose, 'next_route' => 'settings', 'reauth_done' => 'backup']);

        case 'backup_wallet':
            $wid  = (int)($_SESSION['reauth_export_wallet_id'] ?? 0);
            $rows = (new TransactionModel())->getByWallet($uid, $wid);
            $w    = (new WalletModel())->findById($wid, $uid);
            $safeName = preg_replace('/[^\w\-]/', '_', (string)($w['name'] ?? 'unknown'));
            $fname = 'wallet_'.$safeName.'_'.date('Ymd');
            unset($_SESSION['reauth_purpose']);
            Audit::log('csv_export', $uid, 'wallet#'.$wid);
            Auth::releaseUserWriteLock($uid);
            outputTransactionsCsv($rows, $fname);

        case 'backup_period':
            $validPeriod = static function (string $d): ?string {
                $d = str_replace('/', '-', trim($d));
                if ($d === '') return '';
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
                [$y, $m, $day] = array_map('intval', explode('-', $d));
                return checkdate($m, $day, $y) ? $d : null;
            };
            $from = $validPeriod((string)($_SESSION['reauth_export_period_from'] ?? ''));
            $to   = $validPeriod((string)($_SESSION['reauth_export_period_to'] ?? ''));
            if ($from === null || $to === null) {
                jsonOut(['ok' => false, 'error' => '期間の日付が正しくありません。'], 400);
            }
            if ($from !== '' && $to !== '' && $from > $to) { [$from, $to] = [$to, $from]; }
            $rows  = (new TransactionModel())->getAll($uid, $from ?: null, $to ?: null);
            $fname = 'period_'.date('Ymd');
            unset($_SESSION['reauth_purpose']);
            Audit::log('csv_export', $uid, 'period');
            Auth::releaseUserWriteLock($uid);
            outputTransactionsCsv($rows, $fname);

        case 'import':
            jsonOut(['ok' => true, 'purpose' => $purpose, 'next_route' => 'settings', 'reauth_done' => 'import']);

        case 'delete_wallet':
            $wid = (int)($_SESSION['reauth_extra'] ?? 0);
            $_SESSION['pending_wallet_delete'] = $wid;
            jsonOut(['ok' => true, 'purpose' => $purpose, 'next_route' => 'wallets', 'confirm_delete' => $wid]);

        case 'delete_all':
            jsonOut(['ok' => true, 'purpose' => $purpose, 'next_route' => 'settings', 'reauth_done' => 'delete_all']);

        case 'password_change':
            jsonOut(['ok' => true, 'purpose' => $purpose, 'next_route' => 'settings', 'reauth_done' => 'password_change']);

        case 'settings_change':
            jsonOut(['ok' => true, 'purpose' => $purpose, 'next_route' => 'settings', 'reauth_done' => 'settings_change']);

        default:
            jsonOut(['ok' => true, 'purpose' => $purpose, 'next_route' => 'settings']);
    }
}

/* ========== バックアップZIP・CSV ヘルパー（オリジナルと完全同一） ========== */
function outputPasswordZip(int $uid, string $username, string $pw): void {
    $data = (new DataModel())->exportAll($uid);
    $ts   = date('YmdHis');
    $tmp  = sys_get_temp_dir().'/kakeibo_'.$uid.'_'.$ts.'_'.bin2hex(random_bytes(8));
    if (!mkdir($tmp, 0700)) {
        appLog('error', 'バックアップ一時ディレクトリの作成に失敗しました。');
        jsonOut(['ok' => false, 'error' => 'バックアップの作成に失敗しました。'], 500);
    }
    $cleanup = static function () use ($tmp): void {
        foreach ((array)glob($tmp.'/*') as $__f) @unlink($__f);
        @rmdir($tmp);
    };
    register_shutdown_function($cleanup);
    $zipFile = $tmp.'/backup.zip';
    try {
        writeCsv($tmp.'/wallets.csv', ['id','type','name','gift_number','is_active'],
            array_map(fn($w)=>[$w['id'],$w['type'],$w['name'],$w['gift_number']??'',$w['is_active']], $data['wallets']));
        writeCsv($tmp.'/categories.csv', ['id','type','name'],
            array_map(fn($c)=>[$c['id'],$c['type'],$c['name']], $data['categories']));
        writeCsv($tmp.'/transactions.csv', ['date','type','amount','wallet','category','description','notes'],
            array_map(fn($r)=>[$r['t_date'],$r['type'],$r['amount'],$r['wallet_name'],$r['cat_name'],$r['description'],$r['notes']], $data['transactions']));
        $zipOk = false;
        if (class_exists('ZipArchive') && defined('ZipArchive::EM_AES_256')) {
            $zip = new ZipArchive();
            if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::EXCL) === true) {
                $zipOk = (bool)$zip->setPassword($pw);
                foreach (['wallets.csv','categories.csv','transactions.csv'] as $name) {
                    if (!$zipOk) break;
                    if (!$zip->addFile($tmp.'/'.$name, $name)) { $zipOk = false; break; }
                    if (!$zip->setEncryptionName($name, ZipArchive::EM_AES_256)) { $zipOk = false; break; }
                }
                $closed = $zip->close();
                $zipOk = $zipOk && $closed;
            }
        }
        if (!$zipOk || !file_exists($zipFile)) {
            $cleanup();
            appLog('error', 'AES-256 ZIPの作成に失敗しました（PHP zip拡張/libzip 1.2以上が必要）。弱い暗号・平文へのフォールバックは行いません。');
            jsonOut(['ok' => false, 'error' => 'サーバの環境でAES-256暗号化ZIPを作成できませんでした。管理者に連絡してください。'], 500);
        }
        @chmod($zipFile, 0600);
    } catch (Throwable $e) {
        $cleanup();
        throw $e;
    }
    $safeUser = preg_replace('/[^A-Za-z0-9_\-]/', '', $username);
    if ($safeUser === '') $safeUser = 'user';
    Auth::releaseUserWriteLock($uid);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    while (ob_get_level() > 0) @ob_end_clean();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="okodukai-'.$ts.'-'.$safeUser.'-backup.zip"');
    readfile($zipFile);
    $cleanup();
    exit;
}

function writeCsv(string $path, array $headers, array $rows): void {
    $f = @fopen($path, 'w');
    if ($f === false) throw new RuntimeException('CSVの一時ファイルを作成できませんでした。');
    if (fputs($f, "\xEF\xBB\xBF") === false) { fclose($f); throw new RuntimeException('CSVの書込みに失敗しました。'); }
    if (fputcsv($f, $headers, ',', '"', '\\') === false) { fclose($f); throw new RuntimeException('CSVの書込みに失敗しました。'); }
    foreach ($rows as $r) {
        if (fputcsv($f, array_map('sanitizeCsvCell', $r), ',', '"', '\\') === false) {
            fclose($f);
            throw new RuntimeException('CSVの書込みに失敗しました。');
        }
    }
    if (!fclose($f)) throw new RuntimeException('CSVの書込みに失敗しました。');
}

function outputTransactionsCsv(array $rows, string $fname): never {
    while (ob_get_level() > 0) @ob_end_clean();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.preg_replace('/[^\w\-]/','_',$fname).'.csv"');
    $o = fopen('php://output','w');
    if ($o === false) { appLog('error', 'CSV output stream could not be opened'); exit; }
    $writeFailed = false;
    if (fputs($o, "\xEF\xBB\xBF") === false
        || fputcsv($o, ['date','type','amount','wallet','category','description','notes'], ',', '"', '\\') === false) {
        $writeFailed = true;
    }
    if (!$writeFailed) {
        foreach ($rows as $r) {
            if (fputcsv($o, array_map('sanitizeCsvCell', [$r['t_date'],$r['type'],$r['amount'],$r['wallet_name'],$r['cat_name'],$r['description'],$r['notes']]), ',', '"', '\\') === false) {
                $writeFailed = true;
                break;
            }
        }
    }
    if (!fclose($o) || $writeFailed) appLog('error', 'CSV export was incomplete');
    exit;
}

function sanitizeCsvCell(mixed $value): string {
    $v = (string)$value;
    if ($v !== '' && preg_match("/^'*\\s*[=+\\-@]/", $v)) return "'".$v;
    return $v;
}

function parseCsvFile(string $file): array|string|false {
    $h = @fopen($file,'r'); if (!$h) return false;
    $bom = fread($h,3); if ($bom !== "\xEF\xBB\xBF") rewind($h);
    $rows=[]; $headers=null;
    while (($row=fgetcsv($h, null, ',', '"', '\\'))!==false) {
        if (!$headers){
            $headers = array_map(fn($c)=>trim((string)$c), $row);
            if (!in_array('date', $headers, true) && !in_array('t_date', $headers, true) && !in_array('日付', $headers, true)) {
                fclose($h);
                return false;
            }
            continue;
        }
        if (count($row)<count($headers)) $row = array_pad($row, count($headers), '');
        if (count($row)>count($headers)) $row = array_slice($row, 0, count($headers));
        $rows[]=array_combine($headers, $row);
        if (count($rows) > DataModel::MAX_IMPORT_ROWS) { fclose($h); return 'too_many'; }
    }
    fclose($h); return $headers === null ? false : $rows;
}

/* ========== リクエスト解析 ========== */
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = (string)($_GET['action'] ?? ($_POST['action'] ?? 'session'));

/* ========== GET エンドポイント ========== */
if ($method === 'GET') {
    if ($action === 'session') {
        jsonOut(buildSessionPayload());
    }

    // 以下はログイン必須
    Auth::requireLogin();
    $uid = (int)$_SESSION['user_id'];

    if ($action === 'dashboard') {
        [$year, $month] = getCurrentYearMonth();
        $view = (($_GET['view'] ?? 'monthly') === 'yearly') ? 'yearly' : 'monthly';
        $tm = new TransactionModel();
        $wm = new WalletModel();
        $cm = new CategoryModel();

        $summary      = $tm->getMonthlySummary($uid, $year, $month);
        $monthly      = $tm->getYearlySummary($uid, $year);
        $yearlyAssets = $tm->getYearlyAssets($uid, $year);
        $dailySummary = $tm->getDailySummary($uid, $year, $month);
        $dailyAssets  = $tm->getDailyAssets($uid, $year, $month);
        $wallets      = $wm->getActive($uid);
        $categories   = $cm->getAll($uid);
        [$prev, $next] = prevNextMonth($year, $month);
        $today        = date('Y-m-d');

        $isCurrentMonth = ($year === (int)date('Y') && $month === (int)date('n'));
        $totalAssets    = $wm->getTotalAssets($uid);
        $monthEnd       = sprintf('%04d-%02d-%02d', $year, $month, (int)date('t', strtotime(sprintf('%04d-%02d-01', $year, $month))));
        $monthEndAssets = calcAssetsAt($uid, $monthEnd);

        if ($view === 'yearly') {
            $from = sprintf('%04d-01-01', $year);
            $to   = sprintf('%04d-12-31', $year);
            $rows = $tm->getAll($uid, $from, $to);
            $income = 0; $expense = 0; $byExpCat = []; $byIncCat = [];
            foreach ($rows as $r) {
                $cn = $r['cat_name'] ?: 'その他';
                if ($r['type'] === 'income') { $income += $r['amount']; $byIncCat[$cn] = ($byIncCat[$cn] ?? 0) + $r['amount']; }
                else                         { $expense += $r['amount']; $byExpCat[$cn] = ($byExpCat[$cn] ?? 0) + $r['amount']; }
            }
            arsort($byExpCat); arsort($byIncCat);
            $summary = ['income'=>$income,'expense'=>$expense,'balance'=>$income-$expense,
                        'by_category'=>$byExpCat,'by_inc_category'=>$byIncCat,'count'=>count($rows)];
        }

        $daysInMonth      = (int)date('t', strtotime(sprintf('%04d-%02d-01', $year, $month)));
        $dailyLabels      = array_map(fn($d) => "{$d}日", range(1, $daysInMonth));
        $dailyIncome      = array_values(array_map(fn($d) => $d['income'],  $dailySummary));
        $dailyExpense     = array_values(array_map(fn($d) => $d['expense'], $dailySummary));
        $dailyAssetValues = array_values($dailyAssets);
        $expCats          = array_slice($summary['by_category'],     0, 6, true);
        $incCats          = array_slice($summary['by_inc_category'], 0, 6, true);
        $isCurrentPeriod  = ($view === 'monthly') ? $isCurrentMonth : ($year === (int)date('Y'));
        $periodEndAssets  = ($view === 'monthly') ? $monthEndAssets : calcAssetsAt($uid, sprintf('%04d-12-31', $year));

        jsonOut([
            'ok'                => true,
            'year'              => $year,
            'month'             => $month,
            'view'              => $view,
            'today'             => $today,
            'prev'              => $prev,
            'next'              => $next,
            'period_title'      => ($view === 'monthly') ? "{$year}年{$month}月" : "{$year}年",
            'is_current_period' => $isCurrentPeriod,
            'summary'           => $summary,
            'total_assets'      => $totalAssets,
            'period_end_assets' => $periodEndAssets,
            'exp_cats'          => $expCats,
            'inc_cats'          => $incCats,
            'monthly'           => array_values($monthly),
            'yearly_assets'     => array_values($yearlyAssets),
            'daily_labels'      => $dailyLabels,
            'daily_income'      => $dailyIncome,
            'daily_expense'     => $dailyExpense,
            'daily_assets'      => $dailyAssetValues,
            'wallets'           => $wallets,
            'categories'        => $categories,
        ]);
    }

    if ($action === 'transactions') {
        [$year, $month] = getCurrentYearMonth();
        $tm = new TransactionModel();
        $wm = new WalletModel();
        $cm = new CategoryModel();
        $transactions = $tm->getMonthlyWithWalletBalances($uid, $year, $month);
        $summary      = $tm->getMonthlySummary($uid, $year, $month);
        $wallets      = $wm->getActive($uid);
        $allWallets   = $wm->getAll($uid);
        $categories   = $cm->getAll($uid);
        [$prev, $next] = prevNextMonth($year, $month);

        jsonOut([
            'ok'           => true,
            'year'         => $year,
            'month'        => $month,
            'today'        => date('Y-m-d'),
            'prev'         => $prev,
            'next'         => $next,
            'summary'      => $summary,
            'transactions' => $transactions,
            'wallets'      => $wallets,
            'all_wallets'  => $allWallets,
            'categories'   => $categories,
        ]);
    }

    if ($action === 'wallets') {
        $wm   = new WalletModel();
        $tfm2 = new TwoFAModel();
        $wallets    = $wm->getAll($uid);
        $balances   = $wm->getBalances($uid, false);
        $balMap     = array_column($balances, 'balance', 'id');
        $totpInfo   = null; $totpBroken = false;
        try { $totpInfo = $tfm2->getTOTP($uid); } catch (RuntimeException $e) { $totpBroken = true; }
        $has2fa     = ($totpInfo && $totpInfo['enabled']) || $totpBroken;
        $hasPasskey = $tfm2->hasPasskey($uid);

        $confirmDeleteId   = (int)($_GET['confirm_delete'] ?? 0);
        $pendingDelete     = (int)($_SESSION['pending_wallet_delete'] ?? 0);
        $showDeleteConfirm = ($confirmDeleteId > 0 && $confirmDeleteId === $pendingDelete && Security::reauthValid('delete_wallet'));
        $deleteWalletName  = '';
        if ($showDeleteConfirm) {
            $dw = $wm->findById($confirmDeleteId, $uid);
            $deleteWalletName = (string)($dw['name'] ?? '');
        }

        $outWallets = [];
        foreach ($wallets as $w) {
            $w['balance'] = $balMap[$w['id']] ?? 0;
            $outWallets[] = $w;
        }

        jsonOut([
            'ok'                  => true,
            'wallets'             => $outWallets,
            'has_2fa'             => $has2fa,
            'has_passkey'         => $hasPasskey,
            'show_delete_confirm' => $showDeleteConfirm,
            'confirm_delete_id'   => $confirmDeleteId,
            'delete_wallet_name'  => $deleteWalletName,
        ]);
    }

    if ($action === 'wallet_detail') {
        $wm = new WalletModel();
        $tm = new TransactionModel();
        $wallets  = $wm->getAll($uid);
        $walletId = (int)($_GET['wallet_id'] ?? ($wallets[0]['id'] ?? 0));
        $wallet   = $walletId ? $wm->findById($walletId, $uid) : null;
        if (!$wallet && $wallets) {
            $wallet   = $wallets[0];
            $walletId = (int)$wallet['id'];
        }
        $transactions   = $wallet ? $tm->getWalletLedger($uid, $walletId) : [];
        $currentBalance = $transactions[0]['post_wallet_balance'] ?? 0;

        jsonOut([
            'ok'              => true,
            'wallets'         => $wallets,
            'wallet'          => $wallet,
            'wallet_id'       => $walletId,
            'current_balance' => $currentBalance,
            'transactions'    => $transactions,
        ]);
    }

    if ($action === 'categories') {
        $categories = (new CategoryModel())->getAll($uid);
        jsonOut([
            'ok'         => true,
            'categories' => $categories,
        ]);
    }

    if ($action === 'settings') {
        $username   = (string)($_SESSION['username'] ?? '');
        $tfm        = new TwoFAModel();
        $totpInfo   = null; $totpBroken = false;
        try { $totpInfo = $tfm->getTOTP($uid); } catch (RuntimeException $e) { $totpBroken = true; }
        $passkeys             = $tfm->getPasskeys($uid);
        $trustedDevices       = (new TrustedDeviceModel())->getByUser($uid);
        $hasPasskey           = $tfm->hasPasskey($uid);
        $trustedDeviceEnabled = $tfm->getTrustedDeviceEnabled($uid);
        $wm                   = new WalletModel();
        $walletReadError      = false;
        try { $wallets = $wm->getAll($uid); } catch (RuntimeException $e) { $wallets = []; $walletReadError = true; }

        $pkRegisterChallenge = Security::ensureChallenge('pk_register');

        $showBackup = ($_GET['totp'] ?? '') === 'backup'
            && (string)($_SESSION['totp_backup_nonce'] ?? '') !== ''
            && hash_equals((string)$_SESSION['totp_backup_nonce'], (string)($_GET['k'] ?? ''))
            && (time() - (int)($_SESSION['totp_backup_at'] ?? 0)) <= 600;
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
            if ((time() - (int)($_SESSION['totp_backup_at'] ?? 0)) > 600) {
                Vault::forget('totp_backup_codes');
                unset($_SESSION['totp_backup_at'], $_SESSION['totp_backup_nonce']);
            }
        }

        $currentTheme = (string)($_SESSION['theme'] ?? 'system');
        try {
            $st = Database::getInstance()->prepare('SELECT theme FROM user_settings WHERE user_id=?');
            $st->execute([$uid]); $row = $st->fetch();
            if ($row) { $currentTheme = (string)$row['theme']; $_SESSION['theme'] = $currentTheme; }
        } catch (Exception $e) {}

        $reauthDone = (string)($_GET['reauth_done'] ?? '');
        $backupPw   = ($reauthDone === 'backup' && Security::reauthValid('backup_full')) ? Auth::backupPassword() : '';
        $has2fa     = (bool)($totpInfo && $totpInfo['enabled']);
        $hasAny2fa  = $has2fa || $totpBroken || $hasPasskey;

        if (!empty($_SESSION['import_tmp_path']) && (time() - (int)($_SESSION['import_uploaded_at'] ?? 0)) > 600) {
            $oldImport = (string)$_SESSION['import_tmp_path'];
            if ($oldImport !== '' && is_file($oldImport)) @unlink($oldImport);
            unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
        }
        $importReady = !empty($_SESSION['import_tmp_path']) && is_file((string)$_SESSION['import_tmp_path'])
            && (time() - (int)($_SESSION['import_uploaded_at'] ?? 0)) <= 600;

        $settingsIntent     = '';
        $settingsIntentData = 0;
        $intentAge = time() - (int)($_SESSION['settings_intent_at'] ?? 0);
        if ($reauthDone !== '' && $reauthDone !== 'settings_change') {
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

        jsonOut([
            'ok'                           => true,
            'username'                     => $username,
            'user_id'                      => $uid,
            'user_id_bytes'                => array_values(unpack('C*', pack('N', $uid))),
            'app_version'                  => OKODUKAI_RELEASE_VERSION,
            'api_version'                  => OKODUKAI_API_VERSION,
            'api_legacy_versions'          => array_values(array_filter(explode(',', OKODUKAI_API_LEGACY_VERSIONS))),
            'theme'                        => $currentTheme,
            'has_2fa'                      => $has2fa,
            'totp_broken'                  => $totpBroken,
            'has_passkey'                  => $hasPasskey,
            'has_any_2fa'                  => $hasAny2fa,
            'passkeys'                     => $passkeys,
            'trusted_devices'              => $trustedDevices,
            'trusted_device_enabled'       => $trustedDeviceEnabled,
            'wallets'                      => $wallets,
            'wallet_read_error'            => $walletReadError,
            'pk_register_challenge'        => $pkRegisterChallenge,
            'rp_id'                        => WebAuthn::rpId(),
            'require_uv'                   => WebAuthn::requireUv(),
            'show_backup'                  => $showBackup,
            'backup_codes'                 => $backupCodes,
            'totp_setup'                   => $totpSetup,
            'totp_secret'                  => $totpSetup ? $totpSecret : '',
            'totp_uri'                     => $totpSetup ? TOTP::getOtpauthUri($username, $totpSecret) : '',
            'totp_issuer'                  => TOTP::ISSUER,
            'reauth_done'                  => $reauthDone,
            'backup_pw'                    => $backupPw,
            'import_ready'                 => $importReady,
            'import_tmp_name'              => (string)($_SESSION['import_tmp_name'] ?? ''),
            'reauth_valid_import'          => Security::reauthValid('import'),
            'reauth_valid_delete_all'      => Security::reauthValid('delete_all'),
            'reauth_valid_password_change' => Security::reauthValid('password_change'),
            'settings_intent'              => $settingsIntent,
            'settings_intent_data'         => $settingsIntentData,
            'reauth_purpose'               => (string)($_SESSION['reauth_purpose'] ?? ''),
            'reauth_extra'                 => (string)($_SESSION['reauth_extra'] ?? ''),
            'reauth_export_wallet_id'      => (string)($_SESSION['reauth_export_wallet_id'] ?? ''),
            'reauth_export_period_from'    => (string)($_SESSION['reauth_export_period_from'] ?? ''),
            'reauth_export_period_to'      => (string)($_SESSION['reauth_export_period_to'] ?? ''),
        ]);
    }

    if ($action === 'device_sessions') {
        Auth::requireLogin();
        $uid = (int)($_SESSION['user_id'] ?? 0);
        try {
            $items = DeviceSession::listByUser($uid);
            jsonOut(['ok' => true, 'device_sessions' => $items]);
        } catch (Throwable $e) {
            appLog('error', 'device_sessions list failed: ' . get_class($e));
            jsonOut(['ok' => false, 'error' => 'デバイスセッション一覧の取得に失敗しました（マイグレーション002の適用を確認してください）。'], 500);
        }
    }

    jsonOut(['ok' => false, 'error' => '不明なエンドポイントです。'], 404);

}

/* ========== POST エンドポイント ========== */
if ($method !== 'POST') {
    jsonOut(['ok' => false, 'error' => '許可されていないメソッドです。'], 405);
}

verifyCsrf();

// ----- 認証状態を問わず先に処理する操作 -----
if ($action === 'logout') {
    (new Auth())->logout();
    jsonOut(['ok' => true, 'next_route' => 'login', 'csrf_token' => (string)($_SESSION['csrf_token'] ?? '')]);
}
if ($action === 'cancel_wallet_delete') {
    unset($_SESSION['pending_wallet_delete'], $_SESSION['reauth_ok'], $_SESSION['reauth_ok_time'],
          $_SESSION['reauth_purpose'], $_SESSION['reauth_extra'], $_SESSION['reauth_method']);
    jsonOut(['ok' => true, 'next_route' => 'wallets']);
}

// ----- 非認証エンドポイント -----
$publicPostActions = ['login', 'login_2fa_totp', 'login_2fa_passkey', 'register', 'migrate', 'resume_device_session'];
if (in_array($action, $publicPostActions, true)) {
    $auth = new Auth();

    if ($action === 'login') {
        $uname = trim((string)($_POST['username'] ?? ''));
        $rl    = Security::rate('pw');
        $canonicalName = $uname;
        try {
            $stU = Database::getInstance()->prepare('SELECT username FROM users WHERE username=? LIMIT 1');
            $stU->execute([$uname]);
            $uRow = $stU->fetchColumn();
            if (is_string($uRow) && $uRow !== '') $canonicalName = $uRow;
        } catch (Throwable $e) {}
        $rlu = Security::rate('pw_user', mb_strtolower($canonicalName));
        if ($rl->isBlocked() || $rlu->isBlocked()) {
            jsonOut(['ok' => false, 'error' => 'ログイン試行が多すぎます。しばらく経ってから再度お試しください。（約'.max($rl->retryAfter(), $rlu->retryAfter()).'秒後）'], 429);
        }
        $result = $auth->login($uname, (string)($_POST['password'] ?? ''));
        if (!$result['success']) {
            $rl->recordFailure();
            $rlu->recordFailure();
            jsonOut(['ok' => false, 'error' => $result['message']], 401);
        }
        $rl->recordSuccess();
        $rlu->recordSuccess();
        if (!empty($result['need_2fa'])) {
            jsonOut(['ok' => true, 'auth_state' => '2fa', 'next_route' => 'login?step=2fa', 'session' => buildSessionPayload()]);
        }
        if (!empty($result['need_mig'])) {
            jsonOut(['ok' => true, 'auth_state' => 'migrate', 'next_route' => 'login_migrate', 'session' => buildSessionPayload()]);
        }
        if (!empty($result['failed'])) {
            jsonOut(['ok' => false, 'error' => 'ログインを完了できませんでした。もう一度お試しください。'], 500);
        }
        jsonOut(['ok' => true, 'auth_state' => 'authenticated', 'next_route' => 'dashboard', 'session' => buildSessionPayload()]);
    }

    if ($action === 'resume_device_session') {
        $devToken = trim((string)($_POST['device_token'] ?? ''));
        $encKey   = trim((string)($_POST['enc_key'] ?? ''));
        $selHint  = explode('.', $devToken, 2)[0] ?? '';
        $rl       = Security::rate('device_resume');
        $rlSel    = (preg_match('/^[0-9a-f]{32}$/', $selHint)) ? Security::rate('device_resume_sel', $selHint) : null;
        if ($rl->isBlocked() || ($rlSel && $rlSel->isBlocked())) {
            $retry = max($rl->retryAfter(), $rlSel ? $rlSel->retryAfter() : 0);
            jsonOut(['ok' => false, 'error' => '試行回数が多すぎます。しばらく経ってから再度お試しください。（約'.$retry.'秒後）'], 429);
        }
        $res = DeviceSession::resume($devToken, $encKey);
        if (empty($res['ok'])) {
            $rl->recordFailure();
            if ($rlSel) $rlSel->recordFailure();
            jsonOut(['ok' => false, 'auth_state' => 'login', 'error' => $res['error'] ?? 'デバイスセッションの再開に失敗しました。'], (int)($res['status'] ?? 401));
        }
        $rl->recordSuccess();
        if ($rlSel) $rlSel->recordSuccess();
        jsonOut([
            'ok'                => true,
            'auth_state'        => 'authenticated',
            'next_route'        => 'dashboard',
            'device_session_id' => $res['device_session_id'],
            'device_token'      => $res['device_token'],
            'expires_at'        => $res['expires_at'],
            'session'           => buildSessionPayload(),
        ]);
    }

    if ($action === 'login_2fa_totp') {
        if (!Auth::isPending2FA()) jsonOut(['ok' => false, 'auth_state' => 'login', 'error' => 'セッションの有効期限が切れました。再度ログインしてください。'], 401);
        $rl = Security::rate('otp', 'user:'.(int)($_SESSION['pending_uid'] ?? 0));
        if ($rl->isBlocked()) {
            jsonOut(['ok' => false, 'error' => '試行回数が多すぎます。しばらく経ってから再度お試しください。（約'.$rl->retryAfter().'秒後）'], 429);
        }
        $code = trim((string)($_POST['code'] ?? ''));
        $uid2 = (int)($_SESSION['pending_uid'] ?? 0);
        $c    = strtoupper(preg_replace('/[\s-]/', '', $code));
        try {
            Auth::acquireUserWriteLock($uid2, false);
        } catch (LockTimeoutException $e) {
            jsonOut(['ok' => false, 'error' => '他の処理が実行中です。しばらく待ってから再度お試しください。'], 409);
        } catch (Throwable $e) {
            jsonOut(['ok' => false, 'error' => '認証を続行できませんでした。もう一度ログインしてください。'], 401);
        }
        if (!Auth::pendingKeyIsCurrent($uid2)) {
            Auth::destroySession();
            jsonOut(['ok' => false, 'auth_state' => 'login', 'error' => 'セッションが無効になりました。再度ログインしてください。'], 401);
        }
        $stepN = null; $totpOk = false;
        try {
            $totp = (new TwoFAModel())->getTOTP($uid2);
            if ($totp && $totp['enabled']) {
                $totpOk = TOTP::verify((string)$totp['secret'], $c, $stepN) && Auth::acceptOtpStep($uid2, (int)$stepN, 'login:'.$uid2);
            }
        } catch (Throwable $e) {
            Audit::log('2fa_read_fail', $uid2);
        }
        $ok = $totpOk || (strlen($c) >= 8 && strlen($c) <= 32 && (new TwoFAModel())->verifyBackupCode($uid2, $c));
        if ($ok) {
            $rl->recordSuccess();
            $next = Auth::afterSecondFactor();
            if (!empty($next['done']))     jsonOut(['ok' => true, 'auth_state' => 'authenticated', 'next_route' => 'dashboard', 'session' => buildSessionPayload()]);
            if (!empty($next['need_mig'])) jsonOut(['ok' => true, 'auth_state' => 'migrate', 'next_route' => 'login_migrate', 'session' => buildSessionPayload()]);
            jsonOut(['ok' => false, 'auth_state' => 'login', 'error' => 'ログインを完了できませんでした。もう一度お試しください。'], 500);
        }
        Audit::log('2fa_fail', $uid2);
        $rl->recordFailure();
        jsonOut(['ok' => false, 'error' => 'コードが正しくありません。使用済みのコードは再利用できません。次のコードをお試しください。'], 401);
    }

    if ($action === 'login_2fa_passkey') {
        if (!Auth::isPending2FA()) jsonOut(['ok' => false, 'auth_state' => 'login', 'error' => 'セッションの有効期限が切れました。再度ログインしてください。'], 401);
        $rl = Security::rate('otp', 'user:'.(int)($_SESSION['pending_uid'] ?? 0));
        $failMsg    = 'ページの有効期限が切れました。再度認証してください。';
        $needRecord = false;
        $challenge  = Security::peekChallenge('login2fa');
        if ($challenge === null) {
            // 期限切れ
        } elseif ($rl->isBlocked()) {
            $failMsg = '試行回数が多すぎます。しばらく経ってから再度お試しください。';
        } else {
            $needRecord = true;
            $cj = json_decode((string)($_POST['credential_json'] ?? '{}'), true);
            if (!is_array($cj)) $cj = [];
            $response = is_array($cj['response'] ?? null) ? $cj['response'] : [];
            $credId = trim(jsonStr($cj['id'] ?? ''));
            $rawId  = trim(jsonStr($cj['rawId'] ?? ''));
            $uid2   = (int)($_SESSION['pending_uid'] ?? 0);
            $pk     = (new TwoFAModel())->findByCredentialAny($credId, $rawId, $uid2);
            if (!$pk || (int)($pk['user_id'] ?? 0) !== $uid2) {
                $failMsg = 'パスキーが一致しません。';
            } else {
                $res = WebAuthn::verifyAssertion(
                    (string)$pk['public_key'], (int)($pk['sign_count'] ?? 0), $challenge,
                    jsonStr($response['clientDataJSON'] ?? ''),
                    jsonStr($response['authenticatorData'] ?? ''),
                    jsonStr($response['signature'] ?? '')
                );
                Security::clearChallenge('login2fa');
                $failMsg = $res['error'] !== '' ? $res['error'] : 'パスキー認証に失敗しました。';
                if ($res['ok']) {
                    if (!empty($res['signCountWarning'])) Audit::log('passkey_sign_count_regression', $uid2);
                    (new TwoFAModel())->updateSignCount((string)$pk['credential_id'], (int)$res['signCount'], $uid2);
                    $rl->recordSuccess();
                    $next = Auth::afterSecondFactor();
                    if (!empty($next['done']))     jsonOut(['ok' => true, 'auth_state' => 'authenticated', 'next_route' => 'dashboard', 'session' => buildSessionPayload()]);
                    if (!empty($next['need_mig'])) jsonOut(['ok' => true, 'auth_state' => 'migrate', 'next_route' => 'login_migrate', 'session' => buildSessionPayload()]);
                    jsonOut(['ok' => false, 'auth_state' => 'login', 'error' => 'ログインを完了できませんでした。もう一度お試しください。'], 500);
                }
            }
        }
        Security::clearChallenge('login2fa');
        if ($needRecord) $rl->recordFailure();
        jsonOut(['ok' => false, 'error' => $failMsg, 'session' => buildSessionPayload()], 401);
    }

    if ($action === 'register') {
        $rl = Security::rate('register');
        if ($rl->isBlocked()) {
            jsonOut(['ok' => false, 'error' => 'お試しください回数が多すぎます。しばらく経ってから再度お試しください。'], 429);
        }
        if ((string)($_POST['password'] ?? '') !== (string)($_POST['password_confirm'] ?? '')) {
            $rl->recordFailure();
            jsonOut(['ok' => false, 'error' => '確認用パスワードが一致しません。'], 400);
        }
        $r = $auth->register(trim((string)($_POST['username'] ?? '')), (string)($_POST['password'] ?? ''));
        if ($r['success']) {
            $rl->recordAttempt();
            jsonOut(['ok' => true, 'message' => $r['message'], 'next_route' => 'login']);
        }
        $rl->recordFailure();
        jsonOut(['ok' => false, 'error' => $r['message']], 400);
    }

    if ($action === 'migrate') {
        if (!Auth::isPendingMigration()) jsonOut(['ok' => false, 'error' => 'session'], 401);
        Auth::touchPending();
        $step = (string)($_POST['mig_step'] ?? '');
        try {
            $mig = new MigrationGate();
        } catch (Throwable $e) {
            jsonOut(['ok' => false, 'error' => 'session'], 401);
        }
        if ($step === 'mig_init')   jsonOut($mig->init());
        if ($step === 'mig_batch')  jsonOut($mig->batch());
        if ($step === 'mig_commit') jsonOut($mig->commit());
        jsonOut(['ok' => false, 'error' => 'unknown step'], 400);
    }
}

// ----- 認証必須エンドポイント -----
Auth::requireLogin();
$uid = (int)$_SESSION['user_id'];

try {
    Auth::acquireUserWriteLock($uid);
} catch (StaleSessionException $e) {
    Auth::destroySession();
    jsonOut(['ok' => false, 'auth_state' => 'login', 'error' => 'セッションの有効期限が切れました。再度ログインしてください。'], 401);
} catch (LockTimeoutException $e) {
    jsonOut(['ok' => false, 'error' => '他の処理が実行中です。少し待ってから再度お試しください。'], 409);
}

$validDate = static function(?string $d): ?string {
    $d = trim((string)$d);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
    [$y,$m,$day] = array_map('intval', explode('-', $d));
    return checkdate($m, $day, $y) ? $d : null;
};
$validAmount = static function($raw): ?int {
    $s = preg_replace('/[,\s¥￥]/u', '', (string)$raw);
    if (!preg_match('/^[1-9][0-9]{0,8}$/', $s)) return null;
    return (int)$s;
};

// ----- 取引 -----
if ($action === 'add_transaction') {
    $amount = $validAmount($_POST['amount'] ?? '');
    $tDate  = $validDate($_POST['t_date'] ?? '');
    $type   = in_array($_POST['type'] ?? '', ['income','expense'], true) ? $_POST['type'] : '';
    // Androidオフライン同期の再送防止キー。未指定（Web/CSV等）はキーなしで従来どおり登録する
    $idempotencyKey = trim((string)($_POST['idempotency_key'] ?? ''));
    $ok = $amount !== null && $tDate !== null && $type !== ''
        && (new TransactionModel())->create($uid, (int)($_POST['wallet_id'] ?? 0), (int)($_POST['category_id'] ?? 0),
            $amount, mb_substr(trim((string)($_POST['description'] ?? '')), 0, 1000),
            mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 2000), $tDate, $type,
            $idempotencyKey !== '' ? $idempotencyKey : null);
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? '取引を追加しました。' : '入力内容が正しくありません。',
        'error'   => $ok ? null : '入力内容が正しくありません。',
        'year'    => (int)($_POST['year'] ?? date('Y')),
        'month'   => (int)($_POST['month'] ?? date('n')),
    ], $ok ? 200 : 400);
}
if ($action === 'edit_transaction') {
    $amount = $validAmount($_POST['amount'] ?? '');
    $tDate  = $validDate($_POST['t_date'] ?? '');
    $tid    = (int)($_POST['id'] ?? 0);
    $type   = in_array($_POST['type'] ?? '', ['income','expense'], true) ? $_POST['type']
            : (((new TransactionModel())->findById($tid, $uid))['type'] ?? 'expense');
    $ok = $amount !== null && $tDate !== null
        && (new TransactionModel())->update($tid, $uid, (int)($_POST['wallet_id'] ?? 0), (int)($_POST['category_id'] ?? 0),
            $amount, mb_substr(trim((string)($_POST['description'] ?? '')), 0, 1000),
            mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 2000), $tDate, $type);
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? '取引を更新しました。' : '入力内容が正しくありません。',
        'error'   => $ok ? null : '入力内容が正しくありません。',
    ], $ok ? 200 : 400);
}
if ($action === 'delete_transaction') {
    $ok = (new TransactionModel())->delete((int)($_POST['id'] ?? 0), $uid);
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? '取引を削除しました。' : '削除に失敗しました。',
        'error'   => $ok ? null : '削除に失敗しました。',
    ], $ok ? 200 : 400);
}

// ----- ウォレット -----
if ($action === 'add_wallet') {
    $wtype = in_array($_POST['type'] ?? '', ['cash','prepaid','gift'], true) ? $_POST['type'] : '';
    $name  = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 100);
    $gift  = mb_substr(trim((string)($_POST['gift_number'] ?? '')), 0, 100);
    $ok    = $wtype !== ''
        && (new WalletModel())->create($uid, $wtype, $name, $gift !== '' ? $gift : null);
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? 'ウォレットを追加しました。' : '入力内容が正しくありません。',
        'error'   => $ok ? null : '入力内容が正しくありません。',
    ], $ok ? 200 : 400);
}
if ($action === 'edit_wallet') {
    $gift = mb_substr(trim((string)($_POST['gift_number'] ?? '')), 0, 100);
    $ok = (new WalletModel())->update((int)($_POST['id'] ?? 0), $uid,
        mb_substr(trim((string)($_POST['name'] ?? '')), 0, 100),
        $gift !== '' ? $gift : null);
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? 'ウォレットを更新しました。' : '更新に失敗しました。',
        'error'   => $ok ? null : '更新に失敗しました。',
    ], $ok ? 200 : 400);
}
if ($action === 'toggle_wallet') {
    (new WalletModel())->setActive((int)($_POST['id'] ?? 0), $uid, !empty($_POST['is_active']));
    jsonOut(['ok' => true]);
}
if ($action === 'delete_wallet_confirmed') {
    $wid     = (int)($_POST['wallet_id'] ?? 0);
    $pending = (int)($_SESSION['pending_wallet_delete'] ?? 0);
    if ($pending === 0 || $pending !== $wid) {
        unset($_SESSION['pending_wallet_delete']);
        jsonOut(['ok' => false, 'error' => '認証情報が無効または期限切れです。ウォレットの削除をやり直してください。', 'next_route' => 'wallets'], 400);
    }
    $inputName = trim((string)($_POST['confirm_text'] ?? ''));
    $wdata     = (new WalletModel())->findById($wid, $uid);
    $realName  = (string)($wdata['name'] ?? '');
    if ($inputName === '' || $realName === '' || $inputName !== $realName) {
        jsonOut(['ok' => false, 'error' => 'ウォレット名が一致しません。正確に入力してください。', 'confirm_delete' => $wid], 400);
    }
    if (!Security::consumeReauth('delete_wallet')) {
        unset($_SESSION['pending_wallet_delete']);
        jsonOut(['ok' => false, 'error' => '認証情報が無効または期限切れです。ウォレットの削除をやり直してください。', 'next_route' => 'wallets'], 400);
    }
    $ok = (new WalletModel())->delete($wid, $uid);
    if ($ok) Audit::log('wallet_deleted', $uid, "wallet#$wid");
    unset($_SESSION['pending_wallet_delete'], $_SESSION['reauth_ok'], $_SESSION['reauth_ok_time']);
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? 'ウォレットと関連取引を削除しました。' : '削除に失敗しました。',
        'error'   => $ok ? null : '削除に失敗しました。',
    ], $ok ? 200 : 400);
}

// ----- カテゴリ -----
if ($action === 'add_category') {
    $ctype = in_array($_POST['type'] ?? '', ['income','expense'], true) ? $_POST['type'] : '';
    $name  = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 50);
    $ok    = $ctype !== '' && (new CategoryModel())->create($uid, $name, $ctype);
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? 'カテゴリを追加しました。' : '入力内容が正しくありません。',
        'error'   => $ok ? null : '入力内容が正しくありません。',
    ], $ok ? 200 : 400);
}
if ($action === 'edit_category') {
    $ctype = in_array($_POST['type'] ?? '', ['income','expense'], true) ? $_POST['type'] : '';
    $name  = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 50);
    $ok    = $ctype !== '' && (new CategoryModel())->update((int)($_POST['id'] ?? 0), $uid, $name, $ctype);
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? 'カテゴリを更新しました。' : '更新できませんでした。使用中のカテゴリは種別を変更できません。',
        'error'   => $ok ? null : '更新できませんでした。使用中のカテゴリは種別を変更できません。',
    ], $ok ? 200 : 400);
}
if ($action === 'delete_category') {
    $ok = (new CategoryModel())->delete((int)($_POST['id'] ?? 0), $uid);
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? 'カテゴリを削除しました。' : '使用中のカテゴリは削除できません。',
        'error'   => $ok ? null : '使用中のカテゴリは削除できません。',
    ], $ok ? 200 : 400);
}

// ----- テーマ -----
if ($action === 'save_theme') {
    $theme = in_array($_POST['theme'] ?? '', ['dark','light','system'], true) ? $_POST['theme'] : 'system';
    $saved = true;
    try {
        Database::getInstance()->prepare(
            'INSERT INTO user_settings (user_id,theme) VALUES (?,?) ON DUPLICATE KEY UPDATE theme=?'
        )->execute([$uid, $theme, $theme]);
    } catch (Throwable $e) {
        $saved = false;
        appLog('error', 'save_theme: ' . get_class($e));
    }
    $_SESSION['theme'] = $theme;
    jsonOut(['ok' => $saved, 'theme' => $theme], $saved ? 200 : 500);
}

// ----- 2FA TOTP -----
if ($action === 'setup_totp') {
    $tfm = new TwoFAModel();
    $cur = null; $totpBroken = false;
    try { $cur = $tfm->getTOTP($uid); } catch (Throwable $e) { $totpBroken = true; }
    $has2fa    = $cur && $cur['enabled'];
    $hasAny2fa = $has2fa || $totpBroken || $tfm->hasPasskey($uid);
    if ($hasAny2fa) {
        if (!Security::reauthValid('settings_change')) {
            $_SESSION['settings_intent']    = 'setup_totp';
            $_SESSION['settings_intent_at'] = time();
            jsonOut(['ok' => false, 'require_reauth' => true, 'purpose' => 'settings_change', 'error' => 'この操作には再認証が必要です。認証ダイアログを開きます。'], 403);
        }
    } else {
        if (!Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''))) {
            jsonOut(['ok' => false, 'error' => pwFailMessage()], 401);
        }
    }
    if (!Vault::put('totp_setup', TOTP::generateSecret())) {
        jsonOut(['ok' => false, 'error' => 'セッションを開始できませんでした。Cookieを有効にして再度お試しください。'], 500);
    }
    $_SESSION['totp_setup_at'] = time();
    unset($_SESSION['settings_intent']);
    jsonOut(['ok' => true, 'totp' => 'setup']);
}
if ($action === 'cancel_totp_setup') {
    Auth::clearTotpSetup();
    jsonOut(['ok' => true, 'message' => '2段階認証の設定をキャンセルしました。']);
}
if ($action === 'verify_totp') {
    $tfmChk = new TwoFAModel();
    $hasAny2faForSetup = false;
    try {
        $__t = $tfmChk->getTOTP($uid);
        $hasAny2faForSetup = ($__t && $__t['enabled']) || $tfmChk->hasPasskey($uid);
    } catch (Throwable $e) {
        $hasAny2faForSetup = true;
    }
    if ($hasAny2faForSetup && !Security::reauthValid('settings_change')) {
        Auth::clearTotpSetup();
        jsonOut(['ok' => false, 'error' => '認証の有効期限が切れました。2段階認証の設定を最初からやり直してください。'], 403);
    }
    $rl = Security::rate('otp', 'user:'.$uid);
    if ($rl->isBlocked()) {
        jsonOut(['ok' => false, 'error' => '試行回数が多すぎます。しばらく経ってから再度お試しください。'], 429);
    }
    $secret = Auth::totpSetupSecret();
    $code   = trim((string)($_POST['code'] ?? ''));
    $step   = null;
    if ($secret !== '' && TOTP::verify($secret, $code, $step)) {
        $rl->recordSuccess();
        if ($hasAny2faForSetup && !Security::consumeReauth('settings_change')) {
            jsonOut(['ok' => false, 'error' => '認証の有効期限が切れました。2段階認証の設定を最初からやり直してください。'], 403);
        }
        $db = Database::getInstance();
        try {
            $db->beginTransaction();
            $tfm = new TwoFAModel();
            $tfm->saveTOTP($uid, $secret);
            $codes = $tfm->enableTOTP($uid);
            if (!Auth::acceptOtpStep($uid, (int)$step, 'settings:'.$uid)) {
                throw new RuntimeException('otp step rejected');
            }
            $db->commit();
        } catch (Throwable $e) {
            DbTx::safeRollback($db);
            appLog('error', 'TOTP enable failed: ' . get_class($e));
            jsonOut(['ok' => false, 'error' => '2段階認証の設定に失敗しました。もう一度お試しください。', 'totp' => 'setup'], 500);
        }
        Auth::clearTotpSetup();
        if (!Vault::put('totp_backup_codes', json_encode($codes))) {
            jsonOut(['ok' => false, 'error' => 'バックアップコードを安全に保存できませんでした。2段階認証を再設定してください。'], 500);
        }
        $backupNonce = bin2hex(random_bytes(16));
        $_SESSION['totp_backup_nonce'] = $backupNonce;
        $_SESSION['totp_backup_at']    = time();
        jsonOut(['ok' => true, 'totp' => 'backup', 'k' => $backupNonce]);
    }
    if ($secret === '') {
        jsonOut(['ok' => false, 'error' => '設定の有効期限が切れました。最初からやり直してください。'], 400);
    }
    $rl->recordFailure();
    jsonOut(['ok' => false, 'error' => 'コードが正しくありません。', 'totp' => 'setup'], 400);
}
if ($action === 'disable_totp') {
    if (!Security::consumeReauth('settings_change')) {
        $_SESSION['settings_intent']    = 'disable_totp';
        $_SESSION['settings_intent_at'] = time();
        jsonOut(['ok' => false, 'require_reauth' => true, 'purpose' => 'settings_change', 'error' => 'この操作には再認証が必要です。認証ダイアログを開きます。'], 403);
    }
    (new TwoFAModel())->disableTOTP($uid);
    unset($_SESSION['settings_intent']);
    jsonOut(['ok' => true, 'message' => 'TOTP（認証アプリ）を無効にしました。']);
}
if ($action === 'regenerate_backup_codes') {
    if (!Security::reauthValid('settings_change')) {
        $_SESSION['settings_intent']    = 'regenerate_backup_codes';
        $_SESSION['settings_intent_at'] = time();
        unset($_SESSION['settings_intent_data']);
        jsonOut(['ok' => false, 'require_reauth' => true, 'purpose' => 'settings_change', 'error' => 'この操作には再認証が必要です。認証後にもう一度お試しください。'], 403);
    }
    try {
        $codes = (new TwoFAModel())->regenerateBackupCodes($uid);
    } catch (Throwable $e) {
        appLog('error', 'regenerate_backup_codes: ' . get_class($e));
        jsonOut(['ok' => false, 'error' => 'バックアップコードの再生成に失敗しました。'], 500);
    }
    if (!Vault::put('totp_backup_codes', json_encode($codes))) {
        jsonOut(['ok' => false, 'error' => 'バックアップコードを安全に保存できませんでした。もう一度お試しください。'], 500);
    }
    Security::consumeReauth('settings_change');
    $backupNonce = bin2hex(random_bytes(16));
    $_SESSION['totp_backup_nonce'] = $backupNonce;
    $_SESSION['totp_backup_at']    = time();
    jsonOut(['ok' => true, 'totp' => 'backup', 'k' => $backupNonce]);
}

// ----- パスキー設定 -----
if ($action === 'delete_passkey') {
    if (!Security::consumeReauth('settings_change')) {
        $_SESSION['settings_intent']      = 'delete_passkey';
        $_SESSION['settings_intent_data'] = (int)($_POST['passkey_id'] ?? 0);
        $_SESSION['settings_intent_at']   = time();
        jsonOut(['ok' => false, 'require_reauth' => true, 'purpose' => 'settings_change', 'error' => 'この操作には再認証が必要です。認証ダイアログを開きます。'], 403);
    }
    unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data']);
    $ok = (new TwoFAModel())->deletePasskey((int)($_POST['passkey_id'] ?? 0), $uid);
    if ($ok) {
        try { Database::getInstance()->prepare('DELETE FROM user_trusted_devices WHERE user_id=?')->execute([$uid]); }
        catch (Throwable $e) { appLog('error', 'passkey delete trusted-device revoke: ' . get_class($e)); }
        Auth::clearTrustedDeviceCookie();
        Audit::log('passkey_deleted', $uid, 'trusted devices revoked');
    }
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? 'パスキーを削除しました。' : '削除に失敗しました。',
        'error'   => $ok ? null : '削除に失敗しました。',
    ], $ok ? 200 : 400);
}
if ($action === 'passkey_register_complete') {
    $tfmPk = new TwoFAModel();
    $pkTotp = null; $pkTotpBroken = false;
    try { $pkTotp = $tfmPk->getTOTP($uid); } catch (Throwable $e) { $pkTotpBroken = true; }
    if ((($pkTotp && $pkTotp['enabled']) || $pkTotpBroken || $tfmPk->hasPasskey($uid)) && !Security::reauthValid('settings_change')) {
        unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data']);
        jsonOut(['ok' => false, 'require_reauth' => true, 'purpose' => 'settings_change', 'error' => 'パスキーの追加には再認証が必要です。認証後にもう一度お試しください。'], 403);
    }
    $cj = json_decode((string)($_POST['credential_json'] ?? '{}'), true);
    if (!is_array($cj)) $cj = [];
    $response = is_array($cj['response'] ?? null) ? $cj['response'] : [];
    $devName  = mb_substr(trim((string)($_POST['device_name'] ?? 'デバイス')), 0, 100);
    $ok = false; $msg = 'パスキーデータが不正です。';
    if (!Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''))) {
        $msg = pwFailMessage();
    } else {
        $challenge = Security::peekChallenge('pk_register');
        if ($challenge === null) {
            $msg = 'ページの有効期限が切れました。再読み込みしてください。';
        } else {
            Security::clearChallenge('pk_register');
            $res = WebAuthn::parseRegistrationCredential(
                jsonStr($response['clientDataJSON'] ?? ''),
                jsonStr($response['publicKey'] ?? ($response['attestationObject'] ?? '')),
                $challenge
            );
            if (!$res['ok']) {
                $msg = 'パスキー登録に失敗しました: '.($res['error'] ?: '検証に失敗しました');
            } else {
                $credId = $res['credId'] !== '' ? $res['credId'] : (trim(jsonStr($cj['rawId'] ?? '')) ?: '');
                if ($credId === '') {
                    $msg = 'クレデンシャルIDが取得できませんでした。';
                } elseif ((new TwoFAModel())->findByCredentialAny($credId, jsonStr($cj['rawId'] ?? ''), $uid) !== null) {
                    $msg = 'このパスキーは既に登録されています。';
                } else {
                    $ok = (new TwoFAModel())->savePasskey($uid, $credId, (string)$res['pem'], (int)$res['signCount'], $devName);
                    if ($ok) {
                        Audit::log('passkey_registered', $uid);
                        Security::consumeReauth('settings_change');
                    }
                    $msg = $ok ? 'パスキーを登録しました。' : '登録に失敗しました。';
                }
            }
        }
    }
    jsonOut(['ok' => $ok, 'message' => $msg, 'error' => $ok ? null : $msg], $ok ? 200 : 400);
}

// ----- 信頼済みデバイス -----
if ($action === 'register_trusted_device') {
    $devName = mb_substr(trim((string)($_POST['trusted_device_name'] ?? '')), 0, 100);
    $tfx = null; $tfxBroken = false;
    try { $tfx = (new TwoFAModel())->getTOTP($uid); } catch (Throwable $e) { $tfxBroken = true; }
    $hasAny2fa = ($tfx && $tfx['enabled']) || $tfxBroken || (new TwoFAModel())->hasPasskey($uid);
    if (!$hasAny2fa) {
        jsonOut(['ok' => false, 'error' => '信頼済みデバイスは2段階認証（TOTPまたはパスキー）を有効にしてから登録できます。'], 400);
    }
    if (!Security::reauthValid('settings_change')) {
        unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data']);
        jsonOut(['ok' => false, 'require_reauth' => true, 'purpose' => 'settings_change', 'error' => 'この操作には再認証が必要です。認証後に、もう一度「このデバイスを登録」を押してください。'], 403);
    }
    if (!Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''))) {
        jsonOut(['ok' => false, 'error' => pwFailMessage()], 401);
    }
    if ($devName === '') {
        jsonOut(['ok' => false, 'error' => 'デバイス名を入力してください。'], 400);
    }
    Security::consumeReauth('settings_change');
    $ok = Auth::registerTrustedDevice($uid, $devName);
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? '信頼済みデバイスを登録しました。' : '信頼済みデバイスの登録に失敗しました。',
        'error'   => $ok ? null : '信頼済みデバイスの登録に失敗しました。',
    ], $ok ? 200 : 500);
}
if ($action === 'save_trusted_device_enabled') {
    $want = !empty($_POST['trusted_device_enabled']);
    if ($want && !Security::reauthValid('settings_change')) {
        unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data']);
        jsonOut(['ok' => false, 'require_reauth' => true, 'purpose' => 'settings_change', 'error' => 'この操作には再認証が必要です。認証後に、もう一度保存してください。'], 403);
    }
    if (!Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''))) {
        jsonOut(['ok' => false, 'error' => pwFailMessage()], 401);
    }
    if ($want) Security::consumeReauth('settings_change');
    if ((new TwoFAModel())->setTrustedDeviceEnabled($uid, $want)) {
        if (!$want) {
            try { Database::getInstance()->prepare('DELETE FROM user_trusted_devices WHERE user_id=?')->execute([$uid]); }
            catch (Throwable $e) { appLog('error', 'trusted device disable revoke: ' . get_class($e)); }
            Auth::clearTrustedDeviceCookie();
        }
        Audit::log($want ? 'trusted_device_enabled' : 'trusted_device_disabled', $uid, $want ? '' : 'devices revoked');
        jsonOut(['ok' => true, 'message' => '信頼済みデバイス設定を保存しました。']);
    }
    jsonOut(['ok' => false, 'error' => '信頼済みデバイス設定の保存に失敗しました。'], 500);
}
if ($action === 'delete_trusted_device') {
    if (!Security::reauthValid('settings_change')) {
        unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data']);
        jsonOut(['ok' => false, 'require_reauth' => true, 'purpose' => 'settings_change', 'error' => 'この操作には再認証が必要です。認証後にもう一度お試しください。'], 403);
    }
    $ok = (new TrustedDeviceModel())->deleteById((int)($_POST['trusted_device_id'] ?? 0), $uid);
    if ($ok) {
        Security::consumeReauth('settings_change');
        Audit::log('trusted_device_deleted', $uid);
    }
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? '信頼済みデバイスを削除しました。' : '信頼済みデバイスの削除に失敗しました。',
        'error'   => $ok ? null : '信頼済みデバイスの削除に失敗しました。',
    ], $ok ? 200 : 400);
}

// ----- ネイティブクライアント向け長期デバイスセッション -----
if ($action === 'issue_device_session') {
    if (!Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''))) {
        jsonOut(['ok' => false, 'error' => pwFailMessage()], 401);
    }
    $devName = (string)($_POST['device_name'] ?? '');
    $ttlRaw  = isset($_POST['ttl_days']) && $_POST['ttl_days'] !== '' ? (int)$_POST['ttl_days'] : null;
    $res = DeviceSession::issue($uid, $devName, $ttlRaw);
    jsonOut($res, !empty($res['ok']) ? 200 : 400);
}
if ($action === 'revoke_device_session') {
    if (!empty($_POST['revoke_all'])) {
        if (!Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''))) {
            jsonOut(['ok' => false, 'error' => pwFailMessage()], 401);
        }
        $count = DeviceSession::revokeAll($uid);
        Audit::log('device_session_revoked_all', $uid, 'count=' . $count);
        jsonOut(['ok' => true, 'revoked_count' => $count, 'message' => 'すべてのデバイスセッションを解除しました。']);
    }
    $sid = (int)($_POST['device_session_id'] ?? 0);
    $ok  = DeviceSession::revokeById($sid, $uid);
    if ($ok) Audit::log('device_session_revoked', $uid, 'id=' . $sid);
    jsonOut([
        'ok'      => $ok,
        'message' => $ok ? 'デバイスセッションを解除しました。' : 'デバイスセッションの解除に失敗しました。',
        'error'   => $ok ? null : '該当するデバイスセッションが見つかりません。',
    ], $ok ? 200 : 404);
}

// ----- 共通再認証フロー -----
if ($action === 'reauth_select') {
    $purpose = (string)($_POST['reauth_purpose'] ?? '');
    if (!in_array($purpose, Security::PURPOSES, true)) {
        jsonOut(['ok' => false, 'error' => '不正な認証要求です。'], 400);
    }
    $_SESSION['reauth_purpose']            = $purpose;
    $_SESSION['reauth_method']             = ($_POST['reauth_method'] ?? 'totp') === 'passkey' ? 'passkey' : 'totp';
    $_SESSION['reauth_extra']              = (string)($_POST['reauth_extra'] ?? '');
    $_SESSION['reauth_export_wallet_id']   = (int)($_POST['export_wallet_id'] ?? 0);
    $_SESSION['reauth_export_period_from'] = trim((string)($_POST['export_period_from'] ?? ''));
    $_SESSION['reauth_export_period_to']   = trim((string)($_POST['export_period_to'] ?? ''));
    jsonOut(['ok' => true, 'purpose' => $purpose]);
}

if ($action === 'reauth_totp_verify') {
    $rl = Security::rate('reauth', 'user:'.$uid);
    $purpose = trim((string)($_POST['reauth_purpose'] ?? ''));
    if ($purpose === '') $purpose = (string)($_SESSION['reauth_purpose'] ?? '');
    self_bind_reauth_params();
    if ($rl->isBlocked()) {
        jsonOut(['ok' => false, 'error' => '試行回数が多すぎます。しばらく経ってから再度お試しください。'], 429);
    }
    if (!in_array($purpose, Security::PURPOSES, true)) {
        $rl->recordFailure();
        jsonOut(['ok' => false, 'error' => 'コードが正しくありません。使用済みのコードは再利用できません。次のコードをお試しください。'], 401);
    }
    $_SESSION['reauth_purpose'] = $purpose;
    if (!Auth::verifyReauth(trim((string)($_POST['code'] ?? '')))) {
        $rl->recordFailure();
        jsonOut(['ok' => false, 'error' => 'コードが正しくありません。使用済みのコードは再利用できません。次のコードをお試しください。'], 401);
    }
    $rl->recordSuccess();
    doReauthSuccessApi($uid, $purpose);
}

if ($action === 'reauth_passkey_verify') {
    $rl = Security::rate('reauth', 'user:'.$uid);
    $purpose = trim((string)($_POST['reauth_purpose'] ?? ''));
    if ($purpose === '') $purpose = (string)($_SESSION['reauth_purpose'] ?? '');
    self_bind_reauth_params();
    if ($rl->isBlocked()) {
        jsonOut(['ok' => false, 'error' => '試行回数が多すぎます。しばらく経ってから再度お試しください。'], 429);
    }
    if (!in_array($purpose, Security::PURPOSES, true)) {
        $rl->recordFailure();
        jsonOut(['ok' => false, 'error' => '不正な認証要求です。'], 400);
    }
    $_SESSION['reauth_purpose'] = $purpose;
    $cj = json_decode((string)($_POST['credential_json'] ?? '{}'), true);
    if (!is_array($cj)) $cj = [];
    $response = is_array($cj['response'] ?? null) ? $cj['response'] : [];
    $credId = trim(jsonStr($cj['id'] ?? ''));
    $rawId  = trim(jsonStr($cj['rawId'] ?? ''));
    $pk     = (new TwoFAModel())->findByCredentialAny($credId, $rawId, $uid);
    $challenge = Security::peekChallenge('reauth');
    if ($challenge === null) {
        $rl->recordFailure();
        jsonOut(['ok' => false, 'error' => 'ページの有効期限が切れました。再度認証してください。', 'reauth_challenge' => Security::ensureChallenge('reauth')], 401);
    }
    if (!$pk || (int)$pk['user_id'] !== $uid) {
        $rl->recordFailure();
        Security::clearChallenge('reauth');
        jsonOut(['ok' => false, 'error' => 'パスキーが一致しません。', 'reauth_challenge' => Security::ensureChallenge('reauth')], 401);
    }
    $res = WebAuthn::verifyAssertion(
        (string)$pk['public_key'], (int)($pk['sign_count'] ?? 0), $challenge,
        jsonStr($response['clientDataJSON'] ?? ''),
        jsonStr($response['authenticatorData'] ?? ''),
        jsonStr($response['signature'] ?? '')
    );
    Security::clearChallenge('reauth');
    if (!$res['ok']) {
        $rl->recordFailure();
        jsonOut(['ok' => false, 'error' => $res['error'] ?: 'パスキー認証に失敗しました。', 'reauth_challenge' => Security::ensureChallenge('reauth')], 401);
    }
    if (!empty($res['signCountWarning'])) Audit::log('passkey_sign_count_regression', $uid);
    (new TwoFAModel())->updateSignCount((string)$pk['credential_id'], (int)$res['signCount'], $uid);
    $rl->recordSuccess();
    doReauthSuccessApi($uid, $purpose);
}

// ----- バックアップZIP・PW.txt ダウンロード -----
if ($action === 'backup_download') {
    if (!Security::reauthValid('backup_full')) {
        jsonOut(['ok' => false, 'error' => '認証の有効期限が切れました。再度認証してください。'], 403);
    }
    $bpw = Auth::backupPassword();
    if ($bpw === '') {
        jsonOut(['ok' => false, 'error' => 'セッションが無効または期限切れです。再度認証してください。'], 403);
    }
    Audit::log('backup_zip_download', $uid);
    outputPasswordZip($uid, (string)($_SESSION['username'] ?? 'user'), $bpw);
}
if ($action === 'backup_pw_download') {
    if (!Security::reauthValid('backup_full')) {
        jsonOut(['ok' => false, 'error' => '認証の有効期限が切れました。再度認証してください。'], 403);
    }
    $bpw = Auth::backupPassword();
    if ($bpw === '') {
        jsonOut(['ok' => false, 'error' => 'セッションが無効または期限切れです。再度認証してください。'], 403);
    }
    $safeUser = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($_SESSION['username'] ?? 'user'));
    if ($safeUser === '') $safeUser = 'user';
    $fname = 'okodukai-'.date('YmdHis').'-'.$safeUser.'-pw.txt';
    Audit::log('backup_pw_download', $uid);
    Auth::releaseUserWriteLock($uid);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    while (ob_get_level() > 0) @ob_end_clean();
    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.$fname.'"');
    echo "お小遣い帳バックアップパスワード\nユーザー: ".$safeUser."\n生成日時: ".date('Y/m/d H:i:s')."\n\nパスワード: $bpw\n";
    exit;
}

// ----- 家計簿データ削除 -----
if ($action === 'delete_all_confirmed') {
    if (($_POST['confirm_text'] ?? '') !== 'DELETE') {
        jsonOut(['ok' => false, 'error' => '"DELETE"と入力してください。'], 400);
    }
    if (!Security::consumeReauth('delete_all')) {
        jsonOut(['ok' => false, 'error' => '認証の有効期限が切れました。再度認証してください。'], 403);
    }
    try {
        (new DataModel())->deleteAllData($uid);
        jsonOut(['ok' => true, 'message' => '家計簿データを削除しました。']);
    } catch (Throwable $e) {
        appLog('error', 'delete_all: ' . get_class($e));
        jsonOut(['ok' => false, 'error' => '削除中にエラーが発生しました。'], 500);
    }
}

// ----- パスワード変更 -----
if ($action === 'change_password') {
    $newPw  = (string)($_POST['new_password'] ?? '');
    $newPw2 = (string)($_POST['new_password_confirm'] ?? '');
    if ($newPw !== $newPw2) {
        jsonOut(['ok' => false, 'error' => '確認用パスワードが一致しません。'], 400);
    }
    $curPw = (string)($_POST['current_password'] ?? '');
    if ($curPw === '') {
        jsonOut(['ok' => false, 'error' => '現在のパスワードを入力してください。'], 400);
    }
    if (!Security::consumeReauth('password_change')) {
        jsonOut(['ok' => false, 'error' => '認証の有効期限が切れました。再度認証してください。'], 403);
    }
    $res = Auth::changePasswordWithReencrypt($uid, $curPw, $newPw);
    jsonOut([
        'ok'      => (bool)$res['success'],
        'message' => $res['message'],
        'error'   => $res['success'] ? null : $res['message'],
    ], $res['success'] ? 200 : 400);
}

// ----- CSVインポート -----
if ($action === 'cancel_import') {
    $tmp = $_SESSION['import_tmp_path'] ?? '';
    if (is_string($tmp) && $tmp !== '' && is_file($tmp)) @unlink($tmp);
    unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
    jsonOut(['ok' => true, 'message' => 'インポートをキャンセルしました。']);
}
if ($action === 'import_csv') {
    $tmpPath    = (string)($_SESSION['import_tmp_path'] ?? '');
    $uploadedAt = (int)($_SESSION['import_uploaded_at'] ?? 0);
    if ($tmpPath && is_file($tmpPath) && (time() - $uploadedAt) <= 600) {
        $rows = parseCsvFile($tmpPath);
        @unlink($tmpPath);
        unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
        if ($rows === 'too_many') {
            jsonOut(['ok' => false, 'error' => 'CSVの行数が多すぎます（最大 '.DataModel::MAX_IMPORT_ROWS.' 行）。分割して取り込んでください。'], 400);
        }
        if (is_array($rows)) {
            try {
                $r = (new DataModel())->importTransactions($uid, $rows);
                Audit::log('csv_import', $uid, "ok={$r['ok']} err={$r['err']}");
                jsonOut(['ok' => true, 'message' => "インポート完了: {$r['ok']}件成功、{$r['err']}件スキップ"]);
            } catch (Throwable $e) {
                appLog('error', 'import_csv: ' . get_class($e));
                jsonOut(['ok' => false, 'error' => 'インポート中にエラーが発生しました。'], 500);
            }
        }
        jsonOut(['ok' => false, 'error' => 'CSVの読み込みに失敗しました（ヘッダ行を確認してください）。'], 400);
    }
    if ($tmpPath !== '' && is_file($tmpPath)) @unlink($tmpPath);
    unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
    jsonOut(['ok' => false, 'error' => 'インポートファイルが見つからないか有効期限が切れています。再度アップロードしてください。'], 400);
}
if ($action === 'import_upload') {
    $file = $_FILES['csv_file'] ?? null;
    if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
        && !empty($file['tmp_name']) && is_uploaded_file($file['tmp_name'])
        && ($file['size'] ?? 0) > 0 && ($file['size'] ?? 0) <= 5 * 1024 * 1024
        && strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION)) === 'csv') {
        if (!Security::reauthValid('import')) {
            jsonOut(['ok' => false, 'error' => '認証の有効期限が切れました。再度認証してください。'], 403);
        }
        $old = $_SESSION['import_tmp_path'] ?? '';
        if ($old && is_file($old)) @unlink($old);
        unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
        $dest = sys_get_temp_dir().'/kakeibo_import_'.$uid.'_'.bin2hex(random_bytes(16)).'.csv';
        if (move_uploaded_file($file['tmp_name'], $dest)) {
            @chmod($dest, 0600);
            if (!Security::consumeReauth('import')) {
                @unlink($dest);
                jsonOut(['ok' => false, 'error' => '認証の有効期限が切れました。再度認証してください。'], 403);
            }
            $_SESSION['import_tmp_path']    = $dest;
            $_SESSION['import_uploaded_at'] = time();
            $_SESSION['import_tmp_name']    = mb_substr(pathinfo((string)$file['name'], PATHINFO_FILENAME), 0, 64);
            jsonOut(['ok' => true, 'reauth_done' => 'import']);
        }
        jsonOut(['ok' => false, 'error' => 'ファイルのアップロードに失敗しました。'], 500);
    }
    jsonOut(['ok' => false, 'error' => 'CSVファイル（5MBまで）を選択してください。'], 400);
}

jsonOut(['ok' => false, 'error' => '不明なアクションです。'], 404);
