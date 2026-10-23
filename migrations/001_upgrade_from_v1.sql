-- ============================================================
-- 旧バージョン(v1: okodukai-main) のDBを v3 対応へ上げるための「追加のみ」のSQL
--
--  * 既存のテーブル・データは一切 DROP / DELETE / UPDATE しません（列と表を追加するだけ）。
--  * 何度実行しても安全です（IF NOT EXISTS）。
--  * 実行は DB 管理者権限（アプリ用の kakeibo_user ではなく root 等）で行ってください。
--  * MariaDB 10.5+ 専用構文（ADD COLUMN IF NOT EXISTS）を使っています。MySQL では動きません。
--  * 実行前に必ず mysqldump でバックアップを取ってください（README 参照）。
--
--  使い方:  mariadb -u root -p kakeibo < migrations/001_upgrade_from_v1.sql
-- ============================================================

USE kakeibo;

-- 旧コードが実行時に作っていた/要求していた列（無ければ追加）
ALTER TABLE transactions   ADD COLUMN IF NOT EXISTS notes_enc TEXT DEFAULT NULL;
ALTER TABLE user_2fa       ADD COLUMN IF NOT EXISTS backup_codes_enc TEXT DEFAULT NULL;
ALTER TABLE user_settings  ADD COLUMN IF NOT EXISTS passkey_skip_2fa TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE user_settings  ADD COLUMN IF NOT EXISTS trusted_device_enabled TINYINT(1) NOT NULL DEFAULT 0;

-- 新しい列: 既存ユーザーは enc_fmt=1（旧形式）になり、次回ログイン時の移行ゲートで v3 へ変換される
ALTER TABLE users ADD COLUMN IF NOT EXISTS enc_fmt        TINYINT  NOT NULL DEFAULT 1;
ALTER TABLE users ADD COLUMN IF NOT EXISTS fmt_mac        CHAR(64) NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS pwd_changed_at BIGINT   NOT NULL DEFAULT 0;

-- ユーザー名の一意性（既にあれば何もしない）
-- ※ 重複データがあるとここで失敗します。その場合は先に重複を解消してください。
ALTER TABLE users ADD UNIQUE INDEX IF NOT EXISTS uk_username (username);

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

CREATE TABLE IF NOT EXISTS login_attempts (
    bucket       VARCHAR(191) NOT NULL PRIMARY KEY,
    failures     INT NOT NULL DEFAULT 0,
    locked_until DATETIME DEFAULT NULL,
    last_attempt DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS enc_migration_lock (
    uid      INT NOT NULL PRIMARY KEY,
    token    CHAR(32) NOT NULL,
    taken_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS audit_log (
    id      BIGINT AUTO_INCREMENT PRIMARY KEY,
    ts      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    user_id INT NULL,
    event   VARCHAR(40) NOT NULL,
    ip      VARCHAR(45) NOT NULL DEFAULT '',
    detail  VARCHAR(255) NOT NULL DEFAULT '',
    INDEX idx_ts (ts),
    INDEX idx_user (user_id, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 確認用（実行後に確認）: enc_fmt=1 のユーザーが「未移行」、3 が「移行済み」
-- SELECT id, username, enc_fmt FROM users;
