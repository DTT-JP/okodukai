-- ============================================
-- お小遣い帳データベース スキーマ v3（新規インストール用）
-- 対応: MariaDB 10.5+（動作確認 10.11） / MySQL 8.0+
-- 既存の旧バージョンDBを更新する場合は、このファイルではなく
-- migrations/001_upgrade_from_v1.sql を使用してください（データは削除されません）。
-- ============================================

CREATE DATABASE IF NOT EXISTS kakeibo
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE kakeibo;

-- ユーザー
CREATE TABLE IF NOT EXISTS users (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    username       VARCHAR(50)  NOT NULL,
    password_hash  VARCHAR(255) NOT NULL,
    user_salt      VARCHAR(64)  NOT NULL,                 -- 鍵導出ソルト (hex 32byte)
    enc_fmt        TINYINT      NOT NULL DEFAULT 1,       -- 1=旧形式データ(要移行) / 3=新形式(v3)
    fmt_mac        CHAR(64)     NULL,                     -- 形式ステータスのMAC（ダウングレード改ざん検知）
    pwd_changed_at BIGINT       NOT NULL DEFAULT 0,       -- パスワード変更時刻(UNIX)。これより前のセッションは無効
    auth_epoch     CHAR(32)     NOT NULL DEFAULT '',      -- 認証世代トークン。パスワード変更で更新（同一秒の競合も検知）
    created_at     DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ウォレット
CREATE TABLE IF NOT EXISTS wallets (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT NOT NULL,
    type            ENUM('cash', 'prepaid', 'gift') NOT NULL DEFAULT 'cash',
    name_enc        TEXT NOT NULL,
    gift_number_enc TEXT DEFAULT NULL,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_id (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- カテゴリ
CREATE TABLE IF NOT EXISTS categories (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    name_enc   TEXT NOT NULL,
    type       ENUM('income', 'expense') NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_id (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 取引（type / t_date / wallet_id / category_id は暗号文のAADに束縛され、改ざんが検知される）
CREATE TABLE IF NOT EXISTS transactions (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT NOT NULL,
    wallet_id       INT NOT NULL,
    category_id     INT NOT NULL,
    amount_enc      TEXT NOT NULL,
    description_enc TEXT NOT NULL,
    notes_enc       TEXT DEFAULT NULL,
    t_date          DATE NOT NULL,
    type            ENUM('income', 'expense') NOT NULL,
    idempotency_key VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL, -- Androidオフライン同期の再送防止用UUID（Web/CSV等はNULL）
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_user_idempotency (user_id, idempotency_key),
    INDEX idx_user_date (user_id, t_date),
    INDEX idx_user_type (user_id, type),
    INDEX idx_wallet    (wallet_id),
    INDEX idx_category  (category_id),
    FOREIGN KEY (user_id)     REFERENCES users(id)       ON DELETE CASCADE,
    FOREIGN KEY (wallet_id)   REFERENCES wallets(id)     ON DELETE RESTRICT,
    FOREIGN KEY (category_id) REFERENCES categories(id)  ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2FA (TOTP)
CREATE TABLE IF NOT EXISTS user_2fa (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    user_id          INT NOT NULL UNIQUE,
    secret_enc       TEXT NOT NULL,
    enabled          TINYINT(1) NOT NULL DEFAULT 0,
    backup_codes_enc TEXT DEFAULT NULL,
    last_otp_step    BIGINT NOT NULL DEFAULT 0,             -- 使用済みTOTP step（セッションをまたぐリプレイ防止）
    created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- パスキー (WebAuthn)
CREATE TABLE IF NOT EXISTS user_passkeys (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT NOT NULL,
    credential_id   VARCHAR(1364) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE, -- base64url(1023byte) まで。大文字小文字を区別
    public_key      TEXT NOT NULL,
    sign_count      BIGINT NOT NULL DEFAULT 0,
    device_name_enc TEXT DEFAULT NULL,
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_used_at    DATETIME DEFAULT NULL,
    INDEX idx_user_id (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ユーザー設定
CREATE TABLE IF NOT EXISTS user_settings (
    id                     INT AUTO_INCREMENT PRIMARY KEY,
    user_id                INT NOT NULL UNIQUE,
    theme                  ENUM('dark','light','system') NOT NULL DEFAULT 'system',
    passkey_skip_2fa       TINYINT(1) NOT NULL DEFAULT 0,   -- 非推奨（互換のため残置・未使用）
    trusted_device_enabled TINYINT(1) NOT NULL DEFAULT 0,
    updated_at             DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 信頼済みデバイス（2FA免除）
CREATE TABLE IF NOT EXISTS user_trusted_devices (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT NOT NULL,
    selector        VARCHAR(64) NOT NULL UNIQUE,
    token_hash      CHAR(64) NOT NULL,
    device_name_enc TEXT NOT NULL,
    expires_at      DATETIME NOT NULL,
    last_used_at    DATETIME DEFAULT NULL,
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_expires (user_id, expires_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ネイティブクライアント向け長期デバイスセッション（トークン＋復号鍵再開）
CREATE TABLE IF NOT EXISTS user_device_sessions (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT NOT NULL,
    selector        VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    token_hash      CHAR(64) NOT NULL,
    auth_epoch      CHAR(32) NOT NULL DEFAULT '',
    device_name_enc TEXT NOT NULL,
    expires_at      DATETIME NOT NULL,
    last_used_at    DATETIME DEFAULT NULL,
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_expires (user_id, expires_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- レート制限（includes/security.php）
CREATE TABLE IF NOT EXISTS login_attempts (
    bucket       VARCHAR(191) NOT NULL PRIMARY KEY,
    failures     INT NOT NULL DEFAULT 0,
    locked_until DATETIME DEFAULT NULL,
    last_attempt DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- データ移行ゲート用（includes/migration.php）: 並行移行の排他ロック
CREATE TABLE IF NOT EXISTS enc_migration_lock (
    uid      INT NOT NULL PRIMARY KEY,
    token    CHAR(32) NOT NULL,
    taken_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- データ移行ゲート用: 変換結果の一時置き場（成功時はコミット内で削除、失敗時も削除。本番列は最後まで不変）
CREATE TABLE IF NOT EXISTS enc_migration_staging (
    sid     BIGINT AUTO_INCREMENT PRIMARY KEY,
    uid     INT NOT NULL,
    tbl     VARCHAR(64) NOT NULL,
    pk      INT NOT NULL,
    fld     VARCHAR(24) NOT NULL,
    old_enc MEDIUMTEXT NOT NULL,
    new_enc MEDIUMTEXT NOT NULL,
    UNIQUE KEY uk_cell (uid, tbl, pk, fld)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- セキュリティ監査ログ（秘密値・平文データは記録しない。FKなし = ユーザー削除後も証跡が残る）
CREATE TABLE IF NOT EXISTS audit_log (
    id      BIGINT AUTO_INCREMENT PRIMARY KEY,
    ts      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    user_id INT NULL,
    event   VARCHAR(40) NOT NULL,
    ip      VARCHAR(45) NOT NULL DEFAULT '',
    detail  VARCHAR(255) NOT NULL DEFAULT '',
    INDEX idx_ts (ts),
    INDEX idx_user (user_id, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================
-- DBユーザー（アプリ用）: データ操作権限のみ。実行時にDDLは行いません。
-- ============================================
-- CREATE USER IF NOT EXISTS 'kakeibo_user'@'localhost' IDENTIFIED BY '<強いパスワード>';
-- GRANT SELECT, INSERT, UPDATE, DELETE ON kakeibo.* TO 'kakeibo_user'@'localhost';
-- FLUSH PRIVILEGES;
