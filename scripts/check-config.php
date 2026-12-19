<?php
// config.php の「実質的な変更」を検出する。コメント・空白だけの違いは互換あり(=0)とみなす。
// usage: php scripts/check-config.php <old.php> <new.php>   (old が無い場合は '-' を渡す)
//   exit 0 = 変更なし or コメント/空白のみ / exit 1 = 実質的な変更あり（本番configの手動更新が必要）
function significantTokens(string $file): array {
    $src = @file_get_contents($file);
    if ($src === false) { return ['__MISSING__']; }
    $out = [];
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) {
            if (in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG, T_CLOSE_TAG], true)) continue;
            $out[] = $t[0] . ':' . $t[1];
        } else {
            $out[] = $t;
        }
    }
    return $out;
}
[$old, $new] = [$argv[1] ?? '-', $argv[2] ?? ''];
$a = $old === '-' ? ['__MISSING__'] : significantTokens($old);
$b = significantTokens($new);
if ($a === $b) { echo "config.php: 実質的な変更なし（コメント/空白のみ）\n"; exit(0); }
echo "config.php: 実質的な変更があります（設定値・定数・コードの追加/変更/削除）\n";
exit(1);
