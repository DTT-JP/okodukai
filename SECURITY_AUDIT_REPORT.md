# お小遣い帳アプリ セキュリティ監査レポート

> **注記**: 本レポートは監査時点（2026-10-21、旧バージョン）の記録です。指摘の多くはその後の更新（v3暗号化・移行ゲート・レート制限・AAD束縛など）で修正済みです。現行の構成・バージョンは README を参照してください。

- **監査対象**: `C:\Users\DTT\Documents\okodukai`（PHP家計簿アプリ 全23 PHPファイル + schema.sql + sw.js + .htaccess 等）
- **監査日**: 2026-10-21
- **方法**: 静的解析のみ（読み取り専用・コード改変なし）。5つのサブエージェント（コア/認証/暗号化/画面/横断スイープ）を並列実行し、重大指摘は本体側で再検証済み
- **動的検査**: 未実施（実サーバ起動・ペネトレーションテストは含まない）

---

## 1. 総評

| 観点 | 判定 |
|---|---|
| SQLインジェクション | **脆弱性なし**（全クエリ prepared statement、`EMULATE_PREPARES=false`、動的識別子は定数のみ） |
| XSS | **攻撃可能な出力点 0件**（全279出力行が `h()` / `jse()` / `escHtml()` / intキャスト経由） |
| CSRF | **未検証のPOSTハンドラ 0件**（全30アクションでトークン検証、logoutもPOST限定） |
| 認可・IDOR | **越境不可**（全モデル `user_id` スコープ、wallet/category 所有権検証あり） |
| コマンドインジェクション | なし（`escapeshellarg` 済み。ただしパスワードがプロセス引数に露出 → 中） |
| LFI/パストラバーサル | なし（`[a-z_]` 正規化で完全遮断） |
| アップロード | 脆弱性なし（5MB上限・csv限定・ランダム名・0600・公開領域外） |

一方で、**鍵管理（既定値フォールバック）**、**AAD迂回可能な旧形式フォールバック**、**パスワード検証系のレート制限欠如**、**列挙対策の実装バグ**、**侵害復旧フローの穴（信頼デバイス失効漏れ）**、**デプロイ時にログイン不能になる構成矛盾** など、実害に直結する問題が多数見つかった。

---

## 2. 重大（Critical）

### C-1. システム暗号化鍵が既定プレースホルダのまま起動する（fail-open）
- **場所**: `config/config.php:8-16`（DB_PASS も同様: `config/config.php:23-31`）
- **内容**: `OKODUKAI_SYSTEM_KEY` 環境変数未設定・空のとき、公開リポジトリ上の文字列 `YOUR_SUPER_SECRET_SYSTEM_KEY_CHANGE_THIS_32CH` がそのまま `SYSTEM_ENCRYPTION_KEY` に採用される。警告は `error_log` 1行のみで**アプリは正常動作し続ける**（起動拒否なし）。README は「config.php を編集せよ」と指示するが、実装は getenv 優先のため運用者が「変更したつもり」で放置しやすい。
- **攻撃シナリオ**: DBダンプ＋ソース入手者は `finalKey = SHA256(PBKDF2(pass,salt) || SHA256(既知定数))` を計算でき、防御がパスワードのみに還元。PBKDF2が10万回（M-1）と軽いため GPU でオフライン総当たり → **全ユーザーのウォレット名・金額・メモ・ギフト券番号・TOTPシークレット・バックアップコードが平文化**。README の「DBが流出してもログインセッションなしでは復号不可」という脅威モデルが崩壊する。
- **修正方向**: 既定値使用時は**例外で起動停止**（fail-closed）。環境変数を必須化し config.php からプレースホルダを除去。DB_PASS も同様。

