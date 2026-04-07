<?php
/**
 * アプリケーション初期化
 */

// 設定ファイル読み込み（Web公開領域外から）
// 本番環境では実際のパスに変更すること
$configPath = __DIR__ . '/../../../config/config.php';
if (!file_exists($configPath)) {
    // フォールバック：同ディレクトリ内のconfig
    $configPath = __DIR__ . '/../../config/config.php';
}
require_once $configPath;

// エラー表示を抑止（ユーザーには生エラーを見せない）
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

// ログ出力先（index.php から見て ../../log/okodukai.log）
define('APP_ERROR_LOG', dirname(__DIR__) . '/../../log/okodukai.log');

// セキュアなセッション設定
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_secure', isset($_SERVER['HTTPS']) ? 1 : 0);
ini_set('session.use_strict_mode', 1);
ini_set('session.gc_maxlifetime', SESSION_LIFETIME);

session_name('KAKEIBO_SID');
session_start();

// クラスのオートロード（helpers を先に読み込み redirect() を使えるようにする）
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/encryption.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/models.php';
require_once __DIR__ . '/totp.php';

// CSRF対策：トークン生成
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ログイン済みの場合、DBからテーマ設定をセッションに反映（毎リクエスト）
if (!empty($_SESSION['user_id']) && !empty($_SESSION['enc_key'])) {
    try {
        $__db = Database::getInstance();
        $__st = $__db->prepare('SELECT theme FROM user_settings WHERE user_id=?');
        $__st->execute([(int)$_SESSION['user_id']]);
        $__row = $__st->fetch();
        $_SESSION['theme'] = $__row ? $__row['theme'] : 'system';
        unset($__db, $__st, $__row);
    } catch (Exception $e) {
        $_SESSION['theme'] = $_SESSION['theme'] ?? 'system';
    }
}

/**
 * CSRF検証
 */
function verifyCsrf(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        renderHttpErrorPage(403);
    }
}

/**
 * アプリログ（追記）
 */
function appLog(string $level, string $message): void {
    $dir = dirname(APP_ERROR_LOG);
    if (!is_dir($dir)) return;
    $ts = date('Y-m-d H:i:s');
    $uri = $_SERVER['REQUEST_URI'] ?? '-';
    $ip  = $_SERVER['REMOTE_ADDR'] ?? '-';
    $line = sprintf("[%s] [%s] %s | ip=%s | uri=%s\n", $ts, strtoupper($level), $message, $ip, $uri);
    @file_put_contents(APP_ERROR_LOG, $line, FILE_APPEND | LOCK_EX);
}

/**
 * エラーページ表示（同階層の {code}.html を優先）
 */
function renderHttpErrorPage(int $statusCode, ?string $safeMessage = null): never {
    http_response_code($statusCode);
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
    appLog('error', sprintf('%s: %s in %s:%d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
    renderHttpErrorPage(500, 'エラーが発生しました。');
});

register_shutdown_function(function (): void {
    $e = error_get_last();
    if (!$e) return;
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!in_array($e['type'], $fatalTypes, true)) return;
    appLog('fatal', sprintf('%s in %s:%d', $e['message'], $e['file'], $e['line']));
    if (!headers_sent()) renderHttpErrorPage(500, 'エラーが発生しました。');
});
