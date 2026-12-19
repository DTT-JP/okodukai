package com.example.ui.screens

import android.os.Build
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.Logout
import androidx.compose.material.icons.rounded.AccountCircle
import androidx.compose.material.icons.rounded.Add
import androidx.compose.material.icons.rounded.Casino
import androidx.compose.material.icons.rounded.ContentCopy
import androidx.compose.material.icons.rounded.DeleteOutline
import androidx.compose.material.icons.rounded.ExpandLess
import androidx.compose.material.icons.rounded.ExpandMore
import androidx.compose.material.icons.rounded.Fingerprint
import androidx.compose.material.icons.rounded.Key
import androidx.compose.material.icons.rounded.LinkOff
import androidx.compose.material.icons.rounded.Lock
import androidx.compose.material.icons.rounded.Palette
import androidx.compose.material.icons.rounded.Password
import androidx.compose.material.icons.rounded.QrCode2
import androidx.compose.material.icons.rounded.Security
import androidx.compose.material.icons.rounded.Smartphone
import androidx.compose.material.icons.rounded.VerifiedUser
import androidx.compose.material.icons.rounded.Visibility
import androidx.compose.material.icons.rounded.VisibilityOff
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.ElevatedCard
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalClipboardManager
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.unit.dp
import com.example.data.model.DeviceSessionInfo
import com.example.data.model.SettingsData
import com.example.security.PasskeyHelper
import com.example.ui.components.QrCodeImage
import com.example.ui.theme.LocalFinancialColors
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.util.Formatters

