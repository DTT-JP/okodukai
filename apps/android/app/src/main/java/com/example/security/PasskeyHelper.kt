package com.example.security

import android.app.Activity
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.util.Base64
import androidx.credentials.CreatePublicKeyCredentialRequest
import androidx.credentials.CreatePublicKeyCredentialResponse
import androidx.credentials.CredentialManager
import androidx.credentials.GetCredentialRequest
import androidx.credentials.GetPublicKeyCredentialOption
import androidx.credentials.PublicKeyCredential
import androidx.credentials.exceptions.CreateCredentialCancellationException
import androidx.credentials.exceptions.CreateCredentialException
import androidx.credentials.exceptions.GetCredentialCancellationException
import androidx.credentials.exceptions.GetCredentialException
import androidx.credentials.exceptions.NoCredentialException
import org.json.JSONArray
import org.json.JSONObject
import java.security.MessageDigest

data class ApkSigningInfo(
  val packageName: String,
  val sha256ColonHex: String,
  val apkKeyHashOrigin: String,
)

sealed class PasskeyOutcome {
  data class Success(val json: String) : PasskeyOutcome()

  data class Cancelled(val message: String = "パスキー認証がキャンセルされました。") : PasskeyOutcome()

  data class Error(val message: String, val isRpVerificationError: Boolean = false) : PasskeyOutcome()
}

object PasskeyHelper {

  fun getApkSigningInfo(context: Context): ApkSigningInfo {
    val pkg = context.packageName
    val pm = context.packageManager
    val certBytes: ByteArray? =
      runCatching {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
          val info = pm.getPackageInfo(pkg, PackageManager.GET_SIGNING_CERTIFICATES)
          val signers = info.signingInfo?.apkContentsSigners
          signers?.firstOrNull()?.toByteArray()
        } else {
          @Suppress("DEPRECATION")
          val info = pm.getPackageInfo(pkg, PackageManager.GET_SIGNATURES)
          @Suppress("DEPRECATION")
          info.signatures?.firstOrNull()?.toByteArray()
        }
      }.getOrNull()

    if (certBytes == null) {
      return ApkSigningInfo(
        packageName = pkg,
        sha256ColonHex = "取得できませんでした",
        apkKeyHashOrigin = "",
      )
    }

