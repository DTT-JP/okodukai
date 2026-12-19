import { useCallback, useEffect, useState } from 'react';
import { ArrowLeft, RotateCw } from 'lucide-react';
import { apiGet, mapApiTransaction, mapApiWallet } from '../api/okodukaiApi';
import { TxTypeIcon, WalletTypeIcon } from '../components/Icons';
import type { ApiTransactionRaw, ApiWalletRaw, Transaction, Wallet } from '../types/ledger';
import { formatDateDow, formatYen, walletTypeLabel } from '../utils/ledger';

interface WalletDetailApiResponse {
  ok: boolean;
  wallets: ApiWalletRaw[];
  wallet: ApiWalletRaw | null;
  wallet_id: number | string;
  current_balance: number;
  transactions: ApiTransactionRaw[];
  error?: string;
}

interface WalletDetailViewProps {
  selectedWalletId: string;
  onSelectWallet: (walletId: string) => void;
  onBackToWallets: () => void;
  onSessionExpired: () => void;
}

export function WalletDetailView({
  selectedWalletId,
  onSelectWallet,
  onBackToWallets,
  onSessionExpired,
}: WalletDetailViewProps) {
  const [wallets, setWallets] = useState<Wallet[]>([]);
  const [selectedWallet, setSelectedWallet] = useState<Wallet | null>(null);
  const [currentBalance, setCurrentBalance] = useState(0);
  const [history, setHistory] = useState<Transaction[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const loadDetail = useCallback(async () => {
    setLoading(true);
    setError('');
    const res = await apiGet<WalletDetailApiResponse>('wallet_detail', {
      wallet_id: selectedWalletId || '',
    });
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (!res.data?.ok) {
      setError(res.data?.error || 'ウォレット残高推移の読み込みに失敗しました。');
      setLoading(false);
      return;
    }
    const mappedWallets = (res.data.wallets ?? []).map(mapApiWallet);
    setWallets(mappedWallets);
    setSelectedWallet(res.data.wallet ? mapApiWallet(res.data.wallet) : null);
    setCurrentBalance(Number(res.data.current_balance ?? 0));
    setHistory((res.data.transactions ?? []).map(mapApiTransaction));
    setLoading(false);
  }, [selectedWalletId, onSessionExpired]);

  useEffect(() => {
    void loadDetail();
  }, [loadDetail]);

  const activeId = selectedWallet?.id ?? selectedWalletId;

  return (
    <div className="space-y-7">
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold tracking-tight">
            ウォレット残高推移
          </h1>
          <p className="text-sm text-[#6b6b6b] dark:text-[#8b8e95] mt-1">
            ウォレットごとの入出金内容と取引後残高
          </p>
        </div>

        <button
          type="button"
          onClick={onBackToWallets}
          className="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] whitespace-nowrap cursor-pointer"
        >
          <ArrowLeft className="w-3.5 h-3.5" aria-hidden="true" />
          <span>ウォレット管理へ</span>
        </button>
      </div>

      {/* Wallet Selector & Current Balance Strip */}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-6 py-5 border-y border-[#e2dfd9] dark:border-[#262930] items-end">
        <div className="sm:col-span-2">
          <label
            htmlFor="wallet-detail-select"
            className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
          >
            表示するウォレット
          </label>
          <select
            id="wallet-detail-select"
            value={activeId}
            onChange={(e) => onSelectWallet(e.target.value)}
            className="w-full max-w-sm bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm focus:outline-none"
          >
            {wallets.map((w) => (
              <option key={w.id} value={w.id} className="bg-[#faf9f7] dark:bg-[#111214]">
                {w.name}（{walletTypeLabel(w.type)}）{w.isActive ? '' : ' [非表示]'}
              </option>
            ))}
          </select>
        </div>

        <div className="sm:text-right">
          <div className="text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1 flex items-center sm:justify-end gap-1.5">
            {selectedWallet && <WalletTypeIcon type={selectedWallet.type} className="w-3.5 h-3.5" />}
            <span>現在残高 · {history.length}件</span>
          </div>
          <div
            className={`font-mono tabular-nums text-2xl font-semibold ${
              currentBalance >= 0
                ? 'text-[#2d6a4f] dark:text-[#74a88e]'
                : 'text-[#991b1b] dark:text-[#c76d6d]'
            }`}
          >
            {formatYen(currentBalance)}
          </div>
        </div>
      </div>

      {error && (
        <div className="py-4 border-b border-[#991b1b]/40 flex items-center justify-between gap-4">
          <p className="text-sm text-[#991b1b] dark:text-[#c76d6d]">{error}</p>
          <button
            type="button"
            onClick={() => void loadDetail()}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
          >
            <RotateCw className="w-3.5 h-3.5" aria-hidden="true" />
            <span>再読み込み</span>
          </button>
        </div>
      )}

      {loading && history.length === 0 ? (
        <div className="py-12 text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
          取引履歴を読み込み中...
        </div>
      ) : history.length === 0 ? (
        <div className="py-12 border-b border-[#e2dfd9] dark:border-[#262930] text-center text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
          このウォレットの取引履歴はまだありません。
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
                <th className="py-2.5 px-3 font-medium text-right whitespace-nowrap">金額</th>
                <th className="py-2.5 px-3 font-medium text-right whitespace-nowrap">取引後残高</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[#e2dfd9] dark:divide-[#262930]">
              {history.map((entry) => (
                <tr
                  key={entry.id}
                  className="hover:bg-[#f2f0ec]/60 dark:hover:bg-[#181a1e]/70 transition-colors"
                >
                  <td className="py-2.5 px-3 font-mono tabular-nums text-xs text-[#525252] dark:text-[#a1a1aa] whitespace-nowrap">
                    {formatDateDow(entry.date)}
                  </td>
                  <td className="py-2.5 px-3 whitespace-nowrap">
                    <span
                      className={`inline-flex items-center gap-1 text-xs font-medium ${
                        entry.type === 'income'
                          ? 'text-[#2d6a4f] dark:text-[#74a88e]'
                          : 'text-[#9c4221] dark:text-[#c9856b]'
                      }`}
                    >
                      <TxTypeIcon type={entry.type} />
                      <span>{entry.type === 'income' ? '収入' : '支出'}</span>
                    </span>
                  </td>
                  <td className="py-2.5 px-3 text-[#171717] dark:text-[#ededef]">
                    {entry.description || '（内容なし）'}
                  </td>
                  <td className="py-2.5 px-3 text-xs text-[#525252] dark:text-[#a1a1aa] whitespace-nowrap hidden sm:table-cell">
                    {entry.categoryName ?? '未分類'}
                  </td>
                  <td
                    className={`py-2.5 px-3 text-right font-mono tabular-nums font-medium whitespace-nowrap ${
                      entry.type === 'income'
                        ? 'text-[#2d6a4f] dark:text-[#74a88e]'
                        : 'text-[#9c4221] dark:text-[#c9856b]'
                    }`}
                  >
                    {entry.type === 'income' ? '+' : '-'}
                    {formatYen(entry.amount)}
                  </td>
                  <td className="py-2.5 px-3 text-right font-mono tabular-nums font-semibold whitespace-nowrap text-[#171717] dark:text-[#ededef]">
                    {formatYen(entry.postWalletBalance ?? 0)}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
