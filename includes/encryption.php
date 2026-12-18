<?php
/**
 * 暗号化・復号ライブラリ（新形式 v3）
 *
 * 保存形式:  "v3:" + base64(iv) + ":" + base64(tag) + ":" + base64(ciphertext)   (AES-256-GCM)
 * AAD(必須): "okodukai|v3|テーブル|行ID|フィールド|ユーザーID|束縛値"
 *            束縛値 = 同じ行の平文カラム（取引なら type/t_date/wallet_id/category_id 等）。
 *            → セルの付け替え・平文カラム改ざん（残高操作）が GCM 認証で検知される。
 *
 * 鍵導出:    userKey  = PBKDF2-SHA256(password, user_salt, 600,000回)
 *            dataKey  = HKDF-SHA256(userKey, salt=SHA256(システム鍵), info="okodukai/v3/data-key")
 *
 * 旧形式（AADなし "iv:tag:ct" / 旧"v2:"）の復号は LegacyCrypto に隔離してあり、
 * データ移行ゲートと、移行前ユーザーの2FA検証（TOTP秘密鍵の読取）でのみ使用する。
 * 通常のモデル層は旧形式を一切受け付けない（フォールバックなし = 形式ダウングレード不可）。
 */
final class Encryption {
    private const CIPHER      = 'aes-256-gcm';
    private const IV_LENGTH   = 12;
    private const TAG_LENGTH  = 16;
    private const KEY_LENGTH  = 32;
    public  const PBKDF2_ITER = 600000;
    public  const PREFIX      = 'v3:';
    public  const MAX_PASSWORD_BYTES = 1024; // 超長パスワードによるKDF消費DoSを防ぐ

    /** 新形式のデータ鍵（base64）を導出 */
    public static function deriveUserKey(string $password, string $userSaltHex): string {
        if ($userSaltHex === '' || strlen($userSaltHex) % 2 !== 0 || !ctype_xdigit($userSaltHex)) {
            throw new RuntimeException('ソルトが不正です。');
        }
        $salt = hex2bin($userSaltHex);
        if ($salt === false || $salt === '') throw new RuntimeException('ソルトが不正です。');
        $userKey = hash_pbkdf2('sha256', $password, $salt, self::PBKDF2_ITER, self::KEY_LENGTH, true);
        $sysKey  = hash('sha256', SYSTEM_ENCRYPTION_KEY, true);
        return base64_encode(hash_hkdf('sha256', $userKey, self::KEY_LENGTH, 'okodukai/v3/data-key', $sysKey));
    }

    /** セッション内のデータ鍵（Vault経由。完全ログイン前は pending 鍵） */
    public static function getSessionKey(): ?string {
        return Vault::get('enc_key') ?? Vault::get('pending_enc_key');
    }

    /** 暗号化（AAD必須） */
    public static function encrypt(string $plaintext, string $keyBase64, string $aad): string {
        $key = self::decodeKey($keyBase64);
        $iv  = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ct  = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, self::TAG_LENGTH);
        if ($ct === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new RuntimeException('暗号化に失敗しました。');
        }
        return self::PREFIX . base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($ct);
    }

    /** 復号。v3以外・AAD不一致・改ざんはすべて null（例外は投げない） */
    public static function decrypt(string $encrypted, string $keyBase64, string $aad): ?string {
        $parts = explode(':', $encrypted);
        if (count($parts) !== 4 || $parts[0] !== 'v3') return null;
        $key = base64_decode($keyBase64, true);
        $iv  = base64_decode($parts[1], true);
        $tag = base64_decode($parts[2], true);
        $ct  = base64_decode($parts[3], true);
        if ($key === false || strlen($key) !== self::KEY_LENGTH
            || $iv === false || strlen($iv) !== self::IV_LENGTH
            || $tag === false || strlen($tag) !== self::TAG_LENGTH || $ct === false) return null;
        $plain = openssl_decrypt($ct, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
        return $plain === false ? null : $plain;
    }

    public static function isV3(?string $enc): bool {
        return is_string($enc) && str_starts_with($enc, self::PREFIX);
    }

    public static function generateUserSalt(): string {
        return bin2hex(random_bytes(32));
    }

    /** セル単位AAD。$bind には同じ行の平文カラムを束縛する（bindFor() で生成） */
    public static function aad(string $table, int $rowId, string $field, int $userId, string $bind = ''): string {
        return 'okodukai|v3|' . $table . '|' . $rowId . '|' . $field . '|' . $userId . '|' . $bind;
    }

    /**
     * 行の平文カラムから束縛値を作る。
     *   transactions: type / t_date / wallet_id / category_id
     *   wallets, categories: type
     */
    public static function bindFor(string $table, array $row): string {
        return match ($table) {
            'transactions' => (string)$row['type'] . '|' . (string)$row['t_date'] . '|' . (int)$row['wallet_id'] . '|' . (int)$row['category_id'],
            'wallets', 'categories' => (string)$row['type'],
            default => '',
        };
    }

    /** 束縛値の生成に必要な平文カラム（SQL SELECT用の固定リテラル） */
    public static function bindColumns(string $table): string {
        return match ($table) {
            'transactions' => ', type, t_date, wallet_id, category_id',
            'wallets', 'categories' => ', type',
            default => '',
        };
    }

    /** ユーザーごとの「形式ステータス」MAC（ダウングレード検知用） */
    public static function formatMac(string $keyBase64, int $userId): string {
        $key = self::decodeKey($keyBase64);
        $macKey = hash_hkdf('sha256', $key, 32, 'okodukai/v3/fmt-mac');
        return hash_hmac('sha256', 'okodukai/fmt/v3|' . $userId, $macKey);
    }

    private static function decodeKey(string $keyBase64): string {
        $key = base64_decode($keyBase64, true);
        if ($key === false || strlen($key) !== self::KEY_LENGTH) throw new RuntimeException('暗号鍵が不正です。');
        return $key;
    }
}

