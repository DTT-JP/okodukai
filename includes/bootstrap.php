<?php
/**
 * アプリケーション初期化
 */

// ★ 何より先にエラー表示を止める（設定読込の失敗時に内部パスを露出させない）
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

/** 起動不能時の汎用500（詳細はサーバログのみ） */
function bootFatal(string $logMessage): never {
    error_log('okodukai boot failure: ' . $logMessage);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
    }
    echo '<!doctype html><meta charset="UTF-8"><title>エラー</title><p>サーバの設定に問題があります。管理者に連絡してください。</p>';
    exit;
}

// 設定ファイル探索（優先順）。いずれも存在しなければ起動しない（fail-closed）
$__candidates = array_filter([
    (string)getenv('OKODUKAI_CONFIG'),                 // 明示指定
    __DIR__ . '/../../../config/config.php',           // 旧版互換: Web公開領域の外
    __DIR__ . '/../../config/config.php',              // 旧版互換
    __DIR__ . '/../config/config.php',                 // 同梱（.htaccessで保護）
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

// ログ出力先（既定: アプリ位置の2つ上の log/）
define('APP_ERROR_LOG', CONFIG_LOG_FILE !== '' ? CONFIG_LOG_FILE : dirname(__DIR__, 3) . '/log/okodukai.log');

/**
 * クライアントIP。通常は REMOTE_ADDR。TRUST_PROXY=1 のときのみ、直前のプロキシが付与した
 * X-Forwarded-For の最後の要素を採用（レンタルサーバ等で REMOTE_ADDR が内部IP固定になる環境向け）。
 */
function clientIp(): string {
    $ra = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (defined('TRUST_PROXY') && TRUST_PROXY) {
        $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff !== '') {
            $parts = array_map('trim', explode(',', $xff));
            $last  = end($parts);
            if ($last !== false && filter_var($last, FILTER_VALIDATE_IP)) return $last;
        }
    }
    return $ra;
}

/** HTTPS判定（X-Forwarded-Proto は TRUST_PROXY 設定時のみ信頼） */
function isHttps(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if (TRUST_PROXY && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') return true;
    return false;
}

// セキュリティヘッダ（全レスポンス共通）
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: geolocation=(), camera=(), microphone=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com https://cdn.jsdelivr.net; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'self'; frame-ancestors 'none'; object-src 'none'");
    if (isHttps()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// セキュアなセッション設定
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', (string)SESSION_ABSOLUTE_LIFETIME);
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => isHttps(),
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_name('KAKEIBO_SID');
session_start();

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
    $clean = static fn(string $s): string => substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s) ?? '', 0, 500);
    $line = sprintf("[%s] [%s] %s | ip=%s | uri=%s\n",
        date('Y-m-d H:i:s'), strtoupper($level), $clean($message),
        $clean(clientIp() ?: '-'),
        $clean(strtok((string)($_SERVER['REQUEST_URI'] ?? '-'), '?') ?: '-'));
    $dir = dirname(APP_ERROR_LOG);
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    if (is_dir($dir) && @file_put_contents(APP_ERROR_LOG, $line, FILE_APPEND | LOCK_EX) !== false) return;
    error_log(rtrim($line));
}

/** エラーページ表示（同階層の {code}.html を優先） */
function renderHttpErrorPage(int $statusCode, ?string $safeMessage = null): never {
    if (!headers_sent()) http_response_code($statusCode);
    $root = dirname(__DIR__);
    $file = $root . '/' . $statusCode . '.html';
    if (is_file($file)) {
        header('Content-Type: text/html; charset=UTF-8');
        readfile($file);
        exit;
    }
    $msg = $safeMessage ?: 'エラーが発生しました。時間をおいて再度お試しください。';
    echo '<!doctype html><html lang="ja"><meta charset="UTF-8"><title>エラー</title><body>'
        .'<h1>エラーが発生しました</h1><p>'.h($msg).'</p><p><a href="index.php">index.phpに戻る</a></p></body></html>';
    exit;
}

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
set_exception_handler(function (Throwable $e): void {
    appLog('error', sprintf('%s: %s in %s:%d', get_class($e), $e->getMessage(), basename($e->getFile()), $e->getLine()));
    while (ob_get_level() > 0) @ob_end_clean(); // 描画途中の出力を破棄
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
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), $token)) {
        renderHttpErrorPage(403);
    }
}