### C-2. config パス解決が同梱レイアウトと不一致 → この配置では起動不能／意図しない config 読込
- **場所**: `includes/bootstrap.php:8-13`
- **内容**: 探索パスは「上3階層の config」「上2階層の config」のみ。本リポジトリ配置（`okodukai\config\config.php`）では**どちらにも一致せず `require_once` が致命エラー**（実測：`C:\Users\DTT\config` と `C:\Users\DTT\Documents\config` は両方存在しない）。
- **影響**: (a) このまま配置するとアプリ全体が起動不能。(b) さらに危険なのは、「上位ディレクトリに偶然存在する config.php」が読み込まれる設計であり、上位ディレクトリが他者から書き込み可能な環境では**読み込まれる PHP コードを差し替えられる**（間接的コードインクルード）。(c) `display_errors=0` の設定（16行）が require の**後**のため、失敗時は php.ini 次第でフルパス等が露出。
- **修正方向**: フォールバックに `__DIR__.'/../config/config.php'` を追加、全候補欠落時は `display_errors` を先に切った上で汎用500（fail-closed）。

---

## 3. 高（High）

### H-1. `v2:` プレフィックス除去で AAD（改ざん検知）を恒久的に迂回できる
- **場所**: `includes/encryption.php:135-140`（`decryptWithAad` の旧形式フォールバック）、`includes/encryption.php:90-92`
- **内容**: DB上で `v2:` プレフィックスを剥がすと 3分割（旧形式）と判定され、**AAD無視で復号成功**する。AAD は `sec1|table|rowId|field|userId`（127-129行）で「どのセルの値か」を固定する設計だが、フォーマット識別子が AAD に含まれず、フォールバックが常に有効なため、**1バイトの書き換えで「セル付け替え改ざん検知」が無効化**される。
- **攻撃シナリオ**: DB書込み権限を持つ攻撃者が、取引Aの `amount_enc`（高額）を取引Bへ移動、`user_2fa.secret_enc` の付け替え等。GCMタグは正しく検証されるため**アプリは気づかない**。異ユーザーへの移動は鍵違いで失敗する（そこは守られている）。
- **修正方向**: `aad_migrated=1` ユーザーの復号経路で 3分割値を即 reject。将来はフォーマット識別子を AAD に含める。

### H-2. 平文カラム（`type`/`t_date`/`wallet_id`/`is_active`）が改ざん検知対象外 → 残高を暗号鍵なしで操作可能
- **場所**: `schema.sql:26-29,54-55`、`includes/models.php:59`（`$t['type']==='income' ? +$a : -$a`）、`includes/encryption.php:127-129`
- **内容**: AAD が束縛するのは暗号化列のみ。`UPDATE transactions SET type='income' WHERE id=?` の1文で、暗号文無傷のまま取引の寄与が `-$a` → `+$a` に反転し**残高が 2×金額ずれる**。`t_date` 改変で月次報告を、`wallet_id` 付け替えで口座別残高を操作可能。
- **修正方向**: 金額暗号文の AAD に `type`/`t_date`/`wallet_id`/`category_id` を含める、または行単位MACを追加。

### H-3. 現在パスワード検証エンドポイントにレート制限が一切ない（パスワード総当たりオラクル）
- **場所**: `migrate_aad.php:79-87`（step=start）、`index.php:681`（setup_totp）、`index.php:739`（passkey_register_complete）、`index.php:773,783`（信頼デバイス登録/有効化）、`index.php:951`（change_password 内）。`Security::rate()` の使用は `index.php:391,420,469,497,818,845` の6箇所のみ。
- **内容**: ログイン/2FA/再認証は制限されるが、**認証済みセッションを入口にパスワードを検証できる経路は全て無制限**。パスワードはデータ暗号化鍵の材料なため、通常アプリよりオラクルの価値が高い。
- **攻撃シナリオ**: セッション窃取（放置端末・XSS・Cookie窃取）後、約10回/秒で総当たり → パスワード特定 → パスワード変更・パスキー登録による**恒久的な乗っ取り**、DBダンプのオフライン復号。
- **修正方向**: 全 `Auth::verifyPassword()` 呼び出しに `Security::rate('pw')` を適用。`verifyPassword` 自体にレート制限を内包させるのが確実。

