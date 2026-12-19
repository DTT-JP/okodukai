<?php
/**
 * アプリケーション初期化
 */

// ★ 何より先にエラー表示を止める（設定読込の失敗時に内部パスを露出させない）
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);
if (function_exists('mb_internal_encoding')) mb_internal_encoding('UTF-8');

/** 起動不能時の汎用500（詳細はサーバログのみ） */
function bootFatal(string $logMessage): never {
    error_log('okodukai boot failure: ' . $logMessage);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
    }
    if (defined('OKODUKAI_API_MODE') && OKODUKAI_API_MODE) {
        if (!headers_sent()) header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'error' => 'サーバの設定に問題があります。管理者に連絡してください。'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo '<!doctype html><meta charset="UTF-8"><title>エラー</title><p>サーバの設定に問題があります。管理者に連絡してください。</p>';
    exit;
}

// リリース番号 / API バージョン（CI が生成。config.php とは別管理）
require_once __DIR__ . '/version.php';

// 設定ファイル探索（優先順）。いずれも存在しなければ起動しない（fail-closed）
//  - v1本番配置（includes を公開領域の外に置く運用）: 5階層上の config/config.php
//  - backend/ をそのまま配置した運用: includes の1つ上 = backend/config/config.php
$__candidates = array_filter([
    (string)getenv('OKODUKAI_CONFIG'),                 // 明示指定
    __DIR__ . '/../../../../../config/config.php',        // v1
    __DIR__ . '/../config/config.php',                    // backend同梱構成
]);
$__configPath = null;
foreach ($__candidates as $__c) {
    if (is_file($__c)) { $__configPath = $__c; break; }
}
if ($__configPath === null) bootFatal('config.php が見つかりません。');
try {
    require_once $__configPath;
} catch (Throwable $e) {
    bootFatal($e->getMessage());
}
unset($__candidates, $__c, $__configPath);

// 旧バージョンの config.php でも起動できるよう、新設定の既定値を補う（既存データとの互換）
foreach ([
    'CONFIG_LOG_FILE'           => '',
    'PENDING_LIFETIME'          => 900,
    'TRUST_PROXY'               => false,
    'SESSION_ABSOLUTE_LIFETIME'  => 21600,
    'SESSION_LIFETIME'          => 3600,
    'DB_CHARSET'                => 'utf8mb4',
    'APP_NAME'                  => 'お小遣い帳',
    'APP_VERSION'               => '0.0.0',
    'ALLOWED_ORIGINS'           => '',
    'SESSION_COOKIE_SAMESITE'   => 'Lax',
] as $__name => $__default) {
    if (!defined($__name)) define($__name, $__default);
}
unset($__name, $__default);
if (!defined('LEGACY_SYSTEM_ENCRYPTION_KEY')) {
    define('LEGACY_SYSTEM_ENCRYPTION_KEY', SYSTEM_ENCRYPTION_KEY);
}

// 既定のプレースホルダ鍵では起動しない（DB流出時に全データを復号されるため）。
// ただし環境変数で明示的に指定された場合は、旧データ互換のため運用者の判断として許可する。
$__explicitKey = getenv('OKODUKAI_SYSTEM_KEY');
if (SYSTEM_ENCRYPTION_KEY === ''
    || (SYSTEM_ENCRYPTION_KEY === 'YOUR_SUPER_SECRET_SYSTEM_KEY_CHANGE_THIS_32CH'
        && $__explicitKey !== SYSTEM_ENCRYPTION_KEY)) {
    bootFatal('SYSTEM_ENCRYPTION_KEY が未設定または既定値です。OKODUKAI_SYSTEM_KEY を設定してください。');
}
unset($__explicitKey);
if (strlen(SYSTEM_ENCRYPTION_KEY) < 32) {
    error_log('SECURITY WARNING: SYSTEM_ENCRYPTION_KEY is shorter than 32 characters.');
}

