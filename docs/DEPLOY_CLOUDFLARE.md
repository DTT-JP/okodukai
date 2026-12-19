# Cloudflare Pages + Origin Rules + シンフリー鯖 デプロイ手順

現行（PHP 鯖で FE/BE 同居）から、以下の新構成へ移行するためのチェックリストです。

| 役割 | ドメイン / パス | ホスティング |
| --- | --- | --- |
| フロントエンド（FE） | `https://okodukai.dttjp.com/` | Cloudflare Pages (`apps/web`) |
| バックエンド（BE） | `https://api.dttjp.com/okodukai/v1/api.php` | シンフリー鯖 (`backend/`) |

---

## 1. Cloudflare DNS / Origin Rules 設定

1. **DNS**
   - `api.dttjp.com`: **Proxied（オレンジ雲）** を有効にします（Origin Rules は Proxied 時のみ動作）。
   - `sf-sv238.dttjp.com`: シンフリー鯖の IP を指す A/AAAA レコード（**DNS Only / 灰雲** 推奨）。
   - `okodukai.dttjp.com`: Cloudflare Pages のカスタムドメインに設定。

2. **Origin Rules**（Rules → Origin Rules）
   - **マッチ条件**:
     - Hostname equals `api.dttjp.com`
     - AND URI Path starts with `/okodukai/`
   - **Destination（接続先）**:
     - Resolve Override / DNS Record: `sf-sv238.dttjp.com`
   - **Host Header**:
     - そのまま `api.dttjp.com` を維持（シンフリー鯖側で `api.dttjp.com` サブドメインが設定済みのため、Apache のバーチャルホストにそのまま振り分けられます）。
   - **パス**:
     - `api.dttjp.com/okodukai/v1/api.php` → シンフリー鯖の `api.dttjp.com` ドキュメントルート配下 `okodukai/v1/api.php` に到達します。

3. **SSL/TLS**
   - `Full` または `Full (strict)` を使用してください（Flexible だとリダイレクトループや HTTPS 判定ズレが起きます）。
   - シンフリー鯖側の `api.dttjp.com` で無料独自 SSL が有効になっていることを確認してください。

---

## 2. シンフリー鯖（バックエンド）配置

1. `backend/` の中身を、シンフリー鯖の `api.dttjp.com` サブドメイン公開ディレクトリ配下の **`okodukai/v1/`** に配置します。
   - 到達パス例: `<api.dttjp.comのpublic_html>/okodukai/v1/api.php`
2. `config.php` は Web 公開領域外に置くか、`OKODUKAI_CONFIG` 環境変数で明示してください。
   - `bootstrap.php` の既定探索先は優先順に次の2つです（最初に見つかったものを読みます）。
     1. `__DIR__ . '/../../../../../config/config.php'`（v1本番配置: `okodukai/v1/includes/` から 5 階層上の公開領域外）
     2. `__DIR__ . '/../config/config.php'`（フォールバック: `backend/` をそのまま配置した場合の `backend/config/config.php`。`config/` は `.htaccess` で直接アクセスを拒否しています）
3. 必要な環境変数（または `config.php` 定数）を確認します。
   - `OKODUKAI_SYSTEM_KEY`（必須・現行と同じ値）
   - `OKODUKAI_DB_PASS`（必須）
   - `OKODUKAI_ALLOWED_ORIGINS`: 既定値 `https://okodukai.dttjp.com`（複数追加する場合はカンマ区切り）
   - `OKODUKAI_TRUST_PROXY`: 既定値 `1`（Cloudflare の `CF-Connecting-IP` と `X-Forwarded-Proto` を信頼）
   - `OKODUKAI_COOKIE_SAMESITE`: 既定値 `Lax`（`okodukai.dttjp.com` と `api.dttjp.com` は同一サイトのため動作します。Cloudflare Pages のプレビューURL `*.pages.dev` から試す場合のみ `None` に変更）
   - `OKODUKAI_WEBAUTHN_ORIGIN`: 既定値 `https://okodukai.dttjp.com`
   - `OKODUKAI_WEBAUTHN_RP_ID`: 既定値 `okodukai.dttjp.com`（既存パスキー互換のため維持）
4. `backend/.htaccess` により `config/`, `includes/`, `migrations/`, `sessions/` への直接アクセスは拒否され、`DirectoryIndex api.php` により `/okodukai/v1/` と `/okodukai/v1/api.php` の両方で応答します。

---

## 3. Cloudflare Pages（フロントエンド）設定

Cloudflare Pages でこのリポジトリを接続し、以下のように設定します。

- **Framework preset**: `None`（または Vite）
- **Root directory**: `apps/web`
- **Build command**: `npm install && npm run build`
- **Build output directory**: `dist`
- **カスタムドメイン**: `okodukai.dttjp.com`

`apps/web/.env.production` の `VITE_OKODUKAI_API_BASE` が `https://api.dttjp.com/okodukai/v1/api.php` を指しており、
本番ではブラウザから API へ直接接続します（Express プロキシは使いません）。
`apps/web/public/_headers` / `_redirects` によりセキュリティヘッダ・キャッシュ・SPA フォールバックが適用されます。
Web 画面下部に表示される `Web x.y.z` のバージョンは、ビルド時に `scripts/version.mjs` が git 履歴から算出します（Pages のビルドでも自動。設定は不要）。

---

## 4. 動作確認チェック

1. `https://api.dttjp.com/okodukai/v1/api.php?action=session` を開き、JSON（`{"ok":true,...}`）が返ること。
2. `https://okodukai.dttjp.com/` からログイン・セッション維持（`KAKEIBO_SID`, `KAKEIBO_VK` Cookie 送受信）・CSRF・CSV/ZIP ダウンロードが動くこと。
3. 既存のパスキー（WebAuthn）で認証できること。
4. 切替後に旧 PHP 鯖の `okodukai.dttjp.com/` を片付ける（必要なら旧 URL へのアクセスを整理）。
