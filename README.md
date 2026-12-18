# 💰 お小遣い帳アプリ

AES-256-GCM 暗号化対応のセキュアな PHP 家計管理アプリ。

## 必要環境

- PHP 8.1+（`never` 戻り値型を使用。開発確認は 8.4 系）
  - 拡張: `openssl`, `pdo_mysql`, `mbstring`（`zip` はバックアップZIP作成時に必要）
- MariaDB 10.5+ / MySQL 8.0+
- Apache（`.git` 等の拒否には mod_rewrite または mod_alias、HTTPS強制には mod_rewrite。`.htaccess` を有効にするため `AllowOverride FileInfo Options Limit AuthConfig`（または `All`）を設定）

## セットアップ手順

### 1. ファイル配置

```
/var/www/                    ← Web公開領域外
  config/
    config.php               ← 設定ファイル（重要）

/var/www/html/kakeibo/       ← Web公開領域
  index.php
  .htaccess
  includes/
  pages/
```

### 2. データベース作成

```bash
mysql -u root -p < schema.sql
```

### 3. 設定（環境変数推奨）

`config/config.php` の設定は環境変数で上書きできます。秘密値は環境変数で渡してください
（`config.php` は更新時に上書きされ得るため）。

| 環境変数 | 必須 | 内容 |
|---|---|---|
| `OKODUKAI_SYSTEM_KEY` | **必須** | 暗号化のシステム鍵。既定のプレースホルダでは起動しません（環境変数で明示指定した場合を除く） |
| `OKODUKAI_LEGACY_SYSTEM_KEY` | 旧データ移行時のみ | 旧バージョンのシステム鍵。鍵を変更していなければ省略可（現行鍵を使用） |
| `OKODUKAI_DB_PASS` | **必須** | DBパスワード（既定のプレースホルダでは起動しません。明示指定した場合を除く） |
| `OKODUKAI_WEBAUTHN_REQUIRE_UV` | 任意 | `1` でパスキー認証時に生体認証/PIN（UV）を必須にする |
| `OKODUKAI_LOG_FILE` | 任意 | アプリログの出力先 |
| `OKODUKAI_TRUST_PROXY` | 任意 | リバースプロキシ配下で `1`（X-Forwarded-* を信頼） |
| `OKODUKAI_CONFIG` | 任意 | 設定ファイルの明示パス |

`config.php` に直接 `SYSTEM_ENCRYPTION_KEY` 等を定義する旧方式も引き続き動作します
（新しい設定項目が無い場合は安全な既定値で補完されます）。

パスキーを使う場合、`WEBAUTHN_ORIGIN` と `WEBAUTHN_RP_ID` は両方設定することを推奨します
（片方だけの設定や IP アドレスでのアクセスでは、ブラウザによって登録・認証に失敗することがあります。
その場合も TOTP / バックアップコードは利用できます）。

### 4. DBユーザー作成

schema.sql 末尾のコメントアウトを外して実行：

```sql
CREATE USER 'kakeibo_user'@'localhost' IDENTIFIED BY 'パスワード';
GRANT SELECT, INSERT, UPDATE, DELETE ON kakeibo.* TO 'kakeibo_user'@'localhost';
```

アプリは実行時に DDL（CREATE TABLE 等）を行いません。必要なテーブルはすべて
`schema.sql` または `migrations/` に含まれます。

### 5. Apache で公開

`.htaccess` により `.md` / `.sql` / 設定系 / `includes` / `config` / `migrations` / `sessions` は公開されません。
HTTPS 強制が必要な場合はルート `.htaccess` のコメントを環境に合わせて有効化してください。
Basic 認証はアプリ内認証と重複するため必須ではありません（必要な場合のみ追加）。

`401.html` / `510.html` は Apache 等の `ErrorDocument` 用です（例: `ErrorDocument 401 /kakeibo/401.html`）。

`sessions/` を PHP の `session.save_path` に使う場合は、ディレクトリのパーミッションを `0700` にしてください
（`.htaccess` により Web からは拒否されます）。

### 6. 旧バージョンからの更新

