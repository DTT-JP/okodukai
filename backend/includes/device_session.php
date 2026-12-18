<?php
/**
 * ネイティブクライアント向け 長期デバイスセッション（トークン＋復号鍵再開）
 *
 * 設計方針:
 * - サーバ DB には平文のデバイストークンもデータ復号鍵（enc_key）も保存しない。
 * - 発行時（issue）のみ、1回だけ "selector.secret" 形式の device_token と enc_key を返す。
 *   クライアントはこれらを OS の安全領域（Android Keystore / iOS Keychain / Windows Credential Manager等）へ保存する。
 * - 再開時（resume）は以下をすべて検証したときのみ完全ログインセッション（Vault含む）を再構築する:
 *     1. selector / secret のハッシュ一致（SHA-256、timing-safe）
 *     2. 有効期限内（expires_at > NOW()）
 *     3. enc_fmt === 3（新形式）かつ auth_epoch 一致（パスワード変更で全自動失効）
 *     4. クライアント提示の enc_key に対する Encryption::formatMac($encKey, $uid) が DB の fmt_mac と一致
 * - 再開成功のたびに secret をローテーションし、新しい device_token を返す（リプレイ防止）。
 */
final class DeviceSession {
    public const DEFAULT_TTL_DAYS = 180;
    public const MAX_TTL_DAYS     = 365;
    public const MAX_PER_USER     = 20;

    private static function ttlDays(?int $requested): int {
        $default = defined('DEVICE_SESSION_TTL_DAYS') ? (int)DEVICE_SESSION_TTL_DAYS : self::DEFAULT_TTL_DAYS;
        $days = ($requested !== null && $requested > 0) ? $requested : $default;
        return max(1, min(self::MAX_TTL_DAYS, $days));
    }

    private static function aad(int $rowId, int $userId): string {
        return Encryption::aad('user_device_sessions', $rowId, 'device_name', $userId, '');
    }