@Composable
fun DeviceLockAndLogoutCard(
  username: String,
  hasSavedDeviceSession: Boolean,
  hasSessionPasswordInRam: Boolean,
  deviceSessions: List<DeviceSessionInfo>,
  isOffline: Boolean,
  onRequestBiometricPasswordAction: (title: String, subtitle: String, (String) -> Unit) -> Unit,
  onEnrollDevice: (currentPassword: String) -> Unit,
  onRevokeDevice: (Int) -> Unit,
  onRevokeAllDevices: (currentPassword: String) -> Unit,
  onRequestLogout: () -> Unit,
) {
  SettingsSectionCard(
    title = "アカウント・画面ロック連携",
    icon = Icons.Rounded.Fingerprint,
    badgeText = if (hasSavedDeviceSession) "連携済み" else "未連携",
  ) {
    // Prominent larger user profile row
    if (username.isNotBlank()) {
      Surface(
        color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.72f),
        shape = RoundedCornerShape(14.dp),
        modifier = Modifier.fillMaxWidth(),
      ) {
        Row(
          modifier = Modifier.padding(horizontal = 14.dp, vertical = 10.dp),
          verticalAlignment = Alignment.CenterVertically,
          horizontalArrangement = Arrangement.spacedBy(10.dp),
        ) {
          Icon(
            Icons.Rounded.AccountCircle,
            contentDescription = null,
            modifier = Modifier.size(28.dp),
            tint = MaterialTheme.colorScheme.onSecondaryContainer,
          )
          Column(modifier = Modifier.weight(1f)) {
            Text(
              text = username,
              style = MaterialTheme.typography.titleMedium,
              fontWeight = FontWeight.Bold,
              color = MaterialTheme.colorScheme.onSecondaryContainer,
            )
            Text(
              text =
                if (hasSessionPasswordInRam) "セッション認証キャッシュ有効（端末認証のみで設定操作可能）"
                else "画面ロック復帰モード（パスワード操作時は必要に応じ確認）",
              style = MaterialTheme.typography.labelSmall,
              color = MaterialTheme.colorScheme.onSecondaryContainer.copy(alpha = 0.85f),
            )
          }
        }
      }
    }

    Surface(
      color =
        if (hasSavedDeviceSession) MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.6f)
        else MaterialTheme.colorScheme.surfaceVariant,
      shape = RoundedCornerShape(14.dp),
      modifier = Modifier.fillMaxWidth(),
    ) {
      Row(
        modifier = Modifier.padding(12.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(10.dp),
      ) {
        Icon(
          Icons.Rounded.Fingerprint,
          contentDescription = null,
          tint =
            if (hasSavedDeviceSession) MaterialTheme.colorScheme.onPrimaryContainer
            else MaterialTheme.colorScheme.onSurfaceVariant,
        )
        Column(modifier = Modifier.weight(1f)) {
          Text(
            text =
              if (hasSavedDeviceSession) "画面ロックログイン: 有効（Keystore暗号化保存中）"
              else "画面ロックログイン: 未登録",
            style = MaterialTheme.typography.labelLarge,
            fontWeight = FontWeight.Bold,
          )
          Text(
            text = "パスワードを端末へ保存せず、画面ロック認証と長期デバイストークンで安全にログインします。",
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
          )
        }
      }
    }

    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
      Button(
        onClick = {
          onRequestBiometricPasswordAction(
            "画面ロック連携を登録",
            "端末の画面ロックで認証してデバイスセッションを発行します。",
          ) { pw -> onEnrollDevice(pw) }
        },
        enabled = !isOffline,
        modifier = Modifier.weight(1f).testTag("settings_enroll_device_btn"),
      ) {
        Icon(Icons.Rounded.Fingerprint, contentDescription = null, modifier = Modifier.size(16.dp))
        Spacer(Modifier.width(4.dp))
        Text(if (hasSavedDeviceSession) "端末登録を更新" else "この端末を登録")
      }
      OutlinedButton(
        onClick = onRequestLogout,
        colors = ButtonDefaults.outlinedButtonColors(contentColor = MaterialTheme.colorScheme.error),
        modifier = Modifier.weight(1f).testTag("settings_logout_btn"),
      ) {
        Icon(
          Icons.AutoMirrored.Rounded.Logout,
          contentDescription = null,
          modifier = Modifier.size(16.dp),
        )
        Spacer(Modifier.width(4.dp))
        Text("ログアウト")
      }
    }

    if (deviceSessions.isNotEmpty()) {
      HorizontalDivider()
      Text(
        text = "連携中のネイティブ端末 (${deviceSessions.size})",
        style = MaterialTheme.typography.labelLarge,
        fontWeight = FontWeight.SemiBold,
      )
      deviceSessions.forEach { ds ->
        Row(
          modifier = Modifier.fillMaxWidth().padding(vertical = 4.dp),
          verticalAlignment = Alignment.CenterVertically,
        ) {
          Icon(
            Icons.Rounded.Smartphone,
            contentDescription = null,
            modifier = Modifier.size(20.dp),
            tint = MaterialTheme.colorScheme.onSurfaceVariant,
          )
          Spacer(Modifier.width(8.dp))
          Column(modifier = Modifier.weight(1f)) {
            Text(ds.deviceName, style = MaterialTheme.typography.bodyMedium)
            Text(
              text =
                "期限: ${Formatters.formatYmdSlash(ds.expiresAt)}" +
                  (ds.lastUsedAt?.let { " / 最終利用: ${Formatters.formatYmdSlash(it)}" } ?: ""),
              style = MaterialTheme.typography.labelSmall,
              color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
          }
          IconButton(onClick = { onRevokeDevice(ds.id) }, enabled = !isOffline) {
            Icon(
              Icons.Rounded.LinkOff,
              contentDescription = "連携解除",
              tint = MaterialTheme.colorScheme.error,
              modifier = Modifier.size(20.dp),
            )
          }
        }
      }
      TextButton(
        onClick = {
          onRequestBiometricPasswordAction(
            "全端末の連携を解除",
            "すべての登録済みネイティブ端末のセッションを無効化します。",
          ) { pw -> onRevokeAllDevices(pw) }
        },
        enabled = !isOffline,
        colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
      ) {
        Text("すべての端末連携を解除")
      }
    }
  }
}

