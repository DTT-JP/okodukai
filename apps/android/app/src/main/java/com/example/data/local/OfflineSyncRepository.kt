package com.example.data.local

import android.content.Context
import com.example.data.model.ApiResult
import com.example.data.model.CategoryBreakdown
import com.example.data.model.CategoryItem
import com.example.data.model.DashboardData
import com.example.data.model.MonthlyPoint
import com.example.data.model.PeriodSummary
import com.example.data.model.TransactionItem
import com.example.data.model.TransactionsPageData
import com.example.data.model.WalletDetailData
import com.example.data.model.WalletItem
import com.example.data.model.WalletsPageData
import com.example.data.model.YearMonthRef
import com.example.data.network.OkodukaiApiClient
import com.example.nfc.FelicaCardScanResult
import com.example.notifications.AppNotificationHelper
import kotlinx.coroutines.flow.Flow
import org.json.JSONArray
import org.json.JSONObject
import java.text.SimpleDateFormat
import java.util.Calendar
import java.util.Date
import java.util.Locale
import java.util.UUID
import kotlin.math.abs

enum class ConflictResolution {
  USE_LOCAL,
  USE_SERVER,
  KEEP_BOTH,
}

enum class IcHistoryStartMode {
  ALL,
  FROM_DATE,
  FUTURE_ONLY,
}

enum class IcBalanceDiffMode {
  NONE,
  ADJUST_TO_CARD_BALANCE,
  INITIAL_BEFORE_HISTORY,
}

data class SyncRunSummary(
  val syncedCount: Int = 0,
  val conflictCount: Int = 0,
  val networkError: Boolean = false,
  val lastError: String? = null,
)

data class IcImportSummary(
  val walletId: Int,
  val walletName: String,
  val importedCount: Int,
  val adjustmentAmount: Long, // signed: >0 income, <0 expense, 0 none
  val cardBalance: Long,
  val queuedOffline: Boolean,
)

class OfflineSyncRepository(context: Context) {
  private val appContext = context.applicationContext
  private val dao = OkodukaiDatabase.getInstance(appContext).dao()

  fun accountKey(serverUrl: String, username: String): String {
    val cleanUrl = serverUrl.trim().trimEnd('/')
    return "$cleanUrl|${username.trim()}"
  }

  fun observePendingCount(accountKey: String): Flow<Int> = dao.observePendingCount(accountKey)

  fun observeConflictCount(accountKey: String): Flow<Int> = dao.observeConflictCount(accountKey)

  fun observeConflicts(accountKey: String): Flow<List<PendingMutationEntity>> = dao.observeConflicts(accountKey)

  fun observeNotifications(accountKey: String): Flow<List<AppNotificationEntity>> =
    dao.observeNotifications(accountKey)

  fun observeUnreadNotificationCount(accountKey: String): Flow<Int> =
    dao.observeUnreadNotificationCount(accountKey)

  fun observeIcLinks(accountKey: String): Flow<List<IcCardLinkEntity>> = dao.observeIcLinks(accountKey)

  suspend fun getIcLinks(accountKey: String): List<IcCardLinkEntity> = dao.getIcLinks(accountKey)

  suspend fun getIcLinkByIdm(accountKey: String, idmHex: String): IcCardLinkEntity? =
    dao.getIcLinkByIdm(accountKey, idmHex)

  suspend fun getIcLinkByWallet(accountKey: String, walletId: Int): IcCardLinkEntity? =
    dao.getIcLinkByWallet(accountKey, walletId)

  suspend fun unlinkIcByWallet(accountKey: String, walletId: Int) {
    val existing = dao.getIcLinkByWallet(accountKey, walletId)
    dao.unlinkIcByWallet(accountKey, walletId)
    if (existing != null) {
      dao.clearIcHistoryForCard(accountKey, existing.idmHex)
    }
  }

  suspend fun markNotificationRead(id: Long) = dao.markNotificationRead(id)

  suspend fun markAllNotificationsRead(accountKey: String) = dao.markAllNotificationsRead(accountKey)

  suspend fun clearNotifications(accountKey: String) = dao.clearNotifications(accountKey)

  suspend fun addNotification(
    accountKey: String,
    kind: String,
    title: String,
    message: String,
    relatedMutationId: Long? = null,
    postSystemNotification: Boolean = false,
  ) {
    val id =
      dao.insertNotification(
        AppNotificationEntity(
          accountKey = accountKey,
          kind = kind,
          title = title,
          message = message,
          relatedMutationId = relatedMutationId,
        )
      )
    if (postSystemNotification) {
      val channel =
        if (kind == "IC_IMPORT") AppNotificationHelper.CHANNEL_IC_CARD
        else AppNotificationHelper.CHANNEL_SYNC_CONFLICT
      AppNotificationHelper.postNotification(
        context = appContext,
        notificationId = (id % Int.MAX_VALUE).toInt().coerceAtLeast(1000),
        channelId = channel,
        title = title,
        message = message,
      )
    }
  }

  // ===== Cache Writers =====

  suspend fun cacheWallets(accountKey: String, wallets: List<WalletItem>) {
    dao.clearServerWallets(accountKey)
    dao.upsertWallets(wallets.map { it.toEntity(accountKey) })
  }

  suspend fun cacheCategories(accountKey: String, categories: List<CategoryItem>) {
    dao.clearServerCategories(accountKey)
    dao.upsertCategories(categories.map { it.toEntity(accountKey) })
  }

  suspend fun cacheDashboard(accountKey: String, data: DashboardData) {
    if (data.wallets.isNotEmpty()) {
      dao.upsertWallets(data.wallets.map { it.toEntity(accountKey) })
    }
    if (data.categories.isNotEmpty()) {
      dao.upsertCategories(data.categories.map { it.toEntity(accountKey) })
    }
    val rowId = "$accountKey:${data.view}:${data.year}:${data.month}"
    dao.upsertDashboard(
      CachedDashboardEntity(
        rowId = rowId,
        accountKey = accountKey,
        view = data.view,
        year = data.year,
        month = data.month,
        payloadJson = encodeDashboard(data),
        cachedAtMillis = System.currentTimeMillis(),
      )
    )
  }

  suspend fun cacheTransactions(accountKey: String, data: TransactionsPageData) {
    val walletsToSave = data.allWallets.ifEmpty { data.wallets }
    if (walletsToSave.isNotEmpty()) {
      dao.upsertWallets(walletsToSave.map { it.toEntity(accountKey) })
    }
    if (data.categories.isNotEmpty()) {
      dao.upsertCategories(data.categories.map { it.toEntity(accountKey) })
    }
    dao.clearSyncedMonthTransactions(accountKey, data.year, data.month)
    dao.upsertTransactions(data.transactions.map { it.toEntity(accountKey, data.year, data.month) })
  }

