# apps/ — クライアントアプリ配置ディレクトリ

将来的に Web 以外のクライアントを追加しやすいよう、`apps/` 配下にクライアントごとにディレクトリを切る構成にしています。

## 現在のクライアント

- `web/` — 新 Web クライアント（React + Vite。Cloudflare Pages で `https://okodukai.dttjp.com/` に配信）
- `android/` — Android ネイティブアプリ（Kotlin / Jetpack Compose、長期デバイスセッション API 利用）

## 将来のクライアント追加例
- `ios/` — iOS ネイティブアプリ
- `desktop/` — Windows / macOS / Linux デスクトップアプリ

各クライアントは共通のバックエンド API（`https://api.dttjp.com/okodukai/v1/api.php`）に接続します。
ネイティブクライアント向けの自動ログイン・トークン管理仕様は `../docs/NATIVE_CLIENT_API.md` を参照してください。
