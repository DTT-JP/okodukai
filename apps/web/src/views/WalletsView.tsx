import { useCallback, useEffect, useMemo, useState } from 'react';
import {
  Eye,
  EyeOff,
  LineChart,
  Pencil,
  Plus,
  RotateCw,
  Trash2,
  X,
} from 'lucide-react';
import { apiGet, apiPost, mapApiWallet } from '../api/okodukaiApi';
import { WalletTypeIcon } from '../components/Icons';
import type { ApiWalletRaw, ReauthRequest, Wallet, WalletType } from '../types/ledger';
import { formatYen, walletTypeLabel } from '../utils/ledger';

interface WalletsApiResponse {
  ok: boolean;
  wallets: ApiWalletRaw[];
  has_2fa: boolean;
  has_passkey: boolean;
  show_delete_confirm: boolean;
  confirm_delete_id: number | string;
  delete_wallet_name: string;
  error?: string;
}

interface WalletsViewProps {
  confirmDeleteId: string;
  refreshTick: number;
  onClearConfirmDelete: () => void;
  onOpenDetail: (walletId: string) => void;
  onOpenReauth: (req: ReauthRequest) => void;
  onFlash: (kind: 'success' | 'error', text: string) => void;
  onSessionExpired: () => void;
}

export function WalletsView({
  confirmDeleteId,
  refreshTick,
  onClearConfirmDelete,
  onOpenDetail,
  onOpenReauth,
  onFlash,
  onSessionExpired,
}: WalletsViewProps) {
  const [wallets, setWallets] = useState<Wallet[]>([]);
  const [hasAny2fa, setHasAny2fa] = useState(false);
  const [showDeleteConfirm, setShowDeleteConfirm] = useState(false);
  const [serverDeleteId, setServerDeleteId] = useState('');
  const [deleteWalletName, setDeleteWalletName] = useState('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const [addOpen, setAddOpen] = useState(false);
  const [editTarget, setEditTarget] = useState<Wallet | null>(null);
  const [submitting, setSubmitting] = useState(false);

  const [addType, setAddType] = useState<WalletType>('cash');
  const [addName, setAddName] = useState('');
  const [addGiftNumber, setAddGiftNumber] = useState('');

  const [editName, setEditName] = useState('');
  const [editGiftNumber, setEditGiftNumber] = useState('');

  const [deleteConfirmText, setDeleteConfirmText] = useState('');

  const loadWallets = useCallback(async () => {
    setLoading(true);
    setError('');
    const res = await apiGet<WalletsApiResponse>('wallets', {
      confirm_delete: confirmDeleteId || '',
    });
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (!res.data?.ok) {
      setError(res.data?.error || 'ウォレットの読み込みに失敗しました。');
      setLoading(false);
      return;
    }
    setWallets((res.data.wallets ?? []).map(mapApiWallet));
    setHasAny2fa(Boolean(res.data.has_2fa || res.data.has_passkey));
    setShowDeleteConfirm(Boolean(res.data.show_delete_confirm));
    setServerDeleteId(String(res.data.confirm_delete_id ?? ''));
    setDeleteWalletName(String(res.data.delete_wallet_name ?? ''));
    setLoading(false);
  }, [confirmDeleteId, onSessionExpired]);

  useEffect(() => {
    void loadWallets();
  }, [loadWallets, refreshTick]);

  const totalAssets = useMemo(
    () =>
      wallets
        .filter((w) => w.isActive)
        .reduce((acc, w) => acc + Number(w.balance ?? 0), 0),
    [wallets]
  );

  const openAddModal = () => {
    setAddType('cash');
    setAddName('');
    setAddGiftNumber('');
    setAddOpen(true);
  };

  const openEditModal = (w: Wallet) => {
    setEditTarget(w);
    setEditName(w.name);
    setEditGiftNumber(w.giftNumber ?? '');
  };

  const handleAddSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!addName.trim()) return;
    setSubmitting(true);
    const res = await apiPost('add_wallet', {
      type: addType,
      name: addName.trim(),
      gift_number: addType === 'gift' ? addGiftNumber.trim() : '',
    });
    setSubmitting(false);
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (res.data?.ok) {
      onFlash('success', res.data.message || 'ウォレットを追加しました。');
      setAddOpen(false);
      void loadWallets();
    } else {
      onFlash('error', res.data?.error || 'ウォレットの追加に失敗しました。');
    }
  };

  const handleEditSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editTarget || !editName.trim()) return;
    setSubmitting(true);
    const res = await apiPost('edit_wallet', {
      id: editTarget.id,
      name: editName.trim(),
      gift_number: editTarget.type === 'gift' ? editGiftNumber.trim() : '',
    });
    setSubmitting(false);
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (res.data?.ok) {
      onFlash('success', res.data.message || 'ウォレットを更新しました。');
      setEditTarget(null);
      void loadWallets();
    } else {
      onFlash('error', res.data?.error || 'ウォレットの更新に失敗しました。');
    }
  };

  const handleToggle = async (w: Wallet) => {
    const res = await apiPost('toggle_wallet', {
      id: w.id,
      is_active: w.isActive ? '' : '1',
    });
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (res.data?.ok) {
      void loadWallets();
    } else {
      onFlash('error', res.data?.error || '表示状態の切り替えに失敗しました。');
    }
  };

  const handleDeleteConfirmed = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!serverDeleteId) return;
    setSubmitting(true);
    const res = await apiPost('delete_wallet_confirmed', {
      wallet_id: serverDeleteId,
      confirm_text: deleteConfirmText,
    });
    setSubmitting(false);
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (res.data?.ok) {
      onFlash('success', res.data.message || 'ウォレットを削除しました。');
      setDeleteConfirmText('');
      onClearConfirmDelete();
      void loadWallets();
    } else {
      onFlash('error', res.data?.error || '削除に失敗しました。');
    }
  };

  const handleCancelDelete = async () => {
    await apiPost('cancel_wallet_delete');
    setDeleteConfirmText('');
    onClearConfirmDelete();
  };

  return (
    <div className="space-y-7">
      {/* Header */}
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold tracking-tight">
            ウォレット管理
          </h1>
          <p className="text-sm text-[#6b6b6b] dark:text-[#8b8e95] mt-1">
            現金・プリペイド・ギフトの管理 · 有効ウォレット合計{' '}
            <span className="font-mono tabular-nums font-semibold text-[#171717] dark:text-[#ededef]">
              {formatYen(totalAssets)}
            </span>
          </p>
        </div>

        <button
          type="button"
          onClick={openAddModal}
          className="inline-flex items-center gap-2 px-4 py-2 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] hover:opacity-90 transition-opacity whitespace-nowrap shrink-0 cursor-pointer"
        >
          <Plus className="w-4 h-4" strokeWidth={2} aria-hidden="true" />
          <span>ウォレットを追加</span>
        </button>
      </div>

      {/* Delete Confirmation Line Banner (post-reauth) */}
      {showDeleteConfirm && serverDeleteId && (
        <div className="py-5 border-y border-[#991b1b]/50 dark:border-[#c76d6d]/50 space-y-3">
          <div className="text-sm font-semibold text-[#991b1b] dark:text-[#c76d6d]">
            「{deleteWalletName}」削除の確認
          </div>
          <p className="text-xs text-[#525252] dark:text-[#a1a1aa]">
            このウォレットに紐づくすべての取引も同時に削除されます。確認のためウォレット名「
            <span className="font-semibold text-[#171717] dark:text-[#ededef]">
              {deleteWalletName}
            </span>
            」を入力してください。
          </p>
          <form onSubmit={(e) => void handleDeleteConfirmed(e)} className="flex flex-wrap items-center gap-3">
            <input
              type="text"
              value={deleteConfirmText}
              onChange={(e) => setDeleteConfirmText(e.target.value)}
              placeholder={deleteWalletName}
              required
              className="bg-transparent border-0 border-b border-[#991b1b]/60 dark:border-[#c76d6d]/60 py-1.5 text-sm font-mono focus:outline-none min-w-[200px]"
            />
            <button
              type="submit"
              disabled={submitting || deleteConfirmText.trim() !== deleteWalletName}
              className="px-4 py-1.5 text-xs font-semibold border border-[#991b1b] dark:border-[#c76d6d] text-[#991b1b] dark:text-[#c76d6d] disabled:opacity-40 cursor-pointer"
            >
              {submitting ? '削除中...' : '削除を実行'}
            </button>
            <button
              type="button"
              onClick={() => void handleCancelDelete()}
              className="px-4 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
            >
              キャンセル
            </button>
          </form>
        </div>
      )}

      {error && (
        <div className="py-4 border-b border-[#991b1b]/40 flex items-center justify-between gap-4">
          <p className="text-sm text-[#991b1b] dark:text-[#c76d6d]">{error}</p>
          <button
            type="button"
            onClick={() => void loadWallets()}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
          >
            <RotateCw className="w-3.5 h-3.5" aria-hidden="true" />
            <span>再読み込み</span>
          </button>
        </div>
      )}

      {loading && wallets.length === 0 ? (
        <div className="py-12 text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
          ウォレットを読み込み中...
        </div>
      ) : wallets.length === 0 ? (
        <div className="py-12 border-y border-[#e2dfd9] dark:border-[#262930] text-center space-y-3">
          <p className="text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
            登録されているウォレットがありません。
          </p>
          <button
            type="button"
            onClick={openAddModal}
            className="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
          >
            <Plus className="w-3.5 h-3.5" />
            <span>ウォレットを追加</span>
          </button>
        </div>
      ) : (
        <>
          {!hasAny2fa && (
            <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
              ウォレットの削除には、設定画面での2段階認証（TOTP）またはパスキー登録が必要です。
            </p>
          )}
          <div className="overflow-x-auto">
            <table className="w-full border border-[#e2dfd9] dark:border-[#262930] border-collapse text-sm">
              <thead>
                <tr className="border-b border-[#e2dfd9] dark:border-[#262930] bg-[#f2f0ec] dark:bg-[#181a1e] text-left text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                  <th className="py-2.5 px-3 font-medium">名称</th>
                  <th className="py-2.5 px-3 font-medium whitespace-nowrap">種別</th>
                  <th className="py-2.5 px-3 font-medium whitespace-nowrap hidden sm:table-cell">
                    状態
                  </th>
                  <th className="py-2.5 px-3 font-medium text-right whitespace-nowrap">残高</th>
                  <th className="py-2.5 px-3 font-medium text-right whitespace-nowrap">操作</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#e2dfd9] dark:divide-[#262930]">
                {wallets.map((w) => {
                  const bal = Number(w.balance ?? 0);
                  return (
                    <tr
                      key={w.id}
                      className={`hover:bg-[#f2f0ec]/60 dark:hover:bg-[#181a1e]/70 transition-colors ${
                        w.isActive ? '' : 'opacity-55'
                      }`}
                    >
                      <td className="py-3 px-3">
                        <div className="flex items-center gap-2 font-medium text-[#171717] dark:text-[#ededef]">
                          <WalletTypeIcon type={w.type} className="w-4 h-4 shrink-0 text-[#525252] dark:text-[#a1a1aa]" />
                          <span>{w.name}</span>
                        </div>
                        {w.type === 'gift' && w.giftNumber && (
                          <div className="mt-0.5 pl-6 text-xs font-mono text-[#6b6b6b] dark:text-[#8b8e95]">
                            {w.giftNumber}
                          </div>
                        )}
                      </td>
                      <td className="py-3 px-3 text-xs text-[#525252] dark:text-[#a1a1aa] whitespace-nowrap">
                        {walletTypeLabel(w.type)}
                      </td>
                      <td className="py-3 px-3 text-xs whitespace-nowrap hidden sm:table-cell">
                        <span
                          className={
                            w.isActive
                              ? 'text-[#2d6a4f] dark:text-[#74a88e]'
                              : 'text-[#6b6b6b] dark:text-[#8b8e95]'
                          }
                        >
                          {w.isActive ? '表示中' : '非表示'}
                        </span>
                      </td>
                      <td
                        className={`py-3 px-3 text-right font-mono tabular-nums font-semibold whitespace-nowrap ${
                          bal >= 0
                            ? 'text-[#2d6a4f] dark:text-[#74a88e]'
                            : 'text-[#991b1b] dark:text-[#c76d6d]'
                        }`}
                      >
                        {formatYen(bal)}
                      </td>
                      <td className="py-3 px-3 text-right whitespace-nowrap">
                        <div className="inline-flex items-center gap-1.5">
                          <button
                            type="button"
                            onClick={() => onOpenDetail(w.id)}
                            aria-label={`「${w.name}」の残高推移`}
                            className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium border border-[#171717] dark:border-[#ededef] hover:bg-[#171717] hover:text-[#faf9f7] dark:hover:bg-[#ededef] dark:hover:text-[#111214] transition-colors cursor-pointer"
                          >
                            <LineChart className="w-3 h-3" aria-hidden="true" />
                            <span>推移</span>
                          </button>
                          <button
                            type="button"
                            onClick={() => openEditModal(w)}
                            aria-label={`「${w.name}」を編集`}
                            className="inline-flex items-center gap-1 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
                          >
                            <Pencil className="w-3 h-3" aria-hidden="true" />
                            <span className="hidden sm:inline">編集</span>
                          </button>
                          <button
                            type="button"
                            onClick={() => void handleToggle(w)}
                            aria-label={`「${w.name}」を${w.isActive ? '非表示にする' : '表示する'}`}
                            className="inline-flex items-center gap-1 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
                          >
                            {w.isActive ? (
                              <EyeOff className="w-3 h-3" aria-hidden="true" />
                            ) : (
                              <Eye className="w-3 h-3" aria-hidden="true" />
                            )}
                            <span className="hidden md:inline">
                              {w.isActive ? '非表示' : '表示'}
                            </span>
                          </button>
                          <button
                            type="button"
                            disabled={!hasAny2fa}
                            title={hasAny2fa ? undefined : '2段階認証またはパスキー設定後に使用可能'}
                            onClick={() =>
                              onOpenReauth({
                                purpose: 'delete_wallet',
                                extra: w.id,
                                title: 'ウォレット削除の認証',
                                description: `「${w.name}」を削除するために本人確認を行ってください。`,
                              })
                            }
                            aria-label={`「${w.name}」を削除`}
                            className="inline-flex items-center gap-1 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] text-[#991b1b] dark:text-[#c76d6d] hover:border-[#991b1b] dark:hover:border-[#c76d6d] disabled:opacity-35 disabled:cursor-not-allowed cursor-pointer"
                          >
                            <Trash2 className="w-3 h-3" aria-hidden="true" />
                            <span className="hidden sm:inline">削除</span>
                          </button>
                        </div>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </>
      )}

      {/* Add Wallet Modal */}
      {addOpen && (
        <div
          className="fixed inset-0 z-50 bg-black/50 flex items-end sm:items-center justify-center p-0 sm:p-4"
          role="dialog"
          aria-modal="true"
          aria-labelledby="add-wallet-title"
        >
          <div className="w-full sm:max-w-md bg-[#faf9f7] dark:bg-[#141619] text-[#171717] dark:text-[#ededef] shadow-2xl">
            <div className="px-6 py-4 border-b border-[#e2dfd9] dark:border-[#262930] flex items-center justify-between">
              <h2 id="add-wallet-title" className="font-display text-base font-bold">
                ウォレットを追加
              </h2>
              <button
                type="button"
                onClick={() => setAddOpen(false)}
                aria-label="閉じる"
                className="p-1.5 border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
            <form onSubmit={(e) => void handleAddSubmit(e)} className="px-6 py-5 space-y-5">
              <div>
                <label
                  htmlFor="add-wallet-type"
                  className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                >
                  種別
                </label>
                <select
                  id="add-wallet-type"
                  value={addType}
                  onChange={(e) => setAddType(e.target.value as WalletType)}
                  className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm focus:outline-none"
                >
                  <option value="cash" className="bg-[#faf9f7] dark:bg-[#141619]">
                    現金
                  </option>
                  <option value="prepaid" className="bg-[#faf9f7] dark:bg-[#141619]">
                    プリペイド
                  </option>
                  <option value="gift" className="bg-[#faf9f7] dark:bg-[#141619]">
                    ギフト
                  </option>
                </select>
              </div>
              <div>
                <label
                  htmlFor="add-wallet-name"
                  className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                >
                  名称
                </label>
                <input
                  id="add-wallet-name"
                  type="text"
                  required
                  maxLength={50}
                  value={addName}
                  onChange={(e) => setAddName(e.target.value)}
                  placeholder="例: PayPay、図書カード"
                  className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm focus:outline-none"
                />
              </div>
              {addType === 'gift' && (
                <div>
                  <label
                    htmlFor="add-wallet-gift"
                    className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                  >
                    ギフト券番号（任意）
                  </label>
                  <input
                    id="add-wallet-gift"
                    type="text"
                    maxLength={50}
                    value={addGiftNumber}
                    onChange={(e) => setAddGiftNumber(e.target.value)}
                    placeholder="例: 1234-5678-9012"
                    className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm font-mono focus:outline-none"
                  />
                </div>
              )}
              <div className="pt-3 border-t border-[#e2dfd9] dark:border-[#262930] flex justify-end gap-3">
                <button
                  type="button"
                  onClick={() => setAddOpen(false)}
                  className="px-4 py-2 text-sm border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                >
                  キャンセル
                </button>
                <button
                  type="submit"
                  disabled={submitting}
                  className="px-5 py-2 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] disabled:opacity-50 cursor-pointer"
                >
                  {submitting ? '追加中...' : '追加する'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Edit Wallet Modal */}
      {editTarget && (
        <div
          className="fixed inset-0 z-50 bg-black/50 flex items-end sm:items-center justify-center p-0 sm:p-4"
          role="dialog"
          aria-modal="true"
          aria-labelledby="edit-wallet-title"
        >
          <div className="w-full sm:max-w-md bg-[#faf9f7] dark:bg-[#141619] text-[#171717] dark:text-[#ededef] shadow-2xl">
            <div className="px-6 py-4 border-b border-[#e2dfd9] dark:border-[#262930] flex items-center justify-between">
              <h2 id="edit-wallet-title" className="font-display text-base font-bold">
                ウォレットを編集
              </h2>
              <button
                type="button"
                onClick={() => setEditTarget(null)}
                aria-label="閉じる"
                className="p-1.5 border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
            <form onSubmit={(e) => void handleEditSubmit(e)} className="px-6 py-5 space-y-5">
              <div>
                <label
                  htmlFor="edit-wallet-name"
                  className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                >
                  名称
                </label>
                <input
                  id="edit-wallet-name"
                  type="text"
                  required
                  maxLength={50}
                  value={editName}
                  onChange={(e) => setEditName(e.target.value)}
                  className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm focus:outline-none"
                />
              </div>
              {editTarget.type === 'gift' && (
                <div>
                  <label
                    htmlFor="edit-wallet-gift"
                    className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                  >
                    ギフト券番号（任意）
                  </label>
                  <input
                    id="edit-wallet-gift"
                    type="text"
                    maxLength={50}
                    value={editGiftNumber}
                    onChange={(e) => setEditGiftNumber(e.target.value)}
                    className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm font-mono focus:outline-none"
                  />
                </div>
              )}
              <div className="pt-3 border-t border-[#e2dfd9] dark:border-[#262930] flex justify-end gap-3">
                <button
                  type="button"
                  onClick={() => setEditTarget(null)}
                  className="px-4 py-2 text-sm border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                >
                  キャンセル
                </button>
                <button
                  type="submit"
                  disabled={submitting}
                  className="px-5 py-2 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] disabled:opacity-50 cursor-pointer"
                >
                  {submitting ? '更新中...' : '更新する'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}
