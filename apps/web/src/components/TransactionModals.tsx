import { useEffect, useState } from 'react';
import { X } from 'lucide-react';
import type { Category, Transaction, TxType, Wallet } from '../types/ledger';
import { formatDateDow, formatSignedYen, formatYen, todayIso, walletTypeLabel } from '../utils/ledger';
import { DatePickerField } from './DatePickerField';
import { TxTypeIcon, WalletTypeIcon } from './Icons';

interface TransactionModalProps {
  open: boolean;
  mode: 'add' | 'edit';
  initial?: Transaction | null;
  wallets: Wallet[];
  categories: Category[];
  onClose: () => void;
  onSubmit: (values: {
    type: TxType;
    date: string;
    amount: number;
    walletId: string;
    categoryId: string;
    description: string;
    notes: string;
  }) => Promise<boolean> | boolean | void;
}

export function TransactionModal({
  open,
  mode,
  initial,
  wallets,
  categories,
  onClose,
  onSubmit,
}: TransactionModalProps) {
  const [type, setType] = useState<TxType>('expense');
  const [date, setDate] = useState(todayIso());
  const [amount, setAmount] = useState('');
  const [walletId, setWalletId] = useState('');
  const [categoryId, setCategoryId] = useState('');
  const [description, setDescription] = useState('');
  const [notes, setNotes] = useState('');
  const [error, setError] = useState('');
  const [submitting, setSubmitting] = useState(false);

  useEffect(() => {
    if (!open) return;
    setError('');
    setSubmitting(false);
    if (mode === 'edit' && initial) {
      setType(initial.type);
      setDate(initial.date);
      setAmount(String(initial.amount));
      setWalletId(initial.walletId);
      setCategoryId(initial.categoryId);
      setDescription(initial.description);
      setNotes(initial.notes);
    } else {
      const defaultType: TxType = 'expense';
      const firstActiveWallet = wallets.find((w) => w.isActive) ?? wallets[0];
      const firstCat = categories.find((c) => c.type === defaultType);
      setType(defaultType);
      setDate(todayIso());
      setAmount('');
      setWalletId(firstActiveWallet?.id ?? '');
      setCategoryId(firstCat?.id ?? '');
      setDescription('');
      setNotes('');
    }
  }, [open, mode, initial, wallets, categories]);

  if (!open) return null;

  const availableWallets = mode === 'add' ? wallets.filter((w) => w.isActive) : wallets;
  const filteredCats = categories.filter((c) => c.type === type);

  const handleTypeSwitch = (nextType: TxType) => {
    setType(nextType);
    const matching = categories.filter((c) => c.type === nextType);
    if (!matching.some((c) => c.id === categoryId)) {
      setCategoryId(matching[0]?.id ?? '');
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const numAmount = Number(amount);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
      setError('日付を yyyy/mm/dd 形式で入力してください。');
      return;
    }
    if (!Number.isFinite(numAmount) || numAmount < 1) {
      setError('金額は1円以上の数値を入力してください。');
      return;
    }
    if (!walletId) {
      setError('ウォレットを選択してください。');
      return;
    }
    if (!categoryId) {
      setError('カテゴリを選択してください。');
      return;
    }
    setSubmitting(true);
    const result = await onSubmit({
      type,
      date,
      amount: Math.round(numAmount),
      walletId,
      categoryId,
      description,
      notes,
    });
    setSubmitting(false);
    if (result !== false) {
      onClose();
    }
  };

  return (
    <div
      className="fixed inset-0 z-50 bg-black/50 flex items-end sm:items-center justify-center p-0 sm:p-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="tx-modal-title"
    >
      <div className="w-full sm:max-w-lg bg-[#faf9f7] dark:bg-[#141619] text-[#171717] dark:text-[#ededef] shadow-2xl max-h-[92vh] overflow-y-auto">
        <div className="px-6 py-4 border-b border-[#e2dfd9] dark:border-[#262930] flex items-center justify-between">
          <h2 id="tx-modal-title" className="font-display text-base font-bold">
            {mode === 'add' ? '取引を追加' : '取引を編集'}
          </h2>
          <button
            type="button"
            onClick={onClose}
            aria-label="モーダルを閉じる"
            className="p-1.5 border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="px-6 py-5 space-y-5">
          {error && (
            <p className="text-xs text-[#991b1b] dark:text-[#c76d6d] border-b border-[#991b1b]/40 pb-2">
              {error}
            </p>
          )}

          <div>
            <span className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-2">
              種別
            </span>
            <div className="grid grid-cols-2 gap-3">
              <button
                type="button"
                onClick={() => handleTypeSwitch('expense')}
                className={`py-2 px-4 text-sm font-medium border flex items-center justify-center gap-2 transition-colors cursor-pointer ${
                  type === 'expense'
                    ? 'border-[#9c4221] dark:border-[#c9856b] text-[#9c4221] dark:text-[#c9856b] bg-[#9c4221]/8 dark:bg-[#c9856b]/10'
                    : 'border-[#d6d3cc] dark:border-[#32363f] text-[#6b6b6b] dark:text-[#8b8e95]'
                }`}
              >
                <TxTypeIcon type="expense" />
                <span>支出</span>
              </button>
              <button
                type="button"
                onClick={() => handleTypeSwitch('income')}
                className={`py-2 px-4 text-sm font-medium border flex items-center justify-center gap-2 transition-colors cursor-pointer ${
                  type === 'income'
                    ? 'border-[#2d6a4f] dark:border-[#74a88e] text-[#2d6a4f] dark:text-[#74a88e] bg-[#2d6a4f]/8 dark:bg-[#74a88e]/10'
                    : 'border-[#d6d3cc] dark:border-[#32363f] text-[#6b6b6b] dark:text-[#8b8e95]'
                }`}
              >
                <TxTypeIcon type="income" />
                <span>収入</span>
              </button>
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
            <DatePickerField
              id="tx-date-input"
              label="日付"
              value={date}
              onChange={setDate}
              required
            />
            <div>
              <label
                htmlFor="tx-amount-input"
                className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
              >
                金額（円）
              </label>
              <input
                id="tx-amount-input"
                type="number"
                min={1}
                required
                value={amount}
                onChange={(e) => setAmount(e.target.value)}
                placeholder="例: 1500"
                className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm font-mono tabular-nums focus:outline-none"
              />
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
            <div>
              <label
                htmlFor="tx-wallet-select"
                className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
              >
                ウォレット
              </label>
              <select
                id="tx-wallet-select"
                required
                value={walletId}
                onChange={(e) => setWalletId(e.target.value)}
                className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm focus:outline-none"
              >
                <option value="" className="bg-[#faf9f7] dark:bg-[#141619]">
                  選択してください
                </option>
                {availableWallets.map((w) => (
                  <option key={w.id} value={w.id} className="bg-[#faf9f7] dark:bg-[#141619]">
                    {w.name}（{walletTypeLabel(w.type)}）{w.isActive ? '' : ' [非表示]'}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label
                htmlFor="tx-category-select"
                className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
              >
                カテゴリ
              </label>
              <select
                id="tx-category-select"
                required
                value={categoryId}
                onChange={(e) => setCategoryId(e.target.value)}
                className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm focus:outline-none"
              >
                <option value="" className="bg-[#faf9f7] dark:bg-[#141619]">
                  選択してください
                </option>
                {filteredCats.map((c) => (
                  <option key={c.id} value={c.id} className="bg-[#faf9f7] dark:bg-[#141619]">
                    {c.name}
                  </option>
                ))}
              </select>
            </div>
          </div>

          <div>
            <label
              htmlFor="tx-desc-input"
              className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
            >
              内容（任意）
            </label>
            <input
              id="tx-desc-input"
              type="text"
              maxLength={200}
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              placeholder="例: スーパーで買い物"
              className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm focus:outline-none"
            />
          </div>

          <div>
            <label
              htmlFor="tx-notes-input"
              className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
            >
              詳細メモ（任意）
            </label>
            <textarea
              id="tx-notes-input"
              rows={2}
              maxLength={1000}
              value={notes}
              onChange={(e) => setNotes(e.target.value)}
              placeholder="詳細な内容や領収書番号など"
              className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm focus:outline-none resize-none"
            />
          </div>

          <div className="pt-3 border-t border-[#e2dfd9] dark:border-[#262930] flex items-center justify-end gap-3">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 text-sm font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
            >
              キャンセル
            </button>
            <button
              type="submit"
              disabled={submitting}
              className="px-5 py-2 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] hover:opacity-90 disabled:opacity-50 cursor-pointer"
            >
              {submitting ? '保存中...' : mode === 'add' ? '追加する' : '更新する'}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}

export function TransactionDetailModal({
  transaction,
  wallet,
  categoryName,
  onClose,
}: {
  transaction: Transaction | null;
  wallet?: Wallet;
  categoryName: string;
  onClose: () => void;
}) {
  if (!transaction) return null;

  const signed = transaction.type === 'income' ? transaction.amount : -transaction.amount;

  return (
    <div
      className="fixed inset-0 z-50 bg-black/50 flex items-end sm:items-center justify-center p-0 sm:p-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="tx-detail-title"
    >
      <div className="w-full sm:max-w-md bg-[#faf9f7] dark:bg-[#141619] text-[#171717] dark:text-[#ededef] shadow-2xl">
        <div className="px-6 py-4 border-b border-[#e2dfd9] dark:border-[#262930] flex items-center justify-between">
          <h2 id="tx-detail-title" className="font-display text-base font-bold">
            取引詳細
          </h2>
          <button
            type="button"
            onClick={onClose}
            aria-label="詳細モーダルを閉じる"
            className="p-1.5 border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="px-6 py-4 divide-y divide-[#e2dfd9] dark:divide-[#262930] text-sm">
          <div className="py-3 flex justify-between gap-4">
            <span className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">日付</span>
            <span className="font-mono tabular-nums">{formatDateDow(transaction.date)}</span>
          </div>
          <div className="py-3 flex justify-between gap-4">
            <span className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">種別</span>
            <span
              className={`inline-flex items-center gap-1.5 font-medium ${
                transaction.type === 'income'
                  ? 'text-[#2d6a4f] dark:text-[#74a88e]'
                  : 'text-[#9c4221] dark:text-[#c9856b]'
              }`}
            >
              <TxTypeIcon type={transaction.type} />
              {transaction.type === 'income' ? '収入' : '支出'}
            </span>
          </div>
          <div className="py-3 flex justify-between gap-4">
            <span className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">金額</span>
            <span
              className={`font-mono tabular-nums font-semibold ${
                transaction.type === 'income'
                  ? 'text-[#2d6a4f] dark:text-[#74a88e]'
                  : 'text-[#9c4221] dark:text-[#c9856b]'
              }`}
            >
              {formatSignedYen(signed)} ({formatYen(transaction.amount)})
            </span>
          </div>
          <div className="py-3 flex justify-between gap-4">
            <span className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">ウォレット</span>
            <span className="inline-flex items-center gap-1.5">
              {wallet && <WalletTypeIcon type={wallet.type} />}
              {wallet?.name ?? '不明'}
            </span>
          </div>
          <div className="py-3 flex justify-between gap-4">
            <span className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">カテゴリ</span>
            <span>{categoryName}</span>
          </div>
          <div className="py-3 flex justify-between gap-4">
            <span className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">内容</span>
            <span className="text-right">{transaction.description || '—'}</span>
          </div>
          <div className="py-3 flex justify-between gap-4">
            <span className="text-xs text-[#6b6b6b] dark:text-[#8b8e95] shrink-0">詳細メモ</span>
            <span className="text-right whitespace-pre-wrap text-[#525252] dark:text-[#a1a1aa]">
              {transaction.notes || '—'}
            </span>
          </div>
        </div>

        <div className="px-6 py-4 border-t border-[#e2dfd9] dark:border-[#262930] flex justify-end">
          <button
            type="button"
            onClick={onClose}
            className="px-4 py-2 text-sm font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
          >
            閉じる
          </button>
        </div>
      </div>
    </div>
  );
}