  suspend fun cacheWalletDetail(accountKey: String, data: WalletDetailData) {
    if (data.wallets.isNotEmpty()) {
      dao.upsertWallets(data.wallets.map { it.toEntity(accountKey) })
    }
    val entities =
      data.transactions.map { tx ->
        val (y, m) = parseYearMonthFromIso(tx.date)
        tx.toEntity(accountKey, y, m)
      }
    dao.upsertTransactions(entities)
  }

  // ===== Offline Readers / Synthesizers =====

  suspend fun loadOfflineWallets(accountKey: String, has2fa: Boolean, hasPasskey: Boolean): WalletsPageData? {
    val wallets = dao.getWallets(accountKey).map { it.toModel() }
    if (wallets.isEmpty()) return null
    return WalletsPageData(
      wallets = wallets,
      has2fa = has2fa,
      hasPasskey = hasPasskey,
      showDeleteConfirm = false,
      confirmDeleteId = 0,
      deleteWalletName = "",
    )
  }

  suspend fun loadOfflineCategories(accountKey: String): List<CategoryItem> {
    return dao.getCategories(accountKey).map { it.toModel() }
  }

  suspend fun loadOfflineTransactions(accountKey: String, year: Int, month: Int): TransactionsPageData? {
    val wallets = dao.getWallets(accountKey).map { it.toModel() }
    val categories = dao.getCategories(accountKey).map { it.toModel() }
    val txs = dao.getMonthTransactions(accountKey, year, month).map { it.toModel() }
    if (wallets.isEmpty() && categories.isEmpty() && txs.isEmpty()) return null

    val inc = txs.filter { it.type == "income" }.sumOf { it.amount }
    val exp = txs.filter { it.type == "expense" }.sumOf { it.amount }
    val (prevY, prevM) = shiftMonth(year, month, -1)
    val (nextY, nextM) = shiftMonth(year, month, +1)

    return TransactionsPageData(
      year = year,
      month = month,
      today = todayIso(),
      prev = YearMonthRef(prevY, prevM),
      next = YearMonthRef(nextY, nextM),
      summary = PeriodSummary(income = inc, expense = exp, balance = inc - exp, count = txs.size),
      transactions = txs,
      wallets = wallets.filter { it.isActive },
      allWallets = wallets,
      categories = categories,
    )
  }

  suspend fun loadOfflineWalletDetail(accountKey: String, walletId: Int?): WalletDetailData? {
    val wallets = dao.getWallets(accountKey).map { it.toModel() }
    if (wallets.isEmpty()) return null
    val targetId = walletId?.takeIf { id -> wallets.any { it.id == id } } ?: wallets.first().id
    val wallet = wallets.firstOrNull { it.id == targetId }
    val txs = dao.getWalletTransactions(accountKey, targetId).map { it.toModel() }
    return WalletDetailData(
      wallets = wallets,
      wallet = wallet,
      walletId = targetId,
      currentBalance = wallet?.balance ?: 0L,
      transactions = txs,
    )
  }

  suspend fun loadOfflineDashboard(
    accountKey: String,
    view: String,
    year: Int,
    month: Int,
  ): DashboardData? {
    val pendingCount = dao.getPendingMutations(accountKey).size
    val cached = dao.getDashboard("$accountKey:$view:$year:$month")
    val wallets = dao.getWallets(accountKey).map { it.toModel() }
    val categories = dao.getCategories(accountKey).map { it.toModel() }

    if (cached != null && pendingCount == 0) {
      val parsed = decodeDashboard(cached.payloadJson)
      if (parsed != null) {
        return parsed.copy(wallets = wallets.filter { it.isActive }, categories = categories)
      }
    }

    // Recompute from cached transactions if offline edits exist or dashboard for this period wasn't cached yet
    val monthTxs = dao.getMonthTransactions(accountKey, year, month).map { it.toModel() }
    val yearTxs = dao.getYearTransactions(accountKey, year).map { it.toModel() }
    if (cached == null && wallets.isEmpty() && monthTxs.isEmpty() && yearTxs.isEmpty()) {
      return null
    }

    val activeWallets = wallets.filter { it.isActive }
    val totalAssets = activeWallets.sumOf { it.balance }
    val targetTxs = if (view == "yearly") yearTxs else monthTxs
    val incSum = targetTxs.filter { it.type == "income" }.sumOf { it.amount }
    val expSum = targetTxs.filter { it.type == "expense" }.sumOf { it.amount }

    val expCats =
      targetTxs
        .filter { it.type == "expense" }
        .groupBy { it.categoryName.ifBlank { "未分類" } }
        .map { (name, list) -> CategoryBreakdown(name, list.sumOf { it.amount }) }
        .sortedByDescending { it.amount }
    val incCats =
      targetTxs
        .filter { it.type == "income" }
        .groupBy { it.categoryName.ifBlank { "未分類" } }
        .map { (name, list) -> CategoryBreakdown(name, list.sumOf { it.amount }) }
        .sortedByDescending { it.amount }

    val monthlyPoints =
      (1..12).map { m ->
        val mList = yearTxs.filter { it.date.startsWith(String.format(Locale.US, "%04d-%02d", year, m)) }
        MonthlyPoint(
          monthIndex = m,
          income = mList.filter { it.type == "income" }.sumOf { it.amount },
          expense = mList.filter { it.type == "expense" }.sumOf { it.amount },
        )
      }

    val daysInMonth = daysInMonth(year, month)
    val dailyLabels = (1..daysInMonth).map { "${it}日" }
    val dailyInc = LongArray(daysInMonth)
    val dailyExp = LongArray(daysInMonth)
    monthTxs.forEach { tx ->
      val day = tx.date.split("-").getOrNull(2)?.toIntOrNull()
      if (day != null && day in 1..daysInMonth) {
        if (tx.type == "income") dailyInc[day - 1] += tx.amount else dailyExp[day - 1] += tx.amount
      }
    }

    val cachedParsed = cached?.let { decodeDashboard(it.payloadJson) }
    val (prevY, prevM) = shiftMonth(year, month, -1)
    val (nextY, nextM) = shiftMonth(year, month, +1)
    val today = todayIso()
    val calNow = Calendar.getInstance()
    val isCurrPeriod =
      if (view == "yearly") year == calNow.get(Calendar.YEAR)
      else year == calNow.get(Calendar.YEAR) && month == calNow.get(Calendar.MONTH) + 1

    return DashboardData(
      year = year,
      month = month,
      view = view,
      today = today,
      prev = YearMonthRef(prevY, prevM),
      next = YearMonthRef(nextY, nextM),
      periodTitle = if (view == "yearly") "${year}年" else "${year}年${month}月",
      isCurrentPeriod = isCurrPeriod,
      summary = PeriodSummary(income = incSum, expense = expSum, balance = incSum - expSum, count = targetTxs.size),
      totalAssets = totalAssets,
      periodEndAssets = cachedParsed?.periodEndAssets ?: totalAssets,
      expCats = expCats,
      incCats = incCats,
      monthly = monthlyPoints,
      yearlyAssets = cachedParsed?.yearlyAssets ?: List(12) { null },
      dailyLabels = dailyLabels,
      dailyIncome = dailyInc.toList(),
      dailyExpense = dailyExp.toList(),
      dailyAssets = cachedParsed?.dailyAssets ?: List(daysInMonth) { null },
      wallets = activeWallets,
      categories = categories,
    )
  }

