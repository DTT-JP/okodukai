# 💰 お小遣い帳（okodukai）

見た目・機能・DBスキーマ・暗号化形式（AES-256-GCM + AAD）を維持したまま、**Cloudflare Pages（FE）** と **シンフリー鯖 PHP API（BE / Cloudflare Origin Rules 経由）** に完全分離し、将来的なクライアント追加に対応できるモノレポ構成です。

## 本番構成

| 要素 | URL | 配置先 |
| --- | --- | --- |
| Web フロントエンド（FE） | `https://okodukai.dttjp.com/` | Cloudflare Pages（`apps/web`、ビルド出力 `dist`） |
| バックエンド API（BE） | `https://api.dttjp.com/okodukai/v1/api.php` | シンフリー鯖（`backend/`） |

- Cloudflare Origin Rules で `api.dttjp.com/okodukai/*` を `sf-sv238.dttjp.com` の `okodukai/` へ転送
- シンフリー鯖側では `api.dttjp.com` がサブドメイン指定されているため、`okodukai/v1/` に配置するだけで到達

## ディレクトリ構成

```
okodukai/
├── apps/
│   ├── web/                    # 新 Web クライアント（modern / React + Vite + Tailwind）
│   │   ├── src/                # 画面・API クライアント・型定義
│   │   ├── public/             # _headers / _redirects（Cloudflare Pages 用）
│   │   ├── .env.production     # 本番ビルド時の API 接続先
│   │   └── server.ts           # ローカル開発用 Express プロキシ（本番では未使用）
│   ├── android/                # Android ネイティブクライアント（Kotlin / Jetpack Compose）
│   └── README.md               # 将来クライアント（android/ ios/ desktop/ 等）追加ガイド
├── backend/                    # シンフリー鯖配置用 PHP JSON API（okodukai/v1/ 配下に配置）
│   ├── .htaccess               # DirectoryIndex api.php + 内部ディレクトリ保護
│   ├── api.php                 # API エントリポイント
│   ├── config/config.php       # 環境変数優先・新構成向け既定値（CORS / WebAuthn / TRUST_PROXY）
│   ├── includes/               # 既存ロジック（Cloudflare IP・Cookie SameSite 一貫化済み）
│   ├── migrations/             # DB 移行 SQL
│   ├── sessions/               # セッション保存用
│   └── schema.sql              # DB スキーマ
├── docs/
│   ├── DEPLOY_CLOUDFLARE.md    # Cloudflare Pages + Origin Rules + シンフリー鯖 手順書
│   ├── NATIVE_CLIENT_API.md    # ネイティブクライアント連携 API 仕様
│   └── SECURITY_AUDIT_REPORT.md
├── .github/workflows/
│   ├── pr-dev.yml / pr-main.yml          # PR のビルド確認（dev 向け / main 向け）
│   ├── dev-release.yml                   # dev 更新 → debug APK の Pre-release
│   └── release.yml                       # main 更新 → 署名付きAPK・FTP配備・Release
└── LICENSE
```

## 主な変更点（旧 `okodukai-separated` からの差分）

- **リポジトリ整理**: `frontend/` → `apps/web/` に移動し、将来の別クライアント追加に対応。ドキュメントを `docs/` に集約。
- **Cloudflare Pages 対応**: `apps/web/config.js` と `apps/web/js/api.js` の接続先を `https://api.dttjp.com/okodukai/v1/api.php` に更新し、`apps/web/_headers` を追加（`.htaccess` は削除）。
- **API / Cloudflare Origin Rules 対応**:
  - `backend/includes/bootstrap.php`: `TRUST_PROXY=1` 時に `CF-Connecting-IP` を優先取得。`sessionCookieSameSite()` ヘルパーを追加。
  - `backend/includes/auth.php`, `vault.php`: ハードコードされていた `'samesite' => 'Lax'` を `sessionCookieSameSite()` に統一（`OKODUKAI_COOKIE_SAMESITE=None` 指定時に全 Cookie へ反映されるよう修正）。
  - `backend/config/config.php`: `ALLOWED_ORIGINS` / `TRUST_PROXY` / `WEBAUTHN_ORIGIN` / `WEBAUTHN_RP_ID` を新構成向け既定値に更新（環境変数での上書きは維持）。
  - `backend/.htaccess`: `DirectoryIndex api.php` を追加。
- **見た目・機能・データ互換性**: `index.html`、`css/app.css`、`js/app.js`、`js/views/*`、`assets/*`、`manifest.json`、`sw.js`、`schema.sql`、暗号化・認証ロジックは一切変更なし。

詳細な手順は [`docs/DEPLOY_CLOUDFLARE.md`](docs/DEPLOY_CLOUDFLARE.md) を参照してください。

## ビルド・リリース（GitHub Actions）

ブランチ運用（`main` / `dev` / `fix/*`）、自動リリース、バージョン採番、FTP 配備、署名付き APK の仕組みは [`docs/CICD.md`](docs/CICD.md) を参照してください。
コントリビュートの方法は [`CONTRIBUTING.md`](CONTRIBUTING.md) にあります。

詳しくは [`apps/android/README.md`](apps/android/README.md) を参照してください。
