<?php
/**
 * データベース接続クラス（シングルトン）
 */
class Database {
    private static ?PDO $instance = null;

    private function __construct() {}
    private function __clone() {}

    public static function getInstance(): PDO {
        if (self::$instance === null) {
            try {
                self::$instance = self::createConnection();
            } catch (PDOException $e) {
                error_log('DB Connection Error: ' . $e->getMessage());
                throw new RuntimeException('データベース接続に失敗しました。');
            }
        }
        return self::$instance;
    }

    /** 新しい接続を作る（commit 成否の確認など、シングルトンとは独立した接続が必要な場合用） */
    public static function createConnection(): PDO {
        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=%s',
            DB_HOST, DB_NAME, DB_CHARSET
        );
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        return new PDO($dsn, DB_USER, DB_PASS, $options);
    }
}

/**
 * トランザクション所有権のヘルパー。
 * 外側トランザクションが無ければ通常のトランザクション、あれば SAVEPOINT を使う。
 */
final class DbTx {
    /** @return array{0:bool,1:?string} [この呼び出しがトランザクションを所有するか, セーブポイント名] */
    public static function begin(PDO $db): array {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            return [true, null];
        }
        $sp = 'okodukai_sp_' . bin2hex(random_bytes(6));
        $db->exec('SAVEPOINT ' . $sp);
        return [false, $sp];
    }

    /** 所有していれば commit、そうでなければセーブポイントを解放 */
    public static function commit(PDO $db, array $tx): void {
        [$own, $sp] = $tx;
        if ($own) { $db->commit(); return; }
        if ($sp !== null) $db->exec('RELEASE SAVEPOINT ' . $sp);
    }

    /** ロールバック自体の失敗で元の例外を隠さないための安全版 */
    public static function safeRollback(PDO $db): void {
        if (!$db->inTransaction()) return;
        try {
            $db->rollBack();
        } catch (Throwable $e) {
            if (function_exists('appLog')) appLog('error', 'rollback failed: ' . get_class($e));
        }
    }

    /** 所有していれば rollback、そうでなければセーブポイントまで巻き戻す */
    public static function rollback(PDO $db, array $tx): void {
        [$own, $sp] = $tx;
        if ($own) {
            if ($db->inTransaction()) {
                try { $db->rollBack(); } catch (Throwable $e) { /* サーバ側で既にロールバック済み */ }
            }
            return;
        }
        if ($sp !== null) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT ' . $sp);
                $db->exec('RELEASE SAVEPOINT ' . $sp);
            } catch (Throwable $e) {
                // セーブポイントが消えている = サーバ側でトランザクション全体が失われた可能性。
                // ここで握りつぶすと部分取込みが起きるため、呼び出し側に中断させる。
                throw new RuntimeException('savepoint rollback failed', 0, $e);
            }
        }
    }
}
