package com.example.ui.components

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.ListAlt
import androidx.compose.material.icons.outlined.AccountBalanceWallet
import androidx.compose.material.icons.outlined.Category
import androidx.compose.material.icons.outlined.Dashboard
import androidx.compose.material.icons.outlined.Notifications
import androidx.compose.material.icons.outlined.ReceiptLong
import androidx.compose.material.icons.outlined.Settings
import androidx.compose.material.icons.rounded.AccountBalanceWallet
import androidx.compose.material.icons.rounded.AccountCircle
import androidx.compose.material.icons.rounded.Category
import androidx.compose.material.icons.rounded.CloudOff
import androidx.compose.material.icons.rounded.CloudSync
import androidx.compose.material.icons.rounded.Dashboard
import androidx.compose.material.icons.rounded.NotificationsActive
import androidx.compose.material.icons.rounded.Refresh
import androidx.compose.material.icons.rounded.Settings
import androidx.compose.material.icons.rounded.Sync
import androidx.compose.material.icons.rounded.SyncProblem
import androidx.compose.material.icons.rounded.WarningAmber
import androidx.compose.material3.Badge
import androidx.compose.material3.BadgedBox
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.NavigationDrawerItem
import androidx.compose.material3.NavigationRail
import androidx.compose.material3.NavigationRailItem
import androidx.compose.material3.PermanentDrawerSheet
import androidx.compose.material3.PermanentNavigationDrawer
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.example.data.model.SessionState
import com.example.ui.viewmodel.MainTab

private data class NavDestination(
  val tab: MainTab,
  val label: String,
  val shortLabel: String,
  val selectedIcon: ImageVector,
  val unselectedIcon: ImageVector,
  val testTag: String,
)

