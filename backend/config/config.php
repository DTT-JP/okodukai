<?php
/**
 * 設定ファイル（Web公開領域外に配置すること）
 * 本番環境では /var/www/config/ 等、public_html の外に配置する
 *
 * 秘密値は環境変数で渡すことを推奨する（config.php は更新時に上書きされ得るため）。
 *   OKODUKAI_SYSTEM_KEY        必須。暗号化のシステム鍵
 *   OKODUKAI_LEGACY_SYSTEM_KEY 旧形式データを移行する場合のみ。旧バージョンのシステム鍵
 *   OKODUKAI_DB_PASS           DBパスワード
 *   OKODUKAI_LOG_FILE          アプリログの出力先（任意）
 *   OKODUKAI_TRUST_PROXY       リバースプロキシ配下なら 1
 *   OKODUKAI_ALLOWED_ORIGINS   FE/BE別オリジン時の許可オリジン（カンマ区切り、例: https://app.example.com）
 *   OKODUKAI_COOKIE_SAMESITE   CookieのSameSite（既定 Lax。別オリジンHTTPS時は None）
 */

/** 環境変数を読む（未設定・空文字は $default）。設定ファイル内だけで使うローカル関数 */
$__env = static function (string $name, ?string $default = null): ?string {
    $v = getenv($name);
    return ($v === false || $v === '') ? $default : $v;
};

// システム共通暗号化キー（必須。既定のプレースホルダでは起動しない = fail-closed）
$__sysKey = $__env('OKODUKAI_SYSTEM_KEY');
if ($__sysKey === null) {
    throw new RuntimeException('OKODUKAI_SYSTEM_KEY が設定されていません。環境変数か config.php で必ず指定してください。');
}
define('SYSTEM_ENCRYPTION_KEY', $__sysKey);
unset($__sysKey);

// 旧形式（v1/v2）データの移行に使う「旧バージョンのシステム鍵」。
// 鍵を変更していなければ現行キーと同じでよい（未指定時は現行キー）。
define('LEGACY_SYSTEM_ENCRYPTION_KEY', $__env('OKODUKAI_LEGACY_SYSTEM_KEY', SYSTEM_ENCRYPTION_KEY));

// データベース設定
define('DB_HOST', 'localhost');
define('DB_NAME', 'kakeibo');
define('DB_USER', 'kakeibo_user');
$__dbPassDefault = 'YOUR_DB_PASSWORD';
$__dbPass = $__env('OKODUKAI_DB_PASS', $__dbPassDefault);
define('DB_PASS', $__dbPass);
unset($__dbPass, $__dbPassDefault);
define('DB_CHARSET', 'utf8mb4');

// セッション設定
define('SESSION_LIFETIME', 3600); // 1時間
define('SESSION_ABSOLUTE_LIFETIME', 21600); // 6時間（ログインからの絶対上限）
define('PENDING_LIFETIME', 900); // 2FA待ち・移行ゲートのアイドル有効期限（15分）

// 同一ホストに複数インストールする場合の Cookie 名分離（既定のままで通常は問題ない）
// define('SESSION_COOKIE_NAME', 'KAKEIBO_SID');
// define('VAULT_COOKIE_NAME', 'KAKEIBO_VK');
// define('TRUSTED_DEVICE_COOKIE_NAME', 'okodukai_trusted_device');

// FE/BE 分離（クロスオリジン）設定
// 同一オリジン配置なら空文字のままで動作します。
// 別ドメインのフロントエンドを許可する場合のみ、完全一致オリジンをカンマ区切りで指定してください。
define('ALLOWED_ORIGINS', (string)$__env('OKODUKAI_ALLOWED_ORIGINS', 'https://okodukai.dttjp.com'));
// 別ドメインHTTPS運用時は 'None' を指定（Secure属性も必須になります）
define('SESSION_COOKIE_SAMESITE', (string)$__env('OKODUKAI_COOKIE_SAMESITE', 'Lax'));

// アプリログ（空ならアプリ位置の2つ上の log/okodukai.log）
define('CONFIG_LOG_FILE', (string)$__env('OKODUKAI_LOG_FILE', ''));

// リバースプロキシ（Cloudflare Origin Rules / X-Forwarded-*）を信頼するか。
// Cloudflare 経由運用時は 1 を推奨（直接公開時は 0）。
define('TRUST_PROXY', $__env('OKODUKAI_TRUST_PROXY', '1') === '1');

// パスキー（WebAuthn）の origin / RP ID。
// FE (okodukai.dttjp.com) と BE (api.dttjp.com/okodukai/v1) 分離時は FE 側のドメインを明示する。
define('WEBAUTHN_ORIGIN', (string)$__env('OKODUKAI_WEBAUTHN_ORIGIN', 'https://okodukai.dttjp.com'));
define('WEBAUTHN_RP_ID', (string)$__env('OKODUKAI_WEBAUTHN_RP_ID', 'okodukai.dttjp.com'));
// パスキー認証時にユーザー確認（生体認証/PIN）を必須にするか（既定は互換性のため任意）
define('WEBAUTHN_REQUIRE_UV', $__env('OKODUKAI_WEBAUTHN_REQUIRE_UV', '0') === '1');

// アプリケーション設定
define('APP_NAME', 'お小遣い帳');
define('APP_VERSION', '2.0.1'); // 互換用（未使用）。表示バージョンは includes/version.php（CI生成）を参照します

// タイムゾーン
date_default_timezone_set('Asia/Tokyo');

unset($__env);

// ネイティブクライアント向け長期デバイスセッションの既定有効日数（1〜365、既定 180）
// define('DEVICE_SESSION_TTL_DAYS', 180);