// DBパスワードも既定プレースホルダのままでは起動しない（環境変数で明示指定された場合を除く）
$__explicitDbPass = getenv('OKODUKAI_DB_PASS');
if (defined('DB_PASS') && DB_PASS === 'YOUR_DB_PASSWORD' && $__explicitDbPass !== DB_PASS) {
    bootFatal('DB_PASS が既定値です。OKODUKAI_DB_PASS を設定してください。');
}
unset($__explicitDbPass);
if (!defined('PASSWORD_ARGON2ID')) {
    bootFatal('この PHP は Argon2id に非対応です（libargon2 が必要）。');
}
foreach (['openssl', 'mbstring'] as $__ext) {
    if (!extension_loaded($__ext)) bootFatal("{$__ext} 拡張が必要です。");
}
unset($__ext);

// ログ出力先（既定: アプリ位置の2つ上の log/）
define('APP_ERROR_LOG', (string)CONFIG_LOG_FILE !== '' ? (string)CONFIG_LOG_FILE : dirname(__DIR__, 3) . '/log/okodukai.log');

/**
 * クライアントIP。通常は REMOTE_ADDR。TRUST_PROXY=1 のときのみ、直前のプロキシが付与した
 * X-Forwarded-For の最後の要素を採用（レンタルサーバ等で REMOTE_ADDR が内部IP固定になる環境向け）。
 */
function clientIp(): string {
    $ra = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (defined('TRUST_PROXY') && TRUST_PROXY) {
        // Cloudflare (Origin Rules 経由含む) が付与する実クライアント IP を優先
        $cfIp = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP)) return $cfIp;
        $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff !== '') {
            $parts = array_map('trim', explode(',', $xff));
            $last  = end($parts);
            if ($last !== false && filter_var($last, FILTER_VALIDATE_IP)) return $last;
        }
    }
    return $ra;
}

/** セッション・認証系 Cookie 共通の SameSite 属性（設定値を検証して返す） */
function sessionCookieSameSite(): string {
    $v = defined('SESSION_COOKIE_SAMESITE') ? (string)SESSION_COOKIE_SAMESITE : 'Lax';
    return in_array($v, ['Lax', 'Strict', 'None'], true) ? $v : 'Lax';
}

/** HTTPS判定（X-Forwarded-Proto は TRUST_PROXY 設定時のみ信頼） */
function isHttps(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if (defined('TRUST_PROXY') && TRUST_PROXY
        && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') return true;
    return false;
}

// セキュリティヘッダ（全レスポンス共通）
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: geolocation=(), camera=(), microphone=()');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com https://cdn.jsdelivr.net; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'self'; frame-ancestors 'none'; object-src 'none'");
    if (isHttps()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    if (defined('OKODUKAI_API_MODE') && OKODUKAI_API_MODE && defined('ALLOWED_ORIGINS') && ALLOWED_ORIGINS !== '') {
        $__origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        $__allowed = array_filter(array_map('trim', explode(',', (string)ALLOWED_ORIGINS)));
        if ($__origin !== '' && in_array($__origin, $__allowed, true)) {
            header('Access-Control-Allow-Origin: ' . $__origin);
            header('Access-Control-Allow-Credentials: true');
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, X-Requested-With');
            header('Access-Control-Expose-Headers: Content-Disposition');
            header('Vary: Origin');
        }
        unset($__origin, $__allowed);
    }
}
if (defined('OKODUKAI_API_MODE') && OKODUKAI_API_MODE && ($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// セキュアなセッション設定
// session.auto_start=1 等で既にセッションが始まっている場合は、IDとデータを維持したまま閉じ、
// 安全な設定を適用して同じIDで開始し直す（ログイン状態を失わない）。
$__existingSessionId   = '';
$__existingSessionName = '';
if (session_status() === PHP_SESSION_ACTIVE) {
    $__existingSessionId   = session_id();
    $__existingSessionName = session_name();
    session_write_close();
}
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', (string)SESSION_ABSOLUTE_LIFETIME);
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => isHttps(),
    'httponly' => true,
    'samesite' => sessionCookieSameSite(),
]);
session_name($__existingSessionName !== ''
    ? $__existingSessionName
    : (defined('SESSION_COOKIE_NAME') ? (string)SESSION_COOKIE_NAME : 'KAKEIBO_SID'));
// 事前に開始されていたセッションは同じID・データのまま引き継ぐ
if ($__existingSessionId !== '') session_id($__existingSessionId);
if (session_start() !== true) {
    bootFatal('セッションを開始できませんでした（保存先の権限を確認してください）。');
}
unset($__existingSessionId, $__existingSessionName);

// 出力をバッファリング: 途中で例外（復号失敗＝改ざん検知など）が起きたとき、描画途中のページを破棄してクリーンな500を返すため
ob_start();

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/encryption.php';
require_once __DIR__ . '/vault.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/models.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/totp.php';

/**
 * アプリログ（追記）。改行は無害化（ログ行偽装防止）。ディレクトリが無ければ作成し、
 * それでも書けない場合は PHP の error_log にフォールバック（黙って消えない）。
 */
function appLog(string $level, string $message): void {
    $clean = static function (string $s): string {
        $s = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s) ?? '';
        $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8'); // 不正なバイト列を置換
        return mb_substr($s, 0, 500, 'UTF-8');
    };
    $line = sprintf("[%s] [%s] %s | ip=%s | uri=%s\n",
        date('Y-m-d H:i:s'), strtoupper($level), $clean($message),
        $clean(clientIp() ?: '-'),
        $clean(strtok((string)($_SERVER['REQUEST_URI'] ?? '-'), '?') ?: '-'));
    $dir = dirname(APP_ERROR_LOG);
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    if (is_dir($dir) && @file_put_contents(APP_ERROR_LOG, $line, FILE_APPEND | LOCK_EX) !== false) {
        @chmod(APP_ERROR_LOG, 0640); // ログに IP/URI が入るため他ユーザーから読めないようにする
        return;
    }
    error_log(rtrim($line));
}

