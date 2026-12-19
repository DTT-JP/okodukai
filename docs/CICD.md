# CI/CD と リリースの仕組み

## ブランチ

| ブランチ | 運用 | 自動で動くもの |
| --- | --- | --- |
| `main` | 本番。push 禁止（`dev` からの PR のマージのみ） | **Release**（下記） |
| `dev` | 開発統合。オーナーと Collaborator が push 可、他の人は PR | **Dev pre-release**（debug APK） |
| `fix/*`・Fork | 自由 | なし（`dev` への PR で確認） |

## ワークフロー

| ファイル | きっかけ | 内容 |
| --- | --- | --- |
| `pr-dev.yml` | `dev` への PR | Web / Backend(PHP構文) / Android debug のビルド確認。ゲート名 **Dev build** |
| `pr-main.yml` | `main` への PR | ① `dev` からか → ② シークレット → ③ `config.php` → ④ ビルド。ゲート名 **Main gate** |
| `dev-release.yml` | `dev` への push | Pre-release を作り直す（タグは常に `dev`、最新1件のみ）。FTP・Gemini は動かさない |
| `release.yml` | `main` への push | ビルド一式 → Gemini でノート → FTP 配備 → タグ + Release |
| `_web.yml` `_backend.yml` `_android.yml` | 他から呼ばれる | 共通のビルド部品 |

## バージョン（`scripts/version.mjs`）

すべて git 履歴から決定的に計算します。**コミットを足さずに**、`main` へ1回マージするだけで揃います。

- **リリース番号** `YYYY.MM.DD.N`：日付は JST。N は「`main` の first-parent 履歴で、その日の何番目のコミットか」。Cloudflare Pages のビルドと Actions のリリースが同じ式で計算するので必ず同じ番号になります。
- **Android（本番）**：`com.dttjp.okodukai` / 表示 `v2026.12.18.1` / versionCode は `main` のコミット通し番号。
- **Android（dev）**：`com.dttjp.okodukai.dev` / 表示 `dev 2026.12.18.1-3`（直前のリリース + そこからの更新数）/ versionCode は `dev` のコミット通し番号。
- **サーバー**：配備時に `includes/version.php` を生成（config は転送しないので config の中には置かない）。
- **Web**：ビルド時に埋め込み。設定画面の下に `Web / Server / API` を表示。
- **API バージョン**：`api-versions.json`（例 `{"current":"v3","legacy":["v1","v2"]}`）。

> Pages のビルドで履歴が浅いクローンでも、スクリプトが自動で `git fetch --unshallow` します。万一取得できないときの表示は `2026.12.18.x` になります（Release 側は正しい番号です）。

## Pre-release（dev）

- タグ `dev`、名前 `Okodukai Dev 2026.12.18.1-3-abc1234`。新しいものができると古いものは削除。新しい本番リリースが出たときも削除（次の `dev` 更新で再び作られます）。
- 注意書き（まだテストされていません）と PR 集計・変更内容は機械生成。

## Release（main）

1. バージョン決定
2. Web zip / Backend zip / 署名付き APK / ソース zip（全体・Android）を作成
3. Gemini（`gemini-4-hydrogen`）でノート作成 — **1リリースにつき1回だけ**呼びます（失敗したらリリースしない）
4. FTPS で配備（`config/` と `sessions/` は触らない。`.htaccess` は上書き。前回配備したファイルのうち今回なくなったものだけ削除。`logs/` `data/` `*.log` は常に保護）
5. 各ファイルの SHA-256 と `SHA256SUMS` を付けて GitHub Release を作成

失敗したときは Actions の画面で **Re-run failed jobs**（成功済みの Gemini 結果を使い回します）。Gemini 自体が失敗した場合の再実行は、もう1回呼びます。

### config.php の扱い
PR で `backend/config/config.php` に実質的な変更（コメント・空白以外）があると、**Main gate** が止まります。本番サーバーの config を手動で直したあと、PR に `config-updated` ラベルを付けると再チェックされて進みます。

## 最初にやる設定

**Repository secrets**（Settings → Secrets and variables → Actions）
`ANDROID_KEYSTORE_BASE64` `ANDROID_STORE_PASSWORD` `ANDROID_KEY_PASSWORD`（キーの alias は `upload`。dev のビルドでも使うのでリポジトリ側）

**Environment `production`**（Settings → Environments → New environment）
- Required reviewers：**オフ**
- Deployment branches and tags：**Selected branches → `main`** だけ
- Environment secrets：`FTP_SERVER` `FTP_USERNAME` `FTP_PASSWORD` `FTP_DIR`（`api.php` がある場所）、`GOOGLE_AI_API_KEY`
- （任意の Variables は Environment 側でもリポジトリ側でも可）
→ これらは `main` で動くジョブ（`release.yml` の notes / deploy）からしか読めません。PR の確認（`pr-main.yml`）では見えないため、未登録チェックの対象は Android の3つだけです。

**ログ**：FTP 配備と Gemini のログは、成功・失敗に関わらず Artifact（`log-deploy-ftp` / `log-notes`、30日保持）とジョブのサマリーに残ります。

**Variables**（任意）：`FTP_PORT`（既定 21）、`FTP_VERIFY_CERT`（証明書の検証。`0` で無効）

**ラベル**：`config-updated` を作る（`gh label create config-updated`）

**ブランチの保護**：`.github/rulesets/main.json` と `dev.json` を Settings → Rules → Rulesets → Import で取り込む。
- `main`：削除・force push 禁止、PR 必須（承認 0 人）、**Main gate** 必須、マージ方法は Merge commit のみ。誰も直接 push できません。
- `dev`：PR 必須（承認 1 人）、**Dev build** 必須。Write 以上の権限（オーナー・Collaborator）は直接 push 可。

**Fork の PR**：Settings → Actions → General →「Require approval for all outside collaborators」を推奨。Fork の PR にはシークレットは渡りません。

**パスキー（Android）**：リリース鍵の SHA-256（`keytool -list -v -keystore <jks> -alias upload` の `SHA256:` 行）を `android-app-links.json` の `sha256_cert_fingerprints` に入れて `dev` へ。これだけで、
- Web のビルドが `https://okodukai.dttjp.com/.well-known/assetlinks.json` を自動生成（`com.dttjp.okodukai` と `.dev`）
- FTP 配備が、サーバーの Android origin 許可リスト（`includes/android_fingerprints.php`）を自動生成
されます。空のままだと Android のパスキーは拒否されます。`docs/assetlinks.json.example` は、別の場所で配信する場合の見本です。

## 新しいクライアント（Windows / macOS / Linux / iOS…）を足すとき

1. `apps/<name>/` を作る
2. `clients.json` の `clients` に1件足す（リリースノートの PR 集計に出ます）
3. `.github/workflows/_<name>.yml`（ビルド部品）を作り、`pr-dev.yml` `pr-main.yml` `release.yml` に `uses:` を1ブロックずつ足す
4. 成果物の名前は `okodukai-<name>-<version>.<ext>` にそろえる（`release.yml` が `SHA256SUMS` へ自動で含めます）
