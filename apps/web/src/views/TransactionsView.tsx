import { useCallback, useEffect, useMemo, useState } from 'react';
import {
  ChevronLeft,
  ChevronRight,
  Pencil,
  Plus,
  RotateCw,
  Search,
  Trash2,
} from 'lucide-react';
import {
  apiGet,
  apiPost,
  mapApiCategory,
  mapApiTransaction,
  mapApiWallet,
} from '../api/okodukaiApi';
import { TxTypeIcon, WalletTypeIcon } from '../components/Icons';
import type {
  ApiCategoryRaw,
  ApiTransactionRaw,
  ApiWalletRaw,
  Category,
  PeriodSummary,
  Transaction,
  TxType,
  Wallet,
} from '../types/ledger';
import {
  formatDateDow,
  formatSignedYen,
  formatYen,
  shiftYearMonth,
} from '../utils/ledger';

interface TransactionsApiResponse {
  ok: boolean;
  year: number;
  month: number;
  summary: { income: number; expense: number; balance: number; count: number };
  transactions: ApiTransactionRaw[];
  wallets: ApiWalletRaw[];
  all_wallets: ApiWalletRaw[];
  categories: ApiCategoryRaw[];
  error?: string;
}

interface TransactionsViewProps {
  year: number;
  month: number;
  refreshTick: number;
  onChangeMonth: (year: number, month: number) => void;
  onOpenAdd: () => void;
  onOpenEdit: (tx: Transaction) => void;
  onOpenDetail: (tx: Transaction, wallet?: Wallet, categoryName?: string) => void;
  onCatalogLoaded: (wallets: Wallet[], categories: Category[]) => void;
  onFlash: (kind: 'success' | 'error', text: string) => void;
  onSessionExpired: () => void;
}

