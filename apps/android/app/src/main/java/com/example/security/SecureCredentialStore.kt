package com.example.security

import android.content.Context
import androidx.datastore.preferences.core.booleanPreferencesKey
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.stringPreferencesKey
import androidx.datastore.preferences.preferencesDataStore
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import org.json.JSONObject

private val Context.secureDataStore by preferencesDataStore(name = "okodukai_secure_prefs")

data class StoredDeviceSession(
  val serverUrl: String,
  val username: String,
  val deviceToken: String,
  val encKey: String,
  val deviceSessionId: Int,
  val expiresAt: String,
)

/**
 * Stores long-lived native device session credentials encrypted with Android Keystore
 * inside app-private Jetpack DataStore. Passwords are never persisted.
 */
class SecureCredentialStore(private val context: Context) {
  companion object {
    const val DEFAULT_API_URL = "https://api.dttjp.com/okodukai/v1/api.php"

    private val KEY_ENCRYPTED_SESSION = stringPreferencesKey("encrypted_device_session")
    private val KEY_SERVER_URL = stringPreferencesKey("server_url")
    private val KEY_THEME_MODE = stringPreferencesKey("theme_mode")
    private val KEY_SCREEN_LOCK_PREF = booleanPreferencesKey("screen_lock_pref")
  }

  val themeModeFlow: Flow<String> =
    context.secureDataStore.data.map { prefs -> prefs[KEY_THEME_MODE] ?: "system" }

  val serverUrlFlow: Flow<String> =
    context.secureDataStore.data.map { prefs -> prefs[KEY_SERVER_URL] ?: DEFAULT_API_URL }

  val screenLockEnabledFlow: Flow<Boolean> =
    context.secureDataStore.data.map { prefs -> prefs[KEY_SCREEN_LOCK_PREF] ?: true }

  suspend fun getServerUrl(): String {
    return context.secureDataStore.data.first()[KEY_SERVER_URL] ?: DEFAULT_API_URL
  }

  suspend fun saveServerUrl(url: String) {
    val clean = url.trim().ifEmpty { DEFAULT_API_URL }
    context.secureDataStore.edit { prefs -> prefs[KEY_SERVER_URL] = clean }
  }

  suspend fun saveThemeMode(theme: String) {
    val normalized = if (theme in listOf("system", "light", "dark")) theme else "system"
    context.secureDataStore.edit { prefs -> prefs[KEY_THEME_MODE] = normalized }
  }

  suspend fun setScreenLockPreference(enabled: Boolean) {
    context.secureDataStore.edit { prefs -> prefs[KEY_SCREEN_LOCK_PREF] = enabled }
  }

  suspend fun saveDeviceSession(session: StoredDeviceSession) {
    val json =
      JSONObject()
        .apply {
          put("server_url", session.serverUrl)
          put("username", session.username)
          put("device_token", session.deviceToken)
          put("enc_key", session.encKey)
          put("device_session_id", session.deviceSessionId)
          put("expires_at", session.expiresAt)
        }
        .toString()
    val encrypted = KeystoreCrypto.encrypt(json)
    context.secureDataStore.edit { prefs ->
      prefs[KEY_ENCRYPTED_SESSION] = encrypted
      prefs[KEY_SERVER_URL] = session.serverUrl
    }
  }

  suspend fun updateRotatedToken(newDeviceToken: String, newExpiresAt: String) {
    val current = loadDeviceSession() ?: return
    saveDeviceSession(
      current.copy(
        deviceToken = newDeviceToken,
        expiresAt = newExpiresAt.ifBlank { current.expiresAt },
      )
    )
  }

  suspend fun hasSavedDeviceSession(): Boolean {
    return loadDeviceSession() != null
  }

  suspend fun loadDeviceSession(): StoredDeviceSession? {
    val encoded = context.secureDataStore.data.first()[KEY_ENCRYPTED_SESSION] ?: return null
    val decrypted = KeystoreCrypto.decrypt(encoded) ?: return null
    return runCatching {
        val obj = JSONObject(decrypted)
        val token = obj.optString("device_token", "")
        val encKey = obj.optString("enc_key", "")
        val username = obj.optString("username", "")
        if (token.isBlank() || encKey.isBlank() || username.isBlank()) return null
        StoredDeviceSession(
          serverUrl = obj.optString("server_url", DEFAULT_API_URL).ifBlank { DEFAULT_API_URL },
          username = username,
          deviceToken = token,
          encKey = encKey,
          deviceSessionId = obj.optInt("device_session_id", 0),
          expiresAt = obj.optString("expires_at", ""),
        )
      }
      .getOrNull()
  }

  suspend fun clearDeviceSession() {
    context.secureDataStore.edit { prefs -> prefs.remove(KEY_ENCRYPTED_SESSION) }
  }
}