private val PrimaryDestinations =
  listOf(
    NavDestination(
      tab = MainTab.DASHBOARD,
      label = "ダッシュボード",
      shortLabel = "ホーム",
      selectedIcon = Icons.Rounded.Dashboard,
      unselectedIcon = Icons.Outlined.Dashboard,
      testTag = "nav_dashboard",
    ),
    NavDestination(
      tab = MainTab.TRANSACTIONS,
      label = "収支明細",
      shortLabel = "明細",
      selectedIcon = Icons.AutoMirrored.Rounded.ListAlt,
      unselectedIcon = Icons.Outlined.ReceiptLong,
      testTag = "nav_transactions",
    ),
    NavDestination(
      tab = MainTab.WALLETS,
      label = "ウォレット",
      shortLabel = "財布",
      selectedIcon = Icons.Rounded.AccountBalanceWallet,
      unselectedIcon = Icons.Outlined.AccountBalanceWallet,
      testTag = "nav_wallets",
    ),
    NavDestination(
      tab = MainTab.CATEGORIES,
      label = "カテゴリ",
      shortLabel = "分類",
      selectedIcon = Icons.Rounded.Category,
      unselectedIcon = Icons.Outlined.Category,
      testTag = "nav_categories",
    ),
    NavDestination(
      tab = MainTab.SETTINGS,
      label = "設定",
      shortLabel = "設定",
      selectedIcon = Icons.Rounded.Settings,
      unselectedIcon = Icons.Outlined.Settings,
      testTag = "nav_settings",
    ),
  )

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun AdaptiveAppScaffold(
  activeTab: MainTab,
  session: SessionState,
  isBusy: Boolean,
  isOffline: Boolean,
  isSyncing: Boolean,
  pendingSyncCount: Int,
  conflictCount: Int,
  unreadNotificationCount: Int,
  snackbarHostState: SnackbarHostState,
  onSelectTab: (MainTab) -> Unit,
  onRefresh: () -> Unit,
  onOpenNotifications: () -> Unit,
  onOpenConflicts: () -> Unit,
  floatingActionButton: @Composable () -> Unit = {},
  content: @Composable (isWideContent: Boolean) -> Unit,
) {
  val effectiveNavTab =
    if (activeTab == MainTab.WALLET_DETAIL) MainTab.WALLETS else activeTab

  val pageTitle =
    when (activeTab) {
      MainTab.DASHBOARD -> "ダッシュボード"
      MainTab.TRANSACTIONS -> "収支明細"
      MainTab.WALLETS -> "ウォレット管理"
      MainTab.WALLET_DETAIL -> "ウォレット残高推移"
      MainTab.CATEGORIES -> "カテゴリ管理"
      MainTab.SETTINGS -> "設定"
    }

  val show2faWarning =
    activeTab != MainTab.SETTINGS &&
      !isOffline &&
      (session.totpError || (!session.has2fa && !session.hasPasskey))

  val totalAlertCount = unreadNotificationCount + conflictCount

  val topBarActions: @Composable () -> Unit = {
    IconButton(
      onClick = onOpenNotifications,
      modifier = Modifier.testTag("topbar_notifications_button"),
    ) {
      BadgedBox(
        badge = {
          if (totalAlertCount > 0) {
            Badge { Text(if (totalAlertCount > 99) "99+" else totalAlertCount.toString()) }
          }
        }
      ) {
        Icon(
          imageVector =
            if (totalAlertCount > 0) Icons.Rounded.NotificationsActive else Icons.Outlined.Notifications,
          contentDescription = "通知・競合センター",
        )
      }
    }
    IconButton(
      onClick = onRefresh,
      modifier = Modifier.testTag("topbar_refresh_button"),
    ) {
      BadgedBox(
        badge = {
          if (pendingSyncCount > 0) {
            Badge { Text(pendingSyncCount.toString()) }
          }
        }
      ) {
        Icon(
          imageVector =
            if (isSyncing || pendingSyncCount > 0) Icons.Rounded.Sync else Icons.Rounded.Refresh,
          contentDescription = if (pendingSyncCount > 0) "同期して再読み込み" else "再読み込み",
        )
      }
    }
  }

  BoxWithConstraints(modifier = Modifier.fillMaxSize()) {
    val isExpanded = maxWidth >= 840.dp && maxHeight >= 480.dp
    val useRail = !isExpanded && (maxWidth >= 600.dp || maxHeight < 480.dp)
    val isWideContent = maxWidth >= 700.dp

    val bodyBlock: @Composable (Modifier) -> Unit = { bodyModifier ->
      Column(modifier = bodyModifier.fillMaxSize()) {
        if (isBusy || isSyncing) {
          LinearProgressIndicator(modifier = Modifier.fillMaxWidth())
        }
        if (conflictCount > 0 || isOffline || pendingSyncCount > 0) {
          OfflineSyncStatusBanner(
            isOffline = isOffline,
            pendingSyncCount = pendingSyncCount,
            conflictCount = conflictCount,
            onSyncNow = onRefresh,
            onOpenConflicts = onOpenConflicts,
          )
        }
        if (show2faWarning) {
          TwoFactorWarningBanner(
            isBroken = session.totpError,
            onOpenSettings = { onSelectTab(MainTab.SETTINGS) },
          )
        }
        Box(modifier = Modifier.weight(1f).fillMaxWidth()) {
          content(isWideContent)
        }
      }
    }

    if (isExpanded) {
      PermanentNavigationDrawer(
        drawerContent = {
          PermanentDrawerSheet(modifier = Modifier.width(256.dp)) {
            Column(
              modifier = Modifier.fillMaxHeight().statusBarsPadding().navigationBarsPadding().padding(12.dp)
            ) {
              Row(
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(8.dp),
                modifier = Modifier.padding(horizontal = 10.dp, vertical = 8.dp),
              ) {
                Icon(
                  Icons.Rounded.AccountBalanceWallet,
                  contentDescription = null,
                  tint = MaterialTheme.colorScheme.primary,
                )
                Text(
                  text = session.appName.ifBlank { "お小遣い帳" },
                  style = MaterialTheme.typography.titleLarge,
                  fontWeight = FontWeight.Bold,
                )
              }
              if (session.username.isNotBlank()) {
                AccountNamePill(
                  username = session.username,
                  isLarge = true,
                  modifier = Modifier.fillMaxWidth().padding(horizontal = 6.dp, vertical = 6.dp),
                )
              }
              Spacer(Modifier.height(8.dp))
              PrimaryDestinations.forEach { dest ->
                val selected = effectiveNavTab == dest.tab
                NavigationDrawerItem(
                  icon = {
                    Icon(
                      if (selected) dest.selectedIcon else dest.unselectedIcon,
                      contentDescription = dest.label,
                    )
                  },
                  label = { Text(dest.label, maxLines = 1, overflow = TextOverflow.Ellipsis) },
                  selected = selected,
                  onClick = { onSelectTab(dest.tab) },
                  modifier = Modifier.padding(vertical = 2.dp).testTag(dest.testTag),
                )
              }
            }
          }
        }
      ) {
        Scaffold(
          contentWindowInsets = WindowInsets.safeDrawing,
          snackbarHost = { SnackbarHost(snackbarHostState) },
          topBar = {
            TopAppBar(
              title = { Text(pageTitle, maxLines = 1, overflow = TextOverflow.Ellipsis) },
              actions = { topBarActions() },
            )
          },
          floatingActionButton = floatingActionButton,
        ) { innerPadding ->
          bodyBlock(Modifier.padding(innerPadding))
        }
      }
    } else if (useRail) {
      Scaffold(
        contentWindowInsets = WindowInsets.safeDrawing,
        snackbarHost = { SnackbarHost(snackbarHostState) },
        topBar = {
          TopAppBar(
            title = {
              Row(
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(10.dp),
              ) {
                Text(pageTitle, maxLines = 1, overflow = TextOverflow.Ellipsis)
                if (session.username.isNotBlank()) {
                  AccountNamePill(username = session.username, isLarge = false)
                }
              }
            },
            actions = { topBarActions() },
          )
        },
        floatingActionButton = floatingActionButton,
      ) { innerPadding ->
        Row(modifier = Modifier.fillMaxSize().padding(innerPadding)) {
          NavigationRail(windowInsets = WindowInsets(0)) {
            PrimaryDestinations.forEach { dest ->
              val selected = effectiveNavTab == dest.tab
              NavigationRailItem(
                selected = selected,
                onClick = { onSelectTab(dest.tab) },
                icon = {
                  Icon(
                    if (selected) dest.selectedIcon else dest.unselectedIcon,
                    contentDescription = dest.label,
                  )
                },
                label = {
                  Text(dest.shortLabel, maxLines = 1, softWrap = false)
                },
                modifier = Modifier.testTag(dest.testTag),
              )
            }
          }
          bodyBlock(Modifier.weight(1f))
        }
      }
    } else {
      Scaffold(
        contentWindowInsets = WindowInsets.safeDrawing,
        snackbarHost = { SnackbarHost(snackbarHostState) },
        topBar = {
          TopAppBar(
            title = {
              Row(
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(8.dp),
              ) {
                Text(
                  text = pageTitle,
                  maxLines = 1,
                  overflow = TextOverflow.Ellipsis,
                  modifier = Modifier.weight(1f, fill = false),
                )
                if (session.username.isNotBlank()) {
                  AccountNamePill(username = session.username, isLarge = false)
                }
              }
            },
            actions = { topBarActions() },
          )
        },
        bottomBar = {
          NavigationBar {
            PrimaryDestinations.forEach { dest ->
              val selected = effectiveNavTab == dest.tab
              NavigationBarItem(
                selected = selected,
                onClick = { onSelectTab(dest.tab) },
                icon = {
                  Icon(
                    if (selected) dest.selectedIcon else dest.unselectedIcon,
                    contentDescription = dest.label,
                  )
                },
                label = {
                  Text(
                    text = dest.shortLabel,
                    maxLines = 1,
                    softWrap = false,
                    overflow = TextOverflow.Ellipsis,
                  )
                },
                modifier = Modifier.testTag(dest.testTag),
              )
            }
          }
        },
        floatingActionButton = floatingActionButton,
      ) { innerPadding ->
        bodyBlock(Modifier.padding(innerPadding))
      }
    }
  }
}