// 放置された一時ファイル（インポートCSV・バックアップ作業ディレクトリ）の簡易掃除。
// セッションが自然GCされるとアプリ側の削除処理が走らないため、低確率で6時間超の残骸を消す。
try {
    if (random_int(1, 50) === 1) {
        $tmpRoot = sys_get_temp_dir();
        $cutoff  = time() - 6 * 3600; // 実行中のバックアップ等を巻き込まないよう十分な猶予を取る
        $targets = array_merge(
            (array)glob($tmpRoot.'/kakeibo_import_*'),
            (array)glob($tmpRoot.'/kakeibo_[0-9]*')
        );
        foreach ($targets as $target) {
            if (!is_string($target) || is_link($target)) continue; // symlink は辿らない
            $mtime = @filemtime($target);
            if ($mtime === false || $mtime >= $cutoff) continue;
            // 自分（Webサーバ実行ユーザー）が作ったものだけを対象にする。euid が不明なら掃除しない
            $euid = function_exists('posix_geteuid') ? posix_geteuid() : null;
            if ($euid === null) continue;
            $owner = @fileowner($target);
            if ($owner === false || $owner !== $euid) continue;
            if (is_file($target)) { @unlink($target); continue; }
            // /tmp は sticky bit 付きのため、他ユーザーがこのエントリを symlink に差し替えることはできない。
            // 直下の通常ファイルだけ削除する（再帰はしない）。
            if (is_dir($target)) {
                foreach ((array)glob($target.'/*') as $inner) {
                    if (!is_string($inner) || is_link($inner) || !is_file($inner)) continue;
                    if (@fileowner($inner) === $euid) @unlink($inner);
                }
                @rmdir($target);
            }
        }
    }
} catch (Throwable $e) { /* 掃除失敗は無視 */ }

