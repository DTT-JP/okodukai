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
 */
class Auth {
    private PDO $db;
    private const TRUSTED_DEVICE_COOKIE = 'okodukai_trusted_device';
    private const TRUSTED_DEVICE_TTL    = 7776000; // 90日
    /** タイミング調整用ダミー（実ハッシュと同じパラメータのArgon2id） */
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$VU9nLlRJNDRyTWlqM0cxNw$H8eqGnOslF92nOn+UWnlBbJT48qfi5B5LaNJyZUZ26c';
    public const FMT_LEGACY  = 1;
    public const FMT_CURRENT = 3;
    /** verifyPassword() がレート制限で拒否したか（呼び出し側のメッセージ切替用） */
    public static bool $lastVerifyBlocked = false;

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
            $this->db->prepare('INSERT INTO users (username,password_hash,user_salt,enc_fmt,fmt_mac) VALUES (?,?,?,?,?)')
                     ->execute([$username, $hash, $salt, self::FMT_CURRENT, '']);
            $uid = (int)$this->db->lastInsertId();
            $this->db->prepare('UPDATE users SET fmt_mac=? WHERE id=?')->execute([Encryption::formatMac($key, $uid), $uid]);
            $this->createDefaults($uid, $key);
            $this->db->commit();
            Audit::log('register', $uid);
            return ['success'=>true,'message'=>'ユーザー登録が完了しました。'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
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
        $ok = password_verify($password, $user ? (string)$user['password_hash'] : self::DUMMY_HASH);
        if (!$user || !$ok) {
            if ($user) Audit::log('login_fail', (int)$user['id']);
            return $fail;
        }
        $uid = (int)$user['id'];
        if (password_needs_rehash((string)$user['password_hash'], PASSWORD_ARGON2ID)) {
            try {
                $this->db->prepare('UPDATE users SET password_hash=? WHERE id=?')
                    ->execute([password_hash($password, PASSWORD_ARGON2ID), $uid]);
            } catch (Throwable $e) { /* 次回に持ち越し */ }
        }

        session_regenerate_id(true);
        rotateCsrfToken();
        self::clearPending();
        Vault::begin();

        $key3 = Encryption::deriveUserKey($password, (string)$user['user_salt']);
        $mac  = Encryption::formatMac($key3, $uid);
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
        Vault::put('pending_enc_key', $key3);
        if ($legacyKey !== null) Vault::put('pending_legacy_key', $legacyKey);

        $tfm  = new TwoFAModel();
        $totp = $tfm->getTOTP($uid);   // 旧形式ユーザーは旧鍵で読み取り（読取専用）
        if ($totp && $totp['enabled']) {
            if ($tfm->getTrustedDeviceEnabled($uid) && self::isTrustedDevice($uid)) {
                Audit::log('login_trusted_device', $uid);
                return ['success'=>true] + self::afterSecondFactor();
            }
            // ★ 2FA検証が通るまで完全ログインにしない
            $_SESSION['pending_2fa'] = true;
            $_SESSION['login_tf']    = ['has_passkey'=>$tfm->hasPasskey($uid), 'passkey_ids'=>$tfm->getCredentialIds($uid)];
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
        if (empty($_SESSION['pending_uid']) || !Vault::has('pending_enc_key')) return [];
        unset($_SESSION['pending_2fa'], $_SESSION['login_tf']);
        Security::clearChallenge('login2fa');
        if ((int)($_SESSION['pending_fmt'] ?? 0) === self::FMT_CURRENT) {
            return self::completeFromPending() ? ['done'=>true] : [];
        }
        $_SESSION['migrate_gate']   = true;
        $_SESSION['pending_started'] = time();
        return ['need_mig'=>true];
    }

    /** 移行ゲート中か（完全ログイン前） */
    public static function isPendingMigration(): bool {
        return !empty($_SESSION['migrate_gate']) && empty($_SESSION['pending_2fa'])
            && !empty($_SESSION['pending_uid']) && Vault::has('pending_enc_key')
            && (int)($_SESSION['pending_fmt'] ?? 0) === self::FMT_LEGACY;
    }

    /** 2FA待ち状態か */
    public static function isPending2FA(): bool {
        return !empty($_SESSION['pending_2fa']) && !empty($_SESSION['pending_uid']) && Vault::has('pending_enc_key');
    }

    /** 旧形式ユーザーの認証途中か（2FA用の読取専用復号を許可する条件） */
    public static function isPendingLegacy(): bool {
        return !empty($_SESSION['pending_uid']) && empty($_SESSION['user_id'])
            && (int)($_SESSION['pending_fmt'] ?? 0) === self::FMT_LEGACY && Vault::has('pending_legacy_key');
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
        $st = Database::getInstance()->prepare('SELECT enc_fmt, fmt_mac FROM users WHERE id=?');
        $st->execute([$uid]);
        $row = $st->fetch();
        if (!$row || (int)$row['enc_fmt'] !== self::FMT_CURRENT
            || !hash_equals(Encryption::formatMac($key, $uid), (string)$row['fmt_mac'])) {
            Audit::log('complete_login_refused', $uid, 'format state invalid');
            return false;
        }
        $_SESSION['user_id']      = $uid;
        $_SESSION['username']     = (string)$_SESSION['pending_username'];
        $_SESSION['login_at']     = time();
        $_SESSION['session_born'] = time();
        Vault::put('enc_key', $key);
        Vault::forget('pending_enc_key', 'pending_legacy_key');
        unset($_SESSION['pending_uid'], $_SESSION['pending_username'], $_SESSION['pending_fmt'],
              $_SESSION['pending_started'], $_SESSION['migrate_gate'], $_SESSION['mig_state'],
              $_SESSION['pending_2fa'], $_SESSION['login_tf']);
        Security::clearChallenge('login2fa');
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

    private static function clearPending(): void {
        unset($_SESSION['pending_uid'], $_SESSION['pending_username'], $_SESSION['pending_fmt'], $_SESSION['pending_started'],
              $_SESSION['pending_2fa'], $_SESSION['migrate_gate'], $_SESSION['mig_state'], $_SESSION['login_tf']);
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

    public static function destroySession(): void {
        $_SESSION = [];
        Vault::destroy();
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires'=>time()-42000,'path'=>$p['path'],'domain'=>$p['domain'],
                'secure'=>$p['secure'],'httponly'=>$p['httponly'],'samesite'=>'Lax']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    }

    public static function check(): bool {
        if (!empty($_SESSION['pending_2fa'])) return false;
        if (empty($_SESSION['user_id']) || empty($_SESSION['session_born']) || !Vault::has('enc_key')) return false;
        $now = time();
        if ($now - (int)($_SESSION['login_at'] ?? 0) > SESSION_LIFETIME)           { self::destroySession(); return false; }
        if ($now - (int)($_SESSION['session_born'] ?? 0) > SESSION_ABSOLUTE_LIFETIME) { self::destroySession(); return false; }
        if (!self::pwdEpochAllows((int)$_SESSION['user_id'], (int)$_SESSION['session_born'])) { self::destroySession(); return false; }
        $_SESSION['login_at'] = $now;
        return true;
    }

    /** セッション開始時刻が pwd_changed_at 以降か（確認できない場合は fail-closed で無効扱い） */
    private static function pwdEpochAllows(int $uid, int $born): bool {
        try {
            $st = Database::getInstance()->prepare('SELECT pwd_changed_at FROM users WHERE id=?');
            $st->execute([$uid]);
            $row = $st->fetch();
            return $row ? ($born >= (int)$row['pwd_changed_at']) : false;
        } catch (Throwable $e) {
            appLog('error', 'pwdEpoch check failed: ' . get_class($e));
            return false;
        }
    }

    public static function requireLogin(): void {
        if (self::isPending2FA()) redirect('index.php?page=login&step=2fa');
        if (self::isPendingMigration()) redirect('index.php?page=login_migrate');
        if (!self::check()) redirect('index.php?page=login');
    }

    /* ================= パスワード検証・再認証 ================= */

    /**
     * 現在のパスワード検証（設定変更・パスワード変更・2FA降格などで使用）。
     * パスワードはデータ暗号鍵の材料でもあるため、必ずレート制限を通す。
     */
    public static function verifyPassword(int $userId, string $password): bool {
        self::$lastVerifyBlocked = false;
        if ($userId <= 0 || $password === '' || strlen($password) > Encryption::MAX_PASSWORD_BYTES) return false;
        $rl = Security::rate('pwverify');
        if ($rl->isBlocked()) { self::$lastVerifyBlocked = true; return false; }
        $st = Database::getInstance()->prepare('SELECT password_hash FROM users WHERE id=?');
        $st->execute([$userId]);
        $row = $st->fetch();
        $ok = $row && password_verify($password, (string)$row['password_hash']);
        if ($ok) $rl->recordSuccess(); else { $rl->recordFailure(); Audit::log('password_verify_fail', $userId); }
        return (bool)$ok;
    }

    /** 再認証: TOTPコードのみ（バックアップコードはログイン時専用） */
    public static function verifyReauth(string $code): bool {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if (!$uid) return false;
        $tfm  = new TwoFAModel();
        $totp = $tfm->getTOTP($uid);
        if (!$totp || !$totp['enabled']) return false;
        $code = preg_replace('/[\s-]/', '', $code);
        if (!preg_match('/^\d{6}$/', $code)) return false;
        $step = null;
        if (!TOTP::verify((string)$totp['secret'], $code, $step)) return false;
        return Security::isNewOtpStep('reauth', (int)$step);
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
        try {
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
            $db->prepare('UPDATE users SET password_hash=?, user_salt=?, pwd_changed_at=?, fmt_mac=? WHERE id=?')
               ->execute([$newHash, $newSalt, $now, Encryption::formatMac($newKey, $userId), $userId]);
            $db->commit();
            Vault::put('enc_key', $newKey);
            $_SESSION['session_born'] = $now;
            $_SESSION['login_at']     = $now;
            session_regenerate_id(true);
            self::clearTrustedDeviceCookie();
            Audit::log('password_changed', $userId, 'trusted devices revoked');
            return ['success'=>true,'message'=>'パスワードを変更しました。信頼済みデバイスはすべて解除されました。'];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            appLog('error', 'ChangePassword: ' . get_class($e) . ' ' . $e->getMessage());
            return ['success'=>false,'message'=>'パスワード変更に失敗しました。データは変更されていません。'];
        }
    }

    private static function reencryptTableColumn(PDO $db, string $table, string $column, int $userId, string $oldKey, string $newKey, bool $nullable): void {
        // テーブル名・カラム名は呼び出し側の固定リテラルのみ
        $field = substr($column, 0, -4); // name_enc → name
        $rows = $db->prepare("SELECT id, {$column} AS enc_val" . Encryption::bindColumns($table) . " FROM {$table} WHERE user_id=?");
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
            $up->execute([Encryption::encrypt($plain, $newKey, $aad), (int)$r['id'], $userId]);
        }
    }

    /* ================= 信頼済みデバイス ================= */

    public static function registerTrustedDevice(int $userId, string $deviceName): bool {
        if ($userId <= 0 || $deviceName === '') return false;
        $selector = bin2hex(random_bytes(16));
        $token = bin2hex(random_bytes(32));
        $exp = time() + self::TRUSTED_DEVICE_TTL;
        if (!(new TrustedDeviceModel())->create($userId, $selector, hash('sha256', $token), $deviceName, date('Y-m-d H:i:s', $exp))) return false;
        setcookie(self::TRUSTED_DEVICE_COOKIE, $selector . '.' . $token, [
            'expires'=>$exp,'path'=>'/','secure'=>isHttps(),'httponly'=>true,'samesite'=>'Lax',
        ]);
        Audit::log('trusted_device_registered', $userId);
        return true;
    }

    public static function clearTrustedDeviceCookie(): void {
        setcookie(self::TRUSTED_DEVICE_COOKIE, '', [
            'expires'=>time()-3600,'path'=>'/','secure'=>isHttps(),'httponly'=>true,'samesite'=>'Lax',
        ]);
    }

    public static function isTrustedDevice(int $userId): bool {
        $raw = $_COOKIE[self::TRUSTED_DEVICE_COOKIE] ?? '';
        if (!is_string($raw) || $raw === '' || $userId <= 0) return false;
        $parts = explode('.', $raw);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') return false;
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

    /** バックアップZIPのパスワード（ダウンロードまで/5分） */
    public static function setBackupPassword(string $pw): void { Vault::put('backup_pw', $pw); $_SESSION['backup_pw_at'] = time(); }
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
