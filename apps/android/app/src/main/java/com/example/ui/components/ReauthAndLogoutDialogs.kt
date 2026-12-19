package com.example.ui.components

import androidx.compose.foundation.layout.Arrangement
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
import androidx.compose.material.icons.rounded.Fingerprint
import androidx.compose.material.icons.rounded.Key
import androidx.compose.material.icons.rounded.LinkOff
import androidx.compose.material.icons.rounded.Password
import androidx.compose.material.icons.rounded.Security
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import com.example.ui.viewmodel.ReauthPromptState

@Composable
fun ReauthDialog(
  state: ReauthPromptState,
  hasPasskey: Boolean,
  hasTotp: Boolean,
  error: String?,
  isBusy: Boolean,
  onTriggerPasskey: () -> Unit,
  onSubmitCode: (String) -> Unit,
  onDismiss: () -> Unit,
) {
  var usePasskeyMode by remember(state.purpose, state.extra, hasPasskey) {
    mutableStateOf(hasPasskey)
  }
  var code by remember(state.purpose, state.extra) { mutableStateOf("") }

  AlertDialog(
    onDismissRequest = { if (!isBusy) onDismiss() },
    icon = { Icon(Icons.Rounded.Security, contentDescription = null) },
    title = { Text(state.title) },
    text = {
      Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
        if (state.description.isNotBlank()) {
          Text(
            text = state.description,
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
          )
        }

        if (hasPasskey && hasTotp) {
          Row(horizontalArrangement = Arrangement.spacedBy(8.dp), modifier = Modifier.fillMaxWidth()) {
            FilterChip(
              selected = usePasskeyMode,
              onClick = { usePasskeyMode = true },
              leadingIcon = { Icon(Icons.Rounded.Fingerprint, contentDescription = null, modifier = Modifier.size(16.dp)) },
              label = { Text("パスキー") },
              modifier = Modifier.weight(1f).testTag("reauth_mode_passkey"),
            )
            FilterChip(
              selected = !usePasskeyMode,
              onClick = { usePasskeyMode = false },
              leadingIcon = { Icon(Icons.Rounded.Password, contentDescription = null, modifier = Modifier.size(16.dp)) },
              label = { Text("TOTP/コード") },
              modifier = Modifier.weight(1f).testTag("reauth_mode_totp"),
            )
          }
        }

        if (usePasskeyMode && hasPasskey) {
          Surface(
            color = MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.5f),
            shape = RoundedCornerShape(14.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Row(
              modifier = Modifier.padding(12.dp),
              verticalAlignment = Alignment.CenterVertically,
              horizontalArrangement = Arrangement.spacedBy(10.dp),
            ) {
              Icon(
                Icons.Rounded.Key,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.onPrimaryContainer,
              )
              Text(
                text = "登録済みパスキー（生体認証 / 画面ロック）でワンタップ認証します。",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onPrimaryContainer,
              )
            }
          }
        } else {
          Text(
            text = "認証アプリ（TOTP）の6桁コード、またはバックアップコードを入力してください。",
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
          )
          OutlinedTextField(
            value = code,
            onValueChange = { code = it },
            label = { Text("認証コード") },
            placeholder = { Text("000000 / バックアップコード") },
            singleLine = true,
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Ascii),
            modifier = Modifier.fillMaxWidth().testTag("reauth_code_input"),
          )
        }

        if (!error.isNullOrBlank()) {
          Surface(
            color = MaterialTheme.colorScheme.errorContainer,
            shape = RoundedCornerShape(10.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Text(
              text = error,
              style = MaterialTheme.typography.bodySmall,
              color = MaterialTheme.colorScheme.onErrorContainer,
              modifier = Modifier.padding(10.dp),
            )
          }
        }
      }
    },
    confirmButton = {
      if (usePasskeyMode && hasPasskey) {
        Button(
          onClick = onTriggerPasskey,
          enabled = !isBusy,
          modifier = Modifier.testTag("reauth_passkey_button"),
        ) {
          if (isBusy) {
            CircularProgressIndicator(modifier = Modifier.size(16.dp), strokeWidth = 2.dp)
          } else {
            Icon(Icons.Rounded.Fingerprint, contentDescription = null, modifier = Modifier.size(18.dp))
            Spacer(Modifier.width(6.dp))
            Text("端末認証で続行")
          }
        }
      } else {
        Button(
          onClick = { onSubmitCode(code) },
          enabled = !isBusy && code.isNotBlank(),
          modifier = Modifier.testTag("reauth_submit_button"),
        ) {
          if (isBusy) {
            CircularProgressIndicator(modifier = Modifier.size(16.dp), strokeWidth = 2.dp)
          } else {
            Text("認証する")
          }
        }
      }
    },
    dismissButton = {
      TextButton(
        onClick = onDismiss,
        enabled = !isBusy,
        modifier = Modifier.testTag("reauth_cancel_button"),
      ) {
        Text("キャンセル")
      }
    },
  )
}

@Composable
fun LogoutDialog(
  hasSavedDeviceSession: Boolean,
  onLogoutKeepDevice: () -> Unit,
  onLogoutRevokeDevice: () -> Unit,
  onDismiss: () -> Unit,
) {
  AlertDialog(
    onDismissRequest = onDismiss,
    icon = { Icon(Icons.AutoMirrored.Rounded.Logout, contentDescription = null) },
    title = { Text("ログアウト") },
    text = {
      Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
        Text(
          text =
            if (hasSavedDeviceSession) {
              "サーバーセッションを終了します。この端末の画面ロックログイン連携を維持するか、解除して完全にログアウトするかを選択できます。"
            } else {
              "現在のセッションを終了してログアウトしますか？"
            },
          style = MaterialTheme.typography.bodyMedium,
        )
        if (hasSavedDeviceSession) {
          Spacer(Modifier.height(4.dp))
          OutlinedButton(
            onClick = onLogoutRevokeDevice,
            colors =
              ButtonDefaults.outlinedButtonColors(contentColor = MaterialTheme.colorScheme.error),
            modifier = Modifier.fillMaxWidth().testTag("logout_revoke_button"),
          ) {
            Icon(Icons.Rounded.LinkOff, contentDescription = null, modifier = Modifier.size(18.dp))
            Text(" 端末連携を解除してログアウト")
          }
        }
      }
    },
    confirmButton = {
      Button(
        onClick = onLogoutKeepDevice,
        modifier = Modifier.testTag("logout_confirm_button"),
      ) {
        Text(if (hasSavedDeviceSession) "ログアウト（画面ロック維持）" else "ログアウト")
      }
    },
    dismissButton = {
      TextButton(
        onClick = onDismiss,
        modifier = Modifier.testTag("logout_cancel_button"),
      ) {
        Text("キャンセル")
      }
    },
  )
}
