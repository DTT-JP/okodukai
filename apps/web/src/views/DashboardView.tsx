import { useCallback, useEffect, useState } from 'react';
import {
  ChevronLeft,
  ChevronRight,
  Landmark,
  Plus,
  RotateCw,
  Scale,
  TrendingDown,
  TrendingUp,
} from 'lucide-react';
import {
  apiGet,
  mapApiCategory,
  mapApiWallet,
  mapDashboardApi,
} from '../api/okodukaiApi';
import {
  ComboTrendChart,
  DonutBreakdownChart,
  EXPENSE_PALETTE_DARK,
  EXPENSE_PALETTE_LIGHT,
  INCOME_PALETTE_DARK,
  INCOME_PALETTE_LIGHT,
} from '../components/Charts';
import type {
  Category,
  DashboardAnalytics,
  DashboardApiRaw,
  DashboardViewMode,
  Wallet,
} from '../types/ledger';
import { formatSignedYen, formatYen, shiftYearMonth } from '../utils/ledger';

interface DashboardViewProps {
  view: DashboardViewMode;
  year: number;
  month: number;
  isDark: boolean;
  refreshTick: number;
  onChangePeriod: (view: DashboardViewMode, year: number, month: number) => void;
  onOpenQuickAdd: () => void;
  onCatalogLoaded: (wallets: Wallet[], categories: Category[]) => void;
  onSessionExpired: () => void;
}

