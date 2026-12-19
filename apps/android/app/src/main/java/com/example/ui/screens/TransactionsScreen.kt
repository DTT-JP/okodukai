package com.example.ui.screens

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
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
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.KeyboardArrowLeft
import androidx.compose.material.icons.automirrored.rounded.KeyboardArrowRight
import androidx.compose.material.icons.rounded.AccountBalanceWallet
import androidx.compose.material.icons.rounded.ArrowDownward
import androidx.compose.material.icons.rounded.ArrowUpward
import androidx.compose.material.icons.rounded.CalendarMonth
import androidx.compose.material.icons.rounded.CloudUpload
import androidx.compose.material.icons.rounded.DeleteOutline
import androidx.compose.material.icons.rounded.Edit
import androidx.compose.material.icons.rounded.Label
import androidx.compose.material.icons.rounded.ReceiptLong
import androidx.compose.material.icons.rounded.SwapVert
import androidx.compose.material.icons.rounded.TrendingDown
import androidx.compose.material.icons.rounded.TrendingUp
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.ElevatedCard
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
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
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.example.data.model.TransactionItem
import com.example.data.model.TransactionsPageData
import com.example.ui.components.TransactionDetailSheet
import com.example.ui.theme.LocalFinancialColors
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.util.Formatters

@Composable
fun TransactionsScreen(
  data: TransactionsPageData?,
  onNavigateMonth: (year: Int, month: Int) -> Unit,
  onOpenEdit: (TransactionItem) -> Unit,
  onDeleteTransaction: (item: TransactionItem, year: Int, month: Int) -> Unit,
  modifier: Modifier = Modifier,
) {
  if (data == null) {
    Box(modifier = modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
      Column(
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(8.dp),
      ) {
        Icon(
          Icons.Rounded.ReceiptLong,
          contentDescription = null,
          modifier = Modifier.size(36.dp),
          tint = MaterialTheme.colorScheme.primary,
        )
        Text(
          text = "収支明細を読み込んでいます…",
          style = MaterialTheme.typography.bodyMedium,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
      }
    }
    return
  }

  val finColors = LocalFinancialColors.current
  var detailItem by remember { mutableStateOf<TransactionItem?>(null) }
  var deleteTarget by remember { mutableStateOf<TransactionItem?>(null) }

  val dateGroups =
    remember(data.transactions) {
      val map = LinkedHashMap<String, MutableList<TransactionItem>>()
      data.transactions.forEach { tx ->
        map.getOrPut(tx.date) { mutableListOf() }.add(tx)
      }
      map.entries.map { it.key to it.value.toList() }
    }

  BoxWithConstraints(modifier = modifier.fillMaxSize()) {
    val isWide = maxWidth >= 720.dp

    LazyColumn(
      modifier = Modifier.fillMaxSize(),
      contentPadding = PaddingValues(start = 16.dp, end = 16.dp, top = 12.dp, bottom = 92.dp),
      verticalArrangement = Arrangement.spacedBy(12.dp),
      horizontalAlignment = Alignment.CenterHorizontally,
    ) {
      // Month Nav + Summary
      item {
        Column(
          modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
          verticalArrangement = Arrangement.spacedBy(10.dp),
        ) {
          Surface(
            color = MaterialTheme.colorScheme.surfaceContainerLow,
            shape = RoundedCornerShape(18.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Row(
              modifier = Modifier.fillMaxWidth().padding(horizontal = 8.dp, vertical = 4.dp),
              horizontalArrangement = Arrangement.SpaceBetween,
              verticalAlignment = Alignment.CenterVertically,
            ) {
              IconButton(
                onClick = { onNavigateMonth(data.prev.year, data.prev.month) },
                modifier = Modifier.testTag("tx_prev_month"),
              ) {
                Icon(Icons.AutoMirrored.Rounded.KeyboardArrowLeft, contentDescription = "前月")
              }
              Column(horizontalAlignment = Alignment.CenterHorizontally) {
                Row(
                  verticalAlignment = Alignment.CenterVertically,
                  horizontalArrangement = Arrangement.spacedBy(6.dp),
                ) {
                  Icon(
                    Icons.Rounded.CalendarMonth,
                    contentDescription = null,
                    modifier = Modifier.size(18.dp),
                    tint = MaterialTheme.colorScheme.primary,
                  )
                  Text(
                    text = "${data.year}年 ${data.month}月",
                    style = MaterialTheme.typography.titleMedium,
                    fontWeight = FontWeight.Bold,
                  )
                }
                Text(
                  text = "${data.summary.count}件の取引",
                  style = MaterialTheme.typography.labelSmall,
                  color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
              }
              IconButton(
                onClick = { onNavigateMonth(data.next.year, data.next.month) },
                modifier = Modifier.testTag("tx_next_month"),
              ) {
                Icon(Icons.AutoMirrored.Rounded.KeyboardArrowRight, contentDescription = "翌月")
              }
            }
          }

          Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            SummaryMiniCard(
              title = "収入",
              value = Formatters.formatMoney(data.summary.income),
              color = finColors.income,
              icon = Icons.Rounded.TrendingUp,
              modifier = Modifier.weight(1f),
            )
            SummaryMiniCard(
              title = "支出",
              value = Formatters.formatMoney(data.summary.expense),
              color = finColors.expense,
              icon = Icons.Rounded.TrendingDown,
              modifier = Modifier.weight(1f),
            )
            val b = data.summary.balance
            SummaryMiniCard(
              title = "収支",
              value = (if (b >= 0) "+" else "") + Formatters.formatMoney(b),
              color = if (b >= 0) finColors.income else finColors.expense,
              icon = Icons.Rounded.SwapVert,
              modifier = Modifier.weight(1f),
            )
          }
        }
      }

      if (data.transactions.isEmpty()) {
        item {
          ElevatedCard(
            colors =
              CardDefaults.elevatedCardColors(
                containerColor = MaterialTheme.colorScheme.surfaceContainerLow
              ),
            shape = RoundedCornerShape(24.dp),
            modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
          ) {
            Column(
              modifier = Modifier.fillMaxWidth().padding(32.dp),
              horizontalAlignment = Alignment.CenterHorizontally,
              verticalArrangement = Arrangement.spacedBy(8.dp),
            ) {
              Icon(
                Icons.Rounded.ReceiptLong,
                contentDescription = null,
                modifier = Modifier.size(40.dp),
                tint = MaterialTheme.colorScheme.onSurfaceVariant,
              )
              Text(
                text = "この月の取引はありません",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
              )
            }
          }
        }
      } else {
        items(dateGroups, key = { it.first }) { (dateIso, dayItems) ->
          val dayNet = dayItems.sumOf { if (it.type == "income") it.amount else -it.amount }
          Column(
            modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
            verticalArrangement = Arrangement.spacedBy(6.dp),
          ) {
            Row(
              modifier = Modifier.fillMaxWidth().padding(horizontal = 4.dp),
              horizontalArrangement = Arrangement.SpaceBetween,
              verticalAlignment = Alignment.CenterVertically,
            ) {
              Text(
                text = Formatters.formatShortDateDow(dateIso),
                style = MaterialTheme.typography.labelLarge,
                fontWeight = FontWeight.Bold,
                color = MaterialTheme.colorScheme.primary,
              )
              Text(
                text =
                  (if (dayNet > 0) "+" else "") + Formatters.formatMoney(dayNet),
                style = MaterialTheme.typography.labelMedium.merge(MonoNumberStyle),
                color =
                  if (dayNet >= 0) finColors.income else finColors.expense,
              )
            }

            ElevatedCard(
              colors =
                CardDefaults.elevatedCardColors(
                  containerColor = MaterialTheme.colorScheme.surfaceContainerLow
                ),
              shape = RoundedCornerShape(22.dp),
              modifier = Modifier.fillMaxWidth(),
            ) {
              Column(modifier = Modifier.padding(horizontal = 10.dp, vertical = 4.dp)) {
                dayItems.forEachIndexed { idx, tx ->
                  if (isWide) {
                    WideTransactionRow(
                      item = tx,
                      onClick = { detailItem = tx },
                      onEdit = { onOpenEdit(tx) },
                      onDelete = { deleteTarget = tx },
                    )
                  } else {
                    CompactTransactionListItem(
                      item = tx,
                      onClick = { detailItem = tx },
                      onEdit = { onOpenEdit(tx) },
                      onDelete = { deleteTarget = tx },
                    )
                  }
                  if (idx < dayItems.lastIndex) {
                    HorizontalDivider(
                      color = MaterialTheme.colorScheme.outlineVariant.copy(alpha = 0.4f),
                      modifier = Modifier.padding(horizontal = 6.dp),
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

  detailItem?.let { item ->
    TransactionDetailSheet(
      item = item,
      onEdit = {
        detailItem = null
        onOpenEdit(item)
      },
      onDelete = {
        detailItem = null
        deleteTarget = item
      },
      onDismiss = { detailItem = null },
    )
  }

  deleteTarget?.let { target ->
    AlertDialog(
      onDismissRequest = { deleteTarget = null },
      icon = {
        Icon(Icons.Rounded.DeleteOutline, contentDescription = null, tint = MaterialTheme.colorScheme.error)
      },
      title = { Text("取引を削除") },
      text = {
        Text(
          "「${target.description.ifBlank { target.categoryName }} (${Formatters.formatMoney(target.amount)})」を削除しますか？"
        )
      },
      confirmButton = {
        TextButton(
          onClick = {
            deleteTarget = null
            onDeleteTransaction(target, data.year, data.month)
          },
          modifier = Modifier.testTag("confirm_delete_tx_btn"),
        ) {
          Text("削除", color = MaterialTheme.colorScheme.error)
        }
      },
      dismissButton = {
        TextButton(onClick = { deleteTarget = null }) { Text("キャンセル") }
      },
    )
  }
}

@Composable
private fun SummaryMiniCard(
  title: String,
  value: String,
  color: Color,
  icon: ImageVector,
  modifier: Modifier = Modifier,
) {
  ElevatedCard(
    colors =
      CardDefaults.elevatedCardColors(containerColor = MaterialTheme.colorScheme.surfaceContainerLow),
    shape = RoundedCornerShape(18.dp),
    modifier = modifier,
  ) {
    Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
      Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(4.dp),
      ) {
        Icon(icon, contentDescription = null, tint = color, modifier = Modifier.size(14.dp))
        Text(
          text = title,
          style = MaterialTheme.typography.labelSmall,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
      }
      Text(
        text = value,
        style = MaterialTheme.typography.titleSmall.merge(MonoNumberStyle),
        fontWeight = FontWeight.Bold,
        color = color,
        maxLines = 1,
        overflow = TextOverflow.Ellipsis,
      )
    }
  }
}

@Composable
private fun CompactTransactionListItem(
  item: TransactionItem,
  onClick: () -> Unit,
  onEdit: () -> Unit,
  onDelete: () -> Unit,
) {
  val finColors = LocalFinancialColors.current
  val isInc = item.type == "income"
  val amountColor = if (isInc) finColors.income else finColors.expense
  val pending = item.isPendingLocal || item.id < 0

  Row(
    modifier =
      Modifier.fillMaxWidth()
        .clickable(onClick = onClick)
        .padding(horizontal = 4.dp, vertical = 10.dp)
        .testTag("tx_card_${item.id}"),
    verticalAlignment = Alignment.CenterVertically,
    horizontalArrangement = Arrangement.spacedBy(10.dp),
  ) {
    Surface(
      color = amountColor.copy(alpha = 0.14f),
      shape = CircleShape,
      modifier = Modifier.size(40.dp),
    ) {
      Box(contentAlignment = Alignment.Center) {
        Icon(
          imageVector = if (isInc) Icons.Rounded.ArrowDownward else Icons.Rounded.ArrowUpward,
          contentDescription = if (isInc) "収入" else "支出",
          tint = amountColor,
          modifier = Modifier.size(20.dp),
        )
      }
    }

    Column(modifier = Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(3.dp)) {
      Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(6.dp),
      ) {
        Text(
          text = item.description.ifBlank { item.categoryName.ifBlank { "（内容なし）" } },
          style = MaterialTheme.typography.bodyLarge,
          fontWeight = FontWeight.SemiBold,
          maxLines = 1,
          overflow = TextOverflow.Ellipsis,
          modifier = Modifier.weight(1f, fill = false),
        )
        if (pending) {
          PendingLocalChip()
        }
      }
      Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(8.dp),
      ) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(3.dp)) {
          Icon(
            Icons.Rounded.Label,
            contentDescription = null,
            modifier = Modifier.size(12.dp),
            tint = MaterialTheme.colorScheme.onSurfaceVariant,
          )
          Text(
            text = item.categoryName,
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
          )
        }
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(3.dp)) {
          Icon(
            Icons.Rounded.AccountBalanceWallet,
            contentDescription = null,
            modifier = Modifier.size(12.dp),
            tint = MaterialTheme.colorScheme.onSurfaceVariant,
          )
          Text(
            text = item.walletName,
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
          )
        }
      }
    }

    Column(horizontalAlignment = Alignment.End) {
      Text(
        text = Formatters.formatSignedMoney(item.amount, item.type),
        style = MaterialTheme.typography.titleSmall.merge(MonoNumberStyle),
        fontWeight = FontWeight.Bold,
        color = amountColor,
      )
      item.postWalletBalance?.let { bal ->
        Text(
          text = "残 ${Formatters.formatMoney(bal)}",
          style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
      }
    }

    IconButton(onClick = onEdit, modifier = Modifier.testTag("tx_edit_${item.id}")) {
      Icon(
        Icons.Rounded.Edit,
        contentDescription = "編集",
        modifier = Modifier.size(18.dp),
      )
    }
    IconButton(onClick = onDelete, modifier = Modifier.testTag("tx_delete_${item.id}")) {
      Icon(
        Icons.Rounded.DeleteOutline,
        contentDescription = "削除",
        modifier = Modifier.size(18.dp),
        tint = MaterialTheme.colorScheme.error,
      )
    }
  }
}

@Composable
private fun WideTransactionRow(
  item: TransactionItem,
  onClick: () -> Unit,
  onEdit: () -> Unit,
  onDelete: () -> Unit,
) {
  val finColors = LocalFinancialColors.current
  val amountColor = if (item.type == "income") finColors.income else finColors.expense
  val pending = item.isPendingLocal || item.id < 0

  Row(
    modifier =
      Modifier.fillMaxWidth()
        .clickable(onClick = onClick)
        .padding(horizontal = 8.dp, vertical = 10.dp)
        .testTag("tx_row_${item.id}"),
    verticalAlignment = Alignment.CenterVertically,
    horizontalArrangement = Arrangement.spacedBy(8.dp),
  ) {
    TypeBadge(item.type)
    Text(
      text = item.description.ifBlank { "—" },
      style = MaterialTheme.typography.bodyMedium,
      fontWeight = FontWeight.Medium,
      maxLines = 1,
      overflow = TextOverflow.Ellipsis,
      modifier = Modifier.weight(1.4f),
    )
    if (pending) {
      PendingLocalChip()
    }
    Text(
      text = item.categoryName,
      style = MaterialTheme.typography.bodySmall,
      maxLines = 1,
      overflow = TextOverflow.Ellipsis,
      modifier = Modifier.weight(0.9f),
    )
    Text(
      text = item.walletName,
      style = MaterialTheme.typography.bodySmall,
      color = MaterialTheme.colorScheme.onSurfaceVariant,
      maxLines = 1,
      overflow = TextOverflow.Ellipsis,
      modifier = Modifier.weight(0.9f),
    )
    Column(horizontalAlignment = Alignment.End, modifier = Modifier.width(120.dp)) {
      Text(
        text = Formatters.formatSignedMoney(item.amount, item.type),
        style = MaterialTheme.typography.bodyMedium.merge(MonoNumberStyle),
        fontWeight = FontWeight.Bold,
        color = amountColor,
      )
      item.postWalletBalance?.let { bal ->
        Text(
          text = "残 ${Formatters.formatMoney(bal)}",
          style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
      }
    }
    IconButton(onClick = onEdit, modifier = Modifier.testTag("tx_edit_${item.id}")) {
      Icon(Icons.Rounded.Edit, contentDescription = "編集", modifier = Modifier.size(18.dp))
    }
    IconButton(onClick = onDelete, modifier = Modifier.testTag("tx_delete_${item.id}")) {
      Icon(
        Icons.Rounded.DeleteOutline,
        contentDescription = "削除",
        modifier = Modifier.size(18.dp),
        tint = MaterialTheme.colorScheme.error,
      )
    }
  }
}

@Composable
fun PendingLocalChip() {
  Surface(
    color = MaterialTheme.colorScheme.tertiaryContainer,
    shape = RoundedCornerShape(6.dp),
  ) {
    Row(
      modifier = Modifier.padding(horizontal = 6.dp, vertical = 2.dp),
      verticalAlignment = Alignment.CenterVertically,
      horizontalArrangement = Arrangement.spacedBy(3.dp),
    ) {
      Icon(
        Icons.Rounded.CloudUpload,
        contentDescription = null,
        modifier = Modifier.size(12.dp),
        tint = MaterialTheme.colorScheme.onTertiaryContainer,
      )
      Text(
        text = "同期待ち",
        style = MaterialTheme.typography.labelSmall,
        fontWeight = FontWeight.SemiBold,
        color = MaterialTheme.colorScheme.onTertiaryContainer,
      )
    }
  }
}

@Composable
fun TypeBadge(type: String) {
  val finColors = LocalFinancialColors.current
  val isInc = type == "income"
  val tint = if (isInc) finColors.income else finColors.expense
  Surface(
    color = tint.copy(alpha = 0.16f),
    shape = RoundedCornerShape(8.dp),
  ) {
    Text(
      text = if (isInc) "収入" else "支出",
      style = MaterialTheme.typography.labelSmall,
      fontWeight = FontWeight.Bold,
      color = tint,
      modifier = Modifier.padding(horizontal = 7.dp, vertical = 2.dp),
    )
  }
}
