import { useCallback, useEffect, useRef, useState } from 'react';
import {
  AlertTriangle,
  BookOpen,
  CheckCircle2,
  Circle,
  Loader2,
  LogOut,
  RotateCcw,
  Shield,
} from 'lucide-react';
import { apiPost } from '../api/okodukaiApi';
import { ThemeModeIcon, themeModeLabel } from '../components/Icons';
import type { SessionPayload, ThemeMode } from '../types/ledger';

interface MigrateViewProps {
  session: SessionPayload | null;
  themeMode: ThemeMode;
  onCycleTheme: () => void;
  onComplete: (nextRoute: 'dashboard' | 'login') => Promise<void>;
  onSessionExpired: () => Promise<void>;
}

type StageState = 'pending' | 'active' | 'done';

interface MigrateApiStep {
  ok?: boolean;
  busy?: boolean;
  failed?: boolean;
  reason?: string;
  total?: number;
  done?: number;
  complete?: boolean;
  cells?: number;
  relogin?: boolean;
  redirect?: string;
}

const FAILURE_REASONS: Record<string, string> = {
  decrypt: '一部のデータを旧形式として読み取れませんでした。',
  verify: '変換後の値が元の値と一致しなかったため、安全のため中止しました。',
  conflict: '移行中にデータが変更されたため中止しました。',
  empty: '必須データが空のセルがあります。管理者に連絡してください。',
  system: 'サーバ側の処理に失敗しました。',
};

function fmtEta(sec: number): string {
  if (!Number.isFinite(sec) || sec < 0) return '算出中...';
  if (sec < 1) return 'まもなく完了';
  if (sec < 60) return `${Math.ceil(sec)} 秒`;
  return `${Math.ceil(sec / 60)} 分`;
}

