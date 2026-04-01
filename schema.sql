-- ============================================
-- お小遣い帳データベース スキーマ v2
-- MariaDB 10.5
-- ============================================

CREATE DATABASE IF NOT EXISTS kakeibo
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE kakeibo;

-- ユーザーテーブル
CREATE TABLE IF NOT EXISTS users (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    user_salt     VARCHAR(64)  NOT NULL,          -- 暗号化補助ソルト (hex32byte=64文字)
    created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ウォレット（入出金先）テーブル
CREATE TABLE IF NOT EXISTS wallets (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT NOT NULL,
    type            ENUM('cash', 'prepaid', 'gift') NOT NULL DEFAULT 'cash',
    name_enc        TEXT NOT NULL,                -- 暗号化された名称
    gift_number_enc TEXT DEFAULT NULL,            -- 暗号化されたギフト番号（giftのみ使用）
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_id (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- カテゴリテーブル
CREATE TABLE IF NOT EXISTS categories (
    id       INT AUTO_INCREMENT PRIMARY KEY,
    user_id  INT NOT NULL,
    name_enc TEXT NOT NULL,                       -- 暗号化されたカテゴリ名
    type     ENUM('income', 'expense') NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_id (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 取引（収支）テーブル
CREATE TABLE IF NOT EXISTS transactions (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT NOT NULL,
    wallet_id       INT NOT NULL,
    category_id     INT NOT NULL,
    amount_enc      TEXT NOT NULL,                -- 暗号化された金額
    description_enc TEXT NOT NULL,               -- 暗号化されたメモ
    t_date          DATE NOT NULL,               -- ソート・集計用（平文）
    type            ENUM('income', 'expense') NOT NULL,  -- 計算高速化のため平文
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_date  (user_id, t_date),
    INDEX idx_user_type  (user_id, type),
    INDEX idx_wallet     (wallet_id),
    INDEX idx_category   (category_id),
    FOREIGN KEY (user_id)    REFERENCES users(id)        ON DELETE CASCADE,
    FOREIGN KEY (wallet_id)  REFERENCES wallets(id)      ON DELETE RESTRICT,
    FOREIGN KEY (category_id) REFERENCES categories(id)  ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================
-- DBユーザー作成（本番環境用）
-- ============================================
-- CREATE USER IF NOT EXISTS 'kakeibo_user'@'localhost' IDENTIFIED BY 'YOUR_DB_PASSWORD';
-- GRANT SELECT, INSERT, UPDATE, DELETE ON kakeibo.* TO 'kakeibo_user'@'localhost';
-- FLUSH PRIVILEGES;

-- v2: notesカラム追加
ALTER TABLE transactions ADD COLUMN IF NOT EXISTS notes_enc TEXT DEFAULT NULL AFTER description_enc;

-- 2FA (TOTP) テーブル
CREATE TABLE IF NOT EXISTS user_2fa (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL UNIQUE,
    secret_enc TEXT NOT NULL,
    enabled    TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- パスキー (WebAuthn) テーブル
CREATE TABLE IF NOT EXISTS user_passkeys (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    user_id             INT NOT NULL,
    credential_id       VARCHAR(512) NOT NULL UNIQUE,
    public_key          TEXT NOT NULL,
    sign_count          BIGINT NOT NULL DEFAULT 0,
    device_name_enc     TEXT DEFAULT NULL,
    created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_used_at        DATETIME DEFAULT NULL,
    INDEX idx_user_id (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ユーザー設定テーブル
CREATE TABLE IF NOT EXISTS user_settings (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL UNIQUE,
    theme      ENUM('dark','light','system') NOT NULL DEFAULT 'system',
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v3: バックアップコード、パスキーのみ許可設定
ALTER TABLE user_2fa ADD COLUMN IF NOT EXISTS backup_codes_enc TEXT DEFAULT NULL;
ALTER TABLE user_settings ADD COLUMN IF NOT EXISTS passkey_skip_2fa TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE user_settings ADD COLUMN IF NOT EXISTS trusted_device_enabled TINYINT(1) NOT NULL DEFAULT 0;

-- v4: 再認証セッション（削除・エクスポート用）
CREATE TABLE IF NOT EXISTS reauth_sessions (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    token      VARCHAR(64) NOT NULL UNIQUE,
    purpose    VARCHAR(50) NOT NULL,  -- 'delete_wallet', 'delete_all', 'backup'
    payload    TEXT DEFAULT NULL,     -- JSON: 追加データ（wallet_id等）
    expires_at DATETIME NOT NULL,
    INDEX idx_token (token),
    INDEX idx_user (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v5: 信頼済みデバイス（パスキー非対応デバイス向け）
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
