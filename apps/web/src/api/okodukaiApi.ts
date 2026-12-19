import type {
  ApiCategoryRaw,
  ApiTransactionRaw,
  ApiWalletRaw,
  Category,
  CategorySlice,
  DailyPoint,
  DashboardAnalytics,
  DashboardApiRaw,
  DeviceSessionItem,
  MonthlyPoint,
  SessionPayload,
  Transaction,
  Wallet,
} from '../types/ledger';

const CONFIGURED_BASE =
  (typeof import.meta !== 'undefined' &&
    (import.meta as { env?: Record<string, string | undefined> }).env?.VITE_OKODUKAI_API_BASE) ||
  '/api/okodukai';

let csrfToken = '';

export function getCsrfToken(): string {
  return csrfToken;
}

export function setCsrfToken(token: unknown): void {
  if (typeof token === 'string' && token !== '') {
    csrfToken = token;
  }
}

function buildActionUrl(
  action: string,
  params?: Record<string, string | number | undefined | null>
): string {
  const origin =
    typeof window !== 'undefined' ? window.location.origin : 'http://localhost:3000';
  const url = new URL(CONFIGURED_BASE, origin);
  if (action) url.searchParams.set('action', action);
  if (params) {
    for (const [k, v] of Object.entries(params)) {
      if (v !== undefined && v !== null && v !== '') {
        url.searchParams.set(k, String(v));
      }
    }
  }
  return url.toString();
}

function extractFilename(cdHeader: string | null, fallback: string): string {
  if (!cdHeader) return fallback;
  const mUtf8 = cdHeader.match(/filename\*=UTF-8''([^;]+)/i);
  if (mUtf8) {
    try {
      return decodeURIComponent(mUtf8[1]);
    } catch {
      // fall through to ascii filename
    }
  }
  const m = cdHeader.match(/filename="([^"]+)"/i) || cdHeader.match(/filename=([^;\s]+)/i);
  return m ? m[1] : fallback;
}

async function triggerBlobDownload(res: Response, fallbackName: string): Promise<string> {
  const blob = await res.blob();
  const fname = extractFilename(res.headers.get('Content-Disposition'), fallbackName);
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = fname;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
  setTimeout(() => URL.revokeObjectURL(url), 1000);
  return fname;
}

export interface ApiResult<T = Record<string, unknown>> {
  status: number;
  downloaded?: boolean;
  filename?: string;
  data: T & {
    ok?: boolean;
    error?: string;
    message?: string;
    auth_state?: string;
    csrf_token?: string;
    session?: SessionPayload;
    require_reauth?: boolean;
    purpose?: string;
    next_route?: string;
    confirm_delete?: number | string;
    reauth_done?: string;
    reauth_challenge?: string;
    totp?: string;
    k?: string;
  };
}

export async function apiGet<T = Record<string, unknown>>(
  action: string,
  params?: Record<string, string | number | undefined | null>
): Promise<ApiResult<T>> {
  try {
    const res = await fetch(buildActionUrl(action, params), {
      method: 'GET',
      credentials: 'include',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
      },
    });
    const data = (await res
      .json()
      .catch(() => ({ ok: false, error: '通信エラーが発生しました。' }))) as ApiResult<T>['data'];
    if (data?.csrf_token) setCsrfToken(data.csrf_token);
    if (data?.session?.csrf_token) setCsrfToken(data.session.csrf_token);
    return { status: res.status, data };
  } catch {
    return {
      status: 0,
      data: { ok: false, error: 'サーバーに接続できませんでした。' } as ApiResult<T>['data'],
    };
  }
}