1. **必ずバックアップ**（DB ダンプ + 現行ファイル）。
2. `migrations/001_upgrade_from_v1.sql` を DB 管理者権限で実行
   （既存データは削除されません。MariaDB / MySQL 両対応）。
   既に v3 で運用中の場合も、更新後に再実行してください（不足している列・表を追加するだけで、何度実行しても安全です）。
   `user_passkeys.credential_id` を大文字小文字区別（ascii_bin）へ変更する際、大文字小文字だけが異なる重複行があると失敗します。
   その場合は事前に重複を解消してください。`users.username` に重複がある場合も UNIQUE 追加で失敗します。
3. `OKODUKAI_SYSTEM_KEY` に旧バージョンと同じ鍵を設定。鍵を変更した場合は
   `OKODUKAI_LEGACY_SYSTEM_KEY` に旧鍵を設定。
4. ログインするとデータ移行ゲートが起動し、旧形式（v1/v2）の暗号文を新形式（v3）へ
   変換します。変換はステージング→照合→単一トランザクションで確定し、失敗時は
   元データを一切変更しません。

旧 `migrate_aad.php` は移行ゲートに統合されたため削除しました。

---

## セキュリティ設計

| 層 | 手段 |
|---|---|
| アプリ認証層 | PHP独自ログイン（Argon2id） |
| 2段階認証 | TOTP / パスキー（WebAuthn）/ バックアップコードの**どれか1つ** |
| データ暗号化 | AES-256-GCM（AADでセル・平文カラムを束縛） |
| 暗号鍵管理 | PBKDF2-SHA256(600k) + HKDF（システム鍵 × ユーザー鍵） |
| CSRF対策 | トークン検証（全POST） |
| XSS対策 | `h()` / `jse()` による全出力エスケープ |
| SQLi対策 | PDO prepared statements（エミュレーション無効） |
| セッション | HttpOnly / SameSite=Lax / HTTPS時Secure / 厳格モード / 二層タイムアウト |
| レート制限 | DBベース（障害時は fail-closed） |

### 暗号化の仕組み

```
password + user_salt ─PBKDF2-SHA256(600,000回)→ userKey
systemKey = SHA256(SYSTEM_ENCRYPTION_KEY)
dataKey   = HKDF-SHA256(userKey, salt=systemKey, info="okodukai/v3/data-key")
保存形式 = "v3:base64(iv):base64(tag):base64(ct)"
AAD      = "okodukai|v3|テーブル|行ID|フィールド|ユーザーID|束縛値"
```

束縛値には取引の `type` / `t_date` / `wallet_id` / `category_id` など同じ行の平文カラムを含むため、
暗号文の付け替えや平文カラムの改ざん（残高操作）も GCM 認証で検知されます。

DBが流出しても、ログインセッション（ユーザーパスワード）なしでは復号できません。

### 集計・認証の補足

- `is_active=0`（非表示）のウォレットは、総資産・年間/日別資産・月末資産などの**資産集計からは除外**します。
  一方、月次収支サマリ・年間収支・取引一覧は履歴を失わないため**全ウォレットを対象**にします。
- パスキーの署名カウンタは、同期パスキー（iCloud / Google 等）で後退することがあるため、後退時は認証を拒否せず
  警告として監査ログに記録し、保存値は後退させません。
- パスキーのユーザー確認（生体認証 / PIN）は既定では任意です。必須にする場合は `OKODUKAI_WEBAUTHN_REQUIRE_UV=1`（または config.php の `WEBAUTHN_REQUIRE_UV` を true）を設定してください。
- パスキー登録時は attestation を信頼せず（`attestation: none`）、認証時の署名・origin・rpIdHash・UP フラグを検証します。登録時の UP/UV は互換性のため必須にしていません。
- 復号に失敗したデータは改ざん検知として**意図的に処理を停止**します（フェイルクローズ）。設定画面のみ、復号できないウォレットがあっても警告付きで開けます。

### 既知の制約（設計判断）

以下は監査で Info（任意の改善提案）として挙がるが、意図的に受け入れているものです。

