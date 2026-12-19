import test from 'node:test';
import assert from 'node:assert/strict';
import {
  computeDashboardAnalytics,
  computePeriodSummary,
  computeWalletBalances,
  computeWalletHistory,
  evaluatePasswordStrength,
  exportTransactionsToCsv,
  formatAxisYen,
  formatYen,
  parseImportedCsv,
  shiftYearMonth,
} from './ledger';
import type { Category, Transaction, Wallet } from '../types/ledger';

const wallets: Wallet[] = [
  { id: 'w1', name: '現金', type: 'cash', isActive: true, createdAt: '2026-01-01T00:00:00Z' },
  { id: 'w2', name: 'Suica', type: 'prepaid', isActive: true, createdAt: '2026-01-01T00:00:00Z' },
];

const categories: Category[] = [
  { id: 'c1', name: '給与', type: 'income' },
  { id: 'c2', name: '食費', type: 'expense' },
  { id: 'c3', name: '交通費', type: 'expense' },
];

const txs: Transaction[] = [
  {
    id: 't1',
    type: 'income',
    date: '2026-11-25',
    amount: 50000,
    walletId: 'w1',
    categoryId: 'c1',
    description: '11月分お小遣い',
    notes: '',
    createdAt: '2026-11-25T10:00:00Z',
  },
  {
    id: 't2',
    type: 'expense',
    date: '2026-12-01',
    amount: 1200,
    walletId: 'w1',
    categoryId: 'c2',
    description: 'ランチ',
    notes: '',
    createdAt: '2026-12-01T12:00:00Z',
  },
  {
    id: 't3',
    type: 'expense',
    date: '2026-12-03',
    amount: 800,
    walletId: 'w2',
    categoryId: 'c3',
    description: '電車代',
    notes: '',
    createdAt: '2026-12-03T09:00:00Z',
  },
  {
    id: 't4',
    type: 'income',
    date: '2026-12-10',
    amount: 5000,
    walletId: 'w2',
    categoryId: 'c1',
    description: 'チャージ還元',
    notes: '',
    createdAt: '2026-12-10T15:00:00Z',
  },
];

test('formatYen and formatAxisYen format Japanese yen cleanly', () => {
  assert.equal(formatYen(12500), '12,500円');
  assert.equal(formatAxisYen(0), '0');
  assert.equal(formatAxisYen(15000), '1.5万円');
  assert.equal(formatAxisYen(20000), '2万円');
  assert.equal(formatAxisYen(-3000), '-3千円');
});

test('shiftYearMonth rolls across year boundaries', () => {
  assert.deepEqual(shiftYearMonth(2026, 1, -1), { year: 2025, month: 12 });
  assert.deepEqual(shiftYearMonth(2026, 12, 1), { year: 2027, month: 1 });
});

test('computeWalletBalances sums income minus expense per wallet', () => {
  const balances = computeWalletBalances(wallets, txs);
  assert.equal(balances.w1, 48800);
  assert.equal(balances.w2, 4200);
});

test('computeDashboardAnalytics aggregates monthly and yearly metrics accurately', () => {
  const monthly = computeDashboardAnalytics(txs, categories, 'monthly', 2026, 12, '2026-12-18');
  assert.deepEqual(monthly.summary, {
    income: 5000,
    expense: 2000,
    balance: 3000,
    count: 3,
  });
  assert.equal(monthly.totalAssets, 53000);
  assert.equal(monthly.periodEndAssets, 53000);
  assert.equal(monthly.isCurrentPeriod, true);
  assert.equal(monthly.expCategories[0].name, '食費');
  assert.equal(monthly.expCategories[0].amount, 1200);
  assert.equal(monthly.dailySeries.length, 31);
  assert.equal(monthly.dailySeries[0].assets, 48800); // Dec 1: 50000 - 1200
  assert.equal(monthly.dailySeries[9].assets, 53000); // Dec 10: +5000

  const yearly = computeDashboardAnalytics(txs, categories, 'yearly', 2026, 12, '2026-12-18');
  assert.equal(yearly.summary.income, 55000);
  assert.equal(yearly.summary.expense, 2000);
  assert.equal(yearly.monthlySeries[10].assets, 50000);
  assert.equal(yearly.monthlySeries[11].assets, 53000);
});

test('computeWalletHistory computes running postBalance newest-first', () => {
  const hist = computeWalletHistory('w2', txs, categories);
  assert.equal(hist.length, 2);
  assert.equal(hist[0].id, 't4');
  assert.equal(hist[0].postBalance, 4200);
  assert.equal(hist[1].id, 't3');
  assert.equal(hist[1].postBalance, -800);
});

test('CSV export and import round-trip transactions accurately', () => {
  const csv = exportTransactionsToCsv(txs, wallets, categories);
  const parsed = parseImportedCsv(csv, wallets, categories);
  assert.equal(parsed.skippedRows, 0);
  assert.equal(parsed.transactions.length, 4);
  assert.equal(parsed.transactions[0].amount, 5000);
  assert.equal(parsed.transactions[0].type, 'income');
});

test('evaluatePasswordStrength scores weak, medium, and strong passwords', () => {
  assert.equal(evaluatePasswordStrength('').level, 'empty');
  assert.equal(evaluatePasswordStrength('abc').level, 'weak');
  assert.equal(evaluatePasswordStrength('Abcd1234').level, 'medium');
  assert.equal(evaluatePasswordStrength('Abcd1234!@#XYZ').level, 'strong');
});
