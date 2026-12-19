package com.example.ui.components

import android.os.Build
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.CheckCircle
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material.icons.rounded.CloudDone
import androidx.compose.material.icons.rounded.CloudOff
import androidx.compose.material.icons.rounded.Contactless
import androidx.compose.material.icons.rounded.DeleteSweep
import androidx.compose.material.icons.rounded.DoneAll
import androidx.compose.material.icons.rounded.Info
import androidx.compose.material.icons.rounded.NotificationsActive
import androidx.compose.material.icons.rounded.NotificationsNone
import androidx.compose.material.icons.rounded.SyncProblem
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import com.example.data.local.AppNotificationEntity
import com.example.data.local.ConflictResolution
import com.example.data.local.PendingMutationEntity
import com.example.data.model.TransactionItem
import com.example.notifications.AppNotificationHelper
import com.example.ui.theme.LocalFinancialColors
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.util.Formatters
import org.json.JSONObject
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun NotificationsSheet(
  notifications: List<AppNotificationEntity>,
  conflicts: List<PendingMutationEntity>,
  onMarkAllRead: () -> Unit,
  onClearAll: () -> Unit,
  onClickNotification: (AppNotificationEntity) -> Unit,
  onOpenConflict: (PendingMutationEntity) -> Unit,
  onRequestAndroidNotificationPermission: () -> Unit,
  onDismiss: () -> Unit,
) {
  val context = LocalContext.current
  val hasOsPerm = remember(notifications.size) { AppNotificationHelper.hasNotificationPermission(context) }
  val sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true)

  ModalBottomSheet(onDismissRequest = onDismiss, sheetState = sheetState) {
    Column(
      modifier =
        Modifier.fillMaxWidth()
          .padding(horizontal = 20.dp)
          .padding(bottom = 24.dp)
          .navigationBarsPadding(),
      verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
      Row(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.SpaceBetween,
        verticalAlignment = Alignment.CenterVertically,
      ) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
          Icon(Icons.Rounded.NotificationsActive, contentDescription = null, tint = MaterialTheme.colorScheme.primary)
          Text("通知・競合センター", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        }
        IconButton(onClick = onDismiss) {
          Icon(Icons.Rounded.Close, contentDescription = "閉じる")
        }
      }

      if (!hasOsPerm && Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
        Surface(
          color = MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.7f),
          shape = RoundedCornerShape(14.dp),
          modifier = Modifier.fillMaxWidth(),
        ) {
          Row(
            modifier = Modifier.padding(12.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(10.dp),
          ) {
            Icon(Icons.Rounded.NotificationsActive, contentDescription = null)
            Column(modifier = Modifier.weight(1f)) {
              Text("Androidシステム通知が未許可です", style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold)
              Text("バックグラウンド同期や競合発生時に端末通知でお知らせします。", style = MaterialTheme.typography.bodySmall)
            }
            TextButton(onClick = onRequestAndroidNotificationPermission) { Text("許可する") }
          }
        }
      }

      if (conflicts.isNotEmpty()) {
        Surface(
          color = MaterialTheme.colorScheme.errorContainer.copy(alpha = 0.65f),
          shape = RoundedCornerShape(16.dp),
          modifier = Modifier.fillMaxWidth(),
        ) {
          Column(modifier = Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
              Icon(Icons.Rounded.SyncProblem, contentDescription = null, tint = MaterialTheme.colorScheme.error)
              Text(
                "要確認の同期競合 (${conflicts.size}件)",
                style = MaterialTheme.typography.titleSmall,
                fontWeight = FontWeight.Bold,
                color = MaterialTheme.colorScheme.error,
              )
            }
            conflicts.forEach { mut ->
              OutlinedButton(
                onClick = { onOpenConflict(mut) },
                modifier = Modifier.fillMaxWidth().testTag("conflict_item_${mut.id}"),
              ) {
                Text(mut.conflictReason.ifBlank { "競合を解決する (ID:${mut.targetId})" }, modifier = Modifier.weight(1f))
                Text("解決 →", fontWeight = FontWeight.Bold)
              }
            }
          }
        }
      }

      if (notifications.isNotEmpty()) {
        Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
          TextButton(onClick = onMarkAllRead) {
            Icon(Icons.Rounded.DoneAll, contentDescription = null, modifier = Modifier.size(16.dp))
            Spacer(Modifier.width(4.dp))
            Text("すべて既読")
          }
          TextButton(onClick = onClearAll) {
            Icon(Icons.Rounded.DeleteSweep, contentDescription = null, modifier = Modifier.size(16.dp))
            Spacer(Modifier.width(4.dp))
            Text("履歴クリア")
          }
        }
      }

      if (notifications.isEmpty()) {
        Column(
          modifier = Modifier.fillMaxWidth().padding(vertical = 32.dp),
          horizontalAlignment = Alignment.CenterHorizontally,
          verticalArrangement = Arrangement.spacedBy(8.dp),
        ) {
          Icon(
            Icons.Rounded.NotificationsNone,
            contentDescription = null,
            modifier = Modifier.size(44.dp),
            tint = MaterialTheme.colorScheme.onSurfaceVariant,
          )
          Text("新しい通知はありません", color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
      } else {
        LazyColumn(
          modifier = Modifier.fillMaxWidth().height(340.dp),
          verticalArrangement = Arrangement.spacedBy(8.dp),
        ) {
          items(notifications, key = { it.id }) { item ->
            val icon =
              when (item.kind) {
                "CONFLICT" -> Icons.Rounded.SyncProblem
                "IC_IMPORT" -> Icons.Rounded.Contactless
                "SYNC_OK" -> Icons.Rounded.CloudDone
                else -> Icons.Rounded.Info
              }
            val iconTint =
              when (item.kind) {
                "CONFLICT" -> MaterialTheme.colorScheme.error
                "IC_IMPORT" -> MaterialTheme.colorScheme.primary
                "SYNC_OK" -> LocalFinancialColors.current.income
                else -> MaterialTheme.colorScheme.secondary
              }
            Card(
              colors =
                CardDefaults.cardColors(
                  containerColor =
                    if (!item.isRead) MaterialTheme.colorScheme.surfaceContainerHigh
                    else MaterialTheme.colorScheme.surfaceContainerLow
                ),
              shape = RoundedCornerShape(16.dp),
              modifier = Modifier.fillMaxWidth().clickable { onClickNotification(item) },
            ) {
              Row(
                modifier = Modifier.padding(12.dp),
                verticalAlignment = Alignment.Top,
                horizontalArrangement = Arrangement.spacedBy(10.dp),
              ) {
                Surface(
                  color = iconTint.copy(alpha = 0.14f),
                  shape = CircleShape,
                  modifier = Modifier.size(36.dp),
                ) {
                  Box(contentAlignment = Alignment.Center) {
                    Icon(icon, contentDescription = null, tint = iconTint, modifier = Modifier.size(20.dp))
                  }
                }
                Column(modifier = Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(3.dp)) {
                  Row(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.SpaceBetween,
                    verticalAlignment = Alignment.CenterVertically,
                  ) {
                    Text(
                      item.title,
                      style = MaterialTheme.typography.labelLarge,
                      fontWeight = if (!item.isRead) FontWeight.Bold else FontWeight.Medium,
                    )
                    if (!item.isRead) {
                      Surface(
                        color = MaterialTheme.colorScheme.primary,
                        shape = CircleShape,
                        modifier = Modifier.size(8.dp),
                      ) {}
                    }
                  }
                  Text(
                    item.message,
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                  )
                  Text(
                    text = formatMillis(item.createdAtMillis),
                    style = MaterialTheme.typography.labelSmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant.copy(alpha = 0.7f),
                  )
                }
              }
            }
          }
        }
      }
    }
  }
}