export async function apiPost<T = Record<string, unknown>>(
  action: string,
  payload?: FormData | Record<string, string | number | boolean | undefined | null>
): Promise<ApiResult<T>> {
  try {
    let body: FormData | URLSearchParams;
    if (payload instanceof FormData) {
      body = payload;
      if (!body.has('csrf_token')) {
        body.append('csrf_token', csrfToken);
      }
    } else {
      body = new URLSearchParams();
      body.set('csrf_token', csrfToken);
      if (payload) {
        for (const [k, v] of Object.entries(payload)) {
          if (v !== undefined && v !== null) {
            body.set(k, String(v));
          }
        }
      }
    }

    const res = await fetch(buildActionUrl(action), {
      method: 'POST',
      credentials: 'include',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': csrfToken,
      },
      body,
    });

    const ct = (res.headers.get('Content-Type') || '').toLowerCase();
    if (ct.includes('text/csv') || ct.includes('application/zip') || ct.includes('text/plain')) {
      if (!res.ok) {
        return {
          status: res.status,
          downloaded: false,
          data: { ok: false, error: 'ダウンロードに失敗しました。' } as ApiResult<T>['data'],
        };
      }
      const fname = await triggerBlobDownload(res, 'download');
      return {
        status: res.status,
        downloaded: true,
        filename: fname,
        data: { ok: true } as ApiResult<T>['data'],
      };
    }

    const data = (await res
      .json()
      .catch(() => ({ ok: false, error: '通信エラーが発生しました。' }))) as ApiResult<T>['data'];
    if (data?.csrf_token) setCsrfToken(data.csrf_token);
    if (data?.session?.csrf_token) setCsrfToken(data.session.csrf_token);
    return { status: res.status, downloaded: false, data };
  } catch {
    return {
      status: 0,
      downloaded: false,
      data: { ok: false, error: 'サーバーに接続できませんでした。' } as ApiResult<T>['data'],
    };
  }
}

export async function apiDownload(
  action: string,
  payload: Record<string, string | number | undefined | null>,
  fallbackName: string
): Promise<{ ok: boolean; filename?: string; error?: string }> {
  try {
    const body = new URLSearchParams();
    body.set('csrf_token', csrfToken);
    for (const [k, v] of Object.entries(payload)) {
      if (v !== undefined && v !== null) body.set(k, String(v));
    }

    const res = await fetch(buildActionUrl(action), {
      method: 'POST',
      credentials: 'include',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': csrfToken,
      },
      body,
    });

    const ct = (res.headers.get('Content-Type') || '').toLowerCase();
    if (ct.includes('application/json')) {
      const data = (await res.json().catch(() => ({}))) as { error?: string };
      return { ok: false, error: data.error || 'ダウンロードに失敗しました。' };
    }
    if (!res.ok) {
      return { ok: false, error: 'ダウンロードに失敗しました。' };
    }
    const fname = await triggerBlobDownload(res, fallbackName);
    return { ok: true, filename: fname };
  } catch {
    return { ok: false, error: 'ダウンロード中に通信エラーが発生しました。' };
  }
}

/* ========== WebAuthn Binary Helpers ========== */

export function bufToBase64(buf: ArrayBuffer | Uint8Array): string {
  const bytes = buf instanceof Uint8Array ? buf : new Uint8Array(buf);
  let bin = '';
  for (let i = 0; i < bytes.length; i++) {
    bin += String.fromCharCode(bytes[i]);
  }
  return btoa(bin);
}

export function base64AnyToArrayBuffer(str: string | null | undefined): ArrayBuffer | null {
  if (!str) return null;
  let b64 = String(str).replace(/-/g, '+').replace(/_/g, '/').replace(/\s+/g, '');
  while (b64.length % 4) b64 += '=';
  try {
    const bin = atob(b64);
    const out = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) {
      out[i] = bin.charCodeAt(i);
    }
    return out.buffer;
  } catch {
    return null;
  }
}

/* ========== Normalization Adapters ========== */

export function mapApiWallet(w: ApiWalletRaw): Wallet {
  const isAct = w.is_active === true || w.is_active === 1 || w.is_active === '1';
  return {
    id: String(w.id),
    name: String(w.name ?? ''),
    type: w.type,
    giftNumber: w.gift_number ? String(w.gift_number) : undefined,
    isActive: isAct,
    createdAt: w.created_at ?? '',
    balance: w.balance !== undefined ? Number(w.balance) : undefined,
  };
}

