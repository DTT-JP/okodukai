package com.example.ui.viewmodel

import android.app.Application
import android.content.Context
import android.net.ConnectivityManager
import android.net.Network
import android.net.NetworkCapabilities
import android.net.NetworkRequest
import android.os.Build
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.viewModelScope
import com.example.data.local.AppNotificationEntity
import com.example.data.local.ConflictResolution
import com.example.data.local.IcBalanceDiffMode
import com.example.data.local.IcCardLinkEntity
import com.example.data.local.IcHistoryStartMode
import com.example.data.local.OfflineSyncRepository
import com.example.data.local.PendingMutationEntity
import com.example.data.model.ApiResult
import com.example.data.model.CategoryItem
import com.example.data.model.DashboardData
import com.example.data.model.DeviceSessionInfo
import com.example.data.model.DownloadPayload
import com.example.data.model.SessionState
import com.example.data.model.SettingsData
import com.example.data.model.TransactionItem
import com.example.data.model.TransactionsPageData
import com.example.data.model.WalletDetailData
import com.example.data.model.WalletsPageData
import com.example.data.network.OkodukaiApiClient
import com.example.nfc.FelicaCardScanResult
import com.example.security.SecureCredentialStore
import com.example.security.StoredDeviceSession
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import java.util.Calendar
import java.util.UUID

enum class AppStage {
  INITIALIZING,
  LOCK_SCREEN,
  LOGIN,
  REGISTER,
  TWO_FACTOR,
  MIGRATION,
  AUTHENTICATED,
}

enum class MainTab {
  DASHBOARD,
  TRANSACTIONS,
  WALLETS,
  WALLET_DETAIL,
  CATEGORIES,
  SETTINGS,
}

data class ReauthPromptState(
  val purpose: String,
  val title: String,
  val description: String,
  val extra: String = "",
  val exportWalletId: String = "",
  val exportPeriodFrom: String = "",
  val exportPeriodTo: String = "",
  val followUpAction: (suspend () -> Unit)? = null,
)

data class MigrationUiState(
  val running: Boolean = true,
  val stageIndex: Int = 0,
  val totalCells: Int = 0,
  val doneCells: Int = 0,
  val etaText: String = "残り時間を算出中…",
  val completed: Boolean = false,
  val elapsedSeconds: Double = 0.0,
  val failedMessage: String? = null,
)

data class MainUiState(
  val stage: AppStage = AppStage.INITIALIZING,
  val activeTab: MainTab = MainTab.DASHBOARD,
  val themeMode: String = "system",
  val serverUrl: String = SecureCredentialStore.DEFAULT_API_URL,
  val savedUsername: String = "",
  val hasSavedDeviceSession: Boolean = false,
  val shouldAutoPromptLock: Boolean = false,
  val isBusy: Boolean = false,
  val authError: String? = null,
  val session: SessionState = SessionState(),
  val migration: MigrationUiState = MigrationUiState(),
  // Offline & Sync & Notifications
  val isOffline: Boolean = false,
  val isSyncing: Boolean = false,
  val pendingSyncCount: Int = 0,
  val conflictCount: Int = 0,
  val unreadNotificationCount: Int = 0,
  val lastSyncAtMillis: Long = 0L,
  val notifications: List<AppNotificationEntity> = emptyList(),
  val conflicts: List<PendingMutationEntity> = emptyList(),
  val showNotificationsSheet: Boolean = false,
  val activeConflict: PendingMutationEntity? = null,
  // IC Card Links & Pending NFC scan
  val icCardLinks: List<IcCardLinkEntity> = emptyList(),
  val scannedIcForPrompt: FelicaCardScanResult? = null,
  val icLinkTargetWalletId: Int? = null, // non-null when user initiated scan from a specific wallet
  // Passwordless RAM state
  val hasSessionPasswordInRam: Boolean = false,
  // Tab data
  val dashboard: DashboardData? = null,
  val dashboardView: String = "monthly",
  val dashboardYear: Int? = null,
  val dashboardMonth: Int? = null,
  val transactions: TransactionsPageData? = null,
  val txYear: Int? = null,
  val txMonth: Int? = null,
  val wallets: WalletsPageData? = null,
  val walletDetail: WalletDetailData? = null,
  val selectedWalletDetailId: Int? = null,
  val categories: List<CategoryItem> = emptyList(),
  val settings: SettingsData? = null,
  val settingsTotpParam: String = "",
  val settingsKParam: String = "",
  val settingsReauthDone: String = "",
  val deviceSessions: List<DeviceSessionInfo> = emptyList(),
  // Modals
  val reauthPrompt: ReauthPromptState? = null,
  val reauthError: String? = null,
  val reauthBusy: Boolean = false,
)

sealed class UiEvent {
  data class ShowSnackbar(val message: String, val isError: Boolean = false) : UiEvent()

  data class RequestSaveFile(val payload: DownloadPayload) : UiEvent()
}

class MainViewModel(application: Application) : AndroidViewModel(application) {
  private val store = SecureCredentialStore(application.applicationContext)
  private val api = OkodukaiApiClient()
  val offlineRepo = OfflineSyncRepository(application.applicationContext)

  private val _uiState = MutableStateFlow(MainUiState())
  val uiState: StateFlow<MainUiState> = _uiState.asStateFlow()

  private val _events = MutableSharedFlow<UiEvent>(extraBufferCapacity = 16)
  val events = _events.asSharedFlow()

  // Strictly volatile in RAM during active login session; NEVER saved to disk!
  private var sessionPasswordRam: String? = null
  private var pendingPasswordForEnrollment: String? = null
  private var enrollScreenLockAfterLogin: Boolean = true
  private var observerJob: Job? = null
  private var activeAccountKey: String = ""

  private val connectivityManager =
    application.applicationContext.getSystemService(Context.CONNECTIVITY_SERVICE) as? ConnectivityManager

  private val networkCallback =
    object : ConnectivityManager.NetworkCallback() {
      override fun onAvailable(network: Network) {
        val wasOffline = _uiState.value.isOffline
        _uiState.update { it.copy(isOffline = false) }
        if (wasOffline && _uiState.value.stage == AppStage.AUTHENTICATED) {
          viewModelScope.launch {
            syncAndRefreshIfPossible(silentIfEmpty = true)
          }
        }
      }

      override fun onLost(network: Network) {
        if (!checkNetworkConnected()) {
          _uiState.update { it.copy(isOffline = true) }
        }
      }
    }

  init {
    registerConnectivityObserver()
    bootstrap()
  }

  override fun onCleared() {
    super.onCleared()
    runCatching { connectivityManager?.unregisterNetworkCallback(networkCallback) }
    sessionPasswordRam = null
    pendingPasswordForEnrollment = null
  }