  // ===== Offline Queue Operations =====

  suspend fun queueAddTransaction(
    accountKey: String,
    type: String,
    date: String,
    amountLong: Long,
    walletId: Int,
    categoryId: Int,
    description: String,
    notes: String,
    // オンライン送信で既に使ったキーと同一のものを引き継ぐ場合に指定する（再送時の二重登録防止）
    idempotencyKey: String = UUID.randomUUID().toString(),
  ): TransactionItem {
    val minId = dao.getMinTxId(accountKey) ?: 0
    val tempId = if (minId < 0) minId - 1 else -1
    val wallet = dao.getWallet(accountKey, walletId)
    val cat = dao.getCategories(accountKey).firstOrNull { it.categoryId == categoryId }
    val (y, m) = parseYearMonthFromIso(date)
    val delta = if (type == "income") amountLong else -amountLong
    dao.adjustWalletBalance(accountKey, walletId, delta)
    val updatedWallet = dao.getWallet(accountKey, walletId)

    val entity =
      CachedTransactionEntity(
        rowId = "$accountKey:$tempId",
        accountKey = accountKey,
        txId = tempId,
        year = y,
        month = m,
        walletId = walletId,
        categoryId = categoryId,
        date = date,
        type = type,
        amount = amountLong,
        description = description,
        notes = notes,
        walletName = wallet?.name ?: "ウォレット",
        walletType = wallet?.type ?: "cash",
        categoryName = cat?.name ?: "カテゴリ",
        postWalletBalance = updatedWallet?.balance,
        isPendingLocal = true,
        isPendingDelete = false,
      )
    dao.upsertTransaction(entity)

    val payloadJson =
      JSONObject()
        .apply {
          put("type", type)
          put("date", date)
          put("amount", amountLong.toString())
          put("wallet_id", walletId)
          put("category_id", categoryId)
          put("description", description)
          put("notes", notes)
          put("year", y)
          put("month", m)
          put("idempotency_key", idempotencyKey)
        }
        .toString()

    dao.insertMutation(
      PendingMutationEntity(
        accountKey = accountKey,
        entityType = "transaction",
        action = "add",
        targetId = tempId,
        payloadJson = payloadJson,
        baseSnapshotJson = "",
        status = "PENDING",
      )
    )
    return entity.toModel()
  }

  suspend fun queueEditTransaction(
    accountKey: String,
    original: TransactionItem,
    type: String,
    date: String,
    amountLong: Long,
    walletId: Int,
    categoryId: Int,
    description: String,
    notes: String,
  ) {
    val oldDelta = if (original.type == "income") -original.amount else original.amount
    val newDelta = if (type == "income") amountLong else -amountLong
    dao.adjustWalletBalance(accountKey, original.walletId, oldDelta)
    dao.adjustWalletBalance(accountKey, walletId, newDelta)

    val wallet = dao.getWallet(accountKey, walletId)
    val cat = dao.getCategories(accountKey).firstOrNull { it.categoryId == categoryId }
    val (y, m) = parseYearMonthFromIso(date)

    val updatedEntity =
      CachedTransactionEntity(
        rowId = "$accountKey:${original.id}",
        accountKey = accountKey,
        txId = original.id,
        year = y,
        month = m,
        walletId = walletId,
        categoryId = categoryId,
        date = date,
        type = type,
        amount = amountLong,
        description = description,
        notes = notes,
        walletName = wallet?.name ?: original.walletName,
        walletType = wallet?.type ?: original.walletType,
        categoryName = cat?.name ?: original.categoryName,
        postWalletBalance = wallet?.balance,
        isPendingLocal = true,
        isPendingDelete = false,
      )
    dao.upsertTransaction(updatedEntity)

    // Check if an existing pending mutation already exists for this targetId
    val existing =
      dao.getAllMutations(accountKey).firstOrNull {
        it.entityType == "transaction" && it.targetId == original.id
      }
    // 未同期の追加(add)への編集では、元の冪等キーを引き継いで再送時の二重登録を防ぐ
    val preservedIdempotencyKey =
      if (original.id < 0 && existing != null && existing.action == "add") {
        runCatching { JSONObject(existing.payloadJson).optString("idempotency_key") }.getOrDefault("")
      } else {
        ""
      }

    val payloadJson =
      JSONObject()
        .apply {
          put("id", original.id)
          put("type", type)
          put("date", date)
          put("amount", amountLong.toString())
          put("wallet_id", walletId)
          put("category_id", categoryId)
          put("description", description)
          put("notes", notes)
          put("year", y)
          put("month", m)
          if (preservedIdempotencyKey.isNotBlank()) put("idempotency_key", preservedIdempotencyKey)
        }
        .toString()

    if (original.id < 0 && existing != null && existing.action == "add") {
      // Update pending offline add in place
      dao.insertMutation(existing.copy(payloadJson = payloadJson))
    } else if (existing != null && existing.action == "edit") {
      // Keep original server baseSnapshotJson and update local desired payload
      dao.insertMutation(existing.copy(payloadJson = payloadJson, status = "PENDING", conflictReason = ""))
    } else {
      dao.insertMutation(
        PendingMutationEntity(
          accountKey = accountKey,
          entityType = "transaction",
          action = "edit",
          targetId = original.id,
          payloadJson = payloadJson,
          baseSnapshotJson = encodeTxSnapshot(original),
          status = "PENDING",
        )
      )
    }
  }

