package com.example.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.AccountBalanceWallet
import androidx.compose.material.icons.rounded.Archive
import androidx.compose.material.icons.rounded.Backup
import androidx.compose.material.icons.rounded.ContentCopy
import androidx.compose.material.icons.rounded.DeleteForever
import androidx.compose.material.icons.rounded.Download
import androidx.compose.material.icons.rounded.Fingerprint
import androidx.compose.material.icons.rounded.UploadFile
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExposedDropdownMenuBox
import androidx.compose.material3.ExposedDropdownMenuDefaults
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.MenuAnchorType
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalClipboardManager
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import com.example.data.model.SettingsData
import com.example.ui.components.DatePickerField
import com.example.ui.theme.LocalFinancialColors
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.util.Formatters

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ExportBackupImportDangerSections(
  data: SettingsData,
  onExportWallet: (walletId: Int) -> Unit,
  onExportPeriod: (fromIso: String, toIso: String) -> Unit,
  onStartBackupFull: () -> Unit,
  onDownloadBackupZip: () -> Unit,
  onDownloadBackupPw: () -> Unit,
  onStartImportReauth: () -> Unit,
  onPickImportCsv: () -> Unit,
  onExecImportCsv: () -> Unit,
  onCancelImport: () -> Unit,
  onStartDeleteAllReauth: () -> Unit,
  onDeleteAllConfirmed: (String) -> Unit,
  onCancelTransient: () -> Unit,
  onCopyFeedback: (String) -> Unit,
) {
  val clipboard = LocalClipboardManager.current
  val finColors = LocalFinancialColors.current
  val hasAny2fa = data.hasAny2fa

  // 1. Export & Backup
  SettingsSectionCard(
    title = "データエクスポート・バックアップ",
    icon = Icons.Rounded.Backup,
  ) {
    if (data.walletReadError) {
      Text(
        text = "一部のウォレットを復号できませんでした。",
        style = MaterialTheme.typography.bodySmall,
        color = MaterialTheme.colorScheme.error,
      )
    }

    if (data.hasPasskey) {
      Surface(
        color = MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.45f),
        shape = RoundedCornerShape(12.dp),
        modifier = Modifier.fillMaxWidth(),
      ) {
        Row(
          modifier = Modifier.padding(10.dp),
          horizontalArrangement = Arrangement.spacedBy(8.dp),
        ) {
          Icon(
            Icons.Rounded.Fingerprint,
            contentDescription = null,
            tint = MaterialTheme.colorScheme.primary,
            modifier = Modifier.size(18.dp),
          )
          Text(
            "パスキー登録済みのため、エクスポート・バックアップ時はTOTP不要で端末認証だけで完了できます。",
            style = MaterialTheme.typography.bodySmall,
          )
        }
      }
    }

    var selectedWalletId by remember(data.wallets) {
      mutableIntStateOf(data.wallets.firstOrNull()?.id ?: 0)
    }
    var walletMenuOpen by remember { mutableStateOf(false) }

    Text(
      text = "ウォレット別取引履歴（CSV）",
      style = MaterialTheme.typography.labelLarge,
      fontWeight = FontWeight.SemiBold,
    )
    ExposedDropdownMenuBox(
      expanded = walletMenuOpen,
      onExpandedChange = { walletMenuOpen = !walletMenuOpen },
    ) {
      val label =
        data.wallets.firstOrNull { it.id == selectedWalletId }?.let {
          "${Formatters.walletTypeLabel(it.type)} ・ ${it.name}"
        } ?: "ウォレットを選択"
      OutlinedTextField(
        value = label,
        onValueChange = {},
        readOnly = true,
        leadingIcon = { Icon(Icons.Rounded.AccountBalanceWallet, contentDescription = null) },
        trailingIcon = { ExposedDropdownMenuDefaults.TrailingIcon(expanded = walletMenuOpen) },
        modifier = Modifier.menuAnchor(MenuAnchorType.PrimaryNotEditable).fillMaxWidth(),
      )
      ExposedDropdownMenu(
        expanded = walletMenuOpen,
        onDismissRequest = { walletMenuOpen = false },
      ) {
        data.wallets.forEach { w ->
          DropdownMenuItem(
            text = { Text("${Formatters.walletTypeLabel(w.type)} ・ ${w.name}") },
            onClick = {
              selectedWalletId = w.id
              walletMenuOpen = false
            },
          )
        }
      }
    }
    if (hasAny2fa) {
      OutlinedButton(
        onClick = { if (selectedWalletId > 0) onExportWallet(selectedWalletId) },
        enabled = selectedWalletId > 0,
      ) {
        Icon(Icons.Rounded.Download, contentDescription = null, modifier = Modifier.size(16.dp))
        Spacer(Modifier.width(6.dp))
        Text("ウォレット別CSVをダウンロード")
      }
    } else {
      Text(
        "エクスポートには2段階認証またはパスキーが必要です。",
        style = MaterialTheme.typography.bodySmall,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
      )
    }

    HorizontalDivider()

    Text(
      text = "期間指定エクスポート（CSV）",
      style = MaterialTheme.typography.labelLarge,
      fontWeight = FontWeight.SemiBold,
    )
    var fromIso by remember { mutableStateOf("") }
    var toIso by remember { mutableStateOf("") }
    DatePickerField(label = "開始日（任意）", isoDate = fromIso, onIsoDateChange = { fromIso = it })
    DatePickerField(label = "終了日（任意）", isoDate = toIso, onIsoDateChange = { toIso = it })
    if (hasAny2fa) {
      OutlinedButton(onClick = { onExportPeriod(fromIso, toIso) }) {
        Icon(Icons.Rounded.Download, contentDescription = null, modifier = Modifier.size(16.dp))
        Spacer(Modifier.width(6.dp))
        Text("期間指定CSVをダウンロード")
      }
    }

    HorizontalDivider()

    Text(
      text = "暗号化バックアップ（パスワード付きZIP）",
      style = MaterialTheme.typography.labelLarge,
      fontWeight = FontWeight.SemiBold,
    )
    if (data.backupPw.isNotBlank()) {
      Surface(
        color = finColors.income.copy(alpha = 0.14f),
        shape = RoundedCornerShape(14.dp),
        modifier = Modifier.fillMaxWidth(),
      ) {
        Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
          Text(
            "バックアップの準備が完了しました",
            style = MaterialTheme.typography.titleSmall,
            fontWeight = FontWeight.Bold,
            color = finColors.income,
          )
          Text(
            text = "ZIPパスワード: ${data.backupPw}",
            style = MaterialTheme.typography.bodyMedium.merge(MonoNumberStyle),
          )
          Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            OutlinedButton(
              onClick = {
                clipboard.setText(AnnotatedString(data.backupPw))
                onCopyFeedback("ZIPパスワードをコピーしました。")
              },
              modifier = Modifier.weight(1f),
            ) {
              Icon(Icons.Rounded.ContentCopy, contentDescription = null, modifier = Modifier.size(16.dp))
              Spacer(Modifier.width(4.dp))
              Text("コピー")
            }
            OutlinedButton(onClick = onDownloadBackupPw, modifier = Modifier.weight(1f)) {
              Icon(Icons.Rounded.Download, contentDescription = null, modifier = Modifier.size(16.dp))
              Spacer(Modifier.width(4.dp))
              Text("PW.txt保存")
            }
          }
          Button(onClick = onDownloadBackupZip, modifier = Modifier.fillMaxWidth()) {
            Icon(Icons.Rounded.Archive, contentDescription = null, modifier = Modifier.size(18.dp))
            Spacer(Modifier.width(6.dp))
            Text("バックアップZIPを保存")
          }
        }
      }
    } else if (hasAny2fa) {
      Button(
        onClick = onStartBackupFull,
        modifier = Modifier.testTag("settings_start_backup_btn"),
      ) {
        Icon(Icons.Rounded.Archive, contentDescription = null, modifier = Modifier.size(18.dp))
        Spacer(Modifier.width(6.dp))
        Text("バックアップZIPを作成")
      }
    } else {
      Text(
        "バックアップには2段階認証またはパスキーが必要です。",
        style = MaterialTheme.typography.bodySmall,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
      )
    }
  }

  // 2. Import CSV
  SettingsSectionCard(
    title = "データインポート（CSV）",
    icon = Icons.Rounded.UploadFile,
    initiallyExpanded = data.importReady || data.reauthValidImport,
  ) {
    Text(
      text = "バックアップZIP内の transactions.csv またはエクスポートCSVを読み込みます。",
      style = MaterialTheme.typography.bodySmall,
      color = MaterialTheme.colorScheme.onSurfaceVariant,
    )
    when {
      data.importReady -> {
        var showExecConfirm by remember { mutableStateOf(false) }
        Surface(
          color = finColors.income.copy(alpha = 0.14f),
          shape = RoundedCornerShape(14.dp),
          modifier = Modifier.fillMaxWidth(),
        ) {
          Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(
              "対象ファイル: ${data.importTmpName}",
              style = MaterialTheme.typography.bodyMedium,
              fontWeight = FontWeight.Bold,
            )
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
              OutlinedButton(onClick = onCancelImport, modifier = Modifier.weight(1f)) {
                Text("キャンセル")
              }
              Button(onClick = { showExecConfirm = true }, modifier = Modifier.weight(1f)) {
                Text("インポート実行")
              }
            }
          }
        }
        if (showExecConfirm) {
          AlertDialog(
            onDismissRequest = { showExecConfirm = false },
            title = { Text("CSVインポート実行") },
            text = { Text("「${data.importTmpName}」をインポートしますか？") },
            confirmButton = {
              Button(
                onClick = {
                  showExecConfirm = false
                  onExecImportCsv()
                }
              ) {
                Text("実行")
              }
            },
            dismissButton = {
              TextButton(onClick = { showExecConfirm = false }) { Text("キャンセル") }
            },
          )
        }
      }
      hasAny2fa && data.reauthValidImport -> {
        Button(onClick = onPickImportCsv, modifier = Modifier.testTag("settings_pick_csv_btn")) {
          Icon(Icons.Rounded.UploadFile, contentDescription = null, modifier = Modifier.size(18.dp))
          Spacer(Modifier.width(6.dp))
          Text("CSVファイルを選択してアップロード")
        }
      }
      hasAny2fa -> {
        Button(onClick = onStartImportReauth, modifier = Modifier.testTag("settings_start_import_btn")) {
          Icon(Icons.Rounded.Fingerprint, contentDescription = null, modifier = Modifier.size(18.dp))
          Spacer(Modifier.width(6.dp))
          Text("認証してCSVを選択")
        }
      }
      else -> {
        Text(
          "インポートには2段階認証またはパスキーが必要です。",
          style = MaterialTheme.typography.bodySmall,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
      }
    }
  }

  // 3. Danger Zone
  SettingsSectionCard(
    title = "家計簿データ削除（危険領域）",
    icon = Icons.Rounded.DeleteForever,
    isDanger = true,
    initiallyExpanded = data.reauthDone == "delete_all" && data.reauthValidDeleteAll,
  ) {
    Text(
      text = "取引・ウォレット・カテゴリを含む家計簿データを削除します（2段階認証・設定は残ります）。元に戻せません。",
      style = MaterialTheme.typography.bodySmall,
      color = MaterialTheme.colorScheme.onSurfaceVariant,
    )
    if (data.reauthDone == "delete_all" && data.reauthValidDeleteAll) {
      var confirmText by remember { mutableStateOf("") }
      var showFinalDialog by remember { mutableStateOf(false) }
      OutlinedTextField(
        value = confirmText,
        onValueChange = { confirmText = it },
        label = { Text("確認のため DELETE と入力") },
        placeholder = { Text("DELETE") },
        singleLine = true,
        modifier = Modifier.fillMaxWidth().testTag("delete_all_confirm_input"),
      )
      Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        OutlinedButton(onClick = onCancelTransient, modifier = Modifier.weight(1f)) {
          Text("キャンセル")
        }
        Button(
          onClick = { showFinalDialog = true },
          enabled = confirmText == "DELETE",
          colors = ButtonDefaults.buttonColors(containerColor = MaterialTheme.colorScheme.error),
          modifier = Modifier.weight(1f).testTag("delete_all_submit_btn"),
        ) {
          Text("すべて削除")
        }
      }
      if (showFinalDialog) {
        AlertDialog(
          onDismissRequest = { showFinalDialog = false },
          title = { Text("最終確認") },
          text = { Text("本当にすべての家計簿データを削除しますか？この操作は取り消せません。") },
          confirmButton = {
            Button(
              onClick = {
                showFinalDialog = false
                onDeleteAllConfirmed(confirmText)
              },
              colors = ButtonDefaults.buttonColors(containerColor = MaterialTheme.colorScheme.error),
            ) {
              Text("削除する")
            }
          },
          dismissButton = {
            TextButton(onClick = { showFinalDialog = false }) { Text("キャンセル") }
          },
        )
      }
    } else if (hasAny2fa) {
      Button(
        onClick = onStartDeleteAllReauth,
        colors = ButtonDefaults.buttonColors(containerColor = MaterialTheme.colorScheme.error),
        modifier = Modifier.testTag("settings_delete_all_btn"),
      ) {
        Icon(Icons.Rounded.DeleteForever, contentDescription = null, modifier = Modifier.size(18.dp))
        Spacer(Modifier.width(6.dp))
        Text("家計簿データを削除する")
      }
    } else {
      Text(
        "データ削除には2段階認証またはパスキーが必要です。",
        style = MaterialTheme.typography.bodySmall,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
      )
    }
  }
}