    private static function newSecret(): string {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * 長期デバイスセッションを新規発行する。
     * 呼び出し前に完全ログイン済み＋パスワード再確認済みであること。
     */
    public static function issue(int $userId, string $deviceName, ?int $ttlDays = null): array {
        $key = Encryption::getSessionKey();
        if ($userId <= 0 || $key === null) {
            return ['ok' => false, 'error' => 'ログイン状態または復号鍵を確認できませんでした。'];
        }

        $name = mb_substr(trim($deviceName), 0, 100);
        if ($name === '') $name = 'Native Client';

        $db = Database::getInstance();
        $st = $db->prepare('SELECT enc_fmt, fmt_mac, auth_epoch FROM users WHERE id=? LIMIT 1');
        $st->execute([$userId]);
        $user = $st->fetch();
        if (!$user || (int)$user['enc_fmt'] !== Auth::FMT_CURRENT
            || (string)$user['fmt_mac'] === ''
            || !hash_equals(Encryption::formatMac($key, $userId), (string)$user['fmt_mac'])) {
            return ['ok' => false, 'error' => '新形式（v3）への移行完了後に発行できます。'];
        }

        $ttl       = self::ttlDays($ttlDays);
        $selector  = bin2hex(random_bytes(16)); // 32 hex chars
        $secret    = self::newSecret();         // 43 base64url chars
        $tokenHash = hash('sha256', $secret);
        $epoch     = (string)($user['auth_epoch'] ?? '');
        $expiresAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo')))
            ->modify('+' . $ttl . ' days')
            ->format('Y-m-d H:i:s');

        $db->beginTransaction();
        try {
            // 期限切れ行を掃除し、上限超過時は古い順に削除
            $db->prepare('DELETE FROM user_device_sessions WHERE user_id=? AND expires_at <= NOW()')->execute([$userId]);
            $cntSt = $db->prepare('SELECT id FROM user_device_sessions WHERE user_id=? ORDER BY id ASC');
            $cntSt->execute([$userId]);
            $existingIds = $cntSt->fetchAll(PDO::FETCH_COLUMN);
            if (count($existingIds) >= self::MAX_PER_USER) {
                $drop = array_slice($existingIds, 0, count($existingIds) - self::MAX_PER_USER + 1);
                $ph   = implode(',', array_fill(0, count($drop), '?'));
                $db->prepare("DELETE FROM user_device_sessions WHERE user_id=? AND id IN ($ph)")
                   ->execute(array_merge([$userId], array_map('intval', $drop)));
            }

            $ins = $db->prepare(
                'INSERT INTO user_device_sessions (user_id, selector, token_hash, auth_epoch, device_name_enc, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([$userId, $selector, $tokenHash, $epoch, '', $expiresAt]);
            $id = (int)$db->lastInsertId();
            if ($id <= 0) throw new RuntimeException('device session insert failed');

            $nameEnc = Encryption::encrypt($name, $key, self::aad($id, $userId));
            $db->prepare('UPDATE user_device_sessions SET device_name_enc=? WHERE id=? AND user_id=?')
               ->execute([$nameEnc, $id, $userId]);

            $db->commit();
        } catch (Throwable $e) {
            DbTx::safeRollback($db);
            appLog('error', 'DeviceSession::issue failed: ' . get_class($e));
            return ['ok' => false, 'error' => 'デバイスセッションの発行に失敗しました。'];
        }

        Audit::log('device_session_issued', $userId, 'id=' . $id);
        return [
            'ok'                => true,
            'device_session_id' => $id,
            'device_name'       => $name,
            'device_token'      => $selector . '.' . $secret,
            'enc_key'           => $key,
            'auth_epoch'        => $epoch,
            'expires_at'        => $expiresAt,
            'ttl_days'          => $ttl,
        ];
    }

    /**
     * 長期デバイストークン＋端末保持の復号鍵からセッションを再開する。
     * 成功時は secret をローテーションし、新しい device_token を返す。
     */
    public static function resume(string $deviceToken, string $encKey): array {
        $parts = explode('.', $deviceToken, 2);
        if (count($parts) !== 2) {
            return ['ok' => false, 'status' => 401, 'error' => 'デバイストークンが無効です。'];
        }
        [$selector, $secret] = $parts;
        if (!preg_match('/^[0-9a-f]{32}$/', $selector) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $secret)) {
            return ['ok' => false, 'status' => 401, 'error' => 'デバイストークンの形式が不正です。'];
        }
        $keyRaw = base64_decode($encKey, true);
        if ($keyRaw === false || strlen($keyRaw) !== 32) {
            return ['ok' => false, 'status' => 401, 'error' => '復号鍵の形式が不正です。'];
        }

        $db = Database::getInstance();
        $st = $db->prepare(
            'SELECT d.id, d.user_id, d.token_hash, d.auth_epoch AS dev_epoch, d.expires_at,
                    u.username, u.enc_fmt, u.fmt_mac, u.auth_epoch AS user_epoch
               FROM user_device_sessions d
               INNER JOIN users u ON u.id = d.user_id
              WHERE d.selector = ? AND d.expires_at > NOW()
              LIMIT 1'
        );
        $st->execute([$selector]);
        $row = $st->fetch();

        if (!$row) {
            return ['ok' => false, 'status' => 401, 'error' => 'デバイスセッションが無効または期限切れです。再度ログインしてください。'];
        }

        $uid = (int)$row['user_id'];
        $sid = (int)$row['id'];

        // 1. トークンハッシュ照合（timing-safe）
        $givenHash = hash('sha256', $secret);
        if (!hash_equals((string)$row['token_hash'], $givenHash)) {
            Audit::log('device_session_bad_token', $uid, 'id=' . $sid);
            return ['ok' => false, 'status' => 401, 'error' => 'デバイスセッションが無効です。再度ログインしてください。'];
        }

        // 2. 新形式（v3）＆認証世代チェック（パスワード変更で自動失効）
        $userEpoch = (string)($row['user_epoch'] ?? '');
        $devEpoch  = (string)($row['dev_epoch'] ?? '');
        if ((int)$row['enc_fmt'] !== Auth::FMT_CURRENT
            || ($userEpoch !== '' && !hash_equals($userEpoch, $devEpoch))) {
            // 世代不一致の古いセッションは掃除する
            try { $db->prepare('DELETE FROM user_device_sessions WHERE id=? AND user_id=?')->execute([$sid, $uid]); } catch (Throwable $e) {}
            Audit::log('device_session_epoch_mismatch', $uid, 'id=' . $sid);
            return ['ok' => false, 'status' => 401, 'error' => 'パスワードが変更されたため、デバイスセッションは失効しました。再度ログインしてください。'];
        }

        // 3. 復号鍵の MAC 照合（DB＋トークン漏えい単体では再開不可）
        if ((string)$row['fmt_mac'] === '' || !hash_equals(Encryption::formatMac($encKey, $uid), (string)$row['fmt_mac'])) {
            Audit::log('device_session_bad_key', $uid, 'id=' . $sid);
            return ['ok' => false, 'status' => 401, 'error' => '復号鍵が一致しません。再度ログインしてください。'];
        }

        // 4. トークンローテーション（リプレイ防止）＋ last_used_at 更新
        $newSecret = self::newSecret();
        $newHash   = hash('sha256', $newSecret);
        $upd = $db->prepare('UPDATE user_device_sessions SET token_hash=?, last_used_at=NOW() WHERE id=? AND user_id=? AND token_hash=?');
        $upd->execute([$newHash, $sid, $uid, $givenHash]);
        if ($upd->rowCount() !== 1) {
            return ['ok' => false, 'status' => 409, 'error' => 'デバイスセッションの更新が競合しました。再度お試しください。'];
        }

        // 5. Vault ＋ 完全ログインセッションを再構築
        Vault::begin();
        if (!Vault::put('enc_key', $encKey)) {
            Audit::log('device_session_vault_failed', $uid, 'id=' . $sid);
            return ['ok' => false, 'status' => 500, 'error' => 'セッションの初期化に失敗しました。'];
        }

        $now = time();
        $_SESSION['user_id']      = $uid;
        $_SESSION['username']     = (string)$row['username'];
        $_SESSION['login_at']     = $now;
        $_SESSION['session_born'] = $now;
        $_SESSION['auth_epoch']   = $userEpoch;
        unset($_SESSION['pending_uid'], $_SESSION['pending_username'], $_SESSION['pending_fmt'],
              $_SESSION['pending_started'], $_SESSION['migrate_gate'], $_SESSION['mig_state'],
              $_SESSION['pending_2fa'], $_SESSION['login_tf']);

        // ユーザー設定のテーマを反映
        try {
            $ts = $db->prepare('SELECT theme FROM user_settings WHERE user_id=? LIMIT 1');
            $ts->execute([$uid]);
            $theme = $ts->fetchColumn();
            if (is_string($theme) && in_array($theme, ['dark', 'light', 'system'], true)) {
                $_SESSION['theme'] = $theme;
            }
        } catch (Throwable $e) {}

        try {
            if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) session_regenerate_id(true);
        } catch (Throwable $e) {
            appLog('error', 'DeviceSession::resume regenerate: ' . get_class($e));
        }
        rotateCsrfToken();

        Audit::log('device_session_resumed', $uid, 'id=' . $sid);
        return [
            'ok'                => true,
            'device_session_id' => $sid,
            'device_token'      => $selector . '.' . $newSecret,
            'expires_at'        => (string)$row['expires_at'],
        ];
    }