  suspend fun queueDeleteTransaction(accountKey: String, original: TransactionItem) {
    val reversal = if (original.type == "income") -original.amount else original.amount
    dao.adjustWalletBalance(accountKey, original.walletId, reversal)

    val existing =
      dao.getAllMutations(accountKey).firstOrNull {
        it.entityType == "transaction" && it.targetId == original.id
      }

    if (original.id < 0) {
      // Never reached server: simply remove cached item and its pending add mutation
      dao.deleteTransactionByRowId("$accountKey:${original.id}")
      if (existing != null) dao.deleteMutation(existing.id)
      return
    }

    val (y, m) = parseYearMonthFromIso(original.date)
    dao.upsertTransaction(
      original.toEntity(accountKey, y, m).copy(isPendingLocal = true, isPendingDelete = true)
    )
    if (existing != null && existing.action == "edit") {
      dao.deleteMutation(existing.id)
    }
    dao.insertMutation(
      PendingMutationEntity(
        accountKey = accountKey,
        entityType = "transaction",
        action = "delete",
        targetId = original.id,
        payloadJson = JSONObject().apply {
          put("id", original.id)
          put("year", y)
          put("month", m)
        }.toString(),
        baseSnapshotJson = encodeTxSnapshot(original),
        status = "PENDING",
      )
    )
  }

  // ===== Sync Engine with Conflict Detection =====

  suspend fun syncPendingMutations(accountKey: String, api: OkodukaiApiClient): SyncRunSummary {
    val pending = dao.getPendingMutations(accountKey)
    if (pending.isEmpty()) return SyncRunSummary()

    var synced = 0
    var conflicts = 0
    val monthCache = mutableMapOf<Pair<Int, Int>, List<TransactionItem>>()

    for (mut in pending) {
      if (mut.entityType != "transaction") continue
      val payload = runCatching { JSONObject(mut.payloadJson) }.getOrNull() ?: continue

      when (mut.action) {
        "add" -> {
          // 冪等キー未保有の旧ミューテーションは、送信前にキーを発行して永続化する。
          // これ以降の再送（前回送信のコミット後切断を含む）ではサーバー側で二重登録されない。
          var idempotencyKey = payload.optString("idempotency_key")
          if (idempotencyKey.isBlank()) {
            idempotencyKey = UUID.randomUUID().toString()
            payload.put("idempotency_key", idempotencyKey)
            dao.insertMutation(mut.copy(payloadJson = payload.toString()))
          }
          val res =
            api.addTransaction(
              type = payload.optString("type"),
              date = payload.optString("date"),
              amount = payload.optString("amount"),
              walletId = payload.optInt("wallet_id"),
              categoryId = payload.optInt("category_id"),
              description = payload.optString("description"),
              notes = payload.optString("notes"),
              year = payload.optInt("year"),
              month = payload.optInt("month"),
              idempotencyKey = idempotencyKey,
            )
          when (res) {
            is ApiResult.Success -> {
              dao.deleteTransactionByRowId("$accountKey:${mut.targetId}")
              dao.deleteMutation(mut.id)
              synced++
            }
            is ApiResult.Error -> {
              if (res.statusCode == 0) {
                return SyncRunSummary(synced, conflicts, networkError = true, lastError = res.message)
              }
              val updated =
                mut.copy(
                  payloadJson = payload.toString(),
                  status = "CONFLICT",
                  conflictReason = "サーバー登録エラー: ${res.message}",
                  serverSnapshotJson = "",
                )
              dao.insertMutation(updated)
              conflicts++
              addNotification(
                accountKey = accountKey,
                kind = "CONFLICT",
                title = "オフライン登録の同期エラー",
                message = "「${payload.optString("description").ifBlank { "取引" }}」をサーバーに登録できませんでした: ${res.message}",
                relatedMutationId = mut.id,
                postSystemNotification = true,
              )
            }
          }
        }

        "edit", "delete" -> {
          val baseSnap = decodeTxSnapshot(mut.baseSnapshotJson)
          val checkYear =
            baseSnap?.date?.let { parseYearMonthFromIso(it).first } ?: payload.optInt("year")
          val checkMonth =
            baseSnap?.date?.let { parseYearMonthFromIso(it).second } ?: payload.optInt("month")

          val serverTxs =
            monthCache[checkYear to checkMonth]
              ?: when (val fetched = api.getTransactions(checkYear, checkMonth)) {
                is ApiResult.Success -> {
                  fetched.data.transactions.also { monthCache[checkYear to checkMonth] = it }
                }
                is ApiResult.Error -> {
                  if (fetched.statusCode == 0) {
                    return SyncRunSummary(synced, conflicts, networkError = true, lastError = fetched.message)
                  }
                  return SyncRunSummary(synced, conflicts, networkError = false, lastError = fetched.message)
                }
              }

          val serverItem = serverTxs.firstOrNull { it.id == mut.targetId }

          if (serverItem == null) {
            if (mut.action == "delete") {
              dao.deleteTransactionByRowId("$accountKey:${mut.targetId}")
              dao.deleteMutation(mut.id)
              synced++
              continue
            }
            // Server deleted while we edited locally -> CONFLICT
            val desc = payload.optString("description").ifBlank { baseSnap?.description.orEmpty() }
            val updated =
              mut.copy(
                status = "CONFLICT",
                conflictReason = "サーバー側でこの取引が既に削除されています。",
                serverSnapshotJson = "",
              )
            dao.insertMutation(updated)
            conflicts++
            addNotification(
              accountKey = accountKey,
              kind = "CONFLICT",
              title = "同期競合: サーバーで削除済み",
              message = "「${desc.ifBlank { "ID:${mut.targetId}" }}」はオンライン側で削除されていたため更新を保留しました。タップして確認してください。",
              relatedMutationId = mut.id,
              postSystemNotification = true,
            )
            continue
          }

          // Compare serverItem against baseSnapshot
          if (baseSnap != null && !snapshotsEqual(baseSnap, serverItem)) {
            val desc = serverItem.description.ifBlank { serverItem.categoryName }
            val updated =
              mut.copy(
                status = "CONFLICT",
                conflictReason = "オンライン側の同一取引が他端末またはWeb版で更新されています。",
                serverSnapshotJson = encodeTxSnapshot(serverItem),
              )
            dao.insertMutation(updated)
            conflicts++
            addNotification(
              accountKey = accountKey,
              kind = "CONFLICT",
              title = "同期競合を検出しました",
              message = "「$desc (${serverItem.date})」がオンライン側でも変更されています。どちらを採用するか選択してください。",
              relatedMutationId = mut.id,
              postSystemNotification = true,
            )
            continue
          }

          // Safe to push edit or delete
          val pushRes =
            if (mut.action == "delete") {
              api.deleteTransaction(mut.targetId, checkYear, checkMonth)
            } else {
              api.editTransaction(
                id = mut.targetId,
                type = payload.optString("type"),
                date = payload.optString("date"),
                amount = payload.optString("amount"),
                walletId = payload.optInt("wallet_id"),
                categoryId = payload.optInt("category_id"),
                description = payload.optString("description"),
                notes = payload.optString("notes"),
                year = payload.optInt("year"),
                month = payload.optInt("month"),
              )
            }

          when (pushRes) {
            is ApiResult.Success -> {
              if (mut.action == "delete") {
                dao.deleteTransactionByRowId("$accountKey:${mut.targetId}")
              } else {
                dao.getTransactionByRowId("$accountKey:${mut.targetId}")?.let {
                  dao.upsertTransaction(it.copy(isPendingLocal = false))
                }
              }
              dao.deleteMutation(mut.id)
              monthCache.remove(checkYear to checkMonth)
              synced++
            }
            is ApiResult.Error -> {
              if (pushRes.statusCode == 0) {
                return SyncRunSummary(synced, conflicts, networkError = true, lastError = pushRes.message)
              }
              val updated =
                mut.copy(
                  status = "CONFLICT",
                  conflictReason = "サーバー更新エラー: ${pushRes.message}",
                  serverSnapshotJson = encodeTxSnapshot(serverItem),
                )
              dao.insertMutation(updated)
              conflicts++
              addNotification(
                accountKey = accountKey,
                kind = "CONFLICT",
                title = "同期エラーが発生しました",
                message = "「${serverItem.description.ifBlank { serverItem.categoryName }}」の同期に失敗: ${pushRes.message}",
                relatedMutationId = mut.id,
                postSystemNotification = true,
              )
            }
          }
        }
      }
    }

    if (synced > 0) {
      addNotification(
        accountKey = accountKey,
        kind = "SYNC_OK",
        title = "オフライン変更を同期しました",
        message = "${synced}件の変更をサーバーへ反映しました。" +
          if (conflicts > 0) "（${conflicts}件の競合確認が必要です）" else "",
        postSystemNotification = conflicts == 0,
      )
    }

    return SyncRunSummary(syncedCount = synced, conflictCount = conflicts)
  }