### H-4. ログイン失敗のタイミングオラクル（ダミーKDFが実装バグで2倍差を生む）
- **場所**: `includes/auth.php:50-53`
- **内容**: 「ユーザー不在時のみダミーでタイミング平準化」の意図に対し、分岐が `!$user || !password_verify(...)` のため、**既存ユーザー＋誤パスワードでは実検証＋ダミーの2回 KDF** が走る（不在時は1回）。Argon2id(m=64MB) は約100ms級なのでネットワーク越しでも判別可能 → **ユーザー名列挙オラクル**。
- **修正方向**: KDF実行を「リクエストあたり常に1回」に固定（ユーザー不在時のみダミー、実検証時はダミー不呼び出し）。

### H-5. 登録エンドポイントがユーザー名の存在を明示（メッセージ＋処理時間の双方）
- **場所**: `includes/auth.php:26-31`（呼び出し `index.php:501-508`）
- **内容**: 重複時のみ「**別のユーザー名をお試しください**」という固有メッセージが返り、かつ早期returnで Argon2 が実行されないため時間差もある。コメントは「列挙対策」とあるが実装が未達 → 全アカウント列挙可能。
- **修正方向**: 全失敗で同一メッセージ・同一処理時間（重複時もダミー Argon2 実行）。

### H-6. パスワード変更・2FA無効化で「信頼済みデバイス」が失効しない（侵害復旧の穴）
- **場所**: `includes/auth.php:225-267`（251行：`user_trusted_devices` は**再暗号化のみ**で失効させない）、`includes/models.php:677-679`（disableTOTP）
- **内容**: パスワード変更は他セッションを `pwd_changed_at` で無効化するが、**90日間2FA完全スキップ権限**を持つ trusted-device Cookie は生き残る。
- **攻撃シナリオ**: Cookie窃取＋パスワード窃取 → 正規ユーザーがパスワード変更で対処 → 攻撃者は**新パスワード＋旧Cookieで2FAをスキップして再入侵**。封じ込めが完了しない。
- **修正方向**: `changePasswordWithReencrypt` と `disableTOTP` で `user_trusted_devices` 全削除（または token epoch 導入）。

### H-7. 移行ゲートの実行時 DDL が最小権限 GRANT と矛盾 → この構成ではログインが完了不能
- **場所**: `index.php:229-240`（`lockTable` の CREATE が try 外）、`index.php:309-325`（`ensureBackupTable` の CREATE が try 外）、`includes/models.php:856-878`（`TrustedDeviceModel` が**毎回** `CREATE TABLE IF NOT EXISTS` を実行、`pages/settings.php:10` で常時生成） vs `schema.sql:69-71` / `README.md:49`（GRANT は `SELECT,INSERT,UPDATE,DELETE` のみ）
- **内容**: `login_mig_lock` / `login_mig_backup` は schema.sql に存在せず実行時生成。DMLのみGRANTでは未捕捉 PDOException → 500。ログインフローは必ず移行ゲートを通るため**ログイン不能**。信頼デバイスも2FAログイン経路で CREATE を要求する。
- **修正方向**: 全テーブルを schema.sql に同梱（`utf8mb4` 指定）し実行時 DDL を廃止。GRANT と実装の権限要件を一致させる。

### H-8. `migrate_aad.php` の OFFSET ページングが原理的に破綻（行スキップ＋無限ポーリング）
- **場所**: `migrate_aad.php:109-159`（148-153行：成功・失敗とも `$off++`）、JS `migrate_aad.php:292-305`（`r.failed` を見ず delay なし再帰）
- **内容**: WHERE が「未変換のみ」なのにオフセットを加算するため、変換が進むほど取得位置がズレ、**残り件数 < OFFSET になった時点で永遠に0行**（complete が true にならない）。JS はバックオフなしで連打し続ける自己DoS。エラー行も永久スキップ。
- **修正方向**: `id > :lastId ORDER BY id LIMIT n` のカーソル方式へ変更。JS に backoff と最大試行回数を追加。

---

## 4. 中（Medium）

