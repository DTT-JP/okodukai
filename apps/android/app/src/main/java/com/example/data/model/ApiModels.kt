package com.example.data.model

data class FlashMessage(
  val type: String,
  val message: String,
)

data class TwoFactorInfo(
  val hasPasskey: Boolean,
  val hasTotp: Boolean,
  val passkeyIds: List<String> = emptyList(),
)

data class SessionState(
  val appName: String = "お小遣い帳",
  val appVersion: String = "",
  val csrfToken: String = "",
  val theme: String = "system",
  val authState: String = "login",
  val flash: FlashMessage? = null,
  val username: String = "",
  val userId: Int = 0,
  val has2fa: Boolean = false,
  val totpError: Boolean = false,
  val hasPasskey: Boolean = false,
  val passkeyIds: List<String> = emptyList(),
  val reauthChallenge: String = "",
  val login2faChallenge: String = "",
  val rpId: String = "",
  val requireUv: Boolean = false,
  val loginTf: TwoFactorInfo? = null,
  val pendingUsername: String = "",
)

data class YearMonthRef(
  val year: Int,
  val month: Int,
)

data class PeriodSummary(
  val income: Long = 0,
  val expense: Long = 0,
  val balance: Long = 0,
  val count: Int = 0,
)

data class CategoryBreakdown(
  val name: String,
  val amount: Long,
)

data class MonthlyPoint(
  val monthIndex: Int,
  val income: Long,
  val expense: Long,
)

data class WalletItem(
  val id: Int,
  val type: String,
  val name: String,
  val giftNumber: String?,
  val isActive: Boolean,
  val balance: Long = 0,
)

data class CategoryItem(
  val id: Int,
  val name: String,
  val type: String,
)

data class TransactionItem(
  val id: Int,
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
  val postWalletBalance: Long? = null,
  val isPendingLocal: Boolean = false,
)

data class DashboardData(
  val year: Int,
  val month: Int,
  val view: String,
  val today: String,
  val prev: YearMonthRef,
  val next: YearMonthRef,
  val periodTitle: String,
  val isCurrentPeriod: Boolean,
  val summary: PeriodSummary,
  val totalAssets: Long,
  val periodEndAssets: Long,
  val expCats: List<CategoryBreakdown>,
  val incCats: List<CategoryBreakdown>,
  val monthly: List<MonthlyPoint>,
  val yearlyAssets: List<Long?>,
  val dailyLabels: List<String>,
  val dailyIncome: List<Long>,
  val dailyExpense: List<Long>,
  val dailyAssets: List<Long?>,
  val wallets: List<WalletItem>,
  val categories: List<CategoryItem>,
)

data class TransactionsPageData(
  val year: Int,
  val month: Int,
  val today: String,
  val prev: YearMonthRef,
  val next: YearMonthRef,
  val summary: PeriodSummary,
  val transactions: List<TransactionItem>,
  val wallets: List<WalletItem>,
  val allWallets: List<WalletItem>,
  val categories: List<CategoryItem>,
)

data class WalletsPageData(
  val wallets: List<WalletItem>,
  val has2fa: Boolean,
  val hasPasskey: Boolean,
  val showDeleteConfirm: Boolean,
  val confirmDeleteId: Int,
  val deleteWalletName: String,
)

data class WalletDetailData(
  val wallets: List<WalletItem>,
  val wallet: WalletItem?,
  val walletId: Int,
  val currentBalance: Long,
  val transactions: List<TransactionItem>,
)

data class PasskeyInfo(
  val id: Int,
  val deviceName: String,
  val createdAt: String,
  val lastUsedAt: String?,
)

data class TrustedDeviceInfo(
  val id: Int,
  val deviceName: String,
  val createdAt: String,
  val lastUsedAt: String?,
  val expiresAt: String,
)

data class DeviceSessionInfo(
  val id: Int,
  val deviceName: String,
  val expiresAt: String,
  val lastUsedAt: String?,
  val createdAt: String,
)

data class SettingsData(
  val username: String,
  val userId: Int,
  val userIdBytes: List<Int> = emptyList(),
  val appVersion: String,
  val theme: String,
  val has2fa: Boolean,
  val totpBroken: Boolean,
  val hasPasskey: Boolean,
  val hasAny2fa: Boolean,
  val passkeys: List<PasskeyInfo>,
  val trustedDevices: List<TrustedDeviceInfo>,
  val trustedDeviceEnabled: Boolean,
  val wallets: List<WalletItem>,
  val walletReadError: Boolean,
  val pkRegisterChallenge: String = "",
  val rpId: String = "",
  val requireUv: Boolean = false,
  val showBackup: Boolean,
  val backupCodes: List<String>,
  val totpSetup: Boolean,
  val totpSecret: String,
  val totpUri: String,
  val totpIssuer: String,
  val reauthDone: String,
  val backupPw: String,
  val importReady: Boolean,
  val importTmpName: String,
  val reauthValidImport: Boolean,
  val reauthValidDeleteAll: Boolean,
  val reauthValidPasswordChange: Boolean,
  val settingsIntent: String,
  val settingsIntentData: Int,
)

data class IssuedDeviceSession(
  val deviceSessionId: Int,
  val deviceName: String,
  val deviceToken: String,
  val encKey: String,
  val expiresAt: String,
)

data class ResumedDeviceSession(
  val deviceSessionId: Int,
  val deviceToken: String,
  val expiresAt: String,
  val session: SessionState,
)

data class DownloadPayload(
  val filename: String,
  val mimeType: String,
  val bytes: ByteArray,
)

data class ReauthSuccessResult(
  val purpose: String = "",
  val nextRoute: String = "",
  val reauthDone: String = "",
  val confirmDeleteWalletId: Int = 0,
  val download: DownloadPayload? = null,
)

sealed class ApiResult<out T> {
  data class Success<T>(val data: T) : ApiResult<T>()

  data class Error(
    val message: String,
    val statusCode: Int = 0,
    val requireReauth: Boolean = false,
    val reauthPurpose: String = "",
    val authState: String = "",
    val confirmDeleteWalletId: Int = 0,
    val updatedChallenge: String = "",
  ) : ApiResult<Nothing>()
}