  suspend fun resolveConflict(
    accountKey: String,
    mutationId: Long,
    resolution: ConflictResolution,
    api: OkodukaiApiClient,
  ): Result<String> {
    val mut = dao.getMutationById(mutationId) ?: return Result.failure(IllegalStateException("対象の競合が見つかりません。"))
    val payload = runCatching { JSONObject(mut.payloadJson) }.getOrNull() ?: JSONObject()
    val serverSnap = decodeTxSnapshot(mut.serverSnapshotJson)

    // USE_LOCAL の add 再送では、送信前に冪等キーを発行・永続化する。
    // サーバー側でコミット後にレスポンスが失われても、解決し直したときの再送が
    // 二重登録にならない（syncPendingMutations と同じ手順）。
    if (resolution == ConflictResolution.USE_LOCAL && mut.action == "add"
        && payload.optString("idempotency_key").isBlank()) {
      payload.put("idempotency_key", UUID.randomUUID().toString())
      dao.insertMutation(mut.copy(payloadJson = payload.toString()))
    }

    val outcome: ApiResult<String> =
      when (resolution) {
        ConflictResolution.USE_LOCAL -> {
          when (mut.action) {
            "add" ->
              api.addTransaction(
                type = payload.optString("type"),
                date = payload.optString("date"),
                amount = payload.optString("amount"),
                walletId = payload.optInt("wallet_id"),
                categoryId = payload.optInt("category_id"),
                description = payload.optString("description"),
                notes = payload.optString("notes"),
                year = payload.optInt("year"),
                month = payload.optInt("month"),
                // 同じ論理的な追加の再送なので元のキーを再利用する
                idempotencyKey = payload.optString("idempotency_key").takeIf { it.isNotBlank() },
              )
            "edit" -> {
              if (serverSnap == null) {
                // Server deleted: recreate as new transaction
                api.addTransaction(
                  type = payload.optString("type"),
                  date = payload.optString("date"),
                  amount = payload.optString("amount"),
                  walletId = payload.optInt("wallet_id"),
                  categoryId = payload.optInt("category_id"),
                  description = payload.optString("description"),
                  notes = payload.optString("notes"),
                  year = payload.optInt("year"),
                  month = payload.optInt("month"),
                )
              } else {
                api.editTransaction(
                  id = mut.targetId,
                  type = payload.optString("type"),
                  date = payload.optString("date"),
                  amount = payload.optString("amount"),
                  walletId = payload.optInt("wallet_id"),
                  categoryId = payload.optInt("category_id"),
                  description = payload.optString("description"),
                  notes = payload.optString("notes"),
                  year = payload.optInt("year"),
                  month = payload.optInt("month"),
                )
              }
            }
            "delete" -> {
              if (serverSnap == null) ApiResult.Success("サーバー上でも削除済みでした。")
              else api.deleteTransaction(mut.targetId, payload.optInt("year"), payload.optInt("month"))
            }
            else -> ApiResult.Success("解決しました。")
          }
        }

        ConflictResolution.USE_SERVER -> {
          if (mut.targetId < 0) {
            dao.deleteTransactionByRowId("$accountKey:${mut.targetId}")
          } else if (serverSnap != null) {
            val (y, m) = parseYearMonthFromIso(serverSnap.date)
            dao.upsertTransaction(serverSnap.toEntity(accountKey, y, m))
          } else {
            dao.deleteTransactionByRowId("$accountKey:${mut.targetId}")
          }
          ApiResult.Success("サーバー側のデータで解決しました。")
        }

        ConflictResolution.KEEP_BOTH -> {
          if (serverSnap != null) {
            val (y, m) = parseYearMonthFromIso(serverSnap.date)
            dao.upsertTransaction(serverSnap.toEntity(accountKey, y, m))
          }
          if (mut.action == "delete") {
            ApiResult.Success("サーバー側の変更を維持して残しました。")
          } else {
            api.addTransaction(
              type = payload.optString("type"),
              date = payload.optString("date"),
              amount = payload.optString("amount"),
              walletId = payload.optInt("wallet_id"),
              categoryId = payload.optInt("category_id"),
              description = payload.optString("description"),
              notes = payload.optString("notes"),
              year = payload.optInt("year"),
              month = payload.optInt("month"),
            )
          }
        }
      }

    return when (outcome) {
      is ApiResult.Success -> {
        if (mut.targetId < 0 && resolution != ConflictResolution.USE_SERVER) {
          dao.deleteTransactionByRowId("$accountKey:${mut.targetId}")
        }
        dao.deleteMutation(mut.id)
        dao.markNotificationsReadForMutation(mut.id)
        Result.success(outcome.data)
      }
      is ApiResult.Error -> Result.failure(IllegalStateException(outcome.message))
    }
  }

  // ===== Transportation IC Card Linking & Sync =====

