<?php
/**
 * セッション内秘密値の保護（Vault）
 *
 * データ復号鍵などをセッションストア（サーバ上のファイル/DB）に平文で置くと、
 * セッションファイルの漏えい（バックアップ・共有ホスティング・LFI）だけで復号されてしまう。
 * そこで「秘密値は AES-256-GCM で包んで SESSION に保存し、包む鍵はブラウザの
 * HttpOnly Cookie(KAKEIBO_VK) にだけ置く」。両方揃わない限り復号できない。
 */
final class Vault {
    private const COOKIE = 'KAKEIBO_VK';

    private static function vk(): ?string {
        $c = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($c) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $c)) return null;
        $raw = base64_decode(strtr($c, '-_', '+/') . '=', true);
        return ($raw !== false && strlen($raw) === 32) ? $raw : null;
    }

    /** 新しい Vault 鍵を発行（ログイン成立のたび）。既存スロットは破棄 */
    public static function begin(): void {
        $raw = random_bytes(32);
        $val = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $_COOKIE[self::COOKIE] = $val;
        $_SESSION['vault'] = [];
        self::setCookie($val, 0);
    }

    public static function put(string $slot, string $secret): bool {
        $k = self::vk();
        if ($k === null) return false;
        $iv = random_bytes(12); $tag = '';
        $ct = openssl_encrypt($secret, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag, 'vault|' . $slot, 16);
        if ($ct === false) return false;
        $_SESSION['vault'][$slot] = base64_encode($iv . $tag . $ct);
        return true;
    }

    public static function get(string $slot): ?string {
        $k = self::vk();
        $w = $_SESSION['vault'][$slot] ?? null;
        if ($k === null || !is_string($w)) return null;
        $bin = base64_decode($w, true);
        if ($bin === false || strlen($bin) < 29) return null;
        $p = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16), 'vault|' . $slot);
        return $p === false ? null : $p;
    }

    public static function has(string $slot): bool { return self::get($slot) !== null; }

    public static function forget(string ...$slots): void {
        foreach ($slots as $s) unset($_SESSION['vault'][$s]);
    }

    /** ログアウト・セッション失効時 */
    public static function destroy(): void {
        unset($_SESSION['vault'], $_COOKIE[self::COOKIE]);
        if (!headers_sent()) self::setCookie('', time() - 42000);
    }

    private static function setCookie(string $v, int $exp): void {
        if (headers_sent()) return;
        setcookie(self::COOKIE, $v, ['expires' => $exp, 'path' => '/', 'secure' => isHttps(), 'httponly' => true, 'samesite' => 'Lax']);
    }
}
