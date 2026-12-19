# コントリビュートガイド / Contributing

ご協力ありがとうございます！ Thanks for helping out!

## 日本語

### ブランチのルール

| ブランチ | 役割 | 誰が push できる？ |
| --- | --- | --- |
| `main` | 本番公開用 | **誰も push 不可**。`dev` からの PR のマージのみ（オーナーが承認） |
| `dev` | 開発の統合先 | オーナーと Collaborator のみ。それ以外の方は PR をどうぞ |
| `fix/*` や Fork | 作業用 | 自由に push OK |

### PR の送り方

1. このリポジトリを Fork するか、`fix/xxx` ブランチを作ります。
2. 変更して push します。
3. **`dev` ブランチに向けて** PR を送ります（`main` には送れません）。
4. 自動で「ビルドが通るか」を確認します。通ったらオーナーが内容を確認します。

### 開発の準備

- Web: `cd apps/web && npm ci && npm run dev`（型チェックは `npm run lint`）
- Android: `apps/android` を Android Studio で開く
- Backend: `backend/`（PHP。`config/config.php` は環境に合わせて用意）

### 注意してほしいこと

- 鍵・パスワード・個人のデータは **絶対にコミットしないでください**。
- セキュリティの問題は Issue に書かず、`SECURITY.md` の手順で非公開に報告してください。
- `backend/config/config.php` を変えると、本番サーバーの設定を手動で直す作業が必要になります。変更するときは PR に理由を書いてください。
- バージョン番号はこちらで自動採番します。ファイルの中のバージョンを手で書き換えないでください。

### リリースの流れ（参考）

`dev` が更新されると debug 版の Pre-release（`dev` タグ）が自動で作られます。`dev` → `main` の PR がマージされると、署名付き APK・Web・サーバーの配備とリリースノートが自動で出ます。仕組みの詳細は `docs/CICD.md` を見てください。

## English

### Branches

| Branch | Purpose | Who can push |
| --- | --- | --- |
| `main` | Production | **Nobody.** Only merging PRs from `dev` (approved by the owner) |
| `dev` | Integration | Owner and collaborators. Everyone else: please open a PR |
| `fix/*` and forks | Work branches | Free to push |

### Sending a PR

1. Fork the repo (or create a `fix/xxx` branch).
2. Make your change and push.
3. Open a PR **against `dev`** (PRs to `main` are only accepted from `dev`).
4. CI checks that everything builds; then the owner reviews.

### Notes

- Never commit secrets, keys or personal data.
- Report security issues privately — see `SECURITY.md`.
- Changing `backend/config/config.php` requires a manual update of the production config; explain why in the PR.
- Version numbers are assigned automatically; please do not edit them by hand.

See `docs/CICD.md` for how releases work.