  suspend fun linkAndImportIcCard(
    accountKey: String,
    walletId: Int,
    walletName: String,
    existingWalletBalance: Long,
    scan: FelicaCardScanResult,
    cardLabel: String,
    expenseCategoryId: Int,
    incomeCategoryId: Int,
    startMode: IcHistoryStartMode,
    fromDateIso: String?,
    diffMode: IcBalanceDiffMode,
    isOnline: Boolean,
    api: OkodukaiApiClient,
  ): IcImportSummary {
    val effectiveMinDate =
      when (startMode) {
        IcHistoryStartMode.ALL -> null
        IcHistoryStartMode.FROM_DATE -> fromDateIso?.takeIf { it.isNotBlank() }
        IcHistoryStartMode.FUTURE_ONLY -> todayIso()
      }

    // Clear previous link for this wallet/idm before saving
    dao.unlinkIcByWallet(accountKey, walletId)
    dao.unlinkIcByIdm(accountKey, scan.idmHex)
    dao.clearIcHistoryForCard(accountKey, scan.idmHex)

    val link =
      IcCardLinkEntity(
        rowId = "$accountKey:${scan.idmHex}",
        accountKey = accountKey,
        idmHex = scan.idmHex,
        walletId = walletId,
        cardLabel = cardLabel.trim().ifBlank { "交通系IC" },
        expenseCategoryId = expenseCategoryId,
        incomeCategoryId = incomeCategoryId,
        minDateIso = effectiveMinDate,
        lastKnownBalance = scan.currentBalance,
        linkedAtMillis = System.currentTimeMillis(),
        lastSyncedAtMillis = System.currentTimeMillis(),
      )
    dao.upsertIcLink(link)

    val allEntries = scan.entriesChronological
    val entriesToImport =
      when (startMode) {
        IcHistoryStartMode.FUTURE_ONLY -> emptyList()
        IcHistoryStartMode.FROM_DATE -> {
          val cutoff = effectiveMinDate.orEmpty()
          allEntries.filter { it.dateIso >= cutoff }
        }
        IcHistoryStartMode.ALL -> allEntries
      }

    val skippedEntries =
      allEntries.filter { e -> entriesToImport.none { it.entryKey == e.entryKey } }

    // Mark skipped entries as seen so future card taps do not re-import old history
    if (skippedEntries.isNotEmpty()) {
      dao.insertIcHistoryEntries(
        skippedEntries.map {
          IcCardHistoryEntity(
            rowId = "$accountKey:${it.entryKey}",
            accountKey = accountKey,
            idmHex = scan.idmHex,
            entryKey = it.entryKey,
          )
        }
      )
    }

    val importedNetDelta =
      entriesToImport.sumOf { if (it.type == "income") it.amount else -it.amount }

    var adjustmentSigned = 0L
    var anyQueuedOffline = false

    // Handle initial balance difference before or after history import
    if (diffMode != IcBalanceDiffMode.NONE) {
      val neededAdjustment = scan.currentBalance - (existingWalletBalance + importedNetDelta)
      if (neededAdjustment != 0L) {
        adjustmentSigned = neededAdjustment
        val adjType = if (neededAdjustment > 0) "income" else "expense"
        val adjCat = if (neededAdjustment > 0) incomeCategoryId else expenseCategoryId
        val adjDate =
          if (diffMode == IcBalanceDiffMode.INITIAL_BEFORE_HISTORY && entriesToImport.isNotEmpty()) {
            previousDayIso(entriesToImport.first().dateIso)
          } else {
            todayIso()
          }
        val adjDesc =
          if (diffMode == IcBalanceDiffMode.INITIAL_BEFORE_HISTORY) {
            "${link.cardLabel} 初期残高調整"
          } else {
            "${link.cardLabel} 残高調整（現在残高 ¥${String.format(Locale.US, "%,d", scan.currentBalance)}）"
          }
        val queued =
          recordTransactionOnlineOrOffline(
            accountKey = accountKey,
            type = adjType,
            date = adjDate,
            amount = abs(neededAdjustment),
            walletId = walletId,
            categoryId = adjCat,
            description = adjDesc,
            notes = "交通系IC連携 (${scan.idmHex})",
            isOnline = isOnline,
            api = api,
          )
        if (queued) anyQueuedOffline = true
      }
    }

    var importedCount = 0
    val importedHistoryRows = mutableListOf<IcCardHistoryEntity>()
    for (entry in entriesToImport) {
      val catId = if (entry.type == "income") incomeCategoryId else expenseCategoryId
      val queued =
        recordTransactionOnlineOrOffline(
          accountKey = accountKey,
          type = entry.type,
          date = entry.dateIso,
          amount = entry.amount,
          walletId = walletId,
          categoryId = catId,
          description = "${link.cardLabel}: ${entry.description}",
          notes = "IC自動取込 IDm:${scan.idmHex} #${entry.seqNumber}",
          isOnline = isOnline,
          api = api,
        )
      if (queued) anyQueuedOffline = true
      importedCount++
      importedHistoryRows.add(
        IcCardHistoryEntity(
          rowId = "$accountKey:${entry.entryKey}",
          accountKey = accountKey,
          idmHex = scan.idmHex,
          entryKey = entry.entryKey,
        )
      )
    }
    if (importedHistoryRows.isNotEmpty()) {
      dao.insertIcHistoryEntries(importedHistoryRows)
    }

    val msg =
      buildString {
        append("${link.cardLabel} を「$walletName」に連携しました。")
        if (importedCount > 0) append(" 履歴${importedCount}件を追加。")
        if (adjustmentSigned != 0L) {
          val sign = if (adjustmentSigned > 0) "+" else "-"
          append(" 残高調整 (${sign}¥${String.format(Locale.US, "%,d", abs(adjustmentSigned))}) 作成。")
        }
        append(" カード残高: ¥${String.format(Locale.US, "%,d", scan.currentBalance)}")
      }
    addNotification(
      accountKey = accountKey,
      kind = "IC_IMPORT",
      title = "${link.cardLabel} 連携・取込完了",
      message = msg,
      postSystemNotification = true,
    )

    return IcImportSummary(
      walletId = walletId,
      walletName = walletName,
      importedCount = importedCount,
      adjustmentAmount = adjustmentSigned,
      cardBalance = scan.currentBalance,
      queuedOffline = anyQueuedOffline,
    )
  }

