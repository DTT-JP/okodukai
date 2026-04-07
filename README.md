# 💰 お小遣い帳アプリ

AES-256-GCM暗号化対応のセキュアなPHP家計管理アプリ。

## 必要環境

- PHP 8.0+（openssl, pdo_mysql 拡張必須）
- MariaDB 10.5+ / MySQL 5.7+
- Apache（mod_rewrite, mod_headers）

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

### 3. 設定ファイル編集

`config/config.php` を編集：

```php
define('SYSTEM_ENCRYPTION_KEY', 'ここを32文字以上のランダム文字列に変更');
define('DB_USER', 'kakeibo_user');
define('DB_PASS', '安全なパスワード');
```

### 4. DBユーザー作成

schema.sql 末尾のコメントアウトを外して実行：

```sql
CREATE USER 'kakeibo_user'@'localhost' IDENTIFIED BY 'パスワード';
GRANT SELECT, INSERT, UPDATE, DELETE ON kakeibo.* TO 'kakeibo_user'@'localhost';
```

### 5. Basic認証の設定

```bash
htpasswd -c /etc/apache2/.htpasswd ユーザー名
```

`.htaccess` の `AuthUserFile` パスを実際のパスに変更。

### 6. config.php パスの確認

`includes/bootstrap.php` の `$configPath` を実際のパスに変更。

---

## セキュリティ設計

| 層 | 手段 |
|---|---|
| ネットワーク層 | .htaccess Basic認証 |
| アプリ認証層 | PHP独自ログイン（Argon2id） |
| データ暗号化 | AES-256-GCM |
| 暗号鍵管理 | システムキー × ユーザーキー（複合） |
| CSRF対策 | トークン検証 |
| XSS対策 | htmlspecialchars 全出力 |
| SQLi対策 | PDO prepared statements |

### 暗号化の仕組み

```
システムキー (config.php)
         ↓ SHA-256
      +-------+      PBKDF2(100000回)
      | 複合  | ← ユーザーパスワード + ユーザーソルト(DB)
      | キー  |
      +-------+
         ↓
   AES-256-GCM で各フィールド暗号化
   [IV:TAG:CIPHERTEXT] として BASE64保存
```

DBが流出しても、ログインセッション（ユーザーパスワード）なしでは復号不可。

---

## ファイル構成

```
kakeibo/
├── index.php              # ルーター・コントローラー
├── .htaccess              # セキュリティ設定
├── schema.sql             # DBスキーマ
├── config/
│   └── config.php         # 設定（Web公開外に配置）
├── includes/
│   ├── bootstrap.php      # 初期化
│   ├── database.php       # DB接続（シングルトン）
│   ├── encryption.php     # AES-256-GCM暗号化
│   ├── auth.php           # 認証クラス
│   ├── models.php         # Wallet/Category/Transactionモデル
│   └── helpers.php        # ユーティリティ関数
└── pages/
    ├── layout.php          # HTMLレイアウト
    ├── login.php           # ログインページ
    ├── register.php        # 新規登録ページ
    ├── dashboard.php       # ダッシュボード
    ├── transactions.php    # 収支明細
    ├── wallets.php         # ウォレット管理
    └── categories.php      # カテゴリ管理
```

## 機能一覧

- ✅ ユーザー登録・ログイン（Argon2id）
- ✅ セッション管理（タイムアウト付き）
- ✅ CSRF対策
- ✅ ウォレット管理（現金/プリペイド/ギフト）
- ✅ カテゴリ管理（収入用/支出用フラグ）
- ✅ 取引記録・編集・削除
- ✅ 月別明細表示
- ✅ 月別サマリー（収入/支出/収支）
- ✅ カテゴリ別支出分析
- ✅ 年間月別推移グラフ
- ✅ ウォレット別残高計算（PHP側集計）
- ✅ 全データAES-256-GCM暗号化

---

## バージョニング運用ルール

本アプリは `config/config.php` の `APP_VERSION` を現在バージョンとして扱います。

- 現在バージョン: **1.1.0**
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