@Composable
fun ThemeAndAccountCard(
  data: SettingsData?,
  themeMode: String,
  onSelectTheme: (String) -> Unit,
  onStartPasswordChange: () -> Unit,
  onSubmitPasswordChange: (cur: String, newPw: String, confirmPw: String) -> Unit,
  onCancelTransient: () -> Unit,
  onCopyFeedback: (String) -> Unit,
) {
  val clipboard = LocalClipboardManager.current
  val finColors = LocalFinancialColors.current
  var checkerPw by remember { mutableStateOf("") }
  var showCheckerPw by remember { mutableStateOf(false) }

  SettingsSectionCard(
    title = "テーマ設定",
    icon = Icons.Rounded.Palette,
  ) {
    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
      listOf("system" to "システム連動", "dark" to "ダーク", "light" to "ライト").forEach { (k, lbl) ->
        FilterChip(
          selected = themeMode == k,
          onClick = { onSelectTheme(k) },
          label = { Text(lbl) },
          modifier = Modifier.weight(1f).testTag("theme_chip_$k"),
        )
      }
    }
  }

  if (data != null) {
    SettingsSectionCard(
      title = "アカウント・パスワード管理",
      icon = Icons.Rounded.Password,
      initiallyExpanded = false,
    ) {
      Surface(
        color = MaterialTheme.colorScheme.surfaceContainerHighest.copy(alpha = 0.5f),
        shape = RoundedCornerShape(14.dp),
        modifier = Modifier.fillMaxWidth(),
      ) {
        Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
          Text(
            text = "パスワード強度チェッカー（端末内計算のみ）",
            style = MaterialTheme.typography.labelMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
          )
          OutlinedTextField(
            value = checkerPw,
            onValueChange = { checkerPw = it },
            label = { Text("強度確認・生成欄") },
            singleLine = true,
            visualTransformation =
              if (showCheckerPw) VisualTransformation.None else PasswordVisualTransformation(),
            trailingIcon = {
              IconButton(onClick = { showCheckerPw = !showCheckerPw }) {
                Icon(
                  if (showCheckerPw) Icons.Rounded.Visibility else Icons.Rounded.VisibilityOff,
                  contentDescription = if (showCheckerPw) "パスワードを隠す" else "パスワードを表示",
                )
              }
            },
            modifier = Modifier.fillMaxWidth(),
          )
          val strength = Formatters.evaluatePasswordStrength(checkerPw)
          val meterColor =
            when (strength.level) {
              3 -> finColors.income
              2 -> finColors.expense
              1 -> MaterialTheme.colorScheme.error
              else -> MaterialTheme.colorScheme.outline
            }
          Row(
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(8.dp),
          ) {
            LinearProgressIndicator(
              progress = { strength.scorePct },
              modifier = Modifier.weight(1f).height(6.dp),
              color = meterColor,
            )
            Text(strength.label, style = MaterialTheme.typography.labelSmall, color = meterColor)
          }
          Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            OutlinedButton(
              onClick = { checkerPw = Formatters.generateStrongPassword(20) },
              modifier = Modifier.weight(1f),
            ) {
              Icon(Icons.Rounded.Casino, contentDescription = null, modifier = Modifier.size(16.dp))
              Spacer(Modifier.width(4.dp))
              Text("強力PW生成", maxLines = 1)
            }
            OutlinedButton(
              onClick = {
                if (checkerPw.isNotEmpty()) {
                  clipboard.setText(AnnotatedString(checkerPw))
                  onCopyFeedback("パスワードをコピーしました。")
                }
              },
              enabled = checkerPw.isNotEmpty(),
              modifier = Modifier.weight(1f),
            ) {
              Icon(
                Icons.Rounded.ContentCopy,
                contentDescription = null,
                modifier = Modifier.size(16.dp),
              )
              Spacer(Modifier.width(4.dp))
              Text("コピー", maxLines = 1)
            }
          }
        }
      }

      if (data.reauthDone == "password_change" && data.reauthValidPasswordChange) {
        var curPw by remember { mutableStateOf("") }
        var newPw by remember { mutableStateOf("") }
        var confirmPw by remember { mutableStateOf("") }
        var showCur by remember { mutableStateOf(false) }
        var showNew by remember { mutableStateOf(false) }
        var showConf by remember { mutableStateOf(false) }
        Surface(
          color = MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.4f),
          shape = RoundedCornerShape(14.dp),
          modifier = Modifier.fillMaxWidth(),
        ) {
          Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(
              "新しいパスワードを設定",
              style = MaterialTheme.typography.titleSmall,
              fontWeight = FontWeight.Bold,
            )
            OutlinedTextField(
              value = curPw,
              onValueChange = { curPw = it },
              label = { Text("現在のパスワード") },
              visualTransformation =
                if (showCur) VisualTransformation.None else PasswordVisualTransformation(),
              trailingIcon = {
                IconButton(onClick = { showCur = !showCur }) {
                  Icon(
                    if (showCur) Icons.Rounded.Visibility else Icons.Rounded.VisibilityOff,
                    contentDescription = if (showCur) "隠す" else "表示",
                  )
                }
              },
              singleLine = true,
              modifier = Modifier.fillMaxWidth(),
            )
            OutlinedTextField(
              value = newPw,
              onValueChange = { newPw = it },
              label = { Text("新しいパスワード（8文字以上）") },
              visualTransformation =
                if (showNew) VisualTransformation.None else PasswordVisualTransformation(),
              trailingIcon = {
                IconButton(onClick = { showNew = !showNew }) {
                  Icon(
                    if (showNew) Icons.Rounded.Visibility else Icons.Rounded.VisibilityOff,
                    contentDescription = if (showNew) "隠す" else "表示",
                  )
                }
              },
              singleLine = true,
              modifier = Modifier.fillMaxWidth(),
            )
            OutlinedTextField(
              value = confirmPw,
              onValueChange = { confirmPw = it },
              label = { Text("新しいパスワード（確認）") },
              visualTransformation =
                if (showConf) VisualTransformation.None else PasswordVisualTransformation(),
              trailingIcon = {
                IconButton(onClick = { showConf = !showConf }) {
                  Icon(
                    if (showConf) Icons.Rounded.Visibility else Icons.Rounded.VisibilityOff,
                    contentDescription = if (showConf) "隠す" else "表示",
                  )
                }
              },
              singleLine = true,
              modifier = Modifier.fillMaxWidth(),
            )
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
              OutlinedButton(onClick = onCancelTransient, modifier = Modifier.weight(1f)) {
                Text("キャンセル")
              }
              Button(
                onClick = { onSubmitPasswordChange(curPw, newPw, confirmPw) },
                enabled = curPw.isNotEmpty() && newPw.length >= 8 && confirmPw == newPw,
                modifier = Modifier.weight(1f),
              ) {
                Text("保存する")
              }
            }
          }
        }
      } else if (data.hasAny2fa) {
        Button(
          onClick = onStartPasswordChange,
          modifier = Modifier.testTag("settings_change_pw_btn"),
        ) {
          Icon(Icons.Rounded.Lock, contentDescription = null, modifier = Modifier.size(16.dp))
          Spacer(Modifier.width(6.dp))
          Text("パスワードを変更する")
        }
      } else {
        Text(
          text = "パスワード変更には2段階認証（TOTP）またはパスキーの設定が必要です。",
          style = MaterialTheme.typography.bodySmall,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
      }
    }
  }
}

