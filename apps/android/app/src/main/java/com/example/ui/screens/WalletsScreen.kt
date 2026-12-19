package com.example.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.AccountBalanceWallet
import androidx.compose.material.icons.rounded.Add
import androidx.compose.material.icons.rounded.CardGiftcard
import androidx.compose.material.icons.rounded.Contactless
import androidx.compose.material.icons.rounded.ContentCopy
import androidx.compose.material.icons.rounded.CreditCard
import androidx.compose.material.icons.rounded.DeleteOutline
import androidx.compose.material.icons.rounded.Edit
import androidx.compose.material.icons.rounded.LinkOff
import androidx.compose.material.icons.rounded.Nfc
import androidx.compose.material.icons.rounded.Payments
import androidx.compose.material.icons.rounded.ShowChart
import androidx.compose.material.icons.rounded.Visibility
import androidx.compose.material.icons.rounded.VisibilityOff
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.ElevatedCard
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalClipboardManager
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.example.data.local.IcCardLinkEntity
import com.example.data.model.WalletItem
import com.example.data.model.WalletsPageData
import com.example.ui.theme.LocalFinancialColors
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.util.Formatters

@Composable
fun WalletsScreen(
  data: WalletsPageData?,
  icCardLinks: List<IcCardLinkEntity>,
  onAddWallet: (type: String, name: String, giftNumber: String) -> Unit,
  onEditWallet: (id: Int, name: String, giftNumber: String) -> Unit,
  onToggleWallet: (id: Int, nextActive: Boolean) -> Unit,
  onRequestDeleteWallet: (id: Int, name: String) -> Unit,
  onConfirmDeleteWallet: (id: Int, confirmText: String) -> Unit,
  onCancelDeleteWallet: () -> Unit,
  onOpenWalletDetail: (walletId: Int) -> Unit,
  onRequestLinkIcForWallet: (walletId: Int) -> Unit,
  onRequestNewPrepaidWithIc: () -> Unit,
  onUnlinkIc: (walletId: Int) -> Unit,
  onCopyFeedback: (String) -> Unit,
  modifier: Modifier = Modifier,
) {
  if (data == null) {
    Box(modifier = modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
      Column(
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(8.dp),
      ) {
        Icon(
          Icons.Rounded.AccountBalanceWallet,
          contentDescription = null,
          modifier = Modifier.size(36.dp),
          tint = MaterialTheme.colorScheme.primary,
        )
        Text(
          text = "ウォレットを読み込んでいます…",
          style = MaterialTheme.typography.bodyMedium,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
      }
    }
    return
  }

  var showAddSheet by remember { mutableStateOf(false) }
  var editingWallet by remember { mutableStateOf<WalletItem?>(null) }
  val hasAny2fa = data.has2fa || data.hasPasskey

  BoxWithConstraints(modifier = modifier.fillMaxSize()) {
    val cols =
      when {
        maxWidth >= 960.dp -> 3
        maxWidth >= 600.dp -> 2
        else -> 1
      }

    LazyColumn(
      modifier = Modifier.fillMaxSize(),
      contentPadding = PaddingValues(start = 16.dp, end = 16.dp, top = 12.dp, bottom = 92.dp),
      verticalArrangement = Arrangement.spacedBy(12.dp),
      horizontalAlignment = Alignment.CenterHorizontally,
    ) {
      item {
        Row(
          modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
          horizontalArrangement = Arrangement.SpaceBetween,
          verticalAlignment = Alignment.CenterVertically,
        ) {
          Row(
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(10.dp),
            modifier = Modifier.weight(1f),
          ) {
            Icon(
              Icons.Rounded.AccountBalanceWallet,
              contentDescription = null,
              tint = MaterialTheme.colorScheme.primary,
            )
            Column {
              Text(
                text = "現金・プリペイド・ギフト",
                style = MaterialTheme.typography.titleMedium,
                fontWeight = FontWeight.Bold,
              )
              Text(
                text = "${data.wallets.size}件のウォレット / IC連携 ${icCardLinks.size}件",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
              )
            }
          }
          Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            OutlinedButton(
              onClick = onRequestNewPrepaidWithIc,
              modifier = Modifier.testTag("wallets_nfc_scan_button"),
            ) {
              Icon(Icons.Rounded.Nfc, contentDescription = null, modifier = Modifier.size(18.dp))
              Spacer(Modifier.width(4.dp))
              Text("IC読取")
            }
            Button(
              onClick = { showAddSheet = true },
              modifier = Modifier.testTag("add_wallet_button"),
            ) {
              Icon(Icons.Rounded.Add, contentDescription = null, modifier = Modifier.size(18.dp))
              Spacer(Modifier.width(4.dp))
              Text("追加")
            }
          }
        }
      }

      if (data.showDeleteConfirm) {
        item {
          WalletDeleteConfirmCard(
            walletId = data.confirmDeleteId,
            walletName = data.deleteWalletName,
            onConfirm = onConfirmDeleteWallet,
            onCancel = onCancelDeleteWallet,
            modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
          )
        }
      }

      if (data.wallets.isEmpty()) {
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
                Icons.Rounded.AccountBalanceWallet,
                contentDescription = null,
                modifier = Modifier.size(40.dp),
                tint = MaterialTheme.colorScheme.onSurfaceVariant,
              )
              Text("ウォレットがありません", color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
          }
        }
      } else {
        val chunked = data.wallets.chunked(cols)
        items(chunked) { rowItems ->
          Row(
            modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
            horizontalArrangement = Arrangement.spacedBy(12.dp),
          ) {
            rowItems.forEach { w ->
              val icLink = icCardLinks.firstOrNull { it.walletId == w.id }
              WalletCard(
                wallet = w,
                icLink = icLink,
                hasAny2fa = hasAny2fa,
                onOpenDetail = { onOpenWalletDetail(w.id) },
                onEdit = { editingWallet = w },
                onToggleActive = { onToggleWallet(w.id, !w.isActive) },
                onRequestDelete = { onRequestDeleteWallet(w.id, w.name) },
                onRequestLinkIc = { onRequestLinkIcForWallet(w.id) },
                onUnlinkIc = { onUnlinkIc(w.id) },
                onCopyFeedback = onCopyFeedback,
                modifier = Modifier.weight(1f),
              )
            }
            repeat(cols - rowItems.size) { Spacer(Modifier.weight(1f)) }
          }
        }
      }
    }
  }

  if (showAddSheet) {
    WalletEditorSheet(
      initial = null,
      onSave = { type, name, gift, linkIcAfter ->
        showAddSheet = false
        if (linkIcAfter && type == "prepaid") {
          onRequestNewPrepaidWithIc()
        } else {
          onAddWallet(type, name, gift)
        }
      },
      onDismiss = { showAddSheet = false },
    )
  }

  editingWallet?.let { w ->
    WalletEditorSheet(
      initial = w,
      onSave = { _, name, gift, _ ->
        editingWallet = null
        onEditWallet(w.id, name, gift)
      },
      onDismiss = { editingWallet = null },
    )
  }
}