/** エラーページ表示（同階層の {code}.html を優先） */
function renderHttpErrorPage(int $statusCode, ?string $safeMessage = null): never {
    if (!headers_sent()) http_response_code($statusCode);
    if (defined('OKODUKAI_API_MODE') && OKODUKAI_API_MODE) {
        if (!headers_sent()) header('Content-Type: application/json; charset=UTF-8');
        $defaultMsgs = [
            400 => '不正なリクエストです。',
            401 => '認証が必要です。',
            403 => 'アクセスが拒否されました。CSRFトークンが無効か期限切れの可能性があります。',
            404 => '指定されたエンドポイントが見つかりません。',
            500 => 'サーバ内部でエラーが発生しました。',
        ];
        echo json_encode([
            'ok' => false,
            'error' => $safeMessage ?: ($defaultMsgs[$statusCode] ?? 'エラーが発生しました。'),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    $root = dirname(__DIR__);
    $file = $root . '/' . $statusCode . '.html';
    if (is_file($file)) {
        if (!headers_sent()) header('Content-Type: text/html; charset=UTF-8');
        $html = (string)file_get_contents($file);
        // 静的ページ内の相対リンクを、現在のアプリベースに合わせる
        $base = h(appBase());
        echo str_replace(
            ['href="index.php?page=login"', 'href="index.php"'],
            ['href="'.$base.'index.php?page=login"', 'href="'.$base.'index.php"'],
            $html
        );
        exit;
    }
    $msg = $safeMessage ?: 'エラーが発生しました。時間をおいて再度お試しください。';
    echo '<!doctype html><html lang="ja"><meta charset="UTF-8"><title>エラー</title><body>'
        .'<h1>エラーが発生しました</h1><p>'.h($msg).'</p><p><a href="'.h(appBase()).'index.php">index.phpに戻る</a></p></body></html>';
    exit;
}

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
set_exception_handler(function (Throwable $e): void {
    appLog('error', sprintf('%s: %s in %s:%d', get_class($e), $e->getMessage(), basename($e->getFile()), $e->getLine()));
    while (ob_get_level() > 0) @ob_end_clean(); // 描画途中の出力を破棄
    // リクエスト途中でパスワード変更が完了した等でセッションが失効している場合は、
    // 復号失敗を 500 にせずログイン画面へ戻す（データは変更されていない）。
    if (!headers_sent()) {
        try {
            if (Auth::forceExpireIfStale()) {
                if (defined('OKODUKAI_API_MODE') && OKODUKAI_API_MODE) {
                    http_response_code(401);
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode(['ok' => false, 'auth_state' => 'login', 'error' => 'セッションの有効期限が切れました。再度ログインしてください。'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                redirect('index.php?page=login');
            }
        } catch (Throwable $e2) {
            appLog('error', 'stale-session recovery failed: ' . get_class($e2));
        }
    }
    renderHttpErrorPage(500, 'エラーが発生しました。');
});
register_shutdown_function(function (): void {
    $e = error_get_last();
    if (!$e) return;
    if (!in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
    appLog('fatal', sprintf('%s in %s:%d', $e['message'], basename($e['file']), $e['line']));
    while (ob_get_level() > 0) @ob_end_clean();
    if (!headers_sent()) renderHttpErrorPage(500, 'エラーが発生しました。');
});

// 入力の型・文字コード検査（配列入力・不正UTF-8 による TypeError/500 を 400 で拒否）
foreach ([$_GET, $_POST] as $__in) {
    foreach ($__in as $__k => $__v) {
        if (is_array($__v) || !is_string($__k) || !mb_check_encoding($__k, 'UTF-8') || !mb_check_encoding((string)$__v, 'UTF-8')) {
            renderHttpErrorPage(400);
        }
    }
}
unset($__in, $__k, $__v);

// 2FA待ち・移行ゲートの有効期限（放置された秘密値をセッションに残さない）
Auth::expirePending();

// CSRF対策：トークン生成
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// 認証済み/認証途中のページはブラウザキャッシュに残さない
if ((!empty($_SESSION['user_id']) || !empty($_SESSION['migrate_gate']) || !empty($_SESSION['pending_2fa'])) && !headers_sent()) {
    header('Cache-Control: no-store, private');
    header('Pragma: no-cache');
}

// ログイン済みの場合、DBからテーマ設定をセッションに反映
if (!empty($_SESSION['user_id'])) {
    try {
        $__st = Database::getInstance()->prepare('SELECT theme FROM user_settings WHERE user_id=?');
        $__st->execute([(int)$_SESSION['user_id']]);
        $__row = $__st->fetch();
        $_SESSION['theme'] = $__row ? $__row['theme'] : 'system';
        unset($__st, $__row);
    } catch (Exception $e) {
        $_SESSION['theme'] = $_SESSION['theme'] ?? 'system';
    }
}

/** CSRFトークン再生成（ログイン成立時など） */
function rotateCsrfToken(): void {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/** CSRF検証（不正は 403） */
function verifyCsrf(): void {
    $token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($token) || $token === ''
        || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), $token)) {
        renderHttpErrorPage(403);
    }
}
