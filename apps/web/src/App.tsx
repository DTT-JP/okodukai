/**
 * @license
 * SPDX-License-Identifier: Apache-2.0
 */

import { useCallback, useEffect, useState } from 'react';
import { apiGet, apiPost } from './api/okodukaiApi';
import { AppShell } from './components/AppShell';
import { ReauthModal, type ReauthSuccessData } from './components/ReauthModal';
import { TransactionDetailModal, TransactionModal } from './components/TransactionModals';
import type {
  AppPage,
  Category,
  DashboardViewMode,
  FlashMessage,
  ReauthRequest,
  SessionPayload,
  ThemeMode,
  Transaction,
  TxType,
  Wallet,
} from './types/ledger';
import { AuthView } from './views/AuthView';
import { CategoriesView } from './views/CategoriesView';
import { DashboardView } from './views/DashboardView';
import { MigrateView } from './views/MigrateView';
import { SettingsView } from './views/SettingsView';
import { TransactionsView } from './views/TransactionsView';
import { WalletDetailView } from './views/WalletDetailView';
import { WalletsView } from './views/WalletsView';

const THEME_STORAGE_KEY = 'kk_theme';

function loadStoredTheme(): ThemeMode {
  try {
    const raw = localStorage.getItem(THEME_STORAGE_KEY);
    if (raw === 'light' || raw === 'dark' || raw === 'system') return raw;
  } catch {
    // ignore storage errors
  }
  return 'system';
}

function hasStoredTheme(): boolean {
  try {
    return localStorage.getItem(THEME_STORAGE_KEY) !== null;
  } catch {
    // ストレージにアクセスできない環境では「保存済みなし」としてサーバーのテーマを適用する
    return false;
  }
}

function resolveTheme(mode: ThemeMode): 'light' | 'dark' {
  if (mode === 'light' || mode === 'dark') return mode;
  if (typeof window !== 'undefined' && window.matchMedia) {
    return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  }
  return 'light';
}

function applyThemeToDocument(mode: ThemeMode): 'light' | 'dark' {
  const resolved = resolveTheme(mode);
  const root = document.documentElement;
  root.classList.toggle('dark', resolved === 'dark');
  root.setAttribute('data-theme', resolved);
  return resolved;
}

