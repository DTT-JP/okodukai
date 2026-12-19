package com.example.ui.screens

import android.nfc.NfcAdapter
import android.os.Build
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Apps
import androidx.compose.material.icons.rounded.CloudDone
import androidx.compose.material.icons.rounded.CloudOff
import androidx.compose.material.icons.rounded.ContentCopy
import androidx.compose.material.icons.rounded.FolderZip
import androidx.compose.material.icons.rounded.Info
import androidx.compose.material.icons.rounded.Nfc
import androidx.compose.material.icons.rounded.Notifications
import androidx.compose.material.icons.rounded.Palette
import androidx.compose.material.icons.rounded.Security
import androidx.compose.material.icons.rounded.Smartphone
import androidx.compose.material.icons.rounded.Sync
import androidx.compose.material3.Button
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.ElevatedCard
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalClipboardManager
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import com.example.BuildConfig
import com.example.data.model.DeviceSessionInfo
import com.example.data.model.SettingsData
import com.example.notifications.AppNotificationHelper
import com.example.security.BiometricAuthHelper
import com.example.security.PasskeyHelper
import com.example.security.ScreenLockAvailability
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.viewmodel.MainViewModel
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

private enum class SettingsGroupFilter(val label: String) {
  ALL("すべて"),
  AUTH("認証・端末"),
  DATA("テーマ・データ"),
  CLIENT("クライアント情報"),
}

