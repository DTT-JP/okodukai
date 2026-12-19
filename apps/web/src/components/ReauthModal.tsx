import { useEffect, useState } from 'react';
import { KeyRound, ShieldCheck, Smartphone, X } from 'lucide-react';
import {
  apiPost,
  base64AnyToArrayBuffer,
  bufToBase64,
} from '../api/okodukaiApi';
import type { ReauthRequest } from '../types/ledger';

export interface ReauthSuccessData {
  downloaded?: boolean;
  filename?: string;
  purpose?: string;
  next_route?: string;
  confirm_delete?: number | string;
  reauth_done?: string;
}

interface ReauthModalProps {
  request: ReauthRequest | null;
  hasTotp: boolean;
  hasPasskey: boolean;
  reauthChallenge: string | null;
  passkeyIds: string[];
  rpId: string;
  requireUv: boolean;
  onClose: () => void;
  onChallengeUpdate: (challenge: string) => void;
  onSuccess: (result: ReauthSuccessData) => void;
}

export function ReauthModal({
  request,
  hasTotp,
  hasPasskey,
  reauthChallenge,
  passkeyIds,
  rpId,
  requireUv,
  onClose,
  onChallengeUpdate,
  onSuccess,
}: ReauthModalProps) {
  const [step, setStep] = useState<'choose' | 'totp' | 'passkey'>('choose');
  const [code, setCode] = useState('');
  const [error, setError] = useState('');
  const [pkStatus, setPkStatus] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!request) return;
    setStep('choose');
    setCode('');
    setError('');
    setPkStatus('');
    setBusy(false);
  }, [request]);

  if (!request) return null;

  const canPasskey =
    hasPasskey && typeof window !== 'undefined' && Boolean(window.PublicKeyCredential);

  const buildPayload = () => ({
    reauth_purpose: request.purpose,
    reauth_extra: request.extra ?? '',
    export_wallet_id: request.exportWalletId ?? '',
    export_period_from: request.exportPeriodFrom ?? '',
    export_period_to: request.exportPeriodTo ?? '',
  });

  const handleTotpSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    const cleaned = code.trim();
    if (!cleaned) {
      setError('認証コードを入力してください。');
      return;
    }
    setBusy(true);
    const res = await apiPost('reauth_totp_verify', {
      code: cleaned,
      ...buildPayload(),
    });
    setBusy(false);

    if (res.downloaded) {
      onSuccess({ downloaded: true, filename: res.filename, purpose: request.purpose });
      return;
    }
    if (!res.data?.ok) {
      if (res.data?.reauth_challenge) {
        onChallengeUpdate(res.data.reauth_challenge);
      }
      setError(res.data?.error || '認証に失敗しました。');
      return;
    }
    onSuccess({
      purpose: res.data.purpose,
      next_route: res.data.next_route,
      confirm_delete: res.data.confirm_delete,
      reauth_done: res.data.reauth_done,
    });
  };

  const handlePasskeySubmit = async () => {
    setError('');
    setPkStatus('');
    if (!canPasskey) {
      setError('このブラウザはパスキーに対応していません。');
      return;
    }
    if (!reauthChallenge) {
      setError('認証チャレンジが取得できません。画面を更新してください。');
      return;
    }
    setPkStatus('パスキーを確認中...');
    setBusy(true);
    try {
      const ch = base64AnyToArrayBuffer(reauthChallenge);
      if (!ch) throw new Error('Invalid challenge');

      const allowCredentials = passkeyIds
        .map((id) => {
          const buf = base64AnyToArrayBuffer(id);
          return buf ? ({ type: 'public-key', id: buf } as PublicKeyCredentialDescriptor) : null;
        })
        .filter((x): x is PublicKeyCredentialDescriptor => x !== null);

      const asr = (await navigator.credentials.get({
        publicKey: {
          challenge: ch,
          timeout: 120000,
          userVerification: requireUv ? 'required' : 'preferred',
          rpId,
          ...(allowCredentials.length > 0 ? { allowCredentials } : {}),
        },
      })) as PublicKeyCredential | null;

      if (!asr) {
        throw new Error('パスキー認証がキャンセルされました。');
      }

      const resp = asr.response as AuthenticatorAssertionResponse;
      const credentialPayload = {
        id: asr.id,
        rawId: bufToBase64(asr.rawId),
        response: {
          clientDataJSON: bufToBase64(resp.clientDataJSON),
          authenticatorData: bufToBase64(resp.authenticatorData),
          signature: bufToBase64(resp.signature),
          userHandle: resp.userHandle ? bufToBase64(resp.userHandle) : null,
        },
        type: asr.type,
      };

      const res = await apiPost('reauth_passkey_verify', {
        credential_json: JSON.stringify(credentialPayload),
        ...buildPayload(),
      });

      if (res.downloaded) {
        onSuccess({ downloaded: true, filename: res.filename, purpose: request.purpose });
        return;
      }
      if (!res.data?.ok) {
        if (res.data?.reauth_challenge) {
          onChallengeUpdate(res.data.reauth_challenge);
        }
        setError(res.data?.error || 'パスキー認証に失敗しました。');
        setPkStatus('');
        return;
      }
      onSuccess({
        purpose: res.data.purpose,
        next_route: res.data.next_route,
        confirm_delete: res.data.confirm_delete,
        reauth_done: res.data.reauth_done,
      });
    } catch (err) {
      const name = err instanceof Error ? err.name : '';
      const msgs: Record<string, string> = {
        NotAllowedError: 'キャンセルされました。',
        NotSupportedError: 'このデバイスはパスキーに対応していません。',
        SecurityError: 'セキュリティエラー（HTTPSが必要です）。',
        AbortError: 'タイムアウトしました。再度お試しください。',
        InvalidStateError: 'パスキーが見つかりません。',
      };
      setError(
        msgs[name] || (err instanceof Error ? err.message : 'パスキー認証に失敗しました。')
      );
      setPkStatus('');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div
      className="fixed inset-0 z-50 bg-black/50 flex items-end sm:items-center justify-center p-0 sm:p-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="reauth-modal-title"
    >
      <div className="w-full sm:max-w-md bg-[#faf9f7] dark:bg-[#141619] text-[#171717] dark:text-[#ededef] shadow-2xl">
        <div className="px-6 py-4 border-b border-[#e2dfd9] dark:border-[#262930] flex items-center justify-between">
          <div className="flex items-center gap-2">
            <ShieldCheck className="w-4 h-4" aria-hidden="true" />
            <h2 id="reauth-modal-title" className="font-display text-base font-bold">
              {request.title}
            </h2>
          </div>
          <button
            type="button"
            onClick={onClose}
            aria-label="認証ダイアログを閉じる"
            className="p-1.5 border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="px-6 py-5 space-y-5">
          <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
            {request.description}
          </p>

          {error && (
            <p
              role="alert"
              className="text-xs text-[#991b1b] dark:text-[#c76d6d] border-b border-[#991b1b]/40 pb-2"
            >
              {error}
            </p>
          )}

          {step === 'choose' && (
            <div className="space-y-3">
              {hasTotp && (
                <button
                  type="button"
                  onClick={() => {
                    setError('');
                    setStep('totp');
                  }}
                  className="w-full flex items-center gap-3 px-4 py-3 text-left border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] transition-colors cursor-pointer"
                >
                  <Smartphone className="w-4 h-4 shrink-0" aria-hidden="true" />
                  <div>
                    <div className="text-sm font-medium">認証アプリ（TOTP）・バックアップコード</div>
                    <div className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                      6桁のワンタイムコードまたはバックアップコードを入力
                    </div>
                  </div>
                </button>
              )}

              {canPasskey && (
                <button
                  type="button"
                  onClick={() => {
                    setError('');
                    setStep('passkey');
                  }}
                  className="w-full flex items-center gap-3 px-4 py-3 text-left border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] transition-colors cursor-pointer"
                >
                  <KeyRound className="w-4 h-4 shrink-0" aria-hidden="true" />
                  <div>
                    <div className="text-sm font-medium">パスキーで認証</div>
                    <div className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                      登録済みの生体認証・PIN・セキュリティキーを使用
                    </div>
                  </div>
                </button>
              )}

              {!hasTotp && !canPasskey && (
                <p className="text-xs text-[#991b1b] dark:text-[#c76d6d]">
                  再認証を実行するには、設定画面で2段階認証（TOTP）またはパスキーを有効にしてください。
                </p>
              )}

              <div className="pt-2 border-t border-[#e2dfd9] dark:border-[#262930] flex justify-end">
                <button
                  type="button"
                  onClick={onClose}
                  className="px-4 py-2 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                >
                  キャンセル
                </button>
              </div>
            </div>
          )}

          {step === 'totp' && (
            <form onSubmit={(e) => void handleTotpSubmit(e)} className="space-y-4">
              <div>
                <label
                  htmlFor="reauth-totp-input"
                  className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                >
                  認証コード（6桁）またはバックアップコード
                </label>
                <input
                  id="reauth-totp-input"
                  type="text"
                  required
                  maxLength={32}
                  autoFocus
                  placeholder="000000"
                  value={code}
                  onChange={(e) => setCode(e.target.value)}
                  className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-lg font-mono tracking-widest text-center focus:outline-none"
                />
              </div>
              <div className="pt-2 border-t border-[#e2dfd9] dark:border-[#262930] flex justify-end gap-3">
                <button
                  type="button"
                  onClick={() => setStep('choose')}
                  className="px-4 py-2 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                >
                  戻る
                </button>
                <button
                  type="submit"
                  disabled={busy}
                  className="px-5 py-2 text-xs font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] disabled:opacity-50 cursor-pointer"
                >
                  {busy ? '確認中...' : '認証して続行'}
                </button>
              </div>
            </form>
          )}

          {step === 'passkey' && (
            <div className="space-y-4">
              {pkStatus && (
                <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">{pkStatus}</p>
              )}
              <button
                type="button"
                disabled={busy}
                onClick={() => void handlePasskeySubmit()}
                className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] disabled:opacity-50 cursor-pointer"
              >
                <KeyRound className="w-4 h-4" aria-hidden="true" />
                <span>{busy ? '確認中...' : 'パスキーで認証する'}</span>
              </button>
              <div className="pt-2 border-t border-[#e2dfd9] dark:border-[#262930] flex justify-end">
                <button
                  type="button"
                  onClick={() => setStep('choose')}
                  className="px-4 py-2 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                >
                  戻る
                </button>
              </div>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
