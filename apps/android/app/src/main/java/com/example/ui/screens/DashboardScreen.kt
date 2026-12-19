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
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.KeyboardArrowLeft
import androidx.compose.material.icons.automirrored.rounded.KeyboardArrowRight
import androidx.compose.material.icons.rounded.AccountBalance
import androidx.compose.material.icons.rounded.CalendarMonth
import androidx.compose.material.icons.rounded.DateRange
import androidx.compose.material.icons.rounded.DonutLarge
import androidx.compose.material.icons.rounded.ShowChart
import androidx.compose.material.icons.rounded.SwapVert
import androidx.compose.material.icons.rounded.Timeline
import androidx.compose.material.icons.rounded.TrendingDown
import androidx.compose.material.icons.rounded.TrendingUp
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.ElevatedCard
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.SegmentedButton
import androidx.compose.material3.SegmentedButtonDefaults
import androidx.compose.material3.SingleChoiceSegmentedButtonRow
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.example.data.model.DashboardData
import com.example.ui.components.CategoryDonutSection
import com.example.ui.components.CombinedTrendChart
import com.example.ui.theme.ExpenseChartPalette
import com.example.ui.theme.IncomeChartPalette
import com.example.ui.theme.LocalFinancialColors
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.util.Formatters

@Composable
fun DashboardScreen(
  data: DashboardData?,
  currentView: String,
  onChangeView: (String) -> Unit,
  onNavigatePeriod: (year: Int, month: Int) -> Unit,
  modifier: Modifier = Modifier,
) {
  if (data == null) {
    Box(modifier = modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
      Column(
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(8.dp),
      ) {
        Icon(
          Icons.Rounded.ShowChart,
          contentDescription = null,
          modifier = Modifier.size(36.dp),
          tint = MaterialTheme.colorScheme.primary,
        )
        Text(
          text = "ダッシュボードを読み込んでいます…",
          style = MaterialTheme.typography.bodyMedium,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
      }
    }
    return
  }

  val finColors = LocalFinancialColors.current
  val dispAssets = if (data.isCurrentPeriod) data.totalAssets else data.periodEndAssets
  val bal = data.summary.balance

  BoxWithConstraints(modifier = modifier.fillMaxSize()) {
    val isWide = maxWidth >= 680.dp
    val isCompact = maxWidth < 420.dp

    LazyColumn(
      modifier = Modifier.fillMaxSize(),
      contentPadding = PaddingValues(start = 16.dp, end = 16.dp, top = 12.dp, bottom = 92.dp),
      verticalArrangement = Arrangement.spacedBy(14.dp),
      horizontalAlignment = Alignment.CenterHorizontally,
    ) {
      // Period switch + Period Navigator
      item {
        Column(
          modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
          verticalArrangement = Arrangement.spacedBy(10.dp),
        ) {
          Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.SpaceBetween,
            verticalAlignment = Alignment.CenterVertically,
          ) {
            Row(
              verticalAlignment = Alignment.CenterVertically,
              horizontalArrangement = Arrangement.spacedBy(8.dp),
              modifier = Modifier.weight(1f),
            ) {
              Icon(
                Icons.Rounded.CalendarMonth,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.primary,
                modifier = Modifier.size(20.dp),
              )
              Text(
                text = "${data.periodTitle}のサマリー",
                style = MaterialTheme.typography.titleMedium,
                fontWeight = FontWeight.Bold,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
              )
            }
            SingleChoiceSegmentedButtonRow {
              SegmentedButton(
                selected = currentView == "monthly",
                onClick = { onChangeView("monthly") },
                shape = SegmentedButtonDefaults.itemShape(index = 0, count = 2),
                icon = {
                  SegmentedButtonDefaults.Icon(active = currentView == "monthly") {
                    Icon(Icons.Rounded.CalendarMonth, contentDescription = null, modifier = Modifier.size(16.dp))
                  }
                },
                modifier = Modifier.testTag("dash_view_monthly"),
              ) {
                Text("月間")
              }
              SegmentedButton(
                selected = currentView == "yearly",
                onClick = { onChangeView("yearly") },
                shape = SegmentedButtonDefaults.itemShape(index = 1, count = 2),
                icon = {
                  SegmentedButtonDefaults.Icon(active = currentView == "yearly") {
                    Icon(Icons.Rounded.DateRange, contentDescription = null, modifier = Modifier.size(16.dp))
                  }
                },
                modifier = Modifier.testTag("dash_view_yearly"),
              ) {
                Text("年間")
              }
            }
          }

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
                onClick = {
                  if (currentView == "monthly") onNavigatePeriod(data.prev.year, data.prev.month)
                  else onNavigatePeriod(data.year - 1, data.month)
                },
                modifier = Modifier.testTag("dash_prev_period"),
              ) {
                Icon(
                  Icons.AutoMirrored.Rounded.KeyboardArrowLeft,
                  contentDescription = if (currentView == "monthly") "前月" else "前年",
                )
              }
              Text(
                text =
                  if (currentView == "monthly") "${data.year}年 ${data.month}月"
                  else "${data.year}年",
                style = MaterialTheme.typography.titleMedium,
                fontWeight = FontWeight.Bold,
              )
              IconButton(
                onClick = {
                  if (currentView == "monthly") onNavigatePeriod(data.next.year, data.next.month)
                  else onNavigatePeriod(data.year + 1, data.month)
                },
                modifier = Modifier.testTag("dash_next_period"),
              ) {
                Icon(
                  Icons.AutoMirrored.Rounded.KeyboardArrowRight,
                  contentDescription = if (currentView == "monthly") "翌月" else "翌年",
                )
              }
            }
          }
        }
      }

      // Hero Total Assets Card + 3 KPI Metrics
      item {
        Column(
          modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
          verticalArrangement = Arrangement.spacedBy(10.dp),
        ) {
          ElevatedCard(
            colors =
              CardDefaults.elevatedCardColors(
                containerColor = MaterialTheme.colorScheme.primaryContainer
              ),
            shape = RoundedCornerShape(24.dp),
            modifier = Modifier.fillMaxWidth(),
          ) {
            Row(
              modifier = Modifier.fillMaxWidth().padding(horizontal = 20.dp, vertical = 18.dp),
              horizontalArrangement = Arrangement.SpaceBetween,
              verticalAlignment = Alignment.CenterVertically,
            ) {
              Column(verticalArrangement = Arrangement.spacedBy(4.dp), modifier = Modifier.weight(1f)) {
                Row(
                  verticalAlignment = Alignment.CenterVertically,
                  horizontalArrangement = Arrangement.spacedBy(6.dp),
                ) {
                  Icon(
                    Icons.Rounded.AccountBalance,
                    contentDescription = null,
                    tint = MaterialTheme.colorScheme.onPrimaryContainer,
                    modifier = Modifier.size(18.dp),
                  )
                  Text(
                    text =
                      if (data.isCurrentPeriod) "現在の総資産"
                      else if (currentView == "monthly") "月末時点の総資産"
                      else "年末時点の総資産",
                    style = MaterialTheme.typography.labelLarge,
                    color = MaterialTheme.colorScheme.onPrimaryContainer.copy(alpha = 0.85f),
                    fontWeight = FontWeight.Medium,
                  )
                }
                Text(
                  text = Formatters.formatMoney(dispAssets),
                  style = MaterialTheme.typography.headlineMedium.merge(MonoNumberStyle),
                  fontWeight = FontWeight.Bold,
                  color = MaterialTheme.colorScheme.onPrimaryContainer,
                  maxLines = 1,
                  overflow = TextOverflow.Ellipsis,
                )
              }
              Surface(
                color = MaterialTheme.colorScheme.surface.copy(alpha = 0.72f),
                shape = RoundedCornerShape(14.dp),
              ) {
                Column(
                  modifier = Modifier.padding(horizontal = 12.dp, vertical = 8.dp),
                  horizontalAlignment = Alignment.End,
                ) {
                  Text(
                    text = "期間取引数",
                    style = MaterialTheme.typography.labelSmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                  )
                  Text(
                    text = "${data.summary.count} 件",
                    style = MaterialTheme.typography.titleSmall.merge(MonoNumberStyle),
                    fontWeight = FontWeight.Bold,
                    color = MaterialTheme.colorScheme.onSurface,
                  )
                }
              }
            }
          }

          if (isCompact) {
            Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
              Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                KpiMetricCard(
                  label = "収入",
                  value = Formatters.formatMoney(data.summary.income),
                  valueColor = finColors.income,
                  icon = Icons.Rounded.TrendingUp,
                  modifier = Modifier.weight(1f),
                )
                KpiMetricCard(
                  label = "支出",
                  value = Formatters.formatMoney(data.summary.expense),
                  valueColor = finColors.expense,
                  icon = Icons.Rounded.TrendingDown,
                  modifier = Modifier.weight(1f),
                )
              }
              KpiMetricCard(
                label = "期間収支",
                value = (if (bal >= 0) "+" else "") + Formatters.formatMoney(bal),
                valueColor = if (bal >= 0) finColors.income else finColors.expense,
                icon = Icons.Rounded.SwapVert,
                modifier = Modifier.fillMaxWidth(),
              )
            }
          } else {
            Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
              KpiMetricCard(
                label = "収入",
                value = Formatters.formatMoney(data.summary.income),
                valueColor = finColors.income,
                icon = Icons.Rounded.TrendingUp,
                modifier = Modifier.weight(1f),
              )
              KpiMetricCard(
                label = "支出",
                value = Formatters.formatMoney(data.summary.expense),
                valueColor = finColors.expense,
                icon = Icons.Rounded.TrendingDown,
                modifier = Modifier.weight(1f),
              )
              KpiMetricCard(
                label = "期間収支",
                value = (if (bal >= 0) "+" else "") + Formatters.formatMoney(bal),
                valueColor = if (bal >= 0) finColors.income else finColors.expense,
                icon = Icons.Rounded.SwapVert,
                modifier = Modifier.weight(1f),
              )
            }
          }
        }
      }

      // Category Donuts (Expense & Income)
      if (data.expCats.isNotEmpty() || data.incCats.isNotEmpty()) {
        item {
          Column(modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp)) {
            if (isWide) {
              Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                CategoryCard(
                  title = "カテゴリ別支出",
                  icon = Icons.Rounded.DonutLarge,
                  iconTint = finColors.expense,
                  content = {
                    CategoryDonutSection(
                      items = data.expCats,
                      total = data.summary.expense,
                      palette = ExpenseChartPalette,
                      accentColor = finColors.expense,
                      emptyText = "支出データなし",
                    )
                  },
                  modifier = Modifier.weight(1f),
                )
                CategoryCard(
                  title = "カテゴリ別収入",
                  icon = Icons.Rounded.DonutLarge,
                  iconTint = finColors.income,
                  content = {
                    CategoryDonutSection(
                      items = data.incCats,
                      total = data.summary.income,
                      palette = IncomeChartPalette,
                      accentColor = finColors.income,
                      emptyText = "収入データなし",
                    )
                  },
                  modifier = Modifier.weight(1f),
                )
              }
            } else {
              Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
                CategoryCard(
                  title = "カテゴリ別支出",
                  icon = Icons.Rounded.DonutLarge,
                  iconTint = finColors.expense,
                ) {
                  CategoryDonutSection(
                    items = data.expCats,
                    total = data.summary.expense,
                    palette = ExpenseChartPalette,
                    accentColor = finColors.expense,
                    emptyText = "支出データなし",
                  )
                }
                CategoryCard(
                  title = "カテゴリ別収入",
                  icon = Icons.Rounded.DonutLarge,
                  iconTint = finColors.income,
                ) {
                  CategoryDonutSection(
                    items = data.incCats,
                    total = data.summary.income,
                    palette = IncomeChartPalette,
                    accentColor = finColors.income,
                    emptyText = "収入データなし",
                  )
                }
              }
            }
          }
        }
      }

      // Monthly Trend Chart
      item {
        ElevatedCard(
          colors =
            CardDefaults.elevatedCardColors(
              containerColor = MaterialTheme.colorScheme.surfaceContainerLow
            ),
          shape = RoundedCornerShape(24.dp),
          modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
        ) {
          Column(modifier = Modifier.padding(16.dp)) {
            Row(
              verticalAlignment = Alignment.CenterVertically,
              horizontalArrangement = Arrangement.spacedBy(8.dp),
            ) {
              Icon(
                Icons.Rounded.Timeline,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.primary,
                modifier = Modifier.size(20.dp),
              )
              Text(
                text = "${data.year}年 月間推移（収入・支出・総資産）",
                style = MaterialTheme.typography.titleSmall,
                fontWeight = FontWeight.Bold,
              )
            }
            Spacer(Modifier.height(10.dp))
            CombinedTrendChart(
              labels = (1..12).map { "${it}月" },
              incomes = data.monthly.map { it.income },
              expenses = data.monthly.map { it.expense },
              assets = data.yearlyAssets,
              assetSeriesLabel = "総資産",
            )
          }
        }
      }

      // Daily Trend Chart (monthly view only)
      if (currentView == "monthly") {
        item {
          ElevatedCard(
            colors =
              CardDefaults.elevatedCardColors(
                containerColor = MaterialTheme.colorScheme.surfaceContainerLow
              ),
            shape = RoundedCornerShape(24.dp),
            modifier = Modifier.fillMaxWidth().widthIn(max = 1120.dp),
          ) {
            Column(modifier = Modifier.padding(16.dp)) {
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
                  text = "${data.year}年${data.month}月 日別推移（支出・収入・資産残高）",
                  style = MaterialTheme.typography.titleSmall,
                  fontWeight = FontWeight.Bold,
                )
              }
              Spacer(Modifier.height(10.dp))
              CombinedTrendChart(
                labels = data.dailyLabels,
                incomes = data.dailyIncome,
                expenses = data.dailyExpense,
                assets = data.dailyAssets,
                assetSeriesLabel = "資産残高",
              )
            }
          }
        }
      }
    }
  }
}

