import { useState } from 'react';
import type { CategorySlice } from '../types/ledger';
import { formatAxisYen, formatYen } from '../utils/ledger';

export const EXPENSE_PALETTE_LIGHT = [
  '#9c4221',
  '#b4654a',
  '#9a7b4f',
  '#5c6670',
  '#475f77',
  '#7c5869',
  '#5f715d',
  '#8c7258',
];

export const EXPENSE_PALETTE_DARK = [
  '#c9856b',
  '#d49a82',
  '#bf9f71',
  '#8f98a3',
  '#7b94ad',
  '#a68293',
  '#889c86',
  '#b3987e',
];

export const INCOME_PALETTE_LIGHT = [
  '#2d6a4f',
  '#497d65',
  '#668f7c',
  '#3b536b',
  '#597287',
  '#758a82',
];

export const INCOME_PALETTE_DARK = [
  '#74a88e',
  '#8ab8a1',
  '#a1c7b4',
  '#7f9bb8',
  '#96b0c7',
  '#9eb2aa',
];

export function DonutBreakdownChart({
  slices,
  total,
  palette,
}: {
  slices: CategorySlice[];
  total: number;
  palette: string[];
}) {
  const [hoveredIdx, setHoveredIdx] = useState<number | null>(null);
  const size = 152;
  const center = size / 2;
  const radius = 58;
  const strokeWidth = 14;
  const circumference = 2 * Math.PI * radius;

  const safeTotal = Math.max(1, total);
  let cumulativeFraction = 0;

  const activeSlice = hoveredIdx !== null ? slices[hoveredIdx] : null;

  return (
    <div className="flex flex-col sm:flex-row items-start sm:items-center gap-6">
      <div className="relative w-[152px] h-[152px] shrink-0">
        <svg viewBox={`0 0 ${size} ${size}`} className="w-full h-full -rotate-90" role="img" aria-label="カテゴリ構成比グラフ">
          <circle
            cx={center}
            cy={center}
            r={radius}
            fill="none"
            stroke="currentColor"
            strokeWidth={strokeWidth}
            className="text-[#e6e3dd] dark:text-[#23262d]"
          />
          {slices.map((slice, idx) => {
            const fraction = slice.amount / safeTotal;
            const dashLength = Math.max(0, fraction * circumference);
            const dashOffset = -cumulativeFraction * circumference;
            cumulativeFraction += fraction;
            const color = palette[idx % palette.length];
            const isHovered = hoveredIdx === idx;
            return (
              <circle
                key={slice.name}
                cx={center}
                cy={center}
                r={radius}
                fill="none"
                stroke={color}
                strokeWidth={isHovered ? strokeWidth + 3 : strokeWidth}
                strokeDasharray={`${dashLength} ${circumference}`}
                strokeDashoffset={dashOffset}
                className="transition-all duration-150 cursor-pointer"
                onMouseEnter={() => setHoveredIdx(idx)}
                onMouseLeave={() => setHoveredIdx(null)}
              />
            );
          })}
        </svg>
        <div className="absolute inset-0 flex flex-col items-center justify-center text-center px-3 pointer-events-none">
          <span className="text-[11px] text-[#6b6b6b] dark:text-[#8b8e95] truncate max-w-[96px]">
            {activeSlice ? activeSlice.name : '合計'}
          </span>
          <span className="font-mono tabular-nums text-xs font-semibold text-[#171717] dark:text-[#ededef]">
            {activeSlice ? `${activeSlice.percentage.toFixed(1)}%` : formatYen(total)}
          </span>
        </div>
      </div>

      <div className="flex-1 w-full min-w-0 space-y-2.5">
        {slices.map((slice, idx) => {
          const color = palette[idx % palette.length];
          const isHovered = hoveredIdx === idx;
          return (
            <div
              key={slice.name}
              onMouseEnter={() => setHoveredIdx(idx)}
              onMouseLeave={() => setHoveredIdx(null)}
              className={`transition-opacity ${
                hoveredIdx !== null && !isHovered ? 'opacity-55' : 'opacity-100'
              }`}
            >
              <div className="flex items-baseline justify-between gap-3 text-xs mb-1">
                <div className="flex items-center gap-2 min-w-0">
                  <span
                    className="w-2 h-2 shrink-0 inline-block"
                    style={{ backgroundColor: color }}
                    aria-hidden="true"
                  />
                  <span className="truncate text-[#171717] dark:text-[#ededef] font-medium">
                    {slice.name}
                  </span>
                </div>
                <span className="font-mono tabular-nums text-[#525252] dark:text-[#a1a1aa] shrink-0">
                  {formatYen(slice.amount)}
                  <span className="ml-2 text-[#8b8e95]">
                    {slice.percentage.toFixed(1)}%
                  </span>
                </span>
              </div>
              <div className="h-[2px] w-full bg-[#e6e3dd] dark:bg-[#262930]">
                <div
                  className="h-full transition-all duration-200"
                  style={{
                    width: `${Math.max(2, Math.min(100, slice.percentage))}%`,
                    backgroundColor: color,
                  }}
                />
              </div>
            </div>
          );
        })}
      </div>
    </div>
  );
}

