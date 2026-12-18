<?php
/**
 * セキュリティ監査ログ（DB audit_log + アプリログ）
 * 秘密値・平文データは記録しない。失敗してもアプリ動作は止めない。
 */
final class Audit {
    public static function log(string $event, ?int $userId = null, string $detail = ''): void {
        $uid = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : (isset($_SESSION['pending_uid']) ? (int)$_SESSION['pending_uid'] : null));
        // 制御文字を除去し、UTF-8として不正なバイト列は置換してから長さ制限する（DBのutf8mb4エラー防止）
        $detail = mb_substr(mb_convert_encoding(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $detail) ?? '', 'UTF-8', 'UTF-8'), 0, 250, 'UTF-8');
        $event  = mb_substr(mb_convert_encoding($event, 'UTF-8', 'UTF-8'), 0, 40, 'UTF-8');
        appLog('audit', "$event uid=" . ($uid ?? '-') . ($detail !== '' ? " $detail" : ''));
        try {
            Database::getInstance()->prepare('INSERT INTO audit_log (user_id,event,ip,detail) VALUES (?,?,?,?)')
                ->execute([$uid, $event, mb_substr(clientIp(), 0, 45, 'UTF-8'), $detail]);
        } catch (Throwable $e) {
            appLog('error', 'audit_log write failed: ' . get_class($e));
        }
    }
}
