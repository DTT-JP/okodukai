# お小遣い帳 Android クライアント

Kotlin / Jetpack Compose 製のネイティブクライアントです。API は既定で `https://api.dttjp.com/okodukai/v1/api.php` に接続します。

## ローカルビルド

1. Android Studio で `apps/android` を開く
2. `.env.example` を `.env` にコピー
3. `debug.keystore` が無い場合は作成（CI と同じ手順）
   ```bash
   keytool -genkeypair -keystore debug.keystore -storepass android -alias androiddebugkey \
     -keypass android -keyalg RSA -keysize 2048 -validity 10000 -dname "CN=Android Debug,O=Android,C=US"
   ```
4. `./gradlew assembleDebug`

## GitHub Actions での APK ビルド

`.github/workflows/`（`_android.yml` / `dev-release.yml` / `release.yml`）が APK をビルドします。dev 更新で debug APK の Pre-release、main 更新で署名付き release APK を作ります（詳細は `docs/CICD.md`）。
署名付き release APK が必要な場合は、リポジトリ Secrets に次を登録してください。

| Secret | 内容 |
| --- | --- |
| `ANDROID_KEYSTORE_BASE64` | キーストア（`.jks`）を base64 化した文字列（`base64 -w0 my-upload-key.jks`） |
| `ANDROID_STORE_PASSWORD` | キーストアのパスワード |
| `ANDROID_KEY_PASSWORD` | キーのパスワード（キーエイリアスは `upload` 固定） |
