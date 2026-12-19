import { useEffect, useState } from 'react';
import {
  ArrowLeft,
  BookOpen,
  KeyRound,
  Lock,
  LogIn,
  ShieldCheck,
  Smartphone,
  UserPlus,
} from 'lucide-react';
import {
  apiPost,
  base64AnyToArrayBuffer,
  bufToBase64,
} from '../api/okodukaiApi';
import { ThemeModeIcon, themeModeLabel } from '../components/Icons';
import type { FlashMessage, SessionPayload, ThemeMode } from '../types/ledger';

interface AuthViewProps {
  mode: 'login' | 'register' | '2fa';
  session: SessionPayload | null;
  themeMode: ThemeMode;
  flash: FlashMessage | null;
  onCycleTheme: () => void;
  onSwitchMode: (mode: 'login' | 'register') => void;
  onClearFlash: () => void;
  onFlash: (kind: 'success' | 'error', text: string) => void;
  onSessionUpdate: (next: SessionPayload, nextRoute?: string) => void;
  onReloadSession: () => Promise<void>;
}

type TwoFaStep = 'menu' | 'totp' | 'passkey' | 'backup';

export function AuthView({
  mode,
  session,
  themeMode,
  flash,
  onCycleTheme,
  onSwitchMode,
  onClearFlash,
  onFlash,
  onSessionUpdate,
  onReloadSession,
}: AuthViewProps) {
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [passwordConfirm, setPasswordConfirm] = useState('');
  const [showPw, setShowPw] = useState(false);
  const [showPwConfirm, setShowPwConfirm] = useState(false);
  const [error, setError] = useState('');
  const [submitting, setSubmitting] = useState(false);

  const [twoFaStep, setTwoFaStep] = useState<TwoFaStep>('menu');
  const [otpCode, setOtpCode] = useState('');
  const [backupCode, setBackupCode] = useState('');
  const [pkStatus, setPkStatus] = useState('');
  const [pkError, setPkError] = useState(false);

  useEffect(() => {
    setError('');
    setTwoFaStep('menu');
    setOtpCode('');
    setBackupCode('');
    setPkStatus('');
    setPkError(false);
  }, [mode]);

  const handleLoginOrRegister = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    onClearFlash();

    const trimmedUser = username.trim();
    if (trimmedUser.length < 3) {
      setError('ユーザー名は3文字以上で入力してください。');
      return;
    }

    if (mode === 'register') {
      if (password.length < 8) {
        setError('パスワードは8文字以上で入力してください。');
        return;
      }
      if (password !== passwordConfirm) {
        setError('確認用パスワードが一致しません。');
        return;
      }
      setSubmitting(true);
      const res = await apiPost('register', {
        username: trimmedUser,
        password,
        password_confirm: passwordConfirm,
      });
      setSubmitting(false);
      if (res.data?.ok) {
        setPassword('');
        setPasswordConfirm('');
        onFlash(
          'success',
          res.data.message || 'アカウントを登録しました。ログインしてください。'
        );
        onSwitchMode('login');
      } else {
        setError(res.data?.error || '登録に失敗しました。');
      }
      return;
    }

    if (!password) {
      setError('パスワードを入力してください。');
      return;
    }

    setSubmitting(true);
    const res = await apiPost('login', {
      username: trimmedUser,
      password,
    });
    setSubmitting(false);

    if (res.data?.ok && res.data.session) {
      setPassword('');
      onSessionUpdate(res.data.session, res.data.next_route);
    } else if (res.data?.ok) {
      setPassword('');
      await onReloadSession();
    } else {
      setError(res.data?.error || 'ログインに失敗しました。');
    }
  };

  const submitTwoFaCode = async (code: string) => {
    setError('');
    onClearFlash();
    const cleaned = code.trim();
    if (!cleaned) {
      setError('コードを入力してください。');
      return;
    }
    setSubmitting(true);
    const res = await apiPost('login_2fa_totp', { code: cleaned });
    setSubmitting(false);

    if (res.data?.ok && res.data.session) {
      onSessionUpdate(res.data.session, res.data.next_route);
    } else if (res.data?.ok) {
      await onReloadSession();
    } else {
      setError(res.data?.error || '認証に失敗しました。');
      if (res.data?.auth_state === 'login') {
        await onReloadSession();
      }
    }
  };

  const handlePasskey2fa = async () => {
    setError('');
    setPkError(false);
    if (typeof window === 'undefined' || !window.PublicKeyCredential) {
      setPkStatus('このブラウザはパスキーに対応していません。');
      setPkError(true);
      return;
    }
    if (!session?.login2fa_challenge) {
      setPkStatus('認証チャレンジの取得に失敗しました。再読み込みしてください。');
      setPkError(true);
      return;
    }

    setPkStatus('認証中...');
    setSubmitting(true);
    try {
      const ch = base64AnyToArrayBuffer(session.login2fa_challenge);
      if (!ch) throw new Error('Invalid challenge');

      const allowCredentials = (session.login_tf?.passkey_ids ?? [])
        .map((id) => {
          const buf = base64AnyToArrayBuffer(id);
          return buf ? ({ type: 'public-key', id: buf } as PublicKeyCredentialDescriptor) : null;
        })
        .filter((x): x is PublicKeyCredentialDescriptor => x !== null);

      const asr = (await navigator.credentials.get({
        publicKey: {
          challenge: ch,
          timeout: 120000,
          userVerification: session.require_uv ? 'required' : 'preferred',
          rpId: session.rp_id,
          ...(allowCredentials.length > 0 ? { allowCredentials } : {}),
        },
      })) as PublicKeyCredential | null;

      if (!asr) {
        throw new Error('パスキー認証がキャンセルされました。');
      }

      const resp = asr.response as AuthenticatorAssertionResponse;
      const payload = {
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

      const res = await apiPost('login_2fa_passkey', {
        credential_json: JSON.stringify(payload),
      });

      if (res.data?.ok && res.data.session) {
        onSessionUpdate(res.data.session, res.data.next_route);
      } else if (res.data?.ok) {
        await onReloadSession();
      } else {
        if (res.data?.session) {
          onSessionUpdate(res.data.session);
        }
        setPkStatus(res.data?.error || 'パスキー認証に失敗しました。');
        setPkError(true);
      }
    } catch (err) {
      const name = err instanceof Error ? err.name : '';
      const msgs: Record<string, string> = {
        NotAllowedError: 'キャンセルされました。',
        NotSupportedError: 'このデバイスはパスキーに対応していません。',
        SecurityError: 'セキュリティエラー（HTTPSが必要です）。',
        AbortError: 'タイムアウトしました。',
      };
      setPkStatus(
        msgs[name] || (err instanceof Error ? err.message : 'パスキー認証に失敗しました。')
      );
      setPkError(true);
    } finally {
      setSubmitting(false);
    }
  };

  const handleBackToLogin = async () => {
    setSubmitting(true);
    await apiPost('logout');
    setSubmitting(false);
    await onReloadSession();
  };

  const tf = session?.login_tf;
  const hasTotp = tf?.has_totp ?? true;
  const hasPasskey = Boolean(
    tf?.has_passkey && typeof window !== 'undefined' && window.PublicKeyCredential
  );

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
          aria-label={`テーマ切替（現在: ${themeModeLabel(themeMode)}）`}
          className="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
        >
          <ThemeModeIcon mode={themeMode} />
          <span>{themeModeLabel(themeMode)}</span>
        </button>
      </div>

      <div className="max-w-md w-full mx-auto my-auto py-12 space-y-6">
        {mode === '2fa' ? (
          <>
            <div className="space-y-1">
              <div className="flex items-center gap-2 text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95]">
                <ShieldCheck className="w-4 h-4" aria-hidden="true" />
                <span>2段階認証</span>
              </div>
              <h1 className="font-display text-2xl font-bold tracking-tight">
                本人確認の続行
              </h1>
              <p className="text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
                認証方法を選択してログインを完了してください
              </p>
            </div>

            {error && (
              <p role="alert" className="text-xs text-[#991b1b] dark:text-[#c76d6d] border-b border-[#991b1b]/40 pb-2">
                {error}
              </p>
            )}

            {twoFaStep === 'menu' && (
              <div className="space-y-3">
                {hasTotp && (
                  <button
                    type="button"
                    onClick={() => setTwoFaStep('totp')}
                    className="w-full flex items-center gap-3 px-4 py-3 text-left border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] transition-colors cursor-pointer"
                  >
                    <Smartphone className="w-4 h-4 shrink-0" aria-hidden="true" />
                    <div>
                      <div className="text-sm font-medium">認証アプリ（6桁コード）</div>
                      <div className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                        TOTPアプリに表示されたワンタイムコードを入力
                      </div>
                    </div>
                  </button>
                )}

                {hasPasskey && (
                  <button
                    type="button"
                    onClick={() => setTwoFaStep('passkey')}
                    className="w-full flex items-center gap-3 px-4 py-3 text-left border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] transition-colors cursor-pointer"
                  >
                    <KeyRound className="w-4 h-4 shrink-0" aria-hidden="true" />
                    <div>
                      <div className="text-sm font-medium">パスキー認証</div>
                      <div className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                        生体認証・PIN・セキュリティキーを使用
                      </div>
                    </div>
                  </button>
                )}

                {hasTotp && (
                  <button
                    type="button"
                    onClick={() => setTwoFaStep('backup')}
                    className="w-full flex items-center gap-3 px-4 py-3 text-left border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] transition-colors cursor-pointer"
                  >
                    <Lock className="w-4 h-4 shrink-0" aria-hidden="true" />
                    <div>
                      <div className="text-sm font-medium">バックアップコードで認証</div>
                      <div className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                        発行済みの予備コードを使用
                      </div>
                    </div>
                  </button>
                )}

                <div className="pt-4 border-t border-[#e2dfd9] dark:border-[#262930]">
                  <button
                    type="button"
                    disabled={submitting}
                    onClick={handleBackToLogin}
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
                  >
                    <ArrowLeft className="w-3.5 h-3.5" aria-hidden="true" />
                    <span>別のアカウントでログイン</span>
                  </button>
                </div>
              </div>
            )}

            {twoFaStep === 'totp' && (
              <form
                onSubmit={(e) => {
                  e.preventDefault();
                  void submitTwoFaCode(otpCode);
                }}
                className="space-y-5"
              >
                <div>
                  <label
                    htmlFor="twofa-totp-code"
                    className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                  >
                    認証コード（6桁）
                  </label>
                  <input
                    id="twofa-totp-code"
                    type="text"
                    inputMode="numeric"
                    autoComplete="one-time-code"
                    maxLength={6}
                    required
                    autoFocus
                    placeholder="000000"
                    value={otpCode}
                    onChange={(e) => setOtpCode(e.target.value)}
                    className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-2xl font-mono tracking-[0.35em] text-center focus:outline-none"
                  />
                </div>
                <div className="flex gap-3">
                  <button
                    type="button"
                    onClick={() => setTwoFaStep('menu')}
                    className="px-4 py-2 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                  >
                    戻る
                  </button>
                  <button
                    type="submit"
                    disabled={submitting}
                    className="flex-1 px-4 py-2 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] disabled:opacity-50 cursor-pointer"
                  >
                    {submitting ? '確認中...' : '認証する'}
                  </button>
                </div>
              </form>
            )}

            {twoFaStep === 'passkey' && (
              <div className="space-y-4">
                <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                  登録済みパスキーを使用して本人確認を行います。
                </p>
                {pkStatus && (
                  <p
                    className={`text-xs ${
                      pkError
                        ? 'text-[#991b1b] dark:text-[#c76d6d]'
                        : 'text-[#6b6b6b] dark:text-[#8b8e95]'
                    }`}
                  >
                    {pkStatus}
                  </p>
                )}
                <button
                  type="button"
                  disabled={submitting}
                  onClick={() => void handlePasskey2fa()}
                  className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] disabled:opacity-50 cursor-pointer"
                >
                  <KeyRound className="w-4 h-4" aria-hidden="true" />
                  <span>パスキーで認証する</span>
                </button>
                <button
                  type="button"
                  onClick={() => setTwoFaStep('menu')}
                  className="w-full px-4 py-2 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                >
                  戻る
                </button>
              </div>
            )}

            {twoFaStep === 'backup' && (
              <form
                onSubmit={(e) => {
                  e.preventDefault();
                  void submitTwoFaCode(backupCode);
                }}
                className="space-y-5"
              >
                <div>
                  <label
                    htmlFor="twofa-backup-code"
                    className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                  >
                    バックアップコード
                  </label>
                  <input
                    id="twofa-backup-code"
                    type="text"
                    required
                    maxLength={32}
                    autoFocus
                    placeholder="例: AABBCCDD"
                    value={backupCode}
                    onChange={(e) => setBackupCode(e.target.value)}
                    className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-lg font-mono tracking-widest text-center focus:outline-none"
                  />
                </div>
                <div className="flex gap-3">
                  <button
                    type="button"
                    onClick={() => setTwoFaStep('menu')}
                    className="px-4 py-2 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                  >
                    戻る
                  </button>
                  <button
                    type="submit"
                    disabled={submitting}
                    className="flex-1 px-4 py-2 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] disabled:opacity-50 cursor-pointer"
                  >
                    {submitting ? '確認中...' : '認証する'}
                  </button>
                </div>
              </form>
            )}
          </>
        ) : (
          <>
            <div className="space-y-1">
              <h1 className="font-display text-2xl font-bold tracking-tight">
                {mode === 'login' ? 'ログイン' : '新規アカウント登録'}
              </h1>
              <p className="text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
                {mode === 'login'
                  ? 'ユーザー名とパスワードでサインインします'
                  : '新しいアカウントを登録します'}
              </p>
            </div>

            {flash && (
              <p
                role="status"
                className={`text-xs border-b pb-2 ${
                  flash.kind === 'success'
                    ? 'text-[#2d6a4f] dark:text-[#74a88e] border-[#2d6a4f]/40'
                    : 'text-[#991b1b] dark:text-[#c76d6d] border-[#991b1b]/40'
                }`}
              >
                {flash.text}
              </p>
            )}

            {error && (
              <p
                role="alert"
                className="text-xs text-[#991b1b] dark:text-[#c76d6d] border-b border-[#991b1b]/40 pb-2"
              >
                {error}
              </p>
            )}

            <form onSubmit={(e) => void handleLoginOrRegister(e)} className="space-y-5">
              <div>
                <label
                  htmlFor="auth-username"
                  className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                >
                  ユーザー名{mode === 'register' ? '（3〜50文字）' : ''}
                </label>
                <input
                  id="auth-username"
                  type="text"
                  required
                  minLength={3}
                  maxLength={50}
                  value={username}
                  onChange={(e) => setUsername(e.target.value)}
                  autoComplete="username"
                  className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm focus:outline-none"
                />
              </div>

              <div>
                <label
                  htmlFor="auth-password"
                  className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                >
                  パスワード{mode === 'register' ? '（8文字以上）' : ''}
                </label>
                <div className="flex items-center gap-2 border-b border-[#d6d3cc] dark:border-[#32363f] focus-within:border-[#171717] dark:focus-within:border-[#ededef]">
                  <input
                    id="auth-password"
                    type={showPw ? 'text' : 'password'}
                    required
                    minLength={mode === 'register' ? 8 : undefined}
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    autoComplete={mode === 'login' ? 'current-password' : 'new-password'}
                    className="w-full bg-transparent py-2 text-sm focus:outline-none"
                  />
                  <button
                    type="button"
                    onClick={() => setShowPw((s) => !s)}
                    className="px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] shrink-0 cursor-pointer mb-1"
                  >
                    {showPw ? '隠す' : '表示'}
                  </button>
                </div>
              </div>

              {mode === 'register' && (
                <div>
                  <label
                    htmlFor="auth-password-confirm"
                    className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
                  >
                    パスワード（確認）
                  </label>
                  <div className="flex items-center gap-2 border-b border-[#d6d3cc] dark:border-[#32363f] focus-within:border-[#171717] dark:focus-within:border-[#ededef]">
                    <input
                      id="auth-password-confirm"
                      type={showPwConfirm ? 'text' : 'password'}
                      required
                      minLength={8}
                      value={passwordConfirm}
                      onChange={(e) => setPasswordConfirm(e.target.value)}
                      autoComplete="new-password"
                      className="w-full bg-transparent py-2 text-sm focus:outline-none"
                    />
                    <button
                      type="button"
                      onClick={() => setShowPwConfirm((s) => !s)}
                      className="px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] shrink-0 cursor-pointer mb-1"
                    >
                      {showPwConfirm ? '隠す' : '表示'}
                    </button>
                  </div>
                </div>
              )}

              <div className="pt-2">
                <button
                  type="submit"
                  disabled={submitting}
                  className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] disabled:opacity-50 cursor-pointer"
                >
                  {mode === 'login' ? (
                    <LogIn className="w-4 h-4" aria-hidden="true" />
                  ) : (
                    <UserPlus className="w-4 h-4" aria-hidden="true" />
                  )}
                  <span>
                    {submitting
                      ? '処理中...'
                      : mode === 'login'
                        ? 'ログイン'
                        : 'アカウントを作成'}
                  </span>
                </button>
              </div>
            </form>

            <div className="pt-4 border-t border-[#e2dfd9] dark:border-[#262930] text-center text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
              {mode === 'login' ? (
                <button
                  type="button"
                  onClick={() => onSwitchMode('register')}
                  className="px-3 py-1.5 border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] text-[#171717] dark:text-[#ededef] cursor-pointer"
                >
                  新規アカウント登録へ
                </button>
              ) : (
                <button
                  type="button"
                  onClick={() => onSwitchMode('login')}
                  className="px-3 py-1.5 border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] text-[#171717] dark:text-[#ededef] cursor-pointer"
                >
                  既存のアカウントでログインへ
                </button>
              )}
            </div>
          </>
        )}
      </div>

      <div className="max-w-md w-full mx-auto pt-4 border-t border-[#e2dfd9] dark:border-[#262930] flex items-center justify-between text-[11px] text-[#8b8e95]">
        <span>Okodukai Ledger</span>
        {session?.app_version && <span className="font-mono">{session.app_version}</span>}
      </div>
    </div>
  );
}