@Composable
private fun WalletCard(
  wallet: WalletItem,
  icLink: IcCardLinkEntity?,
  hasAny2fa: Boolean,
  onOpenDetail: () -> Unit,
  onEdit: () -> Unit,
  onToggleActive: () -> Unit,
  onRequestDelete: () -> Unit,
  onRequestLinkIc: () -> Unit,
  onUnlinkIc: () -> Unit,
  onCopyFeedback: (String) -> Unit,
  modifier: Modifier = Modifier,
) {
  val finColors = LocalFinancialColors.current
  val clipboard = LocalClipboardManager.current
  val icon =
    when (wallet.type) {
      "prepaid" -> if (icLink != null) Icons.Rounded.Contactless else Icons.Rounded.CreditCard
      "gift" -> Icons.Rounded.CardGiftcard
      else -> Icons.Rounded.Payments
    }

  ElevatedCard(
    colors =
      CardDefaults.elevatedCardColors(
        containerColor =
          if (wallet.isActive) MaterialTheme.colorScheme.surfaceContainerLow
          else MaterialTheme.colorScheme.surfaceContainerLow.copy(alpha = 0.55f)
      ),
    shape = RoundedCornerShape(24.dp),
    modifier = modifier.testTag("wallet_card_${wallet.id}"),
  ) {
    Column(modifier = Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
      Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        Surface(
          color =
            if (icLink != null) MaterialTheme.colorScheme.tertiaryContainer
            else MaterialTheme.colorScheme.primaryContainer,
          shape = RoundedCornerShape(14.dp),
          modifier = Modifier.size(42.dp),
        ) {
          Box(contentAlignment = Alignment.Center) {
            Icon(
              icon,
              contentDescription = null,
              tint =
                if (icLink != null) MaterialTheme.colorScheme.onTertiaryContainer
                else MaterialTheme.colorScheme.onPrimaryContainer,
            )
          }
        }
        Column(modifier = Modifier.weight(1f)) {
          Text(
            text = wallet.name,
            style = MaterialTheme.typography.titleMedium,
            fontWeight = FontWeight.Bold,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
          )
          Row(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
            Surface(
              color = MaterialTheme.colorScheme.secondaryContainer,
              shape = RoundedCornerShape(6.dp),
            ) {
              Text(
                text = Formatters.walletTypeLabel(wallet.type),
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSecondaryContainer,
                modifier = Modifier.padding(horizontal = 6.dp, vertical = 2.dp),
              )
            }
            if (!wallet.isActive) {
              Surface(
                color = MaterialTheme.colorScheme.surfaceVariant,
                shape = RoundedCornerShape(6.dp),
              ) {
                Text(
                  text = "非表示",
                  style = MaterialTheme.typography.labelSmall,
                  color = MaterialTheme.colorScheme.onSurfaceVariant,
                  modifier = Modifier.padding(horizontal = 6.dp, vertical = 2.dp),
                )
              }
            }
          }
        }
      }

      if (wallet.type == "gift" && !wallet.giftNumber.isNullOrBlank()) {
        Row(verticalAlignment = Alignment.CenterVertically) {
          Text(
            text = wallet.giftNumber,
            style = MaterialTheme.typography.bodySmall.merge(MonoNumberStyle),
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.weight(1f),
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
          )
          IconButton(
            onClick = {
              clipboard.setText(AnnotatedString(wallet.giftNumber))
              onCopyFeedback("ギフト券番号をコピーしました。")
            }
          ) {
            Icon(
              Icons.Rounded.ContentCopy,
              contentDescription = "番号をコピー",
              modifier = Modifier.size(18.dp),
            )
          }
        }
      }

      Text(
        text = Formatters.formatMoney(wallet.balance),
        style = MaterialTheme.typography.headlineSmall.merge(MonoNumberStyle),
        fontWeight = FontWeight.Bold,
        color = if (wallet.balance >= 0) finColors.income else finColors.expense,
      )

      // Transportation IC card link badge/action for prepaid wallets
      if (wallet.type == "prepaid") {
        if (icLink != null) {
          Surface(
            color = MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.72f),
            shape = RoundedCornerShape(12.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Row(
              modifier = Modifier.padding(horizontal = 10.dp, vertical = 6.dp),
              verticalAlignment = Alignment.CenterVertically,
              horizontalArrangement = Arrangement.spacedBy(8.dp),
            ) {
              Icon(
                Icons.Rounded.Contactless,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.onTertiaryContainer,
                modifier = Modifier.size(18.dp),
              )
              Column(modifier = Modifier.weight(1f)) {
                Text(
                  text = "${icLink.cardLabel} (…${icLink.idmHex.takeLast(4)})",
                  style = MaterialTheme.typography.labelMedium,
                  fontWeight = FontWeight.SemiBold,
                  color = MaterialTheme.colorScheme.onTertiaryContainer,
                  maxLines = 1,
                  overflow = TextOverflow.Ellipsis,
                )
                Text(
                  text = "カード最終残高 ${Formatters.formatMoney(icLink.lastKnownBalance)}",
                  style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
                  color = MaterialTheme.colorScheme.onTertiaryContainer.copy(alpha = 0.85f),
                )
              }
              IconButton(
                onClick = onUnlinkIc,
                modifier = Modifier.testTag("wallet_ic_unlink_${wallet.id}"),
              ) {
                Icon(
                  Icons.Rounded.LinkOff,
                  contentDescription = "ICカード連携解除",
                  tint = MaterialTheme.colorScheme.error,
                  modifier = Modifier.size(18.dp),
                )
              }
            }
          }
        } else {
          OutlinedButton(
            onClick = onRequestLinkIc,
            modifier = Modifier.fillMaxWidth().testTag("wallet_ic_link_${wallet.id}"),
          ) {
            Icon(Icons.Rounded.Nfc, contentDescription = null, modifier = Modifier.size(16.dp))
            Spacer(Modifier.width(6.dp))
            Text("交通系ICカードを紐づけ")
          }
        }
      }

      Row(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.spacedBy(6.dp),
        verticalAlignment = Alignment.CenterVertically,
      ) {
        OutlinedButton(
          onClick = onOpenDetail,
          contentPadding = PaddingValues(horizontal = 10.dp, vertical = 6.dp),
          modifier = Modifier.weight(1f).testTag("wallet_detail_btn_${wallet.id}"),
        ) {
          Icon(Icons.Rounded.ShowChart, contentDescription = null, modifier = Modifier.size(16.dp))
          Spacer(Modifier.width(4.dp))
          Text("推移", maxLines = 1)
        }
        IconButton(onClick = onEdit, modifier = Modifier.testTag("wallet_edit_btn_${wallet.id}")) {
          Icon(Icons.Rounded.Edit, contentDescription = "編集", modifier = Modifier.size(20.dp))
        }
        IconButton(
          onClick = onToggleActive,
          modifier = Modifier.testTag("wallet_toggle_btn_${wallet.id}"),
        ) {
          Icon(
            if (wallet.isActive) Icons.Rounded.Visibility else Icons.Rounded.VisibilityOff,
            contentDescription = if (wallet.isActive) "表示中（タップで非表示）" else "非表示（タップで表示）",
            modifier = Modifier.size(20.dp),
          )
        }
        IconButton(
          onClick = onRequestDelete,
          enabled = hasAny2fa,
          modifier = Modifier.testTag("wallet_delete_btn_${wallet.id}"),
        ) {
          Icon(
            Icons.Rounded.DeleteOutline,
            contentDescription = if (hasAny2fa) "削除" else "2FA設定後に削除可能",
            modifier = Modifier.size(20.dp),
            tint =
              if (hasAny2fa) MaterialTheme.colorScheme.error
              else MaterialTheme.colorScheme.onSurfaceVariant.copy(alpha = 0.35f),
          )
        }
      }
    }
  }
}