@Composable
private fun KpiMetricCard(
  label: String,
  value: String,
  valueColor: Color,
  icon: ImageVector,
  modifier: Modifier = Modifier,
) {
  ElevatedCard(
    colors =
      CardDefaults.elevatedCardColors(containerColor = MaterialTheme.colorScheme.surfaceContainerLow),
    shape = RoundedCornerShape(20.dp),
    modifier = modifier,
  ) {
    Row(
      modifier = Modifier.padding(14.dp),
      verticalAlignment = Alignment.CenterVertically,
      horizontalArrangement = Arrangement.spacedBy(10.dp),
    ) {
      Surface(
        color = valueColor.copy(alpha = 0.14f),
        shape = CircleShape,
        modifier = Modifier.size(36.dp),
      ) {
        Box(contentAlignment = Alignment.Center) {
          Icon(icon, contentDescription = null, tint = valueColor, modifier = Modifier.size(20.dp))
        }
      }
      Column(modifier = Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(2.dp)) {
        Text(
          text = label,
          style = MaterialTheme.typography.labelMedium,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
          maxLines = 1,
          overflow = TextOverflow.Ellipsis,
        )
        Text(
          text = value,
          style = MaterialTheme.typography.titleMedium.merge(MonoNumberStyle),
          fontWeight = FontWeight.Bold,
          color = valueColor,
          maxLines = 1,
          overflow = TextOverflow.Ellipsis,
        )
      }
    }
  }
}

@Composable
private fun CategoryCard(
  title: String,
  icon: ImageVector,
  iconTint: Color,
  modifier: Modifier = Modifier,
  content: @Composable () -> Unit,
) {
  ElevatedCard(
    colors =
      CardDefaults.elevatedCardColors(containerColor = MaterialTheme.colorScheme.surfaceContainerLow),
    shape = RoundedCornerShape(24.dp),
    modifier = modifier.fillMaxWidth(),
  ) {
    Column(modifier = Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
      Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(8.dp),
      ) {
        Icon(icon, contentDescription = null, tint = iconTint, modifier = Modifier.size(20.dp))
        Text(text = title, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold)
      }
      content()
    }
  }
}
