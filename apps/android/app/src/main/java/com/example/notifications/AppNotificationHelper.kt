package com.example.notifications

import android.Manifest
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import com.example.MainActivity
import com.example.R

object AppNotificationHelper {
  const val CHANNEL_SYNC_CONFLICT = "okodukai_sync_conflicts"
  const val CHANNEL_IC_CARD = "okodukai_ic_sync"
  const val EXTRA_OPEN_NOTIFICATIONS = "extra_open_notifications"

  fun ensureChannels(context: Context) {
    if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
    val mgr = context.getSystemService(Context.NOTIFICATION_SERVICE) as? NotificationManager ?: return

    val conflictChannel =
      NotificationChannel(
        CHANNEL_SYNC_CONFLICT,
        "同期・競合通知",
        NotificationManager.IMPORTANCE_HIGH,
      ).apply {
        description = "オフライン同期時の競合確認や同期結果を通知します。"
      }

    val icChannel =
      NotificationChannel(
        CHANNEL_IC_CARD,
        "交通系IC自動取込",
        NotificationManager.IMPORTANCE_DEFAULT,
      ).apply {
        description = "交通系ICカードの残高・履歴取り込み結果を通知します。"
      }

    mgr.createNotificationChannel(conflictChannel)
    mgr.createNotificationChannel(icChannel)
  }

  fun hasNotificationPermission(context: Context): Boolean {
    return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
      ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) ==
        PackageManager.PERMISSION_GRANTED
    } else {
      NotificationManagerCompat.from(context).areNotificationsEnabled()
    }
  }

  fun postNotification(
    context: Context,
    notificationId: Int,
    channelId: String,
    title: String,
    message: String,
  ) {
    ensureChannels(context)
    if (!hasNotificationPermission(context)) return

    val launchIntent =
      Intent(context, MainActivity::class.java).apply {
        flags = Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP
        putExtra(EXTRA_OPEN_NOTIFICATIONS, true)
      }
    val pi =
      PendingIntent.getActivity(
        context,
        notificationId,
        launchIntent,
        PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
      )

    val notification =
      NotificationCompat.Builder(context, channelId)
        .setSmallIcon(R.drawable.ic_launcher_monochrome)
        .setContentTitle(title)
        .setContentText(message)
        .setStyle(NotificationCompat.BigTextStyle().bigText(message))
        .setAutoCancel(true)
        .setContentIntent(pi)
        .setPriority(
          if (channelId == CHANNEL_SYNC_CONFLICT) NotificationCompat.PRIORITY_HIGH
          else NotificationCompat.PRIORITY_DEFAULT
        )
        .build()

    runCatching {
      NotificationManagerCompat.from(context).notify(notificationId, notification)
    }
  }
}
