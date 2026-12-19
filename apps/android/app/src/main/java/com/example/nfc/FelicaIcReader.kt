package com.example.nfc

import android.nfc.Tag
import android.nfc.tech.NfcF
import java.io.ByteArrayOutputStream
import java.util.Locale

data class FelicaRawRecord(
  val seqNumber: Int,
  val dateIso: String,
  val terminalCode: Int,
  val processCode: Int,
  val balanceAfter: Long,
  val processLabel: String,
  val isCharge: Boolean,
  val isExpense: Boolean,
  val isTransit: Boolean,
)

data class FelicaParsedEntry(
  val entryKey: String,
  val seqNumber: Int,
  val dateIso: String,
  val type: String, // "expense" or "income"
  val amount: Long,
  val balanceAfter: Long,
  val description: String,
  val suggestedCategoryType: String, // "expense" or "income"
  val isTransit: Boolean,
  val isRetail: Boolean,
  val isCharge: Boolean,
)

data class FelicaCardScanResult(
  val idmHex: String,
  val systemCodeHex: String,
  val currentBalance: Long,
  val rawRecordsNewestFirst: List<FelicaRawRecord>,
  val entriesChronological: List<FelicaParsedEntry>,
)

/**
 * Reads Japanese Cyberne Transit IC Cards (Suica, PASMO, ICOCA, TOICA, Kitaca, SUGOCA, etc.)
 * via standard NFC-F (FeliCa) unencrypted history Service 0x090F.
 */
object FelicaIcReader {

  private const val MAX_HISTORY_BLOCKS = 20

  fun readTag(tag: Tag): Result<FelicaCardScanResult> {
    val nfcf = NfcF.get(tag) ?: return Result.failure(IllegalArgumentException("交通系ICカード (FeliCa / NFC-F) ではありません。"))
    return runCatching {
      nfcf.connect()
      nfcf.timeout = 1200
      try {
        val idm = tag.id
        if (idm == null || idm.size != 8) {
          error("FeliCa IDm を読み取れませんでした。")
        }
        val idmHex = idm.toHexString()
        val sysHex = nfcf.systemCode?.toHexString().orEmpty()

        val blocks = mutableListOf<ByteArray>()
        // Read up to 20 history blocks in two 10-block FeliCa Read Without Encryption batches
        for (startIdx in 0 until MAX_HISTORY_BLOCKS step 10) {
          val count = minOf(10, MAX_HISTORY_BLOCKS - startIdx)
          val cmd = buildReadWithoutEncryptionCmd(idm, serviceCode = 0x090F, startBlock = startIdx, blockCount = count)
          val resp = nfcf.transceive(cmd)
          val parsedBlocks = parseReadResponse(resp)
          if (parsedBlocks.isEmpty()) break
          blocks.addAll(parsedBlocks)
          if (parsedBlocks.size < count) break
        }

        val rawRecords = blocks.mapNotNull { parseHistoryBlock(it) }
        if (rawRecords.isEmpty()) {
          error("利用履歴を読み取れませんでした（対応サービス 0x090F の履歴がありません）。")
        }

        val currentBalance = rawRecords.first().balanceAfter
        val entries = buildChronologicalEntries(idmHex, rawRecords)

        FelicaCardScanResult(
          idmHex = idmHex,
          systemCodeHex = sysHex,
          currentBalance = currentBalance,
          rawRecordsNewestFirst = rawRecords,
          entriesChronological = entries,
        )
      } finally {
        runCatching { nfcf.close() }
      }
    }
  }

  /**
   * Builds chronological entries with amounts derived from consecutive balance deltas.
   * Exposed as internal helper for unit testing without physical NFC hardware.
   */
  internal fun buildChronologicalEntries(
    idmHex: String,
    rawNewestFirst: List<FelicaRawRecord>,
  ): List<FelicaParsedEntry> {
    if (rawNewestFirst.isEmpty()) return emptyList()
    // Reverse to oldest-first while preserving tie order when sequence numbers are equal
    val chronological = rawNewestFirst.asReversed()
    val result = mutableListOf<FelicaParsedEntry>()

    for (i in chronological.indices) {
      val rec = chronological[i]
      val prevBal = if (i > 0) chronological[i - 1].balanceAfter else null
      val delta = if (prevBal != null) rec.balanceAfter - prevBal else null

      val (type, amount) =
        when {
          delta != null && delta > 0L -> "income" to delta
          delta != null && delta < 0L -> "expense" to (-delta)
          delta == 0L -> {
            // 0-yen ride/gate or pass entry; skip zero-amount ledger noise unless explicit charge
            if (!rec.isCharge) continue else "income" to 0L
          }
          else -> {
            // Oldest visible block in ring buffer (prior balance unknown):
            // If it's a charge and equals current balance (e.g. brand-new card first charge), record it.
            // Otherwise skip ambiguous oldest delta so initial balance diff policy handles prior balance cleanly.
            if (rec.isCharge && rec.balanceAfter > 0L) {
              "income" to rec.balanceAfter
            } else {
              continue
            }
          }
        }

      if (amount <= 0L) continue
      val entryKey = "${idmHex}_${rec.seqNumber}_${rec.dateIso}_${rec.balanceAfter}"
      val labelPrefix =
        when {
          rec.isCharge -> "ICチャージ"
          rec.isTransit -> "IC乗車"
          else -> "IC利用"
        }
      val desc = "$labelPrefix（${rec.processLabel}・残高 ¥${String.format(Locale.US, "%,d", rec.balanceAfter)}）"

      result.add(
        FelicaParsedEntry(
          entryKey = entryKey,
          seqNumber = rec.seqNumber,
          dateIso = rec.dateIso,
          type = type,
          amount = amount,
          balanceAfter = rec.balanceAfter,
          description = desc,
          suggestedCategoryType = type,
          isTransit = rec.isTransit,
          isRetail = !rec.isTransit && !rec.isCharge,
          isCharge = rec.isCharge,
        )
      )
    }
    return result
  }

