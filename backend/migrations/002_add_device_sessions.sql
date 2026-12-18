-- ============================================
-- マイグレーション 002: ネイティブクライアント向け長期デバイスセッション
-- 既存データ・既存テーブルは一切変更・削除しません。
-- ============================================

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