export function DashboardView({
  view,
  year,
  month,
  isDark,
  refreshTick,
  onChangePeriod,
  onOpenQuickAdd,
  onCatalogLoaded,
  onSessionExpired,
}: DashboardViewProps) {
  const [analytics, setAnalytics] = useState<DashboardAnalytics | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const loadDashboard = useCallback(async () => {
    setLoading(true);
    setError('');
    const res = await apiGet<DashboardApiRaw>('dashboard', { view, year, month });
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (!res.data?.ok) {
      setError(res.data?.error || 'ダッシュボードの読み込みに失敗しました。');
      setLoading(false);
      return;
    }
    setAnalytics(mapDashboardApi(res.data));
    onCatalogLoaded(
      (res.data.wallets ?? []).map(mapApiWallet),
      (res.data.categories ?? []).map(mapApiCategory)
    );
    setLoading(false);
  }, [view, year, month, onCatalogLoaded, onSessionExpired]);

  useEffect(() => {
    void loadDashboard();
  }, [loadDashboard, refreshTick]);

  const prevM = shiftYearMonth(year, month, -1);
  const nextM = shiftYearMonth(year, month, 1);

  const expPalette = isDark ? EXPENSE_PALETTE_DARK : EXPENSE_PALETTE_LIGHT;
  const incPalette = isDark ? INCOME_PALETTE_DARK : INCOME_PALETTE_LIGHT;

  const periodTitle =
    analytics?.periodTitle ?? (view === 'monthly' ? `${year}年${month}月` : `${year}年`);

  return (
    <div className="space-y-6">
      {/* Page Header */}
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold tracking-tight">
            ダッシュボード
          </h1>
          <p className="text-sm text-[#6b6b6b] dark:text-[#8b8e95] mt-1">
            {periodTitle}の収支・資産サマリー
          </p>
        </div>

        <button
          type="button"
          onClick={onOpenQuickAdd}
          className="inline-flex items-center gap-2 px-4 py-2 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] hover:opacity-90 transition-opacity whitespace-nowrap shrink-0 cursor-pointer"
        >
          <Plus className="w-4 h-4" strokeWidth={2} aria-hidden="true" />
          <span>取引を追加</span>
        </button>
      </div>

      {/* View Mode & Period Navigation Bar */}
      <div className="flex flex-wrap items-center justify-between gap-4 pb-3 border-b border-[#e2dfd9] dark:border-[#262930]">
        <div className="inline-flex" role="group" aria-label="集計期間切替">
          <button
            type="button"
            onClick={() => onChangePeriod('monthly', year, month)}
            className={`px-3.5 py-1.5 text-xs font-medium border transition-colors whitespace-nowrap cursor-pointer ${
              view === 'monthly'
                ? 'border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214]'
                : 'border-[#d6d3cc] dark:border-[#32363f] text-[#525252] dark:text-[#a1a1aa] hover:border-[#171717] dark:hover:border-[#ededef]'
            }`}
          >
            月間
          </button>
          <button
            type="button"
            onClick={() => onChangePeriod('yearly', year, month)}
            className={`px-3.5 py-1.5 text-xs font-medium border -ml-px transition-colors whitespace-nowrap cursor-pointer ${
              view === 'yearly'
                ? 'border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214]'
                : 'border-[#d6d3cc] dark:border-[#32363f] text-[#525252] dark:text-[#a1a1aa] hover:border-[#171717] dark:hover:border-[#ededef]'
            }`}
          >
            年間
          </button>
        </div>

        <div className="flex items-center gap-3">
          <button
            type="button"
            onClick={() =>
              view === 'monthly'
                ? onChangePeriod('monthly', prevM.year, prevM.month)
                : onChangePeriod('yearly', year - 1, month)
            }
            className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] transition-colors whitespace-nowrap cursor-pointer"
          >
            <ChevronLeft className="w-3.5 h-3.5" aria-hidden="true" />
            <span>{view === 'monthly' ? '前月' : '前年'}</span>
          </button>

          <span className="font-display font-semibold text-sm sm:text-base font-mono tabular-nums min-w-[104px] text-center">
            {view === 'monthly' ? `${year}年 ${month}月` : `${year}年`}
          </span>

          <button
            type="button"
            onClick={() =>
              view === 'monthly'
                ? onChangePeriod('monthly', nextM.year, nextM.month)
                : onChangePeriod('yearly', year + 1, month)
            }
            className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] transition-colors whitespace-nowrap cursor-pointer"
          >
            <span>{view === 'monthly' ? '翌月' : '翌年'}</span>
            <ChevronRight className="w-3.5 h-3.5" aria-hidden="true" />
          </button>
        </div>
      </div>

      {error && (
        <div className="py-6 border-b border-[#991b1b]/40 dark:border-[#c76d6d]/40 flex flex-wrap items-center justify-between gap-4">
          <p className="text-sm text-[#991b1b] dark:text-[#c76d6d]">{error}</p>
          <button
            type="button"
            onClick={() => void loadDashboard()}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
          >
            <RotateCw className="w-3.5 h-3.5" aria-hidden="true" />
            <span>再読み込み</span>
          </button>
        </div>
      )}

      {loading && !analytics ? (
        <div className="py-12 text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
          データを読み込み中...
        </div>
      ) : (
        analytics && (
          <>
            {/* 4-Column Hairline-Divided KPI Strip */}
            <section
              aria-label="期間サマリー"
              className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 border-b border-[#e2dfd9] dark:border-[#262930] divide-y sm:divide-y-0 sm:divide-x divide-[#e2dfd9] dark:divide-[#262930]"
            >
              <div className="py-3.5 sm:px-5 first:sm:pl-0">
                <div className="flex items-center gap-2 text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5">
                  <TrendingUp className="w-3.5 h-3.5 text-[#2d6a4f] dark:text-[#74a88e]" aria-hidden="true" />
                  <span>収入</span>
                </div>
                <div className="font-mono tabular-nums text-2xl font-semibold text-[#2d6a4f] dark:text-[#74a88e]">
                  {formatYen(analytics.summary.income)}
                </div>
              </div>

              <div className="py-3.5 sm:px-5">
                <div className="flex items-center gap-2 text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5">
                  <TrendingDown className="w-3.5 h-3.5 text-[#9c4221] dark:text-[#c9856b]" aria-hidden="true" />
                  <span>支出</span>
                </div>
                <div className="font-mono tabular-nums text-2xl font-semibold text-[#9c4221] dark:text-[#c9856b]">
                  {formatYen(analytics.summary.expense)}
                </div>
              </div>

              <div className="py-3.5 sm:px-5 sm:border-t lg:border-t-0 border-[#e2dfd9] dark:border-[#262930]">
                <div className="flex items-center gap-2 text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5">
                  <Scale className="w-3.5 h-3.5 text-[#525252] dark:text-[#a1a1aa]" aria-hidden="true" />
                  <span>収支</span>
                </div>
                <div
                  className={`font-mono tabular-nums text-2xl font-semibold ${
                    analytics.summary.balance >= 0
                      ? 'text-[#2d6a4f] dark:text-[#74a88e]'
                      : 'text-[#9c4221] dark:text-[#c9856b]'
                  }`}
                >
                  {formatSignedYen(analytics.summary.balance)}
                </div>
              </div>

              {(() => {
                const dispAssets = analytics.isCurrentPeriod
                  ? analytics.totalAssets
                  : analytics.periodEndAssets;
                const assetLabel = analytics.isCurrentPeriod
                  ? '現在の総資産'
                  : view === 'monthly'
                    ? '月末時点の資産'
                    : '年末時点の資産';
                return (
                  <div className="py-3.5 sm:px-5 last:lg:pr-0 sm:border-t lg:border-t-0 border-[#e2dfd9] dark:border-[#262930]">
                    <div className="flex items-center gap-2 text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5">
                      <Landmark className="w-3.5 h-3.5 text-[#3b4d6b] dark:text-[#8da2c4]" aria-hidden="true" />
                      <span>{assetLabel}</span>
                    </div>
                    <div
                      className={`font-mono tabular-nums text-2xl font-semibold ${
                        dispAssets >= 0
                          ? 'text-[#171717] dark:text-[#ededef]'
                          : 'text-[#991b1b] dark:text-[#c76d6d]'
                      }`}
                    >
                      {formatYen(dispAssets)}
                    </div>
                  </div>
                );
              })()}
            </section>

            {/* Category Breakdowns */}
            <section className="grid grid-cols-1 lg:grid-cols-2 border-b border-[#e2dfd9] dark:border-[#262930] divide-y lg:divide-y-0 lg:divide-x divide-[#e2dfd9] dark:divide-[#262930]">
              <div className="pb-8 lg:pr-8">
                <div className="flex items-center gap-2 pb-3 mb-5 border-b border-[#e2dfd9] dark:border-[#262930]">
                  <TrendingDown className="w-4 h-4 text-[#9c4221] dark:text-[#c9856b]" aria-hidden="true" />
                  <h2 className="font-display text-sm font-semibold">カテゴリ別支出</h2>
                </div>
                {analytics.expCategories.length > 0 ? (
                  <DonutBreakdownChart
                    slices={analytics.expCategories}
                    total={analytics.summary.expense}
                    palette={expPalette}
                  />
                ) : (
                  <p className="py-8 text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
                    この期間の支出データはありません。
                  </p>
                )}
              </div>

              <div className="pt-8 lg:pt-0 pb-8 lg:pl-8">
                <div className="flex items-center gap-2 pb-3 mb-5 border-b border-[#e2dfd9] dark:border-[#262930]">
                  <TrendingUp className="w-4 h-4 text-[#2d6a4f] dark:text-[#74a88e]" aria-hidden="true" />
                  <h2 className="font-display text-sm font-semibold">カテゴリ別収入</h2>
                </div>
                {analytics.incCategories.length > 0 ? (
                  <DonutBreakdownChart
                    slices={analytics.incCategories}
                    total={analytics.summary.income}
                    palette={incPalette}
                  />
                ) : (
                  <p className="py-8 text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
                    この期間の収入データはありません。
                  </p>
                )}
              </div>
            </section>

            {/* Yearly Monthly Combo Chart */}
            <section className="pb-8 border-b border-[#e2dfd9] dark:border-[#262930]">
              <div className="flex items-center justify-between gap-2 pb-3 mb-4 border-b border-[#e2dfd9] dark:border-[#262930]">
                <h2 className="font-display text-sm font-semibold">
                  {year}年 月間推移（収入・支出・総資産）
                </h2>
                <span className="text-xs font-mono text-[#6b6b6b] dark:text-[#8b8e95]">
                  1月 – 12月
                </span>
              </div>
              <ComboTrendChart
                data={analytics.monthlySeries}
                isDark={isDark}
                xTickStep={1}
                assetLabel="総資産"
              />
            </section>

            {/* Daily Combo Chart (Monthly View Only) */}
            {view === 'monthly' && analytics.dailySeries.length > 0 && (
              <section className="pb-4">
                <div className="flex items-center justify-between gap-2 pb-3 mb-4 border-b border-[#e2dfd9] dark:border-[#262930]">
                  <h2 className="font-display text-sm font-semibold">
                    {year}年{month}月 日別推移（収入・支出・資産残高）
                  </h2>
                  <span className="text-xs font-mono text-[#6b6b6b] dark:text-[#8b8e95]">
                    日次
                  </span>
                </div>
                <ComboTrendChart
                  data={analytics.dailySeries}
                  isDark={isDark}
                  xTickStep={5}
                  assetLabel="資産残高"
                />
              </section>
            )}
          </>
        )
      )}
    </div>
  );
}
