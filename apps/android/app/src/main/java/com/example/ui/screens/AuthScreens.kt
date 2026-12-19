package com.example.ui.screens

import android.content.Intent
import android.provider.Settings
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.foundation.Image
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.Login
import androidx.compose.material.icons.rounded.AccountBalanceWallet
import androidx.compose.material.icons.rounded.AccountCircle
import androidx.compose.material.icons.rounded.CheckCircle
import androidx.compose.material.icons.rounded.Dns
import androidx.compose.material.icons.rounded.ExpandLess
import androidx.compose.material.icons.rounded.ExpandMore
import androidx.compose.material.icons.rounded.Fingerprint
import androidx.compose.material.icons.rounded.Key
import androidx.compose.material.icons.rounded.Lock
import androidx.compose.material.icons.rounded.Password
import androidx.compose.material.icons.rounded.Person
import androidx.compose.material.icons.rounded.PersonAdd
import androidx.compose.material.icons.rounded.Security
import androidx.compose.material.icons.rounded.Shield
import androidx.compose.material.icons.rounded.Sync
import androidx.compose.material.icons.rounded.Visibility
import androidx.compose.material.icons.rounded.VisibilityOff
import androidx.compose.material3.Button
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.CircularProgressIndicator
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
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import com.example.R
import com.example.security.BiometricAuthHelper
import com.example.security.ScreenLockAvailability
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.viewmodel.MigrationUiState

