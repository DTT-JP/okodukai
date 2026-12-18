<?php
/**
 * 認証クラス
 *
 * ログインフロー:
 *   ID+PW →（2FA有効なら）TOTP/パスキー/バックアップコード →（旧形式データがあれば）データ移行ゲート → 完全ログイン
 *
 * 設計上の不変条件:
 *  - 2FA未通過・移行未完了の間は user_id / enc_key を持つ「完全なセッション」を作らない（pending_* のみ）。
 *  - 完全ログインは、DB上の users.enc_fmt=3 かつ形式MACが検証できた場合にだけ成立する
 *    （旧形式のまま、あるいは形式を巻き戻された状態で家計簿画面に入れない）。
 *  - データ復号鍵などの秘密値は Vault 経由でのみセッションに保存する。
 *  - パスワードを検証する全経路にレート制限がかかる。
 *  - 暗号化データの書込みはユーザー単位のロックで直列化し、パスワード変更中の
 *    旧鍵書込み（復号不能データの生成）を防ぐ。
 */
final class LockTimeoutException extends RuntimeException {}
final class StaleSessionException extends RuntimeException {}

class Auth {
    private PDO $db;
    private const TRUSTED_DEVICE_COOKIE_DEFAULT = 'okodukai_trusted_device';

    /** 信頼済みデバイス Cookie 名（複数インストール同居時は config.php で分離） */
    private static function trustedDeviceCookieName(): string {
        return defined('TRUSTED_DEVICE_COOKIE_NAME') ? (string)TRUSTED_DEVICE_COOKIE_NAME : self::TRUSTED_DEVICE_COOKIE_DEFAULT;
    }
    private const TRUSTED_DEVICE_TTL    = 7776000; // 90日
    /** タイミング調整用ダミー（実ハッシュと同じパラメータのArgon2id） */
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$VU9nLlRJNDRyTWlqM0cxNw$H8eqGnOslF92nOn+UWnlBbJT48qfi5B5LaNJyZUZ26c';
    public const FMT_LEGACY  = 1;
    public const FMT_CURRENT = 3;
    /** verifyPassword() がレート制限で拒否したか（呼び出し側のメッセージ切替用） */
    public static bool $lastVerifyBlocked = false;
    /** このリクエストで取得済みのユーザー書込みロック */
    private static array $writeLocks = [];
    /** users.auth_epoch 列の有無（null=未確認。未移行DBでは pwd_changed_at にフォールバック） */
    private static ?bool $authEpochColumn = null;
    /** user_2fa.last_otp_step 列の有無（null=未確認。未移行DBではセッション単位のリプレイ防止にフォールバック） */
    private static ?bool $otpStepColumn = null;

    public function __construct() { $this->db = Database::getInstance(); }

    /* ================= 登録 ================= */

    public function register(string $username, string $password): array {
        if (mb_strlen($username) < 3 || mb_strlen($username) > 50)
            return ['success'=>false,'message'=>'ユーザー名は3〜50文字で入力してください。'];
        if (mb_strlen($password) < 8)
            return ['success'=>false,'message'=>'パスワードは8文字以上で入力してください。'];
        if (strlen($password) > Encryption::MAX_PASSWORD_BYTES)
            return ['success'=>false,'message'=>'パスワードが長すぎます。'];

        // 列挙対策: 「重複」「DBエラー」は同一メッセージ・ほぼ同一の処理時間（KDFを必ず実行）にする
        $generic = ['success'=>false,'message'=>'登録できませんでした。入力内容を変えてもう一度お試しください。'];
        $stmt = $this->db->prepare('SELECT id FROM users WHERE username=?');
        $stmt->execute([$username]);
        $exists = (bool)$stmt->fetch();

        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $salt = Encryption::generateUserSalt();
        $key  = Encryption::deriveUserKey($password, $salt); // 重複時も同じ計算量を消費
        if ($exists) return $generic;

        try {
            $this->db->beginTransaction();
            $epoch = bin2hex(random_bytes(16));
            try {
                $this->db->prepare('INSERT INTO users (username,password_hash,user_salt,enc_fmt,fmt_mac,auth_epoch) VALUES (?,?,?,?,?,?)')
                         ->execute([$username, $hash, $salt, self::FMT_CURRENT, '', $epoch]);
            } catch (PDOException $e) {
                // auth_epoch 未追加の旧DB互換（未知列エラーのときだけ。他のDBエラーは握りつぶさない）
                if (!self::isUnknownAuthEpochColumn($e)) throw $e;
                appLog('error', 'register without auth_epoch column: ' . $e->getCode());
                $this->db->prepare('INSERT INTO users (username,password_hash,user_salt,enc_fmt,fmt_mac) VALUES (?,?,?,?,?)')
                         ->execute([$username, $hash, $salt, self::FMT_CURRENT, '']);
            }
            $uid = (int)$this->db->lastInsertId();
            $this->db->prepare('UPDATE users SET fmt_mac=? WHERE id=?')->execute([Encryption::formatMac($key, $uid), $uid]);
            $this->createDefaults($uid, $key);
            $this->db->commit();
            Audit::log('register', $uid);
            return ['success'=>true,'message'=>'ユーザー登録が完了しました。'];
        } catch (Throwable $e) {
            DbTx::safeRollback($this->db);
            appLog('error', 'Register: ' . get_class($e));
            return $generic;
        }
    }

    /* ================= ログイン ================= */

