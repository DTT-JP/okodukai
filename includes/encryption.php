<?php
/**
 * 暗号化・復号ライブラリ
 * 方式: AES-256-GCM（認証付き暗号化）
 */
class Encryption {
    private const CIPHER    = 'aes-256-gcm';
    private const IV_LENGTH = 12; // GCM推奨
    private const TAG_LENGTH = 16;
    private const PBKDF2_ALGO = 'sha256';
    private const PBKDF2_ITER = 100000;
    private const KEY_LENGTH  = 32; // 256bit

    /**
     * セッション用複合キーを生成・取得
     * システムキー + ユーザーキー（パスワード+ソルト）を組み合わせる
     */
    public static function deriveUserKey(string $password, string $userSaltHex): string {
        // ユーザー固有キーをPBKDF2で生成
        $userSalt = hex2bin($userSaltHex);
        $userKey  = hash_pbkdf2(
            self::PBKDF2_ALGO,
            $password,
            $userSalt,
            self::PBKDF2_ITER,
            self::KEY_LENGTH,
            true
        );

        // システムキーと組み合わせてfinalキー生成
        $systemKey  = hash('sha256', SYSTEM_ENCRYPTION_KEY, true);
        $finalKey   = hash('sha256', $userKey . $systemKey, true);

        return base64_encode($finalKey);
    }

    /**
     * セッションから暗号化キーを取得
     */
    public static function getSessionKey(): ?string {
        return $_SESSION['enc_key'] ?? null;
    }

    /**
     * データを暗号化
     * 返り値: "base64(iv):base64(tag):base64(ciphertext)"
     */
    public static function encrypt(string $plaintext, string $keyBase64): string {
        $key = base64_decode($keyBase64);
        $iv  = random_bytes(self::IV_LENGTH);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($ciphertext === false) {
            throw new RuntimeException('暗号化に失敗しました: ' . openssl_error_string());
        }

        return base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($ciphertext);
    }

    /**
     * データを復号
     */
    public static function decrypt(string $encrypted, string $keyBase64): ?string {
        $parts = explode(':', $encrypted);
        if (count($parts) !== 3) {
            return null;
        }

        [$ivB64, $tagB64, $ciphertextB64] = $parts;
        $key        = base64_decode($keyBase64);
        $iv         = base64_decode($ivB64);
        $tag        = base64_decode($tagB64);
        $ciphertext = base64_decode($ciphertextB64);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        return ($plaintext === false) ? null : $plaintext;
    }

    /**
     * ユーザーソルトを生成（登録時）
     */
    public static function generateUserSalt(): string {
        return bin2hex(random_bytes(32));
    }
}
