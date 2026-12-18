-- ============================================================
-- 旧バージョン(v1: okodukai-main) のDBを v3 対応へ上げるための「追加のみ」のSQL
--
--  * 既存のテーブル・データは DROP / DELETE しません。列と表を追加し、
--    新しく追加した列の NULL を既定値へ正規化するだけです。
--  * 何度実行しても安全です（列・索引の存在を information_schema で確認）。
--  * 実行は DB 管理者権限（アプリ用の kakeibo_user ではなく root 等）で行ってください。
--  * MariaDB 10.5+ と MySQL 8.0+ の両方で動作します。
--  * 実行前に必ず mysqldump でバックアップを取ってください（README 参照）。
--
--  使い方:  mariadb -u root -p kakeibo < migrations/001_upgrade_from_v1.sql
--           mysql   -u root -p kakeibo < migrations/001_upgrade_from_v1.sql
-- ============================================================

-- 対象DBはコマンドラインで指定する（USE で名前を固定しない）

-- 列・索引を「無い場合だけ」追加するための補助プロシージャ
DROP PROCEDURE IF EXISTS okodukai_add_column;
DROP PROCEDURE IF EXISTS okodukai_add_unique_index;
DROP PROCEDURE IF EXISTS okodukai_fix_credential_id;
DROP PROCEDURE IF EXISTS okodukai_fix_audit_ts;

DELIMITER $$
CREATE PROCEDURE okodukai_add_column(IN p_table VARCHAR(64), IN p_column VARCHAR(64), IN p_definition TEXT)
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_column
    ) THEN
        SET @okodukai_ddl = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_column, '` ', p_definition);
        PREPARE okodukai_stmt FROM @okodukai_ddl;
        EXECUTE okodukai_stmt;
        DEALLOCATE PREPARE okodukai_stmt;
    END IF;
END$$

CREATE PROCEDURE okodukai_add_unique_index(IN p_table VARCHAR(64), IN p_column VARCHAR(64))
BEGIN
    -- 「その列1列だけ」の完全な UNIQUE 索引が無い場合だけ追加する（複合索引・前方一致索引では不十分）
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS s
        WHERE s.TABLE_SCHEMA = DATABASE() AND s.TABLE_NAME = p_table
          AND s.COLUMN_NAME = p_column AND s.NON_UNIQUE = 0
          AND s.SEQ_IN_INDEX = 1 AND s.SUB_PART IS NULL
          AND NOT EXISTS (
              SELECT 1 FROM information_schema.STATISTICS s2
              WHERE s2.TABLE_SCHEMA = s.TABLE_SCHEMA AND s2.TABLE_NAME = s.TABLE_NAME
                AND s2.INDEX_NAME = s.INDEX_NAME AND s2.SEQ_IN_INDEX <> 1
          )
    ) THEN
        SET @okodukai_idx = CONCAT('uk_', p_column);
        SET @okodukai_n = 0;
        WHILE EXISTS (
            SELECT 1 FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND INDEX_NAME = @okodukai_idx
        ) DO
            SET @okodukai_n = @okodukai_n + 1;
            SET @okodukai_idx = CONCAT('uk_', p_column, '_', @okodukai_n);
        END WHILE;
        SET @okodukai_ddl = CONCAT('ALTER TABLE `', p_table, '` ADD UNIQUE INDEX `', @okodukai_idx, '` (`', p_column, '`)');
        PREPARE okodukai_stmt FROM @okodukai_ddl;
        EXECUTE okodukai_stmt;
        DEALLOCATE PREPARE okodukai_stmt;
    END IF;
END$$

-- WebAuthn の credential_id は最大1023バイト（base64urlで1364文字）。大文字小文字を区別する ascii_bin に揃える
CREATE PROCEDURE okodukai_fix_credential_id()
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_passkeys' AND COLUMN_NAME = 'credential_id'
          AND (CHARACTER_MAXIMUM_LENGTH < 1364 OR CHARACTER_SET_NAME <> 'ascii' OR COLLATION_NAME <> 'ascii_bin')
    ) THEN
        ALTER TABLE user_passkeys
            MODIFY credential_id VARCHAR(1364) CHARACTER SET ascii COLLATE ascii_bin NOT NULL;
    END IF;
END$$

-- audit_log.ts の 2038年問題（TIMESTAMP → DATETIME）
CREATE PROCEDURE okodukai_fix_audit_ts()
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_log'
          AND COLUMN_NAME = 'ts' AND DATA_TYPE = 'timestamp'
    ) THEN
        ALTER TABLE audit_log MODIFY ts DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP;
    END IF;
END$$
DELIMITER ;

-- 旧コードが実行時に作っていた/要求していた列（無ければ追加）
CALL okodukai_add_column('transactions',  'notes_enc',              'TEXT NULL');
CALL okodukai_add_column('user_2fa',      'backup_codes_enc',       'TEXT NULL');
CALL okodukai_add_column('user_2fa',      'last_otp_step',          'BIGINT NOT NULL DEFAULT 0');
UPDATE user_2fa SET last_otp_step = 0 WHERE last_otp_step IS NULL;
CALL okodukai_add_column('user_settings', 'passkey_skip_2fa',       'TINYINT(1) NOT NULL DEFAULT 0');
CALL okodukai_add_column('user_settings', 'trusted_device_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');

-- 新しい列: 既存ユーザーは enc_fmt=1（旧形式）になり、次回ログイン時の移行ゲートで v3 へ変換される
CALL okodukai_add_column('users', 'enc_fmt',        'TINYINT NOT NULL DEFAULT 1');
CALL okodukai_add_column('users', 'fmt_mac',        'CHAR(64) NULL');
CALL okodukai_add_column('users', 'pwd_changed_at', 'BIGINT NOT NULL DEFAULT 0');
CALL okodukai_add_column('users', 'auth_epoch',     CONCAT('CHAR(32) NOT NULL DEFAULT ', QUOTE('')));

-- ユーザー名の一意性（既にあれば何もしない）
-- ※ 重複データがあるとここで失敗します。その場合は先に重複を解消してください。
CALL okodukai_add_unique_index('users', 'username');
CALL okodukai_fix_credential_id();
CALL okodukai_fix_audit_ts();
CALL okodukai_add_unique_index('user_passkeys', 'credential_id');

DROP PROCEDURE IF EXISTS okodukai_add_column;
DROP PROCEDURE IF EXISTS okodukai_add_unique_index;
DROP PROCEDURE IF EXISTS okodukai_fix_credential_id;
DROP PROCEDURE IF EXISTS okodukai_fix_audit_ts;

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
    ts      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    user_id INT NULL,
    event   VARCHAR(40) NOT NULL,
    ip      VARCHAR(45) NOT NULL DEFAULT '',
    detail  VARCHAR(255) NOT NULL DEFAULT '',
    INDEX idx_ts (ts),
    INDEX idx_user (user_id, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 確認用（実行後に確認）: enc_fmt=1 のユーザーが「未移行」、3 が「移行済み」
-- SELECT id, username, enc_fmt FROM users;