    public function login(string $username, string $password): array {
        $fail = ['success'=>false,'message'=>'ユーザー名またはパスワードが正しくありません。'];
        // 超長入力は KDF を回さず拒否（DoS防止）
        if (strlen($password) > Encryption::MAX_PASSWORD_BYTES || mb_strlen($username) > 50) {
            password_verify('x', self::DUMMY_HASH);
            return $fail;
        }
        $stmt = $this->db->prepare('SELECT id,password_hash,user_salt,enc_fmt,fmt_mac FROM users WHERE username=?');
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        // KDF(Argon2)は「存在する/しない」にかかわらずちょうど1回だけ実行する
        try {
            $ok = password_verify($password, $user ? (string)$user['password_hash'] : self::DUMMY_HASH);
        } catch (Throwable $e) {
            $ok = false;
        }
        if (!$user || !$ok) {
            if ($user) Audit::log('login_fail', (int)$user['id']);
            return $fail;
        }
        $uid = (int)$user['id'];
        if (password_needs_rehash((string)$user['password_hash'], PASSWORD_ARGON2ID)) {
            try {
                // 並行するパスワード変更を上書きしないよう、読んだ時点のハッシュと一致する場合だけ更新する
                $this->db->prepare('UPDATE users SET password_hash=? WHERE id=? AND password_hash=?')
                    ->execute([password_hash($password, PASSWORD_ARGON2ID), $uid, (string)$user['password_hash']]);
            } catch (Throwable $e) { /* 次回に持ち越し */ }
        }

        session_regenerate_id(true);
        rotateCsrfToken();
        // 既存の完全ログイン状態が残っていると pending と混在するため、識別情報を先に破棄する
        unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['login_at'], $_SESSION['session_born'], $_SESSION['auth_epoch']);
        // 前のセッションに残った再認証・設定・インポートの一時状態も引き継がない
        self::clearImportTemp();
        unset($_SESSION['reauth_ok'], $_SESSION['reauth_ok_time'], $_SESSION['reauth_purpose'],
              $_SESSION['reauth_extra'], $_SESSION['reauth_method'], $_SESSION['reauth_export_wallet_id'],
              $_SESSION['reauth_export_period_from'], $_SESSION['reauth_export_period_to'],
              $_SESSION['pending_wallet_delete'], $_SESSION['settings_intent'], $_SESSION['settings_intent_data'],
              $_SESSION['settings_intent_at'],
              $_SESSION['wa_challenges'], $_SESSION['totp_setup_at'], $_SESSION['totp_backup_at'],
              $_SESSION['totp_backup_nonce'], $_SESSION['backup_pw_at'], $_SESSION['flash']);
        self::clearPending();
        Vault::begin();

        try {
            $key3 = Encryption::deriveUserKey($password, (string)$user['user_salt']);
            $mac  = Encryption::formatMac($key3, $uid);
        } catch (Throwable $e) {
            Audit::log('key_derive_failed', $uid);
            self::destroyPendingSession();
            return ['success'=>false,'message'=>'データの整合性を確認できませんでした。管理者に連絡してください。'];
        }
        $storedMac = (string)($user['fmt_mac'] ?? '');
        $fmt  = (int)$user['enc_fmt'];
        $macOk = $storedMac !== '' && hash_equals($mac, $storedMac);

        $legacyKey = null;
        if ($fmt === self::FMT_CURRENT) {
            if (!$macOk) {
                Audit::log('fmt_mac_mismatch', $uid, 'enc_fmt=3');
                self::destroyPendingSession();
                return ['success'=>false,'message'=>'データの整合性を確認できませんでした。管理者に連絡してください。'];
            }
        } else {
            // 旧形式ユーザー。形式MACが正しく付いているのに enc_fmt=1 なら「巻き戻し(ダウングレード)」改ざん
            if ($macOk) {
                Audit::log('format_downgrade_detected', $uid);
                self::destroyPendingSession();
                return ['success'=>false,'message'=>'データの整合性を確認できませんでした。管理者に連絡してください。'];
            }
            $legacyKey = LegacyCrypto::deriveKey($password, (string)$user['user_salt']);
            if ($legacyKey === null) {
                appLog('error', 'legacy user login but OKODUKAI_LEGACY_SYSTEM_KEY is not configured');
                self::destroyPendingSession();
                return ['success'=>false,'message'=>'旧データの移行設定が未完了です。管理者に連絡してください。'];
            }
        }

        $_SESSION['pending_uid']      = $uid;
        $_SESSION['pending_username'] = $username;
        $_SESSION['pending_fmt']      = $fmt;
        $_SESSION['pending_started']  = time();
        if (!Vault::put('pending_enc_key', $key3)) {
            self::destroyPendingSession();
            return ['success'=>false,'message'=>'セッションを開始できませんでした。Cookieを有効にして再度お試しください。'];
        }
        if ($legacyKey !== null && !Vault::put('pending_legacy_key', $legacyKey)) {
            self::destroyPendingSession();
            return ['success'=>false,'message'=>'セッションを開始できませんでした。Cookieを有効にして再度お試しください。'];
        }