@Composable
fun LockScreen(
  username: String,
  serverUrl: String,
  isBusy: Boolean,
  errorMessage: String?,
  autoPrompt: Boolean,
  onConsumeAutoPrompt: () -> Unit,
  onTriggerBiometric: () -> Unit,
  onUsePasswordLogin: () -> Unit,
  onSwitchAccount: () -> Unit,
) {
  val context = LocalContext.current
  val lockAvailability = remember { BiometricAuthHelper.checkAvailability(context) }

  LaunchedEffect(autoPrompt, lockAvailability) {
    if (autoPrompt) {
      onConsumeAutoPrompt()
      if (lockAvailability == ScreenLockAvailability.READY) {
        onTriggerBiometric()
      }
    }
  }

  AuthCenteredFrame { showHero ->
    if (showHero) {
      Image(
        painter = painterResource(id = R.drawable.img_wallet_hero_1797588330826),
        contentDescription = "お小遣い帳セキュリティバナー",
        contentScale = ContentScale.Crop,
        modifier =
          Modifier.fillMaxWidth()
            .height(144.dp)
            .clip(RoundedCornerShape(24.dp)),
      )
      Spacer(Modifier.height(16.dp))
    }

    ElevatedCard(
      colors =
        CardDefaults.elevatedCardColors(
          containerColor = MaterialTheme.colorScheme.surfaceContainerLow
        ),
      shape = RoundedCornerShape(28.dp),
      modifier = Modifier.fillMaxWidth(),
    ) {
      Column(
        modifier = Modifier.padding(24.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(12.dp),
      ) {
        Surface(
          color = MaterialTheme.colorScheme.primaryContainer,
          shape = RoundedCornerShape(18.dp),
          modifier = Modifier.size(60.dp),
        ) {
          Box(contentAlignment = Alignment.Center) {
            Icon(
              Icons.Rounded.Fingerprint,
              contentDescription = null,
              modifier = Modifier.size(34.dp),
              tint = MaterialTheme.colorScheme.onPrimaryContainer,
            )
          }
        }

        Text(
          text = "お小遣い帳",
          style = MaterialTheme.typography.headlineSmall,
          fontWeight = FontWeight.Bold,
        )

        // Larger, readable account pill
        Surface(
          color = MaterialTheme.colorScheme.secondaryContainer,
          shape = RoundedCornerShape(16.dp),
        ) {
          Row(
            modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(8.dp),
          ) {
            Icon(
              Icons.Rounded.AccountCircle,
              contentDescription = null,
              modifier = Modifier.size(22.dp),
              tint = MaterialTheme.colorScheme.onSecondaryContainer,
            )
            Text(
              text = username,
              style = MaterialTheme.typography.titleMedium,
              fontWeight = FontWeight.SemiBold,
              color = MaterialTheme.colorScheme.onSecondaryContainer,
            )
          }
        }

        Text(
          text = "端末の画面ロック（生体認証 / PIN / パターン）で安全にログインします（オフライン時は端末キャッシュで表示）。",
          style = MaterialTheme.typography.bodySmall,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
          textAlign = TextAlign.Center,
        )

        if (!errorMessage.isNullOrBlank()) {
          Surface(
            color = MaterialTheme.colorScheme.errorContainer,
            shape = RoundedCornerShape(14.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Text(
              text = errorMessage,
              style = MaterialTheme.typography.bodySmall,
              color = MaterialTheme.colorScheme.onErrorContainer,
              modifier = Modifier.padding(12.dp),
            )
          }
        }

        if (lockAvailability == ScreenLockAvailability.NOT_ENROLLED) {
          Surface(
            color = MaterialTheme.colorScheme.tertiaryContainer,
            shape = RoundedCornerShape(14.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Column(
              modifier = Modifier.padding(12.dp),
              verticalArrangement = Arrangement.spacedBy(6.dp),
            ) {
              Text(
                text = "端末に画面ロック（PIN/生体認証等）が未設定です。設定から画面ロックを有効にするか、パスワードでログインしてください。",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onTertiaryContainer,
              )
              TextButton(
                onClick = {
                  runCatching {
                    context.startActivity(Intent(Settings.ACTION_SECURITY_SETTINGS))
                  }
                }
              ) {
                Text("端末のセキュリティ設定を開く")
              }
            }
          }
        }

        Button(
          onClick = onTriggerBiometric,
          enabled = !isBusy && lockAvailability == ScreenLockAvailability.READY,
          modifier = Modifier.fillMaxWidth().height(50.dp).testTag("unlock_biometric_button"),
        ) {
          if (isBusy) {
            CircularProgressIndicator(
              modifier = Modifier.size(20.dp),
              strokeWidth = 2.dp,
              color = MaterialTheme.colorScheme.onPrimary,
            )
            Spacer(Modifier.width(10.dp))
            Text("認証・接続中…")
          } else {
            Icon(Icons.Rounded.Lock, contentDescription = null)
            Spacer(Modifier.width(8.dp))
            Text("画面ロックでログイン")
          }
        }

        OutlinedButton(
          onClick = onUsePasswordLogin,
          enabled = !isBusy,
          modifier = Modifier.fillMaxWidth().testTag("use_password_login_button"),
        ) {
          Icon(Icons.Rounded.Password, contentDescription = null, modifier = Modifier.size(18.dp))
          Spacer(Modifier.width(8.dp))
          Text("パスワードでログイン")
        }

        TextButton(
          onClick = onSwitchAccount,
          enabled = !isBusy,
          modifier = Modifier.testTag("switch_account_button"),
        ) {
          Text("この端末の保存情報を削除して別アカウントでログイン", style = MaterialTheme.typography.labelMedium)
        }

        Text(
          text = serverUrl,
          style = MaterialTheme.typography.labelSmall,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
          textAlign = TextAlign.Center,
        )
      }
    }
  }
}

@Composable
fun LoginScreen(
  initialServerUrl: String,
  isBusy: Boolean,
  errorMessage: String?,
  onLogin: (username: String, password: String, enableScreenLock: Boolean, serverUrl: String) -> Unit,
  onGoRegister: () -> Unit,
) {
  var username by remember { mutableStateOf("") }
  var password by remember { mutableStateOf("") }
  var showPassword by remember { mutableStateOf(false) }
  var enableScreenLock by remember { mutableStateOf(true) }
  var serverUrl by remember(initialServerUrl) { mutableStateOf(initialServerUrl) }
  var showServerConfig by remember { mutableStateOf(false) }

  AuthCenteredFrame { showHero ->
    if (showHero) {
      Image(
        painter = painterResource(id = R.drawable.img_wallet_hero_1797588330826),
        contentDescription = "お小遣い帳バナー",
        contentScale = ContentScale.Crop,
        modifier =
          Modifier.fillMaxWidth()
            .height(128.dp)
            .clip(RoundedCornerShape(24.dp)),
      )
      Spacer(Modifier.height(14.dp))
    }

    ElevatedCard(
      colors =
        CardDefaults.elevatedCardColors(
          containerColor = MaterialTheme.colorScheme.surfaceContainerLow
        ),
      shape = RoundedCornerShape(28.dp),
      modifier = Modifier.fillMaxWidth(),
    ) {
      Column(
        modifier = Modifier.padding(22.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
      ) {
        Row(
          verticalAlignment = Alignment.CenterVertically,
          horizontalArrangement = Arrangement.spacedBy(10.dp),
        ) {
          Surface(
            color = MaterialTheme.colorScheme.primaryContainer,
            shape = RoundedCornerShape(12.dp),
            modifier = Modifier.size(40.dp),
          ) {
            Box(contentAlignment = Alignment.Center) {
              Icon(
                Icons.Rounded.AccountBalanceWallet,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.onPrimaryContainer,
              )
            }
          }
          Column {
            Text(
              text = "お小遣い帳 ログイン",
              style = MaterialTheme.typography.headlineSmall,
              fontWeight = FontWeight.Bold,
            )
            Text(
              text = "ID・パスワードまたは次回画面ロック",
              style = MaterialTheme.typography.labelSmall,
              color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
          }
        }

        Text(
          text = "IDとパスワードでログインします。1度ログインすると次回からAndroidの画面ロックだけで入れます。",
          style = MaterialTheme.typography.bodySmall,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )

        if (!errorMessage.isNullOrBlank()) {
          Surface(
            color = MaterialTheme.colorScheme.errorContainer,
            shape = RoundedCornerShape(12.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Text(
              text = errorMessage,
              style = MaterialTheme.typography.bodySmall,
              color = MaterialTheme.colorScheme.onErrorContainer,
              modifier = Modifier.padding(12.dp),
            )
          }
        }

        OutlinedTextField(
          value = username,
          onValueChange = { username = it },
          label = { Text("ユーザー名") },
          leadingIcon = { Icon(Icons.Rounded.Person, contentDescription = null) },
          singleLine = true,
          modifier = Modifier.fillMaxWidth().testTag("login_username_input"),
        )

        OutlinedTextField(
          value = password,
          onValueChange = { password = it },
          label = { Text("パスワード") },
          leadingIcon = { Icon(Icons.Rounded.Lock, contentDescription = null) },
          singleLine = true,
          visualTransformation =
            if (showPassword) VisualTransformation.None else PasswordVisualTransformation(),
          trailingIcon = {
            IconButton(
              onClick = { showPassword = !showPassword },
              modifier = Modifier.testTag("login_toggle_password"),
            ) {
              Icon(
                if (showPassword) Icons.Rounded.Visibility else Icons.Rounded.VisibilityOff,
                contentDescription = if (showPassword) "パスワードを隠す" else "パスワードを表示",
              )
            }
          },
          modifier = Modifier.fillMaxWidth().testTag("login_password_input"),
        )

        Surface(
          color = MaterialTheme.colorScheme.surfaceContainerHighest.copy(alpha = 0.55f),
          shape = RoundedCornerShape(16.dp),
          modifier = Modifier.fillMaxWidth(),
        ) {
          Row(
            modifier = Modifier.padding(horizontal = 14.dp, vertical = 10.dp),
            verticalAlignment = Alignment.CenterVertically,
          ) {
            Icon(
              Icons.Rounded.Fingerprint,
              contentDescription = null,
              tint = MaterialTheme.colorScheme.primary,
              modifier = Modifier.size(22.dp),
            )
            Spacer(Modifier.width(10.dp))
            Column(modifier = Modifier.weight(1f)) {
              Text(
                text = "次回から画面ロックでログイン",
                style = MaterialTheme.typography.labelLarge,
              )
              Text(
                text = "Android Keystoreにデバイスセッションを暗号化保存（パスワード自体は保存しません）",
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
              )
            }
            Spacer(Modifier.width(8.dp))
            Switch(
              checked = enableScreenLock,
              onCheckedChange = { enableScreenLock = it },
              modifier = Modifier.testTag("login_screen_lock_switch"),
            )
          }
        }

        TextButton(
          onClick = { showServerConfig = !showServerConfig },
          modifier = Modifier.testTag("toggle_server_config_button"),
        ) {
          Icon(Icons.Rounded.Dns, contentDescription = null, modifier = Modifier.size(16.dp))
          Spacer(Modifier.width(6.dp))
          Text("接続先サーバー設定")
          Spacer(Modifier.width(4.dp))
          Icon(
            if (showServerConfig) Icons.Rounded.ExpandLess else Icons.Rounded.ExpandMore,
            contentDescription = null,
            modifier = Modifier.size(18.dp),
          )
        }

        AnimatedVisibility(visible = showServerConfig) {
          OutlinedTextField(
            value = serverUrl,
            onValueChange = { serverUrl = it },
            label = { Text("API URL") },
            leadingIcon = { Icon(Icons.Rounded.Dns, contentDescription = null) },
            singleLine = true,
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri),
            modifier = Modifier.fillMaxWidth().testTag("login_server_url_input"),
          )
        }

        Button(
          onClick = { onLogin(username.trim(), password, enableScreenLock, serverUrl) },
          enabled = !isBusy && username.isNotBlank() && password.isNotEmpty(),
          modifier = Modifier.fillMaxWidth().height(48.dp).testTag("login_submit_button"),
        ) {
          if (isBusy) {
            CircularProgressIndicator(
              modifier = Modifier.size(20.dp),
              strokeWidth = 2.dp,
              color = MaterialTheme.colorScheme.onPrimary,
            )
          } else {
            Icon(Icons.AutoMirrored.Rounded.Login, contentDescription = null, modifier = Modifier.size(18.dp))
            Spacer(Modifier.width(6.dp))
            Text("ログイン")
          }
        }

        Row(
          modifier = Modifier.fillMaxWidth(),
          horizontalArrangement = Arrangement.Center,
          verticalAlignment = Alignment.CenterVertically,
        ) {
          Text(
            text = "アカウントをお持ちでない方は",
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
          )
          TextButton(onClick = onGoRegister, modifier = Modifier.testTag("go_register_button")) {
            Icon(Icons.Rounded.PersonAdd, contentDescription = null, modifier = Modifier.size(16.dp))
            Spacer(Modifier.width(4.dp))
            Text("新規登録")
          }
        }
      }
    }
  }
}

@Composable
fun RegisterScreen(
  initialServerUrl: String,
  isBusy: Boolean,
  errorMessage: String?,
  onRegister: (username: String, password: String, passwordConfirm: String, serverUrl: String) -> Unit,
  onGoLogin: () -> Unit,
) {
  var username by remember { mutableStateOf("") }
  var password by remember { mutableStateOf("") }
  var passwordConfirm by remember { mutableStateOf("") }
  var showPw by remember { mutableStateOf(false) }
  var showPwConfirm by remember { mutableStateOf(false) }

  AuthCenteredFrame { _ ->
    ElevatedCard(
      colors =
        CardDefaults.elevatedCardColors(
          containerColor = MaterialTheme.colorScheme.surfaceContainerLow
        ),
      shape = RoundedCornerShape(28.dp),
      modifier = Modifier.fillMaxWidth(),
    ) {
      Column(
        modifier = Modifier.padding(22.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
      ) {
        Row(
          verticalAlignment = Alignment.CenterVertically,
          horizontalArrangement = Arrangement.spacedBy(10.dp),
        ) {
          Surface(
            color = MaterialTheme.colorScheme.primaryContainer,
            shape = RoundedCornerShape(12.dp),
            modifier = Modifier.size(40.dp),
          ) {
            Box(contentAlignment = Alignment.Center) {
              Icon(
                Icons.Rounded.PersonAdd,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.onPrimaryContainer,
              )
            }
          }
          Column {
            Text(
              text = "新規登録",
              style = MaterialTheme.typography.headlineSmall,
              fontWeight = FontWeight.Bold,
            )
            Text(
              text = "新しいお小遣い帳アカウントを作成",
              style = MaterialTheme.typography.labelSmall,
              color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
          }
        }

        if (!errorMessage.isNullOrBlank()) {
          Surface(
            color = MaterialTheme.colorScheme.errorContainer,
            shape = RoundedCornerShape(12.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Text(
              text = errorMessage,
              style = MaterialTheme.typography.bodySmall,
              color = MaterialTheme.colorScheme.onErrorContainer,
              modifier = Modifier.padding(12.dp),
            )
          }
        }

        OutlinedTextField(
          value = username,
          onValueChange = { if (it.length <= 50) username = it },
          label = { Text("ユーザー名（3〜50文字）") },
          leadingIcon = { Icon(Icons.Rounded.Person, contentDescription = null) },
          singleLine = true,
          modifier = Modifier.fillMaxWidth().testTag("register_username_input"),
        )
        OutlinedTextField(
          value = password,
          onValueChange = { password = it },
          label = { Text("パスワード（8文字以上）") },
          leadingIcon = { Icon(Icons.Rounded.Lock, contentDescription = null) },
          singleLine = true,
          visualTransformation =
            if (showPw) VisualTransformation.None else PasswordVisualTransformation(),
          trailingIcon = {
            IconButton(onClick = { showPw = !showPw }) {
              Icon(
                if (showPw) Icons.Rounded.Visibility else Icons.Rounded.VisibilityOff,
                contentDescription = if (showPw) "パスワードを隠す" else "パスワードを表示",
              )
            }
          },
          modifier = Modifier.fillMaxWidth().testTag("register_password_input"),
        )
        OutlinedTextField(
          value = passwordConfirm,
          onValueChange = { passwordConfirm = it },
          label = { Text("パスワード（確認）") },
          leadingIcon = { Icon(Icons.Rounded.Lock, contentDescription = null) },
          singleLine = true,
          visualTransformation =
            if (showPwConfirm) VisualTransformation.None else PasswordVisualTransformation(),
          trailingIcon = {
            IconButton(onClick = { showPwConfirm = !showPwConfirm }) {
              Icon(
                if (showPwConfirm) Icons.Rounded.Visibility else Icons.Rounded.VisibilityOff,
                contentDescription = if (showPwConfirm) "確認用パスワードを隠す" else "確認用パスワードを表示",
              )
            }
          },
          modifier = Modifier.fillMaxWidth().testTag("register_password_confirm_input"),
        )

        Surface(
          color = MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.45f),
          shape = RoundedCornerShape(14.dp),
          modifier = Modifier.fillMaxWidth(),
        ) {
          Row(
            modifier = Modifier.padding(12.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(8.dp),
          ) {
            Icon(Icons.Rounded.Shield, contentDescription = null, tint = MaterialTheme.colorScheme.primary)
            Text(
              text = "パスワードは暗号化キーの一部です。忘れるとデータを復号できないため必ず控えてください。",
              style = MaterialTheme.typography.bodySmall,
              color = MaterialTheme.colorScheme.onSurface,
            )
          }
        }

        Button(
          onClick = { onRegister(username.trim(), password, passwordConfirm, initialServerUrl) },
          enabled =
            !isBusy &&
              username.trim().length >= 3 &&
              password.length >= 8 &&
              passwordConfirm.isNotEmpty(),
          modifier = Modifier.fillMaxWidth().height(48.dp).testTag("register_submit_button"),
        ) {
          if (isBusy) {
            CircularProgressIndicator(modifier = Modifier.size(20.dp), strokeWidth = 2.dp)
          } else {
            Icon(Icons.Rounded.PersonAdd, contentDescription = null, modifier = Modifier.size(18.dp))
            Spacer(Modifier.width(6.dp))
            Text("アカウント作成")
          }
        }

        TextButton(
          onClick = onGoLogin,
          modifier = Modifier.align(Alignment.CenterHorizontally).testTag("go_login_button"),
        ) {
          Text("ログインに戻る")
        }
      }
    }
  }
}

@Composable
fun TwoFactorScreen(
  hasTotp: Boolean,
  hasPasskey: Boolean,
  isBusy: Boolean,
  errorMessage: String?,
  onTriggerPasskey: () -> Unit = {},
  onSubmitCode: (String) -> Unit,
  onBackToLogin: () -> Unit,
) {
  var useBackup by remember { mutableStateOf(false) }
  var code by remember { mutableStateOf("") }

  AuthCenteredFrame { _ ->
    ElevatedCard(
      colors =
        CardDefaults.elevatedCardColors(
          containerColor = MaterialTheme.colorScheme.surfaceContainerLow
        ),
      shape = RoundedCornerShape(28.dp),
      modifier = Modifier.fillMaxWidth(),
    ) {
      Column(
        modifier = Modifier.padding(22.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
      ) {
        Row(
          verticalAlignment = Alignment.CenterVertically,
          horizontalArrangement = Arrangement.spacedBy(10.dp),
        ) {
          Surface(
            color = MaterialTheme.colorScheme.primaryContainer,
            shape = RoundedCornerShape(12.dp),
            modifier = Modifier.size(40.dp),
          ) {
            Box(contentAlignment = Alignment.Center) {
              Icon(Icons.Rounded.Security, contentDescription = null, tint = MaterialTheme.colorScheme.onPrimaryContainer)
            }
          }
          Column {
            Text(
              text = "2段階認証",
              style = MaterialTheme.typography.headlineSmall,
              fontWeight = FontWeight.Bold,
            )
            Text(
              text =
                if (hasPasskey) "パスキーまたは認証コードで確認します"
                else "認証アプリのコードを入力してください",
              style = MaterialTheme.typography.labelSmall,
              color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
          }
        }

        if (!errorMessage.isNullOrBlank()) {
          Surface(
            color = MaterialTheme.colorScheme.errorContainer,
            shape = RoundedCornerShape(12.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Text(
              text = errorMessage,
              style = MaterialTheme.typography.bodySmall,
              color = MaterialTheme.colorScheme.onErrorContainer,
              modifier = Modifier.padding(12.dp),
            )
          }
        }

        if (hasPasskey) {
          Button(
            onClick = onTriggerPasskey,
            enabled = !isBusy,
            modifier = Modifier.fillMaxWidth().height(50.dp).testTag("two_factor_passkey_button"),
          ) {
            if (isBusy) {
              CircularProgressIndicator(
                modifier = Modifier.size(20.dp),
                strokeWidth = 2.dp,
                color = MaterialTheme.colorScheme.onPrimary,
              )
            } else {
              Icon(Icons.Rounded.Fingerprint, contentDescription = null)
              Spacer(Modifier.width(8.dp))
              Text("パスキー（端末認証）でログイン")
            }
          }
        }

        if (hasTotp) {
          if (hasPasskey) {
            Row(
              modifier = Modifier.fillMaxWidth(),
              verticalAlignment = Alignment.CenterVertically,
              horizontalArrangement = Arrangement.spacedBy(8.dp),
            ) {
              HorizontalDivider(modifier = Modifier.weight(1f))
              Text(
                "またはコード入力",
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
              )
              HorizontalDivider(modifier = Modifier.weight(1f))
            }
          }

          Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            FilterChip(
              selected = !useBackup,
              onClick = {
                useBackup = false
                code = ""
              },
              leadingIcon = { Icon(Icons.Rounded.Key, contentDescription = null, modifier = Modifier.size(16.dp)) },
              label = { Text("TOTPコード") },
              modifier = Modifier.weight(1f),
            )
            FilterChip(
              selected = useBackup,
              onClick = {
                useBackup = true
                code = ""
              },
              leadingIcon = { Icon(Icons.Rounded.Password, contentDescription = null, modifier = Modifier.size(16.dp)) },
              label = { Text("バックアップコード") },
              modifier = Modifier.weight(1f),
            )
          }

          OutlinedTextField(
            value = code,
            onValueChange = { raw ->
              code = if (useBackup) raw.take(32) else raw.filter { it.isDigit() }.take(6)
            },
            label = { Text(if (useBackup) "バックアップコード" else "6桁の認証コード") },
            placeholder = { Text(if (useBackup) "例: AABBCCDD" else "000000") },
            singleLine = true,
            keyboardOptions =
              KeyboardOptions(
                keyboardType = if (useBackup) KeyboardType.Ascii else KeyboardType.Number
              ),
            textStyle = MonoNumberStyle.copy(textAlign = TextAlign.Center),
            modifier = Modifier.fillMaxWidth().testTag("two_factor_code_input"),
          )

          if (hasPasskey) {
            OutlinedButton(
              onClick = { onSubmitCode(code) },
              enabled = !isBusy && code.isNotBlank(),
              modifier = Modifier.fillMaxWidth().height(48.dp).testTag("two_factor_submit_button"),
            ) {
              Text("コードで認証する")
            }
          } else {
            Button(
              onClick = { onSubmitCode(code) },
              enabled = !isBusy && code.isNotBlank(),
              modifier = Modifier.fillMaxWidth().height(48.dp).testTag("two_factor_submit_button"),
            ) {
              if (isBusy) {
                CircularProgressIndicator(modifier = Modifier.size(20.dp), strokeWidth = 2.dp)
              } else {
                Text("認証する")
              }
            }
          }
        }

        TextButton(
          onClick = onBackToLogin,
          enabled = !isBusy,
          modifier = Modifier.align(Alignment.CenterHorizontally).testTag("two_factor_back_button"),
        ) {
          Text("ログインに戻る")
        }
      }
    }
  }
}

@Composable
fun MigrationScreen(
  username: String,
  state: MigrationUiState,
  onContinue: () -> Unit,
  onRetry: () -> Unit,
  onLogout: () -> Unit,
) {
  AuthCenteredFrame { _ ->
    ElevatedCard(
      colors =
        CardDefaults.elevatedCardColors(
          containerColor = MaterialTheme.colorScheme.surfaceContainerLow
        ),
      shape = RoundedCornerShape(28.dp),
      modifier = Modifier.fillMaxWidth(),
    ) {
      Column(
        modifier = Modifier.padding(22.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
      ) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(10.dp)) {
          Icon(Icons.Rounded.Sync, contentDescription = null, tint = MaterialTheme.colorScheme.primary)
          Text(
            text = "データ移行を実行中",
            style = MaterialTheme.typography.headlineSmall,
            fontWeight = FontWeight.Bold,
          )
        }
        Text(
          text = "${username.ifBlank { "ユーザー" }}さんのデータを、改ざん検知付きの暗号化形式に変換しています。",
          style = MaterialTheme.typography.bodySmall,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )

        if (state.running) {
          MigrationStageRow("1. データ量を確認", state.stageIndex > 0, state.stageIndex == 0)
          MigrationStageRow("2. 暗号化形式の変換", state.stageIndex > 1, state.stageIndex == 1)
          MigrationStageRow("3. 値の照合検証", state.completed, state.stageIndex == 2)

          val progress =
            if (state.totalCells > 0) (state.doneCells.toFloat() / state.totalCells.toFloat()).coerceIn(0f, 1f)
            else 0f
          LinearProgressIndicator(progress = { progress }, modifier = Modifier.fillMaxWidth())
          Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
            Text(
              "${state.doneCells} / ${state.totalCells} 件",
              style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
            )
            Text(
              state.etaText,
              style = MaterialTheme.typography.labelSmall,
              color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
          }
        } else if (state.completed) {
          Surface(
            color = MaterialTheme.colorScheme.primaryContainer,
            shape = RoundedCornerShape(14.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Column(modifier = Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
              Text(
                text = "データ移行が完了しました",
                style = MaterialTheme.typography.titleSmall,
                fontWeight = FontWeight.Bold,
                color = MaterialTheme.colorScheme.onPrimaryContainer,
              )
              Text(
                text = "変換したセル数: ${state.totalCells} 件 / 所要時間: ${state.elapsedSeconds} 秒",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onPrimaryContainer,
              )
            }
          }
          Button(
            onClick = onContinue,
            modifier = Modifier.fillMaxWidth().testTag("migration_continue_button"),
          ) {
            Text("続行してホームへ")
          }
        } else if (!state.failedMessage.isNullOrBlank()) {
          Surface(
            color = MaterialTheme.colorScheme.errorContainer,
            shape = RoundedCornerShape(14.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Text(
              text = "${state.failedMessage}\nデータ自体は変更されず安全に保たれています。",
              style = MaterialTheme.typography.bodySmall,
              color = MaterialTheme.colorScheme.onErrorContainer,
              modifier = Modifier.padding(14.dp),
            )
          }
          Button(
            onClick = onRetry,
            modifier = Modifier.fillMaxWidth().testTag("migration_retry_button"),
          ) {
            Text("もう一度移行する")
          }
          OutlinedButton(
            onClick = onLogout,
            modifier = Modifier.fillMaxWidth().testTag("migration_logout_button"),
          ) {
            Text("ログアウト")
          }
        }
      }
    }
  }
}

@Composable
private fun MigrationStageRow(title: String, done: Boolean, active: Boolean) {
  Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
    when {
      done ->
        Icon(
          Icons.Rounded.CheckCircle,
          contentDescription = null,
          modifier = Modifier.size(18.dp),
          tint = MaterialTheme.colorScheme.primary,
        )
      active -> CircularProgressIndicator(modifier = Modifier.size(16.dp), strokeWidth = 2.dp)
      else -> Spacer(Modifier.size(18.dp))
    }
    Text(
      text = title,
      style = MaterialTheme.typography.bodySmall,
      fontWeight = if (active) FontWeight.Bold else FontWeight.Normal,
    )
  }
}

@Composable
private fun AuthCenteredFrame(content: @Composable (showHero: Boolean) -> Unit) {
  Surface(
    color = MaterialTheme.colorScheme.background,
    modifier = Modifier.fillMaxSize(),
  ) {
    BoxWithConstraints(
      modifier =
        Modifier.fillMaxSize()
          .safeDrawingPadding()
          .imePadding()
          .verticalScroll(rememberScrollState())
          .padding(horizontal = 16.dp, vertical = 16.dp),
      contentAlignment = Alignment.Center,
    ) {
      val showHero = maxHeight >= 520.dp
      Column(
        modifier = Modifier.fillMaxWidth().widthIn(max = 460.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
      ) {
        content(showHero)
      }
    }
  }
}
