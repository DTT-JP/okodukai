import { useCallback, useEffect, useState } from 'react';
import { Pencil, Plus, RotateCw, Trash2, TrendingDown, TrendingUp, X } from 'lucide-react';
import { apiGet, apiPost, mapApiCategory } from '../api/okodukaiApi';
import { TxTypeIcon } from '../components/Icons';
import type { ApiCategoryRaw, Category, TxType } from '../types/ledger';

interface CategoriesApiResponse {
  ok: boolean;
  categories: ApiCategoryRaw[];
  error?: string;
}

interface CategoriesViewProps {
  onFlash: (kind: 'success' | 'error', text: string) => void;
  onSessionExpired: () => void;
}

export function CategoriesView({ onFlash, onSessionExpired }: CategoriesViewProps) {
  const [categories, setCategories] = useState<Category[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const [addOpen, setAddOpen] = useState(false);
  const [editTarget, setEditTarget] = useState<Category | null>(null);
  const [confirmDeleteId, setConfirmDeleteId] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  const [formType, setFormType] = useState<TxType>('expense');
  const [formName, setFormName] = useState('');

  const loadCategories = useCallback(async () => {
    setLoading(true);
    setError('');
    const res = await apiGet<CategoriesApiResponse>('categories');
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (!res.data?.ok) {
      setError(res.data?.error || 'カテゴリの読み込みに失敗しました。');
      setLoading(false);
      return;
    }
    setCategories((res.data.categories ?? []).map(mapApiCategory));
    setLoading(false);
  }, [onSessionExpired]);

  useEffect(() => {
    void loadCategories();
  }, [loadCategories]);

  const incomes = categories.filter((c) => c.type === 'income');
  const expenses = categories.filter((c) => c.type === 'expense');

  const openAdd = () => {
    setFormType('expense');
    setFormName('');
    setAddOpen(true);
  };

  const openEdit = (cat: Category) => {
    setEditTarget(cat);
    setFormType(cat.type);
    setFormName(cat.name);
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!formName.trim()) return;
    setSubmitting(true);
    const res = editTarget
      ? await apiPost('edit_category', {
          id: editTarget.id,
          type: formType,
          name: formName.trim(),
        })
      : await apiPost('add_category', {
          type: formType,
          name: formName.trim(),
        });
    setSubmitting(false);

    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (res.data?.ok) {
      onFlash(
        'success',
        res.data.message || (editTarget ? 'カテゴリを更新しました。' : 'カテゴリを追加しました。')
      );
      setAddOpen(false);
      setEditTarget(null);
      void loadCategories();
    } else {
      onFlash('error', res.data?.error || 'カテゴリの保存に失敗しました。');
    }
  };

  const handleDelete = async (id: string) => {
    setSubmitting(true);
    const res = await apiPost('delete_category', { id });
    setSubmitting(false);
    setConfirmDeleteId(null);
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (res.data?.ok) {
      onFlash('success', res.data.message || 'カテゴリを削除しました。');
      void loadCategories();
    } else {
      onFlash('error', res.data?.error || '使用中のカテゴリは削除できません。');
    }
  };

  const renderColumn = (list: Category[], type: TxType, title: string) => (
    <div className={type === 'income' ? 'pb-8 md:pr-8' : 'pt-8 md:pt-0 pb-8 md:pl-8'}>
      <div className="flex items-center justify-between pb-3 mb-2 border-b border-[#e2dfd9] dark:border-[#262930]">
        <div className="flex items-center gap-2">
          {type === 'income' ? (
            <TrendingUp className="w-4 h-4 text-[#2d6a4f] dark:text-[#74a88e]" aria-hidden="true" />
          ) : (
            <TrendingDown className="w-4 h-4 text-[#9c4221] dark:text-[#c9856b]" aria-hidden="true" />
          )}
          <h2 className="font-display text-sm font-semibold">{title}</h2>
        </div>
        <span className="text-xs font-mono tabular-nums text-[#6b6b6b] dark:text-[#8b8e95]">
          {list.length}件
        </span>
      </div>

      {list.length === 0 ? (
        <p className="py-6 text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
          カテゴリが登録されていません。
        </p>
      ) : (
        <div className="divide-y divide-[#e2dfd9] dark:divide-[#262930]">
          {list.map((c) => {
            const isConfirming = confirmDeleteId === c.id;
            return (
              <div key={c.id} className="py-3 flex items-center justify-between gap-3">
                <span className="text-sm font-medium text-[#171717] dark:text-[#ededef] truncate">
                  {c.name}
                </span>

                {isConfirming ? (
                  <div className="inline-flex items-center gap-1.5 shrink-0">
                    <button
                      type="button"
                      disabled={submitting}
                      onClick={() => void handleDelete(c.id)}
                      className="px-2.5 py-1 text-xs font-medium border border-[#991b1b] dark:border-[#c76d6d] text-[#991b1b] dark:text-[#c76d6d] cursor-pointer"
                    >
                      削除確定
                    </button>
                    <button
                      type="button"
                      onClick={() => setConfirmDeleteId(null)}
                      className="px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                    >
                      戻る
                    </button>
                  </div>
                ) : (
                  <div className="inline-flex items-center gap-1.5 shrink-0">
                    <button
                      type="button"
                      onClick={() => openEdit(c)}
                      aria-label={`「${c.name}」を編集`}
                      className="inline-flex items-center gap-1 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
                    >
                      <Pencil className="w-3 h-3" aria-hidden="true" />
                      <span>編集</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => setConfirmDeleteId(c.id)}
                      aria-label={`「${c.name}」を削除`}
                      className="inline-flex items-center gap-1 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] text-[#991b1b] dark:text-[#c76d6d] hover:border-[#991b1b] dark:hover:border-[#c76d6d] cursor-pointer"
                    >
                      <Trash2 className="w-3 h-3" aria-hidden="true" />
                      <span>削除</span>
                    </button>
                  </div>
                )}
              </div>
            );
          })}
        </div>
      )}
    </div>
  );

  return (
    <div className="space-y-7">
      <div className="flex flex-wrap items-end justify-between gap-4 pb-5 border-b border-[#e2dfd9] dark:border-[#262930]">
        <div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold tracking-tight">
            カテゴリ管理
          </h1>
          <p className="text-sm text-[#6b6b6b] dark:text-[#8b8e95] mt-1">
            収入・支出カテゴリの追加・編集・削除
          </p>
        </div>

        <button
          type="button"
          onClick={openAdd}
          className="inline-flex items-center gap-2 px-4 py-2 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] hover:opacity-90 transition-opacity whitespace-nowrap shrink-0 cursor-pointer"
        >
          <Plus className="w-4 h-4" strokeWidth={2} aria-hidden="true" />
          <span>カテゴリを追加</span>
        </button>
      </div>

      {error && (
        <div className="py-4 border-b border-[#991b1b]/40 flex items-center justify-between gap-4">
          <p className="text-sm text-[#991b1b] dark:text-[#c76d6d]">{error}</p>
          <button
            type="button"
            onClick={() => void loadCategories()}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
          >
            <RotateCw className="w-3.5 h-3.5" aria-hidden="true" />
            <span>再読み込み</span>
          </button>
        </div>
      )}

      {loading && categories.length === 0 ? (
        <div className="py-12 text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
          カテゴリを読み込み中...
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 border-b border-[#e2dfd9] dark:border-[#262930] divide-y md:divide-y-0 md:divide-x divide-[#e2dfd9] dark:divide-[#262930]">
          {renderColumn(incomes, 'income', '収入カテゴリ')}
          {renderColumn(expenses, 'expense', '支出カテゴリ')}
        </div>
      )}

      {(addOpen || editTarget) && (
        <div
          className="fixed inset-0 z-50 bg-black/50 flex items-end sm:items-center justify-center p-0 sm:p-4"
          role="dialog"
          aria-modal="true"
          aria-labelledby="cat-modal-title"
        >
          <div className="w-full sm:max-w-md bg-[#faf9f7] dark:bg-[#141619] text-[#171717] dark:text-[#ededef] shadow-2xl">
            <div className="px-6 py-4 border-b border-[#e2dfd9] dark:border-[#262930] flex items-center justify-between">
              <h2 id="cat-modal-title" className="font-display text-base font-bold">
                {editTarget ? 'カテゴリを編集' : 'カテゴリを追加'}
              </h2>
              <button
                type="button"
                onClick={() => {
                  setAddOpen(false);
                  setEditTarget(null);
                }}
                aria-label="閉じる"
                className="p-1.5 border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <form onSubmit={(e) => void handleSubmit(e)} className="px-6 py-5 space-y-5">
              <div>
                <span className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-2">
                  種別
                </span>
                <div className="grid grid-cols-2 gap-3">
                  <button
                    type="button"
                    onClick={() => setFormType('expense')}
                    className={`py-2 px-4 text-sm font-medium border flex items-center justify-center gap-2 cursor-pointer ${
                      formType === 'expense'
                        ? 'border-[#9c4221] dark:border-[#c9856b] text-[#9c4221] dark:text-[#c9856b] bg-[#9c4221]/8 dark:bg-[#c9856b]/10'
                        : 'border-[#d6d3cc] dark:border-[#32363f] text-[#6b6b6b] dark:text-[#8b8e95]'
                    }`}
                  >
                    <TxTypeIcon type="expense" />
                    <span>支出用</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => setFormType('income')}
                    className={`py-2 px-4 text-sm font-medium border flex items-center justify-center gap-2 cursor-pointer ${
                      formType === 'income'
                        ? 'border-[#2d6a4f] dark:border-[#74a88e] text-[#2d6a4f] dark:text-[#74a88e] bg-[#2d6a4f]/8 dark:bg-[#74a88e]/10'
                        : 'border-[#d6d3cc] dark:border-[#32363f] text-[#6b6b6b] dark:text-[#8b8e95]'
                    }`}
                  >
                    <TxTypeIcon type="income" />
                    <span>収入用</span>
                  </button>
                </div>
              </div>

              <div>
                <label
                  htmlFor="cat-name-input"
                  className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                >
                  カテゴリ名
                </label>
                <input
                  id="cat-name-input"
                  type="text"
                  required
                  maxLength={50}
                  value={formName}
                  onChange={(e) => setFormName(e.target.value)}
                  placeholder="例: 食費、給与"
                  className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm focus:outline-none"
                />
              </div>

              <div className="pt-3 border-t border-[#e2dfd9] dark:border-[#262930] flex justify-end gap-3">
                <button
                  type="button"
                  onClick={() => {
                    setAddOpen(false);
                    setEditTarget(null);
                  }}
                  className="px-4 py-2 text-sm border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                >
                  キャンセル
                </button>
                <button
                  type="submit"
                  disabled={submitting}
                  className="px-5 py-2 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] disabled:opacity-50 cursor-pointer"
                >
                  {submitting ? '保存中...' : editTarget ? '更新する' : '追加する'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}