@Composable
fun TotpAndPasskeySection(
  data: SettingsData,
  onRequestBiometricPasswordAction: (title: String, subtitle: String, (String) -> Unit) -> Unit,
  onStartCreatePasskey: (deviceName: String, currentPassword: String) -> Unit,
  onSetupTotp: (currentPassword: String) -> Unit,
  onVerifyTotpSetup: (code: String) -> Unit,
  onCancelTotpSetup: () -> Unit,
  onDisableTotp: () -> Unit,
  onResetTotp: () -> Unit,
  onRegenBackupCodes: () -> Unit,
  onDeletePasskey: (Int) -> Unit,
  onRegisterTrustedDevice: (deviceName: String, currentPassword: String) -> Unit,
  onSaveTrustedDeviceEnabled: (currentPassword: String, enabled: Boolean) -> Unit,
  onDeleteTrustedDevice: (Int) -> Unit,
  onCopyFeedback: (String) -> Unit,
) {
  val context = LocalContext.current
  val clipboard = LocalClipboardManager.current
  val finColors = LocalFinancialColors.current
  var showDisableConfirm by remember { mutableStateOf(false) }

  // Passkey card (for Android CredentialManager + WebAuthn Reauth / 2FA)
  val defaultDeviceName = remember {
    "${Build.MANUFACTURER} ${Build.MODEL}".trim().ifBlank { "Android" }.take(60)
  }
  var passkeyName by remember { mutableStateOf(defaultDeviceName) }
  val signingInfo = remember { PasskeyHelper.getApkSigningInfo(context) }

  SettingsSectionCard(
    title = "パスキー（端末認証で再認証・ログイン）",
    icon = Icons.Rounded.Key,
    badgeText = if (data.passkeys.isNotEmpty()) "${data.passkeys.size}件" else "未登録",
  ) {
    Text(
      text = "パスキーを登録すると、エクスポートや設定変更、2段階認証でTOTPを入力せず端末認証だけで進められます。",
      style = MaterialTheme.typography.bodySmall,
      color = MaterialTheme.colorScheme.onSurfaceVariant,
    )

    OutlinedTextField(
      value = passkeyName,
      onValueChange = { if (it.length <= 60) passkeyName = it },
      label = { Text("登録するパスキー名") },
      leadingIcon = { Icon(Icons.Rounded.Smartphone, contentDescription = null) },
      singleLine = true,
      modifier = Modifier.fillMaxWidth().testTag("settings_passkey_name_input"),
    )

    Button(
      onClick = {
        val label = passkeyName.trim().ifBlank { defaultDeviceName }
        onRequestBiometricPasswordAction(
          "パスキーを登録",
          "画面ロックで本人確認後、端末にパスキーを登録します。",
        ) { pw -> onStartCreatePasskey(label, pw) }
      },
      modifier = Modifier.fillMaxWidth().testTag("settings_create_passkey_btn"),
    ) {
      Icon(Icons.Rounded.Add, contentDescription = null, modifier = Modifier.size(18.dp))
      Spacer(Modifier.width(6.dp))
      Text("この端末でパスキーを登録する")
    }

    if (data.passkeys.isNotEmpty()) {
      HorizontalDivider()
      data.passkeys.forEach { pk ->
        Row(
          modifier = Modifier.fillMaxWidth(),
          verticalAlignment = Alignment.CenterVertically,
        ) {
          Icon(
            Icons.Rounded.Key,
            contentDescription = null,
            modifier = Modifier.size(18.dp),
            tint = MaterialTheme.colorScheme.primary,
          )
          Spacer(Modifier.width(8.dp))
          Column(modifier = Modifier.weight(1f)) {
            Text(pk.deviceName, style = MaterialTheme.typography.bodyMedium, fontWeight = FontWeight.Medium)
            Text(
              "登録: ${Formatters.formatYmdSlash(pk.createdAt)}" +
                (pk.lastUsedAt?.let { " / 最終利用: ${Formatters.formatYmdSlash(it)}" } ?: ""),
              style = MaterialTheme.typography.labelSmall,
              color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
          }
          IconButton(onClick = { onDeletePasskey(pk.id) }) {
            Icon(
              Icons.Rounded.DeleteOutline,
              contentDescription = "パスキー削除",
              tint = MaterialTheme.colorScheme.error,
              modifier = Modifier.size(20.dp),
            )
          }
        }
      }
    }

    if (data.rpId.isNotBlank() && signingInfo.apkKeyHashOrigin.isNotBlank()) {
      Surface(
        color = MaterialTheme.colorScheme.surfaceContainerHighest.copy(alpha = 0.55f),
        shape = RoundedCornerShape(12.dp),
        modifier = Modifier.fillMaxWidth(),
      ) {
        Row(
          modifier = Modifier.padding(10.dp),
          verticalAlignment = Alignment.CenterVertically,
          horizontalArrangement = Arrangement.spacedBy(8.dp),
        ) {
          Column(modifier = Modifier.weight(1f)) {
            Text(
              text = "サーバー RP ID: ${data.rpId}",
              style = MaterialTheme.typography.labelSmall,
              fontWeight = FontWeight.SemiBold,
            )
            Text(
              text = "assetlinks用ハッシュ: ${signingInfo.apkKeyHashOrigin}",
              style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
              color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
          }
          IconButton(
            onClick = {
              clipboard.setText(AnnotatedString(signingInfo.apkKeyHashOrigin))
              onCopyFeedback("apk-key-hash をコピーしました。")
            }
          ) {
            Icon(Icons.Rounded.ContentCopy, contentDescription = "ハッシュをコピー", modifier = Modifier.size(18.dp))
          }
        }
      }
    }
  }

  // TOTP Section
  SettingsSectionCard(
    title = "2段階認証（認証アプリ TOTP）",
    icon = Icons.Rounded.Security,
    badgeText = if (data.has2fa) "有効" else "未設定",
    initiallyExpanded = !data.has2fa || data.totpSetup || data.showBackup,
  ) {
    when {
      data.showBackup && data.backupCodes.isNotEmpty() -> {
        Surface(
          color = MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.6f),
          shape = RoundedCornerShape(14.dp),
          modifier = Modifier.fillMaxWidth(),
        ) {
          Column(modifier = Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(
              "バックアップコードを安全な場所に保存してください（再表示不可）",
              style = MaterialTheme.typography.titleSmall,
              fontWeight = FontWeight.Bold,
            )
            data.backupCodes.chunked(2).forEach { pair ->
              Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                pair.forEach { code ->
                  Surface(
                    color = MaterialTheme.colorScheme.surface,
                    shape = RoundedCornerShape(8.dp),
                    modifier = Modifier.weight(1f),
                  ) {
                    Text(
                      text = code,
                      style = MaterialTheme.typography.bodyMedium.merge(MonoNumberStyle),
                      modifier = Modifier.padding(8.dp),
                    )
                  }
                }
              }
            }
            OutlinedButton(
              onClick = {
                clipboard.setText(AnnotatedString(data.backupCodes.joinToString("\n")))
                onCopyFeedback("バックアップコードをコピーしました。")
              }
            ) {
              Icon(Icons.Rounded.ContentCopy, contentDescription = null, modifier = Modifier.size(16.dp))
              Spacer(Modifier.width(6.dp))
              Text("すべてコピー")
            }
          }
        }
      }
      data.totpSetup && data.totpSecret.isNotBlank() -> {
        var code by remember { mutableStateOf("") }
        var showManual by remember { mutableStateOf(false) }
        Column(
          horizontalAlignment = Alignment.CenterHorizontally,
          verticalArrangement = Arrangement.spacedBy(10.dp),
          modifier = Modifier.fillMaxWidth(),
        ) {
          Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
            Icon(Icons.Rounded.QrCode2, contentDescription = null, tint = MaterialTheme.colorScheme.primary)
            Text(
              "Step 1: 認証アプリでQRコードをスキャン",
              style = MaterialTheme.typography.bodyMedium,
              fontWeight = FontWeight.Medium,
            )
          }
          if (data.totpUri.isNotBlank()) {
            QrCodeImage(content = data.totpUri, size = 180.dp)
          }
          TextButton(onClick = { showManual = !showManual }) {
            Text(if (showManual) "手動入力情報を隠す" else "QRが読めない場合（手動入力情報）")
          }
          if (showManual) {
            Surface(
              color = MaterialTheme.colorScheme.surfaceContainerHighest,
              shape = RoundedCornerShape(12.dp),
              modifier = Modifier.fillMaxWidth(),
            ) {
              Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                Text("発行者: ${data.totpIssuer}", style = MaterialTheme.typography.bodySmall)
                Text("アカウント: ${data.username}", style = MaterialTheme.typography.bodySmall)
                Row(verticalAlignment = Alignment.CenterVertically) {
                  Text(
                    "シークレット: ${data.totpSecret}",
                    style = MaterialTheme.typography.bodySmall.merge(MonoNumberStyle),
                    modifier = Modifier.weight(1f),
                  )
                  IconButton(
                    onClick = {
                      clipboard.setText(AnnotatedString(data.totpSecret))
                      onCopyFeedback("シークレットキーをコピーしました。")
                    }
                  ) {
                    Icon(Icons.Rounded.ContentCopy, contentDescription = "コピー", modifier = Modifier.size(16.dp))
                  }
                }
              }
            }
          }
          OutlinedTextField(
            value = code,
            onValueChange = { code = it.filter { ch -> ch.isDigit() }.take(6) },
            label = { Text("Step 2: アプリの6桁コード") },
            placeholder = { Text("000000") },
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
            singleLine = true,
            modifier = Modifier.fillMaxWidth().testTag("totp_verify_input"),
          )
          Row(horizontalArrangement = Arrangement.spacedBy(8.dp), modifier = Modifier.fillMaxWidth()) {
            OutlinedButton(onClick = onCancelTotpSetup, modifier = Modifier.weight(1f)) {
              Text("キャンセル")
            }
            Button(
              onClick = { onVerifyTotpSetup(code) },
              enabled = code.length == 6,
              modifier = Modifier.weight(1f).testTag("totp_verify_submit"),
            ) {
              Text("有効化")
            }
          }
        }
      }
      data.has2fa || data.totpBroken -> {
        Text(
          text =
            if (data.totpBroken) "2段階認証データを読み取れません。再設定または無効化してください。"
            else "TOTP 2段階認証は有効です",
          style = MaterialTheme.typography.bodyMedium,
          fontWeight = FontWeight.SemiBold,
          color = if (data.totpBroken) MaterialTheme.colorScheme.error else finColors.income,
        )
        Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
          OutlinedButton(onClick = onResetTotp, modifier = Modifier.fillMaxWidth()) {
            Text("2段階認証を再設定する (再認証)")
          }
          OutlinedButton(onClick = onRegenBackupCodes, modifier = Modifier.fillMaxWidth()) {
            Text("バックアップコードを再生成 (再認証)")
          }
          OutlinedButton(
            onClick = { showDisableConfirm = true },
            colors = ButtonDefaults.outlinedButtonColors(contentColor = MaterialTheme.colorScheme.error),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Text("TOTP（認証アプリ）を無効にする")
          }
        }
      }
      else -> {
        Text(
          text = "Google Authenticator / Authy 等で6桁コード認証を設定できます。",
          style = MaterialTheme.typography.bodySmall,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        Button(
          onClick = {
            onRequestBiometricPasswordAction(
              "TOTP 2段階認証を開始",
              "画面ロックで認証してTOTPセットアップを開始します。",
            ) { pw -> onSetupTotp(pw) }
          },
          modifier = Modifier.testTag("settings_setup_totp_btn"),
        ) {
          Icon(Icons.Rounded.QrCode2, contentDescription = null, modifier = Modifier.size(18.dp))
          Spacer(Modifier.width(6.dp))
          Text("2段階認証を設定する")
        }
      }
    }
  }

  // Passwordless Trusted Devices Card
  SettingsSectionCard(
    title = "信頼済みデバイス（パスワード入力不要）",
    icon = Icons.Rounded.VerifiedUser,
    badgeText = if (data.trustedDeviceEnabled) "有効" else "無効",
    initiallyExpanded = data.trustedDevices.isNotEmpty() || data.trustedDeviceEnabled,
  ) {
    Surface(
      color = MaterialTheme.colorScheme.surfaceContainerHighest.copy(alpha = 0.55f),
      shape = RoundedCornerShape(14.dp),
      modifier = Modifier.fillMaxWidth(),
    ) {
      Row(
        modifier = Modifier.padding(horizontal = 12.dp, vertical = 10.dp),
        verticalAlignment = Alignment.CenterVertically,
      ) {
        Column(modifier = Modifier.weight(1f)) {
          Text(
            text = "信頼済みデバイス機能を有効化",
            style = MaterialTheme.typography.labelLarge,
            fontWeight = FontWeight.SemiBold,
          )
          Text(
            text = "画面ロック認証のみで保存・登録ができます（都度パスワード入力は不要です）。",
            style = MaterialTheme.typography.labelSmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
          )
        }
        Spacer(Modifier.width(8.dp))
        Switch(
          checked = data.trustedDeviceEnabled,
          onCheckedChange = { nextEnabled ->
            onRequestBiometricPasswordAction(
              "信頼済みデバイス設定の変更",
              "端末の画面ロックで認証して設定を更新します。",
            ) { pw -> onSaveTrustedDeviceEnabled(pw, nextEnabled) }
          },
          modifier = Modifier.testTag("settings_trusted_device_switch"),
        )
      }
    }

    if (data.trustedDeviceEnabled) {
      OutlinedButton(
        onClick = {
          onRequestBiometricPasswordAction(
            "信頼済みデバイスとして登録",
            "画面ロックで認証して「${defaultDeviceName}」を信頼済みデバイスに追加します。",
          ) { pw -> onRegisterTrustedDevice(defaultDeviceName, pw) }
        },
        modifier = Modifier.fillMaxWidth().testTag("settings_add_trusted_device_btn"),
      ) {
        Icon(Icons.Rounded.Add, contentDescription = null, modifier = Modifier.size(18.dp))
        Spacer(Modifier.width(6.dp))
        Text("この端末を信頼済みデバイスに追加")
      }
    }

    if (data.trustedDevices.isNotEmpty()) {
      HorizontalDivider()
      data.trustedDevices.forEach { td ->
        Row(
          modifier = Modifier.fillMaxWidth(),
          verticalAlignment = Alignment.CenterVertically,
        ) {
          Icon(
            Icons.Rounded.Smartphone,
            contentDescription = null,
            modifier = Modifier.size(18.dp),
            tint = MaterialTheme.colorScheme.onSurfaceVariant,
          )
          Spacer(Modifier.width(8.dp))
          Column(modifier = Modifier.weight(1f)) {
            Text(td.deviceName, style = MaterialTheme.typography.bodyMedium)
            Text(
              "期限: ${Formatters.formatYmdSlash(td.expiresAt)}" +
                (td.lastUsedAt?.let { " / 最終利用: ${Formatters.formatYmdSlash(it)}" } ?: ""),
              style = MaterialTheme.typography.labelSmall,
              color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
          }
          IconButton(onClick = { onDeleteTrustedDevice(td.id) }) {
            Icon(
              Icons.Rounded.DeleteOutline,
              contentDescription = "信頼済みデバイス削除",
              tint = MaterialTheme.colorScheme.error,
              modifier = Modifier.size(20.dp),
            )
          }
        }
      }
    }
  }

  if (showDisableConfirm) {
    AlertDialog(
      onDismissRequest = { showDisableConfirm = false },
      icon = { Icon(Icons.Rounded.Security, contentDescription = null, tint = MaterialTheme.colorScheme.error) },
      title = { Text("TOTPを無効化") },
      text = { Text("TOTP（認証アプリ）を無効にしますか？バックアップコードも無効になります。") },
      confirmButton = {
        TextButton(
          onClick = {
            showDisableConfirm = false
            onDisableTotp()
          }
        ) {
          Text("無効にする", color = MaterialTheme.colorScheme.error)
        }
      },
      dismissButton = { TextButton(onClick = { showDisableConfirm = false }) { Text("キャンセル") } },
    )
  }
}