| ID | 場所 | 内容 |
|---|---|---|
| M-1 | `includes/encryption.php:11` | PBKDF2 10万回は OWASP 推奨（60万回）を大きく下回る。C-1 と組合わさるとオフライン総当たりのコストが激減 |
| M-2 | `includes/encryption.php:40-43`、`includes/auth.php:70,131`、`index.php:687,1019-1020` | データ復号鍵 `enc_key`・TOTP秘密鍵・バックアップZIPパスワードを**セッションに平文保存**。セッションストア読取（LFI・共有ホスティング・バックアップ）で DB ダンプと組合せ即時復号可 |
| M-3 | `index.php:1100` | `zip -P` は歴史的に脆弱な **ZipCrypto**（既知平文攻撃に弱い）。CSVヘッダが既知平文。かつパスワードが**プロセス引数に露出**（`ps`/`/proc` で見える可能性）。96bit パスワード（`index.php:1019`）も短め |
| M-4 | `includes/bootstrap.php:29` | CSP が `script-src 'unsafe-inline'`＋CDN許可。XSS 1件の影響をほぼ吸収できない。**HSTS 不在**。`session.cookie_secure` 判定が `X-Forwarded-Proto`（クライアント制御可能）依存（`bootstrap.php:34`） |
| M-5 | `includes/security.php:228-293` | レート制限の DB フォールバックが `$_SESSION` 退避 → **Cookie 削除でカウンタリセット可能**（fail-open）。DB障害時は全員がこの状態 |
| M-6 | `includes/auth.php:180-182` | `pwdEpochAllows` が DB 例外/カラム未整備時に `return true`（fail-open）。パスワード変更後の旧セッション無効化が静かに無効化され得る |
| M-7 | `index.php:687`、`pages/settings.php:19-20,218-246,268` | TOTP セットアップ用シークレットが**無期限にセッション残留**。キャンセルでも消えず、設定画面を開くたび QR 再表示。`verify_totp` は再認証不要・レート制限なし → セッション窃取時に 2FA を乗っ取り可能 |
| M-8 | `includes/models.php:606-619` | 「全データ削除」が 2FA・パスキー・信頼デバイス・設定まで削除。UI 説明と乖離し、攻撃者に証跡隠滅＋2FA剥がしを同時に許す |
| M-9 | `index.php:613-631,1045` | ウォレット削除の pending に TTL がなく、最終段で `reauthValid` を再検証しない。再認証済みセッション窃取後いつでも削除実行可能 |
| M-10 | `index.php:771-790` | 信頼デバイスの登録・有効化（**2FA回避権限の付与**）が現在パスワードのみで再認証不要。M-5/H-3 と組合わさり永続化経路になる |
| M-11 | 全体 | セキュリティイベント（ログイン成否、2FA変更、パスキー登録/削除、信頼デバイス操作、バックアップ持ち出し、全削除）の**監査ログ不在**。インシデント対応不能 |
| M-12 | `index.php:981-1009,1142-1165`、`includes/models.php:575-604` | CSV インポートに件数・時間上限なし（5MB・全行メモリ展開・未知ウォレット自動生成）。認証済みユーザーによるリソース枯渇 |
| M-13 | `schema.sql:74,110-113,142,153` | `ALTER TABLE ... ADD COLUMN IF NOT EXISTS` は **MariaDB 専用**。README の「MySQL 5.7+」と不整合 |
| M-14 | `includes/webauthn.php:290-305,173-182,184-187,71-139` | WebAuthn の origin 検証が「ホスト一致なら http も許可」（コメントは開発時のみの意図だが環境判定なし）。rpId を `HTTP_HOST` から導出。UV（生体/PIN）未検証。登録時の attestation・署名・rpIdHash 検証なし |
| M-15 | `includes/models.php:385-391` | `getYearlyAssets` の `$txByMonth[$m] ?: $lastVal` で**残高ちょうど0円の月に前月値を表示**する真偽判定バグ。ダッシュボード総資産とグラフが矛盾 |
| M-16 | `includes/models.php:42-66` vs `361-365`、`pages/dashboard.php:392` | 総資産は非アクティブウォレット除外、年間推移は全取引算入で**集計範囲が食い違い同一画面内で矛盾**。`dashboard.php:396` のみ復号失敗を `?? 0` で握りつぶし |
| M-17 | `includes/helpers.php:33-44` | `redirect()` が `\` を検査しない（`/\evil.com` → `//evil.com` 正規化でオープンリダイレクト成立）。**現行の70呼び出しは全て安全**だが将来の呼び出しで発火する潜在穴 |
| M-18 | `index.php:375,383,530,555-568` ほか | 配列入力（`?page[]=x`、`csrf_token[]`、`description[]`）や不正UTF-8で TypeError/ErrorException → 500。`is_array` ガードが全ファイルに皆無 |
| M-19 | `includes/auth.php:67-72,101`、`index.php:687` | `pending_2fa` / `pending_enc_key` / `mig_state` / `totp_setup_secret` に**明示 TTL なし**（PHP GC 頼み）。平文相当の秘密が長時間セッションストアに滞留 |
| M-20 | `includes/models.php:645-651`、`includes/auth.php:333-355` | `saveTOTP` と `createDefaults` のみ**トランザクション無し**（INSERT '' → UPDATE の2段階）。途中失敗で `''` セルが残り、該当ユーザーは**ログインも dashboard もパスワード変更も恒久500**。他の書込みは全てトランザクション包覆済み |
| M-21 | `index.php:169,153`、`migrate_aad.php:154` | 復号失敗エラーに `テーブル.カラム#行ID`・例外メッセージを含めてクライアントへ返す（内部構造露出） |
| M-22 | リポジトリ全体 | `migrate_aad.php`（移行ツール）が Web ルートに残置。認証+CSRF+パスワード+10分TTLで保護済みだが、移行完了後は削除が運用上必須 |
| M-23 | `schema.sql`（ルート） | ルート `.htaccess` 不在のため `schema.sql` / `README.md` / `migrate_aad.php` が Web 公開領域に到達可能。テーブル構成・暗号方式・認証設計の情報収集コストを下げる。README が前提とする Basic 認証・HTTPS 強制・HSTS の `.htaccess` も未実装 |

