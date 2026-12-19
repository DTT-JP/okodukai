package com.example.data.local

import android.content.Context
import androidx.room.Database
import androidx.room.Room
import androidx.room.RoomDatabase

@Database(
  entities = [
    CachedTransactionEntity::class,
    CachedWalletEntity::class,
    CachedCategoryEntity::class,
    CachedDashboardEntity::class,
    PendingMutationEntity::class,
    AppNotificationEntity::class,
    IcCardLinkEntity::class,
    IcCardHistoryEntity::class,
  ],
  version = 1,
  exportSchema = false,
)
abstract class OkodukaiDatabase : RoomDatabase() {
  abstract fun dao(): OkodukaiDao

  companion object {
    @Volatile private var instance: OkodukaiDatabase? = null

    fun getInstance(context: Context): OkodukaiDatabase {
      return instance
        ?: synchronized(this) {
          instance
            ?: Room.databaseBuilder(
                context.applicationContext,
                OkodukaiDatabase::class.java,
                "okodukai_local.db",
              )
              .fallbackToDestructiveMigration(dropAllTables = true)
              .build()
              .also { instance = it }
        }
    }
  }
}
