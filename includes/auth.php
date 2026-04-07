<?php
/**
 * 認証クラス
 * ログインフロー: ID+PW → (2FA有効) → [TOTP / パスキー / バックアップコード] → 完了
 */
class Auth {
    private PDO $db;
    private const TRUSTED_DEVICE_COOKIE = 'okodukai_trusted_device';
    private const TRUSTED_DEVICE_TTL    = 7776000; // 90 days
    public function __construct() { $this->db = Database::getInstance(); }

    public function register(string $username, string $password): array {
        if (mb_strlen($username) < 3 || mb_strlen($username) > 50)
            return ['success'=>false,'message'=>'ユーザー名は3〜50文字で入力してください。'];
        if (mb_strlen($password) < 8)
            return ['success'=>false,'message'=>'パスワードは8文字以上で入力してください。'];
        $stmt = $this->db->prepare('SELECT id FROM users WHERE username=?');
        $stmt->execute([$username]);
        if ($stmt->fetch()) return ['success'=>false,'message'=>'そのユーザー名は既に使用されています。'];
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $salt = Encryption::generateUserSalt();
        try {
            $this->db->prepare('INSERT INTO users (username,password_hash,user_salt) VALUES (?,?,?)')
                     ->execute([$username, $hash, $salt]);
            $uid = (int)$this->db->lastInsertId();
            $this->createDefaults($uid, $password, $salt);
            return ['success'=>true,'message'=>'ユーザー登録が完了しました。'];
        } catch (PDOException $e) {
            error_log('Register: '.$e->getMessage());
            return ['success'=>false,'message'=>'登録中にエラーが発生しました。'];
        }
    }

    public function login(string $username, string $password): array {
        $stmt = $this->db->prepare('SELECT id,password_hash,user_salt FROM users WHERE username=?');
        $stmt->execute([$username]);
        $user = $stmt->fetch();
        if (!$user || !password_verify($password, $user['password_hash'])) {
            password_verify('dummy','$argon2id$v=19$m=65536,t=4,p=1$dummy');
            return ['success'=>false,'message'=>'ユーザー名またはパスワードが正しくありません。'];
        }
        session_regenerate_id(true);
        $_SESSION['user_id']  = (int)$user['id'];
        $_SESSION['username'] = $username;
        $_SESSION['enc_key']  = Encryption::deriveUserKey($password, $user['user_salt']);
        $_SESSION['login_at'] = time();
        $tfm  = new TwoFAModel();
        $totp = $tfm->getTOTP((int)$user['id']);
        if ($totp && $totp['enabled']) {
            if ($tfm->getTrustedDeviceEnabled((int)$user['id']) && self::isTrustedDevice((int)$user['id'])) {
                return ['success'=>true,'message'=>'記憶済みデバイスのため2段階認証をスキップしました。'];
            }
            $_SESSION['pending_2fa'] = true;
            $_SESSION['pending_user_salt'] = $user['user_salt'];
            return ['success'=>true,'need_2fa'=>true,
                    'has_passkey'=>$tfm->hasPasskey((int)$user['id']),
                    'passkey_ids'=>$tfm->getCredentialIds((int)$user['id'])];
        }
        return ['success'=>true,'message'=>'ログインしました。'];
    }