---

## 5. 低（Low）— 抜粋

| ID | 場所 | 内容 |
|---|---|---|
| L-1 | `index.php:383,530` | CSRF 拒否が HTTP 200 の `die()`。`renderHttpErrorPage(403)` に統一すべき |
| L-2 | `index.php:7-11,518` | `jsonOut` がエラー時も HTTP 200 |
| L-3 | `includes/bootstrap.php:21,100-108` | ログディレクトリ未作成だと**ログが黙って消失**（監査証跡ゼロ）。例外メッセージの改行でログ行偽装可能 |
| L-4 | `includes/helpers.php:17-19` | `formatDate()` が不正日付で 1970/1/1 を返す |
| L-5 | `400/401/510.html` | どこからも参照されない死にコード（Web ルートに公開） |
| L-6 | `sw.js:24-45` | method チェックなし（PUT で unhandled rejection）、CDN資産は SRI なし cache-first |
| L-7 | `includes/auth.php:24,227` | パスワード強度が8文字以上のみ（文字種・辞書チェックなし）。`password_needs_rehash` 未使用。入力に最大長なし（超長パスワードで KDF 消費 DoS） |
| L-8 | `includes/auth.php:162-166` | タイムアウト時 `session_destroy()` のみで `$_SESSION=[]` をしない（将来の事故温床） |
| L-9 | `index.php:477-479` | 2FA成功パスでパスワード試行カウンタがリセットされない（正規ユーザーが誤ロックされやすい） |
| L-10 | `includes/security.php:24-30` | OTPリプレイガードがセッション単位・コンテキスト別（別ブラウザ・別コンテキスト間で再利用可） |
| L-11 | `index.php:791-795` | `delete_trusted_device` のみ再認証・パスワード確認不要 |
| L-12 | `index.php:1064-1079` | `self_bind_reauth_params()` が常に true を返す名実不一致（`$paramsOk` は無意味） |
| L-13 | `index.php:1020,893-895` | バックアップパスワードがダウンロードまでセッション残留（TTLなし）。`backup_download`/`backup_pw_download` が同一 purpose を消費し片方しか実行不可 |
| L-14 | `index.php:1098` | `disable_functions` 判定が空白入り設定で誤判定 |
| L-15 | `includes/models.php:817-850` | クレデンシャル照合3関数が `user_id` スコープなし（呼び出し側で補完済み、IDOR不成立）。`findByCredentialId` はデッドコード。`LIMIT 1` に ORDER BY なし |
| L-16 | `includes/models.php:186-191,539-541` | カテゴリ削除の COUNT→DELETE は TOCTOU＋FK競合未捕捉。UPDATE/DELETE が0行でも「成功」と表示 |
| L-17 | `includes/security.php:55-68` | `consumeChallenge()` はデッドコード（実際は peek+clear を併用） |
| L-18 | `includes/webauthn.php:40` vs `schema.sql:90` | credId 長上限の不一致（4096 vs 512）。保存形式が経路依存（std/url base64） |
| L-19 | `index.php:652` ほか | `in_array` 非strict、DB例外握りつぶし（`index.php:653-657`、`models.php:751-757`） |
| L-20 | `includes/models.php:606-619` | 全削除が `login_attempts` / `login_mig_lock` / `login_mig_backup` / `reauth_sessions` を削除しない |
| L-21 | `pages/settings.php`（JS生成） | クライアント側パスワード生成が `%` 剰余バイアス（実質约122bitで実害小） |
| L-22 | `index.php:995-1000,1085-1114` | クラッシュ時の一時CSV/ZIP残留（権限0600は適切、掃除のみ不足） |
| L-23 | `includes/auth.php:147-154` | ログアウト Cookie 削除が SameSite 未指定の旧シグネチャ |
| L-24 | `pages/login.php:115`、`pages/register.php:1-3` | ログイン済みでも login/register が表示される（`login_migrate` にはガードあり） |
| L-25 | `includes/helpers.php:69-75`、`pages/layout.php:460,493,534-536` | `walletTypeLabel` default が引数をそのまま返す。JS文字列リテラル内で `h()` 使用（バックスラッシュ非対応、現状実害なし） |
| L-26 | `index.php:888-913` | `save_theme` JSON に charset なし |