        $tfm = new TwoFAModel();
        $totp = null; $totpBroken = false;
        try {
            $totp = $tfm->getTOTP($uid);   // 旧形式ユーザーは旧鍵で読み取り（読取専用）
        } catch (Throwable $e) {
            // TOTP秘密が読めなくても、パスキーやバックアップコードでの2FAは許可する
            $totpBroken = true;
            Audit::log('login_totp_unreadable', $uid);
        }
        try {
            $hasPasskey = $tfm->hasPasskey($uid);
            $passkeyIds = $tfm->getCredentialIds($uid);
        } catch (Throwable $e) {
            Audit::log('login_2fa_read_failed', $uid);
            self::destroyPendingSession();
            return ['success'=>false,'message'=>'データの整合性を確認できませんでした。管理者に連絡してください。'];
        }
        $hasTotp = (bool)($totp && $totp['enabled']);
        if ($hasTotp || $hasPasskey || $totpBroken) {
            if ($tfm->getTrustedDeviceEnabled($uid) && self::isTrustedDevice($uid)) {
                Audit::log('login_trusted_device', $uid);
                return ['success'=>true] + self::afterSecondFactor();
            }
            // ★ 2FA検証が通るまで完全ログインにしない（TOTPが無くパスキーだけでも必須）
            $_SESSION['pending_2fa'] = true;
            $_SESSION['login_tf']    = ['has_passkey'=>$hasPasskey, 'has_totp'=>($hasTotp || $totpBroken), 'passkey_ids'=>$passkeyIds];
            Security::ensureChallenge('login2fa');
            return ['success'=>true,'need_2fa'=>true];
        }
        return ['success'=>true] + self::afterSecondFactor();
    }

    /**
     * 2FA通過後（または2FA不要のとき）の分岐。
     * 返り値: ['done'=>true] 完全ログイン済み / ['need_mig'=>true] 移行ゲートへ
     */
    public static function afterSecondFactor(): array {
        if (empty($_SESSION['pending_uid']) || !Vault::has('pending_enc_key')) return ['failed'=>true];
        unset($_SESSION['pending_2fa'], $_SESSION['login_tf']);
        Security::clearChallenge('login2fa');
        if ((int)($_SESSION['pending_fmt'] ?? 0) === self::FMT_CURRENT) {
            return self::completeFromPending() ? ['done'=>true] : ['failed'=>true];
        }
        $_SESSION['migrate_gate']   = true;
        $_SESSION['pending_started'] = time();
        return ['need_mig'=>true];
    }

    /** 移行ゲート中か（完全ログイン前） */
    public static function isPendingMigration(): bool {
        return !empty($_SESSION['migrate_gate']) && empty($_SESSION['pending_2fa'])
            && !empty($_SESSION['pending_uid']) && Vault::has('pending_enc_key')
            && (int)($_SESSION['pending_fmt'] ?? 0) !== self::FMT_CURRENT;
    }

    /** 2FA待ち状態か */
    public static function isPending2FA(): bool {
        return !empty($_SESSION['pending_2fa']) && !empty($_SESSION['pending_uid']) && Vault::has('pending_enc_key');
    }

    /** 旧形式ユーザーの認証途中か（2FA用の読取専用復号を許可する条件） */
    public static function isPendingLegacy(): bool {
        return !empty($_SESSION['pending_uid']) && empty($_SESSION['user_id'])
            && (int)($_SESSION['pending_fmt'] ?? 0) !== self::FMT_CURRENT && Vault::has('pending_legacy_key');
    }

    /**
     * pending → 完全ログイン。DBの enc_fmt=3 と形式MACを再検証できた場合のみ成立する。
     * （移行ゲートが成功した後、または最初から新形式のユーザー）
     */
    public static function completeFromPending(): bool {
        if (!empty($_SESSION['pending_2fa'])) return false;
        $uid = (int)($_SESSION['pending_uid'] ?? 0);
        $key = Vault::get('pending_enc_key');
        if ($uid <= 0 || $key === null) return false;
        try {
            $st = Database::getInstance()->prepare('SELECT enc_fmt, fmt_mac, auth_epoch FROM users WHERE id=?');
            $st->execute([$uid]);
            $row = $st->fetch();
        } catch (PDOException $e) {
            // auth_epoch 未追加の旧DBでもログインを継続できる（未知列エラーのときだけ）
            if (!self::isUnknownAuthEpochColumn($e)) throw $e;
            $st = Database::getInstance()->prepare('SELECT enc_fmt, fmt_mac FROM users WHERE id=?');
            $st->execute([$uid]);
            $row = $st->fetch();
            if ($row) $row['auth_epoch'] = '';
        }
        if (!$row || (int)$row['enc_fmt'] !== self::FMT_CURRENT
            || !hash_equals(Encryption::formatMac($key, $uid), (string)$row['fmt_mac'])) {
            Audit::log('complete_login_refused', $uid, 'format state invalid');
            return false;
        }
        if (!Vault::put('enc_key', $key)) {
            Audit::log('login_vault_store_failed', $uid);
            return false;
        }
        $_SESSION['user_id']      = $uid;
        $_SESSION['username']     = (string)($_SESSION['pending_username'] ?? '');
        $_SESSION['login_at']     = time();
        $_SESSION['session_born'] = time();
        $_SESSION['auth_epoch']   = (string)($row['auth_epoch'] ?? '');
        Vault::forget('pending_enc_key', 'pending_legacy_key');
        unset($_SESSION['pending_uid'], $_SESSION['pending_username'], $_SESSION['pending_fmt'],
              $_SESSION['pending_started'], $_SESSION['migrate_gate'], $_SESSION['mig_state'],
              $_SESSION['pending_2fa'], $_SESSION['login_tf']);
        Security::clearChallenge('login2fa');
        // 2FA 通過（権限昇格）後にもセッションIDを再生成する
        try {
            if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) session_regenerate_id(true);
        } catch (Throwable $e) { appLog('error', 'completeFromPending regenerate: ' . get_class($e)); }
        rotateCsrfToken();
        Audit::log('login_ok', $uid);
        return true;
    }

    /** 2FA待ち・移行ゲートの有効期限（アイドル PENDING_LIFETIME 秒） */
    public static function expirePending(): void {
        if (empty($_SESSION['pending_uid'])) return;
        if (time() - (int)($_SESSION['pending_started'] ?? 0) > PENDING_LIFETIME) self::clearPending();
    }

    /** ゲート操作のたびにアイドル時間をリセット */
    public static function touchPending(): void { $_SESSION['pending_started'] = time(); }

    /** 中断された移行のロック・ステージングを（自分が保持している場合のみ）片付ける */
    private static function cleanupMigration(): void {
        $uid   = (int)($_SESSION['pending_uid'] ?? 0);
        $token = (string)($_SESSION['mig_lock_token'] ?? '');
        if ($uid <= 0 || $token === '') return;
        try {
            $db  = Database::getInstance();
            $del = $db->prepare('DELETE FROM enc_migration_lock WHERE uid=? AND token=?');
            $del->execute([$uid, $token]);
            if ($del->rowCount() > 0) {
                $db->prepare('DELETE FROM enc_migration_staging WHERE uid=?')->execute([$uid]);
            }
        } catch (Throwable $e) {
            appLog('error', 'cleanupMigration: ' . get_class($e));
        }
    }

    private static function clearPending(): void {
        self::cleanupMigration();
        unset($_SESSION['pending_uid'], $_SESSION['pending_username'], $_SESSION['pending_fmt'], $_SESSION['pending_started'],
              $_SESSION['pending_2fa'], $_SESSION['migrate_gate'], $_SESSION['mig_state'], $_SESSION['login_tf'],
              $_SESSION['mig_lock_token'], $_SESSION['mig_failed']);
        Vault::forget('pending_enc_key', 'pending_legacy_key');
    }

    private static function destroyPendingSession(): void {
        self::clearPending();
        Vault::destroy();
    }

    /* ================= セッション ================= */

    public function logout(): void {
        Audit::log('logout');
        self::destroySession();
    }

    /** アップロード済みのインポート用一時CSVを削除する */
    private static function clearImportTemp(): void {
        $p = $_SESSION['import_tmp_path'] ?? '';
        if (is_string($p) && $p !== '' && is_file($p)) @unlink($p);
        unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
    }

    public static function destroySession(): void {
        self::cleanupMigration();
        self::clearImportTemp();
        $_SESSION = [];
        Vault::destroy();
        if (ini_get('session.use_cookies') && !headers_sent()) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires'=>time()-42000,'path'=>$p['path'],'domain'=>$p['domain'],
                'secure'=>$p['secure'],'httponly'=>$p['httponly'],'samesite'=>sessionCookieSameSite()]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    }

    public static function check(): bool {
        if (!empty($_SESSION['pending_2fa'])) return false;
        if (empty($_SESSION['user_id']) || empty($_SESSION['session_born'])) return false;
        if (!Vault::has('enc_key')) { self::expireSession(); return false; }
        $now = time();
        if ($now - (int)($_SESSION['login_at'] ?? 0) > SESSION_LIFETIME)           { self::expireSession(); return false; }
        if ($now - (int)($_SESSION['session_born'] ?? 0) > SESSION_ABSOLUTE_LIFETIME) { self::expireSession(); return false; }
        if (!self::pwdEpochAllows((int)$_SESSION['user_id'], (int)$_SESSION['session_born'])) { self::expireSession(); return false; }
        $_SESSION['login_at'] = $now;
        return true;
    }

    /**
     * 期限切れセッションを破棄し、同一リクエストでログイン画面を描画できるよう
     * 新しいセッションIDと CSRF トークンを用意する（完全ログアウトは destroySession）。
     */
    private static function expireSession(): void {
        self::cleanupMigration();
        self::clearImportTemp();
        $_SESSION = [];
        Vault::destroy();
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            try { session_regenerate_id(true); } catch (Throwable $e) { appLog('error', 'expireSession regenerate: ' . get_class($e)); }
        }
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    /**
     * 暗号化データを書き込む処理の前に、ユーザー単位の書込みロックを取得する。
     * 取得後にセッション世代（pwd_changed_at）を確認するため、
     * 「パスワード変更が先に完了 → 旧鍵で書込み」という競合を防げる。
     * MySQL/MariaDB では GET_LOCK（接続終了で自動解放）、それ以外（テスト等）はプロセス内のみ。
     */
    public static function acquireUserWriteLock(int $userId, bool $checkEpoch = true): void {
        if ($userId <= 0) throw new StaleSessionException('invalid user');
        $db = Database::getInstance();
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && !isset(self::$writeLocks[$userId])) {
            $st = $db->prepare('SELECT GET_LOCK(?, 30)');
            $st->execute(['okodukai_u_' . $userId]);
            if ((int)$st->fetchColumn() !== 1) throw new LockTimeoutException('write lock timeout');
            self::$writeLocks[$userId] = true;
        }
        if ($checkEpoch && !empty($_SESSION['session_born'])) {
            $row = self::epochRow($userId);
            if (!$row || !self::rowEpochAllows($row, (int)$_SESSION['session_born'])) {
                throw new StaleSessionException('stale session');
            }
        }
    }

    /** このリクエストで取得したユーザー書込みロックを解放する（読取り専用の長時間処理の前など） */
    public static function releaseUserWriteLock(int $userId): void {
        if (!isset(self::$writeLocks[$userId])) return;
        try {
            $st = Database::getInstance()->prepare('SELECT RELEASE_LOCK(?)');
            $st->execute(['okodukai_u_' . $userId]);
        } catch (Throwable $e) {
            appLog('error', 'releaseUserWriteLock: ' . get_class($e));
        }
        unset(self::$writeLocks[$userId]);
    }

    /** 2FA待ちセッションの復号鍵が現在もDBの形式状態と一致するか（パスワード変更との競合検知） */
    public static function pendingKeyIsCurrent(int $userId): bool {
        $key = Vault::get('pending_enc_key');
        if ($key === null || $userId <= 0) return false;
        try {
            $st = Database::getInstance()->prepare('SELECT enc_fmt, fmt_mac FROM users WHERE id=?');
            $st->execute([$userId]);
            $row = $st->fetch();
            if (!$row) return false;
            if ((int)$row['enc_fmt'] !== self::FMT_CURRENT) return true; // 旧形式は移行時に照合される
            return (string)$row['fmt_mac'] !== ''
                && hash_equals(Encryption::formatMac($key, $userId), (string)$row['fmt_mac']);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** auth_epoch 列が無いことによる PDO 例外か（他のDBエラーを握りつぶさない） */
    private static function isUnknownAuthEpochColumn(PDOException $e): bool {
        $msg = $e->getMessage();
        return str_contains($msg, 'auth_epoch')
            && ((string)$e->getCode() === '42S22'
                || str_contains($msg, 'no such column')
                || str_contains($msg, 'has no column named')
                || str_contains($msg, 'Unknown column'));
    }

    /**
     * users の世代情報を取得する。auth_epoch 列が無い旧DBでは pwd_changed_at のみで動作する。
     */
    private static function epochRow(int $uid): ?array {
        $db = Database::getInstance();
        if (self::$authEpochColumn !== false) {
            try {
                $st = $db->prepare('SELECT pwd_changed_at, auth_epoch FROM users WHERE id=?');
                $st->execute([$uid]);
                $row = $st->fetch();
                self::$authEpochColumn = true;
                return $row ?: null;
            } catch (PDOException $e) {
                if (!self::isUnknownAuthEpochColumn($e)) {
                    if (str_contains($e->getMessage(), 'pwd_changed_at')) {
                        appLog('error', 'users.pwd_changed_at is missing; run migrations/001_upgrade_from_v1.sql');
                    }
                    throw $e;
                }
                self::$authEpochColumn = false;
                appLog('error', 'users.auth_epoch is missing; run migrations/001_upgrade_from_v1.sql');
            }
        }
        $st = $db->prepare("SELECT pwd_changed_at, '' AS auth_epoch FROM users WHERE id=?");
        $st->execute([$uid]);
        $row = $st->fetch();
        return $row ?: null;
    }

    /**
     * セッション開始時刻が現在の認証世代に属するか。
     * auth_epoch があればそれを優先（同一秒のパスワード変更も確実に検知）、
     * 無ければ従来どおり pwd_changed_at（秒）で判定する。
     */
    private static function rowEpochAllows(array $row, int $born): bool {
        $dbEpoch = (string)($row['auth_epoch'] ?? '');
        if ($dbEpoch !== '') {
            // epoch 一致に加え、秒精度の pwd_changed_at も確認する（手動更新などの取りこぼし防止）
            return hash_equals($dbEpoch, (string)($_SESSION['auth_epoch'] ?? ''))
                && $born >= (int)($row['pwd_changed_at'] ?? 0);
        }
        return $born >= (int)($row['pwd_changed_at'] ?? 0);
    }

    /** セッション開始時刻が現在の認証世代に属するか（確認できない場合は fail-closed で無効扱い） */
    private static function pwdEpochAllows(int $uid, int $born): bool {
        try {
            $row = self::epochRow($uid);
            return $row ? self::rowEpochAllows($row, $born) : false;
        } catch (Throwable $e) {
            appLog('error', 'pwdEpoch check failed: ' . get_class($e));
            return false;
        }
    }

    /**
     * リクエスト途中でパスワード変更が完了した場合の検知。
     * 失効していればセッションを切り替えて true を返す（呼び出し側はログインへリダイレクト）。
     */
    public static function forceExpireIfStale(): bool {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid <= 0) return false;
        try {
            $row = self::epochRow($uid);
            $stale = !$row || !self::rowEpochAllows($row, (int)($_SESSION['session_born'] ?? 0));
        } catch (Throwable $e) {
            return false;
        }
        if (!$stale) return false;
        self::expireSession();
        $_SESSION['flash'] = ['type'=>'error','message'=>'セッションの有効期限が切れました。再度ログインしてください。'];
        return true;
    }

    public static function requireLogin(): void {
        $isApi = defined('OKODUKAI_API_MODE') && OKODUKAI_API_MODE;
        if (self::isPending2FA()) {
            if ($isApi) {
                http_response_code(401);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => false, 'auth_state' => '2fa', 'error' => '2段階認証が必要です。'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            redirect('index.php?page=login&step=2fa');
        }
        if (self::isPendingMigration()) {
            if ($isApi) {
                http_response_code(401);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => false, 'auth_state' => 'migrate', 'error' => 'データ移行が必要です。'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            redirect('index.php?page=login_migrate');
        }
        if (!self::check()) {
            if ($isApi) {
                http_response_code(401);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => false, 'auth_state' => 'login', 'error' => 'ログインが必要です。'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            redirect('index.php?page=login');
        }
    }

    /* ================= パスワード検証・再認証 ================= */

    /**
     * 現在のパスワード検証（設定変更・パスワード変更・2FA降格などで使用）。
     * パスワードはデータ暗号鍵の材料でもあるため、必ずレート制限を通す。
     */
    public static function verifyPassword(int $userId, string $password): bool {
        self::$lastVerifyBlocked = false;
        if ($userId <= 0 || $password === '' || strlen($password) > Encryption::MAX_PASSWORD_BYTES) return false;
        $rl = Security::rate('pwverify', 'user:'.$userId); // IPを変えても回避できないようユーザー単位
        if ($rl->isBlocked()) { self::$lastVerifyBlocked = true; return false; }
        $st = Database::getInstance()->prepare('SELECT password_hash FROM users WHERE id=?');
        $st->execute([$userId]);
        $row = $st->fetch();
        try {
            $ok = $row && password_verify($password, (string)$row['password_hash']);
        } catch (Throwable $e) {
            $ok = false;
        }
        if ($ok) $rl->recordSuccess(); else { $rl->recordFailure(); Audit::log('password_verify_fail', $userId); }
        return (bool)$ok;
    }

    /** last_otp_step 列が使えるか（結果はリクエスト内でキャッシュ） */
    public static function otpStepGuardSupported(): bool {
        if (self::$otpStepColumn !== null) return self::$otpStepColumn;
        try {
            $st = Database::getInstance()->prepare('SELECT last_otp_step FROM user_2fa LIMIT 1');
            $st->execute();
            self::$otpStepColumn = true;
        } catch (PDOException $e) {
            if (!self::isUnknownOtpStepColumn($e)) throw $e;
            self::$otpStepColumn = false;
        }
        return self::$otpStepColumn;
    }

    /**
     * TOTP step を使用済みとして記録する（DBで原子的に単一使用を保証）。
     * last_otp_step 列が無い旧DBでは、従来のセッション単位ガードにフォールバックする。
     */
    public static function acceptOtpStep(int $userId, int $step, string $ctx = 'otp'): bool {
        if ($userId <= 0 || $step <= 0) return false;
        if (!self::otpStepGuardSupported()) return Security::isNewOtpStep($ctx, $step);
        try {
            $st = Database::getInstance()->prepare(
                'UPDATE user_2fa SET last_otp_step=? WHERE user_id=? AND enabled=1 AND COALESCE(last_otp_step, 0) < ?'
            );
            // 数値比較がDBの型推論に依存しないよう明示的に整数バインドする
            $st->bindValue(1, $step, PDO::PARAM_INT);
            $st->bindValue(2, $userId, PDO::PARAM_INT);
            $st->bindValue(3, $step, PDO::PARAM_INT);
            $st->execute();
            return $st->rowCount() === 1;
        } catch (PDOException $e) {
            if (!self::isUnknownOtpStepColumn($e)) throw $e;
            self::$otpStepColumn = false;
            return Security::isNewOtpStep($ctx, $step);
        } catch (Throwable $e) {
            appLog('error', 'acceptOtpStep failed: ' . get_class($e));
            return false;
        }
    }

    /** TOTP 秘密の再設定時に使用済み step をリセットする（列が無い旧DBでは何もしない） */
    public static function resetOtpStep(int $userId): void {
        if (!self::otpStepGuardSupported()) return;
        try {
            Database::getInstance()->prepare('UPDATE user_2fa SET last_otp_step=0 WHERE user_id=?')->execute([$userId]);
        } catch (PDOException $e) {
            if (!self::isUnknownOtpStepColumn($e)) throw $e;
            self::$otpStepColumn = false;
        }
    }

    /** last_otp_step 列が無いことによる PDO 例外か */
    private static function isUnknownOtpStepColumn(PDOException $e): bool {
        $msg = $e->getMessage();
        return str_contains($msg, 'last_otp_step')
            && ((string)$e->getCode() === '42S22'
                || str_contains($msg, 'no such column')
                || str_contains($msg, 'has no column named')
                || str_contains($msg, 'Unknown column'));
    }

    /** 再認証: TOTPコードまたはバックアップコード（パスキーは別ハンドラ） */
    public static function verifyReauth(string $code): bool {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if (!$uid) return false;
        $tfm  = new TwoFAModel();
        $code = preg_replace('/[\s-]/', '', $code);
        $code = is_string($code) ? $code : '';
        $totpOk = false;
        try {
            $totp = $tfm->getTOTP($uid);
            if ($totp && $totp['enabled'] && preg_match('/^\d{6}$/', $code)) {
                $step = null;
                if (TOTP::verify((string)$totp['secret'], $code, $step)) {
                    $totpOk = self::acceptOtpStep($uid, (int)$step, 'reauth:'.$uid);
                }
            }
        } catch (Throwable $e) {
            // TOTP秘密が壊れていてもバックアップコードでの回復は許可する
            appLog('error', 'verifyReauth TOTP read failed: ' . get_class($e));
        }
        if ($totpOk) return true;
        // バックアップコード（8〜32文字の英数字）は使用した時点で消費される
        if (strlen($code) >= 8 && strlen($code) <= 32) {
            return $tfm->verifyBackupCode($uid, $code);
        }
        return false;
    }

    /**
     * パスワード変更: 全データを旧鍵→新鍵で再暗号化し、password_hash / user_salt / 形式MAC を更新。
     * 信頼済みデバイスは全失効（盗まれたCookieで2FAを素通りされないように）。他セッションは無効化。
     */
    public static function changePasswordWithReencrypt(int $userId, string $currentPassword, string $newPassword): array {
        if ($userId <= 0) return ['success'=>false,'message'=>'ユーザー情報が不正です。'];
        if (mb_strlen($newPassword) < 8) return ['success'=>false,'message'=>'パスワードは8文字以上で入力してください。'];
        if (strlen($newPassword) > Encryption::MAX_PASSWORD_BYTES) return ['success'=>false,'message'=>'パスワードが長すぎます。'];
        if (!self::verifyPassword($userId, $currentPassword)) {
            return ['success'=>false,'message'=> self::$lastVerifyBlocked
                ? '試行回数が多すぎます。しばらく経ってから再度お試しください。' : '現在のパスワードが正しくありません。'];
        }
        $oldKey = Vault::get('enc_key');
        if (!$oldKey) return ['success'=>false,'message'=>'セッションが無効です。再ログインしてください。'];

        $db = Database::getInstance();
        $committed = false;
        $stateUnknown = false;
        try {
            self::acquireUserWriteLock($userId); // 他セッションの書込みと直列化（取得後に世代を再確認）
            $newSalt = Encryption::generateUserSalt();
            $newKey  = Encryption::deriveUserKey($newPassword, $newSalt);
            $newHash = password_hash($newPassword, PASSWORD_ARGON2ID);
            $db->beginTransaction();
            $db->prepare('DELETE FROM user_trusted_devices WHERE user_id=?')->execute([$userId]);
            foreach ([
                ['wallets','name_enc',false],['wallets','gift_number_enc',true],['categories','name_enc',false],
                ['transactions','amount_enc',false],['transactions','description_enc',false],['transactions','notes_enc',true],
                ['user_2fa','secret_enc',false],['user_2fa','backup_codes_enc',true],['user_passkeys','device_name_enc',true],
            ] as [$t,$c,$nullable]) {
                self::reencryptTableColumn($db, $t, $c, $userId, $oldKey, $newKey, $nullable);
            }
            $now = time();
            $newEpoch = bin2hex(random_bytes(16));
            $newMac   = Encryption::formatMac($newKey, $userId);
            $epochApplied = self::$authEpochColumn !== false;
            $sql = 'UPDATE users SET password_hash=?, user_salt=?, pwd_changed_at=?, fmt_mac=?'
                 . ($epochApplied ? ', auth_epoch=?' : '') . ' WHERE id=?';
            $params = [$newHash, $newSalt, $now, $newMac];
            if ($epochApplied) $params[] = $newEpoch;
            $params[] = $userId;
            try {
                $upUser = $db->prepare($sql);
                $upUser->execute($params);
            } catch (PDOException $e) {
                // auth_epoch 未追加の旧DB互換（未知列エラーのときだけ）
                if (!$epochApplied || !self::isUnknownAuthEpochColumn($e)) throw $e;
                self::$authEpochColumn = false;
                $epochApplied = false;
                $upUser = $db->prepare('UPDATE users SET password_hash=?, user_salt=?, pwd_changed_at=?, fmt_mac=? WHERE id=?');
                $upUser->execute([$newHash, $newSalt, $now, $newMac, $userId]);
            }
            if ($upUser->rowCount() !== 1) throw new RuntimeException('users update failed');
            $db->commit();
            $committed = true;
            if (!Vault::put('enc_key', $newKey)) {
                // DBは変更済み。セッションの鍵を保持できないので再ログインさせる
                self::expireSession();
                return ['success'=>true,'message'=>'パスワードを変更しました。再度ログインしてください。'];
            }
            // パスワード変更に合わせて Vault の Cookie 鍵もローテーションする（失敗しても旧鍵で動作継続）
            if (!Vault::rotate()) appLog('error', 'ChangePassword: vault key rotation failed');
            $_SESSION['session_born'] = $now;
            $_SESSION['login_at']     = $now;
            if ($epochApplied) $_SESSION['auth_epoch'] = $newEpoch; else unset($_SESSION['auth_epoch']);
            // ここから先はDB変更済み。失敗しても「変更されていない」と誤報しない
            try {
                if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) session_regenerate_id(true);
            } catch (Throwable $e) { appLog('error', 'ChangePassword session regenerate: ' . get_class($e)); }
            // ネイティブ向け長期デバイスセッションも掃除（auth_epoch変更により未削除でも再開不可）
            try { $db->prepare('DELETE FROM user_device_sessions WHERE user_id=?')->execute([$userId]); }
            catch (Throwable $e) { appLog('error', 'ChangePassword device sessions revoke: ' . get_class($e)); }
            self::clearTrustedDeviceCookie();
            unset($_SESSION['reauth_ok'], $_SESSION['reauth_ok_time'], $_SESSION['reauth_purpose'],
                  $_SESSION['reauth_extra'], $_SESSION['reauth_method']);
            Audit::log('password_changed', $userId, 'trusted devices revoked');
            return ['success'=>true,'message'=>'パスワードを変更しました。信頼済みデバイスはすべて解除されました。'];
        } catch (Throwable $e) {
            DbTx::safeRollback($db);
            // commit 自体の成否が曖昧な場合（サーバ側で成功後に例外等）は、別接続で DB の状態を確認する
            if (!$committed && isset($newSalt, $newHash)) {
                try {
                    $verifyDb = Database::createConnection();
                    $chk = $verifyDb->prepare('SELECT 1 FROM users WHERE id=? AND user_salt=? AND password_hash=?');
                    $chk->execute([$userId, $newSalt, $newHash]);
                    if ($chk->fetchColumn()) $committed = true;
                } catch (Throwable $e2) {
                    $stateUnknown = true;
                    appLog('error', 'ChangePassword state check: ' . get_class($e2));
                }
            }
            appLog('error', 'ChangePassword: ' . get_class($e) . ' ' . $e->getMessage());
            return $committed
                ? ['success'=>true,'message'=>'パスワードは変更されました。再度ログインしてください。']
                : ($stateUnknown
                    ? ['success'=>false,'message'=>'パスワード変更の結果を確認できませんでした。新しいパスワードでログインできるかお試しください。']
                    : ['success'=>false,'message'=>'パスワード変更に失敗しました。データは変更されていません。']);
        }
    }

    private static function reencryptTableColumn(PDO $db, string $table, string $column, int $userId, string $oldKey, string $newKey, bool $nullable): void {
        // テーブル名・カラム名は呼び出し側の固定リテラルのみ
        $field = substr($column, 0, -4); // name_enc → name
        // 無効化済みの2FA行は対象外（移行ゲートでも変換しないため、旧形式セルで失敗しないように）
        $where  = $table === 'user_2fa' ? 'user_id=? AND enabled=1' : 'user_id=?';
        $sql = "SELECT id, {$column} AS enc_val" . Encryption::bindColumns($table) . " FROM {$table} WHERE {$where}";
        // MySQL では行ロックして、同時更新との競合で暗号文を壊さないようにする
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $sql .= ' FOR UPDATE';
        $rows = $db->prepare($sql);
        $rows->execute([$userId]);
        $up = $db->prepare("UPDATE {$table} SET {$column}=? WHERE id=? AND user_id=?");
        foreach ($rows->fetchAll() as $r) {
            $enc = $r['enc_val'] ?? null;
            if ($enc === null || $enc === '') {
                if (!$nullable) throw new RuntimeException("{$table}.{$column} が空です。");
                continue;
            }
            $aad   = Encryption::aad($table, (int)$r['id'], $field, $userId, Encryption::bindFor($table, $r));
            $plain = Encryption::decrypt((string)$enc, $oldKey, $aad);
            if ($plain === null) throw new RuntimeException("{$table}.{$column}#{$r['id']} の復号に失敗しました。");
            $newEnc = Encryption::encrypt($plain, $newKey, $aad);
            // 書込み前に新鍵で読み直し、元の平文と完全一致することを確認する
            if (Encryption::decrypt($newEnc, $newKey, $aad) !== $plain) {
                throw new RuntimeException("{$table}.{$column}#{$r['id']} の再暗号化検証に失敗しました。");
            }
            $up->execute([$newEnc, (int)$r['id'], $userId]);
        }
    }

    /* ================= 信頼済みデバイス ================= */

    public static function registerTrustedDevice(int $userId, string $deviceName): bool {
        if ($userId <= 0 || $deviceName === '') return false;
        $selector = bin2hex(random_bytes(16));
        $token = bin2hex(random_bytes(32));
        $exp = time() + self::TRUSTED_DEVICE_TTL;
        if (!(new TrustedDeviceModel())->create($userId, $selector, hash('sha256', $token), $deviceName, date('Y-m-d H:i:s', $exp))) return false;
        setcookie(self::trustedDeviceCookieName(), $selector . '.' . $token, [
            'expires'=>$exp,'path'=>'/','secure'=>isHttps(),'httponly'=>true,'samesite'=>sessionCookieSameSite(),
        ]);
        Audit::log('trusted_device_registered', $userId);
        return true;
    }

    public static function clearTrustedDeviceCookie(): void {
        if (headers_sent()) return;
        setcookie(self::trustedDeviceCookieName(), '', [
            'expires'=>time()-3600,'path'=>'/','secure'=>isHttps(),'httponly'=>true,'samesite'=>sessionCookieSameSite(),
        ]);
    }

    public static function isTrustedDevice(int $userId): bool {
        $raw = $_COOKIE[self::trustedDeviceCookieName()] ?? '';
        if (!is_string($raw) || $raw === '' || $userId <= 0) return false;
        $parts = explode('.', $raw);
        if (count($parts) !== 2
            || preg_match('/^[0-9a-f]{32}$/', $parts[0]) !== 1
            || preg_match('/^[0-9a-f]{64}$/', $parts[1]) !== 1) return false;
        $model = new TrustedDeviceModel();
        $row = $model->findValidBySelector($userId, $parts[0]);
        if (!$row) return false;
        $ok = hash_equals((string)$row['token_hash'], hash('sha256', $parts[1]));
        if ($ok) $model->touch((int)$row['id']);
        return $ok;
    }

    /* ================= 一時的な秘密値（Vault保管 + 有効期限） ================= */

    private const TOTP_SETUP_TTL = 600; // 10分
    private const BACKUP_PW_TTL  = 300; // 5分

    /** 2FA設定中のTOTP秘密（期限切れ・未設定は空文字） */
    public static function totpSetupSecret(): string {
        if (time() - (int)($_SESSION['totp_setup_at'] ?? 0) > self::TOTP_SETUP_TTL) { self::clearTotpSetup(); return ''; }
        return (string)Vault::get('totp_setup');
    }
    public static function clearTotpSetup(): void { Vault::forget('totp_setup'); unset($_SESSION['totp_setup_at']); }

    /** バックアップZIPのパスワード（ダウンロードまで/5分）。保存できなければ false */
    public static function setBackupPassword(string $pw): bool {
        if (!Vault::put('backup_pw', $pw)) return false;
        $_SESSION['backup_pw_at'] = time();
        return true;
    }
    public static function backupPassword(): string {
        if (time() - (int)($_SESSION['backup_pw_at'] ?? 0) > self::BACKUP_PW_TTL) { self::clearBackupPassword(); return ''; }
        return (string)Vault::get('backup_pw');
    }
    public static function clearBackupPassword(): void { Vault::forget('backup_pw'); unset($_SESSION['backup_pw_at']); }

    /* ================= 初期データ ================= */

    /** 新規ユーザーの既定ウォレット/カテゴリ（呼び出し側のトランザクション内で実行） */
    private function createDefaults(int $uid, string $key): void {
        $ist = $this->db->prepare('INSERT INTO wallets (user_id, type, name_enc) VALUES (?, ?, ?)');
        $upd = $this->db->prepare('UPDATE wallets SET name_enc=? WHERE id=? AND user_id=?');
        foreach ([['cash','財布'],['prepaid','Suica'],['prepaid','PayPay']] as [$t,$n]) {
            $ist->execute([$uid,$t,'']);
            $rid = (int)$this->db->lastInsertId();
            $upd->execute([Encryption::encrypt($n,$key,Encryption::aad('wallets',$rid,'name',$uid,$t)), $rid, $uid]);
        }
        $cs   = $this->db->prepare('INSERT INTO categories (user_id, name_enc, type) VALUES (?,?,?)');
        $cupd = $this->db->prepare('UPDATE categories SET name_enc=? WHERE id=? AND user_id=?');
        foreach ([
            ['income','給与'],['income','副収入'],['income','雑収入'],
            ['expense','食費'],['expense','日用品'],['expense','交通費'],
            ['expense','娯楽'],['expense','医療・健康'],['expense','衣服・美容'],
            ['expense','通信費'],['expense','光熱費'],['expense','その他'],
        ] as [$t,$n]) {
            $cs->execute([$uid,'',$t]);
            $rid = (int)$this->db->lastInsertId();
            $cupd->execute([Encryption::encrypt($n,$key,Encryption::aad('categories',$rid,'name',$uid,$t)), $rid, $uid]);
        }
    }
}
