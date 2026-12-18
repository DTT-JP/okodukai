<?php
/**
 * ヘルパー関数
 */

/** XSSサニタイズ */
function h(mixed $str): string {
    return htmlspecialchars((string)$str, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
}

/** 金額フォーマット（負数は -¥1,234 の形） */
function formatMoney(int $amount): string {
    return ($amount < 0 ? '-' : '') . '¥' . number_format(abs($amount));
}

/** 日付フォーマット */
function formatDate(string $date): string {
    $t = strtotime($date);
    return $t === false ? '' : date('Y年n月j日', $t);
}

/**
 * アプリのベースURLを動的に取得
 * test.com/kakeibo/ のようにサブディレクトリ配置でも正しく動作
 */
function appBase(): string {
    // index.php のあるディレクトリパスをベースとする
    // （SCRIPT_NAME に制御文字や引用符が混じってもヘッダ注入にならないよう除去する）
    $script = (string)preg_replace('/[\x00-\x1F\x7F"\'\\\\]/', '', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    if ($script === '') $script = '/index.php';
    // /kakeibo/index.php → /kakeibo/
    $dir = rtrim(dirname($script), '/');
    $dir = (string)preg_replace('#^/+#', '/', $dir); // //host/ のようなプロトコル相対化を防ぐ
    if ($dir === '' || $dir === '.') return '/';
    return '/' . ltrim($dir, '/') . '/';
}

/** リダイレクト（アプリ内相対パスのみ許可） */
function redirect(string $path): void {
    // オープンリダイレクト対策: 絶対URL・プロトコル相対・改行を含むものは拒否
    if ($path === ''
        || !preg_match('/^[A-Za-z0-9_\-.\/?=&%+,:;#@~]*$/', $path)   // 改行・バックスラッシュ・空白・制御文字を拒否
        || preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*:#', $path)          // スキーム付き
        || str_starts_with($path, '//') || str_starts_with($path, '/\\')
        || str_contains($path, '..')) {
        $path = 'index.php?page=dashboard';
    }
    // 先頭スラッシュは除去してアプリベース配下へ固定
    header('Location: ' . appBase() . ltrim($path, '/'));
    exit;
}

/** JSへ安全に埋め込むためのJSONエンコード（HTML特殊文字をエスケープ） */
function jse(mixed $v): string {
    return (string)json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** フラッシュメッセージ セット */
function setFlash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

/** フラッシュメッセージ 取得（1回のみ） */
function getFlash(): ?array {
    if (!empty($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

/** ウォレットタイプの日本語名 */
function walletTypeLabel(string $type): string {
    return match($type) {
        'cash'    => '現金',
        'prepaid' => 'プリペイド',
        'gift'    => 'ギフト',
        default   => '不明',
    };
}

/** ウォレットタイプのアイコン */
function walletTypeIcon(string $type): string {
    return match($type) {
        'cash'    => '💴',
        'prepaid' => '💳',
        'gift'    => '🎁',
        default   => '💰',
    };
}

/** カテゴリタイプの日本語名 */
function categoryTypeLabel(string $type): string {
    return match($type) {
        'income'  => '収入',
        'expense' => '支出',
        default   => '不明',
    };
}

/** 現在の年月を取得 */
function getCurrentYearMonth(): array {
    $year  = isset($_GET['year'])  ? (int)$_GET['year']  : (int)date('Y');
    $month = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('n');
    // バリデーション
    if ($year < 2000 || $year > 2100) $year = (int)date('Y');
    if ($month < 1 || $month > 12)    $month = (int)date('n');
    return [$year, $month];
}

/** 前月・翌月のURLパラメータ */
function prevNextMonth(int $year, int $month): array {
    $prev = ($month === 1) ? ['year' => $year - 1, 'month' => 12] : ['year' => $year, 'month' => $month - 1];
    $next = ($month === 12) ? ['year' => $year + 1, 'month' => 1]  : ['year' => $year, 'month' => $month + 1];
    return [$prev, $next];
}