@Composable
fun ConflictResolutionDialog(
  mutation: PendingMutationEntity,
  decodeSnapshot: (String) -> TransactionItem?,
  onResolve: (ConflictResolution) -> Unit,
  onDismiss: () -> Unit,
) {
  val payload = remember(mutation.payloadJson) { runCatching { JSONObject(mutation.payloadJson) }.getOrNull() }
  val serverItem = remember(mutation.serverSnapshotJson) { decodeSnapshot(mutation.serverSnapshotJson) }
  val baseItem = remember(mutation.baseSnapshotJson) { decodeSnapshot(mutation.baseSnapshotJson) }
  val finColors = LocalFinancialColors.current

  AlertDialog(
    onDismissRequest = onDismiss,
    icon = { Icon(Icons.Rounded.SyncProblem, contentDescription = null, tint = MaterialTheme.colorScheme.error) },
    title = { Text("同期の競合を確認") },
    text = {
      Column(
        modifier = Modifier.verticalScroll(rememberScrollState()),
        verticalArrangement = Arrangement.spacedBy(10.dp),
      ) {
        Text(
          text = mutation.conflictReason,
          style = MaterialTheme.typography.bodyMedium,
          color = MaterialTheme.colorScheme.error,
        )

        // Local change card
        Surface(
          color = MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.45f),
          shape = RoundedCornerShape(14.dp),
          modifier = Modifier.fillMaxWidth(),
        ) {
          Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
              Icon(Icons.Rounded.CloudOff, contentDescription = null, modifier = Modifier.size(16.dp))
              Text("この端末での変更（${if (mutation.action == "delete") "削除" else "編集/追加"}）", style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold)
            }
            if (mutation.action == "delete") {
              Text(
                text = "取引「${baseItem?.description?.ifBlank { baseItem.categoryName } ?: "ID:${mutation.targetId}"}」を削除",
                style = MaterialTheme.typography.bodySmall,
              )
            } else if (payload != null) {
              val amt = payload.optString("amount").toLongOrNull() ?: 0L
              val tp = payload.optString("type", "expense")
              Text("日付: ${payload.optString("date")}", style = MaterialTheme.typography.bodySmall)
              Text(
                text = "金額: ${Formatters.formatSignedMoney(amt, tp)}",
                style = MaterialTheme.typography.bodyMedium.merge(MonoNumberStyle),
                fontWeight = FontWeight.Bold,
                color = if (tp == "income") finColors.income else finColors.expense,
              )
              Text("内容: ${payload.optString("description").ifBlank { "（なし）" }}", style = MaterialTheme.typography.bodySmall)
            }
          }
        }

        // Server version card
        Surface(
          color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.5f),
          shape = RoundedCornerShape(14.dp),
          modifier = Modifier.fillMaxWidth(),
        ) {
          Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
              Icon(Icons.Rounded.CloudDone, contentDescription = null, modifier = Modifier.size(16.dp))
              Text("サーバー側の最新状態", style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold)
            }
            if (serverItem == null) {
              Text("サーバー上では削除されています（または新規追加未反映）。", style = MaterialTheme.typography.bodySmall)
            } else {
              Text("日付: ${serverItem.date} ・ ${serverItem.walletName}", style = MaterialTheme.typography.bodySmall)
              Text(
                text = "金額: ${Formatters.formatSignedMoney(serverItem.amount, serverItem.type)}",
                style = MaterialTheme.typography.bodyMedium.merge(MonoNumberStyle),
                fontWeight = FontWeight.Bold,
                color = if (serverItem.type == "income") finColors.income else finColors.expense,
              )
              Text("内容: ${serverItem.description.ifBlank { serverItem.categoryName }}", style = MaterialTheme.typography.bodySmall)
            }
          }
        }

        Column(verticalArrangement = Arrangement.spacedBy(8.dp), modifier = Modifier.fillMaxWidth()) {
          Button(
            onClick = { onResolve(ConflictResolution.USE_LOCAL) },
            modifier = Modifier.fillMaxWidth().testTag("conflict_use_local"),
          ) {
            Icon(Icons.Rounded.CheckCircle, contentDescription = null, modifier = Modifier.size(18.dp))
            Spacer(Modifier.width(6.dp))
            Text("この端末の内容でサーバーを上書き")
          }
          OutlinedButton(
            onClick = { onResolve(ConflictResolution.USE_SERVER) },
            modifier = Modifier.fillMaxWidth().testTag("conflict_use_server"),
          ) {
            Text("サーバーの内容を採用してこの変更を破棄")
          }
          if (mutation.action != "delete" && serverItem != null) {
            OutlinedButton(
              onClick = { onResolve(ConflictResolution.KEEP_BOTH) },
              colors = ButtonDefaults.outlinedButtonColors(contentColor = MaterialTheme.colorScheme.secondary),
              modifier = Modifier.fillMaxWidth().testTag("conflict_keep_both"),
            ) {
              Text("両方残す（端末の変更を新規取引として追加）")
            }
          }
        }
      }
    },
    confirmButton = {},
    dismissButton = {
      TextButton(onClick = onDismiss) { Text("後で決める") }
    },
  )
}

private fun formatMillis(ms: Long): String {
  if (ms <= 0L) return ""
  return SimpleDateFormat("MM/dd HH:mm", Locale.JAPAN).format(Date(ms))
}