function parseHashRoute(): {
  page: AppPage;
  params: URLSearchParams;
} {
  const raw = window.location.hash.replace(/^#\/?/, '');
  const [pathPart, queryPart = ''] = raw.split('?');
  const params = new URLSearchParams(queryPart);

  switch (pathPart) {
    case 'dashboard':
    case 'transactions':
    case 'wallets':
    case 'wallet_detail':
    case 'categories':
    case 'settings':
    case 'login':
    case 'register':
    case 'login_migrate':
      return { page: pathPart, params };
    default:
      return { page: 'dashboard', params };
  }
}

export default function App() {
  const now = new Date();
  const [themeMode, setThemeMode] = useState<ThemeMode>(() => loadStoredTheme());
  const [resolvedTheme, setResolvedTheme] = useState<'light' | 'dark'>(() =>
    applyThemeToDocument(loadStoredTheme())
  );

  const [session, setSession] = useState<SessionPayload | null>(null);
  const [sessionLoading, setSessionLoading] = useState(true);
  const [sessionError, setSessionError] = useState('');

  const initialRoute = parseHashRoute();
  const [page, setPage] = useState<AppPage>(initialRoute.page);
  const [dashView, setDashView] = useState<DashboardViewMode>('monthly');
  const [year, setYear] = useState<number>(now.getFullYear());
  const [month, setMonth] = useState<number>(now.getMonth() + 1);
  const [selectedWalletId, setSelectedWalletId] = useState<string>(
    () => initialRoute.params.get('wallet_id') ?? ''
  );
  const [confirmDeleteWalletId, setConfirmDeleteWalletId] = useState<string>(
    () => initialRoute.params.get('confirm_delete') ?? ''
  );
  const [settingsParams, setSettingsParams] = useState<{
    reauthDone: string;
    totp: string;
    k: string;
  }>(() => ({
    reauthDone: initialRoute.params.get('reauth_done') ?? '',
    totp: initialRoute.params.get('totp') ?? '',
    k: initialRoute.params.get('k') ?? '',
  }));

  const [flash, setFlash] = useState<FlashMessage | null>(null);
  const [refreshTick, setRefreshTick] = useState(0);

  const [catalogWallets, setCatalogWallets] = useState<Wallet[]>([]);
  const [catalogCategories, setCatalogCategories] = useState<Category[]>([]);

  const [txModalMode, setTxModalMode] = useState<'add' | 'edit' | null>(null);
  const [editingTx, setEditingTx] = useState<Transaction | null>(null);
  const [detailState, setDetailState] = useState<{
    tx: Transaction;
    wallet?: Wallet;
    categoryName: string;
  } | null>(null);
  const [reauthReq, setReauthReq] = useState<ReauthRequest | null>(null);

  const setTheme = useCallback((mode: ThemeMode) => {
    setThemeMode(mode);
    try {
      localStorage.setItem(THEME_STORAGE_KEY, mode);
    } catch {
      // ignore storage errors
    }
    setResolvedTheme(applyThemeToDocument(mode));
  }, []);

  const cycleTheme = useCallback(() => {
    const order: ThemeMode[] = ['system', 'light', 'dark'];
    const next = order[(order.indexOf(themeMode) + 1) % order.length];
    setTheme(next);
    if (session?.auth_state === 'authenticated') {
      void apiPost('save_theme', { theme: next });
    }
  }, [themeMode, setTheme, session?.auth_state]);

  useEffect(() => {
    setResolvedTheme(applyThemeToDocument(themeMode));
    if (themeMode !== 'system' || !window.matchMedia) return;
    const mq = window.matchMedia('(prefers-color-scheme: dark)');
    const handler = () => setResolvedTheme(applyThemeToDocument('system'));
    mq.addEventListener('change', handler);
    return () => mq.removeEventListener('change', handler);
  }, [themeMode]);

  const navigate = useCallback((nextPage: AppPage) => {
    setPage(nextPage);
    if (window.location.hash !== `#/${nextPage}`) {
      window.location.hash = `#/${nextPage}`;
    }
  }, []);

  const refreshSession = useCallback(async () => {
    try {
      setSessionError('');
      const res = await apiGet<SessionPayload>('session');
      if (!res.data || typeof res.data.auth_state !== 'string') {
        setSessionError(
          res.data?.error || 'APIサーバーに接続できませんでした。しばらく経ってから再試行してください。'
        );
        return;
      }

      const s = res.data as SessionPayload;
      setSession(s);
      if (s.flash?.message) {
        setFlash({
          kind: s.flash.type === 'success' ? 'success' : 'error',
          text: s.flash.message,
        });
      }
      if (s.auth_state === 'authenticated' && s.theme && !hasStoredTheme()) {
        setTheme(s.theme);
      }
    } finally {
      setSessionLoading(false);
    }
  }, [setTheme]);

  useEffect(() => {
    void refreshSession();
  }, [refreshSession]);

  useEffect(() => {
    const onHashChange = () => {
      const parsed = parseHashRoute();
      setPage(parsed.page);
      if (parsed.params.has('wallet_id')) {
        setSelectedWalletId(parsed.params.get('wallet_id') || '');
      }
      if (parsed.params.has('confirm_delete')) {
        setConfirmDeleteWalletId(parsed.params.get('confirm_delete') || '');
      }
      if (parsed.page === 'settings') {
        setSettingsParams({
          reauthDone: parsed.params.get('reauth_done') ?? '',
          totp: parsed.params.get('totp') ?? '',
          k: parsed.params.get('k') ?? '',
        });
      }
    };
    window.addEventListener('hashchange', onHashChange);
    return () => window.removeEventListener('hashchange', onHashChange);
  }, []);

  const handleFlash = useCallback((kind: 'success' | 'error', text: string) => {
    setFlash({ kind, text });
  }, []);

  const handleCatalogLoaded = useCallback((wallets: Wallet[], categories: Category[]) => {
    setCatalogWallets(wallets);
    setCatalogCategories(categories);
  }, []);

  const handleSessionExpired = useCallback(async () => {
    setFlash({
      kind: 'error',
      text: 'セッションの有効期限が切れました。再度ログインしてください。',
    });
    await refreshSession();
    navigate('login');
  }, [refreshSession, navigate]);

  const handleSessionUpdate = useCallback(
    (nextSession: SessionPayload, nextRoute?: string) => {
      setSession(nextSession);
      if (nextSession.auth_state === 'authenticated') {
        if (nextSession.theme && !hasStoredTheme()) {
          setTheme(nextSession.theme);
        }
        setRefreshTick((t) => t + 1);
        navigate(nextRoute === 'transactions' ? 'transactions' : 'dashboard');
      } else if (nextSession.auth_state === 'migrate') {
        navigate('login_migrate');
      } else if (nextSession.auth_state === '2fa') {
        navigate('login');
      } else {
        navigate('login');
      }
    },
    [navigate, setTheme]
  );

  const handleLogout = async () => {
    await apiPost('logout');
    setFlash({ kind: 'success', text: 'ログアウトしました。' });
    await refreshSession();
    navigate('login');
  };

  const handleTxSubmit = async (values: {
    type: TxType;
    date: string;
    amount: number;
    walletId: string;
    categoryId: string;
    description: string;
    notes: string;
  }): Promise<boolean> => {
    const [yStr, mStr] = values.date.split('-');
    const txYear = Number(yStr) || year;
    const txMonth = Number(mStr) || month;

    const action = txModalMode === 'edit' && editingTx ? 'edit_transaction' : 'add_transaction';
    const res = await apiPost(action, {
      ...(txModalMode === 'edit' && editingTx ? { id: editingTx.id } : {}),
      type: values.type,
      t_date: values.date,
      amount: values.amount,
      wallet_id: values.walletId,
      category_id: values.categoryId,
      description: values.description,
      notes: values.notes,
      year: txYear,
      month: txMonth,
    });

    if (res.status === 401 || res.data?.auth_state === 'login') {
      void handleSessionExpired();
      return false;
    }

    if (res.data?.ok) {
      setFlash({
        kind: 'success',
        text:
          res.data.message ||
          (txModalMode === 'edit' ? '取引を更新しました。' : '取引を追加しました。'),
      });
      setYear(txYear);
      setMonth(txMonth);
      setRefreshTick((t) => t + 1);
      return true;
    }

    setFlash({
      kind: 'error',
      text: res.data?.error || '取引の保存に失敗しました。',
    });
    return false;
  };

  const handleReauthSuccess = async (result: ReauthSuccessData) => {
    setReauthReq(null);
    await refreshSession();
    if (result.downloaded) {
      setFlash({
        kind: 'success',
        text: `CSVファイル（${result.filename || 'export.csv'}）をダウンロードしました。`,
      });
      return;
    }
    if (result.confirm_delete) {
      setConfirmDeleteWalletId(String(result.confirm_delete));
      navigate('wallets');
      setRefreshTick((t) => t + 1);
      return;
    }
    if (result.reauth_done) {
      setSettingsParams({
        reauthDone: result.reauth_done,
        totp: '',
        k: '',
      });
      navigate('settings');
      setRefreshTick((t) => t + 1);
      return;
    }
    setRefreshTick((t) => t + 1);
  };

  if (sessionLoading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-[#faf9f7] dark:bg-[#111214] text-[#6b6b6b] dark:text-[#8b8e95] text-sm">
        セッションを確認中...
      </div>
    );
  }

  if (sessionError && !session) {
    return (
      <div className="min-h-screen flex flex-col items-center justify-center gap-4 bg-[#faf9f7] dark:bg-[#111214] text-[#171717] dark:text-[#ededef] px-4">
        <p className="text-sm text-[#991b1b] dark:text-[#c76d6d]">{sessionError}</p>
        <button
          type="button"
          onClick={() => {
            setSessionLoading(true);
            void refreshSession();
          }}
          className="px-4 py-2 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
        >
          再試行
        </button>
      </div>
    );
  }

  const authState = session?.auth_state ?? 'login';

  if (authState === 'migrate') {
    return (
      <MigrateView
        session={session}
        themeMode={themeMode}
        onCycleTheme={cycleTheme}
        onComplete={async (nextTarget) => {
          await refreshSession();
          navigate(nextTarget);
        }}
        onSessionExpired={handleSessionExpired}
      />
    );
  }

  if (authState !== 'authenticated') {
    const authMode: 'login' | 'register' | '2fa' =
      authState === '2fa' ? '2fa' : page === 'register' ? 'register' : 'login';

    return (
      <AuthView
        mode={authMode}
        session={session}
        themeMode={themeMode}
        flash={flash}
        onCycleTheme={cycleTheme}
        onSwitchMode={(nextMode) => {
          setFlash(null);
          navigate(nextMode);
        }}
        onClearFlash={() => setFlash(null)}
        onFlash={handleFlash}
        onSessionUpdate={handleSessionUpdate}
        onReloadSession={refreshSession}
      />
    );
  }

  const activeAppPage: AppPage =
    page === 'login' || page === 'register' || page === 'login_migrate' ? 'dashboard' : page;

  return (
    <AppShell
      activePage={activeAppPage}
      username={session?.username ?? ''}
      themeMode={themeMode}
      flash={flash}
      onNavigate={(next) => {
        setFlash(null);
        if (next === 'settings') {
          setSettingsParams({ reauthDone: '', totp: '', k: '' });
        }
        navigate(next);
      }}
      onCycleTheme={cycleTheme}
      onLogout={() => void handleLogout()}
      onClearFlash={() => setFlash(null)}
    >
      {activeAppPage === 'dashboard' && (
        <DashboardView
          view={dashView}
          year={year}
          month={month}
          isDark={resolvedTheme === 'dark'}
          refreshTick={refreshTick}
          onChangePeriod={(nextView, nextYear, nextMonth) => {
            setDashView(nextView);
            setYear(nextYear);
            setMonth(nextMonth);
          }}
          onOpenQuickAdd={() => {
            setEditingTx(null);
            setTxModalMode('add');
          }}
          onCatalogLoaded={handleCatalogLoaded}
          onSessionExpired={() => void handleSessionExpired()}
        />
      )}

      {activeAppPage === 'transactions' && (
        <TransactionsView
          year={year}
          month={month}
          refreshTick={refreshTick}
          onChangeMonth={(nextYear, nextMonth) => {
            setYear(nextYear);
            setMonth(nextMonth);
          }}
          onOpenAdd={() => {
            setEditingTx(null);
            setTxModalMode('add');
          }}
          onOpenEdit={(tx) => {
            setEditingTx(tx);
            setTxModalMode('edit');
          }}
          onOpenDetail={(tx, wallet, categoryName) =>
            setDetailState({
              tx,
              wallet,
              categoryName: categoryName ?? tx.categoryName ?? '未分類',
            })
          }
          onCatalogLoaded={handleCatalogLoaded}
          onFlash={handleFlash}
          onSessionExpired={() => void handleSessionExpired()}
        />
      )}

      {activeAppPage === 'wallets' && (
        <WalletsView
          confirmDeleteId={confirmDeleteWalletId}
          refreshTick={refreshTick}
          onClearConfirmDelete={() => setConfirmDeleteWalletId('')}
          onOpenDetail={(wId) => {
            setSelectedWalletId(wId);
            navigate('wallet_detail');
          }}
          onOpenReauth={setReauthReq}
          onFlash={handleFlash}
          onSessionExpired={() => void handleSessionExpired()}
        />
      )}

      {activeAppPage === 'wallet_detail' && (
        <WalletDetailView
          selectedWalletId={selectedWalletId}
          onSelectWallet={setSelectedWalletId}
          onBackToWallets={() => navigate('wallets')}
          onSessionExpired={() => void handleSessionExpired()}
        />
      )}

      {activeAppPage === 'categories' && (
        <CategoriesView
          onFlash={handleFlash}
          onSessionExpired={() => void handleSessionExpired()}
        />
      )}

      {activeAppPage === 'settings' && (
        <SettingsView
          themeMode={themeMode}
          reauthDoneParam={settingsParams.reauthDone}
          totpParam={settingsParams.totp}
          totpKeyParam={settingsParams.k}
          refreshTick={refreshTick}
          onSelectTheme={setTheme}
          onSetSettingsParams={(next) =>
            setSettingsParams((prev) => ({
              reauthDone: next.reauthDone !== undefined ? next.reauthDone : prev.reauthDone,
              totp: next.totp !== undefined ? next.totp : prev.totp,
              k: next.k !== undefined ? next.k : prev.k,
            }))
          }
          onOpenReauth={setReauthReq}
          onFlash={handleFlash}
          onSessionExpired={() => void handleSessionExpired()}
        />
      )}

      <TransactionModal
        open={txModalMode !== null}
        mode={txModalMode ?? 'add'}
        initial={editingTx}
        wallets={catalogWallets}
        categories={catalogCategories}
        onClose={() => {
          setTxModalMode(null);
          setEditingTx(null);
        }}
        onSubmit={handleTxSubmit}
      />

      <TransactionDetailModal
        transaction={detailState?.tx ?? null}
        wallet={detailState?.wallet}
        categoryName={detailState?.categoryName ?? ''}
        onClose={() => setDetailState(null)}
      />

      <ReauthModal
        request={reauthReq}
        hasTotp={Boolean(session?.has_2fa)}
        hasPasskey={Boolean(session?.has_passkey)}
        reauthChallenge={session?.reauth_challenge ?? null}
        passkeyIds={session?.passkey_ids ?? []}
        rpId={session?.rp_id ?? ''}
        requireUv={Boolean(session?.require_uv)}
        onClose={() => setReauthReq(null)}
        onChallengeUpdate={(challenge) =>
          setSession((prev) => (prev ? { ...prev, reauth_challenge: challenge } : prev))
        }
        onSuccess={(res) => void handleReauthSuccess(res)}
      />
    </AppShell>
  );
}