- **commit の曖昧性**: COMMIT 直後の接続断などで成否が確定できない場合は、別接続で DB の状態を確認します。確認できなくても、次リクエストで `auth_epoch` によりセッションが失効し、新しいパスワードで再ログインできます。
- **移行 commit の例外**: 成否が曖昧でも、再ログイン・再試行で自己回復します（CAS とトランザクションでデータは保護されます）。
- **旧スキーマでの同一秒フォールバック**: `auth_epoch` 列が無い DB では秒精度の `pwd_changed_at` で判定します。`migrations/001` を適用してください。
- **CSV 往復**: インポート時に各フィールドを trim するため先頭空白は保持されません。数式対策の先頭 `'` は往復で除去されます。
- **WebAuthn**: attestation は信頼せず、登録時の UP/UV は必須にしません。署名カウンタの後退は警告のみです（上記参照）。
- **MySQL 固有経路**: `GET_LOCK` / `FOR UPDATE` / `BINARY` などは MySQL/MariaDB 前提です。
- **設定ファイルの探索**: 旧レイアウト互換のため親ディレクトリ側の `config.php` も探索します。親ディレクトリの書込み権限に注意し、必要なら `OKODUKAI_CONFIG` で明示してください。
- **旧テーブル**: v1 の `reauth_sessions` は新コードから参照されません。不要なら手動で削除してください。
- **複数インストール**: 既定の Cookie 名はホスト単位で共有されます。同一ホストに複数置く場合は `SESSION_COOKIE_NAME` / `VAULT_COOKIE_NAME` / `TRUSTED_DEVICE_COOKIE_NAME` を分けてください。
- **バックアップの再認証**: PW.txt と ZIP の両方を取得できるよう、再認証は5分TTL内で複数回利用できます（一度きりにしていません）。
- **レート制限**: 共有IPの巻き添え停止を抑えるため、ロック上限は300秒です（指数バックオフは維持）。
- **バックアップZIP**: 家計簿データ（ウォレット・カテゴリ・取引）のエクスポートであり、2FA・パスキー・設定を含む完全復元ではありません。
- **ログ保持**: `audit_log` とアプリログは自動削除しません。運用でローテーションと保持期間を設定してください。
- **audit_log の時刻**: 既存 `TIMESTAMP` を `DATETIME` へ変換する際は接続タイムゾーンで解釈されるため、DBとPHPのタイムゾーンが異なる環境では表示がずれる場合があります（アプリは `audit_log` を画面表示しません）。
- **CSP**: 既存UIがインラインスクリプト／ハンドラを使うため `'unsafe-inline'` を許可しています（出力は `h()` / `jse()` でエスケープ）。
- **旧スキーマのOTP step**: `user_2fa.last_otp_step` 列が無い DB では、設定用コードの消費がセッション単位になります。`migrations/001` を適用してください。
- **Cookie の `__Host-` 接頭辞**: 既定の Cookie 名は互換性のため接頭辞なしです。HTTPS 専用環境では `SESSION_COOKIE_NAME` 等を `__Host-` 付きにできます（`path=/` かつ Secure が条件）。
- **未来日付の取引**: 総資産・ウォレット残高は登録済み取引の累計（未来日付を含む）、月別資産は対象月末までで計算します。
- **64bit PHP を推奨**: 32bit 環境では金額合計が int 上限を超えると失敗し得ます（TOTP も 2038 年まで）。
- **アプリログ**: 既定はアプリ位置の2つ上 `log/okodukai.log`（書けない場合は PHP の `error_log`）。`OKODUKAI_LOG_FILE` で変更できます。
- **`OKODUKAI_TRUST_PROXY`**: 直前のプロキシが `X-Forwarded-*` を正しく付与する場合のみ `1` にしてください。多段プロキシでは、最寄りのプロキシがクライアント IP を `X-Forwarded-For` の末尾に付与する構成であることを確認してください。
- **`session.auto_start`**: 無効化（`0`）を推奨します。有効な環境でも動作しますが、セッション名や strict mode の初回適用を php.ini 側に委ねる必要があります。

---

## ファイル構成

```
kakeibo/
├── index.php              # ルーター・コントローラー
├── .htaccess              # セキュリティ設定
├── schema.sql             # DBスキーマ（新規インストール用）
├── config/
│   └── config.php         # 設定（Web公開外に配置）
├── migrations/            # 既存DBの更新用SQL
├── includes/
│   ├── bootstrap.php      # 初期化
│   ├── database.php       # DB接続（シングルトン）
│   ├── encryption.php     # AES-256-GCM暗号化 / 旧形式の読取
│   ├── auth.php           # 認証クラス
│   ├── models.php         # Wallet/Category/Transaction などのモデル
│   ├── migration.php      # 旧形式→v3 の移行ゲート
│   ├── security.php       # レート制限・再認証・OTPリプレイ対策
│   ├── webauthn.php       # パスキー（WebAuthn）検証
│   ├── vault.php          # セッション内秘密値の保護
│   ├── audit.php          # 監査ログ
│   ├── totp.php           # TOTP
│   └── helpers.php        # ユーティリティ関数
└── pages/
    ├── layout.php          # HTMLレイアウト
    ├── login.php           # ログインページ
    ├── register.php        # 新規登録ページ
    ├── login_migrate.php   # データ移行ゲート
    ├── dashboard.php       # ダッシュボード
    ├── transactions.php    # 収支明細
    ├── wallets.php         # ウォレット管理
    ├── wallet_detail.php   # ウォレット残高推移
    ├── categories.php      # カテゴリ管理
    └── settings.php        # 設定
```

