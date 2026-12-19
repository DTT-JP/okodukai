package com.example

import android.Manifest
import android.content.Intent
import android.net.Uri
import android.nfc.NfcAdapter
import android.os.Build
import android.os.Bundle
import android.provider.OpenableColumns
import android.provider.Settings
import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Add
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FloatingActionButton
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.SnackbarDuration
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import com.example.data.model.DownloadPayload
import com.example.data.model.TransactionItem
import com.example.nfc.FelicaCardScanResult
import com.example.nfc.FelicaIcReader
import com.example.notifications.AppNotificationHelper
import com.example.security.BiometricAuthHelper
import com.example.security.PasskeyHelper
import com.example.security.PasskeyOutcome
import com.example.ui.components.AdaptiveAppScaffold
import com.example.ui.components.ConflictResolutionDialog
import com.example.ui.components.IcCardLinkSetupSheet
import com.example.ui.components.LogoutDialog
import com.example.ui.components.NfcScanWaitDialog
import com.example.ui.components.NotificationsSheet
import com.example.ui.components.ReauthDialog
import com.example.ui.components.TransactionEditorSheet
import com.example.ui.screens.CategoriesScreen
import com.example.ui.screens.DashboardScreen
import com.example.ui.screens.LockScreen
import com.example.ui.screens.LoginScreen
import com.example.ui.screens.MigrationScreen
import com.example.ui.screens.PasswordPromptModal
import com.example.ui.screens.RegisterScreen
import com.example.ui.screens.SettingsScreen
import com.example.ui.screens.TransactionsScreen
import com.example.ui.screens.TwoFactorScreen
import com.example.ui.screens.WalletDetailScreen
import com.example.ui.screens.WalletsScreen
import com.example.ui.theme.OkodukaiTheme
import com.example.ui.util.Formatters
import com.example.ui.viewmodel.AppStage
import com.example.ui.viewmodel.MainTab
import com.example.ui.viewmodel.MainViewModel
import com.example.ui.viewmodel.UiEvent
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.launch

class MainActivity : FragmentActivity() {
  private var nfcAdapter: NfcAdapter? = null
  private val nfcScans = MutableSharedFlow<Result<FelicaCardScanResult>>(extraBufferCapacity = 4)
  private var openNotificationsTrigger by mutableStateOf(false)

  override fun onCreate(savedInstanceState: Bundle?) {
    super.onCreate(savedInstanceState)
    enableEdgeToEdge()
    AppNotificationHelper.ensureChannels(this)
    nfcAdapter = NfcAdapter.getDefaultAdapter(this)
    if (intent?.getBooleanExtra(AppNotificationHelper.EXTRA_OPEN_NOTIFICATIONS, false) == true) {
      openNotificationsTrigger = true
    }

    setContent {
      OkodukaiAppRoot(
        activity = this,
        nfcScans = nfcScans,
        openNotificationsTrigger = openNotificationsTrigger,
        onConsumeOpenNotificationsTrigger = { openNotificationsTrigger = false },
      )
    }
  }

  override fun onNewIntent(intent: Intent) {
    super.onNewIntent(intent)
    setIntent(intent)
    if (intent.getBooleanExtra(AppNotificationHelper.EXTRA_OPEN_NOTIFICATIONS, false)) {
      openNotificationsTrigger = true
    }
  }

  override fun onResume() {
    super.onResume()
    val adapter = nfcAdapter ?: return
    if (adapter.isEnabled) {
      runCatching {
        adapter.enableReaderMode(
          this,
          { tag ->
            val result = FelicaIcReader.readTag(tag)
            nfcScans.tryEmit(result)
          },
          NfcAdapter.FLAG_READER_NFC_F or NfcAdapter.FLAG_READER_SKIP_NDEF_CHECK,
          null,
        )
      }
    }
  }

  override fun onPause() {
    super.onPause()
    runCatching { nfcAdapter?.disableReaderMode(this) }
  }
}

private data class TxEditorModalState(
  val editingItem: TransactionItem? = null,
  val navigateToTransactionsOnCreate: Boolean = false,
)

