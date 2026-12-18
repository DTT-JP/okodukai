<?php
/**
 * セキュリティ共通ライブラリ
 * OTPリプレイガード / WebAuthnチャレンジ / 再認証 / レート制限
 *
 * bootstrap.php から helpers.php・database.php・models.php の後に読み込むこと。
 */

final class Security {
    public const REAUTH_TTL = 300; // 再認証の有効期間 5分

    public const PURPOSES = [
        'backup_full', 'backup_wallet', 'backup_period',
        'delete_wallet', 'delete_all', 'import', 'password_change', 'settings_change',
    ];

    private const CHALLENGE_TTL = 300; // WebAuthnチャレンジの有効期間 5分

    /**
     * OTPリプレイガード
     * 合致したTOTP stepが記憶済みの最大stepより大きい時のみtrueを返し、記憶を更新する
     * ctx: 'login' / 'reauth' / 'settings'
     */
    public static function isNewOtpStep(string $ctx, int $step): bool {
        if ($step <= 0) return false;
        $max = (int)($_SESSION['otp_high_water'][$ctx] ?? 0);
        if ($step <= $max) return false;
        $_SESSION['otp_high_water'][$ctx] = $step;
        return true;
    }

    /**
     * WebAuthnチャレンジを取得（5分以内の既存値は再利用、無ければ新規生成）
     * 返り値: base64(32byte)
     */
    public static function ensureChallenge(string $ctx): string {
        $now = time();
        $cur = $_SESSION['wa_challenges'][$ctx] ?? null;
        if (is_array($cur)
            && isset($cur['c'], $cur['t'])
            && is_string($cur['c'])
            && $cur['c'] !== ''
            && ($now - (int)$cur['t']) < self::CHALLENGE_TTL) {
            return $cur['c'];
        }
        $challenge = base64_encode(random_bytes(32));
        $_SESSION['wa_challenges'][$ctx] = ['c' => $challenge, 't' => $now];
        return $challenge;
    }

    /**
     * WebAuthnチャレンジを消費せず取得（5分超過はnull）
     */
    public static function peekChallenge(string $ctx): ?string {
        $cur = $_SESSION['wa_challenges'][$ctx] ?? null;
        if (!is_array($cur) || !isset($cur['c'], $cur['t']) || !is_string($cur['c']) || $cur['c'] === '') {
            return null;
        }
        if ((time() - (int)$cur['t']) >= self::CHALLENGE_TTL) return null;
        return $cur['c'];
    }

    /** WebAuthnチャレンジを破棄 */
    public static function clearChallenge(string $ctx): void {
        unset($_SESSION['wa_challenges'][$ctx]);
    }

    /**
     * 再認証を許可（whitelist外のpurposeは無視）
     */
    public static function grantReauth(string $purpose): void {
        if (!in_array($purpose, self::PURPOSES, true)) return;
        $_SESSION['reauth_ok'] = $purpose;
        $_SESSION['reauth_ok_time'] = time();
    }

    /**
     * 再認証が有効か（消費しない。UI表示用）
     */
    public static function reauthValid(string $purpose): bool {
        if (!in_array($purpose, self::PURPOSES, true)) return false;
        $granted = $_SESSION['reauth_ok'] ?? null;
        $time    = (int)($_SESSION['reauth_ok_time'] ?? 0);
        if (!is_string($granted) || $granted === '') return false;
        if (!hash_equals($granted, $purpose)) return false;
        if ($time <= 0 || (time() - $time) > self::REAUTH_TTL) return false;
        return true;
    }

    /**
     * 再認証を消費（purpose一致かつ有効な時のみキー削除してtrue）
     */
    public static function consumeReauth(string $purpose): bool {
        if (!self::reauthValid($purpose)) return false;
        unset($_SESSION['reauth_ok'], $_SESSION['reauth_ok_time']);
        return true;
    }

    /**
     * レート制限バケットを取得
     * name: 'pw'(6/900s) 'pw_user'(20/900s) 'pwverify'(6/900s) 'otp'(6/900s) 'reauth'(8/600s) 'register'(10/3600s)
     * subject: 指定時は「名前+対象(例: ユーザー名)」単位のバケットになる（分散ブルートフォース対策）
     */
    public static function rate(string $name, ?string $subject = null): RateBucket {
        return new RateBucket($name, $subject);
    }
}

/**
 * レート制限バケット（DB login_attempts テーブル）
 * DBが使えないときは「ロック中」として扱う（fail-closed）。
 * セッションへの退避は行わない（Cookie削除でカウンタをリセットできてしまうため）。
 * テーブルは schema.sql / migrations で作成済みであること（実行時DDLなし）。
 */
final class RateBucket {
    private const CONFIG = [
        'pw'       => ['max' => 6,  'window' => 900, 'lock_max' => 300], // 共有IPの巻き添えを抑える
        'pw_user'  => ['max' => 20, 'window' => 900, 'lock_max' => 300], // 共有ロックによるDoSを抑える
        'pwverify' => ['max' => 6,  'window' => 900, 'lock_max' => 300],
        'otp'      => ['max' => 6,  'window' => 900, 'lock_max' => 300],
        'reauth'   => ['max' => 8,  'window' => 600, 'lock_max' => 300],
        'register' => ['max' => 10, 'window' => 3600, 'lock_max' => 300], // 共有IPの巻き添えを抑える
        'device_resume'     => ['max' => 10, 'window' => 900, 'lock_max' => 300],
        'device_resume_sel' => ['max' => 6,  'window' => 900, 'lock_max' => 300],
    ];
    private const LOCK_BASE = 120;

