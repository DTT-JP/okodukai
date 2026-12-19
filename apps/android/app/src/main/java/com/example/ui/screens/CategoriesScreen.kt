package com.example.ui.screens

import androidx.compose.foundation.layout.Arrangement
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
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Add
import androidx.compose.material.icons.rounded.Category
import androidx.compose.material.icons.rounded.DeleteOutline
import androidx.compose.material.icons.rounded.Edit
import androidx.compose.material.icons.rounded.Label
import androidx.compose.material.icons.rounded.TrendingDown
import androidx.compose.material.icons.rounded.TrendingUp
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.ElevatedCard
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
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
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.example.data.model.CategoryItem
import com.example.ui.theme.LocalFinancialColors

@Composable
fun CategoriesScreen(
  categories: List<CategoryItem>,
  onAddCategory: (type: String, name: String) -> Unit,
  onEditCategory: (id: Int, type: String, name: String) -> Unit,
  onDeleteCategory: (id: Int) -> Unit,
  modifier: Modifier = Modifier,
) {
  val finColors = LocalFinancialColors.current
  var showAddSheet by remember { mutableStateOf(false) }
  var editingCategory by remember { mutableStateOf<CategoryItem?>(null) }
  var deleteTarget by remember { mutableStateOf<CategoryItem?>(null) }

  val incomes = remember(categories) { categories.filter { it.type == "income" } }
  val expenses = remember(categories) { categories.filter { it.type == "expense" } }

  BoxWithConstraints(modifier = modifier.fillMaxSize()) {
    val isWide = maxWidth >= 680.dp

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
            Icon(Icons.Rounded.Category, contentDescription = null, tint = MaterialTheme.colorScheme.primary)
            Column {
              Text(
                text = "収入・支出カテゴリ",
                style = MaterialTheme.typography.titleMedium,
                fontWeight = FontWeight.Bold,
              )
              Text(
                text = "${categories.size}件のカテゴリ",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
              )
            }
          }
          Button(
            onClick = { showAddSheet = true },
            modifier = Modifier.testTag("add_category_button"),
          ) {
            Icon(Icons.Rounded.Add, contentDescription = null, modifier = Modifier.size(18.dp))
            Spacer(Modifier.width(4.dp))
            Text("追加")
          }
        }
      }

      item {
        Column(modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp)) {
          if (isWide) {
            Row(
              horizontalArrangement = Arrangement.spacedBy(12.dp),
              verticalAlignment = Alignment.Top,
            ) {
              CategoryGroupCard(
                title = "収入カテゴリ",
                icon = Icons.Rounded.TrendingUp,
                tint = finColors.income,
                items = incomes,
                onEdit = { editingCategory = it },
                onDelete = { deleteTarget = it },
                modifier = Modifier.weight(1f),
              )
              CategoryGroupCard(
                title = "支出カテゴリ",
                icon = Icons.Rounded.TrendingDown,
                tint = finColors.expense,
                items = expenses,
                onEdit = { editingCategory = it },
                onDelete = { deleteTarget = it },
                modifier = Modifier.weight(1f),
              )
            }
          } else {
            Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
              CategoryGroupCard(
                title = "収入カテゴリ",
                icon = Icons.Rounded.TrendingUp,
                tint = finColors.income,
                items = incomes,
                onEdit = { editingCategory = it },
                onDelete = { deleteTarget = it },
              )
              CategoryGroupCard(
                title = "支出カテゴリ",
                icon = Icons.Rounded.TrendingDown,
                tint = finColors.expense,
                items = expenses,
                onEdit = { editingCategory = it },
                onDelete = { deleteTarget = it },
              )
            }
          }
        }
      }
    }
  }

  if (showAddSheet) {
    CategoryEditorSheet(
      initial = null,
      onSave = { type, name ->
        showAddSheet = false
        onAddCategory(type, name)
      },
      onDismiss = { showAddSheet = false },
    )
  }

  editingCategory?.let { cat ->
    CategoryEditorSheet(
      initial = cat,
      onSave = { type, name ->
        editingCategory = null
        onEditCategory(cat.id, type, name)
      },
      onDismiss = { editingCategory = null },
    )
  }

  deleteTarget?.let { cat ->
    AlertDialog(
      onDismissRequest = { deleteTarget = null },
      icon = {
        Icon(Icons.Rounded.DeleteOutline, contentDescription = null, tint = MaterialTheme.colorScheme.error)
      },
      title = { Text("カテゴリを削除") },
      text = { Text("「${cat.name}」を削除しますか？（使用中のカテゴリは削除できません）") },
      confirmButton = {
        TextButton(
          onClick = {
            deleteTarget = null
            onDeleteCategory(cat.id)
          },
          modifier = Modifier.testTag("confirm_delete_category_btn"),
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
private fun CategoryGroupCard(
  title: String,
  icon: ImageVector,
  tint: Color,
  items: List<CategoryItem>,
  onEdit: (CategoryItem) -> Unit,
  onDelete: (CategoryItem) -> Unit,
  modifier: Modifier = Modifier,
) {
  ElevatedCard(
    colors =
      CardDefaults.elevatedCardColors(containerColor = MaterialTheme.colorScheme.surfaceContainerLow),
    shape = RoundedCornerShape(24.dp),
    modifier = modifier.fillMaxWidth(),
  ) {
    Column(modifier = Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
      Row(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.SpaceBetween,
        verticalAlignment = Alignment.CenterVertically,
      ) {
        Row(
          verticalAlignment = Alignment.CenterVertically,
          horizontalArrangement = Arrangement.spacedBy(8.dp),
        ) {
          Icon(icon, contentDescription = null, tint = tint, modifier = Modifier.size(20.dp))
          Text(text = title, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold)
        }
        Surface(
          color = tint.copy(alpha = 0.14f),
          shape = RoundedCornerShape(8.dp),
        ) {
          Text(
            text = "${items.size}件",
            style = MaterialTheme.typography.labelSmall,
            color = tint,
            fontWeight = FontWeight.Bold,
            modifier = Modifier.padding(horizontal = 8.dp, vertical = 2.dp),
          )
        }
      }
      if (items.isEmpty()) {
        Text(
          text = "カテゴリがありません",
          style = MaterialTheme.typography.bodySmall,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
          modifier = Modifier.padding(vertical = 8.dp),
        )
      } else {
        items.forEachIndexed { idx, cat ->
          Row(
            modifier = Modifier.fillMaxWidth().padding(vertical = 2.dp),
            verticalAlignment = Alignment.CenterVertically,
          ) {
            Icon(
              Icons.Rounded.Label,
              contentDescription = null,
              modifier = Modifier.size(16.dp),
              tint = tint,
            )
            Spacer(Modifier.width(8.dp))
            Text(
              text = cat.name,
              style = MaterialTheme.typography.bodyMedium,
              fontWeight = FontWeight.Medium,
              maxLines = 1,
              overflow = TextOverflow.Ellipsis,
              modifier = Modifier.weight(1f),
            )
            IconButton(
              onClick = { onEdit(cat) },
              modifier = Modifier.testTag("cat_edit_btn_${cat.id}"),
            ) {
              Icon(Icons.Rounded.Edit, contentDescription = "編集", modifier = Modifier.size(18.dp))
            }
            IconButton(
              onClick = { onDelete(cat) },
              modifier = Modifier.testTag("cat_delete_btn_${cat.id}"),
            ) {
              Icon(
                Icons.Rounded.DeleteOutline,
                contentDescription = "削除",
                modifier = Modifier.size(18.dp),
                tint = MaterialTheme.colorScheme.error,
              )
            }
          }
          if (idx < items.lastIndex) {
            HorizontalDivider(color = MaterialTheme.colorScheme.outlineVariant.copy(alpha = 0.4f))
          }
        }
      }
    }
  }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun CategoryEditorSheet(
  initial: CategoryItem?,
  onSave: (type: String, name: String) -> Unit,
  onDismiss: () -> Unit,
) {
  val sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true)
  var type by remember(initial) { mutableStateOf(initial?.type ?: "expense") }
  var name by remember(initial) { mutableStateOf(initial?.name ?: "") }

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
        Icon(Icons.Rounded.Category, contentDescription = null, tint = MaterialTheme.colorScheme.primary)
        Text(
          text = if (initial == null) "カテゴリ追加" else "カテゴリ編集",
          style = MaterialTheme.typography.titleLarge,
          fontWeight = FontWeight.Bold,
        )
      }
      Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        FilterChip(
          selected = type == "expense",
          onClick = { type = "expense" },
          leadingIcon = { Icon(Icons.Rounded.TrendingDown, contentDescription = null, modifier = Modifier.size(16.dp)) },
          label = { Text("支出用") },
          modifier = Modifier.weight(1f),
        )
        FilterChip(
          selected = type == "income",
          onClick = { type = "income" },
          leadingIcon = { Icon(Icons.Rounded.TrendingUp, contentDescription = null, modifier = Modifier.size(16.dp)) },
          label = { Text("収入用") },
          modifier = Modifier.weight(1f),
        )
      }
      OutlinedTextField(
        value = name,
        onValueChange = { if (it.length <= 50) name = it },
        label = { Text("カテゴリ名") },
        placeholder = { Text("例: 食費、給与") },
        singleLine = true,
        modifier = Modifier.fillMaxWidth().testTag("category_name_input"),
      )
      Spacer(Modifier.height(4.dp))
      Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        OutlinedButton(onClick = onDismiss, modifier = Modifier.weight(1f)) { Text("キャンセル") }
        Button(
          onClick = { onSave(type, name.trim()) },
          enabled = name.isNotBlank(),
          modifier = Modifier.weight(1f).testTag("category_save_button"),
        ) {
          Text(if (initial == null) "追加する" else "更新する")
        }
      }
    }
  }
}
