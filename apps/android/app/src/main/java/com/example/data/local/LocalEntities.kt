package com.example.data.local

import androidx.room.Entity
import androidx.room.Index
import androidx.room.PrimaryKey

@Entity(
  tableName = "cached_transactions",
  indices = [Index("accountKey"), Index(value = ["accountKey", "year", "month"])],
)
data class CachedTransactionEntity(
  @PrimaryKey val rowId: String, // "$accountKey:$txId"
  val accountKey: String,
  val txId: Int, // positive = server ID, negative = local offline pending ID
  val year: Int,
  val month: Int,
  val walletId: Int,
  val categoryId: Int,
  val date: String,
  val type: String,
  val amount: Long,
  val description: String,
  val notes: String,
  val walletName: String,
  val walletType: String,
  val categoryName: String,
  val postWalletBalance: Long?,
  val isPendingLocal: Boolean = false,
  val isPendingDelete: Boolean = false,
  val updatedAtMillis: Long = System.currentTimeMillis(),
)

@Entity(
  tableName = "cached_wallets",
  indices = [Index("accountKey")],
)
data class CachedWalletEntity(
  @PrimaryKey val rowId: String, // "$accountKey:$walletId"
  val accountKey: String,
  val walletId: Int,
  val type: String,
  val name: String,
  val giftNumber: String?,
  val isActive: Boolean,
  val balance: Long,
)

@Entity(
  tableName = "cached_categories",
  indices = [Index("accountKey")],
)
data class CachedCategoryEntity(
  @PrimaryKey val rowId: String, // "$accountKey:$categoryId"
  val accountKey: String,
  val categoryId: Int,
  val type: String,
  val name: String,
)

@Entity(
  tableName = "cached_dashboards",
  indices = [Index("accountKey")],
)
data class CachedDashboardEntity(
  @PrimaryKey val rowId: String, // "$accountKey:$view:$year:$month"
  val accountKey: String,
  val view: String,
  val year: Int,
  val month: Int,
  val payloadJson: String,
  val cachedAtMillis: Long,
)

@Entity(
  tableName = "pending_mutations",
  indices = [Index("accountKey"), Index("status")],
)
data class PendingMutationEntity(
  @PrimaryKey(autoGenerate = true) val id: Long = 0,
  val accountKey: String,
  val entityType: String, // "transaction" | "wallet" | "category"
  val action: String, // "add" | "edit" | "delete"
  val targetId: Int,
  val payloadJson: String,
  val baseSnapshotJson: String = "",
  val status: String = "PENDING", // "PENDING" | "CONFLICT"
  val conflictReason: String = "",
  val serverSnapshotJson: String = "",
  val createdAtMillis: Long = System.currentTimeMillis(),
)

@Entity(
  tableName = "app_notifications",
  indices = [Index("accountKey"), Index("isRead")],
)
data class AppNotificationEntity(
  @PrimaryKey(autoGenerate = true) val id: Long = 0,
  val accountKey: String,
  val kind: String, // "CONFLICT" | "SYNC_OK" | "IC_IMPORT" | "INFO"
  val title: String,
  val message: String,
  val relatedMutationId: Long? = null,
  val isRead: Boolean = false,
  val createdAtMillis: Long = System.currentTimeMillis(),
)

@Entity(
  tableName = "ic_card_links",
  indices = [Index("accountKey"), Index(value = ["accountKey", "walletId"])],
)
data class IcCardLinkEntity(
  @PrimaryKey val rowId: String, // "$accountKey:$idmHex"
  val accountKey: String,
  val idmHex: String,
  val walletId: Int,
  val cardLabel: String,
  val expenseCategoryId: Int,
  val incomeCategoryId: Int,
  val minDateIso: String? = null,
  val lastKnownBalance: Long = 0L,
  val linkedAtMillis: Long = System.currentTimeMillis(),
  val lastSyncedAtMillis: Long = 0L,
)

@Entity(
  tableName = "ic_card_history",
  indices = [Index("accountKey"), Index(value = ["accountKey", "idmHex"])],
)
data class IcCardHistoryEntity(
  @PrimaryKey val rowId: String, // "$accountKey:$entryKey"
  val accountKey: String,
  val idmHex: String,
  val entryKey: String,
  val txId: Int = 0,
  val createdAtMillis: Long = System.currentTimeMillis(),
)
