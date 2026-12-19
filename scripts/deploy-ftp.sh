#!/usr/bin/env bash
# バックエンドを FTPS で配備する。
#   - config/ と sessions/ は転送しない（サーバー側のものを保持）
#   - .htaccess も含め、それ以外は毎回上書き
#   - 前回配備したファイル一覧(.deploy-manifest)との差分だけを削除（ログ/データ等、
#     こちらが配備していないファイルは絶対に消さない）。config/sessions/logs/data 配下と *.log は常に保護
# 必須env: FTP_SERVER FTP_USERNAME FTP_PASSWORD FTP_DIR  任意: FTP_PORT FTP_VERIFY_CERT(1/0) RELEASE_VERSION
set -euo pipefail
: "${FTP_SERVER:?}" "${FTP_USERNAME:?}" "${FTP_PASSWORD:?}" "${FTP_DIR:?}" "${RELEASE_VERSION:?}"
cd "$(dirname "$0")/.."
STAGE="$(mktemp -d)"; WORK="$(mktemp -d)"; trap 'rm -rf "$STAGE" "$WORK"' EXIT

# 1) ステージング（config/ sessions/ を除外）
tar -C backend --exclude='./config' --exclude='./sessions' --exclude='./.git*' -cf - . | tar -C "$STAGE" -xf -
node scripts/version.mjs write-backend "$STAGE/includes/version.php" "$RELEASE_VERSION"
( cd "$STAGE" && find . -type f ! -name '.deploy-manifest' | sed 's|^\./||' | LC_ALL=C sort ) > "$WORK/new.manifest"
# api.php は最後にアップロード（includes を先に揃える）
{ grep -vx 'api.php' "$WORK/new.manifest" || true; grep -x 'api.php' "$WORK/new.manifest" || true; } > "$WORK/upload.order"

PORT="${FTP_PORT:-21}"
VERIFY=$([ "${FTP_VERIFY_CERT:-1}" = "0" ] && echo no || echo yes)
cat > "$WORK/head.lftp" <<LFTP
set cmd:fail-exit yes
set net:max-retries 3
set net:timeout 30
set ftp:ssl-force true
set ftp:ssl-protect-data true
set ssl:verify-certificate $VERIFY
open -u "$FTP_USERNAME","$FTP_PASSWORD" -p $PORT "$FTP_SERVER"
cd "$FTP_DIR"
LFTP

# 2) 前回のマニフェスト取得（無ければ空）
cat "$WORK/head.lftp" > "$WORK/get.lftp"
echo "get -O \"$WORK\" .deploy-manifest -o prev.manifest || echo none" >> "$WORK/get.lftp"
chmod 600 "$WORK"/*.lftp
set +e; lftp -f "$WORK/get.lftp" >/dev/null 2>&1; set -e
[ -f "$WORK/prev.manifest" ] || : > "$WORK/prev.manifest"

# 3) 削除対象 = 前回あって今回無い（保護パスは除外）
LC_ALL=C comm -23 <(LC_ALL=C sort "$WORK/prev.manifest") "$WORK/new.manifest" \
  | grep -Ev '^(config|sessions|logs?|data)/|\.log$|^\.' > "$WORK/delete.list" || true
# '.htaccess' 等のドット始まりは配備対象なので削除対象にできるのは「サブディレクトリ内」のみ許可
LC_ALL=C comm -23 <(LC_ALL=C sort "$WORK/prev.manifest") "$WORK/new.manifest" \
  | grep -E '/\.' | grep -Ev '^(config|sessions|logs?|data)/|\.log$' >> "$WORK/delete.list" || true

# 4) アップロード＋削除＋マニフェスト更新
cp "$WORK/head.lftp" "$WORK/run.lftp"
{
  while IFS= read -r d; do [ -n "$d" ] && echo "mkdir -p -f \"$d\""; done < <(sed -n 's|/[^/]*$||p' "$WORK/upload.order" | LC_ALL=C sort -u)
  while IFS= read -r f; do
    dir="$(dirname "$f")"; [ "$dir" = "." ] && dir=""
    echo "put -O \"./$dir\" \"$STAGE/$f\""
  done < "$WORK/upload.order"
  while IFS= read -r f; do [ -n "$f" ] && echo "rm -f \"$f\""; done < "$WORK/delete.list"
  echo "put -O . \"$WORK/new.manifest\" -o .deploy-manifest"
  echo "bye"
} >> "$WORK/run.lftp"
chmod 600 "$WORK/run.lftp"
echo "アップロード $(wc -l < "$WORK/upload.order") 件 / 削除 $(grep -c . "$WORK/delete.list" || true) 件"
[ -s "$WORK/delete.list" ] && sed 's/^/  削除: /' "$WORK/delete.list"
lftp -f "$WORK/run.lftp"
echo "FTP 配備完了 (version $RELEASE_VERSION)"