---

## 6. 適切に実装されている点（対策済みリスト）

- **SQL**: 全クエリ prepared statement＋実バイナリプロトコル（`EMULATE_PREPARES=false`、utf8mb4）。ORDER BY/LIMIT は固定リテラル・intキャスト。テーブル/カラム名は定数 SPEC のみ。
- **XSS**: 全出力が `h()`（ENT_QUOTES）または `jse()`（JSON_HEX系）。innerHTML は `escHtml()` 経由。反射出力は intキャスト/whitelist のみ。JSON は `application/json`＋nosniff。
- **CSRF**: 全 POST ハンドラ（30アクション）でトークン検証。ログイン/完全ログイン時にローテート。logout は POST 専用。状態変更は GET に存在しない。
- **認可**: 全モデル `user_id` スコープ、`validateInput` が wallet/category 所有権検証。IDOR 不成立（唯一の例外は呼び出し側補完済みのクレデンシャル照合3関数）。
- **認証設計**: 2FA通過まで `user_id`/`enc_key` をセッションに書かない `pending_*` 分離設計。`session_regenerate_id(true)`＋`use_strict_mode`。アイドル1h＋絶対6hの二層タイムアウト。パスワード変更で全データ再暗号化＋トランザクション＋他セッション無効化。
- **TOTP**: RFC 6238 準拠。秘密鍵は平文保存なし（ユーザー鍵でAES-GCM暗号化）。リプレイガード、バックアップコードは Argon2id ハッシュ＋`FOR UPDATE` でその場消費。
- **WebAuthn**: 実署名検証（`authenticatorData || SHA256(clientDataJSON)`）、チャレンジ使い捨て＋5分TTL＋`hash_equals`、rpIdHash・UPフラグ・signCount 単調増加検証、credential_id グローバル UNIQUE。
- **信頼デバイス**: Cookie は selector.token 形式、DB は SHA-256 ハッシュのみ、90日固定、HttpOnly/Secure/SameSite=Lax。
- **アップロード/CSV**: `is_uploaded_file`、5MB、csv限定、ランダム名、0600、公開領域外。CSV 数式インジェクション対策、BOM処理、ヘッダ検査。
- **エラー処理**: `display_errors=0`、グローバル例外ハンドラは汎用500＋サーバログのみ。認証エラーは統一メッセージ。
- **その他**: セキュリティヘッダ群（nosniff、DENY、no-referrer、Permissions-Policy、frame-ancestors none）、ZIP の平文フォールバック拒否、移行ロック＋バックアップ＋読戻し照合＋ロールバック、外部CDNに SRI 付き、`h()` なしの生 `var_dump`/`print_r`/`phpinfo`/`eval`/`unserialize`/`extract` は全コードに存在せず。