  private fun registerConnectivityObserver() {
    _uiState.update { it.copy(isOffline = !checkNetworkConnected()) }
    runCatching {
      val req = NetworkRequest.Builder().addCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET).build()
      connectivityManager?.registerNetworkCallback(req, networkCallback)
    }
  }

  private fun checkNetworkConnected(): Boolean {
    val cm = connectivityManager ?: return true
    val active = cm.activeNetwork ?: return false
    val caps = cm.getNetworkCapabilities(active) ?: return false
    return caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)
  }

  fun currentAccountKey(): String {
    val url = api.getBaseUrl()
    val user = _uiState.value.session.username.ifBlank { _uiState.value.savedUsername }
    return offlineRepo.accountKey(url, user)
  }

  private fun startObservingAccountLocalData(accountKey: String) {
    if (accountKey.isBlank() || accountKey == activeAccountKey && observerJob?.isActive == true) return
    activeAccountKey = accountKey
    observerJob?.cancel()
    observerJob =
      viewModelScope.launch {
        launch {
          offlineRepo.observePendingCount(accountKey).collect { cnt ->
            _uiState.update { it.copy(pendingSyncCount = cnt) }
          }
        }
        launch {
          offlineRepo.observeConflictCount(accountKey).collect { cnt ->
            _uiState.update { it.copy(conflictCount = cnt) }
          }
        }
        launch {
          offlineRepo.observeConflicts(accountKey).collect { list ->
            _uiState.update { state ->
              val updatedActive =
                state.activeConflict?.let { cur -> list.firstOrNull { it.id == cur.id } }
              state.copy(conflicts = list, activeConflict = updatedActive)
            }
          }
        }
        launch {
          offlineRepo.observeUnreadNotificationCount(accountKey).collect { cnt ->
            _uiState.update { it.copy(unreadNotificationCount = cnt) }
          }
        }
        launch {
          offlineRepo.observeNotifications(accountKey).collect { list ->
            _uiState.update { it.copy(notifications = list) }
          }
        }
        launch {
          offlineRepo.observeIcLinks(accountKey).collect { list ->
            _uiState.update { it.copy(icCardLinks = list) }
          }
        }
      }
  }

  private fun bootstrap() {
    viewModelScope.launch {
      val savedTheme = runCatching { store.themeModeFlow.first() }.getOrDefault("system")
      val savedUrl = store.getServerUrl()
      api.setBaseUrl(savedUrl)

      val savedSession = store.loadDeviceSession()
      if (savedSession != null) {
        api.setBaseUrl(savedSession.serverUrl)
        _uiState.update {
          it.copy(
            stage = AppStage.LOCK_SCREEN,
            themeMode = savedTheme,
            serverUrl = savedSession.serverUrl,
            savedUsername = savedSession.username,
            hasSavedDeviceSession = true,
            shouldAutoPromptLock = true,
            authError = null,
          )
        }
      } else {
        _uiState.update {
          it.copy(
            stage = AppStage.LOGIN,
            themeMode = savedTheme,
            serverUrl = savedUrl,
            hasSavedDeviceSession = false,
            shouldAutoPromptLock = false,
          )
        }
      }
    }
  }

  fun consumeAutoPromptLock() {
    _uiState.update { it.copy(shouldAutoPromptLock = false) }
  }

  fun clearAuthError() {
    _uiState.update { it.copy(authError = null) }
  }

  fun navigateAuthStage(stage: AppStage) {
    _uiState.update { it.copy(stage = stage, authError = null) }
  }

  fun getSessionPasswordOrNull(): String? = sessionPasswordRam

  fun cacheSessionPasswordInRam(pw: String) {
    sessionPasswordRam = pw
    _uiState.update { it.copy(hasSessionPasswordInRam = pw.isNotEmpty()) }
  }

  // ===== Screen Lock Auto-Resume (Online OR Offline Cached Fallback) =====

  fun onScreenLockAuthenticated() {
    viewModelScope.launch {
      val saved = store.loadDeviceSession()
      if (saved == null) {
        _uiState.update {
          it.copy(
            stage = AppStage.LOGIN,
            hasSavedDeviceSession = false,
            authError = "保存された接続情報が見つかりません。パスワードでログインしてください。",
          )
        }
        return@launch
      }
      _uiState.update { it.copy(isBusy = true, authError = null) }
      api.setBaseUrl(saved.serverUrl)
      val accKey = offlineRepo.accountKey(saved.serverUrl, saved.username)
      startObservingAccountLocalData(accKey)

      if (!checkNetworkConnected()) {
        val enteredOffline = enterOfflineModeFromCache(saved, "オフラインモードで開きました（オンライン時に自動同期されます）。")
        if (enteredOffline) return@launch
      }

      when (val res = api.resumeDeviceSession(saved.deviceToken, saved.encKey)) {
        is ApiResult.Success -> {
          val resumed = res.data
          if (resumed.deviceToken.isNotBlank()) {
            store.updateRotatedToken(resumed.deviceToken, resumed.expiresAt)
          }
          _uiState.update { it.copy(isOffline = false) }
          handleAuthenticatedSession(resumed.session, tryAutoEnroll = false)
        }
        is ApiResult.Error -> {
          if (res.statusCode == 401) {
            store.clearDeviceSession()
            sessionPasswordRam = null
            _uiState.update {
              it.copy(
                isBusy = false,
                stage = AppStage.LOGIN,
                hasSavedDeviceSession = false,
                hasSessionPasswordInRam = false,
                savedUsername = "",
                authError = "${res.message}（パスワードで再ログインしてください）",
              )
            }
          } else {
            val enteredOffline = enterOfflineModeFromCache(saved, "サーバーに接続できないためオフラインキャッシュを表示しています。")
            if (!enteredOffline) {
              _uiState.update { it.copy(isBusy = false, authError = res.message) }
            }
          }
        }
      }
    }
  }

  private suspend fun enterOfflineModeFromCache(saved: StoredDeviceSession, notice: String): Boolean {
    val accKey = offlineRepo.accountKey(saved.serverUrl, saved.username)
    val cal = Calendar.getInstance()
    val y = cal.get(Calendar.YEAR)
    val m = cal.get(Calendar.MONTH) + 1
    val cachedDash = offlineRepo.loadOfflineDashboard(accKey, "monthly", y, m)
    val cachedWallets = offlineRepo.loadOfflineWallets(accKey, has2fa = false, hasPasskey = false)
    val cachedCats = offlineRepo.loadOfflineCategories(accKey)
    if (cachedDash == null && cachedWallets == null && cachedCats.isEmpty()) {
      return false
    }
    _uiState.update {
      it.copy(
        isBusy = false,
        isOffline = true,
        stage = AppStage.AUTHENTICATED,
        activeTab = MainTab.DASHBOARD,
        session =
          SessionState(
            appName = "お小遣い帳",
            username = saved.username,
            authState = "authenticated",
          ),
        savedUsername = saved.username,
        hasSavedDeviceSession = true,
        dashboard = cachedDash,
        wallets = cachedWallets,
        categories = cachedCats,
        dashboardYear = y,
        dashboardMonth = m,
      )
    }
    emitSnackbar(notice)
    return true
  }

  fun switchToPasswordLogin(forgetSavedSession: Boolean = false) {
    viewModelScope.launch {
      if (forgetSavedSession) {
        store.clearDeviceSession()
      }
      sessionPasswordRam = null
      val stillSaved = !forgetSavedSession && store.hasSavedDeviceSession()
      _uiState.update {
        it.copy(
          stage = AppStage.LOGIN,
          hasSavedDeviceSession = stillSaved,
          hasSessionPasswordInRam = false,
          authError = null,
        )
      }
    }
  }

  // ===== Password Login / 2FA (TOTP + Passkey) / Register / Migration =====

  fun login(username: String, password: String, enableScreenLock: Boolean, serverUrl: String) {
    val cleanUrl = serverUrl.trim().ifEmpty { SecureCredentialStore.DEFAULT_API_URL }
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true, authError = null, serverUrl = cleanUrl) }
      store.saveServerUrl(cleanUrl)
      api.setBaseUrl(cleanUrl)
      enrollScreenLockAfterLogin = enableScreenLock
      pendingPasswordForEnrollment = if (enableScreenLock) password else null

      when (val res = api.login(username, password)) {
        is ApiResult.Success -> {
          sessionPasswordRam = password
          _uiState.update { it.copy(hasSessionPasswordInRam = true, isOffline = false) }
          val s = res.data
          when (s.authState) {
            "2fa" ->
              _uiState.update {
                it.copy(isBusy = false, stage = AppStage.TWO_FACTOR, session = s)
              }
            "migrate" -> {
              _uiState.update {
                it.copy(isBusy = false, stage = AppStage.MIGRATION, session = s)
              }
              startMigration()
            }
            "authenticated" -> handleAuthenticatedSession(s, tryAutoEnroll = true)
            else -> {
              pendingPasswordForEnrollment = null
              sessionPasswordRam = null
              _uiState.update {
                it.copy(isBusy = false, hasSessionPasswordInRam = false, authError = "ログインを完了できませんでした。")
              }
            }
          }
        }
        is ApiResult.Error -> {
          pendingPasswordForEnrollment = null
          _uiState.update { it.copy(isBusy = false, authError = res.message) }
        }
      }
    }
  }

  fun submitTwoFactorCode(code: String) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true, authError = null) }
      handleTwoFactorApiResult(api.login2faTotp(code))
    }
  }

  fun submitTwoFactorPasskey(credentialJson: String) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true, authError = null) }
      handleTwoFactorApiResult(api.login2faPasskey(credentialJson))
    }
  }

  private suspend fun handleTwoFactorApiResult(res: ApiResult<SessionState>) {
    when (res) {
      is ApiResult.Success -> {
        val s = res.data
        when (s.authState) {
          "migrate" -> {
            _uiState.update {
              it.copy(isBusy = false, stage = AppStage.MIGRATION, session = s)
            }
            startMigration()
          }
          "authenticated" -> handleAuthenticatedSession(s, tryAutoEnroll = true)
          else ->
            _uiState.update {
              it.copy(isBusy = false, stage = AppStage.LOGIN, authError = "ログインを完了できませんでした。")
            }
        }
      }
      is ApiResult.Error -> {
        val nextStage =
          if (res.authState == "login") AppStage.LOGIN else AppStage.TWO_FACTOR
        if (nextStage == AppStage.LOGIN) {
          pendingPasswordForEnrollment = null
          sessionPasswordRam = null
        }
        _uiState.update { state ->
          val updatedSession =
            if (res.updatedChallenge.isNotBlank()) state.session.copy(login2faChallenge = res.updatedChallenge)
            else state.session
          state.copy(
            isBusy = false,
            stage = nextStage,
            authError = res.message,
            session = updatedSession,
            hasSessionPasswordInRam = sessionPasswordRam != null,
          )
        }
      }
    }
  }

  fun register(username: String, password: String, passwordConfirm: String, serverUrl: String) {
    val cleanUrl = serverUrl.trim().ifEmpty { SecureCredentialStore.DEFAULT_API_URL }
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true, authError = null, serverUrl = cleanUrl) }
      store.saveServerUrl(cleanUrl)
      api.setBaseUrl(cleanUrl)
      when (val res = api.register(username, password, passwordConfirm)) {
        is ApiResult.Success -> {
          _uiState.update { it.copy(isBusy = false, stage = AppStage.LOGIN, authError = null) }
          emitSnackbar(res.data)
        }
        is ApiResult.Error -> {
          _uiState.update { it.copy(isBusy = false, authError = res.message) }
        }
      }
    }
  }

  fun startMigration() {
    viewModelScope.launch {
      _uiState.update {
        it.copy(
          migration = MigrationUiState(running = true, stageIndex = 0, etaText = "残り時間を算出中…")
        )
      }
      val startNs = System.nanoTime()
      var busyCount = 0

      var initTotal = 0
      while (true) {
        when (val r = api.migrateStep("mig_init")) {
          is ApiResult.Error -> {
            _uiState.update { it.copy(stage = AppStage.LOGIN, authError = r.message) }
            return@launch
          }
          is ApiResult.Success -> {
            val obj = r.data
            if (obj.optBoolean("busy", false)) {
              if (++busyCount > 40) {
                failMigration("system")
                return@launch
              }
              delay(500)
              continue
            }
            if (obj.optBoolean("failed", false) || !obj.optBoolean("ok", false)) {
              failMigration(obj.optString("reason", "system"))
              return@launch
            }
            initTotal = obj.optInt("total", 0)
            break
          }
        }
      }

      _uiState.update {
        it.copy(
          migration =
            it.migration.copy(
              stageIndex = if (initTotal > 0) 1 else 2,
              totalCells = initTotal,
              doneCells = 0,
            )
        )
      }

      var done = 0
      while (initTotal > 0) {
        when (val r = api.migrateStep("mig_batch")) {
          is ApiResult.Error -> {
            _uiState.update { it.copy(stage = AppStage.LOGIN, authError = r.message) }
            return@launch
          }
          is ApiResult.Success -> {
            val obj = r.data
            if (obj.optBoolean("busy", false)) {
              if (++busyCount > 40) {
                failMigration("system")
                return@launch
              }
              delay(500)
              continue
            }
            if (obj.optBoolean("failed", false)) {
              failMigration(obj.optString("reason", "system"))
              return@launch
            }
            done = obj.optInt("done", done)
            val elapsedSec = (System.nanoTime() - startNs) / 1_000_000_000.0
            val etaSec = if (done > 0) (initTotal - done) * (elapsedSec / done) else -1.0
            _uiState.update {
              it.copy(
                migration = it.migration.copy(doneCells = done, etaText = formatEta(etaSec))
              )
            }
            if (obj.optBoolean("complete", false)) break
          }
        }
      }

      _uiState.update { it.copy(migration = it.migration.copy(stageIndex = 2)) }
      while (true) {
        when (val r = api.migrateStep("mig_commit")) {
          is ApiResult.Error -> {
            _uiState.update { it.copy(stage = AppStage.LOGIN, authError = r.message) }
            return@launch
          }
          is ApiResult.Success -> {
            val obj = r.data
            if (obj.optBoolean("busy", false)) {
              if (++busyCount > 40) {
                failMigration("system")
                return@launch
              }
              delay(500)
              continue
            }
            if (obj.optBoolean("failed", false)) {
              failMigration(obj.optString("reason", "system"))
              return@launch
            }
            val elapsedSec = ((System.nanoTime() - startNs) / 1_000_000_00.0) / 10.0
            val finalCells = obj.optInt("cells", initTotal)
            _uiState.update {
              it.copy(
                migration =
                  it.migration.copy(
                    running = false,
                    completed = true,
                    totalCells = finalCells,
                    doneCells = finalCells,
                    elapsedSeconds = elapsedSec,
                  )
              )
            }
            return@launch
          }
        }
      }
    }
  }

  fun continueAfterMigration() {
    viewModelScope.launch {
      when (val res = api.fetchSession()) {
        is ApiResult.Success -> {
          if (res.data.authState == "authenticated") {
            handleAuthenticatedSession(res.data, tryAutoEnroll = true)
          } else {
            pendingPasswordForEnrollment = null
            _uiState.update { it.copy(stage = AppStage.LOGIN, session = res.data) }
          }
        }
        is ApiResult.Error -> {
          pendingPasswordForEnrollment = null
          _uiState.update { it.copy(stage = AppStage.LOGIN, authError = res.message) }
        }
      }
    }
  }

  private fun failMigration(reason: String) {
    val msg =
      when (reason) {
        "decrypt" -> "一部のデータを旧形式として読み取れませんでした。"
        "verify" -> "変換後の値が元の値と一致しなかったため、安全のため中止しました。"
        "conflict" -> "移行中にデータが変更されたため中止しました。"
        "empty" -> "必須データが空のセルがあります。管理者に連絡してください。"
        else -> "サーバ側の処理に失敗しました。"
      }
    _uiState.update { it.copy(migration = it.migration.copy(running = false, failedMessage = msg)) }
  }

  private fun formatEta(sec: Double): String {
    if (sec.isNaN() || sec.isInfinite() || sec < 0) return "残り時間を算出中…"
    if (sec < 1) return "まもなく完了"
    if (sec < 60) return "残り時間: ${kotlin.math.ceil(sec).toInt()} 秒"
    return "残り時間: ${kotlin.math.ceil(sec / 60).toInt()} 分"
  }

  private suspend fun handleAuthenticatedSession(session: SessionState, tryAutoEnroll: Boolean) {
    val serverTheme = session.theme
    if (serverTheme in listOf("light", "dark", "system")) {
      store.saveThemeMode(serverTheme)
    }

    val accKey = offlineRepo.accountKey(api.getBaseUrl(), session.username)
    startObservingAccountLocalData(accKey)

    if (tryAutoEnroll && enrollScreenLockAfterLogin && !pendingPasswordForEnrollment.isNullOrEmpty()) {
      val pw = pendingPasswordForEnrollment!!
      pendingPasswordForEnrollment = null
      val devName = buildDeviceLabel()
      when (val issued = api.issueDeviceSession(pw, devName, 180)) {
        is ApiResult.Success -> {
          store.saveDeviceSession(
            StoredDeviceSession(
              serverUrl = api.getBaseUrl(),
              username = session.username,
              deviceToken = issued.data.deviceToken,
              encKey = issued.data.encKey,
              deviceSessionId = issued.data.deviceSessionId,
              expiresAt = issued.data.expiresAt,
            )
          )
          emitSnackbar("次回から画面ロックでログインできるよう登録しました。")
        }
        is ApiResult.Error -> {
          emitSnackbar("画面ロック登録をスキップしました: ${issued.message}", isError = true)
        }
      }
    } else {
      pendingPasswordForEnrollment = null
    }

    val hasSaved = store.hasSavedDeviceSession()
    _uiState.update {
      it.copy(
        isBusy = false,
        isOffline = false,
        stage = AppStage.AUTHENTICATED,
        activeTab = MainTab.DASHBOARD,
        session = session,
        themeMode = if (serverTheme in listOf("light", "dark", "system")) serverTheme else it.themeMode,
        hasSavedDeviceSession = hasSaved,
        savedUsername = session.username,
        authError = null,
      )
    }
    session.flash?.let { emitSnackbar(it.message, isError = it.type == "error") }
    syncAndRefreshIfPossible(silentIfEmpty = true)
  }

  // ===== Logout =====

  fun logout(revokeThisDevice: Boolean) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      pendingPasswordForEnrollment = null
      sessionPasswordRam = null
      if (revokeThisDevice) {
        val saved = store.loadDeviceSession()
        if (saved != null && saved.deviceSessionId > 0) {
          api.revokeDeviceSession(saved.deviceSessionId)
        }
        store.clearDeviceSession()
      }
      api.logout()
      observerJob?.cancel()
      activeAccountKey = ""
      val savedAfter = if (revokeThisDevice) null else store.loadDeviceSession()
      val nextStage = if (savedAfter != null) AppStage.LOCK_SCREEN else AppStage.LOGIN
      _uiState.update {
        MainUiState(
          stage = nextStage,
          themeMode = it.themeMode,
          serverUrl = it.serverUrl,
          savedUsername = savedAfter?.username ?: "",
          hasSavedDeviceSession = savedAfter != null,
          shouldAutoPromptLock = false,
        )
      }
      emitSnackbar(
        if (revokeThisDevice) "端末連携を解除してログアウトしました。" else "ログアウトしました。"
      )
    }
  }

  // ===== Navigation, Manual Sync & Notifications =====

  fun selectTab(tab: MainTab, walletIdForDetail: Int? = null) {
    _uiState.update {
      it.copy(
        activeTab = tab,
        selectedWalletDetailId = walletIdForDetail ?: it.selectedWalletDetailId,
      )
    }
    when (tab) {
      MainTab.DASHBOARD -> loadDashboard()
      MainTab.TRANSACTIONS -> loadTransactions()
      MainTab.WALLETS -> loadWallets()
      MainTab.WALLET_DETAIL -> loadWalletDetail(walletIdForDetail ?: _uiState.value.selectedWalletDetailId)
      MainTab.CATEGORIES -> loadCategories()
      MainTab.SETTINGS -> loadSettings()
    }
  }

  fun refreshCurrentTab() {
    viewModelScope.launch {
      if (checkNetworkConnected()) {
        syncAndRefreshIfPossible(silentIfEmpty = false)
      } else {
        _uiState.update { it.copy(isOffline = true) }
        selectTab(_uiState.value.activeTab, _uiState.value.selectedWalletDetailId)
        emitSnackbar("オフラインのため端末内の最新キャッシュを表示しました。")
      }
    }
  }

  suspend fun syncAndRefreshIfPossible(silentIfEmpty: Boolean) {
    val accKey = currentAccountKey()
    if (accKey.isBlank() || _uiState.value.stage != AppStage.AUTHENTICATED) {
      selectTab(_uiState.value.activeTab, _uiState.value.selectedWalletDetailId)
      return
    }
    _uiState.update { it.copy(isSyncing = true) }
    val summary = offlineRepo.syncPendingMutations(accKey, api)
    val nowOffline = summary.networkError || !checkNetworkConnected()
    _uiState.update {
      it.copy(
        isSyncing = false,
        isOffline = nowOffline,
        lastSyncAtMillis = if (!nowOffline) System.currentTimeMillis() else it.lastSyncAtMillis,
      )
    }
    if (summary.conflictCount > 0) {
      emitSnackbar("同期競合が ${summary.conflictCount}件 見つかりました。通知アイコンから確認できます。", isError = true)
    } else if (summary.syncedCount > 0) {
      emitSnackbar("オフライン変更 ${summary.syncedCount}件 をサーバーへ同期しました。")
    } else if (!silentIfEmpty && !nowOffline) {
      emitSnackbar("最新データを読み込みました。")
    }
    selectTab(_uiState.value.activeTab, _uiState.value.selectedWalletDetailId)
  }

  fun openNotificationsSheet() {
    _uiState.update { it.copy(showNotificationsSheet = true) }
  }

  fun dismissNotificationsSheet() {
    _uiState.update { it.copy(showNotificationsSheet = false) }
  }

  fun markNotificationRead(id: Long) {
    viewModelScope.launch { offlineRepo.markNotificationRead(id) }
  }

  fun markAllNotificationsRead() {
    viewModelScope.launch { offlineRepo.markAllNotificationsRead(currentAccountKey()) }
  }

  fun clearNotifications() {
    viewModelScope.launch { offlineRepo.clearNotifications(currentAccountKey()) }
  }

  fun openConflictForNotification(notification: AppNotificationEntity) {
    viewModelScope.launch {
      offlineRepo.markNotificationRead(notification.id)
      val mutId = notification.relatedMutationId ?: return@launch
      val mut = _uiState.value.conflicts.firstOrNull { it.id == mutId }
      if (mut != null) {
        _uiState.update { it.copy(showNotificationsSheet = false, activeConflict = mut) }
      } else {
        emitSnackbar("この競合はすでに解決済みです。")
      }
    }
  }

  fun openConflictDialog(mut: PendingMutationEntity) {
    _uiState.update { it.copy(showNotificationsSheet = false, activeConflict = mut) }
  }

  fun dismissConflictDialog() {
    _uiState.update { it.copy(activeConflict = null) }
  }

  fun resolveConflict(mutationId: Long, resolution: ConflictResolution) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      val res = offlineRepo.resolveConflict(currentAccountKey(), mutationId, resolution, api)
      res
        .onSuccess { msg ->
          _uiState.update { it.copy(activeConflict = null, isBusy = false) }
          emitSnackbar(msg)
          refreshCurrentTab()
        }
        .onFailure { err ->
          _uiState.update { it.copy(isBusy = false) }
          emitSnackbar(err.message ?: "競合の解決に失敗しました。", isError = true)
        }
    }
  }

  // ===== Dashboard =====

  fun loadDashboard(
    view: String = _uiState.value.dashboardView,
    year: Int? = _uiState.value.dashboardYear,
    month: Int? = _uiState.value.dashboardMonth,
  ) {
    viewModelScope.launch {
      val accKey = currentAccountKey()
      val cal = Calendar.getInstance()
      val effYear = year ?: cal.get(Calendar.YEAR)
      val effMonth = month ?: (cal.get(Calendar.MONTH) + 1)
      _uiState.update {
        it.copy(isBusy = true, dashboardView = view, dashboardYear = year, dashboardMonth = month)
      }

      if (!checkNetworkConnected()) {
        val offlineDash = offlineRepo.loadOfflineDashboard(accKey, view, effYear, effMonth)
        _uiState.update { it.copy(isBusy = false, isOffline = true, dashboard = offlineDash) }
        return@launch
      }

      when (val res = api.getDashboard(view, year, month)) {
        is ApiResult.Success -> {
          offlineRepo.cacheDashboard(accKey, res.data)
          val hasPending = offlineRepo.loadOfflineDashboard(accKey, view, res.data.year, res.data.month)
          val display =
            if (_uiState.value.pendingSyncCount > 0 && hasPending != null) hasPending else res.data
          _uiState.update {
            it.copy(
              isBusy = false,
              isOffline = false,
              lastSyncAtMillis = System.currentTimeMillis(),
              dashboard = display,
              dashboardView = res.data.view,
              dashboardYear = res.data.year,
              dashboardMonth = res.data.month,
            )
          }
        }
        is ApiResult.Error -> {
          if (res.statusCode == 0) {
            val offlineDash = offlineRepo.loadOfflineDashboard(accKey, view, effYear, effMonth)
            _uiState.update { it.copy(isBusy = false, isOffline = true, dashboard = offlineDash) }
            if (offlineDash == null) emitSnackbar(res.message, isError = true)
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  // ===== Transactions =====

  fun loadTransactions(
    year: Int? = _uiState.value.txYear,
    month: Int? = _uiState.value.txMonth,
  ) {
    viewModelScope.launch {
      val accKey = currentAccountKey()
      val cal = Calendar.getInstance()
      val effYear = year ?: cal.get(Calendar.YEAR)
      val effMonth = month ?: (cal.get(Calendar.MONTH) + 1)
      _uiState.update { it.copy(isBusy = true, txYear = year, txMonth = month) }

      if (!checkNetworkConnected()) {
        val offlineTx = offlineRepo.loadOfflineTransactions(accKey, effYear, effMonth)
        _uiState.update {
          it.copy(
            isBusy = false,
            isOffline = true,
            transactions = offlineTx,
            txYear = effYear,
            txMonth = effMonth,
          )
        }
        return@launch
      }

      when (val res = api.getTransactions(year, month)) {
        is ApiResult.Success -> {
          offlineRepo.cacheTransactions(accKey, res.data)
          // Merge with any remaining local pending/conflicted items
          val merged =
            if (_uiState.value.pendingSyncCount > 0 || _uiState.value.conflictCount > 0) {
              offlineRepo.loadOfflineTransactions(accKey, res.data.year, res.data.month) ?: res.data
            } else {
              res.data
            }
          _uiState.update {
            it.copy(
              isBusy = false,
              isOffline = false,
              lastSyncAtMillis = System.currentTimeMillis(),
              transactions = merged,
              txYear = res.data.year,
              txMonth = res.data.month,
            )
          }
        }
        is ApiResult.Error -> {
          if (res.statusCode == 0) {
            val offlineTx = offlineRepo.loadOfflineTransactions(accKey, effYear, effMonth)
            _uiState.update {
              it.copy(
                isBusy = false,
                isOffline = true,
                transactions = offlineTx,
                txYear = effYear,
                txMonth = effMonth,
              )
            }
            if (offlineTx == null) emitSnackbar(res.message, isError = true)
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun addTransaction(
    type: String,
    date: String,
    amount: String,
    walletId: Int,
    categoryId: Int,
    description: String,
    notes: String,
    year: Int,
    month: Int,
    navigateToTransactions: Boolean = false,
  ) {
    viewModelScope.launch {
      val accKey = currentAccountKey()
      val amountLong = amount.toLongOrNull() ?: 0L
      // オンライン送信で使ったキーと同一のものをオフラインキューにも引き継ぎ、再送時の二重登録を防ぐ
      val idempotencyKey = UUID.randomUUID().toString()
      _uiState.update { it.copy(isBusy = true) }

      if (!checkNetworkConnected()) {
        offlineRepo.queueAddTransaction(
          accountKey = accKey,
          type = type,
          date = date,
          amountLong = amountLong,
          walletId = walletId,
          categoryId = categoryId,
          description = description,
          notes = notes,
          idempotencyKey = idempotencyKey,
        )
        _uiState.update { it.copy(isBusy = false, isOffline = true) }
        emitSnackbar("オフラインで保存しました（オンライン復帰時に自動同期します）。")
        if (navigateToTransactions) {
          _uiState.update { it.copy(activeTab = MainTab.TRANSACTIONS, txYear = year, txMonth = month) }
          loadTransactions(year, month)
        } else {
          refreshCurrentTab()
        }
        return@launch
      }

      when (
        val res =
          api.addTransaction(
            type,
            date,
            amount,
            walletId,
            categoryId,
            description,
            notes,
            year,
            month,
            idempotencyKey = idempotencyKey,
          )
      ) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          if (navigateToTransactions) {
            _uiState.update { it.copy(activeTab = MainTab.TRANSACTIONS, txYear = year, txMonth = month) }
            loadTransactions(year, month)
          } else {
            refreshCurrentTab()
          }
        }
        is ApiResult.Error -> {
          if (res.statusCode == 0) {
            offlineRepo.queueAddTransaction(
              accountKey = accKey,
              type = type,
              date = date,
              amountLong = amountLong,
              walletId = walletId,
              categoryId = categoryId,
              description = description,
              notes = notes,
              idempotencyKey = idempotencyKey,
            )
            _uiState.update { it.copy(isBusy = false, isOffline = true) }
            emitSnackbar("オフライン保存に切り替えました（オンライン復帰時に自動同期します）。")
            if (navigateToTransactions) {
              _uiState.update { it.copy(activeTab = MainTab.TRANSACTIONS, txYear = year, txMonth = month) }
              loadTransactions(year, month)
            } else {
              refreshCurrentTab()
            }
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun editTransaction(
    original: TransactionItem,
    type: String,
    date: String,
    amount: String,
    walletId: Int,
    categoryId: Int,
    description: String,
    notes: String,
    year: Int,
    month: Int,
  ) {
    viewModelScope.launch {
      val accKey = currentAccountKey()
      val amountLong = amount.toLongOrNull() ?: original.amount
      _uiState.update { it.copy(isBusy = true) }

      if (!checkNetworkConnected() || original.id < 0) {
        offlineRepo.queueEditTransaction(
          accountKey = accKey,
          original = original,
          type = type,
          date = date,
          amountLong = amountLong,
          walletId = walletId,
          categoryId = categoryId,
          description = description,
          notes = notes,
        )
        _uiState.update { it.copy(isBusy = false, isOffline = !checkNetworkConnected()) }
        emitSnackbar(
          if (original.id < 0) "同期待ち取引を更新しました。"
          else "オフラインで編集を保存しました（オンライン復帰時に同期・競合チェックします）。"
        )
        loadTransactions(year, month)
        return@launch
      }

      when (
        val res =
          api.editTransaction(
            original.id,
            type,
            date,
            amount,
            walletId,
            categoryId,
            description,
            notes,
            year,
            month,
          )
      ) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadTransactions(year, month)
        }
        is ApiResult.Error -> {
          if (res.statusCode == 0) {
            offlineRepo.queueEditTransaction(
              accountKey = accKey,
              original = original,
              type = type,
              date = date,
              amountLong = amountLong,
              walletId = walletId,
              categoryId = categoryId,
              description = description,
              notes = notes,
            )
            _uiState.update { it.copy(isBusy = false, isOffline = true) }
            emitSnackbar("オフラインで編集を保存しました（オンライン復帰時に同期・競合チェックします）。")
            loadTransactions(year, month)
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun deleteTransaction(item: TransactionItem, year: Int, month: Int) {
    viewModelScope.launch {
      val accKey = currentAccountKey()
      _uiState.update { it.copy(isBusy = true) }

      if (!checkNetworkConnected() || item.id < 0) {
        offlineRepo.queueDeleteTransaction(accKey, item)
        _uiState.update { it.copy(isBusy = false, isOffline = !checkNetworkConnected()) }
        emitSnackbar("オフラインで削除を保存しました。")
        loadTransactions(year, month)
        return@launch
      }

      when (val res = api.deleteTransaction(item.id, year, month)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadTransactions(year, month)
        }
        is ApiResult.Error -> {
          if (res.statusCode == 0) {
            offlineRepo.queueDeleteTransaction(accKey, item)
            _uiState.update { it.copy(isBusy = false, isOffline = true) }
            emitSnackbar("オフラインで削除を保存しました（オンライン復帰時に同期します）。")
            loadTransactions(year, month)
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  // ===== Wallets, Wallet Detail & Transportation IC Card Integration =====

  fun loadWallets(confirmDeleteId: Int = 0) {
    viewModelScope.launch {
      val accKey = currentAccountKey()
      _uiState.update { it.copy(isBusy = true) }

      if (!checkNetworkConnected()) {
        val offline =
          offlineRepo.loadOfflineWallets(accKey, _uiState.value.session.has2fa, _uiState.value.session.hasPasskey)
        _uiState.update { it.copy(isBusy = false, isOffline = true, wallets = offline) }
        return@launch
      }

      when (val res = api.getWallets(confirmDeleteId)) {
        is ApiResult.Success -> {
          offlineRepo.cacheWallets(accKey, res.data.wallets)
          val display =
            if (_uiState.value.pendingSyncCount > 0) {
              offlineRepo.loadOfflineWallets(accKey, res.data.has2fa, res.data.hasPasskey) ?: res.data
            } else {
              res.data
            }
          _uiState.update {
            it.copy(
              isBusy = false,
              isOffline = false,
              lastSyncAtMillis = System.currentTimeMillis(),
              wallets = display,
            )
          }
        }
        is ApiResult.Error -> {
          if (res.statusCode == 0) {
            val offline =
              offlineRepo.loadOfflineWallets(
                accKey,
                _uiState.value.session.has2fa,
                _uiState.value.session.hasPasskey,
              )
            _uiState.update { it.copy(isBusy = false, isOffline = true, wallets = offline) }
            if (offline == null) emitSnackbar(res.message, isError = true)
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun loadWalletDetail(walletId: Int? = null) {
    viewModelScope.launch {
      val accKey = currentAccountKey()
      _uiState.update { it.copy(isBusy = true, selectedWalletDetailId = walletId) }

      if (!checkNetworkConnected()) {
        val offline = offlineRepo.loadOfflineWalletDetail(accKey, walletId)
        _uiState.update {
          it.copy(
            isBusy = false,
            isOffline = true,
            walletDetail = offline,
            selectedWalletDetailId = offline?.walletId ?: walletId,
          )
        }
        return@launch
      }

      when (val res = api.getWalletDetail(walletId)) {
        is ApiResult.Success -> {
          offlineRepo.cacheWalletDetail(accKey, res.data)
          _uiState.update {
            it.copy(
              isBusy = false,
              isOffline = false,
              lastSyncAtMillis = System.currentTimeMillis(),
              walletDetail = res.data,
              selectedWalletDetailId = res.data.walletId,
            )
          }
        }
        is ApiResult.Error -> {
          if (res.statusCode == 0) {
            val offline = offlineRepo.loadOfflineWalletDetail(accKey, walletId)
            _uiState.update {
              it.copy(
                isBusy = false,
                isOffline = true,
                walletDetail = offline,
                selectedWalletDetailId = offline?.walletId ?: walletId,
              )
            }
            if (offline == null) emitSnackbar(res.message, isError = true)
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun addWallet(type: String, name: String, giftNumber: String) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.addWallet(type, name, giftNumber)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadWallets()
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun editWallet(id: Int, name: String, giftNumber: String) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.editWallet(id, name, giftNumber)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadWallets()
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun toggleWallet(id: Int, nextActive: Boolean) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.toggleWallet(id, nextActive)) {
        is ApiResult.Success -> loadWallets()
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun requestDeleteWalletReauth(walletId: Int, walletName: String) {
    openReauthPrompt(
      purpose = "delete_wallet",
      title = "ウォレット削除の認証",
      description = "「${walletName}」を削除するために認証してください。",
      extra = walletId.toString(),
    )
  }

  fun deleteWalletConfirmed(walletId: Int, confirmText: String) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.deleteWalletConfirmed(walletId, confirmText)) {
        is ApiResult.Success -> {
          offlineRepo.unlinkIcByWallet(currentAccountKey(), walletId)
          emitSnackbar(res.data)
          loadWallets(0)
        }
        is ApiResult.Error -> {
          emitSnackbar(res.message, isError = true)
          loadWallets(res.confirmDeleteWalletId)
        }
      }
    }
  }

  fun cancelWalletDelete() {
    viewModelScope.launch {
      api.cancelWalletDelete()
      loadWallets(0)
    }
  }

  // ===== NFC FeliCa Transportation IC Card Flow =====

  fun setIcLinkTargetWallet(walletId: Int?) {
    _uiState.update { it.copy(icLinkTargetWalletId = walletId) }
  }

  fun dismissScannedIcPrompt() {
    _uiState.update { it.copy(scannedIcForPrompt = null, icLinkTargetWalletId = null) }
  }

  fun onNfcCardScanned(scan: FelicaCardScanResult) {
    if (_uiState.value.stage != AppStage.AUTHENTICATED) {
      emitSnackbar("交通系ICを読み取りました（残高 ¥${scan.currentBalance}）。ログイン後に取り込めます。")
      return
    }
    viewModelScope.launch {
      val accKey = currentAccountKey()
      // Ensure categories & wallets are populated for pickers
      if (_uiState.value.categories.isEmpty()) {
        val catsRes = api.getCategories()
        if (catsRes is ApiResult.Success) offlineRepo.cacheCategories(accKey, catsRes.data)
        val cats = offlineRepo.loadOfflineCategories(accKey)
        if (cats.isNotEmpty()) _uiState.update { it.copy(categories = cats) }
      }
      if (_uiState.value.wallets == null) {
        val wRes = api.getWallets()
        if (wRes is ApiResult.Success) offlineRepo.cacheWallets(accKey, wRes.data.wallets)
      }

      val targetWalletOverride = _uiState.value.icLinkTargetWalletId
      val existingLink = offlineRepo.getIcLinkByIdm(accKey, scan.idmHex)

      // If user specifically opened "Link Card" for a wallet, always show setup/confirm sheet
      if (targetWalletOverride != null || existingLink == null) {
        _uiState.update { it.copy(scannedIcForPrompt = scan) }
      } else {
        // Already linked card tapped anywhere -> auto-sync new rides & charges!
        _uiState.update { it.copy(isBusy = true) }
        val walletList =
          _uiState.value.wallets?.wallets
            ?: offlineRepo.loadOfflineWallets(accKey, false, false)?.wallets
            ?: emptyList()
        val wName = walletList.firstOrNull { it.id == existingLink.walletId }?.name ?: existingLink.cardLabel
        val summary =
          offlineRepo.syncLinkedIcCard(
            accountKey = accKey,
            link = existingLink,
            walletName = wName,
            scan = scan,
            isOnline = checkNetworkConnected(),
            api = api,
          )
        _uiState.update { it.copy(isBusy = false) }
        val msg =
          if (summary.importedCount > 0) {
            "${existingLink.cardLabel}: 新規履歴 ${summary.importedCount}件を自動追加（残高 ¥${summary.cardBalance}）"
          } else {
            "${existingLink.cardLabel}: 新規履歴はありません（カード残高 ¥${summary.cardBalance}）"
          }
        emitSnackbar(msg)
        refreshCurrentTab()
      }
    }
  }

  fun linkExistingPrepaidWalletToIc(
    walletId: Int,
    scan: FelicaCardScanResult,
    cardLabel: String,
    expenseCategoryId: Int,
    incomeCategoryId: Int,
    startMode: IcHistoryStartMode,
    fromDateIso: String?,
    diffMode: IcBalanceDiffMode,
  ) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true, scannedIcForPrompt = null, icLinkTargetWalletId = null) }
      val accKey = currentAccountKey()
      val walletsList =
        _uiState.value.wallets?.wallets
          ?: offlineRepo.loadOfflineWallets(accKey, false, false)?.wallets
          ?: emptyList()
      val wallet = walletsList.firstOrNull { it.id == walletId }
      val summary =
        offlineRepo.linkAndImportIcCard(
          accountKey = accKey,
          walletId = walletId,
          walletName = wallet?.name ?: cardLabel,
          existingWalletBalance = wallet?.balance ?: 0L,
          scan = scan,
          cardLabel = cardLabel,
          expenseCategoryId = expenseCategoryId,
          incomeCategoryId = incomeCategoryId,
          startMode = startMode,
          fromDateIso = fromDateIso,
          diffMode = diffMode,
          isOnline = checkNetworkConnected(),
          api = api,
        )
      _uiState.update { it.copy(isBusy = false) }
      emitSnackbar(
        "「${summary.walletName}」とICカードを連携し、履歴${summary.importedCount}件を取り込みました。"
      )
      refreshCurrentTab()
    }
  }

  fun createPrepaidWalletWithIc(
    walletName: String,
    scan: FelicaCardScanResult,
    cardLabel: String,
    expenseCategoryId: Int,
    incomeCategoryId: Int,
    startMode: IcHistoryStartMode,
    fromDateIso: String?,
    diffMode: IcBalanceDiffMode,
  ) {
    viewModelScope.launch {
      if (!checkNetworkConnected()) {
        emitSnackbar("新規ウォレット作成にはインターネット接続が必要です。作成後にICカードを連携してください。", isError = true)
        return@launch
      }
      _uiState.update { it.copy(isBusy = true, scannedIcForPrompt = null, icLinkTargetWalletId = null) }
      when (val addRes = api.addWallet("prepaid", walletName.trim(), "")) {
        is ApiResult.Error -> {
          handleApiError(addRes)
          return@launch
        }
        is ApiResult.Success -> {
          when (val listRes = api.getWallets()) {
            is ApiResult.Error -> handleApiError(listRes)
            is ApiResult.Success -> {
              val accKey = currentAccountKey()
              offlineRepo.cacheWallets(accKey, listRes.data.wallets)
              val created =
                listRes.data.wallets
                  .filter { it.type == "prepaid" && it.name == walletName.trim() }
                  .maxByOrNull { it.id }
                  ?: listRes.data.wallets.filter { it.type == "prepaid" }.maxByOrNull { it.id }

              if (created == null) {
                _uiState.update { it.copy(isBusy = false, wallets = listRes.data) }
                emitSnackbar("作成したウォレットが見つかりませんでした。", isError = true)
                return@launch
              }

              val summary =
                offlineRepo.linkAndImportIcCard(
                  accountKey = accKey,
                  walletId = created.id,
                  walletName = created.name,
                  existingWalletBalance = 0L,
                  scan = scan,
                  cardLabel = cardLabel,
                  expenseCategoryId = expenseCategoryId,
                  incomeCategoryId = incomeCategoryId,
                  startMode = startMode,
                  fromDateIso = fromDateIso,
                  diffMode = diffMode,
                  isOnline = true,
                  api = api,
                )
              _uiState.update { it.copy(isBusy = false) }
              emitSnackbar(
                "プリペイド「${summary.walletName}」を作成し、IC履歴${summary.importedCount}件を取り込みました。"
              )
              loadWallets()
            }
          }
        }
      }
    }
  }

  fun unlinkIcFromWallet(walletId: Int) {
    viewModelScope.launch {
      offlineRepo.unlinkIcByWallet(currentAccountKey(), walletId)
      emitSnackbar("交通系ICカードの連携を解除しました。")
    }
  }

  // ===== Categories =====

  fun loadCategories() {
    viewModelScope.launch {
      val accKey = currentAccountKey()
      _uiState.update { it.copy(isBusy = true) }

      if (!checkNetworkConnected()) {
        val offline = offlineRepo.loadOfflineCategories(accKey)
        _uiState.update { it.copy(isBusy = false, isOffline = true, categories = offline) }
        return@launch
      }

      when (val res = api.getCategories()) {
        is ApiResult.Success -> {
          offlineRepo.cacheCategories(accKey, res.data)
          _uiState.update {
            it.copy(
              isBusy = false,
              isOffline = false,
              lastSyncAtMillis = System.currentTimeMillis(),
              categories = res.data,
            )
          }
        }
        is ApiResult.Error -> {
          if (res.statusCode == 0) {
            val offline = offlineRepo.loadOfflineCategories(accKey)
            _uiState.update { it.copy(isBusy = false, isOffline = true, categories = offline) }
            if (offline.isEmpty()) emitSnackbar(res.message, isError = true)
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun addCategory(type: String, name: String) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.addCategory(type, name)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadCategories()
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun editCategory(id: Int, type: String, name: String) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.editCategory(id, type, name)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadCategories()
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun deleteCategory(id: Int) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.deleteCategory(id)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadCategories()
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  // ===== Settings & Security (Passkey + Passwordless Trusted Device) =====

  fun loadSettings(
    totp: String = _uiState.value.settingsTotpParam,
    k: String = _uiState.value.settingsKParam,
    reauthDone: String = _uiState.value.settingsReauthDone,
  ) {
    viewModelScope.launch {
      _uiState.update {
        it.copy(
          isBusy = true,
          settingsTotpParam = totp,
          settingsKParam = k,
          settingsReauthDone = reauthDone,
        )
      }
      if (!checkNetworkConnected()) {
        _uiState.update { it.copy(isBusy = false, isOffline = true) }
        return@launch
      }
      when (val res = api.getSettings(totp, k, reauthDone)) {
        is ApiResult.Success -> {
          val data = res.data
          val dsRes = api.getDeviceSessions()
          val devices = (dsRes as? ApiResult.Success)?.data ?: _uiState.value.deviceSessions
          val sessRes = api.fetchSession()
          val latestSess = (sessRes as? ApiResult.Success)?.data
          val hasSaved = store.hasSavedDeviceSession()
          _uiState.update {
            it.copy(
              isBusy = false,
              isOffline = false,
              lastSyncAtMillis = System.currentTimeMillis(),
              settings = data,
              deviceSessions = devices,
              hasSavedDeviceSession = hasSaved,
              session =
                (latestSess ?: it.session).copy(
                  has2fa = data.has2fa,
                  hasPasskey = data.hasPasskey,
                  totpError = data.totpBroken,
                  rpId = data.rpId.ifBlank { it.session.rpId },
                  requireUv = data.requireUv,
                ),
            )
          }
        }
        is ApiResult.Error -> {
          if (res.statusCode == 0) {
            _uiState.update { it.copy(isBusy = false, isOffline = true) }
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun clearSettingsTransientParams() {
    loadSettings(totp = "", k = "", reauthDone = "")
  }

  fun saveTheme(theme: String) {
    viewModelScope.launch {
      store.saveThemeMode(theme)
      _uiState.update { it.copy(themeMode = theme) }
      when (val res = api.saveTheme(theme)) {
        is ApiResult.Success -> emitSnackbar("テーマを保存しました。")
        is ApiResult.Error -> emitSnackbar(res.message, isError = true)
      }
    }
  }

  fun enrollDeviceSessionFromSettings(currentPassword: String) {
    viewModelScope.launch {
      cacheSessionPasswordInRam(currentPassword)
      _uiState.update { it.copy(isBusy = true) }
      val devName = buildDeviceLabel()
      when (val res = api.issueDeviceSession(currentPassword, devName, 180)) {
        is ApiResult.Success -> {
          val username = _uiState.value.session.username
          store.saveDeviceSession(
            StoredDeviceSession(
              serverUrl = api.getBaseUrl(),
              username = username,
              deviceToken = res.data.deviceToken,
              encKey = res.data.encKey,
              deviceSessionId = res.data.deviceSessionId,
              expiresAt = res.data.expiresAt,
            )
          )
          _uiState.update { it.copy(hasSavedDeviceSession = true) }
          emitSnackbar("この端末を登録しました。次回から画面ロックでログインできます。")
          loadSettings()
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun revokeDeviceSession(deviceSessionId: Int) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      val saved = store.loadDeviceSession()
      when (val res = api.revokeDeviceSession(deviceSessionId)) {
        is ApiResult.Success -> {
          if (saved != null && saved.deviceSessionId == deviceSessionId) {
            store.clearDeviceSession()
          }
          emitSnackbar(res.data)
          loadSettings()
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun revokeAllDeviceSessions(currentPassword: String) {
    viewModelScope.launch {
      cacheSessionPasswordInRam(currentPassword)
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.revokeAllDeviceSessions(currentPassword)) {
        is ApiResult.Success -> {
          store.clearDeviceSession()
          emitSnackbar(res.data)
          loadSettings()
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun registerPasskey(credentialJson: String, deviceName: String, currentPassword: String) {
    viewModelScope.launch {
      cacheSessionPasswordInRam(currentPassword)
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.registerPasskey(credentialJson, deviceName, currentPassword)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadSettings(totp = "", k = "", reauthDone = "")
        }
        is ApiResult.Error -> {
          if (res.requireReauth) {
            _uiState.update { it.copy(isBusy = false) }
            openReauthPrompt(
              purpose = "settings_change",
              title = "パスキー登録の認証",
              description = res.message,
            )
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun registerTrustedDevice(deviceName: String, currentPassword: String) {
    viewModelScope.launch {
      cacheSessionPasswordInRam(currentPassword)
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.registerTrustedDevice(deviceName, currentPassword)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadSettings(totp = "", k = "", reauthDone = "")
        }
        is ApiResult.Error -> {
          if (res.requireReauth) {
            _uiState.update { it.copy(isBusy = false) }
            openReauthPrompt(
              purpose = "settings_change",
              title = "信頼済みデバイス登録の認証",
              description = res.message,
              followUpAction = { registerTrustedDevice(deviceName, currentPassword) },
            )
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun saveTrustedDeviceEnabled(currentPassword: String, enabled: Boolean) {
    viewModelScope.launch {
      cacheSessionPasswordInRam(currentPassword)
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.saveTrustedDeviceEnabled(currentPassword, enabled)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadSettings(totp = "", k = "", reauthDone = "")
        }
        is ApiResult.Error -> {
          if (res.requireReauth) {
            _uiState.update { it.copy(isBusy = false) }
            openReauthPrompt(
              purpose = "settings_change",
              title = "設定変更の認証",
              description = res.message,
              followUpAction = { saveTrustedDeviceEnabled(currentPassword, enabled) },
            )
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun deleteTrustedDevice(id: Int) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.deleteTrustedDevice(id)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadSettings(totp = "", k = "", reauthDone = "")
        }
        is ApiResult.Error -> {
          if (res.requireReauth) {
            _uiState.update { it.copy(isBusy = false) }
            openReauthPrompt(
              purpose = "settings_change",
              title = "信頼済みデバイス削除の認証",
              description = res.message,
              followUpAction = { deleteTrustedDevice(id) },
            )
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun setupTotp(currentPassword: String) {
    viewModelScope.launch {
      if (currentPassword.isNotEmpty()) cacheSessionPasswordInRam(currentPassword)
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.setupTotp(currentPassword)) {
        is ApiResult.Success -> loadSettings(totp = "setup", k = "", reauthDone = "")
        is ApiResult.Error -> {
          if (res.requireReauth) {
            _uiState.update { it.copy(isBusy = false) }
            openReauthPrompt(
              purpose = res.reauthPurpose.ifEmpty { "settings_change" },
              title = "設定変更の認証",
              description = res.message,
              followUpAction = { setupTotp("") },
            )
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun cancelTotpSetup() {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.cancelTotpSetup()) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadSettings(totp = "", k = "", reauthDone = "")
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun verifyTotpSetup(code: String) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.verifyTotp(code)) {
        is ApiResult.Success -> {
          emitSnackbar("2段階認証が有効になりました。")
          loadSettings(totp = "backup", k = res.data, reauthDone = "")
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun disableTotp() {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.disableTotp()) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadSettings(totp = "", k = "", reauthDone = "")
        }
        is ApiResult.Error -> {
          if (res.requireReauth) {
            _uiState.update { it.copy(isBusy = false) }
            openReauthPrompt(
              purpose = "settings_change",
              title = "TOTP無効化の認証",
              description = "TOTP（認証アプリ）を無効にするために認証してください。",
              followUpAction = { disableTotp() },
            )
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun regenerateBackupCodes() {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.regenerateBackupCodes()) {
        is ApiResult.Success -> {
          emitSnackbar("バックアップコードを再生成しました。")
          loadSettings(totp = "backup", k = res.data, reauthDone = "")
        }
        is ApiResult.Error -> {
          if (res.requireReauth) {
            _uiState.update { it.copy(isBusy = false) }
            openReauthPrompt(
              purpose = "settings_change",
              title = "バックアップコード再生成の認証",
              description = "バックアップコードを再生成するために認証してください。",
              followUpAction = { regenerateBackupCodes() },
            )
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun deletePasskey(id: Int) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.deletePasskey(id)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadSettings(totp = "", k = "", reauthDone = "")
        }
        is ApiResult.Error -> {
          if (res.requireReauth) {
            _uiState.update { it.copy(isBusy = false) }
            openReauthPrompt(
              purpose = "settings_change",
              title = "パスキー削除の認証",
              description = "パスキーを削除するために認証してください。",
              followUpAction = { deletePasskey(id) },
            )
          } else {
            handleApiError(res)
          }
        }
      }
    }
  }

  fun changePassword(curPw: String, newPw: String, confirmPw: String) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.changePassword(curPw, newPw, confirmPw)) {
        is ApiResult.Success -> {
          store.clearDeviceSession()
          sessionPasswordRam = newPw
          _uiState.update { it.copy(hasSavedDeviceSession = false, hasSessionPasswordInRam = true) }
          emitSnackbar("パスワードを変更しました。画面ロック用端末連携も再登録できます。")
          loadSettings(totp = "", k = "", reauthDone = "")
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun deleteAllData(confirmText: String) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.deleteAllConfirmed(confirmText)) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadSettings(totp = "", k = "", reauthDone = "")
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun uploadImportCsv(filename: String, bytes: ByteArray) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.uploadImportCsv(filename, bytes)) {
        is ApiResult.Success -> {
          emitSnackbar("CSVをアップロードしました。内容を確認してインポートを実行してください。")
          loadSettings(totp = "", k = "", reauthDone = "import")
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun execImportCsv() {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.execImportCsv()) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadSettings(totp = "", k = "", reauthDone = "")
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun cancelImport() {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.cancelImport()) {
        is ApiResult.Success -> {
          emitSnackbar(res.data)
          loadSettings(totp = "", k = "", reauthDone = "")
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  fun downloadBackupFile(action: String, fallbackName: String) {
    viewModelScope.launch {
      _uiState.update { it.copy(isBusy = true) }
      when (val res = api.downloadFile(action, fallbackName)) {
        is ApiResult.Success -> {
          _uiState.update { it.copy(isBusy = false) }
          _events.tryEmit(UiEvent.RequestSaveFile(res.data))
        }
        is ApiResult.Error -> handleApiError(res)
      }
    }
  }

  // ===== Common Reauth Dialog (Passkey + TOTP) =====

  fun openReauthPrompt(
    purpose: String,
    title: String,
    description: String,
    extra: String = "",
    exportWalletId: String = "",
    exportPeriodFrom: String = "",
    exportPeriodTo: String = "",
    followUpAction: (suspend () -> Unit)? = null,
  ) {
    viewModelScope.launch {
      // Refresh session to make sure reauth_challenge & passkey_ids are fresh
      if (checkNetworkConnected()) {
        val sess = api.fetchSession()
        if (sess is ApiResult.Success) {
          _uiState.update { it.copy(session = sess.data) }
        }
      }
      _uiState.update {
        it.copy(
          reauthPrompt =
            ReauthPromptState(
              purpose = purpose,
              title = title,
              description = description,
              extra = extra,
              exportWalletId = exportWalletId,
              exportPeriodFrom = exportPeriodFrom,
              exportPeriodTo = exportPeriodTo,
              followUpAction = followUpAction,
            ),
          reauthError = null,
          reauthBusy = false,
        )
      }
    }
  }

  fun dismissReauthPrompt() {
    _uiState.update { it.copy(reauthPrompt = null, reauthError = null, reauthBusy = false) }
  }

  fun submitReauthTotp(code: String) {
    val prompt = _uiState.value.reauthPrompt ?: return
    viewModelScope.launch {
      _uiState.update { it.copy(reauthBusy = true, reauthError = null) }
      handleReauthApiResult(
        prompt,
        api.reauthTotpVerify(
          purpose = prompt.purpose,
          codeInput = code,
          extra = prompt.extra,
          exportWalletId = prompt.exportWalletId,
          exportPeriodFrom = prompt.exportPeriodFrom,
          exportPeriodTo = prompt.exportPeriodTo,
        ),
      )
    }
  }

  fun submitReauthPasskey(credentialJson: String) {
    val prompt = _uiState.value.reauthPrompt ?: return
    viewModelScope.launch {
      _uiState.update { it.copy(reauthBusy = true, reauthError = null) }
      handleReauthApiResult(
        prompt,
        api.reauthPasskeyVerify(
          purpose = prompt.purpose,
          credentialJson = credentialJson,
          extra = prompt.extra,
          exportWalletId = prompt.exportWalletId,
          exportPeriodFrom = prompt.exportPeriodFrom,
          exportPeriodTo = prompt.exportPeriodTo,
        ),
      )
    }
  }

  private suspend fun handleReauthApiResult(
    prompt: ReauthPromptState,
    res: ApiResult<com.example.data.model.ReauthSuccessResult>,
  ) {
    when (res) {
      is ApiResult.Success -> {
        val r = res.data
        _uiState.update { it.copy(reauthPrompt = null, reauthBusy = false, reauthError = null) }
        if (r.download != null) {
          _events.tryEmit(UiEvent.RequestSaveFile(r.download))
          emitSnackbar("エクスポートファイルの準備ができました。")
        } else if (prompt.followUpAction != null) {
          prompt.followUpAction.invoke()
        } else if (r.confirmDeleteWalletId > 0) {
          _uiState.update { it.copy(activeTab = MainTab.WALLETS) }
          loadWallets(r.confirmDeleteWalletId)
        } else if (r.reauthDone.isNotEmpty()) {
          _uiState.update { it.copy(activeTab = MainTab.SETTINGS) }
          loadSettings(totp = "", k = "", reauthDone = r.reauthDone)
        } else {
          refreshCurrentTab()
        }
      }
      is ApiResult.Error -> {
        _uiState.update { state ->
          val nextSess =
            if (res.updatedChallenge.isNotBlank()) {
              state.session.copy(reauthChallenge = res.updatedChallenge)
            } else state.session
          state.copy(reauthBusy = false, reauthError = res.message, session = nextSess)
        }
      }
    }
  }

  fun setReauthError(msg: String) {
    _uiState.update { it.copy(reauthBusy = false, reauthError = msg) }
  }

  fun continueSettingsIntent() {
    val settings = _uiState.value.settings ?: return
    when (settings.settingsIntent) {
      "setup_totp" -> setupTotp("")
      "disable_totp" -> disableTotp()
      "regenerate_backup_codes" -> regenerateBackupCodes()
      "delete_passkey" -> deletePasskey(settings.settingsIntentData)
      else -> clearSettingsTransientParams()
    }
  }

  private suspend fun handleApiError(err: ApiResult.Error) {
    if (err.statusCode == 401 && err.authState == "login") {
      api.clearSessionCookies()
      sessionPasswordRam = null
      val hasSaved = store.hasSavedDeviceSession()
      val saved = store.loadDeviceSession()
      _uiState.update {
        it.copy(
          isBusy = false,
          stage = if (hasSaved) AppStage.LOCK_SCREEN else AppStage.LOGIN,
          savedUsername = saved?.username ?: "",
          hasSavedDeviceSession = hasSaved,
          hasSessionPasswordInRam = false,
          authError = err.message,
        )
      }
      return
    }
    _uiState.update { it.copy(isBusy = false) }
    emitSnackbar(err.message, isError = true)
  }

  fun emitSnackbar(message: String, isError: Boolean = false) {
    _events.tryEmit(UiEvent.ShowSnackbar(message, isError))
  }

  fun buildDeviceLabel(): String {
    val mfg = Build.MANUFACTURER.trim()
    val model = Build.MODEL.trim()
    val raw =
      if (model.startsWith(mfg, ignoreCase = true)) model
      else "$mfg $model".trim()
    return raw.ifBlank { "Android" }.take(100)
  }
}
