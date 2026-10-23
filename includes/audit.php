<?php
/**
 * セキュリティ監査ログ（DB audit_log + アプリログ）
 * 秘密値・平文データは記録しない。失敗してもアプリ動作は止めない。
 */
final class Audit {
    public static function log(string $event, ?int $userId = null, string $detail = ''): void {
        $uid = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : (isset($_SESSION['pending_uid']) ? (int)$_SESSION['pending_uid'] : null));
        $detail = substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $detail) ?? '', 0, 250);
        appLog('audit', "$event uid=" . ($uid ?? '-') . ($detail !== '' ? " $detail" : ''));
        try {
            Database::getInstance()->prepare('INSERT INTO audit_log (user_id,event,ip,detail) VALUES (?,?,?,?)')
                ->execute([$uid, substr($event, 0, 40), substr(clientIp(), 0, 45), $detail]);
        } catch (Throwable $e) {
            appLog('error', 'audit_log write failed: ' . get_class($e));
        }
    }
}