  suspend fun syncLinkedIcCard(
    accountKey: String,
    link: IcCardLinkEntity,
    walletName: String,
    scan: FelicaCardScanResult,
    isOnline: Boolean,
    api: OkodukaiApiClient,
  ): IcImportSummary {
    val minDate = link.minDateIso
    val newEntries = mutableListOf<com.example.nfc.FelicaParsedEntry>()
    for (entry in scan.entriesChronological) {
      if (minDate != null && entry.dateIso < minDate) continue
      if (!dao.hasIcHistoryEntry(accountKey, entry.entryKey)) {
        newEntries.add(entry)
      }
    }

    var anyQueuedOffline = false
    val savedRows = mutableListOf<IcCardHistoryEntity>()
    for (entry in newEntries) {
      val catId = if (entry.type == "income") link.incomeCategoryId else link.expenseCategoryId
      val queued =
        recordTransactionOnlineOrOffline(
          accountKey = accountKey,
          type = entry.type,
          date = entry.dateIso,
          amount = entry.amount,
          walletId = link.walletId,
          categoryId = catId,
          description = "${link.cardLabel}: ${entry.description}",
          notes = "IC自動取込 IDm:${scan.idmHex} #${entry.seqNumber}",
          isOnline = isOnline,
          api = api,
        )
      if (queued) anyQueuedOffline = true
      savedRows.add(
        IcCardHistoryEntity(
          rowId = "$accountKey:${entry.entryKey}",
          accountKey = accountKey,
          idmHex = scan.idmHex,
          entryKey = entry.entryKey,
        )
      )
    }
    if (savedRows.isNotEmpty()) {
      dao.insertIcHistoryEntries(savedRows)
    }

    dao.upsertIcLink(
      link.copy(
        lastKnownBalance = scan.currentBalance,
        lastSyncedAtMillis = System.currentTimeMillis(),
      )
    )

    if (newEntries.isNotEmpty()) {
      val msg =
        "${link.cardLabel} (${walletName}) から新規履歴 ${newEntries.size}件を取り込みました。" +
          "（現在残高: ¥${String.format(Locale.US, "%,d", scan.currentBalance)}）" +
          if (anyQueuedOffline) " ※オフラインのため同期待ちに追加" else ""
      addNotification(
        accountKey = accountKey,
        kind = "IC_IMPORT",
        title = "${link.cardLabel} 自動取込 (${newEntries.size}件)",
        message = msg,
        postSystemNotification = true,
      )
    }

    return IcImportSummary(
      walletId = link.walletId,
      walletName = walletName,
      importedCount = newEntries.size,
      adjustmentAmount = 0L,
      cardBalance = scan.currentBalance,
      queuedOffline = anyQueuedOffline,
    )
  }

  /** Returns true if queued offline, false if immediately committed to server. */
  private suspend fun recordTransactionOnlineOrOffline(
    accountKey: String,
    type: String,
    date: String,
    amount: Long,
    walletId: Int,
    categoryId: Int,
    description: String,
    notes: String,
    isOnline: Boolean,
    api: OkodukaiApiClient,
  ): Boolean {
    val (y, m) = parseYearMonthFromIso(date)
    // オンライン送信とオフラインキューで同一キーを使い、コミット後切断でも二重登録しない
    val idempotencyKey = UUID.randomUUID().toString()
    if (isOnline) {
      when (
        val res =
          api.addTransaction(
            type = type,
            date = date,
            amount = amount.toString(),
            walletId = walletId,
            categoryId = categoryId,
            description = description,
            notes = notes,
            year = y,
            month = m,
            idempotencyKey = idempotencyKey,
          )
      ) {
        is ApiResult.Success -> return false
        is ApiResult.Error -> {
          if (res.statusCode != 0) {
            // Fall through to queue offline only on network unavailability; still queue safely on transient errors
          }
        }
      }
    }
    queueAddTransaction(
      accountKey = accountKey,
      type = type,
      date = date,
      amountLong = amount,
      walletId = walletId,
      categoryId = categoryId,
      description = description,
      notes = notes,
      idempotencyKey = idempotencyKey,
    )
    return true
  }

  // ===== Snapshot / Serialization Helpers =====

  fun decodeTxSnapshot(json: String): TransactionItem? {
    if (json.isBlank()) return null
    return runCatching {
      val o = JSONObject(json)
      TransactionItem(
        id = o.optInt("id", 0),
        walletId = o.optInt("wallet_id", 0),
        categoryId = o.optInt("category_id", 0),
        date = o.optString("date", ""),
        type = o.optString("type", "expense"),
        amount = o.optLong("amount", 0L),
        description = o.optString("description", ""),
        notes = o.optString("notes", ""),
        walletName = o.optString("wallet_name", ""),
        walletType = o.optString("wallet_type", "cash"),
        categoryName = o.optString("category_name", ""),
        postWalletBalance = if (o.has("post_bal") && !o.isNull("post_bal")) o.optLong("post_bal") else null,
      )
    }.getOrNull()
  }

  fun encodeTxSnapshot(tx: TransactionItem): String {
    return JSONObject()
      .apply {
        put("id", tx.id)
        put("wallet_id", tx.walletId)
        put("category_id", tx.categoryId)
        put("date", tx.date)
        put("type", tx.type)
        put("amount", tx.amount)
        put("description", tx.description)
        put("notes", tx.notes)
        put("wallet_name", tx.walletName)
        put("wallet_type", tx.walletType)
        put("category_name", tx.categoryName)
        if (tx.postWalletBalance != null) put("post_bal", tx.postWalletBalance)
      }
      .toString()
  }

  private fun snapshotsEqual(a: TransactionItem, b: TransactionItem): Boolean {
    return a.walletId == b.walletId &&
      a.categoryId == b.categoryId &&
      a.date == b.date &&
      a.type == b.type &&
      a.amount == b.amount &&
      a.description == b.description &&
      a.notes == b.notes
  }

  private fun encodeDashboard(d: DashboardData): String {
    return JSONObject()
      .apply {
        put("year", d.year)
        put("month", d.month)
        put("view", d.view)
        put("today", d.today)
        put("prev_y", d.prev.year)
        put("prev_m", d.prev.month)
        put("next_y", d.next.year)
        put("next_m", d.next.month)
        put("period_title", d.periodTitle)
        put("is_current", d.isCurrentPeriod)
        put("sum_inc", d.summary.income)
        put("sum_exp", d.summary.expense)
        put("sum_bal", d.summary.balance)
        put("sum_cnt", d.summary.count)
        put("total_assets", d.totalAssets)
        put("period_end_assets", d.periodEndAssets)
        put(
          "exp_cats",
          JSONArray().apply {
            d.expCats.forEach { put(JSONObject().apply { put("n", it.name); put("a", it.amount) }) }
          },
        )
        put(
          "inc_cats",
          JSONArray().apply {
            d.incCats.forEach { put(JSONObject().apply { put("n", it.name); put("a", it.amount) }) }
          },
        )
        put(
          "monthly",
          JSONArray().apply {
            d.monthly.forEach {
              put(JSONObject().apply { put("m", it.monthIndex); put("i", it.income); put("e", it.expense) })
            }
          },
        )
        put(
          "yearly_assets",
          JSONArray().apply { d.yearlyAssets.forEach { put(it ?: JSONObject.NULL) } },
        )
        put("daily_labels", JSONArray().apply { d.dailyLabels.forEach { put(it) } })
        put("daily_income", JSONArray().apply { d.dailyIncome.forEach { put(it) } })
        put("daily_expense", JSONArray().apply { d.dailyExpense.forEach { put(it) } })
        put(
          "daily_assets",
          JSONArray().apply { d.dailyAssets.forEach { put(it ?: JSONObject.NULL) } },
        )
      }
      .toString()
  }

