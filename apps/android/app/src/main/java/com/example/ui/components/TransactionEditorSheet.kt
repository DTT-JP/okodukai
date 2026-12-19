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
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExposedDropdownMenuBox
import androidx.compose.material3.ExposedDropdownMenuDefaults
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.MenuAnchorType
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import com.example.data.model.CategoryItem
import com.example.data.model.TransactionItem
import com.example.data.model.WalletItem
import com.example.ui.theme.LocalFinancialColors
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.util.Formatters

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun TransactionEditorSheet(
  initial: TransactionItem?,
  defaultDate: String,
  wallets: List<WalletItem>,
  categories: List<CategoryItem>,
  onSave: (
    type: String,
    date: String,
    amount: String,
    walletId: Int,
    categoryId: Int,
    description: String,
    notes: String,
  ) -> Unit,
  onDismiss: () -> Unit,
) {
  val sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true)
  var type by remember(initial) { mutableStateOf(initial?.type ?: "expense") }
  var date by remember(initial, defaultDate) {
    mutableStateOf(initial?.date?.ifBlank { defaultDate } ?: defaultDate.ifBlank { Formatters.todayIso() })
  }
  var amount by remember(initial) { mutableStateOf(initial?.amount?.toString() ?: "") }
  var selectedWalletId by remember(initial, wallets) {
    mutableIntStateOf(initial?.walletId ?: wallets.firstOrNull()?.id ?: 0)
  }
  val filteredCategories = remember(type, categories) { categories.filter { it.type == type } }
  var selectedCategoryId by remember(initial, type, filteredCategories) {
    val initCat = initial?.categoryId
    val valid = filteredCategories.any { it.id == initCat }
    mutableIntStateOf(if (valid && initCat != null) initCat else filteredCategories.firstOrNull()?.id ?: 0)
  }
  var description by remember(initial) { mutableStateOf(initial?.description ?: "") }
  var notes by remember(initial) { mutableStateOf(initial?.notes ?: "") }

  var walletExpanded by remember { mutableStateOf(false) }
  var catExpanded by remember { mutableStateOf(false) }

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
      Text(
        text = if (initial == null) "取引を追加" else "取引を編集",
        style = MaterialTheme.typography.titleLarge,
        fontWeight = FontWeight.Bold,
      )

      Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        FilterChip(
          selected = type == "expense",
          onClick = {
            type = "expense"
            val firstExp = categories.firstOrNull { it.type == "expense" }?.id ?: 0
            if (categories.none { it.id == selectedCategoryId && it.type == "expense" }) {
              selectedCategoryId = firstExp
            }
          },
          label = { Text("支出") },
          modifier = Modifier.weight(1f).testTag("tx_type_expense_chip"),
        )
        FilterChip(
          selected = type == "income",
          onClick = {
            type = "income"
            val firstInc = categories.firstOrNull { it.type == "income" }?.id ?: 0
            if (categories.none { it.id == selectedCategoryId && it.type == "income" }) {
              selectedCategoryId = firstInc
            }
          },
          label = { Text("収入") },
          modifier = Modifier.weight(1f).testTag("tx_type_income_chip"),
        )
      }

      DatePickerField(
        label = "日付",
        isoDate = date,
        onIsoDateChange = { date = it },
        testTag = "tx_date_input",
      )

      OutlinedTextField(
        value = amount,
        onValueChange = { amount = it.filter { ch -> ch.isDigit() } },
        label = { Text("金額 (円)") },
        placeholder = { Text("例: 1500") },
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
        singleLine = true,
        modifier = Modifier.fillMaxWidth().testTag("tx_amount_input"),
      )

      // Wallet Dropdown
      ExposedDropdownMenuBox(
        expanded = walletExpanded,
        onExpandedChange = { walletExpanded = !walletExpanded },
      ) {
        val wName =
          wallets.firstOrNull { it.id == selectedWalletId }?.let {
            "${Formatters.walletTypeLabel(it.type)}: ${it.name}"
          } ?: "選択してください"
        OutlinedTextField(
          value = wName,
          onValueChange = {},
          readOnly = true,
          label = { Text("ウォレット") },
          trailingIcon = { ExposedDropdownMenuDefaults.TrailingIcon(expanded = walletExpanded) },
          modifier =
            Modifier.menuAnchor(MenuAnchorType.PrimaryNotEditable)
              .fillMaxWidth()
              .testTag("tx_wallet_dropdown"),
        )
        ExposedDropdownMenu(
          expanded = walletExpanded,
          onDismissRequest = { walletExpanded = false },
        ) {
          wallets.forEach { w ->
            DropdownMenuItem(
              text = { Text("${Formatters.walletTypeLabel(w.type)} ・ ${w.name}") },
              onClick = {
                selectedWalletId = w.id
                walletExpanded = false
              },
            )
          }
        }
      }

      // Category Dropdown
      ExposedDropdownMenuBox(
        expanded = catExpanded,
        onExpandedChange = { catExpanded = !catExpanded },
      ) {
        val cName =
          filteredCategories.firstOrNull { it.id == selectedCategoryId }?.name ?: "選択してください"
        OutlinedTextField(
          value = cName,
          onValueChange = {},
          readOnly = true,
          label = { Text("カテゴリ") },
          trailingIcon = { ExposedDropdownMenuDefaults.TrailingIcon(expanded = catExpanded) },
          modifier =
            Modifier.menuAnchor(MenuAnchorType.PrimaryNotEditable)
              .fillMaxWidth()
              .testTag("tx_category_dropdown"),
        )
        ExposedDropdownMenu(
          expanded = catExpanded,
          onDismissRequest = { catExpanded = false },
        ) {
          filteredCategories.forEach { c ->
            DropdownMenuItem(
              text = { Text(c.name) },
              onClick = {
                selectedCategoryId = c.id
                catExpanded = false
              },
            )
          }
        }
      }

      OutlinedTextField(
        value = description,
        onValueChange = { if (it.length <= 200) description = it },
        label = { Text("内容（任意）") },
        placeholder = { Text("例: スーパーで買い物") },
        singleLine = true,
        modifier = Modifier.fillMaxWidth().testTag("tx_description_input"),
      )

      OutlinedTextField(
        value = notes,
        onValueChange = { if (it.length <= 1000) notes = it },
        label = { Text("詳細メモ（任意）") },
        placeholder = { Text("領収書番号・詳細など") },
        minLines = 2,
        maxLines = 4,
        modifier = Modifier.fillMaxWidth().testTag("tx_notes_input"),
      )

      Spacer(Modifier.height(4.dp))
      Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        OutlinedButton(
          onClick = onDismiss,
          modifier = Modifier.weight(1f),
        ) {
          Text("キャンセル")
        }
        Button(
          onClick = {
            onSave(
              type,
              date,
              amount,
              selectedWalletId,
              selectedCategoryId,
              description.trim(),
              notes.trim(),
            )
          },
          enabled =
            (amount.toLongOrNull() ?: 0L) > 0L &&
              selectedWalletId > 0 &&
              selectedCategoryId > 0 &&
              date.isNotBlank(),
          modifier = Modifier.weight(1f).testTag("tx_save_button"),
        ) {
          Text(if (initial == null) "追加する" else "更新する")
        }
      }
    }
  }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun TransactionDetailSheet(
  item: TransactionItem,
  onEdit: () -> Unit,
  onDelete: () -> Unit,
  onDismiss: () -> Unit,
) {
  val sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true)
  val finColors = LocalFinancialColors.current
  val amountColor = if (item.type == "income") finColors.income else finColors.expense

  ModalBottomSheet(onDismissRequest = onDismiss, sheetState = sheetState) {
    Column(
      modifier =
        Modifier.fillMaxWidth()
          .padding(horizontal = 20.dp)
          .padding(bottom = 24.dp)
          .navigationBarsPadding(),
      verticalArrangement = Arrangement.spacedBy(10.dp),
    ) {
      Text(
        text = "取引詳細",
        style = MaterialTheme.typography.titleLarge,
        fontWeight = FontWeight.Bold,
      )
      HorizontalDivider()
      DetailRow("日付", Formatters.formatDateJp(item.date))
      DetailRow("種別", if (item.type == "income") "収入" else "支出")
      Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
        Text("金額", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        Text(
          text = Formatters.formatSignedMoney(item.amount, item.type),
          style = MaterialTheme.typography.titleMedium.merge(MonoNumberStyle),
          fontWeight = FontWeight.Bold,
          color = amountColor,
        )
      }
      DetailRow("カテゴリ", item.categoryName)
      DetailRow("ウォレット", "${Formatters.walletTypeLabel(item.walletType)} ・ ${item.walletName}")
      item.postWalletBalance?.let { bal ->
        DetailRow("取引後残高", Formatters.formatMoney(bal))
      }
      DetailRow("内容", item.description.ifBlank { "—" })
      if (item.notes.isNotBlank()) {
        DetailRow("メモ", item.notes)
      }
      Spacer(Modifier.height(6.dp))
      Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        OutlinedButton(
          onClick = onDelete,
          modifier = Modifier.weight(1f).testTag("detail_delete_button"),
        ) {
          Text("削除", color = MaterialTheme.colorScheme.error)
        }
        Button(
          onClick = onEdit,
          modifier = Modifier.weight(1f).testTag("detail_edit_button"),
        ) {
          Text("編集")
        }
      }
    }
  }
}

@Composable
private fun DetailRow(label: String, value: String) {
  Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
    Text(
      text = label,
      style = MaterialTheme.typography.bodyMedium,
      color = MaterialTheme.colorScheme.onSurfaceVariant,
    )
    Text(
      text = value,
      style = MaterialTheme.typography.bodyMedium,
      fontWeight = FontWeight.Medium,
    )
  }
}