    public function logout(): void {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(),'',time()-42000,$p['path'],$p['domain'],$p['secure'],$p['httponly']);
        }
        session_destroy();
    }

    public static function check(): bool {
        if (empty($_SESSION['user_id'])||empty($_SESSION['enc_key'])) return false;
        if (time()-($_SESSION['login_at']??0) > SESSION_LIFETIME) { session_destroy(); return false; }
        $_SESSION['login_at'] = time();
        return true;
    }

    public static function requireLogin(): void {
        if (!self::check()) redirect('index.php?page=login');
    }

    /**
     * 再認証: TOTPコードのみ（バックアップコードはログイン時専用）
     */
    public static function verifyReauth(string $code): bool {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if (!$uid) return false;
        $tfm  = new TwoFAModel();
        $totp = $tfm->getTOTP($uid);
        if (!$totp || !$totp['enabled']) return false;
        // 6桁の数字のみ許可
        $code = preg_replace('/[\s-]/', '', $code);
        if (!preg_match('/^\d{6}$/', $code)) return false;
        return TOTP::verify($totp['secret'], $code);
    }

    /** 再認証: パスキー (credential_id一致かつ同一user) */
    public static function verifyReauthPasskey(string $credentialId, string $rawId = ''): bool {
        $uid = (int)($_SESSION['user_id']??0);
        if (!$uid) return false;
        $tfm = new TwoFAModel();
        $pk  = $tfm->findByCredentialAny($credentialId, $rawId);
        if ($pk && (int)$pk['user_id']===$uid) {
            $tfm->updateSignCount($pk['credential_id'], ($pk['sign_count']??0)+1);
            return true;
        }
        return false;
    }

    /**
     * 再認証済みパスワード変更:
     * 既存データを旧キー→新キーで再暗号化し、password_hash / user_salt / セッション鍵を更新する
     */
    public static function changePasswordWithReencrypt(int $userId, string $newPassword): array {
        if ($userId <= 0) return ['success'=>false,'message'=>'ユーザー情報が不正です。'];
        if (mb_strlen($newPassword) < 8) return ['success'=>false,'message'=>'パスワードは8文字以上で入力してください。'];
        $oldKey = Encryption::getSessionKey();
        if (!$oldKey) return ['success'=>false,'message'=>'セッションが無効です。再ログインしてください。'];

        $db = Database::getInstance();
        try {
            $db->beginTransaction();

            $newSalt = Encryption::generateUserSalt();
            $newKey  = Encryption::deriveUserKey($newPassword, $newSalt);
            $newHash = password_hash($newPassword, PASSWORD_ARGON2ID);

            self::reencryptTableColumn($db, 'wallets',            'name_enc',        $userId, $oldKey, $newKey);
            self::reencryptTableColumn($db, 'wallets',            'gift_number_enc', $userId, $oldKey, $newKey, true);
            self::reencryptTableColumn($db, 'categories',         'name_enc',        $userId, $oldKey, $newKey);
            self::reencryptTableColumn($db, 'transactions',       'amount_enc',      $userId, $oldKey, $newKey);
            self::reencryptTableColumn($db, 'transactions',       'description_enc', $userId, $oldKey, $newKey);
            self::reencryptTableColumn($db, 'transactions',       'notes_enc',       $userId, $oldKey, $newKey, true);
            self::reencryptTableColumn($db, 'user_2fa',           'secret_enc',      $userId, $oldKey, $newKey);
            self::reencryptTableColumn($db, 'user_2fa',           'backup_codes_enc',$userId, $oldKey, $newKey, true);
            self::reencryptTableColumn($db, 'user_passkeys',      'device_name_enc', $userId, $oldKey, $newKey, true);
            self::reencryptTableColumn($db, 'user_trusted_devices','device_name_enc',$userId, $oldKey, $newKey);

            $db->prepare('UPDATE users SET password_hash=?, user_salt=? WHERE id=?')
               ->execute([$newHash, $newSalt, $userId]);

            $db->commit();
            $_SESSION['enc_key'] = $newKey;
            return ['success'=>true,'message'=>'パスワードを変更しました。'];
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('ChangePassword: '.$e->getMessage());
            return ['success'=>false,'message'=>'パスワード変更に失敗しました。'];
        }
    }

    private static function reencryptTableColumn(PDO $db, string $table, string $column, int $userId, string $oldKey, string $newKey, bool $nullable = false): void {
        $rows = $db->prepare("SELECT id, {$column} AS enc_val FROM {$table} WHERE user_id=?");
        $rows->execute([$userId]);
        $up = $db->prepare("UPDATE {$table} SET {$column}=? WHERE id=? AND user_id=?");
        foreach ($rows->fetchAll() as $r) {
            $enc = $r['enc_val'] ?? null;
            if ($enc === null || $enc === '') {
                if (!$nullable) throw new RuntimeException("{$table}.{$column} が空です。");
                continue;
            }
            $plain = Encryption::decrypt((string)$enc, $oldKey);
            if ($plain === null) throw new RuntimeException("{$table}.{$column} の復号に失敗しました。");
            $up->execute([Encryption::encrypt($plain, $newKey), (int)$r['id'], $userId]);
        }
    }

    public static function registerTrustedDevice(int $userId, string $deviceName): bool {
        if ($userId <= 0 || $deviceName === '') return false;
        $selector = bin2hex(random_bytes(16));
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $exp = time() + self::TRUSTED_DEVICE_TTL;
        $model = new TrustedDeviceModel();
        $ok = $model->create($userId, $selector, $tokenHash, $deviceName, date('Y-m-d H:i:s', $exp));
        if (!$ok) return false;
        $cookieVal = $selector . '.' . $token;
        setcookie(self::TRUSTED_DEVICE_COOKIE, $cookieVal, [
            'expires'  => $exp,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        return true;
    }

    public static function clearTrustedDeviceCookie(): void {
        setcookie(self::TRUSTED_DEVICE_COOKIE, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function isTrustedDevice(int $userId): bool {
        $raw = $_COOKIE[self::TRUSTED_DEVICE_COOKIE] ?? '';
        if (!$raw || $userId <= 0) return false;
        $parts = explode('.', $raw);
        if (count($parts) !== 2) return false;
        [$selector, $token] = $parts;
        if ($selector === '' || $token === '') return false;
        $model = new TrustedDeviceModel();
        $row = $model->findValidBySelector($userId, $selector);
        if (!$row) return false;
        $ok = hash_equals((string)$row['token_hash'], hash('sha256', $token));
        if ($ok) $model->touch((int)$row['id']);
        return $ok;
    }

    private function createDefaults(int $uid, string $pw, string $salt): void {
        $key = Encryption::deriveUserKey($pw, $salt);
        $ws  = $this->db->prepare('INSERT INTO wallets (user_id,type,name_enc) VALUES (?,?,?)');
        foreach ([['cash','財布'],['prepaid','Suica'],['prepaid','PayPay']] as [$t,$n])
            $ws->execute([$uid,$t,Encryption::encrypt($n,$key)]);
        $cs = $this->db->prepare('INSERT INTO categories (user_id,name_enc,type) VALUES (?,?,?)');
        foreach ([
            ['income','給与'],['income','副収入'],['income','雑収入'],
            ['expense','食費'],['expense','日用品'],['expense','交通費'],
            ['expense','娯楽'],['expense','医療・健康'],['expense','衣服・美容'],
            ['expense','通信費'],['expense','光熱費'],['expense','その他'],
        ] as [$t,$n]) $cs->execute([$uid,Encryption::encrypt($n,$key),$t]);
    }
}
