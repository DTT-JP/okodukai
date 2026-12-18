# ネイティブクライアント連携 API（長期デバイスセッション）

Android / iOS / Windows 等の別クライアントから、**パスワードを端末に保存せずに自動ログイン（セッション＋復号鍵再開）**するための API 仕様です。

## 1. 事前準備（既存DBのみ）

新規インストール時は `backend/schema.sql` に含まれています。既存DBには以下を適用してください（既存データは削除・変更されません）。

```sql
-- backend/migrations/002_add_device_sessions.sql を実行
```

既定の有効期限は `180日` です。変更する場合は `backend/config/config.php` で定義します（`1〜365`）。

```php
define('DEVICE_SESSION_TTL_DAYS', 180);
```

## 2. 全体フロー

1. **初回のみ通常ログイン**
   - CookieJar（セッション Cookie: `KAKEIBO_SID`, `KAKEIBO_VK` 等）を保持した HTTP クライアントを使用します。
   - `GET api.php?action=session` で `csrf_token` を取得し、以降の POST は `X-CSRF-Token` ヘッダで送信します。
   - `POST api.php?action=login`（必要なら `login_2fa_totp` / `login_2fa_passkey`）で完全ログイン状態にします。
2. **長期デバイスセッション発行（初回のみ）**
   - `POST api.php?action=issue_device_session` を呼びます（`current_password` の再確認が必須）。
   - 返ってきた `device_token` と `enc_key` を OS の安全領域に保存します。
     - Android: Keystore（Hardware-backed / EncryptedSharedPreferences）
     - iOS: Keychain（`kSecAttrAccessibleWhenUnlockedThisDeviceOnly`）
     - Windows: Credential Manager / DPAPI
3. **2回目以降の起動（自動ログイン）**
   - `GET api.php?action=session` で `csrf_token` を取得します。
   - `POST api.php?action=resume_device_session` に保存済みの `device_token` と `enc_key` を送ります。
   - **重要**: 成功するたびに `device_token` がローテーションされます。レスポンスの新しい `device_token` で安全領域を必ず上書き保存してください。
   - 失敗（`401`）した場合は自動リトライせず、**1回で止めて**手動ログイン画面へフォールバックしてください（連続失敗するとレート制限で一時ロックされます）。

## 3. エンドポイント仕様

ベース URL: `https://api.dttjp.com/okodukai/v1/api.php?action=<action>`（`/` 省略可: `https://api.dttjp.com/okodukai/v1/?action=<action>`）（POST は `application/x-www-form-urlencoded` または `multipart/form-data`）

### `POST ?action=issue_device_session`（要ログイン＋CSRF）

| パラメータ | 必須 | 内容 |
| --- | --- | --- |
| `current_password` | 必須 | 現在のパスワード（レート制限あり） |
| `device_name` | 任意 | 表示名（最大100文字、既定: `Native Client`） |
| `ttl_days` | 任意 | 有効日数（`1〜365`、既定: `180`） |

レスポンス（200）:
```json
{
  "ok": true,
  "device_session_id": 12,
  "device_name": "Pixel 9",
  "device_token": "<selector32hex>.<secret43base64url>",
  "enc_key": "<base64 32-byte v3 data key>",
  "auth_epoch": "<32-char epoch>",
  "expires_at": "2027-06-16 15:15:00",
  "ttl_days": 180
}
```

### `POST ?action=resume_device_session`（非認証＋CSRF）

| パラメータ | 必須 | 内容 |
| --- | --- | --- |
| `device_token` | 必須 | 保存済みの `selector.secret` |
| `enc_key` | 必須 | 保存済みの `enc_key`（Base64 32バイト） |

レスポンス（200）:
```json
{
  "ok": true,
  "auth_state": "authenticated",
  "next_route": "dashboard",
  "device_session_id": 12,
  "device_token": "<selector32hex>.<NEW_secret43base64url>",
  "expires_at": "2027-06-16 15:15:00",
  "session": { "...buildSessionPayload()..." }
}
```

主なエラー:
- `401`: トークン無効・期限切れ・`auth_epoch` 不一致（パスワード変更済み）・`enc_key` 不一致
- `409`: 同時更新競合（最新トークンを使ってやり直す）
- `429`: レート制限中（IP または selector 単位）

### `GET ?action=device_sessions`（要ログイン）

有効なデバイスセッション一覧を返します（`token_hash` / `selector` は返しません）。

```json
{
  "ok": true,
  "device_sessions": [
    {
      "id": 12,
      "device_name": "Pixel 9",
      "expires_at": "2027-06-16 15:15:00",
      "last_used_at": "2026-12-18 15:20:00",
      "created_at": "2026-12-18 15:15:00"
    }
  ]
}
```

### `POST ?action=revoke_device_session`（要ログイン＋CSRF）

| パラメータ | 必須 | 内容 |
| --- | --- | --- |
| `device_session_id` | 単体削除時 | 解除するID |
| `revoke_all` | 全削除時 | `1` を指定（`current_password` 必須） |
| `current_password` | 全削除時 | 現在のパスワード |

## 4. セキュリティ上の性質

- **DBに復号鍵・平文トークンは保存されない**: `token_hash`（SHA-256）のみ保存。`enc_key` は発行時の1回だけクライアントへ返却。
- **DB＋トークン単体漏えいでも再開不可**: `enc_key` に対する `Encryption::formatMac($encKey, $uid)` と DB の `fmt_mac` の一致が必須。
- **トークンローテーション**: `resume_device_session` 成功のたびに `secret` を更新し、古いトークンの再利用を防止。
- **パスワード変更で全自動失効**: `auth_epoch` 不一致検知＋`user_device_sessions` 削除により、既存端末のセッションはすべて無効化。
- **Web版との互換性**: 既存の Cookie 認証・Vault・AES-256-GCM 暗号化・frontend（SPA）には一切影響しません。