  private fun buildReadWithoutEncryptionCmd(
    idm: ByteArray,
    serviceCode: Int,
    startBlock: Int,
    blockCount: Int,
  ): ByteArray {
    val bout = ByteArrayOutputStream()
    bout.write(0) // Length placeholder
    bout.write(0x06) // Read Without Encryption
    bout.write(idm) // 8 bytes IDm
    bout.write(1) // Number of Services = 1
    // Little-endian Service Code
    bout.write(serviceCode and 0xFF)
    bout.write((serviceCode shr 8) and 0xFF)
    bout.write(blockCount)
    for (i in 0 until blockCount) {
      bout.write(0x80) // 2-byte block list element, access mode 0, service list index 0
      bout.write(startBlock + i)
    }
    val bytes = bout.toByteArray()
    bytes[0] = bytes.size.toByte()
    return bytes
  }

  private fun parseReadResponse(resp: ByteArray): List<ByteArray> {
    if (resp.size < 12) return emptyList()
    // resp[0]=len, resp[1]=0x07, resp[2..9]=IDm, resp[10]=status1, resp[11]=status2
    if ((resp[1].toInt() and 0xFF) != 0x07) return emptyList()
    if (resp[10].toInt() != 0 || resp[11].toInt() != 0) return emptyList()
    if (resp.size < 13) return emptyList()
    val blockCount = resp[12].toInt() and 0xFF
    val out = mutableListOf<ByteArray>()
    var offset = 13
    for (i in 0 until blockCount) {
      if (offset + 16 > resp.size) break
      val blk = resp.copyOfRange(offset, offset + 16)
      // Empty unused history slots are all zeros
      if (blk.any { it.toInt() != 0 }) {
        out.add(blk)
      }
      offset += 16
    }
    return out
  }

  internal fun parseHistoryBlock(block: ByteArray): FelicaRawRecord? {
    if (block.size < 16) return null
    val terminal = block[0].toInt() and 0xFF
    val process = block[1].toInt() and 0xFF
    val dateRaw = ((block[4].toInt() and 0xFF) shl 8) or (block[5].toInt() and 0xFF)
    if (dateRaw == 0 && process == 0 && terminal == 0) return null

    val year = 2000 + ((dateRaw shr 9) and 0x7F)
    val month = ((dateRaw shr 5) and 0x0F).coerceIn(1, 12)
    val day = (dateRaw and 0x1F).coerceIn(1, 31)
    val dateIso = String.format(Locale.US, "%04d-%02d-%02d", year, month, day)

    // Little-endian uint16 balance in bytes 10..11
    val balanceAfter = ((block[10].toInt() and 0xFF) or ((block[11].toInt() and 0xFF) shl 8)).toLong()

    // 24-bit big-endian transaction sequence number in bytes 13..15
    val seqNumber =
      ((block[13].toInt() and 0xFF) shl 16) or
        ((block[14].toInt() and 0xFF) shl 8) or
        (block[15].toInt() and 0xFF)

    val (label, isCharge, isTransit) = classifyProcess(terminal, process)

    return FelicaRawRecord(
      seqNumber = seqNumber,
      dateIso = dateIso,
      terminalCode = terminal,
      processCode = process,
      balanceAfter = balanceAfter,
      processLabel = label,
      isCharge = isCharge,
      isExpense = !isCharge,
      isTransit = isTransit,
    )
  }

  private fun classifyProcess(terminal: Int, process: Int): Triple<String, Boolean, Boolean> {
    return when (process) {
      0x02, 0x04, 0x06, 0x14, 0x15, 0x1F -> Triple("チャージ", true, false)
      0x01, 0x03, 0x05, 0x07, 0x08, 0x13, 0x17, 0x1A -> {
        val termLabel = if (terminal == 0x05) "バス・路面" else "鉄道改札"
        Triple(termLabel, false, true)
      }
      0x0D, 0x0F -> Triple("バス乗車", false, true)
      0x46, 0x49, 0x4A, 0xC6 -> Triple("物販・決済", false, false)
      0x4B -> Triple("自販機決済", false, false)
      else -> {
        when (terminal) {
          0xC7, 0xC8 -> Triple("物販・自販機", false, false)
          0x05 -> Triple("バス等", false, true)
          else -> Triple("改札・決済", false, true)
        }
      }
    }
  }

  private fun ByteArray.toHexString(): String = joinToString("") { "%02X".format(it) }
}
