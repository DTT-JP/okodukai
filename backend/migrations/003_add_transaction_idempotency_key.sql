-- ============================================================
-- マイグレーション 003: 取引への冪等キー列追加（Androidオフライン同期の二重登録防止）
--
--  * 既存のテーブル・データは DROP / DELETE しません。列と索引を追加するだけです。
--  * 何度実行しても安全です（列・索引の存在を information_schema で確認）。
--  * 実行は DB 管理者権限（アプリ用の kakeibo_user ではなく root 等）で行ってください。
--  * MariaDB 10.5+ と MySQL 8.0+ の両方で動作します。
--  * 実行前に必ず mysqldump でバックアップを取ってください（README 参照）。
--  * 本マイグレーションを適用してから、冪等キー対応の backend/api.php をデプロイしてください
--    （逆順だと新規取引の INSERT が失敗します）。
--
--  使い方:  mariadb -u root -p kakeibo < migrations/003_add_transaction_idempotency_key.sql
--           mysql   -u root -p kakeibo < migrations/003_add_transaction_idempotency_key.sql
-- ============================================================

-- 対象DBはコマンドラインで指定する（USE で名前を固定しない）
DROP PROCEDURE IF EXISTS okodukai_add_column;
DROP PROCEDURE IF EXISTS okodukai_add_tx_idempotency_index;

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

CREATE PROCEDURE okodukai_add_tx_idempotency_index()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'transactions' AND INDEX_NAME = 'uk_user_idempotency'
    ) THEN
        ALTER TABLE transactions ADD UNIQUE KEY uk_user_idempotency (user_id, idempotency_key);
    END IF;
END$$
DELIMITER ;

CALL okodukai_add_column('transactions', 'idempotency_key', 'VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL');
CALL okodukai_add_tx_idempotency_index();

DROP PROCEDURE IF EXISTS okodukai_add_column;
DROP PROCEDURE IF EXISTS okodukai_add_tx_idempotency_index;