private data class BiometricPasswordFallbackPrompt(
  val title: String,
  val description: String,
  val onPasswordReady: (String) -> Unit,
)

@Composable
private fun OkodukaiAppRoot(
  activity: FragmentActivity,
  nfcScans: MutableSharedFlow<Result<FelicaCardScanResult>>,
  openNotificationsTrigger: Boolean,
  onConsumeOpenNotificationsTrigger: () -> Unit,
  viewModel: MainViewModel = viewModel(),
) {
  val state by viewModel.uiState.collectAsStateWithLifecycle()
  val context = LocalContext.current
  val scope = rememberCoroutineScope()
  val snackbarHostState = remember { SnackbarHostState() }

  var pendingDownload by remember { mutableStateOf<DownloadPayload?>(null) }
  var showLogoutDialog by remember { mutableStateOf(false) }
  var txEditorState by remember { mutableStateOf<TxEditorModalState?>(null) }
  var showNfcWaitDialog by remember { mutableStateOf(false) }
  var fallbackPasswordPrompt by remember { mutableStateOf<BiometricPasswordFallbackPrompt?>(null) }
  var askedNotifPermission by remember { mutableStateOf(false) }

  val notificationPermissionLauncher =
    rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
      if (granted) {
        viewModel.emitSnackbar("端末通知を有効にしました。")
      }
    }

  val createDocumentLauncher =
    rememberLauncherForActivityResult(ActivityResultContracts.CreateDocument("*/*")) { uri: Uri? ->
      val payload = pendingDownload
      pendingDownload = null
      if (uri != null && payload != null) {
        scope.launch {
          val written =
            runCatching {
              context.contentResolver.openOutputStream(uri)?.use { out ->
                out.write(payload.bytes)
                out.flush()
              } ?: error("出力ストリームを開けませんでした。")
            }
          if (written.isSuccess) {
            snackbarHostState.showSnackbar("保存しました: ${payload.filename}")
          } else {
            snackbarHostState.showSnackbar(
              "ファイルの保存に失敗しました: ${written.exceptionOrNull()?.message ?: ""}"
            )
          }
        }
      }
    }

  val openCsvLauncher =
    rememberLauncherForActivityResult(ActivityResultContracts.OpenDocument()) { uri: Uri? ->
      if (uri == null) return@rememberLauncherForActivityResult
      scope.launch {
        val readRes =
          runCatching {
            var displayName = "import.csv"
            context.contentResolver.query(uri, null, null, null, null)?.use { cursor ->
              val idx = cursor.getColumnIndex(OpenableColumns.DISPLAY_NAME)
              if (idx >= 0 && cursor.moveToFirst()) {
                displayName = cursor.getString(idx) ?: displayName
              }
            }
            val bytes =
              context.contentResolver.openInputStream(uri)?.use { it.readBytes() }
                ?: error("ファイルを読み取れませんでした。")
            if (bytes.size > 5 * 1024 * 1024) {
              error("CSVファイルは5MB以下にしてください。")
            }
            displayName to bytes
          }
        readRes
          .onSuccess { (name, bytes) -> viewModel.uploadImportCsv(name, bytes) }
          .onFailure { err ->
            viewModel.emitSnackbar(err.message ?: "CSVの読み込みに失敗しました。", isError = true)
          }
      }
    }

  LaunchedEffect(viewModel) {
    viewModel.events.collect { event ->
      when (event) {
        is UiEvent.ShowSnackbar -> {
          snackbarHostState.showSnackbar(
            message = event.message,
            duration = if (event.isError) SnackbarDuration.Long else SnackbarDuration.Short,
          )
        }
        is UiEvent.RequestSaveFile -> {
          pendingDownload = event.payload
          createDocumentLauncher.launch(event.payload.filename)
        }
      }
    }
  }

  LaunchedEffect(nfcScans) {
    nfcScans.collect { result ->
      result
        .onSuccess { scan ->
          showNfcWaitDialog = false
          viewModel.onNfcCardScanned(scan)
        }
        .onFailure { err ->
          viewModel.emitSnackbar(err.message ?: "交通系ICカードの読み取りに失敗しました。", isError = true)
        }
    }
  }

  LaunchedEffect(state.stage, openNotificationsTrigger) {
    if (state.stage == AppStage.AUTHENTICATED && openNotificationsTrigger) {
      onConsumeOpenNotificationsTrigger()
      viewModel.openNotificationsSheet()
    }
  }

  LaunchedEffect(state.stage) {
    if (
      state.stage == AppStage.AUTHENTICATED &&
        !askedNotifPermission &&
        Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
        !AppNotificationHelper.hasNotificationPermission(context)
    ) {
      askedNotifPermission = true
      notificationPermissionLauncher.launch(Manifest.permission.POST_NOTIFICATIONS)
    }
  }

  val triggerScreenLock: () -> Unit = {
    BiometricAuthHelper.authenticate(
      activity = activity,
      title = "お小遣い帳のロック解除",
      subtitle =
        if (state.savedUsername.isNotBlank()) "${state.savedUsername} としてログイン"
        else "画面ロックで認証してください",
      onSuccess = { viewModel.onScreenLockAuthenticated() },
      onError = { msg -> viewModel.emitSnackbar(msg, isError = true) },
      onCancelled = {},
    )
  }

  val requestBiometricPasswordAction: (String, String, (String) -> Unit) -> Unit =
    { title, subtitle, action ->
      BiometricAuthHelper.authenticate(
        activity = activity,
        title = title,
        subtitle = subtitle,
        onSuccess = {
          val ramPw = viewModel.getSessionPasswordOrNull()
          if (!ramPw.isNullOrEmpty()) {
            action(ramPw)
          } else {
            fallbackPasswordPrompt =
              BiometricPasswordFallbackPrompt(
                title = title,
                description = "画面ロック復帰セッションのため、サーバー連携に1度だけ現在のパスワード確認が必要です（以後は端末認証のみで実行できます）。",
                onPasswordReady = action,
              )
          }
        },
        onError = { msg -> viewModel.emitSnackbar(msg, isError = true) },
        onCancelled = {},
      )
    }

  OkodukaiTheme(themeMode = state.themeMode) {
    when (state.stage) {
      AppStage.INITIALIZING -> {
        Surface(
          color = MaterialTheme.colorScheme.background,
          modifier = Modifier.fillMaxSize(),
        ) {
          Box(contentAlignment = Alignment.Center, modifier = Modifier.fillMaxSize()) {
            CircularProgressIndicator()
          }
        }
      }

      AppStage.LOCK_SCREEN -> {
        LockScreen(
          username = state.savedUsername,
          serverUrl = state.serverUrl,
          isBusy = state.isBusy,
          errorMessage = state.authError,
          autoPrompt = state.shouldAutoPromptLock,
          onConsumeAutoPrompt = { viewModel.consumeAutoPromptLock() },
          onTriggerBiometric = triggerScreenLock,
          onUsePasswordLogin = { viewModel.switchToPasswordLogin(forgetSavedSession = false) },
          onSwitchAccount = { viewModel.switchToPasswordLogin(forgetSavedSession = true) },
        )
      }

      AppStage.LOGIN -> {
        LoginScreen(
          initialServerUrl = state.serverUrl,
          isBusy = state.isBusy,
          errorMessage = state.authError,
          onLogin = { user, pass, enableLock, url ->
            viewModel.login(user, pass, enableLock, url)
          },
          onGoRegister = { viewModel.navigateAuthStage(AppStage.REGISTER) },
        )
      }

      AppStage.REGISTER -> {
        BackHandler { viewModel.navigateAuthStage(AppStage.LOGIN) }
        RegisterScreen(
          initialServerUrl = state.serverUrl,
          isBusy = state.isBusy,
          errorMessage = state.authError,
          onRegister = { user, pass, passConfirm, url ->
            viewModel.register(user, pass, passConfirm, url)
          },
          onGoLogin = { viewModel.navigateAuthStage(AppStage.LOGIN) },
        )
      }

      AppStage.TWO_FACTOR -> {
        BackHandler(enabled = !state.isBusy) { viewModel.logout(revokeThisDevice = false) }
        TwoFactorScreen(
          hasTotp = state.session.loginTf?.hasTotp ?: true,
          hasPasskey = state.session.loginTf?.hasPasskey ?: false,
          isBusy = state.isBusy,
          errorMessage = state.authError,
          onTriggerPasskey = {
            scope.launch {
              when (
                val outcome =
                  PasskeyHelper.getPasskeyAssertion(
                    activity = activity,
                    rpId = state.session.rpId,
                    challenge = state.session.login2faChallenge,
                    allowCredentialIds = state.session.loginTf?.passkeyIds ?: emptyList(),
                    requireUv = state.session.requireUv,
                  )
              ) {
                is PasskeyOutcome.Success -> viewModel.submitTwoFactorPasskey(outcome.json)
                is PasskeyOutcome.Cancelled -> Unit
                is PasskeyOutcome.Error -> viewModel.emitSnackbar(outcome.message, isError = true)
              }
            }
          },
          onSubmitCode = { code -> viewModel.submitTwoFactorCode(code) },
          onBackToLogin = { viewModel.logout(revokeThisDevice = false) },
        )
      }

      AppStage.MIGRATION -> {
        MigrationScreen(
          username = state.session.pendingUsername.ifBlank { state.session.username },
          state = state.migration,
          onContinue = { viewModel.continueAfterMigration() },
          onRetry = { viewModel.startMigration() },
          onLogout = { viewModel.logout(revokeThisDevice = false) },
        )
      }

      AppStage.AUTHENTICATED -> {
        if (state.activeTab != MainTab.DASHBOARD && state.activeTab != MainTab.WALLET_DETAIL) {
          BackHandler { viewModel.selectTab(MainTab.DASHBOARD) }
        }

        val showAddTxFab =
          state.activeTab == MainTab.DASHBOARD || state.activeTab == MainTab.TRANSACTIONS

        AdaptiveAppScaffold(
          activeTab = state.activeTab,
          session = state.session,
          isBusy = state.isBusy,
          isOffline = state.isOffline,
          isSyncing = state.isSyncing,
          pendingSyncCount = state.pendingSyncCount,
          conflictCount = state.conflictCount,
          unreadNotificationCount = state.unreadNotificationCount,
          snackbarHostState = snackbarHostState,
          onSelectTab = { tab -> viewModel.selectTab(tab) },
          onRefresh = { viewModel.refreshCurrentTab() },
          onOpenNotifications = { viewModel.openNotificationsSheet() },
          onOpenConflicts = {
            val first = state.conflicts.firstOrNull()
            if (first != null) viewModel.openConflictDialog(first)
            else viewModel.openNotificationsSheet()
          },
          floatingActionButton = {
            if (showAddTxFab) {
              FloatingActionButton(
                onClick = {
                  txEditorState =
                    TxEditorModalState(
                      editingItem = null,
                      navigateToTransactionsOnCreate = state.activeTab == MainTab.DASHBOARD,
                    )
                },
                modifier = Modifier.testTag("fab_add_transaction"),
              ) {
                Icon(Icons.Rounded.Add, contentDescription = "取引を追加")
              }
            }
          },
        ) { _ ->
          when (state.activeTab) {
            MainTab.DASHBOARD -> {
              DashboardScreen(
                data = state.dashboard,
                currentView = state.dashboardView,
                onChangeView = { v ->
                  viewModel.loadDashboard(
                    view = v,
                    year = state.dashboardYear,
                    month = state.dashboardMonth,
                  )
                },
                onNavigatePeriod = { y, m ->
                  viewModel.loadDashboard(
                    view = state.dashboardView,
                    year = y,
                    month = m,
                  )
                },
              )
            }

            MainTab.TRANSACTIONS -> {
              TransactionsScreen(
                data = state.transactions,
                onNavigateMonth = { y, m -> viewModel.loadTransactions(y, m) },
                onOpenEdit = { item ->
                  txEditorState =
                    TxEditorModalState(
                      editingItem = item,
                      navigateToTransactionsOnCreate = false,
                    )
                },
                onDeleteTransaction = { item, y, m -> viewModel.deleteTransaction(item, y, m) },
              )
            }

            MainTab.WALLETS -> {
              WalletsScreen(
                data = state.wallets,
                icCardLinks = state.icCardLinks,
                onAddWallet = { t, name, gift -> viewModel.addWallet(t, name, gift) },
                onEditWallet = { id, name, gift -> viewModel.editWallet(id, name, gift) },
                onToggleWallet = { id, active -> viewModel.toggleWallet(id, active) },
                onRequestDeleteWallet = { id, name ->
                  viewModel.requestDeleteWalletReauth(id, name)
                },
                onConfirmDeleteWallet = { id, text ->
                  viewModel.deleteWalletConfirmed(id, text)
                },
                onCancelDeleteWallet = { viewModel.cancelWalletDelete() },
                onOpenWalletDetail = { id -> viewModel.selectTab(MainTab.WALLET_DETAIL, id) },
                onRequestLinkIcForWallet = { walletId ->
                  viewModel.setIcLinkTargetWallet(walletId)
                  showNfcWaitDialog = true
                },
                onRequestNewPrepaidWithIc = {
                  viewModel.setIcLinkTargetWallet(null)
                  showNfcWaitDialog = true
                },
                onUnlinkIc = { walletId -> viewModel.unlinkIcFromWallet(walletId) },
                onCopyFeedback = { msg -> viewModel.emitSnackbar(msg) },
              )
            }

            MainTab.WALLET_DETAIL -> {
              WalletDetailScreen(
                data = state.walletDetail,
                icCardLinks = state.icCardLinks,
                onSelectWallet = { id -> viewModel.loadWalletDetail(id) },
                onRequestLinkIcForWallet = { walletId ->
                  viewModel.setIcLinkTargetWallet(walletId)
                  showNfcWaitDialog = true
                },
                onUnlinkIc = { walletId -> viewModel.unlinkIcFromWallet(walletId) },
                onBackToWallets = { viewModel.selectTab(MainTab.WALLETS) },
              )
            }

            MainTab.CATEGORIES -> {
              CategoriesScreen(
                categories = state.categories,
                onAddCategory = { t, name -> viewModel.addCategory(t, name) },
                onEditCategory = { id, t, name -> viewModel.editCategory(id, t, name) },
                onDeleteCategory = { id -> viewModel.deleteCategory(id) },
              )
            }

            MainTab.SETTINGS -> {
              SettingsScreen(
                data = state.settings,
                username = state.session.username.ifBlank { state.savedUsername },
                serverUrl = state.serverUrl,
                themeMode = state.themeMode,
                hasSavedDeviceSession = state.hasSavedDeviceSession,
                hasSessionPasswordInRam = state.hasSessionPasswordInRam,
                isOffline = state.isOffline,
                pendingSyncCount = state.pendingSyncCount,
                conflictCount = state.conflictCount,
                lastSyncAtMillis = state.lastSyncAtMillis,
                icLinkCount = state.icCardLinks.size,
                deviceSessions = state.deviceSessions,
                viewModel = viewModel,
                onRequestBiometricPasswordAction = requestBiometricPasswordAction,
                onStartCreatePasskey = { devName, currentPw ->
                  val sData = state.settings
                  if (sData == null) {
                    viewModel.emitSnackbar("設定情報を読み込んでからパスキーを登録してください。", isError = true)
                  } else {
                    scope.launch {
                      when (
                        val out =
                          PasskeyHelper.createPasskey(
                            activity = activity,
                            rpId = sData.rpId.ifBlank { state.session.rpId },
                            rpName = state.session.appName,
                            challenge = sData.pkRegisterChallenge,
                            userIdBytes = sData.userIdBytes,
                            username = sData.username,
                            requireUv = sData.requireUv,
                          )
                      ) {
                        is PasskeyOutcome.Success ->
                          viewModel.registerPasskey(out.json, devName, currentPw)
                        is PasskeyOutcome.Cancelled -> Unit
                        is PasskeyOutcome.Error ->
                          viewModel.emitSnackbar(out.message, isError = true)
                      }
                    }
                  }
                },
                onPickImportCsv = {
                  openCsvLauncher.launch(arrayOf("text/csv", "text/comma-separated-values", "*/*"))
                },
                onRequestLogout = { showLogoutDialog = true },
              )
            }
          }
        }
      }
    }

    // Transaction Editor Bottom Sheet
    val editor = txEditorState
    if (editor != null) {
      val walletsList =
        when {
          state.activeTab == MainTab.TRANSACTIONS && state.transactions != null ->
            state.transactions!!.wallets
          state.dashboard != null -> state.dashboard!!.wallets
          state.wallets != null -> state.wallets!!.wallets.filter { it.isActive }
          else -> emptyList()
        }
      val categoriesList =
        when {
          state.activeTab == MainTab.TRANSACTIONS && state.transactions != null ->
            state.transactions!!.categories
          state.dashboard != null -> state.dashboard!!.categories
          else -> state.categories
        }
      val defaultDate =
        state.transactions?.today
          ?: state.dashboard?.today
          ?: Formatters.todayIso()
      val targetYear =
        state.transactions?.year ?: state.dashboard?.year ?: state.txYear ?: 2026
      val targetMonth =
        state.transactions?.month ?: state.dashboard?.month ?: state.txMonth ?: 1

      TransactionEditorSheet(
        initial = editor.editingItem,
        defaultDate = defaultDate,
        wallets = walletsList,
        categories = categoriesList,
        onSave = { type, date, amount, walletId, categoryId, desc, notes ->
          val editing = editor.editingItem
          txEditorState = null
          if (editing == null) {
            viewModel.addTransaction(
              type = type,
              date = date,
              amount = amount,
              walletId = walletId,
              categoryId = categoryId,
              description = desc,
              notes = notes,
              year = targetYear,
              month = targetMonth,
              navigateToTransactions = editor.navigateToTransactionsOnCreate,
            )
          } else {
            viewModel.editTransaction(
              original = editing,
              type = type,
              date = date,
              amount = amount,
              walletId = walletId,
              categoryId = categoryId,
              description = desc,
              notes = notes,
              year = targetYear,
              month = targetMonth,
            )
          }
        },
        onDismiss = { txEditorState = null },
      )
    }

    // Notifications Center Bottom Sheet
    if (state.showNotificationsSheet) {
      NotificationsSheet(
        notifications = state.notifications,
        conflicts = state.conflicts,
        onMarkAllRead = { viewModel.markAllNotificationsRead() },
        onClearAll = { viewModel.clearNotifications() },
        onClickNotification = { notif ->
          if (notif.relatedMutationId != null) {
            viewModel.openConflictForNotification(notif)
          } else {
            viewModel.markNotificationRead(notif.id)
          }
        },
        onOpenConflict = { mut -> viewModel.openConflictDialog(mut) },
        onRequestAndroidNotificationPermission = {
          if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            notificationPermissionLauncher.launch(Manifest.permission.POST_NOTIFICATIONS)
          }
        },
        onDismiss = { viewModel.dismissNotificationsSheet() },
      )
    }

    // Conflict Resolution Dialog
    state.activeConflict?.let { conflictMut ->
      ConflictResolutionDialog(
        mutation = conflictMut,
        decodeSnapshot = { json -> viewModel.offlineRepo.decodeTxSnapshot(json) },
        onResolve = { resolution -> viewModel.resolveConflict(conflictMut.id, resolution) },
        onDismiss = { viewModel.dismissConflictDialog() },
      )
    }

    // NFC FeliCa Scan Wait Dialog
    if (showNfcWaitDialog) {
      val adapter = remember { NfcAdapter.getDefaultAdapter(context) }
      val targetWalletName =
        state.icLinkTargetWalletId?.let { tid ->
          state.wallets?.wallets?.firstOrNull { it.id == tid }?.name
            ?: state.walletDetail?.wallet?.takeIf { it.id == tid }?.name
        }
      NfcScanWaitDialog(
        targetWalletName = targetWalletName,
        hasNfcHardware = adapter != null,
        isNfcEnabled = adapter?.isEnabled == true,
        onOpenNfcSettings = {
          runCatching { context.startActivity(Intent(Settings.ACTION_NFC_SETTINGS)) }
        },
        onDismiss = {
          showNfcWaitDialog = false
          viewModel.setIcLinkTargetWallet(null)
        },
      )
    }

    // IC Card Link / Import Setup Sheet
    state.scannedIcForPrompt?.let { scanned ->
      val prepaidWallets =
        remember(state.wallets, state.dashboard) {
          (state.wallets?.wallets ?: state.dashboard?.wallets ?: emptyList())
            .filter { it.type == "prepaid" }
        }
      val categoriesList =
        remember(state.categories, state.dashboard) {
          state.categories.ifEmpty { state.dashboard?.categories ?: emptyList() }
        }
      IcCardLinkSetupSheet(
        scan = scanned,
        prepaidWallets = prepaidWallets,
        categories = categoriesList,
        initialTargetWalletId = state.icLinkTargetWalletId,
        onLinkExisting = { walletId, cardLabel, expCatId, incCatId, startMode, fromDateIso, diffMode ->
          viewModel.linkExistingPrepaidWalletToIc(
            walletId = walletId,
            scan = scanned,
            cardLabel = cardLabel,
            expenseCategoryId = expCatId,
            incomeCategoryId = incCatId,
            startMode = startMode,
            fromDateIso = fromDateIso,
            diffMode = diffMode,
          )
        },
        onCreateNewWithIc = { walletName, cardLabel, expCatId, incCatId, startMode, fromDateIso, diffMode ->
          viewModel.createPrepaidWalletWithIc(
            walletName = walletName,
            scan = scanned,
            cardLabel = cardLabel,
            expenseCategoryId = expCatId,
            incomeCategoryId = incCatId,
            startMode = startMode,
            fromDateIso = fromDateIso,
            diffMode = diffMode,
          )
        },
        onDismiss = { viewModel.dismissScannedIcPrompt() },
      )
    }

    // One-time Password Fallback Prompt (only after biometric unlock when session password isn't in RAM yet)
    fallbackPasswordPrompt?.let { prompt ->
      PasswordPromptModal(
        title = prompt.title,
        description = prompt.description,
        confirmLabel = "実行する",
        onConfirm = { pw ->
          viewModel.cacheSessionPasswordInRam(pw)
          fallbackPasswordPrompt = null
          prompt.onPasswordReady(pw)
        },
        onDismiss = { fallbackPasswordPrompt = null },
      )
    }

    // Reauth Dialog (Passkey + TOTP/Backup Code verification for exports & sensitive actions)
    val reauth = state.reauthPrompt
    if (reauth != null) {
      ReauthDialog(
        state = reauth,
        hasPasskey = state.session.hasPasskey || state.session.passkeyIds.isNotEmpty(),
        hasTotp = state.session.has2fa,
        error = state.reauthError,
        isBusy = state.reauthBusy,
        onTriggerPasskey = {
          scope.launch {
            when (
              val out =
                PasskeyHelper.getPasskeyAssertion(
                  activity = activity,
                  rpId = state.session.rpId,
                  challenge = state.session.reauthChallenge,
                  allowCredentialIds = state.session.passkeyIds,
                  requireUv = state.session.requireUv,
                )
            ) {
              is PasskeyOutcome.Success -> viewModel.submitReauthPasskey(out.json)
              is PasskeyOutcome.Cancelled -> Unit
              is PasskeyOutcome.Error -> viewModel.setReauthError(out.message)
            }
          }
        },
        onSubmitCode = { code -> viewModel.submitReauthTotp(code) },
        onDismiss = { viewModel.dismissReauthPrompt() },
      )
    }

    // Logout Dialog (only invoked from inside Settings)
    if (showLogoutDialog) {
      LogoutDialog(
        hasSavedDeviceSession = state.hasSavedDeviceSession,
        onLogoutKeepDevice = {
          showLogoutDialog = false
          viewModel.logout(revokeThisDevice = false)
        },
        onLogoutRevokeDevice = {
          showLogoutDialog = false
          viewModel.logout(revokeThisDevice = true)
        },
        onDismiss = { showLogoutDialog = false },
      )
    }
  }
}
