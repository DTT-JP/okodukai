import type { ReactNode } from 'react';
import {
  AlertCircle,
  BookOpen,
  CheckCircle2,
  LayoutDashboard,
  ListOrdered,
  LogOut,
  Settings,
  Tags,
  User,
  Wallet,
  X,
} from 'lucide-react';
import type { AppPage, FlashMessage, ThemeMode } from '../types/ledger';
import { ThemeModeIcon, themeModeLabel } from './Icons';

interface AppShellProps {
  activePage: AppPage;
  username: string;
  themeMode: ThemeMode;
  flash: FlashMessage | null;
  onNavigate: (page: AppPage) => void;
  onCycleTheme: () => void;
  onLogout: () => void;
  onClearFlash: () => void;
  children: ReactNode;
}

const NAV_ITEMS: { id: AppPage; label: string; icon: typeof LayoutDashboard }[] = [
  { id: 'dashboard', label: 'ダッシュボード', icon: LayoutDashboard },
  { id: 'transactions', label: '収支明細', icon: ListOrdered },
  { id: 'wallets', label: 'ウォレット', icon: Wallet },
  { id: 'categories', label: 'カテゴリ', icon: Tags },
  { id: 'settings', label: '設定', icon: Settings },
];

export function AppShell({
  activePage,
  username,
  themeMode,
  flash,
  onNavigate,
  onCycleTheme,
  onLogout,
  onClearFlash,
  children,
}: AppShellProps) {
  const normalizedActive = activePage === 'wallet_detail' ? 'wallets' : activePage;

  return (
    <div className="min-h-screen flex flex-col md:flex-row bg-[#faf9f7] dark:bg-[#111214] text-[#171717] dark:text-[#ededef]">
      {/* Desktop Sidebar */}
      <aside className="hidden md:flex md:w-64 md:flex-col md:sticky md:top-0 md:h-screen shrink-0 border-r border-[#e2dfd9] dark:border-[#262930] bg-[#faf9f7] dark:bg-[#111214]">
        <div className="px-6 py-5 border-b border-[#e2dfd9] dark:border-[#262930] flex items-center gap-2.5">
          <BookOpen className="w-5 h-5 text-[#171717] dark:text-[#ededef]" strokeWidth={1.7} aria-hidden="true" />
          <span className="font-display text-base font-bold tracking-tight whitespace-nowrap">
            お小遣い帳
          </span>
        </div>

        <div className="px-6 py-3 border-b border-[#e2dfd9] dark:border-[#262930] flex items-center justify-between gap-2">
          <div className="flex items-center gap-2 min-w-0 text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
            <User className="w-3.5 h-3.5 shrink-0" strokeWidth={1.6} aria-hidden="true" />
            <span className="truncate">{username}</span>
          </div>
          <button
            type="button"
            onClick={onCycleTheme}
            aria-label={`テーマ切替（現在: ${themeModeLabel(themeMode)}）`}
            className="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] text-[#171717] dark:text-[#ededef] transition-colors whitespace-nowrap shrink-0 cursor-pointer"
          >
            <ThemeModeIcon mode={themeMode} />
            <span>{themeModeLabel(themeMode)}</span>
          </button>
        </div>

        <nav className="flex-1 py-4 px-3 space-y-1" aria-label="メインナビゲーション">
          {NAV_ITEMS.map((item) => {
            const Icon = item.icon;
            const isActive = normalizedActive === item.id;
            return (
              <button
                key={item.id}
                type="button"
                onClick={() => onNavigate(item.id)}
                className={`w-full flex items-center gap-3 px-3 py-2.5 text-sm transition-colors text-left whitespace-nowrap cursor-pointer border ${
                  isActive
                    ? 'border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] font-semibold'
                    : 'border-transparent text-[#525252] dark:text-[#a1a1aa] hover:text-[#171717] dark:hover:text-[#ededef] hover:border-[#e2dfd9] dark:hover:border-[#262930]'
                }`}
              >
                <Icon className="w-4 h-4 shrink-0" strokeWidth={1.65} aria-hidden="true" />
                <span>{item.label}</span>
              </button>
            );
          })}
        </nav>

        <div className="p-4 border-t border-[#e2dfd9] dark:border-[#262930]">
          <button
            type="button"
            onClick={onLogout}
            className="w-full flex items-center justify-center gap-2 px-3 py-2 text-xs font-medium border border-[#e2dfd9] dark:border-[#262930] text-[#525252] dark:text-[#a1a1aa] hover:text-[#991b1b] dark:hover:text-[#c76d6d] hover:border-[#991b1b] dark:hover:border-[#c76d6d] transition-colors whitespace-nowrap cursor-pointer"
          >
            <LogOut className="w-3.5 h-3.5" strokeWidth={1.6} aria-hidden="true" />
            <span>ログアウト</span>
          </button>
        </div>
      </aside>

      {/* Mobile Top Header (compact <= 52px) */}
      <header className="md:hidden sticky top-0 z-30 h-12 px-4 border-b border-[#e2dfd9] dark:border-[#262930] bg-[#faf9f7]/95 dark:bg-[#111214]/95 backdrop-blur-sm flex items-center justify-between gap-4">
        <div className="flex items-center gap-2 min-w-0">
          <BookOpen className="w-4 h-4 shrink-0" strokeWidth={1.7} aria-hidden="true" />
          <span className="font-display text-sm font-bold tracking-tight whitespace-nowrap">
            お小遣い帳
          </span>
        </div>
        <div className="flex items-center gap-2 shrink-0">
          <button
            type="button"
            onClick={onCycleTheme}
            aria-label={`テーマ切替（現在: ${themeModeLabel(themeMode)}）`}
            className="inline-flex items-center gap-1 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] text-[#171717] dark:text-[#ededef] whitespace-nowrap cursor-pointer"
          >
            <ThemeModeIcon mode={themeMode} />
            <span>{themeModeLabel(themeMode)}</span>
          </button>
          <button
            type="button"
            onClick={onLogout}
            aria-label="ログアウト"
            className="inline-flex items-center justify-center p-1.5 border border-[#d6d3cc] dark:border-[#32363f] text-[#525252] dark:text-[#a1a1aa] cursor-pointer"
          >
            <LogOut className="w-3.5 h-3.5" strokeWidth={1.6} />
          </button>
        </div>
      </header>

      {/* Main Content */}
      <main className="flex-1 min-w-0 pb-20 md:pb-10">
        <div className="max-w-[1100px] mx-auto px-4 sm:px-8 py-5 sm:py-7">
          {flash && (
            <div
              role="status"
              className={`mb-6 py-2.5 px-1 border-y flex items-center justify-between gap-3 text-sm ${
                flash.kind === 'success'
                  ? 'border-[#2d6a4f]/40 dark:border-[#74a88e]/40 text-[#2d6a4f] dark:text-[#74a88e]'
                  : 'border-[#991b1b]/40 dark:border-[#c76d6d]/40 text-[#991b1b] dark:text-[#c76d6d]'
              }`}
            >
              <div className="flex items-center gap-2 min-w-0">
                {flash.kind === 'success' ? (
                  <CheckCircle2 className="w-4 h-4 shrink-0" strokeWidth={1.7} aria-hidden="true" />
                ) : (
                  <AlertCircle className="w-4 h-4 shrink-0" strokeWidth={1.7} aria-hidden="true" />
                )}
                <span className="truncate">{flash.text}</span>
              </div>
              <button
                type="button"
                onClick={onClearFlash}
                aria-label="通知を閉じる"
                className="p-1 border border-transparent hover:border-current transition-colors cursor-pointer shrink-0"
              >
                <X className="w-3.5 h-3.5" strokeWidth={1.7} />
              </button>
            </div>
          )}

          {children}
        </div>
      </main>

      {/* Mobile Bottom Navigation (compact <= 56px) */}
      <nav
        aria-label="モバイルナビゲーション"
        className="md:hidden fixed bottom-0 left-0 right-0 z-30 h-14 border-t border-[#e2dfd9] dark:border-[#262930] bg-[#faf9f7]/95 dark:bg-[#111214]/95 backdrop-blur-sm grid grid-cols-5"
      >
        {NAV_ITEMS.map((item) => {
          const Icon = item.icon;
          const isActive = normalizedActive === item.id;
          return (
            <button
              key={item.id}
              type="button"
              onClick={() => onNavigate(item.id)}
              className={`flex flex-col items-center justify-center gap-0.5 text-[9px] tracking-tighter transition-colors cursor-pointer ${
                isActive
                  ? 'text-[#171717] dark:text-[#ededef] font-semibold bg-[#f2f0ec] dark:bg-[#181a1e]'
                  : 'text-[#6b6b6b] dark:text-[#8b8e95]'
              }`}
            >
              <Icon className="w-4 h-4" strokeWidth={isActive ? 2 : 1.5} aria-hidden="true" />
              <span className="whitespace-nowrap px-0.5">{item.label}</span>
            </button>
          );
        })}
      </nav>
    </div>
  );
}