@Composable
fun SettingsScreen(
  data: SettingsData?,
  username: String,
  serverUrl: String,
  themeMode: String,
  hasSavedDeviceSession: Boolean,
  hasSessionPasswordInRam: Boolean,
  isOffline: Boolean,
  pendingSyncCount: Int,
  conflictCount: Int,
  lastSyncAtMillis: Long,
  icLinkCount: Int,
  deviceSessions: List<DeviceSessionInfo>,
  viewModel: MainViewModel,
  onRequestBiometricPasswordAction: (title: String, subtitle: String, (String) -> Unit) -> Unit,
  onStartCreatePasskey: (deviceName: String, currentPassword: String) -> Unit,
  onPickImportCsv: () -> Unit,
  onRequestLogout: () -> Unit,
  modifier: Modifier = Modifier,
) {
  var activeFilter by remember { mutableStateOf(SettingsGroupFilter.ALL) }

  LazyColumn(
    modifier = modifier.fillMaxSize(),
    contentPadding = PaddingValues(start = 16.dp, end = 16.dp, top = 12.dp, bottom = 64.dp),
    verticalArrangement = Arrangement.spacedBy(14.dp),
    horizontalAlignment = Alignment.CenterHorizontally,
  ) {
    // Group filter chips
    item {
      Row(
        modifier =
          Modifier.fillMaxWidth()
            .widthIn(max = 820.dp)
            .horizontalScroll(rememberScrollState()),
        horizontalArrangement = Arrangement.spacedBy(8.dp),
      ) {
        SettingsGroupFilter.entries.forEach { grp ->
          val icon =
            when (grp) {
              SettingsGroupFilter.ALL -> Icons.Rounded.Apps
              SettingsGroupFilter.AUTH -> Icons.Rounded.Security
              SettingsGroupFilter.DATA -> Icons.Rounded.FolderZip
              SettingsGroupFilter.CLIENT -> Icons.Rounded.Info
            }
          FilterChip(
            selected = activeFilter == grp,
            onClick = { activeFilter = grp },
            leadingIcon = { Icon(icon, contentDescription = null, modifier = Modifier.size(16.dp)) },
            label = { Text(grp.label) },
            modifier = Modifier.testTag("settings_filter_${grp.name.lowercase()}"),
          )
        }
      }
    }

    if (data != null && data.settingsIntent.isNotBlank()) {
      item {
        ElevatedCard(
          colors =
            CardDefaults.elevatedCardColors(
              containerColor = MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.65f)
            ),
          shape = RoundedCornerShape(20.dp),
          modifier = Modifier.fillMaxWidth().widthIn(max = 820.dp),
        ) {
          Column(modifier = Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            val intentLabel =
              when (data.settingsIntent) {
                "setup_totp" -> "2段階認証の再設定"
                "disable_totp" -> "TOTP（認証アプリ）の無効化"
                "delete_passkey" -> "パスキーの削除"
                "regenerate_backup_codes" -> "バックアップコードの再生成"
                else -> "操作"
              }
            Text("認証が完了しました", style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold)
            Text("${intentLabel}を続行しますか？", style = MaterialTheme.typography.bodySmall)
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
              OutlinedButton(onClick = { viewModel.clearSettingsTransientParams() }) { Text("キャンセル") }
              Button(onClick = { viewModel.continueSettingsIntent() }) { Text("続行する") }
            }
          }
        }
      }
    }

    if (activeFilter == SettingsGroupFilter.ALL || activeFilter == SettingsGroupFilter.AUTH) {
      item {
        Column(
          modifier = Modifier.fillMaxWidth().widthIn(max = 820.dp),
          verticalArrangement = Arrangement.spacedBy(14.dp),
        ) {
          DeviceLockAndLogoutCard(
            username = username.ifBlank { data?.username.orEmpty() },
            hasSavedDeviceSession = hasSavedDeviceSession,
            hasSessionPasswordInRam = hasSessionPasswordInRam,
            deviceSessions = deviceSessions,
            isOffline = isOffline,
            onRequestBiometricPasswordAction = onRequestBiometricPasswordAction,
            onEnrollDevice = { pw -> viewModel.enrollDeviceSessionFromSettings(pw) },
            onRevokeDevice = { id -> viewModel.revokeDeviceSession(id) },
            onRevokeAllDevices = { pw -> viewModel.revokeAllDeviceSessions(pw) },
            onRequestLogout = onRequestLogout,
          )

          if (data != null) {
            TotpAndPasskeySection(
              data = data,
              onRequestBiometricPasswordAction = onRequestBiometricPasswordAction,
              onStartCreatePasskey = onStartCreatePasskey,
              onSetupTotp = { pw -> viewModel.setupTotp(pw) },
              onVerifyTotpSetup = { code -> viewModel.verifyTotpSetup(code) },
              onCancelTotpSetup = { viewModel.cancelTotpSetup() },
              onDisableTotp = { viewModel.disableTotp() },
              onResetTotp = { viewModel.setupTotp("") },
              onRegenBackupCodes = { viewModel.regenerateBackupCodes() },
              onDeletePasskey = { id -> viewModel.deletePasskey(id) },
              onRegisterTrustedDevice = { devName, pw ->
                viewModel.registerTrustedDevice(devName, pw)
              },
              onSaveTrustedDeviceEnabled = { pw, enabled ->
                viewModel.saveTrustedDeviceEnabled(pw, enabled)
              },
              onDeleteTrustedDevice = { id -> viewModel.deleteTrustedDevice(id) },
              onCopyFeedback = { msg -> viewModel.emitSnackbar(msg) },
            )
          } else {
            OfflineSettingsNoticeCard(onSyncNow = { viewModel.refreshCurrentTab() })
          }
        }
      }
    }

    if (activeFilter == SettingsGroupFilter.ALL || activeFilter == SettingsGroupFilter.DATA) {
      item {
        Column(
          modifier = Modifier.fillMaxWidth().widthIn(max = 820.dp),
          verticalArrangement = Arrangement.spacedBy(14.dp),
        ) {
          ThemeAndAccountCard(
            data = data,
            themeMode = themeMode,
            onSelectTheme = { viewModel.saveTheme(it) },
            onStartPasswordChange = {
              viewModel.openReauthPrompt(
                purpose = "password_change",
                title = "パスワード変更の認証",
                description = "パスワード変更のために認証してください。",
              )
            },
            onSubmitPasswordChange = { cur, newPw, confirmPw ->
              viewModel.changePassword(cur, newPw, confirmPw)
            },
            onCancelTransient = { viewModel.clearSettingsTransientParams() },
            onCopyFeedback = { msg -> viewModel.emitSnackbar(msg) },
          )

          if (data != null) {
            ExportBackupImportDangerSections(
              data = data,
              onExportWallet = { walletId ->
                viewModel.openReauthPrompt(
                  purpose = "backup_wallet",
                  title = "エクスポートの認証",
                  description = "ウォレット別CSVをエクスポートするために認証してください。",
                  exportWalletId = walletId.toString(),
                )
              },
              onExportPeriod = { fromIso, toIso ->
                viewModel.openReauthPrompt(
                  purpose = "backup_period",
                  title = "エクスポートの認証",
                  description = "期間別CSVをエクスポートするために認証してください。",
                  exportPeriodFrom = fromIso,
                  exportPeriodTo = toIso,
                )
              },
              onStartBackupFull = {
                viewModel.openReauthPrompt(
                  purpose = "backup_full",
                  title = "バックアップの認証",
                  description = "暗号化バックアップを作成するために認証してください。",
                )
              },
              onDownloadBackupZip = {
                viewModel.downloadBackupFile("backup_download", "okodukai-backup.zip")
              },
              onDownloadBackupPw = {
                viewModel.downloadBackupFile("backup_pw_download", "okodukai-pw.txt")
              },
              onStartImportReauth = {
                viewModel.openReauthPrompt(
                  purpose = "import",
                  title = "インポートの認証",
                  description = "CSVをインポートするために認証してください。",
                )
              },
              onPickImportCsv = onPickImportCsv,
              onExecImportCsv = { viewModel.execImportCsv() },
              onCancelImport = { viewModel.cancelImport() },
              onStartDeleteAllReauth = {
                viewModel.openReauthPrompt(
                  purpose = "delete_all",
                  title = "家計簿データ削除の認証",
                  description = "家計簿データを削除するために認証してください。",
                )
              },
              onDeleteAllConfirmed = { text -> viewModel.deleteAllData(text) },
              onCancelTransient = { viewModel.clearSettingsTransientParams() },
              onCopyFeedback = { msg -> viewModel.emitSnackbar(msg) },
            )
          } else {
            OfflineSettingsNoticeCard(onSyncNow = { viewModel.refreshCurrentTab() })
          }
        }
      }
    }

    if (activeFilter == SettingsGroupFilter.ALL || activeFilter == SettingsGroupFilter.CLIENT) {
      item {
        Column(
          modifier = Modifier.fillMaxWidth().widthIn(max = 820.dp),
          verticalArrangement = Arrangement.spacedBy(14.dp),
        ) {
          ClientInfoSection(
            serverUrl = serverUrl,
            serverVersion = data?.appVersion,
            rpId = data?.rpId,
            isOffline = isOffline,
            pendingSyncCount = pendingSyncCount,
            conflictCount = conflictCount,
            lastSyncAtMillis = lastSyncAtMillis,
            icLinkCount = icLinkCount,
            onCopyFeedback = { msg -> viewModel.emitSnackbar(msg) },
          )
        }
      }
    }
  }
}

