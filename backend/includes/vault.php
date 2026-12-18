<?php
/**
 * セッション内秘密値の保護（Vault）
 *
 * データ復号鍵などをセッションストア（サーバ上のファイル/DB）に平文で置くと、
 * セッションファイルの漏えい（バックアップ・共有ホスティング・LFI）だけで復号されてしまう。
 * そこで「秘密値は AES-256-GCM で包んで SESSION に保存し、包む鍵はブラウザの
 * HttpOnly Cookie(既定 KAKEIBO_VK、VAULT_COOKIE_NAME で変更可) にだけ置く」。両方揃わない限り復号できない。
 */
final class Vault {
    private const COOKIE_DEFAULT = 'KAKEIBO_VK';

    /** Cookie名（複数インストールの同居時は config.php で分離できる） */
    private static function cookieName(): string {
        return defined('VAULT_COOKIE_NAME') ? (string)VAULT_COOKIE_NAME : self::COOKIE_DEFAULT;
    }

    private static function vk(): ?string {
        $c = $_COOKIE[self::cookieName()] ?? '';
        if (!is_string($c) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $c)) return null;
        $raw = base64_decode(strtr($c, '-_', '+/') . '=', true);
        return ($raw !== false && strlen($raw) === 32) ? $raw : null;
    }

    /** 新しい Vault 鍵を発行（ログイン成立のたび）。既存スロットは破棄 */
    public static function begin(): void {
        $raw = random_bytes(32);
        $val = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $_COOKIE[self::cookieName()] = $val;
        $_SESSION['vault'] = [];
        self::setCookie($val, 0);
    }

    public static function put(string $slot, string $secret): bool {
        $k = self::vk();
        if ($k === null) return false;
        if (!is_array($_SESSION['vault'] ?? null)) $_SESSION['vault'] = [];
        $iv = random_bytes(12); $tag = '';
        $ct = openssl_encrypt($secret, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag, 'vault|' . $slot, 16);
        if ($ct === false) return false;
        $_SESSION['vault'][$slot] = base64_encode($iv . $tag . $ct);
        return true;
    }

    public static function get(string $slot): ?string {
        $k = self::vk();
        $vault = $_SESSION['vault'] ?? null;
        $w = is_array($vault) ? ($vault[$slot] ?? null) : null;
        if ($k === null || !is_string($w)) return null;
        $bin = base64_decode($w, true);
        if ($bin === false || strlen($bin) < 28) return null;
        $p = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16), 'vault|' . $slot);
        return $p === false ? null : $p;
    }

    public static function has(string $slot): bool { return self::get($slot) !== null; }

    public static function forget(string ...$slots): void {
        if (!is_array($_SESSION['vault'] ?? null)) return;
        foreach ($slots as $s) unset($_SESSION['vault'][$s]);
    }

    /** ログアウト・セッション失効時 */
    public static function destroy(): void {
        unset($_SESSION['vault'], $_COOKIE[self::cookieName()]);
        if (!headers_sent()) self::setCookie('', time() - 42000);
    }

    /**
     * Vault の Cookie 鍵をローテーションし、既存スロットを新鍵で包み直す。
     * ヘッダ送信後など Cookie を更新できない場合は false（内容は変更しない）。
     */
    public static function rotate(): bool {
        if (headers_sent()) return false;
        $oldKey = self::vk();
        if ($oldKey === null) return false;

        $oldCookie = $_COOKIE[self::cookieName()] ?? null;
        $oldVault  = is_array($_SESSION['vault'] ?? null) ? $_SESSION['vault'] : [];
        $slots = [];
        foreach (array_keys($oldVault) as $slot) {
            if (!is_string($slot)) continue;
            $plain = self::get($slot);
            if ($plain !== null) $slots[$slot] = $plain;
            elseif (function_exists('appLog')) appLog('error', 'Vault::rotate: undecryptable slot dropped: ' . $slot);
        }

        $raw = random_bytes(32);
        $val = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $_COOKIE[self::cookieName()] = $val;
        $_SESSION['vault'] = [];
        foreach ($slots as $slot => $plain) {
            if (!self::put($slot, $plain)) {
                // 失敗したら元の鍵・内容へ戻す
                if (is_string($oldCookie)) $_COOKIE[self::cookieName()] = $oldCookie;
                $_SESSION['vault'] = $oldVault;
                self::setCookie((string)$oldCookie, 0);
                return false;
            }
        }
        self::setCookie($val, 0);
        return true;
    }

    private static function setCookie(string $v, int $exp): void {
        if (headers_sent()) return;
        setcookie(self::cookieName(), $v, ['expires' => $exp, 'path' => '/', 'secure' => isHttps(), 'httponly' => true, 'samesite' => sessionCookieSameSite()]);
    }
}
