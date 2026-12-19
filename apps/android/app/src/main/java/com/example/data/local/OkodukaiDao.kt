package com.example.data.local

import androidx.room.Dao
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.Query
import kotlinx.coroutines.flow.Flow

@Dao
interface OkodukaiDao {

  // ===== Transactions =====

  @Query("SELECT * FROM cached_transactions WHERE accountKey = :accountKey AND year = :year AND month = :month AND isPendingDelete = 0 ORDER BY date DESC, txId DESC")
  suspend fun getMonthTransactions(accountKey: String, year: Int, month: Int): List<CachedTransactionEntity>

  @Query("SELECT * FROM cached_transactions WHERE accountKey = :accountKey AND walletId = :walletId AND isPendingDelete = 0 ORDER BY date DESC, txId DESC")
  suspend fun getWalletTransactions(accountKey: String, walletId: Int): List<CachedTransactionEntity>

  @Query("SELECT * FROM cached_transactions WHERE accountKey = :accountKey AND year = :year AND isPendingDelete = 0 ORDER BY date ASC")
  suspend fun getYearTransactions(accountKey: String, year: Int): List<CachedTransactionEntity>

  @Query("SELECT * FROM cached_transactions WHERE rowId = :rowId LIMIT 1")
  suspend fun getTransactionByRowId(rowId: String): CachedTransactionEntity?

  @Query("SELECT MIN(txId) FROM cached_transactions WHERE accountKey = :accountKey")
  suspend fun getMinTxId(accountKey: String): Int?

  @Insert(onConflict = OnConflictStrategy.REPLACE)
  suspend fun upsertTransactions(items: List<CachedTransactionEntity>)

  @Insert(onConflict = OnConflictStrategy.REPLACE)
  suspend fun upsertTransaction(item: CachedTransactionEntity)

  @Query("DELETE FROM cached_transactions WHERE accountKey = :accountKey AND year = :year AND month = :month AND isPendingLocal = 0 AND isPendingDelete = 0")
  suspend fun clearSyncedMonthTransactions(accountKey: String, year: Int, month: Int)

  @Query("DELETE FROM cached_transactions WHERE rowId = :rowId")
  suspend fun deleteTransactionByRowId(rowId: String)

  @Query("DELETE FROM cached_transactions WHERE accountKey = :accountKey")
  suspend fun clearAllTransactionsForAccount(accountKey: String)

  // ===== Wallets =====

  @Query("SELECT * FROM cached_wallets WHERE accountKey = :accountKey ORDER BY walletId ASC")
  suspend fun getWallets(accountKey: String): List<CachedWalletEntity>

  @Query("SELECT * FROM cached_wallets WHERE accountKey = :accountKey AND walletId = :walletId LIMIT 1")
  suspend fun getWallet(accountKey: String, walletId: Int): CachedWalletEntity?

  @Query("SELECT MIN(walletId) FROM cached_wallets WHERE accountKey = :accountKey")
  suspend fun getMinWalletId(accountKey: String): Int?

  @Insert(onConflict = OnConflictStrategy.REPLACE)
  suspend fun upsertWallets(items: List<CachedWalletEntity>)

  @Insert(onConflict = OnConflictStrategy.REPLACE)
  suspend fun upsertWallet(item: CachedWalletEntity)

  @Query("DELETE FROM cached_wallets WHERE accountKey = :accountKey AND walletId > 0")
  suspend fun clearServerWallets(accountKey: String)

  @Query("DELETE FROM cached_wallets WHERE rowId = :rowId")
  suspend fun deleteWalletByRowId(rowId: String)

  @Query("UPDATE cached_wallets SET balance = balance + :delta WHERE accountKey = :accountKey AND walletId = :walletId")
  suspend fun adjustWalletBalance(accountKey: String, walletId: Int, delta: Long)

  // ===== Categories =====

  @Query("SELECT * FROM cached_categories WHERE accountKey = :accountKey ORDER BY type ASC, categoryId ASC")
  suspend fun getCategories(accountKey: String): List<CachedCategoryEntity>

  @Query("SELECT MIN(categoryId) FROM cached_categories WHERE accountKey = :accountKey")
  suspend fun getMinCategoryId(accountKey: String): Int?

  @Insert(onConflict = OnConflictStrategy.REPLACE)
  suspend fun upsertCategories(items: List<CachedCategoryEntity>)

  @Insert(onConflict = OnConflictStrategy.REPLACE)
  suspend fun upsertCategory(item: CachedCategoryEntity)

  @Query("DELETE FROM cached_categories WHERE accountKey = :accountKey AND categoryId > 0")
  suspend fun clearServerCategories(accountKey: String)

  @Query("DELETE FROM cached_categories WHERE rowId = :rowId")
  suspend fun deleteCategoryByRowId(rowId: String)

  // ===== Dashboards =====

  @Query("SELECT * FROM cached_dashboards WHERE rowId = :rowId LIMIT 1")
  suspend fun getDashboard(rowId: String): CachedDashboardEntity?

  @Insert(onConflict = OnConflictStrategy.REPLACE)
  suspend fun upsertDashboard(entity: CachedDashboardEntity)