export function TransactionsView({
  year,
  month,
  refreshTick,
  onChangeMonth,
  onOpenAdd,
  onOpenEdit,
  onOpenDetail,
  onCatalogLoaded,
  onFlash,
  onSessionExpired,
}: TransactionsViewProps) {
  const [transactions, setTransactions] = useState<Transaction[]>([]);
  const [allWallets, setAllWallets] = useState<Wallet[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [summary, setSummary] = useState<PeriodSummary>({
    income: 0,
    expense: 0,
    balance: 0,
    count: 0,
  });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const [searchQuery, setSearchQuery] = useState('');
  const [typeFilter, setTypeFilter] = useState<'all' | TxType>('all');
  const [walletFilter, setWalletFilter] = useState<string>('all');
  const [confirmDeleteId, setConfirmDeleteId] = useState<string | null>(null);
  const [deletingId, setDeletingId] = useState<string | null>(null);

  const loadTransactions = useCallback(async () => {
    setLoading(true);
    setError('');
    const res = await apiGet<TransactionsApiResponse>('transactions', { year, month });
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (!res.data?.ok) {
      setError(res.data?.error || '取引の読み込みに失敗しました。');
      setLoading(false);
      return;
    }
    const mappedWallets = (res.data.all_wallets ?? res.data.wallets ?? []).map(mapApiWallet);
    const mappedCats = (res.data.categories ?? []).map(mapApiCategory);
    const mappedTxs = (res.data.transactions ?? []).map(mapApiTransaction);

    setAllWallets(mappedWallets);
    setCategories(mappedCats);
    setTransactions(mappedTxs);
    setSummary({
      income: Number(res.data.summary?.income ?? 0),
      expense: Number(res.data.summary?.expense ?? 0),
      balance: Number(res.data.summary?.balance ?? 0),
      count: Number(res.data.summary?.count ?? mappedTxs.length),
    });
    onCatalogLoaded(mappedWallets, mappedCats);
    setLoading(false);
  }, [year, month, onCatalogLoaded, onSessionExpired]);

  useEffect(() => {
    void loadTransactions();
  }, [loadTransactions, refreshTick]);

  const walletMap = useMemo(() => new Map(allWallets.map((w) => [w.id, w])), [allWallets]);
  const categoryMap = useMemo(() => new Map(categories.map((c) => [c.id, c])), [categories]);

  const filteredTxs = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    return transactions.filter((t) => {
      if (typeFilter !== 'all' && t.type !== typeFilter) return false;
      if (walletFilter !== 'all' && t.walletId !== walletFilter) return false;
      if (q) {
        const catName = t.categoryName ?? categoryMap.get(t.categoryId)?.name ?? '';
        const wName = t.walletName ?? walletMap.get(t.walletId)?.name ?? '';
        const hay = `${t.description} ${t.notes} ${catName} ${wName}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }, [transactions, typeFilter, walletFilter, searchQuery, categoryMap, walletMap]);

  const handleDelete = async (id: string) => {
    setDeletingId(id);
    const res = await apiPost('delete_transaction', { id, year, month });
    setDeletingId(null);
    setConfirmDeleteId(null);
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (res.data?.ok) {
      onFlash('success', res.data.message || '取引を削除しました。');
      void loadTransactions();
    } else {
      onFlash('error', res.data?.error || '削除に失敗しました。');
    }
  };

  const prevM = shiftYearMonth(year, month, -1);
  const nextM = shiftYearMonth(year, month, 1);

  return (
    <div className="space-y-7">
      {/* Header */}
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold tracking-tight">
            収支明細
          </h1>
          <p className="text-sm text-[#6b6b6b] dark:text-[#8b8e95] mt-1 font-mono tabular-nums">
            {year}年{month}月 · {summary.count}件
          </p>
        </div>

        <button
          type="button"
          onClick={onOpenAdd}
          className="inline-flex items-center gap-2 px-4 py-2 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] hover:opacity-90 transition-opacity whitespace-nowrap shrink-0 cursor-pointer"
        >
          <Plus className="w-4 h-4" strokeWidth={2} aria-hidden="true" />
          <span>取引を追加</span>
        </button>
      </div>

      {/* Month Navigator */}
      <div className="flex items-center justify-between gap-4 pb-4 border-b border-[#e2dfd9] dark:border-[#262930]">
        <button
          type="button"
          onClick={() => onChangeMonth(prevM.year, prevM.month)}
          className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] transition-colors whitespace-nowrap cursor-pointer"
        >
          <ChevronLeft className="w-3.5 h-3.5" aria-hidden="true" />
          <span>前月</span>
        </button>

        <h2 className="font-display text-base font-semibold font-mono tabular-nums">
          {year}年 {month}月
        </h2>

        <button
          type="button"
          onClick={() => onChangeMonth(nextM.year, nextM.month)}
          className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] transition-colors whitespace-nowrap cursor-pointer"
        >
          <span>翌月</span>
          <ChevronRight className="w-3.5 h-3.5" aria-hidden="true" />
        </button>
      </div>

      {/* 3-Column Summary Hairline Strip */}
      <div className="grid grid-cols-3 border-b border-[#e2dfd9] dark:border-[#262930] divide-x divide-[#e2dfd9] dark:divide-[#262930]">
        <div className="pb-4 pr-3">
          <div className="text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1">収入</div>
          <div className="font-mono tabular-nums text-base sm:text-xl font-semibold text-[#2d6a4f] dark:text-[#74a88e]">
            {formatYen(summary.income)}
          </div>
        </div>
        <div className="pb-4 px-3 sm:px-5">
          <div className="text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1">支出</div>
          <div className="font-mono tabular-nums text-base sm:text-xl font-semibold text-[#9c4221] dark:text-[#c9856b]">
            {formatYen(summary.expense)}
          </div>
        </div>
        <div className="pb-4 pl-3 sm:pl-5">
          <div className="text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1">収支</div>
          <div
            className={`font-mono tabular-nums text-base sm:text-xl font-semibold ${
              summary.balance >= 0
                ? 'text-[#2d6a4f] dark:text-[#74a88e]'
                : 'text-[#9c4221] dark:text-[#c9856b]'
            }`}
          >
            {formatSignedYen(summary.balance)}
          </div>
        </div>
      </div>

      {/* Search & Filter Controls */}
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div className="flex items-center gap-2 border-b border-[#d6d3cc] dark:border-[#32363f] focus-within:border-[#171717] dark:focus-within:border-[#ededef] min-w-[200px] flex-1 max-w-xs">
          <Search className="w-3.5 h-3.5 text-[#6b6b6b] dark:text-[#8b8e95] shrink-0" aria-hidden="true" />
          <input
            type="search"
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder="内容・カテゴリ・メモを検索"
            aria-label="収支明細を検索"
            className="w-full bg-transparent py-1.5 text-sm focus:outline-none placeholder:text-[#9ca3af] dark:placeholder:text-[#525866]"
          />
        </div>

        <div className="flex flex-wrap items-center gap-3">
          <div className="inline-flex" role="group" aria-label="種別フィルタ">
            {(
              [
                { id: 'all', label: 'すべて' },
                { id: 'expense', label: '支出' },
                { id: 'income', label: '収入' },
              ] as const
            ).map((opt, idx) => (
              <button
                key={opt.id}
                type="button"
                onClick={() => setTypeFilter(opt.id)}
                className={`px-3 py-1.5 text-xs font-medium border ${idx > 0 ? '-ml-px' : ''} transition-colors whitespace-nowrap cursor-pointer ${
                  typeFilter === opt.id
                    ? 'border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214]'
                    : 'border-[#d6d3cc] dark:border-[#32363f] text-[#525252] dark:text-[#a1a1aa] hover:border-[#171717] dark:hover:border-[#ededef]'
                }`}
              >
                {opt.label}
              </button>
            ))}
          </div>

          <select
            aria-label="ウォレットで絞り込み"
            value={walletFilter}
            onChange={(e) => setWalletFilter(e.target.value)}
            className="bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-1.5 text-xs focus:outline-none"
          >
            <option value="all" className="bg-[#faf9f7] dark:bg-[#111214]">
              すべてのウォレット
            </option>
            {allWallets.map((w) => (
              <option key={w.id} value={w.id} className="bg-[#faf9f7] dark:bg-[#111214]">
                {w.name}
              </option>
            ))}
          </select>
        </div>
      </div>

      {error && (
        <div className="py-4 border-b border-[#991b1b]/40 flex items-center justify-between gap-4">
          <p className="text-sm text-[#991b1b] dark:text-[#c76d6d]">{error}</p>
          <button
            type="button"
            onClick={() => void loadTransactions()}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
          >
            <RotateCw className="w-3.5 h-3.5" aria-hidden="true" />
            <span>再読み込み</span>
          </button>
        </div>
      )}

      {loading && transactions.length === 0 ? (
        <div className="py-12 text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
          取引データを読み込み中...
        </div>
      ) : filteredTxs.length === 0 ? (
        <div className="py-12 border-y border-[#e2dfd9] dark:border-[#262930] text-center space-y-3">
          <p className="text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
            {transactions.length === 0
              ? `${year}年${month}月の取引データはありません。`
              : '条件に一致する取引が見つかりません。'}
          </p>
          {transactions.length === 0 && (
            <button
              type="button"
              onClick={onOpenAdd}
              className="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
            >
              <Plus className="w-3.5 h-3.5" />
              <span>最初の取引を記録する</span>
            </button>
          )}
        </div>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full border border-[#e2dfd9] dark:border-[#262930] border-collapse text-sm">
            <thead>
              <tr className="border-b border-[#e2dfd9] dark:border-[#262930] bg-[#f2f0ec] dark:bg-[#181a1e] text-left text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                <th className="py-2.5 px-3 font-medium whitespace-nowrap">日付</th>
                <th className="py-2.5 px-3 font-medium whitespace-nowrap">種別</th>
                <th className="py-2.5 px-3 font-medium">内容</th>
                <th className="py-2.5 px-3 font-medium whitespace-nowrap hidden sm:table-cell">
                  カテゴリ
                </th>
                <th className="py-2.5 px-3 font-medium whitespace-nowrap hidden md:table-cell">
                  ウォレット
                </th>
                <th className="py-2.5 px-3 font-medium text-right whitespace-nowrap">金額</th>
                <th className="py-2.5 px-3 font-medium text-right whitespace-nowrap">操作</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[#e2dfd9] dark:divide-[#262930]">
              {filteredTxs.map((tx) => {
                const wallet = walletMap.get(tx.walletId);
                const walletName = tx.walletName ?? wallet?.name ?? '不明';
                const walletType = tx.walletType ?? wallet?.type;
                const catName =
                  tx.categoryName ?? categoryMap.get(tx.categoryId)?.name ?? '未分類';
                const isConfirming = confirmDeleteId === tx.id;
                return (
                  <tr
                    key={tx.id}
                    className="hover:bg-[#f2f0ec]/60 dark:hover:bg-[#181a1e]/70 transition-colors"
                  >
                    <td className="py-2.5 px-3 font-mono tabular-nums text-xs text-[#525252] dark:text-[#a1a1aa] whitespace-nowrap">
                      {formatDateDow(tx.date)}
                    </td>
                    <td className="py-2.5 px-3 whitespace-nowrap">
                      <span
                        className={`inline-flex items-center gap-1 text-xs font-medium ${
                          tx.type === 'income'
                            ? 'text-[#2d6a4f] dark:text-[#74a88e]'
                            : 'text-[#9c4221] dark:text-[#c9856b]'
                        }`}
                      >
                        <TxTypeIcon type={tx.type} />
                        <span>{tx.type === 'income' ? '収入' : '支出'}</span>
                      </span>
                    </td>
                    <td className="py-2.5 px-3 max-w-[220px]">
                      <button
                        type="button"
                        onClick={() => onOpenDetail(tx, wallet, catName)}
                        className="text-left hover:underline underline-offset-4 cursor-pointer truncate block max-w-full font-medium text-[#171717] dark:text-[#ededef]"
                      >
                        {tx.description || '（内容なし）'}
                      </button>
                      <div className="sm:hidden text-[11px] text-[#6b6b6b] dark:text-[#8b8e95] mt-0.5 truncate">
                        {catName} · {walletName}
                      </div>
                    </td>
                    <td className="py-2.5 px-3 text-xs text-[#525252] dark:text-[#a1a1aa] whitespace-nowrap hidden sm:table-cell">
                      {catName}
                    </td>
                    <td className="py-2.5 px-3 text-xs text-[#525252] dark:text-[#a1a1aa] whitespace-nowrap hidden md:table-cell">
                      <span className="inline-flex items-center gap-1.5">
                        {walletType && <WalletTypeIcon type={walletType} className="w-3.5 h-3.5" />}
                        <span>{walletName}</span>
                      </span>
                    </td>
                    <td
                      className={`py-2.5 px-3 text-right font-mono tabular-nums font-medium whitespace-nowrap ${
                        tx.type === 'income'
                          ? 'text-[#2d6a4f] dark:text-[#74a88e]'
                          : 'text-[#9c4221] dark:text-[#c9856b]'
                      }`}
                    >
                      {tx.type === 'income' ? '+' : '-'}
                      {formatYen(tx.amount)}
                    </td>
                    <td className="py-2.5 px-3 text-right whitespace-nowrap">
                      {isConfirming ? (
                        <div className="inline-flex items-center gap-1.5">
                          <button
                            type="button"
                            disabled={deletingId === tx.id}
                            onClick={() => void handleDelete(tx.id)}
                            className="px-2 py-1 text-xs font-medium border border-[#991b1b] dark:border-[#c76d6d] text-[#991b1b] dark:text-[#c76d6d] hover:bg-[#991b1b] hover:text-white cursor-pointer"
                          >
                            {deletingId === tx.id ? '削除中' : '確定'}
                          </button>
                          <button
                            type="button"
                            onClick={() => setConfirmDeleteId(null)}
                            className="px-2 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                          >
                            戻る
                          </button>
                        </div>
                      ) : (
                        <div className="inline-flex items-center gap-1.5">
                          <button
                            type="button"
                            onClick={() => onOpenEdit(tx)}
                            aria-label={`「${tx.description || '取引'}」を編集`}
                            className="inline-flex items-center gap-1 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
                          >
                            <Pencil className="w-3 h-3" aria-hidden="true" />
                            <span className="hidden sm:inline">編集</span>
                          </button>
                          <button
                            type="button"
                            onClick={() => setConfirmDeleteId(tx.id)}
                            aria-label={`「${tx.description || '取引'}」を削除`}
                            className="inline-flex items-center gap-1 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] text-[#991b1b] dark:text-[#c76d6d] hover:border-[#991b1b] dark:hover:border-[#c76d6d] cursor-pointer"
                          >
                            <Trash2 className="w-3 h-3" aria-hidden="true" />
                            <span className="hidden sm:inline">削除</span>
                          </button>
                        </div>
                      )}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
