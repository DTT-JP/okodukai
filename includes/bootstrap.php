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
        http_response_code(403);
        die('不正なリクエストです。');
    }
}