@Composable
fun SettingsSectionCard(
  title: String,
  icon: ImageVector? = null,
  isDanger: Boolean = false,
  badgeText: String? = null,
  initiallyExpanded: Boolean = true,
  content: @Composable () -> Unit,
) {
  var expanded by remember(title) { mutableStateOf(initiallyExpanded) }

  ElevatedCard(
    colors =
      CardDefaults.elevatedCardColors(
        containerColor =
          if (isDanger) MaterialTheme.colorScheme.errorContainer.copy(alpha = 0.28f)
          else MaterialTheme.colorScheme.surfaceContainerLow
      ),
    shape = RoundedCornerShape(22.dp),
    modifier = Modifier.fillMaxWidth(),
  ) {
    Column(modifier = Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
      Row(
        modifier =
          Modifier.fillMaxWidth()
            .clickable { expanded = !expanded }
            .padding(vertical = 2.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(10.dp),
      ) {
        if (icon != null) {
          Surface(
            color =
              if (isDanger) MaterialTheme.colorScheme.error.copy(alpha = 0.14f)
              else MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.8f),
            shape = RoundedCornerShape(10.dp),
            modifier = Modifier.size(32.dp),
          ) {
            Box(contentAlignment = Alignment.Center) {
              Icon(
                icon,
                contentDescription = null,
                modifier = Modifier.size(18.dp),
                tint =
                  if (isDanger) MaterialTheme.colorScheme.error
                  else MaterialTheme.colorScheme.onPrimaryContainer,
              )
            }
          }
        }
        Text(
          text = title,
          style = MaterialTheme.typography.titleSmall,
          fontWeight = FontWeight.Bold,
          color = if (isDanger) MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.onSurface,
          modifier = Modifier.weight(1f),
        )
        if (!badgeText.isNullOrBlank()) {
          Surface(
            color =
              if (isDanger) MaterialTheme.colorScheme.error.copy(alpha = 0.15f)
              else MaterialTheme.colorScheme.secondaryContainer,
            shape = RoundedCornerShape(8.dp),
          ) {
            Text(
              text = badgeText,
              style = MaterialTheme.typography.labelSmall,
              fontWeight = FontWeight.SemiBold,
              color =
                if (isDanger) MaterialTheme.colorScheme.error
                else MaterialTheme.colorScheme.onSecondaryContainer,
              modifier = Modifier.padding(horizontal = 8.dp, vertical = 2.dp),
            )
          }
        }
        Icon(
          imageVector = if (expanded) Icons.Rounded.ExpandLess else Icons.Rounded.ExpandMore,
          contentDescription = if (expanded) "折りたたむ" else "展開する",
          tint = MaterialTheme.colorScheme.onSurfaceVariant,
        )
      }

      AnimatedVisibility(visible = expanded) {
        Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
          content()
        }
      }
    }
  }
}

