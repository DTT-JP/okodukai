<!-- dev → main のリリース PR 用。PR 作成時に ?template=release.md&expand=1 を付けて開く -->
## リリース PR（dev → main）

マージすると自動で: タグ付け・署名付きAPK・FTP配備・GitHub Release が走ります。
リリースノートは Gemini が PR の内容から自動作成します（日本語・英語）。

## リリース前チェック
- [ ] dev の Pre-release（debug APK）で動作確認した
- [ ] `backend/config/config.php` の変更なし、またはコメントのみ
  - 実質的な変更がある場合 → 本番の config を手動で更新してから、この PR に `config-updated` ラベルを付ける
- [ ] DBマイグレーションの有無を確認した
- [ ] API 契約の変更は `api-versions.json` に反映した（新しい API バージョンを出す／Legacy を残す場合）

## 補足
<!-- 注意点・手動作業があれば -->