/**
 * 旧形式の復号（読み取り専用）。移行ゲートと移行前ユーザーの2FA検証でのみ使用。
 *   v1: "iv:tag:ct"（AADなし）  鍵 = SHA256( PBKDF2-SHA256-100k(pw,salt) || SHA256(旧システム鍵) )
 *   v2: "v2:iv:tag:ct"（AAD "sec1|表|行|項目|ユーザー"）  鍵はv1と同じ
 * ここには encrypt() を置かない。旧形式は二度と書き込まない。
 */
final class LegacyCrypto {
    private const LEGACY_ITER = 100000;

    public static function available(): bool {
        return defined('LEGACY_SYSTEM_ENCRYPTION_KEY') && LEGACY_SYSTEM_ENCRYPTION_KEY !== '';
    }

    /** 旧形式のデータ鍵（base64）。旧システム鍵が未設定なら null */
    public static function deriveKey(string $password, string $userSaltHex): ?string {
        if (!self::available()) return null;
        if ($userSaltHex === '' || strlen($userSaltHex) % 2 !== 0 || !ctype_xdigit($userSaltHex)) return null;
        $salt = hex2bin($userSaltHex);
        if ($salt === false || $salt === '') return null;
        $userKey = hash_pbkdf2('sha256', $password, $salt, self::LEGACY_ITER, 32, true);
        $sysKey  = hash('sha256', LEGACY_SYSTEM_ENCRYPTION_KEY, true);
        return base64_encode(hash('sha256', $userKey . $sysKey, true));
    }

    public static function aadV2(string $table, int $rowId, string $field, int $userId): string {
        return 'sec1|' . $table . '|' . $rowId . '|' . $field . '|' . $userId;
    }

    /** 旧形式を復号。復号できなければ null */
    public static function decrypt(string $encrypted, string $keyBase64, int $rowId, string $table, string $field, int $userId): ?string {
        $parts = explode(':', $encrypted);
        $aad = '';
        if (count($parts) === 4 && $parts[0] === 'v2') {
            [, $iv, $tag, $ct] = $parts;
            $aad = self::aadV2($table, $rowId, $field, $userId);
        } elseif (count($parts) === 3) {
            [$iv, $tag, $ct] = $parts;
        } else {
            return null;
        }
        $key = base64_decode($keyBase64, true);
        $iv  = base64_decode($iv, true);
        $tag = base64_decode($tag, true);
        $ct  = base64_decode($ct, true);
        if ($key === false || strlen($key) !== 32 || $iv === false || strlen($iv) !== 12
            || $tag === false || strlen($tag) !== 16 || $ct === false) return null;
        $plain = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
        return $plain === false ? null : $plain;
    }

    /** 旧形式セルか（v3でなく、空でもない） */
    public static function isLegacyCell(?string $enc): bool {
        return is_string($enc) && $enc !== '' && !Encryption::isV3($enc);
    }
}
