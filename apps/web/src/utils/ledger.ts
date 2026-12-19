import type {
  Category,
  CategorySlice,
  DailyPoint,
  DashboardAnalytics,
  DashboardViewMode,
  MonthlyPoint,
  PeriodSummary,
  Transaction,
  TxType,
  Wallet,
  WalletHistoryEntry,
  WalletType,
} from '../types/ledger';

export function formatYen(amount: number): string {
  return `${Math.round(amount).toLocaleString('ja-JP')}円`;
}

export function formatSignedYen(amount: number): string {
  const prefix = amount > 0 ? '+' : amount < 0 ? '-' : '';
  return `${prefix}${Math.abs(Math.round(amount)).toLocaleString('ja-JP')}円`;
}

export function formatAxisYen(v: number): string {
  if (v === 0) return '0';
  const av = Math.abs(v);
  let s = '';
  if (av >= 100_000_000) {
    s = `${Math.floor(av / 100_000_000)}億円`;
  } else if (av >= 10_000) {
    const num = (av / 10_000).toFixed(av % 10_000 === 0 ? 0 : 1).replace(/\.0$/, '');
    s = `${num}万円`;
  } else if (av >= 1_000) {
    s = `${Math.floor(av / 1_000)}千円`;
  } else {
    s = `${av}円`;
  }
  return v < 0 ? `-${s}` : s;
}

export function formatDateSlash(isoDate: string): string {
  if (!isoDate) return '';
  return isoDate.slice(0, 10).replace(/-/g, '/');
}

export function formatDateDow(isoDate: string): string {
  if (!isoDate) return '';
  const parts = isoDate.slice(0, 10).split('-').map(Number);
  if (parts.length !== 3 || parts.some(Number.isNaN)) return isoDate;
  const d = new Date(parts[0], parts[1] - 1, parts[2]);
  const dows = ['日', '月', '火', '水', '木', '金', '土'];
  const mm = String(parts[1]).padStart(2, '0');
  const dd = String(parts[2]).padStart(2, '0');
  return `${parts[0]}/${mm}/${dd} (${dows[d.getDay()]})`;
}

export function formatDateJp(isoDate: string): string {
  if (!isoDate) return '';
  const [y, m, d] = isoDate.slice(0, 10).split('-').map(Number);
  if (!y || !m || !d) return isoDate;
  return `${y}年${m}月${d}日`;
}

