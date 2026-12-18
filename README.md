# 💰 お小遣い帳（okodukai）

見た目・機能・DBスキーマ・暗号化形式（AES-256-GCM + AAD）を維持したまま、**Cloudflare Pages（FE）** と **シンフリー鯖 PHP API（BE / Cloudflare Origin Rules 経由）** に完全分離し、将来的なクライアント追加に対応できるモノレポ構成です。

## 本番構成

| 要素 | URL | 配置先 |
| --- | --- | --- |
| Web フロントエンド（FE） | `https://okodukai.dttjp.com/` | Cloudflare Pages（`apps/web`） |
| バックエンド API（BE） | `https://api.dttjp.com/okodukai/v1/api.php` | シンフリー鯖（`backend/`） |

- Cloudflare Origin Rules で `api.dttjp.com/okodukai/*` を `sf-sv238.dttjp.com` の `okodukai/` へ転送
- シンフリー鯖側では `api.dttjp.com` がサブドメイン指定されているため、`okodukai/v1/` に配置するだけで到達

## ディレクトリ構成

```
okodukai/
├── apps/
│   ├── web/                    # Cloudflare Pages 用静的 Web/PWA クライアント（見た目・UI無変更）
│   │   ├── _headers            # Cloudflare Pages セキュリティヘッダ・キャッシュ設定
│   │   ├── config.js           # API_BASE_URL: https://api.dttjp.com/okodukai/v1/api.php
│   │   ├── index.html          # SPA シェル
│   │   ├── css/                # 既存デザインをそのまま維持
│   │   ├── js/                 # APIクライアント・ルーター・全9画面
│   │   ├── assets/icons/       # PWA アイコン
│   │   ├── manifest.json       # PWA マニフェスト
│   │   ├── sw.js               # 静的アセット専用 Service Worker
│   │   └── 400.html〜510.html  # 静的エラーページ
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