@Composable
private fun OfflineSettingsNoticeCard(onSyncNow: () -> Unit) {
  Surface(
    color = MaterialTheme.colorScheme.surfaceVariant,
    shape = RoundedCornerShape(16.dp),
    modifier = Modifier.fillMaxWidth(),
  ) {
    Row(
      modifier = Modifier.padding(14.dp),
      verticalAlignment = Alignment.CenterVertically,
      horizontalArrangement = Arrangement.spacedBy(10.dp),
    ) {
      Icon(Icons.Rounded.CloudOff, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
      Text(
        text = "サーバー未接続のためオンライン専用設定（TOTP・エクスポート等）は待機中です。",
        style = MaterialTheme.typography.bodySmall,
        modifier = Modifier.weight(1f),
      )
      OutlinedButton(onClick = onSyncNow) {
        Icon(Icons.Rounded.Sync, contentDescription = null, modifier = Modifier.size(16.dp))
        Spacer(Modifier.width(4.dp))
        Text("再接続")
      }
    }
  }
}

@Composable
private fun ClientInfoSection(
  serverUrl: String,
  serverVersion: String?,
  rpId: String?,
  isOffline: Boolean,
  pendingSyncCount: Int,
  conflictCount: Int,
  lastSyncAtMillis: Long,
  icLinkCount: Int,
  onCopyFeedback: (String) -> Unit,
) {
  val context = LocalContext.current
  val clipboard = LocalClipboardManager.current
  val signingInfo = remember { PasskeyHelper.getApkSigningInfo(context) }
  val lockAvail = remember { BiometricAuthHelper.checkAvailability(context) }
  val nfcAdapter = remember { NfcAdapter.getDefaultAdapter(context) }
  val notifEnabled = remember { AppNotificationHelper.hasNotificationPermission(context) }

  val lastSyncText =
    remember(lastSyncAtMillis) {
      if (lastSyncAtMillis <= 0L) "未同期"
      else SimpleDateFormat("yyyy/MM/dd HH:mm:ss", Locale.JAPAN).format(Date(lastSyncAtMillis))
    }

  SettingsSectionCard(
    title = "クライアント・同期・端末情報",
    icon = Icons.Rounded.Info,
    badgeText = "v${BuildConfig.VERSION_NAME}",
  ) {
    ClientInfoRow(
      icon = Icons.Rounded.Apps,
      label = "Androidアプリ",
      value = "お小遣い帳 v${BuildConfig.VERSION_NAME} (code ${BuildConfig.VERSION_CODE})",
    )
    ClientInfoRow(
      icon = Icons.Rounded.Smartphone,
      label = "端末 / OS",
      value = "${Build.MANUFACTURER} ${Build.MODEL} ・ Android ${Build.VERSION.RELEASE} (API ${Build.VERSION.SDK_INT})",
    )
    ClientInfoRow(
      icon = if (isOffline) Icons.Rounded.CloudOff else Icons.Rounded.CloudDone,
      label = "接続先サーバー",
      value = "$serverUrl (v${serverVersion?.ifBlank { "-" } ?: "-"})",
    )
    ClientInfoRow(
      icon = Icons.Rounded.Sync,
      label = "オフライン同期キュー",
      value =
        "状態: ${if (isOffline) "オフライン" else "オンライン"} / 未同期 ${pendingSyncCount}件 / 競合 ${conflictCount}件\n最終同期: $lastSyncText",
    )
    ClientInfoRow(
      icon = Icons.Rounded.Nfc,
      label = "NFC / 交通系IC連携",
      value =
        when {
          nfcAdapter == null -> "NFC非搭載"
          nfcAdapter.isEnabled -> "NFC有効・連携カード ${icLinkCount}枚"
          else -> "NFC無効（端末設定でオフ）"
        },
    )
    ClientInfoRow(
      icon = Icons.Rounded.Notifications,
      label = "セキュリティ / 通知",
      value =
        "画面ロック: ${if (lockAvail == ScreenLockAvailability.READY) "利用可能" else "未設定/非対応"} ・ 端末通知: ${if (notifEnabled) "許可済み" else "未許可"}",
    )

    HorizontalDivider()

    Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
      Text(
        text = "パッケージ / 署名ハッシュ（Passkey assetlinks.json 用）",
        style = MaterialTheme.typography.labelMedium,
        fontWeight = FontWeight.SemiBold,
      )
      Text(
        text = "ID: ${signingInfo.packageName}" + if (!rpId.isNullOrBlank()) " / RP: $rpId" else "",
        style = MaterialTheme.typography.bodySmall.merge(MonoNumberStyle),
        color = MaterialTheme.colorScheme.onSurfaceVariant,
      )
      Row(verticalAlignment = Alignment.CenterVertically) {
        Text(
          text = "SHA-256: ${signingInfo.sha256ColonHex}",
          style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
          color = MaterialTheme.colorScheme.onSurfaceVariant,
          modifier = Modifier.weight(1f),
        )
        IconButton(
          onClick = {
            clipboard.setText(AnnotatedString(signingInfo.sha256ColonHex))
            onCopyFeedback("SHA-256 フィンガープリントをコピーしました。")
          }
        ) {
          Icon(Icons.Rounded.ContentCopy, contentDescription = "SHA-256をコピー", modifier = Modifier.size(18.dp))
        }
      }
      if (signingInfo.apkKeyHashOrigin.isNotBlank()) {
        Row(verticalAlignment = Alignment.CenterVertically) {
          Text(
            text = "Origin: ${signingInfo.apkKeyHashOrigin}",
            style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.weight(1f),
          )
          IconButton(
            onClick = {
              clipboard.setText(AnnotatedString(signingInfo.apkKeyHashOrigin))
              onCopyFeedback("android:apk-key-hash をコピーしました。")
            }
          ) {
            Icon(Icons.Rounded.ContentCopy, contentDescription = "apk-key-hashをコピー", modifier = Modifier.size(18.dp))
          }
        }
      }
    }
  }
}

@Composable
private fun ClientInfoRow(
  icon: androidx.compose.ui.graphics.vector.ImageVector,
  label: String,
  value: String,
) {
  Row(
    modifier = Modifier.fillMaxWidth().padding(vertical = 2.dp),
    verticalAlignment = Alignment.Top,
    horizontalArrangement = Arrangement.spacedBy(10.dp),
  ) {
    Icon(
      icon,
      contentDescription = null,
      modifier = Modifier.size(18.dp).padding(top = 2.dp),
      tint = MaterialTheme.colorScheme.primary,
    )
    Column(modifier = Modifier.weight(1f)) {
      Text(
        text = label,
        style = MaterialTheme.typography.labelMedium,
        fontWeight = FontWeight.SemiBold,
      )
      Text(
        text = value,
        style = MaterialTheme.typography.bodySmall,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
      )
    }
  }
}
