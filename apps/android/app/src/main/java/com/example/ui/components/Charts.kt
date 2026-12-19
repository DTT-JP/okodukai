package com.example.ui.components

import androidx.compose.animation.core.FastOutSlowInEasing
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectHorizontalDragGestures
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.TouchApp
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.PathEffect
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.example.data.model.CategoryBreakdown
import com.example.ui.theme.LocalFinancialColors
import com.example.ui.theme.MonoNumberStyle
import com.example.ui.util.Formatters
import java.util.Locale
import kotlin.math.atan2
import kotlin.math.hypot
import kotlin.math.max
import kotlin.math.min

@Composable
fun CategoryDonutSection(
  items: List<CategoryBreakdown>,
  total: Long,
  palette: List<Color>,
  accentColor: Color,
  emptyText: String,
  modifier: Modifier = Modifier,
) {
  if (items.isEmpty()) {
    Box(
      modifier = modifier.fillMaxWidth().padding(vertical = 24.dp),
      contentAlignment = Alignment.Center,
    ) {
      Text(
        text = emptyText,
        style = MaterialTheme.typography.bodyMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
      )
    }
    return
  }

  val safeTotal = max(1L, total)
  val chartSum = max(1L, items.sumOf { it.amount })
  var selectedSlice by remember(items) { mutableIntStateOf(-1) }

  var playAnim by remember(items) { mutableStateOf(false) }
  LaunchedEffect(items) { playAnim = true }
  val sweepProgress by
    animateFloatAsState(
      targetValue = if (playAnim) 1f else 0f,
      animationSpec = tween(durationMillis = 650, easing = FastOutSlowInEasing),
      label = "donut_sweep",
    )

  BoxWithConstraints(modifier = modifier.fillMaxWidth()) {
    val isNarrow = maxWidth < 340.dp
    if (isNarrow) {
      Column(
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(14.dp),
      ) {
        InteractiveDonutRing(
          items = items,
          chartSum = chartSum,
          palette = palette,
          total = total,
          sweepProgress = sweepProgress,
          selectedSlice = selectedSlice,
          onSelectSlice = { idx -> selectedSlice = if (selectedSlice == idx) -1 else idx },
        )
        CategoryBreakdownBars(
          items = items,
          safeTotal = safeTotal,
          palette = palette,
          accentColor = accentColor,
          selectedSlice = selectedSlice,
          onSelectSlice = { idx -> selectedSlice = if (selectedSlice == idx) -1 else idx },
        )
      }
    } else {
      Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(18.dp),
      ) {
        InteractiveDonutRing(
          items = items,
          chartSum = chartSum,
          palette = palette,
          total = total,
          sweepProgress = sweepProgress,
          selectedSlice = selectedSlice,
          onSelectSlice = { idx -> selectedSlice = if (selectedSlice == idx) -1 else idx },
        )
        CategoryBreakdownBars(
          items = items,
          safeTotal = safeTotal,
          palette = palette,
          accentColor = accentColor,
          selectedSlice = selectedSlice,
          onSelectSlice = { idx -> selectedSlice = if (selectedSlice == idx) -1 else idx },
          modifier = Modifier.weight(1f),
        )
      }
    }
  }
}

