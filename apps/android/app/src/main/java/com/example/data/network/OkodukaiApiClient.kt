package com.example.data.network

import com.example.data.model.ApiResult
import com.example.data.model.CategoryBreakdown
import com.example.data.model.CategoryItem
import com.example.data.model.DashboardData
import com.example.data.model.DeviceSessionInfo
import com.example.data.model.DownloadPayload
import com.example.data.model.FlashMessage
import com.example.data.model.IssuedDeviceSession
import com.example.data.model.MonthlyPoint
import com.example.data.model.PasskeyInfo
import com.example.data.model.PeriodSummary
import com.example.data.model.ReauthSuccessResult
import com.example.data.model.ResumedDeviceSession
import com.example.data.model.SessionState
import com.example.data.model.SettingsData
import com.example.data.model.TransactionItem
import com.example.data.model.TransactionsPageData
import com.example.data.model.TrustedDeviceInfo
import com.example.data.model.TwoFactorInfo
import com.example.data.model.WalletDetailData
import com.example.data.model.WalletItem
import com.example.data.model.WalletsPageData
import com.example.data.model.YearMonthRef
import com.example.security.SecureCredentialStore
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.FormBody
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.MultipartBody
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONArray
import org.json.JSONObject
import java.net.URLDecoder
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicReference

/**
 * Pure OkHttp API client matching apps/web/js/api.js and backend/api.php.
 * Handles session cookies, X-CSRF-Token rotation, PHP JSON quirks ([] vs {}),
 * and binary CSV/ZIP/TXT downloads.
 */
class OkodukaiApiClient {
  private val cookieJar = InMemoryCookieJar()
  private val csrfRef = AtomicReference("")
  private val baseUrlRef = AtomicReference(SecureCredentialStore.DEFAULT_API_URL)

  private val client =
    OkHttpClient.Builder()
      .cookieJar(cookieJar)
      .connectTimeout(20, TimeUnit.SECONDS)
      .readTimeout(45, TimeUnit.SECONDS)
      .writeTimeout(45, TimeUnit.SECONDS)
      .build()

  fun setBaseUrl(url: String) {
    val clean = url.trim().ifEmpty { SecureCredentialStore.DEFAULT_API_URL }
    if (clean != baseUrlRef.get()) {
      baseUrlRef.set(clean)
      csrfRef.set("")
      cookieJar.clear()
    }
  }

  fun getBaseUrl(): String = baseUrlRef.get()

  fun clearSessionCookies() {
    cookieJar.clear()
    csrfRef.set("")
  }

  private fun buildUrl(action: String, params: Map<String, String> = emptyMap()): String {
    val base = baseUrlRef.get()
    val parsed =
      base.toHttpUrlOrNull()
        ?: throw IllegalArgumentException("サーバーURLが不正です: $base")
    val builder = parsed.newBuilder().setQueryParameter("action", action)
    for ((k, v) in params) {
      if (v.isNotEmpty()) builder.setQueryParameter(k, v)
    }
    return builder.build().toString()
  }

  private suspend fun getJson(
    action: String,
    params: Map<String, String> = emptyMap(),
  ): Pair<Int, JSONObject> =
    withContext(Dispatchers.IO) {
      val url = buildUrl(action, params)
      val req =
        Request.Builder()
          .url(url)
          .get()
          .header("X-Requested-With", "XMLHttpRequest")
          .build()
      client.newCall(req).execute().use { resp ->
        val raw = resp.body?.string().orEmpty()
        val obj = parseJsonSafe(raw)
        updateCsrfFrom(obj)
        resp.code to obj
      }
    }

  private suspend fun postFormJson(
    action: String,
    fields: Map<String, String> = emptyMap(),
  ): Pair<Int, JSONObject> =
    withContext(Dispatchers.IO) {
      ensureCsrfIfNeeded()
      val csrf = csrfRef.get()
      val form = FormBody.Builder(Charsets.UTF_8).add("csrf_token", csrf)
      for ((k, v) in fields) {
        form.add(k, v)
      }
      val req =
        Request.Builder()
          .url(buildUrl(action))
          .post(form.build())
          .header("X-Requested-With", "XMLHttpRequest")
          .header("X-CSRF-Token", csrf)
          .build()
      client.newCall(req).execute().use { resp ->
        val raw = resp.body?.string().orEmpty()
        val obj = parseJsonSafe(raw)
        updateCsrfFrom(obj)
        resp.code to obj
      }
    }

  private suspend fun ensureCsrfIfNeeded() {
    if (csrfRef.get().isNotEmpty()) return
    runCatching {
      val req =
        Request.Builder()
          .url(buildUrl("session"))
          .get()
          .header("X-Requested-With", "XMLHttpRequest")
          .build()
      client.newCall(req).execute().use { resp ->
        val obj = parseJsonSafe(resp.body?.string().orEmpty())
        updateCsrfFrom(obj)
      }
    }
  }

  private fun parseJsonSafe(raw: String): JSONObject {
    return runCatching { JSONObject(raw) }
      .getOrElse {
        JSONObject().apply {
          put("ok", false)
          put("error", "サーバー応答の解析に失敗しました。")
        }
      }
  }

  private fun updateCsrfFrom(obj: JSONObject) {
    val token = obj.optString("csrf_token", "")
    if (token.isNotEmpty()) csrfRef.set(token)
    val sess = obj.optJSONObject("session")
    val nestedToken = sess?.optString("csrf_token", "").orEmpty()
    if (nestedToken.isNotEmpty()) csrfRef.set(nestedToken)
  }