    val digest = MessageDigest.getInstance("SHA-256").digest(certBytes)
    val colonHex = digest.joinToString(":") { b -> "%02X".format(b) }
    val b64Url = Base64.encodeToString(digest, Base64.URL_SAFE or Base64.NO_WRAP or Base64.NO_PADDING)
    return ApkSigningInfo(
      packageName = pkg,
      sha256ColonHex = colonHex,
      apkKeyHashOrigin = "android:apk-key-hash:$b64Url",
    )
  }

  /** Converts either standard Base64 or Base64URL string into unpadded Base64URL required by W3C JSON / CredentialManager. */
  fun normalizeToBase64Url(input: String): String {
    val trimmed = input.trim()
    if (trimmed.isEmpty()) return ""
    val decoded =
      runCatching {
        val std = trimmed.replace('-', '+').replace('_', '/')
        val padded = std + "=".repeat((4 - std.length % 4) % 4)
        Base64.decode(padded, Base64.DEFAULT)
      }.getOrNull() ?: return trimmed
    return Base64.encodeToString(decoded, Base64.URL_SAFE or Base64.NO_WRAP or Base64.NO_PADDING)
  }

  suspend fun createPasskey(
    activity: Activity,
    rpId: String,
    rpName: String,
    challenge: String,
    userIdBytes: List<Int>,
    username: String,
    requireUv: Boolean,
  ): PasskeyOutcome {
    if (rpId.isBlank() || challenge.isBlank()) {
      return PasskeyOutcome.Error("パスキー登録用チャレンジがサーバーから取得できていません。設定を再読み込みしてください。")
    }
    val userBytes =
      if (userIdBytes.isNotEmpty()) ByteArray(userIdBytes.size) { i -> (userIdBytes[i] and 0xFF).toByte() }
      else username.toByteArray(Charsets.UTF_8)
    val userIdB64Url = Base64.encodeToString(userBytes, Base64.URL_SAFE or Base64.NO_WRAP or Base64.NO_PADDING)

    val requestJson =
      JSONObject().apply {
        put("challenge", normalizeToBase64Url(challenge))
        put(
          "rp",
          JSONObject().apply {
            put("name", rpName.ifBlank { "お小遣い帳" })
            put("id", rpId)
          },
        )
        put(
          "user",
          JSONObject().apply {
            put("id", userIdB64Url)
            put("name", username)
            put("displayName", username)
          },
        )
        put(
          "pubKeyCredParams",
          JSONArray().apply {
            put(JSONObject().apply { put("type", "public-key"); put("alg", -7) })
            put(JSONObject().apply { put("type", "public-key"); put("alg", -257) })
          },
        )
        put("timeout", 120000)
        put("attestation", "none")
        put(
          "authenticatorSelection",
          JSONObject().apply {
            put("userVerification", if (requireUv) "required" else "preferred")
            put("residentKey", "preferred")
            put("requireResidentKey", false)
          },
        )
      }.toString()

    return try {
      val cm = CredentialManager.create(activity)
      val req = CreatePublicKeyCredentialRequest(requestJson = requestJson)
      val resp = cm.createCredential(context = activity, request = req)
      val pkResp = resp as? CreatePublicKeyCredentialResponse
      val json = pkResp?.registrationResponseJson
      if (json.isNullOrBlank()) {
        PasskeyOutcome.Error("パスキー作成結果が空でした。")
      } else {
        PasskeyOutcome.Success(json)
      }
    } catch (_: CreateCredentialCancellationException) {
      PasskeyOutcome.Cancelled()
    } catch (e: CreateCredentialException) {
      val msg = e.errorMessage?.toString() ?: e.message ?: e.javaClass.simpleName
      val isRp =
        msg.contains("relying party", ignoreCase = true) ||
          msg.contains("assetlinks", ignoreCase = true) ||
          msg.contains("rpId", ignoreCase = true) ||
          msg.contains("calling app", ignoreCase = true) ||
          msg.contains("28436")
      PasskeyOutcome.Error(
        message =
          if (isRp) {
            "ドメイン (${rpId}) の /.well-known/assetlinks.json にこのアプリの署名情報が未登録のためパスキーを作成できませんでした。クライアント情報から署名ハッシュをコピーできます。"
          } else {
            "パスキー作成エラー: $msg"
          },
        isRpVerificationError = isRp,
      )
    } catch (t: Throwable) {
      PasskeyOutcome.Error("パスキー作成に失敗しました: ${t.localizedMessage ?: t.javaClass.simpleName}")
    }
  }

  suspend fun getPasskeyAssertion(
    activity: Activity,
    rpId: String,
    challenge: String,
    allowCredentialIds: List<String>,
    requireUv: Boolean,
  ): PasskeyOutcome {
    if (rpId.isBlank() || challenge.isBlank()) {
      return PasskeyOutcome.Error("パスキー認証チャレンジが取得できていません。画面を再読み込みしてください。")
    }
    val requestJson =
      JSONObject().apply {
        put("challenge", normalizeToBase64Url(challenge))
        put("rpId", rpId)
        put("timeout", 120000)
        put("userVerification", if (requireUv) "required" else "preferred")
        if (allowCredentialIds.isNotEmpty()) {
          val arr = JSONArray()
          allowCredentialIds.forEach { raw ->
            val b64Url = normalizeToBase64Url(raw)
            if (b64Url.isNotEmpty()) {
              arr.put(
                JSONObject().apply {
                  put("type", "public-key")
                  put("id", b64Url)
                }
              )
            }
          }
          if (arr.length() > 0) {
            put("allowCredentials", arr)
          }
        }
      }.toString()

    return try {
      val cm = CredentialManager.create(activity)
      val option = GetPublicKeyCredentialOption(requestJson = requestJson)
      val req = GetCredentialRequest(listOf(option))
      val result = cm.getCredential(context = activity, request = req)
      val cred = result.credential
      if (cred is PublicKeyCredential) {
        PasskeyOutcome.Success(cred.authenticationResponseJson)
      } else {
        PasskeyOutcome.Error("パスキー応答を取得できませんでした。")
      }
    } catch (_: GetCredentialCancellationException) {
      PasskeyOutcome.Cancelled()
    } catch (_: NoCredentialException) {
      PasskeyOutcome.Error(
        "この端末または選択したパスワードマネージャーに一致するパスキーが見つかりません。",
        isRpVerificationError = false,
      )
    } catch (e: GetCredentialException) {
      val msg = e.errorMessage?.toString() ?: e.message ?: e.javaClass.simpleName
      val isRp =
        msg.contains("relying party", ignoreCase = true) ||
          msg.contains("assetlinks", ignoreCase = true) ||
          msg.contains("rpId", ignoreCase = true) ||
          msg.contains("calling app", ignoreCase = true) ||
          msg.contains("28436")
      PasskeyOutcome.Error(
        message =
          if (isRp) {
            "ドメイン (${rpId}) の /.well-known/assetlinks.json 検証に失敗しました。クライアント情報でパッケージ名とSHA-256を確認してください。"
          } else {
            "パスキー認証エラー: $msg"
          },
        isRpVerificationError = isRp,
      )
    } catch (t: Throwable) {
      PasskeyOutcome.Error("パスキー認証に失敗しました: ${t.localizedMessage ?: t.javaClass.simpleName}")
    }
  }
}