@Composable
private fun InteractiveDonutRing(
  items: List<CategoryBreakdown>,
  chartSum: Long,
  palette: List<Color>,
  total: Long,
  sweepProgress: Float,
  selectedSlice: Int,
  onSelectSlice: (Int) -> Unit,
) {
  val trackColor = MaterialTheme.colorScheme.surfaceContainerHighest
  val selectedItem = items.getOrNull(selectedSlice)
  val selectedPct =
    if (selectedItem != null) (selectedItem.amount.toDouble() / max(1L, total).toDouble()) * 100.0
    else 0.0

  Box(modifier = Modifier.size(144.dp), contentAlignment = Alignment.Center) {
    Canvas(
      modifier =
        Modifier.fillMaxSize().pointerInput(items) {
          detectTapGestures { pos ->
            val cx = size.width / 2f
            val cy = size.height / 2f
            val dx = pos.x - cx
            val dy = pos.y - cy
            val dist = hypot(dx, dy)
            val minR = size.width * 0.22f
            if (dist < minR) {
              onSelectSlice(-1)
              return@detectTapGestures
            }
            var deg = Math.toDegrees(atan2(dy.toDouble(), dx.toDouble())).toFloat() + 90f
            if (deg < 0f) deg += 360f
            var acc = 0f
            items.forEachIndexed { idx, item ->
              val sw = (item.amount.toFloat() / chartSum.toFloat()) * 360f
              if (deg in acc..(acc + sw)) {
                onSelectSlice(idx)
                return@detectTapGestures
              }
              acc += sw
            }
          }
        }
    ) {
      val baseStroke = size.minDimension * 0.16f
      val selectedStroke = size.minDimension * 0.21f
      val diameter = size.minDimension - selectedStroke - 4.dp.toPx()
      val topLeft = Offset((size.width - diameter) / 2f, (size.height - diameter) / 2f)
      val arcSize = Size(diameter, diameter)

      drawArc(
        color = trackColor,
        startAngle = 0f,
        sweepAngle = 360f,
        useCenter = false,
        topLeft = topLeft,
        size = arcSize,
        style = Stroke(width = baseStroke),
      )

      var startAngle = -90f
      val gapDeg = if (items.size > 1) 3.5f else 0f
      items.forEachIndexed { idx, item ->
        val rawSweep = (item.amount.toFloat() / chartSum.toFloat()) * 360f
        val animatedSweep = (rawSweep - gapDeg).coerceAtLeast(0.5f) * sweepProgress
        val isSel = selectedSlice == idx
        val alpha = if (selectedSlice >= 0 && !isSel) 0.35f else 1f
        val color = palette[idx % palette.size].copy(alpha = alpha)

        if (rawSweep > 0.5f) {
          drawArc(
            color = color,
            startAngle = startAngle + gapDeg / 2f,
            sweepAngle = animatedSweep,
            useCenter = false,
            topLeft = topLeft,
            size = arcSize,
            style =
              Stroke(
                width = if (isSel) selectedStroke else baseStroke,
                cap = if (items.size > 1) StrokeCap.Round else StrokeCap.Butt,
              ),
          )
        }
        startAngle += rawSweep
      }
    }

    Column(
      horizontalAlignment = Alignment.CenterHorizontally,
      modifier = Modifier.padding(horizontal = 18.dp),
    ) {
      if (selectedItem != null) {
        Text(
          text = selectedItem.name,
          style = MaterialTheme.typography.labelSmall,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
          maxLines = 1,
          overflow = TextOverflow.Ellipsis,
        )
        Text(
          text = Formatters.formatAxisYen(selectedItem.amount),
          style = MaterialTheme.typography.titleSmall.merge(MonoNumberStyle),
          fontWeight = FontWeight.Bold,
        )
        Text(
          text = "${String.format(Locale.US, "%.1f", selectedPct)}%",
          style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
          color = MaterialTheme.colorScheme.primary,
          fontWeight = FontWeight.SemiBold,
        )
      } else {
        Text(
          text = "合計",
          style = MaterialTheme.typography.labelSmall,
          color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        Text(
          text = Formatters.formatAxisYen(total),
          style = MaterialTheme.typography.titleSmall.merge(MonoNumberStyle),
          fontWeight = FontWeight.Bold,
        )
      }
    }
  }
}

@Composable
private fun CategoryBreakdownBars(
  items: List<CategoryBreakdown>,
  safeTotal: Long,
  palette: List<Color>,
  accentColor: Color,
  selectedSlice: Int,
  onSelectSlice: (Int) -> Unit,
  modifier: Modifier = Modifier,
) {
  Column(modifier = modifier, verticalArrangement = Arrangement.spacedBy(6.dp)) {
    items.forEachIndexed { idx, item ->
      val color = palette[idx % palette.size]
      val pct = (item.amount.toDouble() / safeTotal.toDouble()) * 100.0
      val isSelected = selectedSlice == idx
      val dimAlpha = if (selectedSlice >= 0 && !isSelected) 0.48f else 1f
      val trackBg = MaterialTheme.colorScheme.surfaceContainerHighest

      Surface(
        color =
          if (isSelected) color.copy(alpha = 0.14f)
          else MaterialTheme.colorScheme.surfaceContainerHigh.copy(alpha = 0.5f),
        shape = RoundedCornerShape(12.dp),
        modifier =
          Modifier.fillMaxWidth()
            .clip(RoundedCornerShape(12.dp))
            .clickable { onSelectSlice(idx) },
      ) {
        Column(
          modifier = Modifier.padding(horizontal = 10.dp, vertical = 7.dp),
          verticalArrangement = Arrangement.spacedBy(4.dp),
        ) {
          Row(
            modifier = Modifier.fillMaxWidth(),
            verticalAlignment = Alignment.CenterVertically,
          ) {
            Box(modifier = Modifier.size(9.dp).clip(CircleShape).background(color.copy(alpha = dimAlpha)))
            Spacer(Modifier.width(7.dp))
            Text(
              text = item.name,
              style = MaterialTheme.typography.bodySmall,
              fontWeight = if (isSelected) FontWeight.Bold else FontWeight.Medium,
              maxLines = 1,
              overflow = TextOverflow.Ellipsis,
              modifier = Modifier.weight(1f),
            )
            Spacer(Modifier.width(6.dp))
            Text(
              text = Formatters.formatMoney(item.amount),
              style = MaterialTheme.typography.labelMedium.merge(MonoNumberStyle),
              fontWeight = FontWeight.SemiBold,
              color = accentColor.copy(alpha = dimAlpha),
            )
            Spacer(Modifier.width(5.dp))
            Surface(
              color = color.copy(alpha = 0.16f),
              shape = RoundedCornerShape(6.dp),
            ) {
              Text(
                text = "${String.format(Locale.US, "%.0f", pct)}%",
                style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
                color = MaterialTheme.colorScheme.onSurface,
                modifier = Modifier.padding(horizontal = 5.dp, vertical = 1.dp),
              )
            }
          }
          Canvas(modifier = Modifier.fillMaxWidth().height(5.dp)) {
            drawRoundRect(
              color = trackBg,
              cornerRadius = CornerRadius(4.dp.toPx(), 4.dp.toPx()),
              size = size,
            )
            val fillW = size.width * (pct / 100.0).toFloat().coerceIn(0f, 1f)
            if (fillW > 0f) {
              drawRoundRect(
                color = color.copy(alpha = dimAlpha),
                cornerRadius = CornerRadius(4.dp.toPx(), 4.dp.toPx()),
                size = Size(fillW, size.height),
              )
            }
          }
        }
      }
    }
  }
}

@Composable
fun CombinedTrendChart(
  labels: List<String>,
  incomes: List<Long>,
  expenses: List<Long>,
  assets: List<Long?>,
  assetSeriesLabel: String,
  modifier: Modifier = Modifier,
) {
  val finColors = LocalFinancialColors.current
  val gridColor = MaterialTheme.colorScheme.outlineVariant.copy(alpha = 0.45f)
  val guideColor = MaterialTheme.colorScheme.primary.copy(alpha = 0.45f)
  val labelColor = MaterialTheme.colorScheme.onSurfaceVariant
  val surfaceColor = MaterialTheme.colorScheme.surfaceContainerLow

  val count = labels.size
  if (count == 0) {
    Box(
      modifier = modifier.fillMaxWidth().height(160.dp),
      contentAlignment = Alignment.Center,
    ) {
      Text("データがありません", style = MaterialTheme.typography.bodyMedium, color = labelColor)
    }
    return
  }

  var selectedIdx by remember(labels) { mutableIntStateOf(-1) }
  var animReady by remember(labels) { mutableStateOf(false) }
  LaunchedEffect(labels) { animReady = true }
  val progress by
    animateFloatAsState(
      targetValue = if (animReady) 1f else 0f,
      animationSpec = tween(durationMillis = 600, easing = FastOutSlowInEasing),
      label = "trend_anim",
    )

  val maxBar = max(1L, max(incomes.maxOrNull() ?: 0L, expenses.maxOrNull() ?: 0L))
  val nonNullAssets = assets.filterNotNull()
  val minAsset = min(0L, nonNullAssets.minOrNull() ?: 0L)
  val maxAsset = max(1L, nonNullAssets.maxOrNull() ?: 1L)
  val assetSpan = max(1L, maxAsset - minAsset)

  Column(modifier = modifier.fillMaxWidth(), verticalArrangement = Arrangement.spacedBy(8.dp)) {
    Row(
      modifier = Modifier.fillMaxWidth(),
      horizontalArrangement = Arrangement.SpaceBetween,
      verticalAlignment = Alignment.CenterVertically,
    ) {
      Row(horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
        ChartLegendItem("収入", finColors.income)
        ChartLegendItem("支出", finColors.expense)
        ChartLegendItem(assetSeriesLabel, finColors.asset)
      }
      Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(3.dp)) {
        Icon(
          Icons.Rounded.TouchApp,
          contentDescription = null,
          modifier = Modifier.size(14.dp),
          tint = labelColor,
        )
        Text("タップ/ドラッグで詳細", style = MaterialTheme.typography.labelSmall, color = labelColor)
      }
    }

    if (selectedIdx in 0 until count) {
      val inc = incomes.getOrElse(selectedIdx) { 0L }
      val exp = expenses.getOrElse(selectedIdx) { 0L }
      val ast = assets.getOrNull(selectedIdx)
      Surface(
        color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.72f),
        shape = RoundedCornerShape(14.dp),
        tonalElevation = 2.dp,
        modifier = Modifier.fillMaxWidth(),
      ) {
        Row(
          modifier = Modifier.padding(horizontal = 12.dp, vertical = 8.dp),
          horizontalArrangement = Arrangement.SpaceBetween,
          verticalAlignment = Alignment.CenterVertically,
        ) {
          Text(
            text = labels[selectedIdx],
            style = MaterialTheme.typography.labelLarge,
            fontWeight = FontWeight.Bold,
            color = MaterialTheme.colorScheme.onSecondaryContainer,
          )
          Row(horizontalArrangement = Arrangement.spacedBy(10.dp), verticalAlignment = Alignment.CenterVertically) {
            Text(
              text = "収 ${Formatters.formatAxisYen(inc)}",
              style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
              color = finColors.income,
              fontWeight = FontWeight.SemiBold,
            )
            Text(
              text = "支 ${Formatters.formatAxisYen(exp)}",
              style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
              color = finColors.expense,
              fontWeight = FontWeight.SemiBold,
            )
            if (ast != null) {
              Text(
                text = "資 ${Formatters.formatAxisYen(ast)}",
                style = MaterialTheme.typography.labelSmall.merge(MonoNumberStyle),
                color = finColors.asset,
                fontWeight = FontWeight.Bold,
              )
            }
          }
        }
      }
    }

    Box(modifier = Modifier.fillMaxWidth().height(198.dp)) {
      Canvas(
        modifier =
          Modifier.fillMaxSize()
            .pointerInput(labels) {
              detectTapGestures { offset ->
                val slotW = size.width.toFloat() / count.toFloat()
                val tapped = (offset.x / slotW).toInt().coerceIn(0, count - 1)
                selectedIdx = if (selectedIdx == tapped) -1 else tapped
              }
            }
            .pointerInput(labels) {
              detectHorizontalDragGestures { change, _ ->
                change.consume()
                val slotW = size.width.toFloat() / count.toFloat()
                selectedIdx = (change.position.x / slotW).toInt().coerceIn(0, count - 1)
              }
            }
      ) {
        val topPad = 14.dp.toPx()
        val bottomPad = 10.dp.toPx()
        val chartH = (size.height - topPad - bottomPad).coerceAtLeast(10f)
        val slotW = size.width / count.toFloat()

        // Dashed horizontal grid lines
        val dashEffect = PathEffect.dashPathEffect(floatArrayOf(8f, 8f), 0f)
        for (i in 0..3) {
          val y = topPad + (chartH / 3f) * i
          drawLine(
            color = gridColor,
            start = Offset(0f, y),
            end = Offset(size.width, y),
            strokeWidth = 1.dp.toPx(),
            pathEffect = if (i < 3) dashEffect else null,
          )
        }

        // Active scrub band & hairline
        if (selectedIdx in 0 until count) {
          val cx = selectedIdx * slotW + slotW / 2f
          drawRoundRect(
            color = finColors.asset.copy(alpha = 0.09f),
            topLeft = Offset(selectedIdx * slotW, topPad),
            size = Size(slotW, chartH),
            cornerRadius = CornerRadius(6.dp.toPx(), 6.dp.toPx()),
          )
          drawLine(
            color = guideColor,
            start = Offset(cx, topPad),
            end = Offset(cx, topPad + chartH),
            strokeWidth = 1.2.dp.toPx(),
          )
        }

        // M3 pill-top grouped bars
        val barGroupW = (slotW * 0.72f).coerceAtMost(30.dp.toPx())
        val singleBarW = (barGroupW * 0.43f).coerceAtLeast(2.5.dp.toPx())
        val gap = (barGroupW * 0.14f).coerceAtLeast(1.5.dp.toPx())
        val corner = CornerRadius(singleBarW / 2f, singleBarW / 2f)

        for (i in 0 until count) {
          val centerX = i * slotW + slotW / 2f
          val incVal = incomes.getOrElse(i) { 0L }.coerceAtLeast(0L)
          val expVal = expenses.getOrElse(i) { 0L }.coerceAtLeast(0L)

          val incH = (incVal.toFloat() / maxBar.toFloat()) * chartH * progress
          val expH = (expVal.toFloat() / maxBar.toFloat()) * chartH * progress
          val barAlpha = if (selectedIdx >= 0 && selectedIdx != i) 0.45f else 0.84f

          if (incH > 0f) {
            drawRoundRect(
              color = finColors.income.copy(alpha = barAlpha),
              topLeft = Offset(centerX - gap / 2f - singleBarW, topPad + chartH - incH),
              size = Size(singleBarW, incH),
              cornerRadius = corner,
            )
          }
          if (expH > 0f) {
            drawRoundRect(
              color = finColors.expense.copy(alpha = barAlpha),
              topLeft = Offset(centerX + gap / 2f, topPad + chartH - expH),
              size = Size(singleBarW, expH),
              cornerRadius = corner,
            )
          }
        }

        // Smooth cubic Bezier spline for Assets
        val linePoints = mutableListOf<Pair<Int, Offset>>()
        for (i in 0 until count) {
          val v = assets.getOrNull(i) ?: continue
          val norm = ((v - minAsset).toFloat() / assetSpan.toFloat()).coerceIn(0f, 1f)
          val x = i * slotW + slotW / 2f
          val y = topPad + chartH - norm * chartH * progress
          linePoints.add(i to Offset(x, y))
        }

        if (linePoints.size >= 2) {
          val splinePath = Path().apply {
            moveTo(linePoints.first().second.x, linePoints.first().second.y)
            for (i in 1 until linePoints.size) {
              val prev = linePoints[i - 1].second
              val curr = linePoints[i].second
              val midX = (prev.x + curr.x) / 2f
              cubicTo(midX, prev.y, midX, curr.y, curr.x, curr.y)
            }
          }
          val fillPath = Path().apply {
            addPath(splinePath)
            lineTo(linePoints.last().second.x, topPad + chartH)
            lineTo(linePoints.first().second.x, topPad + chartH)
            close()
          }
          drawPath(
            path = fillPath,
            brush =
              Brush.verticalGradient(
                colors = listOf(finColors.asset.copy(alpha = 0.24f), Color.Transparent),
                startY = topPad,
                endY = topPad + chartH,
              ),
          )
          drawPath(
            path = splinePath,
            color = finColors.asset,
            style =
              Stroke(
                width = 2.6.dp.toPx(),
                cap = StrokeCap.Round,
                join = StrokeJoin.Round,
              ),
          )
        }
        linePoints.forEach { (idx, pt) ->
          val isSel = idx == selectedIdx
          drawCircle(
            color = surfaceColor,
            radius = if (isSel) 5.5.dp.toPx() else 3.8.dp.toPx(),
            center = pt,
          )
          drawCircle(
            color = finColors.asset,
            radius = if (isSel) 4.dp.toPx() else 2.6.dp.toPx(),
            center = pt,
          )
        }
      }
    }

    Row(
      modifier = Modifier.fillMaxWidth(),
      horizontalArrangement = Arrangement.SpaceBetween,
    ) {
      val step = if (count > 15) 5 else if (count > 8) 2 else 1
      labels.forEachIndexed { idx, lbl ->
        val show = idx == 0 || idx == count - 1 || idx % step == 0
        Text(
          text = if (show) lbl else "",
          style = MaterialTheme.typography.labelSmall,
          color = if (idx == selectedIdx) MaterialTheme.colorScheme.primary else labelColor,
          fontWeight = if (idx == selectedIdx) FontWeight.Bold else FontWeight.Normal,
          maxLines = 1,
        )
      }
    }
    Text(
      text = "棒ピーク: ${Formatters.formatAxisYen(maxBar)}  ・  資産最大: ${Formatters.formatAxisYen(maxAsset)}",
      style = MaterialTheme.typography.labelSmall,
      color = labelColor,
    )
  }
}