export function todayIso(now: Date = new Date()): string {
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

export function shiftYearMonth(
  year: number,
  month: number,
  deltaMonths: number
): { year: number; month: number } {
  const d = new Date(year, month - 1 + deltaMonths, 1);
  return { year: d.getFullYear(), month: d.getMonth() + 1 };
}

export function walletTypeLabel(type: WalletType): string {
  switch (type) {
    case 'cash':
      return '現金';
    case 'prepaid':
      return 'プリペイド';
    case 'gift':
      return 'ギフト';
  }
}

export function computeWalletBalances(
  wallets: Wallet[],
  transactions: Transaction[]
): Record<string, number> {
  const balances: Record<string, number> = {};
  for (const w of wallets) {
    balances[w.id] = 0;
  }
  for (const tx of transactions) {
    if (balances[tx.walletId] === undefined) {
      balances[tx.walletId] = 0;
    }
    balances[tx.walletId] += tx.type === 'income' ? tx.amount : -tx.amount;
  }
  return balances;
}

export function computePeriodSummary(transactions: Transaction[]): PeriodSummary {
  let income = 0;
  let expense = 0;
  for (const tx of transactions) {
    if (tx.type === 'income') income += tx.amount;
    else expense += tx.amount;
  }
  return {
    income,
    expense,
    balance: income - expense,
    count: transactions.length,
  };
}

export function filterTransactionsByMonth(
  transactions: Transaction[],
  year: number,
  month: number
): Transaction[] {
  const prefix = `${year}-${String(month).padStart(2, '0')}`;
  return transactions
    .filter((t) => t.date.startsWith(prefix))
    .sort((a, b) => {
      if (a.date !== b.date) return b.date.localeCompare(a.date);
      return b.createdAt.localeCompare(a.createdAt);
    });
}

export function filterTransactionsByYear(
  transactions: Transaction[],
  year: number
): Transaction[] {
  const prefix = `${year}-`;
  return transactions
    .filter((t) => t.date.startsWith(prefix))
    .sort((a, b) => {
      if (a.date !== b.date) return b.date.localeCompare(a.date);
      return b.createdAt.localeCompare(a.createdAt);
    });
}

function buildCategorySlices(
  transactions: Transaction[],
  type: TxType,
  categoryMap: Map<string, Category>
): CategorySlice[] {
  const sums = new Map<string, number>();
  let total = 0;
  for (const tx of transactions) {
    if (tx.type !== type) continue;
    const catName = categoryMap.get(tx.categoryId)?.name ?? '未分類';
    sums.set(catName, (sums.get(catName) ?? 0) + tx.amount);
    total += tx.amount;
  }
  const safeTotal = Math.max(1, total);
  return Array.from(sums.entries())
    .sort((a, b) => b[1] - a[1])
    .map(([name, amount]) => ({
      name,
      amount,
      percentage: (amount / safeTotal) * 100,
    }));
}

function computeAssetsUpToDate(
  transactions: Transaction[],
  endIsoDate: string
): number {
  let total = 0;
  for (const tx of transactions) {
    if (tx.date <= endIsoDate) {
      total += tx.type === 'income' ? tx.amount : -tx.amount;
    }
  }
  return total;
}

export function computeDashboardAnalytics(
  transactions: Transaction[],
  categories: Category[],
  view: DashboardViewMode,
  year: number,
  month: number,
  referenceToday: string = todayIso()
): DashboardAnalytics {
  const catMap = new Map(categories.map((c) => [c.id, c]));
  const [refYear, refMonth] = referenceToday.slice(0, 7).split('-').map(Number);

  const periodTxs =
    view === 'monthly'
      ? filterTransactionsByMonth(transactions, year, month)
      : filterTransactionsByYear(transactions, year);

  const summary = computePeriodSummary(periodTxs);

  const totalAssets = transactions.reduce(
    (acc, t) => acc + (t.type === 'income' ? t.amount : -t.amount),
    0
  );

  const lastDayOfMonth = new Date(year, month, 0).getDate();
  const periodEndIso =
    view === 'monthly'
      ? `${year}-${String(month).padStart(2, '0')}-${String(lastDayOfMonth).padStart(2, '0')}`
      : `${year}-12-31`;

  const periodEndAssets = computeAssetsUpToDate(transactions, periodEndIso);
  const isCurrentPeriod =
    view === 'monthly' ? year === refYear && month === refMonth : year === refYear;

  const expCategories = buildCategorySlices(periodTxs, 'expense', catMap);
  const incCategories = buildCategorySlices(periodTxs, 'income', catMap);

  const monthlySeries: MonthlyPoint[] = [];
  for (let m = 1; m <= 12; m++) {
    const mTxs = filterTransactionsByMonth(transactions, year, m);
    const mSum = computePeriodSummary(mTxs);
    const mLastDay = new Date(year, m, 0).getDate();
    const mEndIso = `${year}-${String(m).padStart(2, '0')}-${String(mLastDay).padStart(2, '0')}`;
    const isFutureMonth = year > refYear || (year === refYear && m > refMonth);
    monthlySeries.push({
      month: m,
      label: `${m}月`,
      income: mSum.income,
      expense: mSum.expense,
      assets: isFutureMonth ? null : computeAssetsUpToDate(transactions, mEndIso),
    });
  }

  const dailySeries: DailyPoint[] = [];
  if (view === 'monthly') {
    const prevMonthLastIso = new Date(year, month - 1, 0);
    const prevEndIso = todayIso(prevMonthLastIso);
    let runningAssets = computeAssetsUpToDate(transactions, prevEndIso);

    const byDay = new Map<string, { income: number; expense: number }>();
    for (const tx of periodTxs) {
      const entry = byDay.get(tx.date) ?? { income: 0, expense: 0 };
      if (tx.type === 'income') entry.income += tx.amount;
      else entry.expense += tx.amount;
      byDay.set(tx.date, entry);
    }

    for (let d = 1; d <= lastDayOfMonth; d++) {
      const iso = `${year}-${String(month).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
      const dayStats = byDay.get(iso) ?? { income: 0, expense: 0 };
      runningAssets += dayStats.income - dayStats.expense;
      dailySeries.push({
        day: d,
        label: `${month}/${d}`,
        date: iso,
        income: dayStats.income,
        expense: dayStats.expense,
        assets: runningAssets,
      });
    }
  }

  return {
    year,
    month,
    view,
    periodTitle: view === 'monthly' ? `${year}年${month}月` : `${year}年`,
    isCurrentPeriod,
    summary,
    totalAssets,
    periodEndAssets,
    expCategories,
    incCategories,
    monthlySeries,
    dailySeries,
  };
}

export function computeWalletHistory(
  walletId: string,
  transactions: Transaction[],
  categories: Category[]
): WalletHistoryEntry[] {
  const catMap = new Map(categories.map((c) => [c.id, c]));
  const chronological = transactions
    .filter((t) => t.walletId === walletId)
    .slice()
    .sort((a, b) => {
      if (a.date !== b.date) return a.date.localeCompare(b.date);
      return a.createdAt.localeCompare(b.createdAt);
    });

  let running = 0;
  const withBalance: WalletHistoryEntry[] = chronological.map((tx) => {
    running += tx.type === 'income' ? tx.amount : -tx.amount;
    return {
      ...tx,
      categoryName: catMap.get(tx.categoryId)?.name ?? '未分類',
      postBalance: running,
    };
  });

  return withBalance.reverse();
}

function escapeCsvCell(value: string | number): string {
  const str = String(value ?? '');
  if (/[",\n\r]/.test(str)) {
    return `"${str.replace(/"/g, '""')}"`;
  }
  return str;
}