    /** ユーザーの有効なデバイスセッション一覧（secret/hash は返さない） */
    public static function listByUser(int $userId): array {
        $key = Encryption::getSessionKey();
        if ($userId <= 0 || $key === null) return [];
        $db = Database::getInstance();
        $st = $db->prepare(
            'SELECT id, device_name_enc, expires_at, last_used_at, created_at
               FROM user_device_sessions
              WHERE user_id = ? AND expires_at > NOW()
              ORDER BY COALESCE(last_used_at, created_at) DESC, id DESC'
        );
        $st->execute([$userId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $id = (int)$r['id'];
            $name = Encryption::decrypt((string)$r['device_name_enc'], $key, self::aad($id, $userId));
            $out[] = [
                'id'           => $id,
                'device_name'  => ($name !== null && $name !== '') ? $name : '（不明なデバイス）',
                'expires_at'   => (string)$r['expires_at'],
                'last_used_at' => $r['last_used_at'] !== null ? (string)$r['last_used_at'] : null,
                'created_at'   => (string)$r['created_at'],
            ];
        }
        return $out;
    }

    /** 指定 ID のデバイスセッションを削除（本人のもののみ） */
    public static function revokeById(int $id, int $userId): bool {
        if ($id <= 0 || $userId <= 0) return false;
        $st = Database::getInstance()->prepare('DELETE FROM user_device_sessions WHERE id=? AND user_id=?');
        $st->execute([$id, $userId]);
        return $st->rowCount() > 0;
    }

    /** ユーザーの全デバイスセッションを削除 */
    public static function revokeAll(int $userId): int {
        if ($userId <= 0) return 0;
        $st = Database::getInstance()->prepare('DELETE FROM user_device_sessions WHERE user_id=?');
        $st->execute([$userId]);
        return $st->rowCount();
    }
}