@Composable
fun WalletBalanceHistoryChart(
  points: List<Pair<String, Long>>, // (dateIso, postWalletBalance) oldest -> newest
  modifier: Modifier = Modifier,
) {
  val finColors = LocalFinancialColors.current
  val gridColor = MaterialTheme.colorScheme.outlineVariant.copy(alpha = 0.45f)
  val surfaceColor = MaterialTheme.colorScheme.surfaceContainerLow

  if (points.size < 2) return

  val minV = min(0L, points.minOf { it.second })
  val maxV = max(1L, points.maxOf { it.second })
  val span = max(1L, maxV - minV)

  var selectedIdx by remember(points) { mutableIntStateOf(-1) }

  Column(modifier = modifier.fillMaxWidth(), verticalArrangement = Arrangement.spacedBy(6.dp)) {
    if (selectedIdx in points.indices) {
      val (dt, bal) = points[selectedIdx]
      Surface(
        color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.7f),
        shape = RoundedCornerShape(10.dp),
        modifier = Modifier.fillMaxWidth(),
      ) {
        Row(
          modifier = Modifier.padding(horizontal = 10.dp, vertical = 6.dp),
          horizontalArrangement = Arrangement.SpaceBetween,
        ) {
          Text(Formatters.formatSlashDate(dt), style = MaterialTheme.typography.labelMedium)
          Text(
            Formatters.formatMoney(bal),
            style = MaterialTheme.typography.labelMedium.merge(MonoNumberStyle),
            fontWeight = FontWeight.Bold,
            color = if (bal >= 0) finColors.income else finColors.expense,
          )
        }
      }
    }

    Canvas(
      modifier =
        Modifier.fillMaxWidth()
          .height(130.dp)
          .pointerInput(points) {
            detectTapGestures { offset ->
              val stepX = size.width / max(1, points.size - 1).toFloat()
              val idx = ((offset.x / stepX) + 0.5f).toInt().coerceIn(0, points.lastIndex)
              selectedIdx = if (selectedIdx == idx) -1 else idx
            }
          }
    ) {
      val pad = 10.dp.toPx()
      val h = (size.height - pad * 2f).coerceAtLeast(10f)
      val w = (size.width - pad * 2f).coerceAtLeast(10f)

      for (i in 0..2) {
        val y = pad + (h / 2f) * i
        drawLine(
          color = gridColor,
          start = Offset(0f, y),
          end = Offset(size.width, y),
          strokeWidth = 1.dp.toPx(),
          pathEffect = PathEffect.dashPathEffect(floatArrayOf(6f, 6f), 0f),
        )
      }

      val offsets =
        points.mapIndexed { idx, (_, bal) ->
          val x = pad + (idx.toFloat() / max(1, points.lastIndex).toFloat()) * w
          val y = pad + h - ((bal - minV).toFloat() / span.toFloat()) * h
          Offset(x, y)
        }

      val path = Path().apply {
        moveTo(offsets.first().x, offsets.first().y)
        for (i in 1 until offsets.size) {
          val prev = offsets[i - 1]
          val curr = offsets[i]
          val midX = (prev.x + curr.x) / 2f
          cubicTo(midX, prev.y, midX, curr.y, curr.x, curr.y)
        }
      }
      val fill = Path().apply {
        addPath(path)
        lineTo(offsets.last().x, pad + h)
        lineTo(offsets.first().x, pad + h)
        close()
      }
      drawPath(
        path = fill,
        brush =
          Brush.verticalGradient(
            colors = listOf(finColors.asset.copy(alpha = 0.25f), Color.Transparent),
            startY = pad,
            endY = pad + h,
          ),
      )
      drawPath(
        path = path,
        color = finColors.asset,
        style = Stroke(width = 2.4.dp.toPx(), cap = StrokeCap.Round, join = StrokeJoin.Round),
      )
      offsets.forEachIndexed { idx, pt ->
        val isSel = idx == selectedIdx
        drawCircle(surfaceColor, radius = if (isSel) 5.dp.toPx() else 3.dp.toPx(), center = pt)
        drawCircle(finColors.asset, radius = if (isSel) 3.6.dp.toPx() else 2.2.dp.toPx(), center = pt)
      }
    }
  }
}

@Composable
private fun ChartLegendItem(label: String, color: Color) {
  Row(verticalAlignment = Alignment.CenterVertically) {
    Box(modifier = Modifier.size(9.dp).clip(CircleShape).background(color))
    Spacer(Modifier.width(5.dp))
    Text(
      text = label,
      style = MaterialTheme.typography.labelSmall,
      fontWeight = FontWeight.Medium,
      color = MaterialTheme.colorScheme.onSurfaceVariant,
    )
  }
}
