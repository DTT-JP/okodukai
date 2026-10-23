<?php
/**
 * 設定ファイル（Web公開領域外に配置すること）
 * 本番環境では /var/www/config/ 等、public_html の外に配置する
 */

// システム共通暗号化キー（環境変数優先。本番では必ず変更すること）
$__sysKeyDefault = 'YOUR_SUPER_SECRET_SYSTEM_KEY_CHANGE_THIS_32CH';
$__sysKey = getenv('OKODUKAI_SYSTEM_KEY');
if ($__sysKey === false || $__sysKey === '') {
    $__sysKey = $__sysKeyDefault;
}
define('SYSTEM_ENCRYPTION_KEY', $__sysKey);
if ($__sysKey === $__sysKeyDefault) {
    error_log('SECURITY WARNING: SYSTEM_ENCRYPTION_KEY is the default placeholder. Set the OKODUKAI_SYSTEM_KEY environment variable.');
}
unset($__sysKey, $__sysKeyDefault);

// データベース設定
define('DB_HOST', 'localhost');
define('DB_NAME', 'kakeibo');
define('DB_USER', 'kakeibo_user');
$__dbPassDefault = 'YOUR_DB_PASSWORD';
$__dbPass = getenv('OKODUKAI_DB_PASS');
if ($__dbPass === false || $__dbPass === '') {
    $__dbPass = $__dbPassDefault;
}
define('DB_PASS', $__dbPass);
if ($__dbPass === $__dbPassDefault) {
    error_log('SECURITY WARNING: DB_PASS is the default placeholder. Set the OKODUKAI_DB_PASS environment variable.');
}
unset($__dbPass, $__dbPassDefault);
define('DB_CHARSET', 'utf8mb4');

// セッション設定
define('SESSION_LIFETIME', 3600); // 1時間
define('SESSION_ABSOLUTE_LIFETIME', 21600); // 6時間（ログインからの絶対上限）

// アプリケーション設定
define('APP_NAME', 'お小遣い帳');
define('APP_VERSION', '1.1.0');

// タイムゾーン
date_default_timezone_set('Asia/Tokyo');
