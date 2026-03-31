<?php
/**
 * ヘルパー関数
 */

/** XSSサニタイズ */
function h(mixed $str): string {
    return htmlspecialchars((string)$str, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** 金額フォーマット */
function formatMoney(int $amount): string {
    return '¥' . number_format($amount);
}

/** 日付フォーマット */
function formatDate(string $date): string {
    return date('Y年n月j日', strtotime($date));
}

/**
 * アプリのベースURLを動的に取得
 * test.com/kakeibo/ のようにサブディレクトリ配置でも正しく動作
 */
function appBase(): string {
    // index.php のあるディレクトリパスをベースとする
    $script = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    // /kakeibo/index.php → /kakeibo/
    return rtrim(dirname($script), '/') . '/';
}

/** リダイレクト（アプリ内相対パス） */
function redirect(string $path): void {
    // 絶対URLはそのまま、それ以外はベースを付与
    if (strpos($path, 'http') === 0 || strpos($path, '/') === 0) {
        header('Location: ' . $path);
    } else {
        header('Location: ' . appBase() . $path);
    }
    exit;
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
        default   => $type,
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
        default   => $type,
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
