export type TxType = 'income' | 'expense';
export type WalletType = 'cash' | 'prepaid' | 'gift';
export type ThemeMode = 'system' | 'light' | 'dark';
export type DashboardViewMode = 'monthly' | 'yearly';
export type AuthState = 'login' | '2fa' | 'migrate' | 'authenticated';

export type AppPage =
  | 'dashboard'
  | 'transactions'
  | 'wallets'
  | 'wallet_detail'
  | 'categories'
  | 'settings'
  | 'login'
  | 'register'
  | 'login_migrate';

export interface FlashMessage {
  kind: 'success' | 'error';
  text: string;
}

export interface Wallet {
  id: string;
  name: string;
  type: WalletType;
  giftNumber?: string;
  isActive: boolean;
  createdAt: string;
  balance?: number;
}

export interface Category {
  id: string;
  name: string;
  type: TxType;
}

export interface Transaction {
  id: string;
  type: TxType;
  date: string; // YYYY-MM-DD
  amount: number;
  walletId: string;
  categoryId: string;
  description: string;
  notes: string;
  createdAt: string;
  walletName?: string;
  walletType?: WalletType;
  categoryName?: string;
  postWalletBalance?: number;
}

export interface PasskeyDevice {
  id: string;
  deviceName: string;
  createdAt: string;
  lastUsedAt?: string | null;
}

export interface TrustedDevice {
  id: string;
  deviceName: string;
  createdAt: string;
  lastUsedAt?: string | null;
  expiresAt: string;
}

export interface DeviceSessionItem {
  id: string;
  deviceName: string;
  expiresAt: string;
  lastUsedAt?: string | null;
  createdAt: string;
}

export interface SecurityState {
  username: string;
  totpEnabled: boolean;
  totpSecret: string;
  backupCodes: string[];
  trustedDeviceEnabled: boolean;
  passkeys: PasskeyDevice[];
  trustedDevices: TrustedDevice[];
}

export interface PeriodSummary {
  income: number;
  expense: number;
  balance: number;
  count: number;
}

export interface CategorySlice {
  name: string;
  amount: number;
  percentage: number;
}

export interface MonthlyPoint {
  month: number;
  label: string;
  income: number;
  expense: number;
  assets: number | null;
}

export interface DailyPoint {
  day: number;
  label: string;
  date: string;
  income: number;
  expense: number;
  assets: number;
}

export interface DashboardAnalytics {
  year: number;
  month: number;
  view: DashboardViewMode;
  periodTitle: string;
  isCurrentPeriod: boolean;
  summary: PeriodSummary;
  totalAssets: number;
  periodEndAssets: number;
  expCategories: CategorySlice[];
  incCategories: CategorySlice[];
  monthlySeries: MonthlyPoint[];
  dailySeries: DailyPoint[];
}

export interface WalletHistoryEntry extends Transaction {
  categoryName: string;
  postBalance: number;
}

/* ========== Live api.dttjp.com/okodukai/v1 Payloads ========== */

export interface LoginTwoFactorInfo {
  has_passkey: boolean;
  has_totp: boolean;
  passkey_ids: string[];
}

export interface SessionPayload {
  ok: boolean;
  app_name?: string;
  app_version?: string;
  api_version?: string;
  api_legacy_versions?: string[];
  csrf_token: string;
  theme: ThemeMode;
  auth_state: AuthState;
  flash?: { type?: string; message?: string } | null;
  username: string;
  user_id: number;
  has_2fa: boolean;
  totp_error?: boolean;
  has_passkey: boolean;
  passkey_ids: string[];
  reauth_challenge: string | null;
  rp_id: string;
  require_uv: boolean;
  login_tf?: LoginTwoFactorInfo;
  login2fa_challenge?: string | null;
  pending_username?: string;
}

export interface ApiWalletRaw {
  id: number | string;
  type: WalletType;
  name: string;
  gift_number?: string | null;
  is_active: number | boolean | string;
  balance?: number | string;
  created_at?: string;
}

export interface ApiCategoryRaw {
  id: number | string;
  name: string;
  type: TxType;
}

export interface ApiTransactionRaw {
  id: number | string;
  t_date: string;
  type: TxType;
  amount: number | string;
  wallet_id: number | string;
  wallet_name?: string;
  wallet_type?: WalletType;
  category_id: number | string;
  cat_name?: string;
  description?: string | null;
  notes?: string | null;
  post_wallet_balance?: number | string;
  created_at?: string;
}

export interface DashboardApiRaw {
  ok: boolean;
  year: number;
  month: number;
  view: DashboardViewMode;
  today: string;
  prev: { year: number; month: number };
  next: { year: number; month: number };
  period_title: string;
  is_current_period: boolean;
  summary: {
    income: number;
    expense: number;
    balance: number;
    by_category?: Record<string, number>;
    by_inc_category?: Record<string, number>;
    count: number;
  };
  total_assets: number;
  period_end_assets: number;
  exp_cats: Record<string, number>;
  inc_cats: Record<string, number>;
  monthly: Array<{ income: number; expense: number }>;
  yearly_assets: Array<number | null>;
  daily_labels: string[];
  daily_income: number[];
  daily_expense: number[];
  daily_assets: number[];
  wallets: ApiWalletRaw[];
  categories: ApiCategoryRaw[];
  error?: string;
}

export interface SettingsApiRaw {
  ok: boolean;
  username: string;
  user_id: number;
  user_id_bytes: number[];
  app_version: string;
  api_version?: string;
  api_legacy_versions?: string[];
  theme: ThemeMode;
  has_2fa: boolean;
  totp_broken: boolean;
  has_passkey: boolean;
  has_any_2fa: boolean;
  passkeys: Array<{
    id: number | string;
    device_name: string;
    created_at: string;
    last_used_at?: string | null;
  }>;
  trusted_devices: Array<{
    id: number | string;
    device_name: string;
    created_at: string;
    last_used_at?: string | null;
    expires_at: string;
  }>;
  trusted_device_enabled: boolean;
  wallets: ApiWalletRaw[];
  wallet_read_error: boolean;
  pk_register_challenge: string;
  rp_id: string;
  require_uv: boolean;
  show_backup: boolean;
  backup_codes: string[];
  totp_setup: boolean;
  totp_secret: string;
  totp_uri: string;
  totp_issuer: string;
  reauth_done: string;
  backup_pw: string;
  import_ready: boolean;
  import_tmp_name: string;
  reauth_valid_import: boolean;
  reauth_valid_delete_all: boolean;
  reauth_valid_password_change: boolean;
  settings_intent: string;
  settings_intent_data: number;
  error?: string;
}

export type ReauthPurpose =
  | 'backup_wallet'
  | 'backup_period'
  | 'backup_full'
  | 'import'
  | 'delete_wallet'
  | 'delete_all'
  | 'password_change'
  | 'settings_change';

export interface ReauthRequest {
  purpose: ReauthPurpose;
  title: string;
  description: string;
  extra?: string;
  exportWalletId?: string;
  exportPeriodFrom?: string;
  exportPeriodTo?: string;
}