export function mapApiCategory(c: ApiCategoryRaw): Category {
  return {
    id: String(c.id),
    name: String(c.name ?? ''),
    type: c.type,
  };
}

export function mapApiTransaction(t: ApiTransactionRaw): Transaction {
  return {
    id: String(t.id),
    type: t.type,
    date: String(t.t_date ?? ''),
    amount: Number(t.amount ?? 0),
    walletId: String(t.wallet_id ?? ''),
    categoryId: String(t.category_id ?? ''),
    description: String(t.description ?? ''),
    notes: String(t.notes ?? ''),
    createdAt: t.created_at ?? '',
    walletName: t.wallet_name ? String(t.wallet_name) : undefined,
    walletType: t.wallet_type,
    categoryName: t.cat_name ? String(t.cat_name) : undefined,
    postWalletBalance:
      t.post_wallet_balance !== undefined ? Number(t.post_wallet_balance) : undefined,
  };
}

export function mapDeviceSessions(
  items: Array<{
    id: number | string;
    device_name: string;
    expires_at: string;
    last_used_at?: string | null;
    created_at: string;
  }>
): DeviceSessionItem[] {
  return items.map((s) => ({
    id: String(s.id),
    deviceName: String(s.device_name ?? ''),
    expiresAt: String(s.expires_at ?? ''),
    lastUsedAt: s.last_used_at ?? null,
    createdAt: String(s.created_at ?? ''),
  }));
}

function mapCategorySliceRecord(
  rec: Record<string, number> | undefined,
  total: number
): CategorySlice[] {
  if (!rec) return [];
  const safeTotal = Math.max(1, total);
  return Object.entries(rec).map(([name, amount]) => ({
    name,
    amount: Number(amount),
    percentage: (Number(amount) / safeTotal) * 100,
  }));
}

export function mapDashboardApi(raw: DashboardApiRaw): DashboardAnalytics {
  const income = Number(raw.summary?.income ?? 0);
  const expense = Number(raw.summary?.expense ?? 0);
  const balance = Number(raw.summary?.balance ?? income - expense);
  const count = Number(raw.summary?.count ?? 0);

  const monthlySeries: MonthlyPoint[] = Array.from({ length: 12 }, (_, idx) => {
    const mItem = raw.monthly?.[idx] ?? { income: 0, expense: 0 };
    const assetRaw = raw.yearly_assets?.[idx];
    return {
      month: idx + 1,
      label: `${idx + 1}月`,
      income: Number(mItem.income ?? 0),
      expense: Number(mItem.expense ?? 0),
      assets: assetRaw === null || assetRaw === undefined ? null : Number(assetRaw),
    };
  });

  const dailySeries: DailyPoint[] = (raw.daily_labels ?? []).map((lbl, idx) => {
    const dayNum = idx + 1;
    const iso = `${raw.year}-${String(raw.month).padStart(2, '0')}-${String(dayNum).padStart(2, '0')}`;
    return {
      day: dayNum,
      label: lbl,
      date: iso,
      income: Number(raw.daily_income?.[idx] ?? 0),
      expense: Number(raw.daily_expense?.[idx] ?? 0),
      assets: Number(raw.daily_assets?.[idx] ?? 0),
    };
  });

  return {
    year: raw.year,
    month: raw.month,
    view: raw.view,
    periodTitle: raw.period_title,
    isCurrentPeriod: Boolean(raw.is_current_period),
    summary: { income, expense, balance, count },
    totalAssets: Number(raw.total_assets ?? 0),
    periodEndAssets: Number(raw.period_end_assets ?? 0),
    expCategories: mapCategorySliceRecord(raw.exp_cats, expense),
    incCategories: mapCategorySliceRecord(raw.inc_cats, income),
    monthlySeries,
    dailySeries,
  };
}