    private string $key;
    private int $max;
    private int $window;
    private int $lockMax;
    private bool $dbFailed = false;

    public function __construct(string $name, ?string $subject = null) {
        $cfg = self::CONFIG[$name] ?? self::CONFIG['pw'];
        $this->max    = $cfg['max'];
        $this->window = $cfg['window'];
        $this->lockMax = (int)($cfg['lock_max'] ?? 300);
        if ($subject !== null) {
            $this->key = $name . '|s|' . hash('sha256', $subject);
        } else {
            $uid = (int)($_SESSION['user_id'] ?? (int)($_SESSION['pending_uid'] ?? 0));
            $this->key = $name . '|' . $uid . '|' . hash('sha256', clientIp());
        }
    }

    public function isBlocked(): bool {
        $state = $this->state();
        if ($this->dbFailed) return true; // fail-closed
        return (int)$state['locked_until'] > time();
    }

    public function retryAfter(): int {
        $state = $this->state();
        if ($this->dbFailed) return 60;
        $left = (int)$state['locked_until'] - time();
        return $left > 0 ? $left : 0;
    }

    /** 試行を1回計上する（成功・失敗の区別なく上限に数える用途） */
    public function recordAttempt(): void {
        $this->bump();
    }

    public function recordFailure(): void {
        $this->bump();
    }

    private function bump(): void {
        if ($this->dbFailed) return;
        $now    = time();
        $nowStr = date('Y-m-d H:i:s', $now);
        $db     = null;
        $own    = false;
        try {
            $db  = Database::getInstance();
            $own = !$db->inTransaction();
            if ($own) $db->beginTransaction();
            // 行ロックして加算する（read→overwrite によるロストアップデートを防ぐ）
            $sql = 'SELECT failures, locked_until, last_attempt FROM login_attempts WHERE bucket=?';
            if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $sql .= ' FOR UPDATE';
            $st = $db->prepare($sql);
            $st->execute([$this->key]);
            $row = $st->fetch();

            $failures = $row ? (int)$row['failures'] : 0;
            $last     = ($row && !empty($row['last_attempt'])) ? (int)strtotime((string)$row['last_attempt']) : 0;
            $locked   = ($row && !empty($row['locked_until'])) ? (int)strtotime((string)$row['locked_until']) : 0;
            if ($last > 0 && ($now - $last) > $this->window) $failures = 0;
            $failures++;
            $newLock = 0;
            if ($failures >= $this->max) {
                $exp     = min($failures - $this->max, 10);
                $newLock = $now + min(self::LOCK_BASE * (1 << $exp), $this->lockMax);
            }
            $lockedUntil = max($locked > $now ? $locked : 0, $newLock);
            $lockStr     = $lockedUntil > 0 ? date('Y-m-d H:i:s', $lockedUntil) : null;

            if ($row) {
                $db->prepare('UPDATE login_attempts SET failures=?, locked_until=?, last_attempt=? WHERE bucket=?')
                    ->execute([$failures, $lockStr, $nowStr, $this->key]);
            } else {
                $db->prepare('INSERT INTO login_attempts (bucket, failures, locked_until, last_attempt) VALUES (?,?,?,?)')
                    ->execute([$this->key, $failures, $lockStr, $nowStr]);
            }
            if ($own) $db->commit();
        } catch (Throwable $e) {
            if ($own && $db instanceof PDO) DbTx::safeRollback($db);
            appLog('error', 'RateBucket write failed: ' . get_class($e));
            $this->dbFailed = true;
        }
        // 期限切れバケットの簡易GC（毎回ではなく低確率・失敗は無視。外側トランザクション内では行わない）
        if ($own) {
            try {
                if (random_int(1, 50) === 1) {
                    $cutoff = date('Y-m-d H:i:s', $now - 7 * 86400);
                    Database::getInstance()->prepare(
                        'DELETE FROM login_attempts
                         WHERE (last_attempt IS NULL OR last_attempt < ?)
                           AND (locked_until IS NULL OR locked_until < ?)
                         LIMIT 500'
                    )->execute([$cutoff, $cutoff]);
                }
            } catch (Throwable $e) { /* GC失敗は無視 */ }
        }
    }

    public function recordSuccess(): void {
        try {
            Database::getInstance()->prepare('DELETE FROM login_attempts WHERE bucket=?')->execute([$this->key]);
        } catch (Throwable $e) {
            appLog('error', 'RateBucket reset failed: ' . get_class($e));
        }
    }

    private function state(): array {
        $zero = ['failures' => 0, 'locked_until' => 0, 'last_attempt' => 0];
        try {
            $st = Database::getInstance()->prepare('SELECT failures, locked_until, last_attempt FROM login_attempts WHERE bucket=?');
            $st->execute([$this->key]);
            $row = $st->fetch();
            if (!$row) return $zero;
            return [
                'failures'     => (int)$row['failures'],
                'locked_until' => !empty($row['locked_until']) ? (int)strtotime((string)$row['locked_until']) : 0,
                'last_attempt' => !empty($row['last_attempt']) ? (int)strtotime((string)$row['last_attempt']) : 0,
            ];
        } catch (Throwable $e) {
            // 原因が分かるよう、例外の種類・コード・メッセージを記録（テーブル未作成などの切り分け用）
            appLog('error', 'RateBucket read failed: ' . get_class($e) . ' [' . (string)$e->getCode() . '] ' . $e->getMessage());
            $this->dbFailed = true;
            return $zero;
        }
    }
}