## 機能一覧

- ✅ ユーザー登録・ログイン（Argon2id）
- ✅ 2段階認証（TOTP / パスキー / バックアップコードのどれか1つ）
- ✅ 信頼済みデバイス（2FAスキップ・任意）
- ✅ セッション管理（アイドル1時間 + 絶対6時間）
- ✅ CSRF対策・レート制限・監査ログ
- ✅ ウォレット管理（現金/プリペイド/ギフト）
- ✅ カテゴリ管理（収入用/支出用フラグ）
- ✅ 取引記録・編集・削除
- ✅ 月別明細表示
- ✅ 月別サマリー（収入/支出/収支）
- ✅ カテゴリ別支出分析
- ✅ 年間月別推移グラフ
- ✅ ウォレット別残高計算
- ✅ 全データAES-256-GCM暗号化
- ✅ パスワード付きZIPバックアップ / CSVインポート・エクスポート

---

## 困ったとき（管理者向け）

- **2段階認証のデータが壊れてログインできない**: バックアップコードかパスキーがあれば本人が回復できます。
  どちらも無い場合は、本人確認の上で DB の該当行を無効化または削除してください（パスキーも登録されていなければ、以後はパスワードのみでログインし、再設定できます）。
  ```sql
  -- 2FAを一時的に無効化（壊れた秘密でもログイン可能になる）
  UPDATE user_2fa SET enabled = 0 WHERE user_id = <ユーザーID>;
  -- バックアップコードごと作り直す場合・旧形式データで壊れている場合
  DELETE FROM user_2fa WHERE user_id = <ユーザーID>;
  ```
- **パスキーを紛失した**: 本人確認の上、該当パスキーを削除してください（TOTP かバックアップコードでログインできる場合）。
  ```sql
  DELETE FROM user_passkeys WHERE user_id = <ユーザーID>;
  ```
- **パスワード変更後に他の端末がログアウトされる**: 仕様です（`auth_epoch` / `users.pwd_changed_at` により旧セッションを無効化）。
- **特定の画面で「データの復号に失敗しました」と出る**: 改ざん検知による意図的な停止（フェイルクローズ）です。
  データを黙って捨てずに処理を止めています。バックアップからの復元か管理者への連絡を行ってください。
  設定画面は、復号できないウォレットが1件あっても開けるようにしています。
- **システム暗号鍵を変更した**: 既存データは復号できません。鍵はデータ作成前から固定し、バックアップと一緒に厳重に保管してください。
  旧形式データの移行時だけ `OKODUKAI_LEGACY_SYSTEM_KEY` に旧鍵を設定します。
- **`.git` を公開領域に置いてしまった**: ルート `.htaccess` でも拒否しますが、Apache 設定側で
  `<DirectoryMatch "/\.git">Require all denied</DirectoryMatch>` を推奨します。可能なら `.git` は公開領域外へ移動してください。

---

## バージョニング運用ルール

本アプリは `config/config.php` の `APP_VERSION` を現在バージョンとして扱います。

- 現在バージョン: **2.0.1**
- 形式: `MAJOR.MINOR.PATCH`（セマンティックバージョニング）

更新時の目安:

- **小さな変化（PATCH）**
  例: バグ修正、文言修正、UI微調整、互換性に影響しない軽微改善
  `1.0.0 -> 1.0.1`
- **中程度の機能追加（MINOR）**
  例: 後方互換を保った新機能追加、設定項目追加、画面追加
  `1.0.0 -> 1.1.0`
- **大きな変化（MAJOR）**
  例: 後方互換を壊す変更、DB/認証フローの大幅変更
  `1.0.0 -> 2.0.0`

また、設定画面の最下部に現在のバージョンを表示します。