  @Query("DELETE FROM cached_dashboards WHERE accountKey = :accountKey")
  suspend fun clearDashboardsForAccount(accountKey: String)

  // ===== Pending Mutations & Conflicts =====

  @Query("SELECT * FROM pending_mutations WHERE accountKey = :accountKey ORDER BY createdAtMillis ASC, id ASC")
  suspend fun getAllMutations(accountKey: String): List<PendingMutationEntity>

  @Query("SELECT * FROM pending_mutations WHERE accountKey = :accountKey AND status = 'PENDING' ORDER BY createdAtMillis ASC, id ASC")
  suspend fun getPendingMutations(accountKey: String): List<PendingMutationEntity>

  @Query("SELECT * FROM pending_mutations WHERE id = :id LIMIT 1")
  suspend fun getMutationById(id: Long): PendingMutationEntity?

  @Query("SELECT COUNT(*) FROM pending_mutations WHERE accountKey = :accountKey AND status = 'PENDING'")
  fun observePendingCount(accountKey: String): Flow<Int>

  @Query("SELECT COUNT(*) FROM pending_mutations WHERE accountKey = :accountKey AND status = 'CONFLICT'")
  fun observeConflictCount(accountKey: String): Flow<Int>

  @Query("SELECT * FROM pending_mutations WHERE accountKey = :accountKey AND status = 'CONFLICT' ORDER BY createdAtMillis DESC")
  fun observeConflicts(accountKey: String): Flow<List<PendingMutationEntity>>

  @Insert(onConflict = OnConflictStrategy.REPLACE)
  suspend fun insertMutation(entity: PendingMutationEntity): Long

  @Query("DELETE FROM pending_mutations WHERE id = :id")
  suspend fun deleteMutation(id: Long)

  @Query("DELETE FROM pending_mutations WHERE accountKey = :accountKey")
  suspend fun clearMutationsForAccount(accountKey: String)

  // ===== Notifications =====

  @Query("SELECT * FROM app_notifications WHERE accountKey = :accountKey ORDER BY createdAtMillis DESC, id DESC LIMIT 100")
  fun observeNotifications(accountKey: String): Flow<List<AppNotificationEntity>>

  @Query("SELECT COUNT(*) FROM app_notifications WHERE accountKey = :accountKey AND isRead = 0")
  fun observeUnreadNotificationCount(accountKey: String): Flow<Int>

  @Insert(onConflict = OnConflictStrategy.REPLACE)
  suspend fun insertNotification(entity: AppNotificationEntity): Long

  @Query("UPDATE app_notifications SET isRead = 1 WHERE id = :id")
  suspend fun markNotificationRead(id: Long)

  @Query("UPDATE app_notifications SET isRead = 1 WHERE relatedMutationId = :mutationId")
  suspend fun markNotificationsReadForMutation(mutationId: Long)

  @Query("UPDATE app_notifications SET isRead = 1 WHERE accountKey = :accountKey")
  suspend fun markAllNotificationsRead(accountKey: String)

  @Query("DELETE FROM app_notifications WHERE accountKey = :accountKey")
  suspend fun clearNotifications(accountKey: String)

  // ===== IC Card Links & History =====

  @Query("SELECT * FROM ic_card_links WHERE accountKey = :accountKey ORDER BY linkedAtMillis DESC")
  fun observeIcLinks(accountKey: String): Flow<List<IcCardLinkEntity>>

  @Query("SELECT * FROM ic_card_links WHERE accountKey = :accountKey")
  suspend fun getIcLinks(accountKey: String): List<IcCardLinkEntity>

  @Query("SELECT * FROM ic_card_links WHERE accountKey = :accountKey AND idmHex = :idmHex LIMIT 1")
  suspend fun getIcLinkByIdm(accountKey: String, idmHex: String): IcCardLinkEntity?

  @Query("SELECT * FROM ic_card_links WHERE accountKey = :accountKey AND walletId = :walletId LIMIT 1")
  suspend fun getIcLinkByWallet(accountKey: String, walletId: Int): IcCardLinkEntity?

  @Insert(onConflict = OnConflictStrategy.REPLACE)
  suspend fun upsertIcLink(entity: IcCardLinkEntity)

  @Query("DELETE FROM ic_card_links WHERE accountKey = :accountKey AND walletId = :walletId")
  suspend fun unlinkIcByWallet(accountKey: String, walletId: Int)

  @Query("DELETE FROM ic_card_links WHERE accountKey = :accountKey AND idmHex = :idmHex")
  suspend fun unlinkIcByIdm(accountKey: String, idmHex: String)

  @Query("SELECT EXISTS(SELECT 1 FROM ic_card_history WHERE accountKey = :accountKey AND entryKey = :entryKey)")
  suspend fun hasIcHistoryEntry(accountKey: String, entryKey: String): Boolean

  @Insert(onConflict = OnConflictStrategy.IGNORE)
  suspend fun insertIcHistoryEntries(entries: List<IcCardHistoryEntity>)

  @Query("DELETE FROM ic_card_history WHERE accountKey = :accountKey AND idmHex = :idmHex")
  suspend fun clearIcHistoryForCard(accountKey: String, idmHex: String)
}