  private fun errorFrom(status: Int, obj: JSONObject, fallback: String): ApiResult.Error {
    val msg =
      obj.optString("error", "").ifBlank { obj.optString("message", "").ifBlank { fallback } }
    val nestedCh = obj.optJSONObject("session")?.optString("login2fa_challenge", "").orEmpty()
    val reauthCh = obj.optString("reauth_challenge", "")
    return ApiResult.Error(
      message = msg,
      statusCode = status,
      requireReauth = obj.optBoolean("require_reauth", false),
      reauthPurpose = obj.optString("purpose", ""),
      authState = obj.optString("auth_state", ""),
      confirmDeleteWalletId = obj.optInt("confirm_delete", 0),
      updatedChallenge = reauthCh.ifBlank { nestedCh },
    )
  }

  // ===== Auth & Session =====

  suspend fun fetchSession(): ApiResult<SessionState> =
    runCatching {
        val (code, obj) = getJson("session")
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "セッション取得に失敗しました。")
        }
        ApiResult.Success(parseSession(obj))
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun login(username: String, password: String): ApiResult<SessionState> =
    runCatching {
        // Always refresh CSRF before login
        getJson("session")
        val (code, obj) =
          postFormJson(
            "login",
            mapOf("username" to username.trim(), "password" to password),
          )
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "ログインに失敗しました。")
        }
        val sessObj = obj.optJSONObject("session")
        val session =
          if (sessObj != null) parseSession(sessObj)
          else SessionState(authState = obj.optString("auth_state", "authenticated"))
        ApiResult.Success(session)
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun login2faTotp(codeInput: String): ApiResult<SessionState> =
    runCatching {
        val (code, obj) = postFormJson("login_2fa_totp", mapOf("code" to codeInput.trim()))
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "2段階認証に失敗しました。")
        }
        val sessObj = obj.optJSONObject("session")
        val session =
          if (sessObj != null) parseSession(sessObj)
          else SessionState(authState = obj.optString("auth_state", "authenticated"))
        ApiResult.Success(session)
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun login2faPasskey(credentialJson: String): ApiResult<SessionState> =
    runCatching {
        val (code, obj) =
          postFormJson("login_2fa_passkey", mapOf("credential_json" to credentialJson))
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "パスキー認証に失敗しました。")
        }
        val sessObj = obj.optJSONObject("session")
        val session =
          if (sessObj != null) parseSession(sessObj)
          else SessionState(authState = obj.optString("auth_state", "authenticated"))
        ApiResult.Success(session)
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun register(
    username: String,
    password: String,
    passwordConfirm: String,
  ): ApiResult<String> =
    runCatching {
        getJson("session")
        val (code, obj) =
          postFormJson(
            "register",
            mapOf(
              "username" to username.trim(),
              "password" to password,
              "password_confirm" to passwordConfirm,
            ),
          )
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "登録に失敗しました。")
        }
        ApiResult.Success(obj.optString("message", "アカウントを作成しました。"))
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun migrateStep(step: String): ApiResult<JSONObject> =
    runCatching {
        val (code, obj) = postFormJson("migrate", mapOf("mig_step" to step))
        if (code == 401) {
          return errorFrom(code, obj, "セッションの有効期限が切れました。")
        }
        ApiResult.Success(obj)
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun logout(): ApiResult<Unit> =
    runCatching {
        postFormJson("logout")
        cookieJar.clear()
        csrfRef.set("")
        ApiResult.Success(Unit)
      }
      .getOrElse {
        cookieJar.clear()
        csrfRef.set("")
        ApiResult.Error(networkErrorMessage(it))
      }

  // ===== Native Device Session =====

  suspend fun issueDeviceSession(
    currentPassword: String,
    deviceName: String,
    ttlDays: Int = 180,
  ): ApiResult<IssuedDeviceSession> =
    runCatching {
        val (code, obj) =
          postFormJson(
            "issue_device_session",
            mapOf(
              "current_password" to currentPassword,
              "device_name" to deviceName.take(100),
              "ttl_days" to ttlDays.toString(),
            ),
          )
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "デバイスセッションの発行に失敗しました。")
        }
        ApiResult.Success(
          IssuedDeviceSession(
            deviceSessionId = obj.optInt("device_session_id", 0),
            deviceName = obj.optString("device_name", deviceName),
            deviceToken = obj.optString("device_token", ""),
            encKey = obj.optString("enc_key", ""),
            expiresAt = obj.optString("expires_at", ""),
          )
        )
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun resumeDeviceSession(
    deviceToken: String,
    encKey: String,
  ): ApiResult<ResumedDeviceSession> =
    runCatching {
        getJson("session")
        val (code, obj) =
          postFormJson(
            "resume_device_session",
            mapOf("device_token" to deviceToken, "enc_key" to encKey),
          )
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "デバイスセッションの再開に失敗しました。")
        }
        val sessObj = obj.optJSONObject("session")
        val session =
          if (sessObj != null) parseSession(sessObj)
          else SessionState(authState = obj.optString("auth_state", "authenticated"))
        ApiResult.Success(
          ResumedDeviceSession(
            deviceSessionId = obj.optInt("device_session_id", 0),
            deviceToken = obj.optString("device_token", ""),
            expiresAt = obj.optString("expires_at", ""),
            session = session,
          )
        )
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun getDeviceSessions(): ApiResult<List<DeviceSessionInfo>> =
    runCatching {
        val (code, obj) = getJson("device_sessions")
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "デバイス一覧の取得に失敗しました。")
        }
        val arr = obj.optJSONArray("device_sessions") ?: JSONArray()
        val list = buildList {
          for (i in 0 until arr.length()) {
            val o = arr.optJSONObject(i) ?: continue
            add(
              DeviceSessionInfo(
                id = o.optInt("id", 0),
                deviceName = o.optString("device_name", "Native Client"),
                expiresAt = o.optString("expires_at", ""),
                lastUsedAt = o.optString("last_used_at", "").takeIf { it.isNotBlank() && it != "null" },
                createdAt = o.optString("created_at", ""),
              )
            )
          }
        }
        ApiResult.Success(list)
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun revokeDeviceSession(deviceSessionId: Int): ApiResult<String> =
    runCatching {
        val (code, obj) =
          postFormJson(
            "revoke_device_session",
            mapOf("device_session_id" to deviceSessionId.toString()),
          )
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "デバイスセッションの解除に失敗しました。")
        }
        ApiResult.Success(obj.optString("message", "デバイスセッションを解除しました。"))
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun revokeAllDeviceSessions(currentPassword: String): ApiResult<String> =
    runCatching {
        val (code, obj) =
          postFormJson(
            "revoke_device_session",
            mapOf("revoke_all" to "1", "current_password" to currentPassword),
          )
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "全デバイス解除に失敗しました。")
        }
        ApiResult.Success(obj.optString("message", "すべてのデバイスセッションを解除しました。"))
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  // ===== Dashboard =====

  suspend fun getDashboard(
    view: String = "monthly",
    year: Int? = null,
    month: Int? = null,
  ): ApiResult<DashboardData> =
    runCatching {
        val params = buildMap {
          put("view", view)
          if (year != null) put("year", year.toString())
          if (month != null) put("month", month.toString())
        }
        val (code, obj) = getJson("dashboard", params)
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "ダッシュボードの読み込みに失敗しました。")
        }
        ApiResult.Success(parseDashboard(obj))
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  // ===== Transactions =====

  suspend fun getTransactions(year: Int? = null, month: Int? = null): ApiResult<TransactionsPageData> =
    runCatching {
        val params = buildMap {
          if (year != null) put("year", year.toString())
          if (month != null) put("month", month.toString())
        }
        val (code, obj) = getJson("transactions", params)
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "収支明細の読み込みに失敗しました。")
        }
        val txs = parseTransactions(obj.optJSONArray("transactions"))
        ApiResult.Success(
          TransactionsPageData(
            year = obj.optInt("year", 2026),
            month = obj.optInt("month", 1),
            today = obj.optString("today", ""),
            prev = parseYearMonth(obj.optJSONObject("prev")),
            next = parseYearMonth(obj.optJSONObject("next")),
            summary = parseSummary(obj.optJSONObject("summary")),
            transactions = txs,
            wallets = parseWallets(obj.optJSONArray("wallets")),
            allWallets = parseWallets(obj.optJSONArray("all_wallets")),
            categories = parseCategories(obj.optJSONArray("categories")),
          )
        )
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun addTransaction(
    type: String,
    date: String,
    amount: String,
    walletId: Int,
    categoryId: Int,
    description: String,
    notes: String,
    year: Int,
    month: Int,
    idempotencyKey: String? = null,
  ): ApiResult<String> =
    simplePost(
      "add_transaction",
      mapOf(
        "type" to type,
        "t_date" to date,
        "amount" to amount,
        "wallet_id" to walletId.toString(),
        "category_id" to categoryId.toString(),
        "description" to description,
        "notes" to notes,
        "year" to year.toString(),
        "month" to month.toString(),
        // オフライン再送時の二重登録防止。未指定時は空文字（サーバーはキーなしとして扱う）
        "idempotency_key" to idempotencyKey.orEmpty(),
      ),
      "取引を追加しました。",
    )

  suspend fun editTransaction(
    id: Int,
    type: String,
    date: String,
    amount: String,
    walletId: Int,
    categoryId: Int,
    description: String,
    notes: String,
    year: Int,
    month: Int,
  ): ApiResult<String> =
    simplePost(
      "edit_transaction",
      mapOf(
        "id" to id.toString(),
        "type" to type,
        "t_date" to date,
        "amount" to amount,
        "wallet_id" to walletId.toString(),
        "category_id" to categoryId.toString(),
        "description" to description,
        "notes" to notes,
        "year" to year.toString(),
        "month" to month.toString(),
      ),
      "取引を更新しました。",
    )

  suspend fun deleteTransaction(id: Int, year: Int, month: Int): ApiResult<String> =
    simplePost(
      "delete_transaction",
      mapOf("id" to id.toString(), "year" to year.toString(), "month" to month.toString()),
      "取引を削除しました。",
    )

  // ===== Wallets =====

  suspend fun getWallets(confirmDeleteId: Int = 0): ApiResult<WalletsPageData> =
    runCatching {
        val params =
          if (confirmDeleteId > 0) mapOf("confirm_delete" to confirmDeleteId.toString())
          else emptyMap()
        val (code, obj) = getJson("wallets", params)
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "ウォレットの読み込みに失敗しました。")
        }
        ApiResult.Success(
          WalletsPageData(
            wallets = parseWallets(obj.optJSONArray("wallets")),
            has2fa = obj.optBoolean("has_2fa", false),
            hasPasskey = obj.optBoolean("has_passkey", false),
            showDeleteConfirm = obj.optBoolean("show_delete_confirm", false),
            confirmDeleteId = obj.optInt("confirm_delete_id", 0),
            deleteWalletName = obj.optString("delete_wallet_name", ""),
          )
        )
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun getWalletDetail(walletId: Int? = null): ApiResult<WalletDetailData> =
    runCatching {
        val params =
          if (walletId != null && walletId > 0) mapOf("wallet_id" to walletId.toString())
          else emptyMap()
        val (code, obj) = getJson("wallet_detail", params)
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "ウォレット残高推移の読み込みに失敗しました。")
        }
        val wObj = obj.optJSONObject("wallet")
        ApiResult.Success(
          WalletDetailData(
            wallets = parseWallets(obj.optJSONArray("wallets")),
            wallet = wObj?.let { parseWallet(it) },
            walletId = obj.optInt("wallet_id", 0),
            currentBalance = obj.optLong("current_balance", 0L),
            transactions = parseTransactions(obj.optJSONArray("transactions")),
          )
        )
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun addWallet(type: String, name: String, giftNumber: String): ApiResult<String> =
    simplePost(
      "add_wallet",
      mapOf("type" to type, "name" to name, "gift_number" to giftNumber),
      "ウォレットを追加しました。",
    )

  suspend fun editWallet(id: Int, name: String, giftNumber: String): ApiResult<String> =
    simplePost(
      "edit_wallet",
      mapOf("id" to id.toString(), "name" to name, "gift_number" to giftNumber),
      "ウォレットを更新しました。",
    )

  suspend fun toggleWallet(id: Int, nextActive: Boolean): ApiResult<String> =
    simplePost(
      "toggle_wallet",
      mapOf("id" to id.toString(), "is_active" to if (nextActive) "1" else ""),
      "更新しました。",
    )

  suspend fun deleteWalletConfirmed(walletId: Int, confirmText: String): ApiResult<String> =
    simplePost(
      "delete_wallet_confirmed",
      mapOf("wallet_id" to walletId.toString(), "confirm_text" to confirmText),
      "ウォレットと関連取引を削除しました。",
    )

  suspend fun cancelWalletDelete(): ApiResult<String> =
    simplePost("cancel_wallet_delete", emptyMap(), "キャンセルしました。")

  // ===== Categories =====

  suspend fun getCategories(): ApiResult<List<CategoryItem>> =
    runCatching {
        val (code, obj) = getJson("categories")
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "カテゴリの読み込みに失敗しました。")
        }
        ApiResult.Success(parseCategories(obj.optJSONArray("categories")))
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun addCategory(type: String, name: String): ApiResult<String> =
    simplePost("add_category", mapOf("type" to type, "name" to name), "カテゴリを追加しました。")

  suspend fun editCategory(id: Int, type: String, name: String): ApiResult<String> =
    simplePost(
      "edit_category",
      mapOf("id" to id.toString(), "type" to type, "name" to name),
      "カテゴリを更新しました。",
    )

  suspend fun deleteCategory(id: Int): ApiResult<String> =
    simplePost("delete_category", mapOf("id" to id.toString()), "カテゴリを削除しました。")

  // ===== Settings & Security =====

  suspend fun getSettings(
    totp: String = "",
    k: String = "",
    reauthDone: String = "",
  ): ApiResult<SettingsData> =
    runCatching {
        val params = buildMap {
          if (totp.isNotEmpty()) put("totp", totp)
          if (k.isNotEmpty()) put("k", k)
          if (reauthDone.isNotEmpty()) put("reauth_done", reauthDone)
        }
        val (code, obj) = getJson("settings", params)
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "設定画面の読み込みに失敗しました。")
        }
        ApiResult.Success(parseSettings(obj))
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun saveTheme(theme: String): ApiResult<String> =
    simplePost("save_theme", mapOf("theme" to theme), "テーマを保存しました。")

  suspend fun setupTotp(currentPassword: String): ApiResult<String> =
    simplePost("setup_totp", mapOf("current_password" to currentPassword), "setup")

  suspend fun cancelTotpSetup(): ApiResult<String> =
    simplePost("cancel_totp_setup", emptyMap(), "2段階認証の設定をキャンセルしました。")

  suspend fun verifyTotp(codeInput: String): ApiResult<String> =
    runCatching {
        val (code, obj) = postFormJson("verify_totp", mapOf("code" to codeInput.trim()))
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "コードが正しくありません。")
        }
        ApiResult.Success(obj.optString("k", ""))
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun disableTotp(): ApiResult<String> =
    simplePost("disable_totp", emptyMap(), "TOTP（認証アプリ）を無効にしました。")

  suspend fun regenerateBackupCodes(): ApiResult<String> =
    runCatching {
        val (code, obj) = postFormJson("regenerate_backup_codes")
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "バックアップコードの再生成に失敗しました。")
        }
        ApiResult.Success(obj.optString("k", ""))
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  suspend fun deletePasskey(passkeyId: Int): ApiResult<String> =
    simplePost("delete_passkey", mapOf("passkey_id" to passkeyId.toString()), "パスキーを削除しました。")

  suspend fun registerPasskey(
    credentialJson: String,
    deviceName: String,
    currentPassword: String,
  ): ApiResult<String> =
    simplePost(
      "passkey_register_complete",
      mapOf(
        "credential_json" to credentialJson,
        "device_name" to deviceName.take(100),
        "current_password" to currentPassword,
      ),
      "パスキーを登録しました。",
    )

  suspend fun registerTrustedDevice(
    deviceName: String,
    currentPassword: String,
  ): ApiResult<String> =
    simplePost(
      "register_trusted_device",
      mapOf(
        "trusted_device_name" to deviceName.take(100),
        "current_password" to currentPassword,
      ),
      "信頼済みデバイスを登録しました。",
    )

  suspend fun saveTrustedDeviceEnabled(
    currentPassword: String,
    enabled: Boolean,
  ): ApiResult<String> =
    simplePost(
      "save_trusted_device_enabled",
      mapOf(
        "current_password" to currentPassword,
        "trusted_device_enabled" to if (enabled) "1" else "",
      ),
      "信頼済みデバイス設定を保存しました。",
    )

  suspend fun deleteTrustedDevice(trustedDeviceId: Int): ApiResult<String> =
    simplePost(
      "delete_trusted_device",
      mapOf("trusted_device_id" to trustedDeviceId.toString()),
      "信頼済みデバイスを削除しました。",
    )

  suspend fun changePassword(
    currentPassword: String,
    newPassword: String,
    newPasswordConfirm: String,
  ): ApiResult<String> =
    simplePost(
      "change_password",
      mapOf(
        "current_password" to currentPassword,
        "new_password" to newPassword,
        "new_password_confirm" to newPasswordConfirm,
      ),
      "パスワードを変更しました。",
    )

  suspend fun deleteAllConfirmed(confirmText: String): ApiResult<String> =
    simplePost(
      "delete_all_confirmed",
      mapOf("confirm_text" to confirmText),
      "家計簿データを削除しました。",
    )

  suspend fun cancelImport(): ApiResult<String> =
    simplePost("cancel_import", emptyMap(), "インポートをキャンセルしました。")

  suspend fun execImportCsv(): ApiResult<String> =
    simplePost("import_csv", emptyMap(), "インポートが完了しました。")

  suspend fun uploadImportCsv(filename: String, bytes: ByteArray): ApiResult<String> =
    withContext(Dispatchers.IO) {
      runCatching {
          ensureCsrfIfNeeded()
          val csrf = csrfRef.get()
          val body =
            MultipartBody.Builder()
              .setType(MultipartBody.FORM)
              .addFormDataPart("csrf_token", csrf)
              .addFormDataPart(
                "csv_file",
                filename,
                bytes.toRequestBody("text/csv".toMediaType()),
              )
              .build()
          val req =
            Request.Builder()
              .url(buildUrl("import_upload"))
              .post(body)
              .header("X-Requested-With", "XMLHttpRequest")
              .header("X-CSRF-Token", csrf)
              .build()
          client.newCall(req).execute().use { resp ->
            val obj = parseJsonSafe(resp.body?.string().orEmpty())
            updateCsrfFrom(obj)
            if (!obj.optBoolean("ok", false)) {
              errorFrom(resp.code, obj, "CSVアップロードに失敗しました。")
            } else {
              ApiResult.Success("uploaded")
            }
          }
        }
        .getOrElse { ApiResult.Error(networkErrorMessage(it)) }
    }

  suspend fun reauthTotpVerify(
    purpose: String,
    codeInput: String,
    extra: String = "",
    exportWalletId: String = "",
    exportPeriodFrom: String = "",
    exportPeriodTo: String = "",
  ): ApiResult<ReauthSuccessResult> =
    executeReauthVerify(
      action = "reauth_totp_verify",
      purpose = purpose,
      authFields = mapOf("code" to codeInput.trim()),
      extra = extra,
      exportWalletId = exportWalletId,
      exportPeriodFrom = exportPeriodFrom,
      exportPeriodTo = exportPeriodTo,
    )

  suspend fun reauthPasskeyVerify(
    purpose: String,
    credentialJson: String,
    extra: String = "",
    exportWalletId: String = "",
    exportPeriodFrom: String = "",
    exportPeriodTo: String = "",
  ): ApiResult<ReauthSuccessResult> =
    executeReauthVerify(
      action = "reauth_passkey_verify",
      purpose = purpose,
      authFields = mapOf("credential_json" to credentialJson),
      extra = extra,
      exportWalletId = exportWalletId,
      exportPeriodFrom = exportPeriodFrom,
      exportPeriodTo = exportPeriodTo,
    )

  private suspend fun executeReauthVerify(
    action: String,
    purpose: String,
    authFields: Map<String, String>,
    extra: String,
    exportWalletId: String,
    exportPeriodFrom: String,
    exportPeriodTo: String,
  ): ApiResult<ReauthSuccessResult> =
    withContext(Dispatchers.IO) {
      runCatching {
          ensureCsrfIfNeeded()
          val csrf = csrfRef.get()
          val formBuilder =
            FormBody.Builder(Charsets.UTF_8)
              .add("csrf_token", csrf)
              .add("reauth_purpose", purpose)
              .add("reauth_extra", extra)
              .add("export_wallet_id", exportWalletId)
              .add("export_period_from", exportPeriodFrom)
              .add("export_period_to", exportPeriodTo)
          authFields.forEach { (k, v) -> formBuilder.add(k, v) }
          val req =
            Request.Builder()
              .url(buildUrl(action))
              .post(formBuilder.build())
              .header("X-Requested-With", "XMLHttpRequest")
              .header("X-CSRF-Token", csrf)
              .build()
          client.newCall(req).execute().use { resp ->
            val ct = (resp.header("Content-Type") ?: "").lowercase()
            if (ct.contains("text/csv") || ct.contains("application/zip") || ct.contains("text/plain")) {
              if (!resp.isSuccessful) {
                return@use ApiResult.Error("ダウンロードに失敗しました。", resp.code)
              }
              val fname =
                extractFilename(resp.header("Content-Disposition"), "${purpose}_export.csv")
              val data = resp.body?.bytes() ?: ByteArray(0)
              return@use ApiResult.Success(
                ReauthSuccessResult(
                  purpose = purpose,
                  download = DownloadPayload(fname, ct.substringBefore(";"), data),
                )
              )
            }
            val obj = parseJsonSafe(resp.body?.string().orEmpty())
            updateCsrfFrom(obj)
            if (!obj.optBoolean("ok", false)) {
              return@use errorFrom(resp.code, obj, "認証に失敗しました。")
            }
            ApiResult.Success(
              ReauthSuccessResult(
                purpose = obj.optString("purpose", purpose),
                nextRoute = obj.optString("next_route", ""),
                reauthDone = obj.optString("reauth_done", ""),
                confirmDeleteWalletId = obj.optInt("confirm_delete", 0),
              )
            )
          }
        }
        .getOrElse { ApiResult.Error(networkErrorMessage(it)) }
    }

  suspend fun downloadFile(action: String, fallbackName: String): ApiResult<DownloadPayload> =
    withContext(Dispatchers.IO) {
      runCatching {
          ensureCsrfIfNeeded()
          val csrf = csrfRef.get()
          val form = FormBody.Builder(Charsets.UTF_8).add("csrf_token", csrf).build()
          val req =
            Request.Builder()
              .url(buildUrl(action))
              .post(form)
              .header("X-Requested-With", "XMLHttpRequest")
              .header("X-CSRF-Token", csrf)
              .build()
          client.newCall(req).execute().use { resp ->
            val ct = (resp.header("Content-Type") ?: "").lowercase()
            if (ct.contains("application/json")) {
              val obj = parseJsonSafe(resp.body?.string().orEmpty())
              updateCsrfFrom(obj)
              return@use errorFrom(resp.code, obj, "ダウンロードに失敗しました。")
            }
            if (!resp.isSuccessful) {
              return@use ApiResult.Error("ダウンロードに失敗しました。", resp.code)
            }
            val fname = extractFilename(resp.header("Content-Disposition"), fallbackName)
            val bytes = resp.body?.bytes() ?: ByteArray(0)
            ApiResult.Success(DownloadPayload(fname, ct.substringBefore(";"), bytes))
          }
        }
        .getOrElse { ApiResult.Error(networkErrorMessage(it)) }
    }

  private suspend fun simplePost(
    action: String,
    fields: Map<String, String>,
    defaultMessage: String,
  ): ApiResult<String> =
    runCatching {
        val (code, obj) = postFormJson(action, fields)
        if (!obj.optBoolean("ok", false)) {
          return errorFrom(code, obj, "操作に失敗しました。")
        }
        ApiResult.Success(obj.optString("message", defaultMessage))
      }
      .getOrElse { ApiResult.Error(networkErrorMessage(it)) }

  private fun extractFilename(cdHeader: String?, fallback: String): String {
    if (cdHeader.isNullOrBlank()) return fallback
    val utf8Match = Regex("filename\\*=UTF-8''([^;]+)", RegexOption.IGNORE_CASE).find(cdHeader)
    if (utf8Match != null) {
      runCatching { return URLDecoder.decode(utf8Match.groupValues[1], "UTF-8") }
    }
    val qMatch =
      Regex("filename=\"([^\"]+)\"", RegexOption.IGNORE_CASE).find(cdHeader)
        ?: Regex("filename=([^;\\s]+)", RegexOption.IGNORE_CASE).find(cdHeader)
    return qMatch?.groupValues?.get(1)?.ifBlank { fallback } ?: fallback
  }

  private fun networkErrorMessage(t: Throwable): String {
    return "通信エラーが発生しました (${t.localizedMessage ?: t.javaClass.simpleName})"
  }

  // ===== JSON Parsers (handling PHP [] vs {}) =====

  private fun parseSession(obj: JSONObject): SessionState {
    val flashObj = obj.optJSONObject("flash")
    val flash =
      flashObj?.let {
        val msg = it.optString("message", "")
        if (msg.isNotEmpty()) FlashMessage(it.optString("type", "info"), msg) else null
      }
    val tfObj = obj.optJSONObject("login_tf")
    val tf =
      tfObj?.let {
        val idsArr = it.optJSONArray("passkey_ids") ?: JSONArray()
        val ids = buildList { for (i in 0 until idsArr.length()) add(idsArr.optString(i, "")) }.filter { s -> s.isNotEmpty() }
        TwoFactorInfo(
          hasPasskey = it.optBoolean("has_passkey", false),
          hasTotp = it.optBoolean("has_totp", true),
          passkeyIds = ids,
        )
      }
    val pkIdsArr = obj.optJSONArray("passkey_ids") ?: JSONArray()
    val pkIds = buildList { for (i in 0 until pkIdsArr.length()) add(pkIdsArr.optString(i, "")) }.filter { it.isNotEmpty() }
    return SessionState(
      appName = obj.optString("app_name", "お小遣い帳"),
      appVersion = obj.optString("app_version", ""),
      csrfToken = obj.optString("csrf_token", csrfRef.get()),
      theme = obj.optString("theme", "system"),
      authState = obj.optString("auth_state", "login"),
      flash = flash,
      username = obj.optString("username", ""),
      userId = obj.optInt("user_id", 0),
      has2fa = obj.optBoolean("has_2fa", false),
      totpError = obj.optBoolean("totp_error", false),
      hasPasskey = obj.optBoolean("has_passkey", false),
      passkeyIds = pkIds,
      reauthChallenge = obj.optString("reauth_challenge", "").let { if (it == "null") "" else it },
      login2faChallenge = obj.optString("login2fa_challenge", "").let { if (it == "null") "" else it },
      rpId = obj.optString("rp_id", ""),
      requireUv = obj.optBoolean("require_uv", false),
      loginTf = tf,
      pendingUsername = obj.optString("pending_username", ""),
    )
  }

  private fun parseYearMonth(obj: JSONObject?): YearMonthRef {
    return YearMonthRef(year = obj?.optInt("year", 2026) ?: 2026, month = obj?.optInt("month", 1) ?: 1)
  }

  private fun parseSummary(obj: JSONObject?): PeriodSummary {
    return PeriodSummary(
      income = obj?.optLong("income", 0L) ?: 0L,
      expense = obj?.optLong("expense", 0L) ?: 0L,
      balance = obj?.optLong("balance", 0L) ?: 0L,
      count = obj?.optInt("count", 0) ?: 0,
    )
  }

  private fun parseCategoryBreakdown(obj: JSONObject?): List<CategoryBreakdown> {
    if (obj == null) return emptyList()
    val list = mutableListOf<CategoryBreakdown>()
    val keys = obj.keys()
    while (keys.hasNext()) {
      val k = keys.next()
      list.add(CategoryBreakdown(k, obj.optLong(k, 0L)))
    }
    return list
  }

  private fun parseDashboard(obj: JSONObject): DashboardData {
    val monthlyArr = obj.optJSONArray("monthly") ?: JSONArray()
    val monthly = buildList {
      for (i in 0 until monthlyArr.length()) {
        val m = monthlyArr.optJSONObject(i) ?: continue
        add(
          MonthlyPoint(
            monthIndex = i + 1,
            income = m.optLong("income", 0L),
            expense = m.optLong("expense", 0L),
          )
        )
      }
    }

    val yearlyAssetsArr = obj.optJSONArray("yearly_assets") ?: JSONArray()
    val yearlyAssets = buildList {
      for (i in 0 until yearlyAssetsArr.length()) {
        add(if (yearlyAssetsArr.isNull(i)) null else yearlyAssetsArr.optLong(i))
      }
    }

    val dailyLabelsArr = obj.optJSONArray("daily_labels") ?: JSONArray()
    val dailyLabels = buildList {
      for (i in 0 until dailyLabelsArr.length()) add(dailyLabelsArr.optString(i, "${i + 1}日"))
    }

    val dailyIncomeArr = obj.optJSONArray("daily_income") ?: JSONArray()
    val dailyIncome = buildList {
      for (i in 0 until dailyIncomeArr.length()) add(dailyIncomeArr.optLong(i, 0L))
    }

    val dailyExpenseArr = obj.optJSONArray("daily_expense") ?: JSONArray()
    val dailyExpense = buildList {
      for (i in 0 until dailyExpenseArr.length()) add(dailyExpenseArr.optLong(i, 0L))
    }

    val dailyAssetsArr = obj.optJSONArray("daily_assets") ?: JSONArray()
    val dailyAssets = buildList {
      for (i in 0 until dailyAssetsArr.length()) {
        add(if (dailyAssetsArr.isNull(i)) null else dailyAssetsArr.optLong(i))
      }
    }

    return DashboardData(
      year = obj.optInt("year", 2026),
      month = obj.optInt("month", 1),
      view = obj.optString("view", "monthly"),
      today = obj.optString("today", ""),
      prev = parseYearMonth(obj.optJSONObject("prev")),
      next = parseYearMonth(obj.optJSONObject("next")),
      periodTitle = obj.optString("period_title", ""),
      isCurrentPeriod = obj.optBoolean("is_current_period", true),
      summary = parseSummary(obj.optJSONObject("summary")),
      totalAssets = obj.optLong("total_assets", 0L),
      periodEndAssets = obj.optLong("period_end_assets", 0L),
      expCats = parseCategoryBreakdown(obj.optJSONObject("exp_cats")),
      incCats = parseCategoryBreakdown(obj.optJSONObject("inc_cats")),
      monthly = monthly,
      yearlyAssets = yearlyAssets,
      dailyLabels = dailyLabels,
      dailyIncome = dailyIncome,
      dailyExpense = dailyExpense,
      dailyAssets = dailyAssets,
      wallets = parseWallets(obj.optJSONArray("wallets")),
      categories = parseCategories(obj.optJSONArray("categories")),
    )
  }

  private fun parseWallet(o: JSONObject): WalletItem {
    val activeVal = o.opt("is_active")
    val isActive =
      when (activeVal) {
        is Boolean -> activeVal
        is Number -> activeVal.toInt() != 0
        is String -> activeVal == "1" || activeVal.equals("true", ignoreCase = true)
        else -> true
      }
    val gift = o.optString("gift_number", "").takeIf { it.isNotEmpty() && it != "null" }
    return WalletItem(
      id = o.optInt("id", 0),
      type = o.optString("type", "cash"),
      name = o.optString("name", ""),
      giftNumber = gift,
      isActive = isActive,
      balance = o.optLong("balance", 0L),
    )
  }

  private fun parseWallets(arr: JSONArray?): List<WalletItem> {
    if (arr == null) return emptyList()
    return buildList {
      for (i in 0 until arr.length()) {
        val o = arr.optJSONObject(i) ?: continue
        add(parseWallet(o))
      }
    }
  }

  private fun parseCategories(arr: JSONArray?): List<CategoryItem> {
    if (arr == null) return emptyList()
    return buildList {
      for (i in 0 until arr.length()) {
        val o = arr.optJSONObject(i) ?: continue
        add(
          CategoryItem(
            id = o.optInt("id", 0),
            name = o.optString("name", ""),
            type = o.optString("type", "expense"),
          )
        )
      }
    }
  }

  private fun parseTransactions(arr: JSONArray?): List<TransactionItem> {
    if (arr == null) return emptyList()
    return buildList {
      for (i in 0 until arr.length()) {
        val o = arr.optJSONObject(i) ?: continue
        val hasPwb = o.has("post_wallet_balance") && !o.isNull("post_wallet_balance")
        add(
          TransactionItem(
            id = o.optInt("id", 0),
            walletId = o.optInt("wallet_id", 0),
            categoryId = o.optInt("category_id", 0),
            date = o.optString("t_date", ""),
            type = o.optString("type", "expense"),
            amount = o.optLong("amount", 0L),
            description = o.optString("description", "").let { if (it == "null") "" else it },
            notes = o.optString("notes", "").let { if (it == "null") "" else it },
            walletName = o.optString("wallet_name", ""),
            walletType = o.optString("wallet_type", "cash"),
            categoryName = o.optString("cat_name", ""),
            postWalletBalance = if (hasPwb) o.optLong("post_wallet_balance", 0L) else null,
          )
        )
      }
    }
  }

  private fun parseSettings(obj: JSONObject): SettingsData {
    val pkArr = obj.optJSONArray("passkeys") ?: JSONArray()
    val passkeys = buildList {
      for (i in 0 until pkArr.length()) {
        val o = pkArr.optJSONObject(i) ?: continue
        add(
          PasskeyInfo(
            id = o.optInt("id", 0),
            deviceName = o.optString("device_name", "デバイス"),
            createdAt = o.optString("created_at", ""),
            lastUsedAt = o.optString("last_used_at", "").takeIf { it.isNotBlank() && it != "null" },
          )
        )
      }
    }
    val tdArr = obj.optJSONArray("trusted_devices") ?: JSONArray()
    val trustedDevices = buildList {
      for (i in 0 until tdArr.length()) {
        val o = tdArr.optJSONObject(i) ?: continue
        add(
          TrustedDeviceInfo(
            id = o.optInt("id", 0),
            deviceName = o.optString("device_name", "デバイス"),
            createdAt = o.optString("created_at", ""),
            lastUsedAt = o.optString("last_used_at", "").takeIf { it.isNotBlank() && it != "null" },
            expiresAt = o.optString("expires_at", ""),
          )
        )
      }
    }
    val bkArr = obj.optJSONArray("backup_codes") ?: JSONArray()
    val backupCodes = buildList {
      for (i in 0 until bkArr.length()) add(bkArr.optString(i, ""))
    }.filter { it.isNotEmpty() }

    val userIdBytesArr = obj.optJSONArray("user_id_bytes") ?: JSONArray()
    val userIdBytes = buildList { for (i in 0 until userIdBytesArr.length()) add(userIdBytesArr.optInt(i, 0)) }

    return SettingsData(
      username = obj.optString("username", ""),
      userId = obj.optInt("user_id", 0),
      userIdBytes = userIdBytes,
      appVersion = obj.optString("app_version", ""),
      theme = obj.optString("theme", "system"),
      has2fa = obj.optBoolean("has_2fa", false),
      totpBroken = obj.optBoolean("totp_broken", false),
      hasPasskey = obj.optBoolean("has_passkey", false),
      hasAny2fa = obj.optBoolean("has_any_2fa", false),
      passkeys = passkeys,
      trustedDevices = trustedDevices,
      trustedDeviceEnabled = obj.optBoolean("trusted_device_enabled", false),
      wallets = parseWallets(obj.optJSONArray("wallets")),
      walletReadError = obj.optBoolean("wallet_read_error", false),
      pkRegisterChallenge = obj.optString("pk_register_challenge", "").let { if (it == "null") "" else it },
      rpId = obj.optString("rp_id", ""),
      requireUv = obj.optBoolean("require_uv", false),
      showBackup = obj.optBoolean("show_backup", false),
      backupCodes = backupCodes,
      totpSetup = obj.optBoolean("totp_setup", false),
      totpSecret = obj.optString("totp_secret", ""),
      totpUri = obj.optString("totp_uri", ""),
      totpIssuer = obj.optString("totp_issuer", "お小遣い帳"),
      reauthDone = obj.optString("reauth_done", ""),
      backupPw = obj.optString("backup_pw", ""),
      importReady = obj.optBoolean("import_ready", false),
      importTmpName = obj.optString("import_tmp_name", ""),
      reauthValidImport = obj.optBoolean("reauth_valid_import", false),
      reauthValidDeleteAll = obj.optBoolean("reauth_valid_delete_all", false),
      reauthValidPasswordChange = obj.optBoolean("reauth_valid_password_change", false),
      settingsIntent = obj.optString("settings_intent", ""),
      settingsIntentData = obj.optInt("settings_intent_data", 0),
    )
  }
}
