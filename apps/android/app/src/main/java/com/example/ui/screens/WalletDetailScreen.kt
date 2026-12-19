package com.example.ui.screens

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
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
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.ArrowBack
import androidx.compose.material.icons.rounded.AccountBalanceWallet
import androidx.compose.material.icons.rounded.Contactless
import androidx.compose.material.icons.rounded.LinkOff
import androidx.compose.material.icons.rounded.Nfc
import androidx.compose.material.icons.rounded.ShowChart
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ElevatedCard
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExposedDropdownMenuBox
import androidx.compose.material3.ExposedDropdownMenuDefaults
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
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.example.data.local.IcCardLinkEntity
import com.example.data.model.WalletDetailData
import com.example.ui.components.WalletBalanceHistoryChart
import com.example.ui.theme.LocalFinancialColors
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.util.Formatters

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun WalletDetailScreen(
  data: WalletDetailData?,
  icCardLinks: List<IcCardLinkEntity>,
  onSelectWallet: (Int) -> Unit,
  onRequestLinkIcForWallet: (Int) -> Unit,
  onUnlinkIc: (Int) -> Unit,
  onBackToWallets: () -> Unit,
  modifier: Modifier = Modifier,
) {
  BackHandler(onBack = onBackToWallets)

  if (data == null) {
    Box(modifier = modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
      Text("読み込み中…", color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
    return
  }

  val finColors = LocalFinancialColors.current
  var dropdownExpanded by remember { mutableStateOf(false) }
  val icLink = remember(icCardLinks, data.walletId) {
    icCardLinks.firstOrNull { it.walletId == data.walletId }
  }
  val chartPoints =
    remember(data.transactions) {
      data.transactions
        .asReversed()
        .mapNotNull { t -> t.postWalletBalance?.let { bal -> t.date to bal } }
    }

  LazyColumn(
    modifier = modifier.fillMaxSize(),
    contentPadding = PaddingValues(start = 16.dp, end = 16.dp, top = 12.dp, bottom = 32.dp),
    verticalArrangement = Arrangement.spacedBy(12.dp),
    horizontalAlignment = Alignment.CenterHorizontally,
  ) {
    item {
      Row(
        modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
        horizontalArrangement = Arrangement.SpaceBetween,
        verticalAlignment = Alignment.CenterVertically,
      ) {
        OutlinedButton(onClick = onBackToWallets, modifier = Modifier.testTag("wallet_detail_back_btn")) {
          Icon(
            Icons.AutoMirrored.Rounded.ArrowBack,
            contentDescription = null,
            modifier = Modifier.size(18.dp),
          )
          Spacer(Modifier.width(6.dp))
          Text("ウォレット管理へ")
        }
      }
    }

    item {
      ElevatedCard(
        colors =
          CardDefaults.elevatedCardColors(containerColor = MaterialTheme.colorScheme.surfaceContainerLow),
        shape = RoundedCornerShape(22.dp),
        modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
      ) {
        Column(modifier = Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
          ExposedDropdownMenuBox(
            expanded = dropdownExpanded,
            onExpandedChange = { dropdownExpanded = !dropdownExpanded },
          ) {
            val selectedName =
              data.wallets.firstOrNull { it.id == data.walletId }?.let { w ->
                "${Formatters.walletTypeLabel(w.type)} ・ ${w.name}" +
                  if (w.isActive) "" else "（非表示）"
              } ?: "ウォレットを選択"
            OutlinedTextField(
              value = selectedName,
              onValueChange = {},
              readOnly = true,
              label = { Text("表示するウォレット") },
              leadingIcon = { Icon(Icons.Rounded.AccountBalanceWallet, contentDescription = null) },
              trailingIcon = {
                ExposedDropdownMenuDefaults.TrailingIcon(expanded = dropdownExpanded)
              },
              modifier =
                Modifier.menuAnchor(MenuAnchorType.PrimaryNotEditable)
                  .fillMaxWidth()
                  .testTag("wallet_detail_selector"),
            )
            ExposedDropdownMenu(
              expanded = dropdownExpanded,
              onDismissRequest = { dropdownExpanded = false },
            ) {
              data.wallets.forEach { w ->
                DropdownMenuItem(
                  text = {
                    Text(
                      "${Formatters.walletTypeLabel(w.type)} ・ ${w.name}" +
                        if (w.isActive) "" else "（非表示）"
                    )
                  },
                  onClick = {
                    dropdownExpanded = false
                    onSelectWallet(w.id)
                  },
                )
              }
            }
          }

          if (data.wallet != null) {
            Row(
              modifier = Modifier.fillMaxWidth(),
              horizontalArrangement = Arrangement.SpaceBetween,
              verticalAlignment = Alignment.CenterVertically,
            ) {
              Text(
                text = "現在のウォレット残高",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
              )
              Text(
                text = Formatters.formatMoney(data.currentBalance),
                style = MaterialTheme.typography.headlineSmall.merge(MonoNumberStyle),
                fontWeight = FontWeight.Bold,
                color = if (data.currentBalance >= 0) finColors.income else finColors.expense,
              )
            }

            if (data.wallet.type == "prepaid") {
              if (icLink != null) {
                Surface(
                  color = MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.65f),
                  shape = RoundedCornerShape(12.dp),
                  modifier = Modifier.fillMaxWidth(),
                ) {
                  Row(
                    modifier = Modifier.padding(horizontal = 12.dp, vertical = 8.dp),
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(8.dp),
                  ) {
                    Icon(
                      Icons.Rounded.Contactless,
                      contentDescription = null,
                      tint = MaterialTheme.colorScheme.onTertiaryContainer,
                    )
                    Column(modifier = Modifier.weight(1f)) {
                      Text(
                        "${icLink.cardLabel} (IDm …${icLink.idmHex.takeLast(6)})",
                        style = MaterialTheme.typography.labelLarge,
                        fontWeight = FontWeight.SemiBold,
                      )
                      Text(
                        "かざすと自動取込 / カード残高 ${Formatters.formatMoney(icLink.lastKnownBalance)}",
                        style = MaterialTheme.typography.labelSmall,
                      )
                    }
                    TextButton(onClick = { onUnlinkIc(data.walletId) }) {
                      Icon(Icons.Rounded.LinkOff, contentDescription = null, modifier = Modifier.size(16.dp))
                      Spacer(Modifier.width(4.dp))
                      Text("解除", color = MaterialTheme.colorScheme.error)
                    }
                  }
                }
              } else {
                OutlinedButton(
                  onClick = { onRequestLinkIcForWallet(data.walletId) },
                  modifier = Modifier.fillMaxWidth(),
                ) {
                  Icon(Icons.Rounded.Nfc, contentDescription = null, modifier = Modifier.size(18.dp))
                  Spacer(Modifier.width(6.dp))
                  Text("このプリペイドに交通系ICカードを紐づける")
                }
              }
            }
          }
        }
      }
    }

    if (chartPoints.size >= 2) {
      item {
        ElevatedCard(
          colors =
            CardDefaults.elevatedCardColors(containerColor = MaterialTheme.colorScheme.surfaceContainerLow),
          shape = RoundedCornerShape(22.dp),
          modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
        ) {
          Column(modifier = Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Row(
              verticalAlignment = Alignment.CenterVertically,
              horizontalArrangement = Arrangement.spacedBy(8.dp),
            ) {
              Icon(
                Icons.Rounded.ShowChart,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.primary,
                modifier = Modifier.size(20.dp),
              )
              Text(
                text = "残高推移グラフ（タップで詳細）",
                style = MaterialTheme.typography.titleSmall,
                fontWeight = FontWeight.Bold,
              )
            }
            WalletBalanceHistoryChart(points = chartPoints)
          }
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
          shape = RoundedCornerShape(20.dp),
          modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
        ) {
          Box(
            modifier = Modifier.fillMaxWidth().padding(28.dp),
            contentAlignment = Alignment.Center,
          ) {
            Text(
              text = "このウォレットの取引はありません",
              color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
          }
        }
      }
    } else {
      items(data.transactions, key = { it.id }) { t ->
        val amountColor = if (t.type == "income") finColors.income else finColors.expense
        ElevatedCard(
          colors =
            CardDefaults.elevatedCardColors(
              containerColor = MaterialTheme.colorScheme.surfaceContainerLow
            ),
          shape = RoundedCornerShape(18.dp),
          modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
        ) {
          Column(modifier = Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Row(
              modifier = Modifier.fillMaxWidth(),
              horizontalArrangement = Arrangement.SpaceBetween,
              verticalAlignment = Alignment.CenterVertically,
            ) {
              Row(
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(6.dp),
              ) {
                Text(
                  text = Formatters.formatSlashDate(t.date),
                  style = MaterialTheme.typography.labelMedium,
                  color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                TypeBadge(t.type)
                if (t.isPendingLocal || t.id < 0) {
                  PendingLocalChip()
                }
              }
              Text(
                text = Formatters.formatSignedMoney(t.amount, t.type),
                style = MaterialTheme.typography.titleMedium.merge(MonoNumberStyle),
                fontWeight = FontWeight.Bold,
                color = amountColor,
              )
            }
            Text(
              text = t.description.ifBlank { "（内容なし）" },
              style = MaterialTheme.typography.bodyMedium,
              fontWeight = FontWeight.Medium,
              maxLines = 1,
              overflow = TextOverflow.Ellipsis,
            )
            Row(
              modifier = Modifier.fillMaxWidth(),
              horizontalArrangement = Arrangement.SpaceBetween,
            ) {
              Text(
                text = t.categoryName,
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
              )
              t.postWalletBalance?.let { pwb ->
                Text(
                  text = "取引後 ${Formatters.formatMoney(pwb)}",
                  style = MaterialTheme.typography.labelMedium.merge(MonoNumberStyle),
                  color = if (pwb >= 0) finColors.income else finColors.expense,
                )
              }
            }
          }
        }
      }
    }
  }
}