export function exportTransactionsToCsv(
  transactions: Transaction[],
  wallets: Wallet[],
  categories: Category[]
): string {
  const wMap = new Map(wallets.map((w) => [w.id, w.name]));
  const cMap = new Map(categories.map((c) => [c.id, c.name]));

  const sorted = transactions
    .slice()
    .sort((a, b) => (a.date !== b.date ? b.date.localeCompare(a.date) : b.createdAt.localeCompare(a.createdAt)));

  const header = ['日付', '種別', '金額', 'ウォレット', 'カテゴリ', '内容', '詳細メモ'].join(',');
  const rows = sorted.map((t) =>
    [
      escapeCsvCell(t.date),
      escapeCsvCell(t.type === 'income' ? '収入' : '支出'),
      escapeCsvCell(t.amount),
      escapeCsvCell(wMap.get(t.walletId) ?? '不明'),
      escapeCsvCell(cMap.get(t.categoryId) ?? '未分類'),
      escapeCsvCell(t.description),
      escapeCsvCell(t.notes),
    ].join(',')
  );

  return `\uFEFF${[header, ...rows].join('\r\n')}`;
}

function parseCsvLine(line: string): string[] {
  const result: string[] = [];
  let current = '';
  let inQuotes = false;
  for (let i = 0; i < line.length; i++) {
    const ch = line[i];
    if (inQuotes) {
      if (ch === '"' && line[i + 1] === '"') {
        current += '"';
        i++;
      } else if (ch === '"') {
        inQuotes = false;
      } else {
        current += ch;
      }
    } else if (ch === '"') {
      inQuotes = true;
    } else if (ch === ',') {
      result.push(current);
      current = '';
    } else {
      current += ch;
    }
  }
  result.push(current);
  return result;
}