@Composable
private fun WalletDeleteConfirmCard(
  walletId: Int,
  walletName: String,
  onConfirm: (Int, String) -> Unit,
  onCancel: () -> Unit,
  modifier: Modifier = Modifier,
) {
  var confirmText by remember(walletId) { mutableStateOf("") }
  ElevatedCard(
    colors =
      CardDefaults.elevatedCardColors(
        containerColor = MaterialTheme.colorScheme.errorContainer.copy(alpha = 0.6f)
      ),
    shape = RoundedCornerShape(20.dp),
    modifier = modifier,
  ) {
    Column(modifier = Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
      Text(
        text = "「${walletName}」の削除確認",
        style = MaterialTheme.typography.titleMedium,
        fontWeight = FontWeight.Bold,
        color = MaterialTheme.colorScheme.error,
      )
      Text(
        text = "このウォレットのすべての取引も削除されます。確認のためウォレット名「${walletName}」を入力してください。",
        style = MaterialTheme.typography.bodySmall,
      )
      OutlinedTextField(
        value = confirmText,
        onValueChange = { confirmText = it },
        label = { Text("ウォレット名") },
        singleLine = true,
        modifier = Modifier.fillMaxWidth().testTag("wallet_delete_confirm_input"),
      )
      Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        TextButton(onClick = onCancel) { Text("キャンセル") }
        Button(
          onClick = { onConfirm(walletId, confirmText) },
          enabled = confirmText.trim() == walletName && walletName.isNotBlank(),
          colors = ButtonDefaults.buttonColors(containerColor = MaterialTheme.colorScheme.error),
          modifier = Modifier.testTag("wallet_delete_confirm_execute"),
        ) {
          Text("削除実行")
        }
      }
    }
  }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun WalletEditorSheet(
  initial: WalletItem?,
  onSave: (type: String, name: String, giftNumber: String, linkIcAfter: Boolean) -> Unit,
  onDismiss: () -> Unit,
) {
  val sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true)
  var type by remember(initial) { mutableStateOf(initial?.type ?: "cash") }
  var name by remember(initial) { mutableStateOf(initial?.name ?: "") }
  var giftNumber by remember(initial) { mutableStateOf(initial?.giftNumber ?: "") }
  var linkIcAfter by remember(initial) { mutableStateOf(false) }

  ModalBottomSheet(onDismissRequest = onDismiss, sheetState = sheetState) {
    Column(
      modifier =
        Modifier.fillMaxWidth()
          .verticalScroll(rememberScrollState())
          .padding(horizontal = 20.dp)
          .padding(bottom = 24.dp)
          .navigationBarsPadding()
          .imePadding(),
      verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
      Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(8.dp),
      ) {
        Icon(Icons.Rounded.AccountBalanceWallet, contentDescription = null, tint = MaterialTheme.colorScheme.primary)
        Text(
          text = if (initial == null) "ウォレット追加" else "ウォレット編集",
          style = MaterialTheme.typography.titleLarge,
          fontWeight = FontWeight.Bold,
        )
      }
      if (initial == null) {
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
          listOf(
            Triple("cash", "現金", Icons.Rounded.Payments),
            Triple("prepaid", "プリペイド", Icons.Rounded.CreditCard),
            Triple("gift", "ギフト", Icons.Rounded.CardGiftcard),
          ).forEach { (k, lbl, ic) ->
            FilterChip(
              selected = type == k,
              onClick = { type = k },
              leadingIcon = { Icon(ic, contentDescription = null, modifier = Modifier.size(16.dp)) },
              label = { Text(lbl) },
              modifier = Modifier.weight(1f),
            )
          }
        }
      }

      if (initial == null && type == "prepaid") {
        Surface(
          color = MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.55f),
          shape = RoundedCornerShape(14.dp),
          modifier = Modifier.fillMaxWidth(),
        ) {
          Row(
            modifier = Modifier.padding(horizontal = 12.dp, vertical = 10.dp),
            verticalAlignment = Alignment.CenterVertically,
          ) {
            Icon(Icons.Rounded.Nfc, contentDescription = null, tint = MaterialTheme.colorScheme.onTertiaryContainer)
            Spacer(Modifier.width(10.dp))
            Column(modifier = Modifier.weight(1f)) {
              Text(
                "交通系ICカードをスキャンして作成",
                style = MaterialTheme.typography.labelLarge,
                fontWeight = FontWeight.SemiBold,
              )
              Text(
                "Suica / PASMO等を読んで履歴範囲・残高調整を選びながら作成します。",
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
              )
            }
            Spacer(Modifier.width(8.dp))
            Switch(checked = linkIcAfter, onCheckedChange = { linkIcAfter = it })
          }
        }
      }

      if (!(initial == null && type == "prepaid" && linkIcAfter)) {
        OutlinedTextField(
          value = name,
          onValueChange = { if (it.length <= 50) name = it },
          label = { Text("名称") },
          placeholder = { Text("例: PayPay、Suica、図書カード") },
          singleLine = true,
          modifier = Modifier.fillMaxWidth().testTag("wallet_name_input"),
        )
      }

      if (type == "gift" || initial != null) {
        OutlinedTextField(
          value = giftNumber,
          onValueChange = { if (it.length <= 50) giftNumber = it },
          label = { Text("ギフト券番号（任意）") },
          placeholder = { Text("例: 1234-5678-9012") },
          singleLine = true,
          modifier = Modifier.fillMaxWidth().testTag("wallet_gift_input"),
        )
      }
      Spacer(Modifier.height(4.dp))
      Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        OutlinedButton(onClick = onDismiss, modifier = Modifier.weight(1f)) { Text("キャンセル") }
        Button(
          onClick = { onSave(type, name.trim(), giftNumber.trim(), linkIcAfter) },
          enabled = (initial == null && type == "prepaid" && linkIcAfter) || name.isNotBlank(),
          modifier = Modifier.weight(1f).testTag("wallet_save_button"),
        ) {
          Text(
            when {
              initial != null -> "更新する"
              type == "prepaid" && linkIcAfter -> "ICカード読取へ"
              else -> "追加する"
            }
          )
        }
      }
    }
  }
}