export function MigrateView({
  session,
  themeMode,
  onCycleTheme,
  onComplete,
  onSessionExpired,
}: MigrateViewProps) {
  const [status, setStatus] = useState<'running' | 'done' | 'failed'>('running');
  const [stageCount, setStageCount] = useState<StageState>('active');
  const [stageConv, setStageConv] = useState<StageState>('pending');
  const [stageVerify, setStageVerify] = useState<StageState>('pending');
  const [doneCount, setDoneCount] = useState(0);
  const [totalCount, setTotalCount] = useState(0);
  const [etaText, setEtaText] = useState('残り時間を算出中...');
  const [elapsedText, setElapsedText] = useState('0 秒');
  const [failMsg, setFailMsg] = useState('');
  const [nextTarget, setNextTarget] = useState<'dashboard' | 'login'>('dashboard');

  const cancelledRef = useRef(false);

  const runMigration = useCallback(async () => {
    cancelledRef.current = false;
    setStatus('running');
    setStageCount('active');
    setStageConv('pending');
    setStageVerify('pending');
    setDoneCount(0);
    setTotalCount(0);
    setEtaText('残り時間を算出中...');
    setFailMsg('');

    const startT = performance.now();
    const sleep = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

    const postStep = async (step: 'mig_init' | 'mig_batch' | 'mig_commit') => {
      const res = await apiPost<MigrateApiStep>('migrate', { mig_step: step });
      if (res.status === 401) {
        await onSessionExpired();
        throw new Error('session');
      }
      return res.data;
    };

    try {
      let busy = 0;
      let initRes: MigrateApiStep;
      while (true) {
        if (cancelledRef.current) return;
        initRes = await postStep('mig_init');
        if (!initRes.busy) break;
        if (++busy > 40) {
          setFailMsg(FAILURE_REASONS.system);
          setStatus('failed');
          return;
        }
        await sleep(500);
      }

      if (initRes.failed || !initRes.ok) {
        setFailMsg(FAILURE_REASONS[initRes.reason || ''] || FAILURE_REASONS.system);
        setStatus('failed');
        return;
      }

      const total = Number(initRes.total ?? 0);
      setTotalCount(total);
      setStageCount('done');
      setStageConv(total > 0 ? 'active' : 'done');

      while (total > 0) {
        if (cancelledRef.current) return;
        const batch = await postStep('mig_batch');
        if (batch.busy) {
          if (++busy > 40) {
            setFailMsg(FAILURE_REASONS.system);
            setStatus('failed');
            return;
          }
          await sleep(500);
          continue;
        }
        if (batch.failed) {
          setFailMsg(FAILURE_REASONS[batch.reason || ''] || FAILURE_REASONS.system);
          setStatus('failed');
          return;
        }
        const curDone = Number(batch.done ?? 0);
        setDoneCount(curDone);
        const elapsedSec = (performance.now() - startT) / 1000;
        setEtaText(
          `残り時間: ${fmtEta((total - curDone) * (curDone > 0 ? elapsedSec / curDone : 0))}`
        );
        if (batch.complete) break;
      }

      setStageConv('done');
      setStageVerify('active');
      const commitRes = await postStep('mig_commit');
      if (commitRes.busy || commitRes.failed) {
        setFailMsg(FAILURE_REASONS[commitRes.reason || ''] || FAILURE_REASONS.system);
        setStatus('failed');
        return;
      }

      setStageVerify('done');
      setTotalCount(Number(commitRes.cells ?? total));
      setElapsedText(`${Math.round((performance.now() - startT) / 100) / 10} 秒`);
      const target =
        commitRes.relogin || String(commitRes.redirect || '').includes('login')
          ? 'login'
          : 'dashboard';
      setNextTarget(target);
      setStatus('done');
    } catch (err) {
      if (err instanceof Error && err.message === 'session') return;
      setFailMsg(FAILURE_REASONS.system);
      setStatus('failed');
    }
  }, [onSessionExpired]);

  useEffect(() => {
    void runMigration();
    return () => {
      cancelledRef.current = true;
    };
  }, [runMigration]);

  const pct = totalCount > 0 ? Math.min(100, Math.round((doneCount / totalCount) * 100)) : 100;

  const renderStageIcon = (st: StageState) => {
    if (st === 'done') {
      return <CheckCircle2 className="w-4 h-4 text-[#2d6a4f] dark:text-[#74a88e]" aria-hidden="true" />;
    }
    if (st === 'active') {
      return <Loader2 className="w-4 h-4 animate-spin text-[#171717] dark:text-[#ededef]" aria-hidden="true" />;
    }
    return <Circle className="w-4 h-4 text-[#8b8e95]" aria-hidden="true" />;
  };

  return (
    <div className="min-h-screen flex flex-col justify-between bg-[#faf9f7] dark:bg-[#111214] text-[#171717] dark:text-[#ededef] px-4 py-8">
      <div className="max-w-md w-full mx-auto flex items-center justify-between pb-4 border-b border-[#e2dfd9] dark:border-[#262930]">
        <div className="flex items-center gap-2">
          <BookOpen className="w-5 h-5" strokeWidth={1.7} aria-hidden="true" />
          <span className="font-display text-base font-bold tracking-tight">
            {session?.app_name || 'お小遣い帳'}
          </span>
        </div>
        <button
          type="button"
          onClick={onCycleTheme}
          className="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
        >
          <ThemeModeIcon mode={themeMode} />
          <span>{themeModeLabel(themeMode)}</span>
        </button>
      </div>

      <div className="max-w-md w-full mx-auto my-auto py-12 space-y-6">
        <div className="space-y-1">
          <div className="flex items-center gap-2 text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95]">
            <Shield className="w-4 h-4" aria-hidden="true" />
            <span>データ暗号化移行</span>
          </div>
          <h1 className="font-display text-2xl font-bold tracking-tight">
            データを移行しています
          </h1>
          <p className="text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
            {session?.pending_username
              ? `${session.pending_username} さんのデータを、改ざん検知付き暗号化形式に変換しています。`
              : 'データをより安全性の高い暗号化形式に変換しています。'}
          </p>
        </div>

        {status === 'running' && (
          <div className="space-y-5 pt-2 border-t border-[#e2dfd9] dark:border-[#262930]">
            <div className="divide-y divide-[#e2dfd9] dark:divide-[#262930] text-sm">
              <div className="py-3 flex items-center gap-3">
                {renderStageIcon(stageCount)}
                <span>データ量を確認中</span>
              </div>
              <div className="py-3 flex items-center gap-3">
                {renderStageIcon(stageConv)}
                <span>暗号化形式の変換</span>
              </div>
              <div className="py-3 flex items-center gap-3">
                {renderStageIcon(stageVerify)}
                <span>1件ずつ値の照合検証</span>
              </div>
            </div>

            <div className="space-y-2">
              <div className="h-[3px] w-full bg-[#e2dfd9] dark:bg-[#262930]">
                <div
                  className="h-full bg-[#171717] dark:bg-[#ededef] transition-all duration-150"
                  style={{ width: `${pct}%` }}
                />
              </div>
              <div className="flex items-center justify-between text-xs font-mono text-[#6b6b6b] dark:text-[#8b8e95]">
                <span>
                  {doneCount} / {totalCount} 件
                </span>
                <span>{etaText}</span>
              </div>
            </div>

            <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
              安全のため変換前のデータを退避しながら処理しています。ブラウザを閉じずにお待ちください。
            </p>
          </div>
        )}

        {status === 'done' && (
          <div className="space-y-5 pt-4 border-t border-[#2d6a4f]/40 dark:border-[#74a88e]/40">
            <div className="flex items-start gap-3">
              <CheckCircle2 className="w-5 h-5 text-[#2d6a4f] dark:text-[#74a88e] shrink-0 mt-0.5" />
              <div className="space-y-1">
                <div className="text-sm font-semibold text-[#2d6a4f] dark:text-[#74a88e]">
                  データ移行が完了しました
                </div>
                <div className="text-xs text-[#6b6b6b] dark:text-[#8b8e95] font-mono">
                  変換セル数: {totalCount} 件 · 所要時間: {elapsedText}
                </div>
              </div>
            </div>
            <button
              type="button"
              onClick={() => void onComplete(nextTarget)}
              className="w-full px-4 py-2.5 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] cursor-pointer"
            >
              続行してホームへ
            </button>
          </div>
        )}

        {status === 'failed' && (
          <div className="space-y-5 pt-4 border-t border-[#991b1b]/40 dark:border-[#c76d6d]/40">
            <div className="flex items-start gap-3">
              <AlertTriangle className="w-5 h-5 text-[#991b1b] dark:text-[#c76d6d] shrink-0 mt-0.5" />
              <div className="space-y-1 text-xs">
                <div className="text-sm font-semibold text-[#991b1b] dark:text-[#c76d6d]">
                  データの移行を完了できませんでした
                </div>
                <p>{failMsg}</p>
                <p className="text-[#6b6b6b] dark:text-[#8b8e95]">
                  お使いのデータは一切変更されていません（移行前のまま安全に保たれています）。
                </p>
              </div>
            </div>
            <div className="flex flex-col gap-2.5">
              <button
                type="button"
                onClick={() => void runMigration()}
                className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] cursor-pointer"
              >
                <RotateCcw className="w-4 h-4" aria-hidden="true" />
                <span>もう一度移行する</span>
              </button>
              <button
                type="button"
                onClick={async () => {
                  await apiPost('logout');
                  await onSessionExpired();
                }}
                className="w-full inline-flex items-center justify-center gap-2 px-4 py-2 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
              >
                <LogOut className="w-3.5 h-3.5" aria-hidden="true" />
                <span>ログアウト</span>
              </button>
            </div>
          </div>
        )}
      </div>

      <div className="max-w-md w-full mx-auto pt-4 border-t border-[#e2dfd9] dark:border-[#262930] text-center text-[11px] text-[#8b8e95]">
        Okodukai Ledger
      </div>
    </div>
  );
}
