<?php
/**
 * TOTP (Time-based One-Time Password) ライブラリ
 * RFC 6238準拠 / Google Authenticator互換
 */
class TOTP {
    private const DIGITS  = 6;
    private const PERIOD  = 30;
    private const ALGO    = 'sha1';
    private const BASE32_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public const ISSUER  = 'お小遣い帳';

    /** ランダム秘密鍵生成（Base32、16文字=80bit推奨） */
    public static function generateSecret(int $length = 32): string {
        $secret = '';
        for ($i = 0; $i < $length; $i++) {
            $secret .= self::BASE32_CHARS[random_int(0, 31)];
        }
        return $secret;
    }

    /** Base32デコード（スペース・小文字対応） */
    public static function base32Decode(string $secret): string {
        $secret = strtoupper(str_replace([' ', '-'], '', $secret));
        $output = '';
        $v = 0; $vBits = 0;
        for ($i = 0, $len = strlen($secret); $i < $len; $i++) {
            $p = strpos(self::BASE32_CHARS, $secret[$i]);
            if ($p === false) continue;
            $v = ($v << 5) | $p;
            $vBits += 5;
            if ($vBits >= 8) {
                $vBits -= 8;
                $output .= chr(($v >> $vBits) & 0xFF);
            }
        }
        return $output;
    }

    /** OTP計算（timestampが0の場合はtime()を使用） */
    public static function getOTP(string $secret, int $timestamp = 0): string {
        if ($timestamp === 0) $timestamp = time();
        $key     = self::base32Decode($secret);
        if ($key === '') return ''; // 不正なシークレットから推測可能なコードを作らない
        $counter = pack('N2', 0, (int)floor($timestamp / self::PERIOD)); // 64bit big-endian（64bit PHPは2106年まで、32bit PHPは2038年まで）
        $hash    = hash_hmac(self::ALGO, $counter, $key, true);
        $offset  = ord($hash[strlen($hash) - 1]) & 0x0F;
        $code    = (
            ((ord($hash[$offset])   & 0x7F) << 24) |
            ((ord($hash[$offset+1]) & 0xFF) << 16) |
            ((ord($hash[$offset+2]) & 0xFF) <<  8) |
            ((ord($hash[$offset+3]) & 0xFF))
        ) % (10 ** self::DIGITS);
        return str_pad((string)$code, self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * 検証（前後1ステップ = ±30秒 許容）
     * 合致した場合は $matchedStep へ絶対step番号を格納（呼出側がリプレイガードで使用）
     */
    public static function verify(string $secret, string $userCode, ?int &$matchedStep = null): bool {
        if ($secret === '') return false; // 空シークレットは誰でも計算できるため拒否
        $userCode = preg_replace('/[\s-]+/', '', $userCode);
        if (strlen($userCode) !== self::DIGITS) return false;
        $now = time();
        for ($offset = -1; $offset <= 1; $offset++) {
            $step = intdiv($now + $offset * self::PERIOD, self::PERIOD);
            if (hash_equals(self::getOTP($secret, $step * self::PERIOD), $userCode)) {
                $matchedStep = $step;
                return true;
            }
        }
        return false;
    }

    /**
     * QRコード用 otpauth URI を生成
     * 形式: otpauth://totp/ISSUER:USERNAME?secret=SECRET&issuer=ISSUER&...
     */
    public static function getOtpauthUri(string $username, string $secret): string {
        $issuer = self::ISSUER;
        // label = "Issuer:AccountName"
        $label  = rawurlencode($issuer . ':' . $username);
        $params = http_build_query([
            'secret'    => $secret,
            'issuer'    => $issuer,
            'algorithm' => strtoupper(self::ALGO),
            'digits'    => self::DIGITS,
            'period'    => self::PERIOD,
        ]);
        return 'otpauth://totp/' . $label . '?' . $params;
    }

    /**
     * バックアップコードを生成（16文字×10個 = 64bit エントロピー）
     * 旧版の8文字コードも検証側はそのまま受け付ける（保存済みハッシュとの互換）。
     * 返り値: ['0123456789ABCDEF', ...]
     */
    public static function generateBackupCodes(int $count = 10): array {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $codes[] = strtoupper(bin2hex(random_bytes(8)));
        }
        return $codes;
    }
}
