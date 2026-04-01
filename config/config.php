<?php
/**
 * 設定ファイル（Web公開領域外に配置すること）
 * 本番環境では /var/www/config/ 等、public_html の外に配置する
 */

// システム共通暗号化キー（本番では必ず変更すること）
define('SYSTEM_ENCRYPTION_KEY', 'YOUR_SUPER_SECRET_SYSTEM_KEY_CHANGE_THIS_32CH');

// データベース設定
define('DB_HOST', 'localhost');
define('DB_NAME', 'kakeibo');
define('DB_USER', 'kakeibo_user');
define('DB_PASS', 'YOUR_DB_PASSWORD');
define('DB_CHARSET', 'utf8mb4');

// セッション設定
define('SESSION_LIFETIME', 3600); // 1時間

// アプリケーション設定
define('APP_NAME', 'お小遣い帳');
define('APP_VERSION', '1.0.1');

// タイムゾーン
date_default_timezone_set('Asia/Tokyo');
