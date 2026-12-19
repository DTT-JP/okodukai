import {
  ArrowDownLeft,
  ArrowUpRight,
  Banknote,
  CreditCard,
  Gift,
  Monitor,
  Moon,
  Sun,
} from 'lucide-react';
import type { ThemeMode, TxType, WalletType } from '../types/ledger';

export function WalletTypeIcon({
  type,
  className = 'w-4 h-4',
}: {
  type: WalletType;
  className?: string;
}) {
  switch (type) {
    case 'cash':
      return <Banknote className={className} strokeWidth={1.6} aria-hidden="true" />;
    case 'prepaid':
      return <CreditCard className={className} strokeWidth={1.6} aria-hidden="true" />;
    case 'gift':
      return <Gift className={className} strokeWidth={1.6} aria-hidden="true" />;
  }
}

export function TxTypeIcon({
  type,
  className = 'w-3.5 h-3.5',
}: {
  type: TxType;
  className?: string;
}) {
  return type === 'income' ? (
    <ArrowDownLeft className={className} strokeWidth={1.75} aria-hidden="true" />
  ) : (
    <ArrowUpRight className={className} strokeWidth={1.75} aria-hidden="true" />
  );
}

export function ThemeModeIcon({
  mode,
  className = 'w-3.5 h-3.5',
}: {
  mode: ThemeMode;
  className?: string;
}) {
  if (mode === 'light') {
    return <Sun className={className} strokeWidth={1.6} aria-hidden="true" />;
  }
  if (mode === 'dark') {
    return <Moon className={className} strokeWidth={1.6} aria-hidden="true" />;
  }
  return <Monitor className={className} strokeWidth={1.6} aria-hidden="true" />;
}

export function themeModeLabel(mode: ThemeMode): string {
  switch (mode) {
    case 'system':
      return 'システム';
    case 'light':
      return 'ライト';
    case 'dark':
      return 'ダーク';
  }
}