---

## 7. 暗号化データフローと DB 漏洩時の実際の耐性

```
password ─Argon2id→ users.password_hash（認証用）
password + user_salt ─PBKDF2-SHA256(100k)→ userKey
systemKey = SHA256(SYSTEM_ENCRYPTION_KEY)
finalKey  = SHA256(userKey || systemKey) → $_SESSION['enc_key']（平文）
保存 = "v2:IV(12B):TAG(16B):CT"（AES-256-GCM、AAD="sec1|table|row|field|user"）
```

| 攻撃者の所持 | 復号可否 | 評価 |
|---|---|---|
| DBダンプのみ（システム鍵正しく設定） | 不可 | **良好**（鍵の両要素とも DB にない） |
| DBダンプのみ（**既定システム鍵** = C-1） | 可能（パスワード総当たり。PBKDF2 10万回でGPU有利） | **脆弱** |
| DBダンプ＋セッションストア読取（M-2） | 即時可能（`enc_key` 平文・パスワード不要） | 中程度 |
| DB書込み権限 | `v2:`剥がしでセル付け替え（H-1）、平文列改変で残高操作（H-2）、旧ダンプ復元は可能。**新規暗号文の捏造・異ユーザー移動は不可** | 部分 |
| 暗号文長・平文メタデータ | 金額桁数・メモ概算長、日付/収支区分/カテゴリは漏洩（頻度解析は毎回ランダムIVのため不可） | 既知の限界 |

---

## 8. 対応優先度（ロードマップ）

1. **即時**: C-1（既定鍵で起動停止）／C-2（configパス修正）／H-7（テーブルを schema.sql へ同梱）／H-8（移行ページング修正）
2. **短期**: H-1（旧形式フォールバック reject）／H-3（全 verifyPassword にレート制限）／H-4・H-5（列挙対策の実装修正）／H-6（パスワード変更時に信頼デバイス全失効）／M-2（セッション内鍵の扱い見直し）
3. **中期**: M-3（ZIP を AES-256 化・argv 露出解消）／M-4（CSP nonce 化・HSTS）／M-5・M-6（fail-open 解消）／M-7（TOTP secret TTL）／M-8〜M-12（全削除範囲・pending TTL・再認証・監査ログ・インポート上限）／M-14（WebAuthn 緊縮）
4. **運用**: `migrate_aad.php` の本番削除ルール化、ルート `.htaccess` 同梱、`schema.sql`/`README.md` の Web 公開停止、監査ログ整備、users.username UNIQUE と pwd_changed_at カラムのスキーマ保証確認

---

*本レポートは静的解析のみに基づく。重大度は前提条件（既定鍵使用可否、GRANT 権限、HTTPS 有無）に依存する。C-1/H-7 等は実際の環境設定次第で影響が変わる点に注意。*