export interface TrendPoint {
  label: string;
  income: number;
  expense: number;
  assets: number | null;
}

export function ComboTrendChart({
  data,
  isDark,
  xTickStep = 1,
  assetLabel = '総資産',
}: {
  data: TrendPoint[];
  isDark: boolean;
  xTickStep?: number;
  assetLabel?: string;
}) {
  const [hoverIdx, setHoverIdx] = useState<number | null>(null);

  const width = 820;
  const height = 168;
  const padLeft = 56;
  const padRight = 58;
  const padTop = 14;
  const padBottom = 24;
  const plotW = width - padLeft - padRight;
  const plotH = height - padTop - padBottom;

  const maxBar = Math.max(
    1000,
    ...data.map((d) => Math.max(d.income, d.expense))
  );
  const barTicks = [0, maxBar * 0.5, maxBar];

  const assetValues = data
    .map((d) => d.assets)
    .filter((v): v is number => v !== null);
  const minAsset = assetValues.length ? Math.min(0, ...assetValues) : 0;
  const maxAsset = assetValues.length ? Math.max(1000, ...assetValues) : 1000;
  const assetSpan = Math.max(1, maxAsset - minAsset);

  const barToY = (v: number) => padTop + plotH - (v / maxBar) * plotH;
  const assetToY = (v: number) => padTop + plotH - ((v - minAsset) / assetSpan) * plotH;

  const slotW = plotW / Math.max(1, data.length);
  const barW = Math.max(2, Math.min(12, slotW * 0.3));

  const incomeColor = isDark ? '#74a88e' : '#2d6a4f';
  const expenseColor = isDark ? '#c9856b' : '#9c4221';
  const assetColor = isDark ? '#8da2c4' : '#3b4d6b';
  const gridColor = isDark ? '#262930' : '#e6e3dd';
  const axisTextColor = isDark ? '#8b8e95' : '#6b6b6b';

  const linePoints = data
    .map((d, i) => {
      if (d.assets === null) return null;
      const x = padLeft + i * slotW + slotW / 2;
      const y = assetToY(d.assets);
      return { x, y, i };
    })
    .filter((p): p is { x: number; y: number; i: number } => p !== null);

  const linePath = linePoints
    .map((p, idx) => `${idx === 0 ? 'M' : 'L'} ${p.x.toFixed(1)} ${p.y.toFixed(1)}`)
    .join(' ');

  const active = hoverIdx !== null ? data[hoverIdx] : null;

  return (
    <div>
      {/* Legend & Active Readout (line + text only, zero card boxes) */}
      <div className="flex flex-wrap items-center justify-between gap-3 mb-2 text-xs">
        <div className="flex items-center gap-5 text-[#525252] dark:text-[#a1a1aa]">
          <span className="inline-flex items-center gap-1.5">
            <span className="w-2.5 h-2.5 inline-block" style={{ backgroundColor: incomeColor }} />
            収入
          </span>
          <span className="inline-flex items-center gap-1.5">
            <span className="w-2.5 h-2.5 inline-block" style={{ backgroundColor: expenseColor }} />
            支出
          </span>
          <span className="inline-flex items-center gap-1.5">
            <span className="w-3 h-[2px] inline-block" style={{ backgroundColor: assetColor }} />
            {assetLabel}
          </span>
        </div>

        <div className="font-mono tabular-nums text-[#171717] dark:text-[#ededef] min-h-[18px]">
          {active ? (
            <span className="flex flex-wrap items-center gap-3">
              <span className="font-semibold">{active.label}</span>
              <span style={{ color: incomeColor }}>収入 {formatYen(active.income)}</span>
              <span style={{ color: expenseColor }}>支出 {formatYen(active.expense)}</span>
              {active.assets !== null && (
                <span style={{ color: assetColor }}>
                  {assetLabel} {formatYen(active.assets)}
                </span>
              )}
            </span>
          ) : (
            <span className="text-[#8b8e95]">グラフ上にカーソルを合わせると詳細を表示</span>
          )}
        </div>
      </div>

      <svg
        viewBox={`0 0 ${width} ${height}`}
        className="w-full h-auto overflow-visible"
        role="img"
        aria-label="推移グラフ"
        onMouseLeave={() => setHoverIdx(null)}
      >
        {/* Horizontal Grid Lines & Left/Right Axis Ticks */}
        {barTicks.map((tick, idx) => {
          const y = barToY(tick);
          const assetTick = minAsset + (assetSpan * idx) / 2;
          return (
            <g key={idx}>
              <line
                x1={padLeft}
                x2={width - padRight}
                y1={y}
                y2={y}
                stroke={gridColor}
                strokeWidth="1"
              />
              <text
                x={padLeft - 8}
                y={y + 3}
                textAnchor="end"
                fill={axisTextColor}
                fontSize="10"
                fontFamily="var(--font-mono)"
              >
                {formatAxisYen(Math.round(tick))}
              </text>
              <text
                x={width - padRight + 8}
                y={y + 3}
                textAnchor="start"
                fill={assetColor}
                fontSize="10"
                fontFamily="var(--font-mono)"
              >
                {formatAxisYen(Math.round(assetTick))}
              </text>
            </g>
          );
        })}

        {/* Hover Column Guide */}
        {hoverIdx !== null && (
          <line
            x1={padLeft + hoverIdx * slotW + slotW / 2}
            x2={padLeft + hoverIdx * slotW + slotW / 2}
            y1={padTop}
            y2={padTop + plotH}
            stroke={axisTextColor}
            strokeWidth="1"
            strokeDasharray="2 3"
          />
        )}

        {/* Bars */}
        {data.map((d, i) => {
          const cx = padLeft + i * slotW + slotW / 2;
          const incH = Math.max(0, plotH - (barToY(d.income) - padTop));
          const expH = Math.max(0, plotH - (barToY(d.expense) - padTop));
          const incY = barToY(d.income);
          const expY = barToY(d.expense);
          const showLabel = i % xTickStep === 0 || i === data.length - 1;

          return (
            <g
              key={d.label}
              onMouseEnter={() => setHoverIdx(i)}
              className="cursor-crosshair"
            >
              <rect
                x={padLeft + i * slotW}
                y={padTop}
                width={slotW}
                height={plotH}
                fill="transparent"
              />
              {d.income > 0 && (
                <rect
                  x={cx - barW - 1}
                  y={incY}
                  width={barW}
                  height={incH}
                  fill={incomeColor}
                  opacity={hoverIdx === null || hoverIdx === i ? 0.85 : 0.45}
                />
              )}
              {d.expense > 0 && (
                <rect
                  x={cx + 1}
                  y={expY}
                  width={barW}
                  height={expH}
                  fill={expenseColor}
                  opacity={hoverIdx === null || hoverIdx === i ? 0.85 : 0.45}
                />
              )}
              {showLabel && (
                <text
                  x={cx}
                  y={height - 6}
                  textAnchor="middle"
                  fill={axisTextColor}
                  fontSize="10"
                  fontFamily="var(--font-mono)"
                >
                  {d.label}
                </text>
              )}
            </g>
          );
        })}

        {/* Asset Line */}
        {linePath && (
          <path
            d={linePath}
            fill="none"
            stroke={assetColor}
            strokeWidth="1.75"
            className="pointer-events-none"
          />
        )}
        {linePoints.map((pt) => (
          <circle
            key={pt.i}
            cx={pt.x}
            cy={pt.y}
            r={hoverIdx === pt.i ? 4 : 2.2}
            fill={assetColor}
            className="pointer-events-none"
          />
        ))}
      </svg>
    </div>
  );
}
