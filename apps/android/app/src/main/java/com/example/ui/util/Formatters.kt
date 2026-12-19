package com.example.ui.util

import java.security.SecureRandom
import java.text.NumberFormat
import java.util.Calendar
import java.util.Locale
import kotlin.math.abs

object Formatters {
  private val jpNumber = NumberFormat.getNumberInstance(Locale.JAPAN)

  fun formatMoney(amount: Long): String {
    val absStr = jpNumber.format(abs(amount))
    return if (amount < 0) "-¥$absStr" else "¥$absStr"
  }

  fun formatSignedMoney(amount: Long, type: String): String {
    val absStr = jpNumber.format(abs(amount))
    return if (type == "income") "+¥$absStr" else "-¥$absStr"
  }

  fun formatYenSuffix(amount: Long): String = "${jpNumber.format(amount)}円"

  fun formatAxisYen(v: Long): String {
    if (v == 0L) return "0"
    val av = abs(v)
    val s =
      when {
        av >= 100_000_000L -> "${av / 100_000_000L}億"
        av >= 10_000L -> {
          val man = av / 10_000.0
          if (av % 10_000L == 0L) "${av / 10_000L}万"
          else String.format(Locale.US, "%.1f万", man).removeSuffix(".0")
        }
        av >= 1_000L -> "${av / 1_000L}千"
        else -> "${av}円"
      }
    return if (v < 0) "-$s" else s
  }

  fun walletTypeLabel(type: String): String =
    when (type) {
      "cash" -> "現金"
      "prepaid" -> "プリペイド"
      "gift" -> "ギフト"
      else -> "その他"
    }

  fun formatDateJp(iso: String): String {
    val m = Regex("^(\\d{4})-(\\d{2})-(\\d{2})").find(iso) ?: return iso
    val y = m.groupValues[1].toInt()
    val mo = m.groupValues[2].toInt()
    val d = m.groupValues[3].toInt()
    return "${y}年${mo}月${d}日"
  }

  fun formatShortDateDow(iso: String): String {
    val m = Regex("^(\\d{4})-(\\d{2})-(\\d{2})").find(iso) ?: return iso
    val y = m.groupValues[1].toInt()
    val mo = m.groupValues[2].toInt()
    val d = m.groupValues[3].toInt()
    val cal = Calendar.getInstance().apply { set(y, mo - 1, d) }
    val dow =
      when (cal.get(Calendar.DAY_OF_WEEK)) {
        Calendar.SUNDAY -> "Sun"
        Calendar.MONDAY -> "Mon"
        Calendar.TUESDAY -> "Tue"
        Calendar.WEDNESDAY -> "Wed"
        Calendar.THURSDAY -> "Thu"
        Calendar.FRIDAY -> "Fri"
        Calendar.SATURDAY -> "Sat"
        else -> ""
      }
    return "$mo/$d ($dow)"
  }

  fun formatSlashDate(iso: String): String {
    val m = Regex("^(\\d{4})-(\\d{2})-(\\d{2})").find(iso) ?: return iso
    return "${m.groupValues[1]}/${m.groupValues[2].toInt()}/${m.groupValues[3].toInt()}"
  }

  fun formatYmdSlash(ts: String?): String {
    if (ts.isNullOrBlank()) return "-"
    val m = Regex("^(\\d{4})-(\\d{2})-(\\d{2})").find(ts) ?: return ts.take(10)
    return "${m.groupValues[1]}/${m.groupValues[2]}/${m.groupValues[3]}"
  }

  fun todayIso(): String {
    val cal = Calendar.getInstance()
    return String.format(
      Locale.US,
      "%04d-%02d-%02d",
      cal.get(Calendar.YEAR),
      cal.get(Calendar.MONTH) + 1,
      cal.get(Calendar.DAY_OF_MONTH),
    )
  }

  data class PasswordStrength(val scorePct: Float, val label: String, val level: Int)

  fun evaluatePasswordStrength(pw: String): PasswordStrength {
    if (pw.isEmpty()) return PasswordStrength(0f, "未入力", 0)
    var score = 0
    if (pw.length >= 8) score++
    if (pw.length >= 12) score++
    if (pw.any { it.isLowerCase() } && pw.any { it.isUpperCase() }) score++
    if (pw.any { it.isDigit() }) score++
    if (pw.any { !it.isLetterOrDigit() }) score++
    val pct = (score * 20).coerceAtMost(100) / 100f
    return when {
      pct >= 0.8f -> PasswordStrength(pct, "強い", 3)
      pct >= 0.6f -> PasswordStrength(pct, "普通", 2)
      else -> PasswordStrength(pct, "弱い", 1)
    }
  }

  fun generateStrongPassword(length: Int = 20): String {
    val chars = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#\$%^&*()-_=+[]{}"
    val rng = SecureRandom()
    return buildString(length) {
      repeat(length) { append(chars[rng.nextInt(chars.length)]) }
    }
  }
}