@Composable
fun PasswordPromptModal(
  title: String,
  description: String,
  confirmLabel: String = "続行",
  onConfirm: (String) -> Unit,
  onDismiss: () -> Unit,
) {
  var pw by remember { mutableStateOf("") }
  var showPw by remember { mutableStateOf(false) }

  AlertDialog(
    onDismissRequest = onDismiss,
    icon = { Icon(Icons.Rounded.Lock, contentDescription = null) },
    title = { Text(title) },
    text = {
      Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
        Text(description, style = MaterialTheme.typography.bodySmall)
        OutlinedTextField(
          value = pw,
          onValueChange = { pw = it },
          label = { Text("現在のパスワード（1回のみ確認）") },
          visualTransformation =
            if (showPw) VisualTransformation.None else PasswordVisualTransformation(),
          trailingIcon = {
            IconButton(onClick = { showPw = !showPw }) {
              Icon(
                if (showPw) Icons.Rounded.Visibility else Icons.Rounded.VisibilityOff,
                contentDescription = if (showPw) "隠す" else "表示",
              )
            }
          },
          singleLine = true,
          modifier = Modifier.fillMaxWidth().testTag("modal_password_input"),
        )
      }
    },
    confirmButton = {
      Button(
        onClick = { onConfirm(pw) },
        enabled = pw.isNotEmpty(),
        modifier = Modifier.testTag("modal_password_confirm"),
      ) {
        Text(confirmLabel)
      }
    },
    dismissButton = { TextButton(onClick = onDismiss) { Text("キャンセル") } },
  )
}