export interface ParsedCsvImportResult {
  transactions: Transaction[];
  newWallets: Wallet[];
  newCategories: Category[];
  skippedRows: number;
}

export function parseImportedCsv(
  csvText: string,
  existingWallets: Wallet[],
  existingCategories: Category[],
  idFactory: () => string = () => `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
): ParsedCsvImportResult {
  const clean = csvText.replace(/^\uFEFF/, '').trim();
  if (!clean) {
    return { transactions: [], newWallets: [], newCategories: [], skippedRows: 0 };
  }

  const lines = clean.split(/\r?\n/).filter((l) => l.trim().length > 0);
  if (lines.length < 2) {
    return { transactions: [], newWallets: [], newCategories: [], skippedRows: 0 };
  }

  const walletByName = new Map(existingWallets.map((w) => [w.name, w]));
  const catByKey = new Map(existingCategories.map((c) => [`${c.type}:${c.name}`, c]));
  const newWallets: Wallet[] = [];
  const newCategories: Category[] = [];
  const transactions: Transaction[] = [];
  let skippedRows = 0;

  for (let i = 1; i < lines.length; i++) {
    const cols = parseCsvLine(lines[i]);
    if (cols.length < 5) {
      skippedRows++;
      continue;
    }
    const rawDate = cols[0].trim().replace(/\//g, '-');
    const rawType = cols[1].trim();
    const rawAmount = Number(cols[2].replace(/,/g, '').trim());
    const walletName = cols[3].trim() || '現金';
    const catName = cols[4].trim() || 'その他';
    const description = (cols[5] ?? '').trim();
    const notes = (cols[6] ?? '').trim();

    if (!/^\d{4}-\d{2}-\d{2}$/.test(rawDate) || !Number.isFinite(rawAmount) || rawAmount <= 0) {
      skippedRows++;
      continue;
    }

    const type: TxType =
      rawType === '収入' || rawType.toLowerCase() === 'income' ? 'income' : 'expense';

    let wallet = walletByName.get(walletName);
    if (!wallet) {
      wallet = {
        id: `w-${idFactory()}`,
        name: walletName,
        type: 'cash',
        isActive: true,
        createdAt: new Date().toISOString(),
      };
      walletByName.set(walletName, wallet);
      newWallets.push(wallet);
    }

    const catKey = `${type}:${catName}`;
    let cat = catByKey.get(catKey);
    if (!cat) {
      cat = {
        id: `c-${idFactory()}`,
        name: catName,
        type,
      };
      catByKey.set(catKey, cat);
      newCategories.push(cat);
    }

    transactions.push({
      id: `tx-${idFactory()}`,
      type,
      date: rawDate,
      amount: Math.round(rawAmount),
      walletId: wallet.id,
      categoryId: cat.id,
      description,
      notes,
      createdAt: new Date().toISOString(),
    });
  }

  return { transactions, newWallets, newCategories, skippedRows };
}

export function evaluatePasswordStrength(pw: string): {
  score: number;
  label: string;
  level: 'empty' | 'weak' | 'medium' | 'strong';
} {
  if (!pw) return { score: 0, label: '未入力', level: 'empty' };
  let pts = 0;
  if (pw.length >= 8) pts++;
  if (pw.length >= 12) pts++;
  if (/[a-z]/.test(pw) && /[A-Z]/.test(pw)) pts++;
  if (/\d/.test(pw)) pts++;
  if (/[^A-Za-z0-9]/.test(pw)) pts++;
  const score = Math.min(100, pts * 20);
  if (score >= 80) return { score, label: '強い', level: 'strong' };
  if (score >= 60) return { score, label: '普通', level: 'medium' };
  return { score, label: '弱い', level: 'weak' };
}

export function generateStrongPassword(length = 16): string {
  const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*_-+=';
  let out = '';
  for (let i = 0; i < length; i++) {
    out += chars[Math.floor(Math.random() * chars.length)];
  }
  return out;
}