  private suspend fun decodeDashboard(json: String): DashboardData? {
    return runCatching {
      val o = JSONObject(json)
      val wallets = dao.getWallets("").takeIf { false } // unused
      DashboardData(
        year = o.optInt("year"),
        month = o.optInt("month"),
        view = o.optString("view"),
        today = o.optString("today"),
        prev = YearMonthRef(o.optInt("prev_y"), o.optInt("prev_m")),
        next = YearMonthRef(o.optInt("next_y"), o.optInt("next_m")),
        periodTitle = o.optString("period_title"),
        isCurrentPeriod = o.optBoolean("is_current"),
        summary =
          PeriodSummary(
            income = o.optLong("sum_inc"),
            expense = o.optLong("sum_exp"),
            balance = o.optLong("sum_bal"),
            count = o.optInt("sum_cnt"),
          ),
        totalAssets = o.optLong("total_assets"),
        periodEndAssets = o.optLong("period_end_assets"),
        expCats =
          buildList {
            val arr = o.optJSONArray("exp_cats") ?: JSONArray()
            for (i in 0 until arr.length()) {
              val it = arr.getJSONObject(i)
              add(CategoryBreakdown(it.optString("n"), it.optLong("a")))
            }
          },
        incCats =
          buildList {
            val arr = o.optJSONArray("inc_cats") ?: JSONArray()
            for (i in 0 until arr.length()) {
              val it = arr.getJSONObject(i)
              add(CategoryBreakdown(it.optString("n"), it.optLong("a")))
            }
          },
        monthly =
          buildList {
            val arr = o.optJSONArray("monthly") ?: JSONArray()
            for (i in 0 until arr.length()) {
              val it = arr.getJSONObject(i)
              add(MonthlyPoint(it.optInt("m"), it.optLong("i"), it.optLong("e")))
            }
          },
        yearlyAssets =
          buildList {
            val arr = o.optJSONArray("yearly_assets") ?: JSONArray()
            for (i in 0 until arr.length()) add(if (arr.isNull(i)) null else arr.optLong(i))
          },
        dailyLabels =
          buildList {
            val arr = o.optJSONArray("daily_labels") ?: JSONArray()
            for (i in 0 until arr.length()) add(arr.optString(i))
          },
        dailyIncome =
          buildList {
            val arr = o.optJSONArray("daily_income") ?: JSONArray()
            for (i in 0 until arr.length()) add(arr.optLong(i))
          },
        dailyExpense =
          buildList {
            val arr = o.optJSONArray("daily_expense") ?: JSONArray()
            for (i in 0 until arr.length()) add(arr.optLong(i))
          },
        dailyAssets =
          buildList {
            val arr = o.optJSONArray("daily_assets") ?: JSONArray()
            for (i in 0 until arr.length()) add(if (arr.isNull(i)) null else arr.optLong(i))
          },
        wallets = emptyList(),
        categories = emptyList(),
      )
    }.getOrNull()
  }

  private fun parseYearMonthFromIso(dateIso: String): Pair<Int, Int> {
    val parts = dateIso.split("-")
    val cal = Calendar.getInstance()
    val y = parts.getOrNull(0)?.toIntOrNull() ?: cal.get(Calendar.YEAR)
    val m = parts.getOrNull(1)?.toIntOrNull() ?: (cal.get(Calendar.MONTH) + 1)
    return y to m
  }

  private fun shiftMonth(year: Int, month: Int, delta: Int): Pair<Int, Int> {
    val cal = Calendar.getInstance().apply {
      set(Calendar.YEAR, year)
      set(Calendar.MONTH, month - 1)
      set(Calendar.DAY_OF_MONTH, 1)
      add(Calendar.MONTH, delta)
    }
    return cal.get(Calendar.YEAR) to (cal.get(Calendar.MONTH) + 1)
  }

  private fun daysInMonth(year: Int, month: Int): Int {
    val cal = Calendar.getInstance().apply {
      set(Calendar.YEAR, year)
      set(Calendar.MONTH, month - 1)
      set(Calendar.DAY_OF_MONTH, 1)
    }
    return cal.getActualMaximum(Calendar.DAY_OF_MONTH)
  }

  private fun todayIso(): String = SimpleDateFormat("yyyy-MM-dd", Locale.US).format(Date())

  private fun previousDayIso(iso: String): String {
    return runCatching {
      val sdf = SimpleDateFormat("yyyy-MM-dd", Locale.US)
      val d = sdf.parse(iso) ?: return todayIso()
      val cal = Calendar.getInstance().apply {
        time = d
        add(Calendar.DAY_OF_MONTH, -1)
      }
      sdf.format(cal.time)
    }.getOrDefault(todayIso())
  }

  private fun WalletItem.toEntity(accountKey: String) =
    CachedWalletEntity(
      rowId = "$accountKey:$id",
      accountKey = accountKey,
      walletId = id,
      type = type,
      name = name,
      giftNumber = giftNumber,
      isActive = isActive,
      balance = balance,
    )

  private fun CachedWalletEntity.toModel() =
    WalletItem(
      id = walletId,
      type = type,
      name = name,
      giftNumber = giftNumber,
      isActive = isActive,
      balance = balance,
    )

  private fun CategoryItem.toEntity(accountKey: String) =
    CachedCategoryEntity(
      rowId = "$accountKey:$id",
      accountKey = accountKey,
      categoryId = id,
      type = type,
      name = name,
    )

  private fun CachedCategoryEntity.toModel() =
    CategoryItem(id = categoryId, name = name, type = type)

  private fun TransactionItem.toEntity(accountKey: String, year: Int, month: Int) =
    CachedTransactionEntity(
      rowId = "$accountKey:$id",
      accountKey = accountKey,
      txId = id,
      year = year,
      month = month,
      walletId = walletId,
      categoryId = categoryId,
      date = date,
      type = type,
      amount = amount,
      description = description,
      notes = notes,
      walletName = walletName,
      walletType = walletType,
      categoryName = categoryName,
      postWalletBalance = postWalletBalance,
      isPendingLocal = id < 0,
      isPendingDelete = false,
    )

  private fun CachedTransactionEntity.toModel() =
    TransactionItem(
      id = txId,
      walletId = walletId,
      categoryId = categoryId,
      date = date,
      type = type,
      amount = amount,
      description = description,
      notes = notes,
      walletName = walletName,
      walletType = walletType,
      categoryName = categoryName,
      postWalletBalance = postWalletBalance,
    )
}
