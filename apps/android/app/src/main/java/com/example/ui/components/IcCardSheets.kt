package com.example.ui.components

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Contactless
import androidx.compose.material.icons.rounded.CreditCard
import androidx.compose.material.icons.rounded.Nfc
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExposedDropdownMenuBox
import androidx.compose.material3.ExposedDropdownMenuDefaults
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.MenuAnchorType
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.RadioButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import com.example.data.local.IcBalanceDiffMode
import com.example.data.local.IcHistoryStartMode
import com.example.data.model.CategoryItem
import com.example.data.model.WalletItem
import com.example.nfc.FelicaCardScanResult
import com.example.ui.theme.LocalFinancialColors
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.util.Formatters
import kotlin.math.abs

@Composable
fun NfcScanWaitDialog(
  targetWalletName: String?,
  hasNfcHardware: Boolean,
  isNfcEnabled: Boolean,
  onOpenNfcSettings: () -> Unit,
  onDismiss: () -> Unit,
) {
  AlertDialog(
    onDismissRequest = onDismiss,
    icon = { Icon(Icons.Rounded.Nfc, contentDescription = null, tint = MaterialTheme.colorScheme.primary) },
    title = { Text("交通系ICカードをかざしてください") },
    text = {
      Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
        Text(
          text =
            if (!targetWalletName.isNullOrBlank()) {
              "プリペイド「${targetWalletName}」に紐づける交通系ICカード（Suica / PASMO / ICOCA等）を端末のNFCリーダーにかざしてください。"
            } else {
              "新しく作成するプリペイドに紐づける交通系ICカード（Suica / PASMO / ICOCA等）を端末のNFCリーダーにかざしてください。"
            },
          style = MaterialTheme.typography.bodyMedium,
        )
        when {
          !hasNfcHardware -> {
            Surface(color = MaterialTheme.colorScheme.errorContainer, shape = RoundedCornerShape(12.dp)) {
              Text(
                "この端末にはNFCリーダーが搭載されていないためカードを読み取れません。",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onErrorContainer,
                modifier = Modifier.padding(10.dp),
              )
            }
          }
          !isNfcEnabled -> {
            Surface(color = MaterialTheme.colorScheme.tertiaryContainer, shape = RoundedCornerShape(12.dp)) {
              Column(modifier = Modifier.padding(10.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                Text("端末のNFC設定がオフになっています。設定からNFCを有効にしてください。", style = MaterialTheme.typography.bodySmall)
                OutlinedButton(onClick = onOpenNfcSettings) { Text("NFC設定を開く") }
              }
            }
          }
          else -> {
            LinearProgressIndicator(modifier = Modifier.fillMaxWidth())
            Text(
              "読み取り待機中…（FeliCa 履歴サービス 0x090F）",
              style = MaterialTheme.typography.labelSmall,
              color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
          }
        }
      }
    },
    confirmButton = {},
    dismissButton = {
      TextButton(onClick = onDismiss) { Text("キャンセル") }
    },
  )
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun IcCardLinkSetupSheet(
  scan: FelicaCardScanResult,
  prepaidWallets: List<WalletItem>,
  categories: List<CategoryItem>,
  initialTargetWalletId: Int?,
  onLinkExisting: (
    walletId: Int,
    cardLabel: String,
    expCatId: Int,
    incCatId: Int,
    startMode: IcHistoryStartMode,
    fromDateIso: String?,
    diffMode: IcBalanceDiffMode,
  ) -> Unit,
  onCreateNewWithIc: (
    walletName: String,
    cardLabel: String,
    expCatId: Int,
    incCatId: Int,
    startMode: IcHistoryStartMode,
    fromDateIso: String?,
    diffMode: IcBalanceDiffMode,
  ) -> Unit,
  onDismiss: () -> Unit,
) {
  val sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true)
  val finColors = LocalFinancialColors.current

  val expCats = remember(categories) { categories.filter { it.type == "expense" } }
  val incCats = remember(categories) { categories.filter { it.type == "income" } }

  var createNewMode by remember(initialTargetWalletId, prepaidWallets) {
    mutableStateOf(initialTargetWalletId == null && prepaidWallets.isEmpty())
  }
  var selectedWalletId by remember(initialTargetWalletId, prepaidWallets) {
    mutableIntStateOf(initialTargetWalletId ?: prepaidWallets.firstOrNull()?.id ?: 0)
  }
  var walletMenuOpen by remember { mutableStateOf(false) }

  var newWalletName by remember { mutableStateOf("交通系IC (${scan.idmHex.takeLast(4)})") }
  var cardLabel by remember { mutableStateOf("交通系IC (${scan.idmHex.takeLast(4)})") }

  val defaultExpId =
    remember(expCats) {
      expCats.firstOrNull { it.name.contains("交通") || it.name.contains("電車") }?.id
        ?: expCats.firstOrNull()?.id
        ?: 0
    }
  val defaultIncId =
    remember(incCats) {
      incCats.firstOrNull { it.name.contains("チャージ") || it.name.contains("入金") || it.name.contains("その他") }?.id
        ?: incCats.firstOrNull()?.id
        ?: 0
    }
  var selectedExpCatId by remember(defaultExpId) { mutableIntStateOf(defaultExpId) }
  var selectedIncCatId by remember(defaultIncId) { mutableIntStateOf(defaultIncId) }
  var expCatMenuOpen by remember { mutableStateOf(false) }
  var incCatMenuOpen by remember { mutableStateOf(false) }

  var startMode by remember { mutableStateOf(IcHistoryStartMode.ALL) }
  var fromDateIso by remember {
    mutableStateOf(scan.entriesChronological.firstOrNull()?.dateIso ?: Formatters.todayIso())
  }
  var diffMode by remember {
    mutableStateOf(
      if (initialTargetWalletId != null || prepaidWallets.isNotEmpty())
        IcBalanceDiffMode.ADJUST_TO_CARD_BALANCE
      else IcBalanceDiffMode.INITIAL_BEFORE_HISTORY
    )
  }

  val targetWallet = if (createNewMode) null else prepaidWallets.firstOrNull { it.id == selectedWalletId }
  val existingBalance = targetWallet?.balance ?: 0L

  val previewEntries =
    when (startMode) {
      IcHistoryStartMode.ALL -> scan.entriesChronological
      IcHistoryStartMode.FROM_DATE -> scan.entriesChronological.filter { it.dateIso >= fromDateIso }
      IcHistoryStartMode.FUTURE_ONLY -> emptyList()
    }
  val importedNet = previewEntries.sumOf { if (it.type == "income") it.amount else -it.amount }
  val neededDiff =
    if (diffMode == IcBalanceDiffMode.NONE) 0L
    else scan.currentBalance - (existingBalance + importedNet)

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
      Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        Surface(
          color = MaterialTheme.colorScheme.primaryContainer,
          shape = RoundedCornerShape(14.dp),
          modifier = Modifier.size(44.dp),
        ) {
          Column(
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.Center,
          ) {
            Icon(Icons.Rounded.Contactless, contentDescription = null, tint = MaterialTheme.colorScheme.onPrimaryContainer)
          }
        }
        Column(modifier = Modifier.weight(1f)) {
          Text("交通系ICカードを検出", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
          Text(
            "IDm: ${scan.idmHex} ・ 履歴 ${scan.entriesChronological.size}件",
            style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
            color = MaterialTheme.colorScheme.onSurfaceVariant,
          )
        }
        Text(
          text = Formatters.formatMoney(scan.currentBalance),
          style = MaterialTheme.typography.titleLarge.merge(MonoNumberStyle),
          fontWeight = FontWeight.Bold,
          color = finColors.income,
        )
      }

      if (initialTargetWalletId == null && prepaidWallets.isNotEmpty()) {
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
          FilterChip(
            selected = !createNewMode,
            onClick = { createNewMode = false },
            label = { Text("既存プリペイドに紐づけ") },
            modifier = Modifier.weight(1f),
          )
          FilterChip(
            selected = createNewMode,
            onClick = { createNewMode = true },
            label = { Text("新規プリペイド作成") },
            modifier = Modifier.weight(1f),
          )
        }
      }

      if (createNewMode) {
        OutlinedTextField(
          value = newWalletName,
          onValueChange = { if (it.length <= 50) newWalletName = it },
          label = { Text("作成するプリペイドウォレット名") },
          singleLine = true,
          modifier = Modifier.fillMaxWidth().testTag("ic_new_wallet_name"),
        )
      } else if (prepaidWallets.isNotEmpty()) {
        ExposedDropdownMenuBox(
          expanded = walletMenuOpen,
          onExpandedChange = { walletMenuOpen = !walletMenuOpen },
        ) {
          val wLabel =
            targetWallet?.let { "${it.name} (現在 ${Formatters.formatMoney(it.balance)})" } ?: "選択してください"
          OutlinedTextField(
            value = wLabel,
            onValueChange = {},
            readOnly = true,
            label = { Text("紐づけるプリペイドウォレット") },
            leadingIcon = { Icon(Icons.Rounded.CreditCard, contentDescription = null) },
            trailingIcon = { ExposedDropdownMenuDefaults.TrailingIcon(expanded = walletMenuOpen) },
            modifier = Modifier.menuAnchor(MenuAnchorType.PrimaryNotEditable).fillMaxWidth(),
          )
          ExposedDropdownMenu(expanded = walletMenuOpen, onDismissRequest = { walletMenuOpen = false }) {
            prepaidWallets.forEach { w ->
              DropdownMenuItem(
                text = { Text("${w.name} (${Formatters.formatMoney(w.balance)})") },
                onClick = {
                  selectedWalletId = w.id
                  walletMenuOpen = false
                },
              )
            }
          }
        }
      }

      OutlinedTextField(
        value = cardLabel,
        onValueChange = { if (it.length <= 30) cardLabel = it },
        label = { Text("カード識別名（明細のメモ/件名に表示）") },
        singleLine = true,
        modifier = Modifier.fillMaxWidth(),
      )

      Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        ExposedDropdownMenuBox(
          expanded = expCatMenuOpen,
          onExpandedChange = { expCatMenuOpen = !expCatMenuOpen },
          modifier = Modifier.weight(1f),
        ) {
          val lbl = expCats.firstOrNull { it.id == selectedExpCatId }?.name ?: "選択"
          OutlinedTextField(
            value = lbl,
            onValueChange = {},
            readOnly = true,
            label = { Text("乗車/利用カテゴリ") },
            trailingIcon = { ExposedDropdownMenuDefaults.TrailingIcon(expanded = expCatMenuOpen) },
            modifier = Modifier.menuAnchor(MenuAnchorType.PrimaryNotEditable).fillMaxWidth(),
          )
          ExposedDropdownMenu(expanded = expCatMenuOpen, onDismissRequest = { expCatMenuOpen = false }) {
            expCats.forEach { c ->
              DropdownMenuItem(
                text = { Text(c.name) },
                onClick = {
                  selectedExpCatId = c.id
                  expCatMenuOpen = false
                },
              )
            }
          }
        }

        ExposedDropdownMenuBox(
          expanded = incCatMenuOpen,
          onExpandedChange = { incCatMenuOpen = !incCatMenuOpen },
          modifier = Modifier.weight(1f),
        ) {
          val lbl = incCats.firstOrNull { it.id == selectedIncCatId }?.name ?: "選択"
          OutlinedTextField(
            value = lbl,
            onValueChange = {},
            readOnly = true,
            label = { Text("チャージ/入金カテゴリ") },
            trailingIcon = { ExposedDropdownMenuDefaults.TrailingIcon(expanded = incCatMenuOpen) },
            modifier = Modifier.menuAnchor(MenuAnchorType.PrimaryNotEditable).fillMaxWidth(),
          )
          ExposedDropdownMenu(expanded = incCatMenuOpen, onDismissRequest = { incCatMenuOpen = false }) {
            incCats.forEach { c ->
              DropdownMenuItem(
                text = { Text(c.name) },
                onClick = {
                  selectedIncCatId = c.id
                  incCatMenuOpen = false
                },
              )
            }
          }
        }
      }

      HorizontalDivider()

      Text("履歴の取り込み範囲", style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold)
      Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
        IcOptionRadio(
          selected = startMode == IcHistoryStartMode.ALL,
          onClick = { startMode = IcHistoryStartMode.ALL },
          title = "読み取れたすべての履歴を取り込む (${scan.entriesChronological.size}件)",
        )
        IcOptionRadio(
          selected = startMode == IcHistoryStartMode.FROM_DATE,
          onClick = { startMode = IcHistoryStartMode.FROM_DATE },
          title = "指定日以降の履歴のみ取り込む",
        )
        if (startMode == IcHistoryStartMode.FROM_DATE) {
          DatePickerField(
            label = "取り込み開始日",
            isoDate = fromDateIso,
            onIsoDateChange = { fromDateIso = it },
          )
        }
        IcOptionRadio(
          selected = startMode == IcHistoryStartMode.FUTURE_ONLY,
          onClick = { startMode = IcHistoryStartMode.FUTURE_ONLY },
          title = "今回は取り込まず、次回かざした増分から記録",
        )
      }

      HorizontalDivider()

      Text("残高差額の処理方法", style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold)
      Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
        IcOptionRadio(
          selected = diffMode == IcBalanceDiffMode.ADJUST_TO_CARD_BALANCE,
          onClick = { diffMode = IcBalanceDiffMode.ADJUST_TO_CARD_BALANCE },
          title = "現在残高がカード残高と一致するよう調整取引を作成（本日付）",
        )
        IcOptionRadio(
          selected = diffMode == IcBalanceDiffMode.INITIAL_BEFORE_HISTORY,
          onClick = { diffMode = IcBalanceDiffMode.INITIAL_BEFORE_HISTORY },
          title = "取込履歴より前の初期残高として調整取引を作成",
        )
        IcOptionRadio(
          selected = diffMode == IcBalanceDiffMode.NONE,
          onClick = { diffMode = IcBalanceDiffMode.NONE },
          title = "残高差額を調整しない（履歴の増減分のみ追加）",
        )
      }

      Surface(
        color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.6f),
        shape = RoundedCornerShape(14.dp),
        modifier = Modifier.fillMaxWidth(),
      ) {
        Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(3.dp)) {
          Text("実行プレビュー", style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold)
          Text(
            text =
              "新規登録明細: ${previewEntries.size}件" +
                if (neededDiff != 0L) {
                  val sign = if (neededDiff > 0) "+" else "-"
                  " ＋ 残高調整 ${sign}${Formatters.formatMoney(abs(neededDiff))}"
                } else {
                  "（差額調整なし）"
                },
            style = MaterialTheme.typography.bodySmall,
          )
        }
      }

      Spacer(Modifier.height(4.dp))
      Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        OutlinedButton(onClick = onDismiss, modifier = Modifier.weight(1f)) { Text("キャンセル") }
        Button(
          onClick = {
            if (createNewMode) {
              onCreateNewWithIc(
                newWalletName,
                cardLabel,
                selectedExpCatId,
                selectedIncCatId,
                startMode,
                if (startMode == IcHistoryStartMode.FROM_DATE) fromDateIso else null,
                diffMode,
              )
            } else if (selectedWalletId > 0) {
              onLinkExisting(
                selectedWalletId,
                cardLabel,
                selectedExpCatId,
                selectedIncCatId,
                startMode,
                if (startMode == IcHistoryStartMode.FROM_DATE) fromDateIso else null,
                diffMode,
              )
            }
          },
          enabled =
            (createNewMode && newWalletName.isNotBlank() || !createNewMode && selectedWalletId > 0) &&
              selectedExpCatId > 0 &&
              selectedIncCatId > 0,
          modifier = Modifier.weight(1f).testTag("ic_link_confirm_button"),
        ) {
          Text("連携して取り込む")
        }
      }
    }
  }
}

@Composable
private fun IcOptionRadio(selected: Boolean, onClick: () -> Unit, title: String) {
  Row(
    modifier = Modifier.fillMaxWidth().padding(vertical = 2.dp),
    verticalAlignment = Alignment.CenterVertically,
  ) {
    RadioButton(selected = selected, onClick = onClick)
    Spacer(Modifier.width(4.dp))
    Text(text = title, style = MaterialTheme.typography.bodySmall)
  }
}