@Composable
fun AccountNamePill(
  username: String,
  isLarge: Boolean,
  modifier: Modifier = Modifier,
) {
  Surface(
    color = MaterialTheme.colorScheme.secondaryContainer,
    shape = RoundedCornerShape(999.dp),
    modifier = modifier,
  ) {
    Row(
      modifier =
        Modifier.padding(
          horizontal = if (isLarge) 12.dp else 10.dp,
          vertical = if (isLarge) 8.dp else 4.dp,
        ),
      verticalAlignment = Alignment.CenterVertically,
      horizontalArrangement = Arrangement.spacedBy(6.dp),
    ) {
      Icon(
        Icons.Rounded.AccountCircle,
        contentDescription = "ログイン中アカウント",
        modifier = Modifier.size(if (isLarge) 22.dp else 18.dp),
        tint = MaterialTheme.colorScheme.onSecondaryContainer,
      )
      Text(
        text = username,
        style = if (isLarge) MaterialTheme.typography.titleSmall else MaterialTheme.typography.labelLarge,
        fontWeight = FontWeight.SemiBold,
        color = MaterialTheme.colorScheme.onSecondaryContainer,
        maxLines = 1,
        overflow = TextOverflow.Ellipsis,
      )
    }
  }
}

@Composable
private fun OfflineSyncStatusBanner(
  isOffline: Boolean,
  pendingSyncCount: Int,
  conflictCount: Int,
  onSyncNow: () -> Unit,
  onOpenConflicts: () -> Unit,
) {
  val isConflict = conflictCount > 0
  val bg =
    when {
      isConflict -> MaterialTheme.colorScheme.errorContainer.copy(alpha = 0.85f)
      isOffline -> MaterialTheme.colorScheme.surfaceVariant
      else -> MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.65f)
    }
  val fg =
    when {
      isConflict -> MaterialTheme.colorScheme.onErrorContainer
      isOffline -> MaterialTheme.colorScheme.onSurfaceVariant
      else -> MaterialTheme.colorScheme.onPrimaryContainer
    }
  val icon =
    when {
      isConflict -> Icons.Rounded.SyncProblem
      isOffline -> Icons.Rounded.CloudOff
      else -> Icons.Rounded.CloudSync
    }
  val text =
    when {
      isConflict -> "サーバーとの同期競合が ${conflictCount}件 あります。確認してください。"
      isOffline && pendingSyncCount > 0 ->
        "オフライン中（端末キャッシュ表示・未同期の変更 ${pendingSyncCount}件）"
      isOffline -> "オフラインモードで表示中（変更は端末内に保存されます）"
      else -> "未同期の変更が ${pendingSyncCount}件 あります。"
    }

  Surface(
    color = bg,
    shape = RoundedCornerShape(14.dp),
    modifier = Modifier.fillMaxWidth().padding(horizontal = 12.dp, vertical = 4.dp),
  ) {
    Row(
      modifier = Modifier.padding(horizontal = 12.dp, vertical = 6.dp),
      verticalAlignment = Alignment.CenterVertically,
      horizontalArrangement = Arrangement.spacedBy(8.dp),
    ) {
      Icon(icon, contentDescription = null, tint = fg, modifier = Modifier.size(18.dp))
      Text(
        text = text,
        style = MaterialTheme.typography.bodySmall,
        color = fg,
        modifier = Modifier.weight(1f),
      )
      if (isConflict) {
        TextButton(onClick = onOpenConflicts, modifier = Modifier.testTag("banner_resolve_conflict_btn")) {
          Text("確認")
        }
      } else if (!isOffline && pendingSyncCount > 0) {
        TextButton(onClick = onSyncNow, modifier = Modifier.testTag("banner_sync_now_btn")) {
          Text("今すぐ同期")
        }
      }
    }
  }
}

@Composable
private fun TwoFactorWarningBanner(
  isBroken: Boolean,
  onOpenSettings: () -> Unit,
) {
  Surface(
    color = MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.75f),
    modifier = Modifier.fillMaxWidth().padding(horizontal = 12.dp, vertical = 4.dp),
    shape = RoundedCornerShape(14.dp),
  ) {
    Row(
      modifier = Modifier.padding(horizontal = 12.dp, vertical = 6.dp),
      verticalAlignment = Alignment.CenterVertically,
      horizontalArrangement = Arrangement.spacedBy(8.dp),
    ) {
      Icon(
        Icons.Rounded.WarningAmber,
        contentDescription = null,
        tint = MaterialTheme.colorScheme.onTertiaryContainer,
      )
      Text(
        text =
          if (isBroken) "2段階認証データを読み取れませんでした。再設定してください。"
          else "2段階認証が未設定です。設定画面からの有効化をおすすめします。",
        style = MaterialTheme.typography.bodySmall,
        color = MaterialTheme.colorScheme.onTertiaryContainer,
        modifier = Modifier.weight(1f),
      )
      TextButton(onClick = onOpenSettings, modifier = Modifier.testTag("warning_open_settings_btn")) {
        Text("設定")
      }
    }
  }
}
