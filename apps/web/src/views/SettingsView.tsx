import { useCallback, useEffect, useState } from 'react';
import QRCode from 'qrcode';
import {
  Check,
  Copy,
  Download,
  KeyRound,
  Laptop,
  Lock,
  Palette,
  RefreshCw,
  RotateCw,
  ShieldCheck,
  Smartphone,
  Trash2,
  Upload,
} from 'lucide-react';
import {
  apiDownload,
  apiGet,
  apiPost,
  base64AnyToArrayBuffer,
  bufToBase64,
  mapApiWallet,
  mapDeviceSessions,
} from '../api/okodukaiApi';
import { DatePickerField } from '../components/DatePickerField';
import { ThemeModeIcon } from '../components/Icons';
import type {
  DeviceSessionItem,
  ReauthRequest,
  SettingsApiRaw,
  ThemeMode,
  Wallet,
} from '../types/ledger';
import {
  evaluatePasswordStrength,
  formatDateSlash,
  generateStrongPassword,
} from '../utils/ledger';

interface SettingsViewProps {
  themeMode: ThemeMode;
  reauthDoneParam: string;
  totpParam: string;
  totpKeyParam: string;
  refreshTick: number;
  onSelectTheme: (mode: ThemeMode) => void;
  onSetSettingsParams: (params: {
    reauthDone?: string;
    totp?: string;
    k?: string;
  }) => void;
  onOpenReauth: (req: ReauthRequest) => void;
  onFlash: (kind: 'success' | 'error', text: string) => void;
  onSessionExpired: () => void;
}

function detectDefaultDeviceName(): string {
  if (typeof navigator === 'undefined') return 'Browser';
  const ua = navigator.userAgent || '';
  if (/iPhone/i.test(ua)) return 'iPhone';
  if (/iPad/i.test(ua)) return 'iPad';
  if (/Android/i.test(ua)) {
    const m = ua.match(/Android\s[\d.]+;\s*([^;)]+)[;)]/i);
    return m?.[1]?.trim() ? `${m[1].trim()} (Android)` : 'Android';
  }
  if (/Mac OS X/i.test(ua)) return 'Mac';
  if (/Windows/i.test(ua)) return 'Windows PC';
  if (/Linux/i.test(ua)) return 'Linux';
  return 'Desktop Browser';
}

export function SettingsView({
  themeMode,
  reauthDoneParam,
  totpParam,
  totpKeyParam,
  refreshTick,
  onSelectTheme,
  onSetSettingsParams,
  onOpenReauth,
  onFlash,
  onSessionExpired,
}: SettingsViewProps) {
  const [data, setData] = useState<SettingsApiRaw | null>(null);
  const [wallets, setWallets] = useState<Wallet[]>([]);
  const [deviceSessions, setDeviceSessions] = useState<DeviceSessionItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [qrDataUrl, setQrDataUrl] = useState('');

  const [pwCheck, setPwCheck] = useState('');
  const [showPwCheck, setShowPwCheck] = useState(false);

  const [curPw, setCurPw] = useState('');
  const [newPw, setNewPw] = useState('');
  const [confirmPw, setConfirmPw] = useState('');
  const [showNewPw, setShowNewPw] = useState(false);

  const [totpCurPw, setTotpCurPw] = useState('');
  const [totpVerifyCode, setTotpVerifyCode] = useState('');
  const [copiedSecret, setCopiedSecret] = useState(false);
  const [copiedBackup, setCopiedBackup] = useState(false);
  const [copiedBpw, setCopiedBpw] = useState(false);

  const [passkeyName, setPasskeyName] = useState(() => detectDefaultDeviceName());
  const [passkeyPw, setPasskeyPw] = useState('');
  const [pkStatus, setPkStatus] = useState('');
  const [pkError, setPkError] = useState(false);

  const [tdEnabled, setTdEnabled] = useState(false);
  const [tdTogglePw, setTdTogglePw] = useState('');
  const [trustedName, setTrustedName] = useState(() => detectDefaultDeviceName());
  const [trustedPw, setTrustedPw] = useState('');

  const [revokeAllPw, setRevokeAllPw] = useState('');

  const [exportWalletId, setExportWalletId] = useState('');
  const [exportFrom, setExportFrom] = useState('');
  const [exportTo, setExportTo] = useState('');

  const [importFile, setImportFile] = useState<File | null>(null);
  const [deleteConfirm, setDeleteConfirm] = useState('');
  const [busy, setBusy] = useState(false);

  const loadSettings = useCallback(async () => {
    setLoading(true);
    setError('');
    const [res, devRes] = await Promise.all([
      apiGet<SettingsApiRaw>('settings', {
        totp: totpParam,
        k: totpKeyParam,
        reauth_done: reauthDoneParam,
      }),
      apiGet<{ ok: boolean; device_sessions?: Array<{
        id: number | string;
        device_name: string;
        expires_at: string;
        last_used_at?: string | null;
        created_at: string;
      }> }>('device_sessions'),
    ]);

    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (!res.data?.ok) {
      setError(res.data?.error || '設定情報の取得に失敗しました。');
      setLoading(false);
      return;
    }

    setData(res.data);
    setTdEnabled(Boolean(res.data.trusted_device_enabled));
    const mappedWallets = (res.data.wallets ?? []).map(mapApiWallet);
    setWallets(mappedWallets);
    setExportWalletId((prev) =>
      prev && mappedWallets.some((w) => w.id === prev)
        ? prev
        : mappedWallets[0]?.id ?? ''
    );

    if (res.data.totp_setup && res.data.totp_uri) {
      try {
        const url = await QRCode.toDataURL(res.data.totp_uri, {
          width: 176,
          margin: 1,
          color: { dark: '#111214', light: '#ffffff' },
        });
        setQrDataUrl(url);
      } catch {
        setQrDataUrl('');
      }
    } else {
      setQrDataUrl('');
    }

    if (devRes.data?.ok && devRes.data.device_sessions) {
      setDeviceSessions(mapDeviceSessions(devRes.data.device_sessions));
    }
    setLoading(false);
  }, [totpParam, totpKeyParam, reauthDoneParam, onSessionExpired]);

  useEffect(() => {
    void loadSettings();
  }, [loadSettings, refreshTick]);

  const handleThemePick = async (mode: ThemeMode) => {
    onSelectTheme(mode);
    const res = await apiPost('save_theme', { theme: mode });
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (res.data?.ok) {
      onFlash('success', 'テーマ設定を保存しました。');
    } else {
      onFlash('error', res.data?.error || 'テーマ設定の保存に失敗しました。');
    }
  };

  const handleSettingsAction = async (
    action: string,
    payload: Record<string, string | number | undefined | null>,
    titleForReauth = '本人確認（再認証）',
    descForReauth = 'この操作を続行するために認証を行ってください。'
  ): Promise<boolean> => {
    setBusy(true);
    const res = await apiPost(action, payload);
    setBusy(false);

    if (res.status === 401 && res.data?.auth_state === 'login') {
      onSessionExpired();
      return false;
    }
    if (res.status === 403 && res.data?.require_reauth) {
      onOpenReauth({
        purpose: (res.data.purpose as ReauthRequest['purpose']) || 'settings_change',
        title: titleForReauth,
        description: descForReauth,
      });
      return false;
    }
    if (res.data?.totp === 'backup' && res.data.k) {
      onSetSettingsParams({ totp: 'backup', k: res.data.k, reauthDone: '' });
      return true;
    }
    if (res.data?.totp === 'setup') {
      onSetSettingsParams({ totp: 'setup', k: '', reauthDone: '' });
      return true;
    }
    if (res.data?.ok) {
      onFlash('success', res.data.message || '設定を更新しました。');
      await loadSettings();
      return true;
    }
    onFlash('error', res.data?.error || '処理に失敗しました。');
    return false;
  };

  const handleChangePassword = async (e: React.FormEvent) => {
    e.preventDefault();
    if (newPw !== confirmPw) {
      onFlash('error', '新しいパスワード（確認）が一致しません。');
      return;
    }
    const ok = await handleSettingsAction('change_password', {
      current_password: curPw,
      new_password: newPw,
      new_password_confirm: confirmPw,
    });
    if (ok) {
      setCurPw('');
      setNewPw('');
      setConfirmPw('');
      onSetSettingsParams({ reauthDone: '' });
    }
  };

  const handleRegisterPasskey = async () => {
    setPkStatus('');
    setPkError(false);
    if (!data) return;
    if (typeof window === 'undefined' || !window.PublicKeyCredential) {
      setPkStatus('このブラウザはパスキーに対応していません。');
      setPkError(true);
      return;
    }
    if (!passkeyPw) {
      setPkStatus('現在のパスワードを入力してください。');
      setPkError(true);
      return;
    }
    setPkStatus('パスキーを登録中...');
    setBusy(true);
    try {
      const challenge = base64AnyToArrayBuffer(data.pk_register_challenge);
      if (!challenge) throw new Error('チャレンジの生成に失敗しました。');

      const cred = (await navigator.credentials.create({
        publicKey: {
          challenge,
          rp: { name: 'お小遣い帳', id: data.rp_id },
          user: {
            id: new Uint8Array(data.user_id_bytes || []),
            name: data.username,
            displayName: data.username,
          },
          pubKeyCredParams: [
            { type: 'public-key', alg: -7 },
            { type: 'public-key', alg: -257 },
          ],
          authenticatorSelection: {
            userVerification: data.require_uv ? 'required' : 'preferred',
            residentKey: 'preferred',
            requireResidentKey: false,
          },
          timeout: 120000,
          attestation: 'none',
        },
      })) as PublicKeyCredential | null;

      if (!cred) {
        throw new Error('パスキー登録がキャンセルされました。');
      }

      const resp = cred.response as AuthenticatorAttestationResponse & {
        getPublicKey?: () => ArrayBuffer | null;
      };
      let pubKey = '';
      try {
        if (typeof resp.getPublicKey === 'function') {
          const pkBuf = resp.getPublicKey();
          if (pkBuf) pubKey = bufToBase64(pkBuf);
        }
      } catch {
        // fallback below
      }
      if (!pubKey) {
        pubKey = bufToBase64(resp.attestationObject);
      }

      const credJson = {
        id: cred.id,
        rawId: bufToBase64(cred.rawId),
        response: {
          publicKey: pubKey,
          clientDataJSON: bufToBase64(resp.clientDataJSON),
          attestationObject: bufToBase64(resp.attestationObject),
        },
        type: cred.type,
      };

      const ok = await handleSettingsAction(
        'passkey_register_complete',
        {
          credential_json: JSON.stringify(credJson),
          device_name: passkeyName.trim() || 'デバイス',
          current_password: passkeyPw,
        },
        'パスキー追加の認証',
        '新しいパスキーを登録するために認証を行ってください。'
      );
      if (ok) {
        setPasskeyPw('');
        setPkStatus('パスキーを登録しました。');
      } else {
        setPkStatus('');
      }
    } catch (err) {
      setBusy(false);
      const name = err instanceof Error ? err.name : '';
      const msgs: Record<string, string> = {
        NotAllowedError: 'キャンセルされました。',
        NotSupportedError: 'このデバイスはパスキー登録に対応していません。',
        InvalidStateError: 'このデバイスは既に登録されています。',
        SecurityError: 'セキュリティエラー（HTTPSが必要です）。',
        AbortError: 'タイムアウトしました。再度お試しください。',
      };
      setPkStatus(
        msgs[name] || (err instanceof Error ? err.message : 'パスキー登録に失敗しました。')
      );
      setPkError(true);
    }
  };

  const handleIntentContinue = async () => {
    if (!data?.settings_intent) return;
    const intent = data.settings_intent;
    const intentId = data.settings_intent_data;
    onSetSettingsParams({ reauthDone: '', totp: '', k: '' });
    if (intent === 'setup_totp') {
      await handleSettingsAction('setup_totp', {});
    } else if (intent === 'disable_totp') {
      await handleSettingsAction('disable_totp', {});
    } else if (intent === 'delete_passkey') {
      await handleSettingsAction('delete_passkey', { passkey_id: intentId });
    } else if (intent === 'regenerate_backup_codes') {
      await handleSettingsAction('regenerate_backup_codes', {});
    }
  };

  const handleImportUpload = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!importFile) {
      onFlash('error', 'CSVファイルを選択してください。');
      return;
    }
    const fd = new FormData();
    fd.append('csv_file', importFile);
    setBusy(true);
    const res = await apiPost('import_upload', fd);
    setBusy(false);
    if (res.status === 401 || res.data?.auth_state === 'login') {
      onSessionExpired();
      return;
    }
    if (res.data?.ok) {
      setImportFile(null);
      onSetSettingsParams({ reauthDone: 'import' });
      await loadSettings();
    } else {
      onFlash('error', res.data?.error || 'CSVファイルのアップロードに失敗しました。');
    }
  };

  const checkerStrength = evaluatePasswordStrength(pwCheck);
  const newPwStrength = evaluatePasswordStrength(newPw);

  const intentLabelMap: Record<string, string> = {
    setup_totp: '2段階認証の再設定',
    disable_totp: 'TOTP（認証アプリ）の無効化',
    delete_passkey: 'パスキーの削除',
    regenerate_backup_codes: 'バックアップコードの再生成',
  };

  return (
    <div className="space-y-10">
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold tracking-tight">
            設定
          </h1>
          <p className="text-sm text-[#6b6b6b] dark:text-[#8b8e95] mt-1">
            テーマ・セキュリティ・データ管理
          </p>
        </div>
        <button
          type="button"
          onClick={() => void loadSettings()}
          className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
        >
          <RotateCw className="w-3.5 h-3.5" aria-hidden="true" />
          <span>最新の状態を取得</span>
        </button>
      </div>

      {error && (
        <div className="py-4 border-y border-[#991b1b]/40 text-sm text-[#991b1b] dark:text-[#c76d6d]">
          {error}
        </div>
      )}

      {/* Pending settings intent post-reauth */}
      {data?.settings_intent && (
        <section className="py-5 border-y border-[#2d6a4f]/50 dark:border-[#74a88e]/50 space-y-3">
          <div className="text-sm font-semibold text-[#2d6a4f] dark:text-[#74a88e]">
            認証が完了しました
          </div>
          <p className="text-xs text-[#525252] dark:text-[#a1a1aa]">
            {intentLabelMap[data.settings_intent] || '選択した操作'}を続行しますか？
          </p>
          <div className="flex gap-3">
            <button
              type="button"
              disabled={busy}
              onClick={() => void handleIntentContinue()}
              className="px-4 py-1.5 text-xs font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] cursor-pointer"
            >
              続行する
            </button>
            <button
              type="button"
              onClick={() => onSetSettingsParams({ reauthDone: '', totp: '', k: '' })}
              className="px-4 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
            >
              キャンセル
            </button>
          </div>
        </section>
      )}

      {/* 1. Theme Settings */}
      <section className="pt-6 border-t border-[#e2dfd9] dark:border-[#262930] space-y-4">
        <div className="flex items-center gap-2">
          <Palette className="w-4 h-4 text-[#525252] dark:text-[#a1a1aa]" aria-hidden="true" />
          <h2 className="font-display text-base font-semibold">テーマ設定</h2>
        </div>
        <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
          「システム連動」は端末のダーク／ライト設定に自動で追従します。選択と同時にサーバーとローカルへ保存されます。
        </p>
        <div className="inline-flex flex-wrap" role="group" aria-label="テーマ選択">
          {(
            [
              { id: 'system', label: 'システム連動' },
              { id: 'light', label: 'ライト' },
              { id: 'dark', label: 'ダーク' },
            ] as const
          ).map((opt, idx) => (
            <button
              key={opt.id}
              type="button"
              onClick={() => void handleThemePick(opt.id)}
              className={`inline-flex items-center gap-2 px-4 py-2 text-xs font-medium border ${
                idx > 0 ? '-ml-px' : ''
              } transition-colors whitespace-nowrap cursor-pointer ${
                themeMode === opt.id
                  ? 'border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214]'
                  : 'border-[#d6d3cc] dark:border-[#32363f] text-[#525252] dark:text-[#a1a1aa] hover:border-[#171717] dark:hover:border-[#ededef]'
              }`}
            >
              <ThemeModeIcon mode={opt.id} />
              <span>{opt.label}</span>
            </button>
          ))}
        </div>
      </section>

      {loading && !data ? (
        <div className="py-8 text-sm text-[#6b6b6b] dark:text-[#8b8e95]">
          設定を読み込み中...
        </div>
      ) : (
        data && (
          <>
            {/* 2. Account & Password */}
            <section className="pt-6 border-t border-[#e2dfd9] dark:border-[#262930] space-y-5">
              <div className="flex items-center gap-2">
                <Lock className="w-4 h-4 text-[#525252] dark:text-[#a1a1aa]" aria-hidden="true" />
                <h2 className="font-display text-base font-semibold">アカウント・パスワード</h2>
              </div>

              <div className="text-sm">
                <span className="text-xs text-[#6b6b6b] dark:text-[#8b8e95] mr-3">ユーザー名</span>
                <span className="font-medium">{data.username}</span>
              </div>

              {/* Client-only strength checker */}
              <div className="max-w-md space-y-3 py-4 border-y border-[#e2dfd9] dark:border-[#262930]">
                <div className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                  パスワード強度チェッカー（入力内容は送信されません）
                </div>
                <div className="flex items-center gap-2 border-b border-[#d6d3cc] dark:border-[#32363f] focus-within:border-[#171717] dark:focus-within:border-[#ededef]">
                  <input
                    type={showPwCheck ? 'text' : 'password'}
                    value={pwCheck}
                    onChange={(e) => setPwCheck(e.target.value)}
                    placeholder="強度確認用パスワードを入力"
                    autoComplete="off"
                    className="w-full bg-transparent py-1.5 text-sm font-mono focus:outline-none"
                  />
                  <button
                    type="button"
                    onClick={() => setShowPwCheck((s) => !s)}
                    className="px-2 py-0.5 text-[11px] border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer mb-1 shrink-0"
                  >
                    {showPwCheck ? '隠す' : '表示'}
                  </button>
                </div>
                <div className="flex items-center gap-3">
                  <div className="flex-1 h-[2px] bg-[#e2dfd9] dark:bg-[#262930]">
                    <div
                      className={`h-full transition-all ${
                        checkerStrength.level === 'strong'
                          ? 'bg-[#2d6a4f] dark:bg-[#74a88e]'
                          : checkerStrength.level === 'medium'
                            ? 'bg-[#9a7b4f] dark:bg-[#bf9f71]'
                            : 'bg-[#991b1b] dark:bg-[#c76d6d]'
                      }`}
                      style={{ width: `${checkerStrength.score}%` }}
                    />
                  </div>
                  <span className="text-[11px] text-[#6b6b6b] dark:text-[#8b8e95]">
                    強度: {checkerStrength.label}
                  </span>
                </div>
                <div className="flex flex-wrap gap-2">
                  <button
                    type="button"
                    onClick={() => {
                      setPwCheck(generateStrongPassword());
                      setShowPwCheck(true);
                    }}
                    className="inline-flex items-center gap-1 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                  >
                    <RefreshCw className="w-3 h-3" aria-hidden="true" />
                    <span>強力なパスワードを生成</span>
                  </button>
                  <button
                    type="button"
                    disabled={!pwCheck}
                    onClick={() => {
                      if (!pwCheck) return;
                      void navigator.clipboard?.writeText(pwCheck);
                      onFlash('success', 'クリップボードにコピーしました。');
                    }}
                    className="inline-flex items-center gap-1 px-2.5 py-1 text-xs border border-[#d6d3cc] dark:border-[#32363f] disabled:opacity-40 cursor-pointer"
                  >
                    <Copy className="w-3 h-3" aria-hidden="true" />
                    <span>コピー</span>
                  </button>
                </div>
              </div>

              {data.reauth_done === 'password_change' && data.reauth_valid_password_change ? (
                <form onSubmit={(e) => void handleChangePassword(e)} className="max-w-md space-y-4">
                  <div className="text-xs font-medium text-[#2d6a4f] dark:text-[#74a88e]">
                    認証完了 — 新しいパスワードを設定してください
                  </div>
                  <div>
                    <label
                      htmlFor="set-cur-pw"
                      className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1"
                    >
                      現在のパスワード
                    </label>
                    <input
                      id="set-cur-pw"
                      type="password"
                      required
                      value={curPw}
                      onChange={(e) => setCurPw(e.target.value)}
                      autoComplete="current-password"
                      className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm focus:outline-none"
                    />
                  </div>
                  <div>
                    <div className="flex items-center justify-between mb-1">
                      <label
                        htmlFor="set-new-pw"
                        className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95]"
                      >
                        新しいパスワード（8文字以上）
                      </label>
                      <div className="flex items-center gap-2">
                        <button
                          type="button"
                          onClick={() => setShowNewPw((s) => !s)}
                          className="px-2 py-0.5 text-[11px] border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                        >
                          {showNewPw ? '隠す' : '表示'}
                        </button>
                        <button
                          type="button"
                          onClick={() => {
                            const g = generateStrongPassword();
                            setNewPw(g);
                            setConfirmPw(g);
                            setShowNewPw(true);
                          }}
                          className="inline-flex items-center gap-1 px-2 py-0.5 text-[11px] border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                        >
                          <RefreshCw className="w-3 h-3" aria-hidden="true" />
                          <span>自動生成</span>
                        </button>
                      </div>
                    </div>
                    <input
                      id="set-new-pw"
                      type={showNewPw ? 'text' : 'password'}
                      required
                      minLength={8}
                      value={newPw}
                      onChange={(e) => setNewPw(e.target.value)}
                      autoComplete="new-password"
                      className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm font-mono focus:outline-none"
                    />
                    <div className="mt-2 flex items-center gap-3">
                      <div className="flex-1 h-[2px] bg-[#e2dfd9] dark:bg-[#262930]">
                        <div
                          className={`h-full transition-all ${
                            newPwStrength.level === 'strong'
                              ? 'bg-[#2d6a4f] dark:bg-[#74a88e]'
                              : newPwStrength.level === 'medium'
                                ? 'bg-[#9a7b4f] dark:bg-[#bf9f71]'
                                : 'bg-[#991b1b] dark:bg-[#c76d6d]'
                          }`}
                          style={{ width: `${newPwStrength.score}%` }}
                        />
                      </div>
                      <span className="text-[11px] text-[#6b6b6b] dark:text-[#8b8e95]">
                        強度: {newPwStrength.label}
                      </span>
                    </div>
                  </div>
                  <div>
                    <label
                      htmlFor="set-confirm-pw"
                      className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1"
                    >
                      新しいパスワード（確認）
                    </label>
                    <input
                      id="set-confirm-pw"
                      type={showNewPw ? 'text' : 'password'}
                      required
                      minLength={8}
                      value={confirmPw}
                      onChange={(e) => setConfirmPw(e.target.value)}
                      autoComplete="new-password"
                      className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] focus:border-[#171717] dark:focus:border-[#ededef] py-2 text-sm font-mono focus:outline-none"
                    />
                  </div>
                  <div className="flex gap-3">
                    <button
                      type="submit"
                      disabled={busy}
                      className="px-4 py-2 text-xs font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] cursor-pointer"
                    >
                      保存する
                    </button>
                    <button
                      type="button"
                      onClick={() => onSetSettingsParams({ reauthDone: '' })}
                      className="px-4 py-2 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                    >
                      キャンセル
                    </button>
                  </div>
                </form>
              ) : data.has_any_2fa ? (
                <button
                  type="button"
                  onClick={() =>
                    onOpenReauth({
                      purpose: 'password_change',
                      title: 'パスワード変更の認証',
                      description: 'パスワードを変更するために本人確認を行ってください。',
                    })
                  }
                  className="inline-flex items-center gap-2 px-4 py-2 text-xs font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] cursor-pointer"
                >
                  <KeyRound className="w-3.5 h-3.5" aria-hidden="true" />
                  <span>パスワードを変更する</span>
                </button>
              ) : (
                <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                  パスワード変更には2段階認証（TOTP）またはパスキーの設定が必要です。
                </p>
              )}
            </section>

            {/* 3. 2FA (TOTP) */}
            <section className="pt-6 border-t border-[#e2dfd9] dark:border-[#262930] space-y-5">
              <div className="flex items-center gap-2">
                <ShieldCheck className="w-4 h-4 text-[#525252] dark:text-[#a1a1aa]" aria-hidden="true" />
                <h2 className="font-display text-base font-semibold">2段階認証（認証アプリ TOTP）</h2>
              </div>

              {data.show_backup && data.backup_codes.length > 0 ? (
                <div className="space-y-4 py-4 border-y border-[#9a7b4f]/50 dark:border-[#bf9f71]/50">
                  <div className="text-sm font-semibold text-[#2d6a4f] dark:text-[#74a88e]">
                    バックアップコードが発行されました
                  </div>
                  <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                    以下のバックアップコードを安全な場所に保存してください。この画面を離れると再表示されません。
                  </p>
                  <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 font-mono text-sm">
                    {data.backup_codes.map((c) => (
                      <div key={c} className="py-1.5 border-b border-[#e2dfd9] dark:border-[#262930]">
                        {c}
                      </div>
                    ))}
                  </div>
                  <div className="flex flex-wrap gap-3">
                    <button
                      type="button"
                      onClick={() => {
                        void navigator.clipboard?.writeText(data.backup_codes.join('\n'));
                        setCopiedBackup(true);
                        setTimeout(() => setCopiedBackup(false), 1800);
                      }}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                    >
                      {copiedBackup ? <Check className="w-3.5 h-3.5" /> : <Copy className="w-3.5 h-3.5" />}
                      <span>{copiedBackup ? 'コピー済み' : 'すべてコピー'}</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => {
                        const txt = `お小遣い帳 バックアップコード (${data.username})\n\n${data.backup_codes.join('\n')}\n`;
                        const blob = new Blob([txt], { type: 'text/plain;charset=utf-8' });
                        const url = URL.createObjectURL(blob);
                        const a = document.createElement('a');
                        a.href = url;
                        a.download = `okodukai-backup-codes-${data.username}.txt`;
                        document.body.appendChild(a);
                        a.click();
                        document.body.removeChild(a);
                        URL.revokeObjectURL(url);
                      }}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                    >
                      <Download className="w-3.5 h-3.5" />
                      <span>テキスト保存</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => onSetSettingsParams({ totp: '', k: '' })}
                      className="px-3 py-1.5 text-xs border border-[#171717] dark:border-[#ededef] cursor-pointer"
                    >
                      確認して閉じる
                    </button>
                  </div>
                </div>
              ) : data.totp_setup && data.totp_secret ? (
                <div className="space-y-5">
                  <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                    認証アプリでQRコードをスキャンするか、シークレットキーを手動入力し、表示された6桁のコードを入力してください。
                  </p>
                  <div className="flex flex-col sm:flex-row gap-6 items-start">
                    {qrDataUrl && (
                      <div className="bg-white p-2 shrink-0">
                        <img src={qrDataUrl} alt="TOTP 2FA QRコード" className="w-44 h-44 block" />
                      </div>
                    )}
                    <div className="space-y-2 text-xs">
                      <div className="flex gap-3">
                        <span className="text-[#6b6b6b] dark:text-[#8b8e95] w-24 shrink-0">発行者</span>
                        <span className="font-mono">{data.totp_issuer}</span>
                      </div>
                      <div className="flex gap-3">
                        <span className="text-[#6b6b6b] dark:text-[#8b8e95] w-24 shrink-0">アカウント</span>
                        <span className="font-mono">{data.username}</span>
                      </div>
                      <div className="flex flex-wrap items-center gap-3">
                        <span className="text-[#6b6b6b] dark:text-[#8b8e95] w-24 shrink-0">シークレット</span>
                        <code className="font-mono select-all break-all">{data.totp_secret}</code>
                        <button
                          type="button"
                          onClick={() => {
                            void navigator.clipboard?.writeText(data.totp_secret);
                            setCopiedSecret(true);
                            setTimeout(() => setCopiedSecret(false), 1800);
                          }}
                          className="inline-flex items-center gap-1 px-2 py-0.5 border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                        >
                          {copiedSecret ? <Check className="w-3 h-3" /> : <Copy className="w-3 h-3" />}
                          <span>{copiedSecret ? 'コピー済み' : 'コピー'}</span>
                        </button>
                      </div>
                      <div className="flex gap-3">
                        <span className="text-[#6b6b6b] dark:text-[#8b8e95] w-24 shrink-0">パラメータ</span>
                        <span className="font-mono">TOTP / SHA-1 / 6桁 / 30秒</span>
                      </div>
                    </div>
                  </div>
                  <form
                    onSubmit={async (e) => {
                      e.preventDefault();
                      const ok = await handleSettingsAction('verify_totp', {
                        code: totpVerifyCode.trim(),
                      });
                      if (ok) setTotpVerifyCode('');
                    }}
                    className="flex flex-wrap items-end gap-3 max-w-md"
                  >
                    <div className="flex-1 min-w-[160px]">
                      <label
                        htmlFor="totp-verify-code"
                        className="block text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1"
                      >
                        認証コード（6桁）
                      </label>
                      <input
                        id="totp-verify-code"
                        type="text"
                        inputMode="numeric"
                        maxLength={6}
                        required
                        placeholder="000000"
                        value={totpVerifyCode}
                        onChange={(e) => setTotpVerifyCode(e.target.value)}
                        className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] py-1.5 text-sm font-mono tracking-widest focus:outline-none"
                      />
                    </div>
                    <button
                      type="submit"
                      disabled={busy}
                      className="px-4 py-2 text-xs font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] cursor-pointer"
                    >
                      有効化する
                    </button>
                    <button
                      type="button"
                      onClick={() => void handleSettingsAction('cancel_totp_setup', {})}
                      className="px-4 py-2 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                    >
                      キャンセル
                    </button>
                  </form>
                </div>
              ) : data.has_2fa || data.totp_broken ? (
                <div className="space-y-3">
                  <div className="text-xs">
                    状態:{' '}
                    <span className="font-medium text-[#2d6a4f] dark:text-[#74a88e]">
                      {data.totp_broken ? '再設定が必要' : '有効'}
                    </span>
                  </div>
                  <div className="flex flex-wrap gap-3">
                    <button
                      type="button"
                      disabled={busy}
                      onClick={() =>
                        void handleSettingsAction(
                          'disable_totp',
                          {},
                          'TOTP無効化の認証',
                          'TOTP（認証アプリ）を無効化するために本人確認を行ってください。'
                        )
                      }
                      className="px-3.5 py-1.5 text-xs border border-[#991b1b] dark:border-[#c76d6d] text-[#991b1b] dark:text-[#c76d6d] cursor-pointer"
                    >
                      TOTPを無効にする
                    </button>
                    <button
                      type="button"
                      disabled={busy}
                      onClick={() =>
                        void handleSettingsAction(
                          'setup_totp',
                          {},
                          '2段階認証再設定の認証',
                          '2段階認証を再設定するために本人確認を行ってください。'
                        )
                      }
                      className="px-3.5 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
                    >
                      2段階認証を再設定する
                    </button>
                    <button
                      type="button"
                      disabled={busy}
                      onClick={() =>
                        void handleSettingsAction(
                          'regenerate_backup_codes',
                          {},
                          'バックアップコード再生成の認証',
                          'バックアップコードを再生成するために本人確認を行ってください。'
                        )
                      }
                      className="inline-flex items-center gap-1.5 px-3.5 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
                    >
                      <RefreshCw className="w-3 h-3" aria-hidden="true" />
                      <span>バックアップコードを再生成</span>
                    </button>
                  </div>
                </div>
              ) : (
                <form
                  onSubmit={async (e) => {
                    e.preventDefault();
                    const ok = await handleSettingsAction('setup_totp', {
                      current_password: totpCurPw,
                    });
                    if (ok) setTotpCurPw('');
                  }}
                  className="flex flex-wrap items-end gap-3 max-w-md"
                >
                  <div className="flex-1 min-w-[200px]">
                    <label
                      htmlFor="totp-setup-pw"
                      className="block text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1"
                    >
                      現在のパスワード
                    </label>
                    <input
                      id="totp-setup-pw"
                      type="password"
                      required
                      value={totpCurPw}
                      onChange={(e) => setTotpCurPw(e.target.value)}
                      autoComplete="current-password"
                      className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] py-1.5 text-sm focus:outline-none"
                    />
                  </div>
                  <button
                    type="submit"
                    disabled={busy}
                    className="px-4 py-2 text-xs font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] cursor-pointer"
                  >
                    2段階認証を設定する
                  </button>
                </form>
              )}
            </section>

            {/* 4. Passkeys */}
            <section className="pt-6 border-t border-[#e2dfd9] dark:border-[#262930] space-y-4">
              <div className="flex items-center gap-2">
                <KeyRound className="w-4 h-4 text-[#525252] dark:text-[#a1a1aa]" aria-hidden="true" />
                <h2 className="font-display text-base font-semibold">パスキー（生体認証・PIN）</h2>
              </div>

              {data.passkeys.length > 0 && (
                <div className="divide-y divide-[#e2dfd9] dark:divide-[#262930]">
                  {data.passkeys.map((pk) => (
                    <div key={pk.id} className="py-2.5 flex items-center justify-between gap-4 text-xs">
                      <div>
                        <div className="font-medium text-sm">{pk.device_name}</div>
                        <div className="text-[#6b6b6b] dark:text-[#8b8e95] font-mono">
                          登録: {formatDateSlash(pk.created_at)}
                          {pk.last_used_at ? ` / 最終使用: ${formatDateSlash(pk.last_used_at)}` : ''}
                        </div>
                      </div>
                      <button
                        type="button"
                        disabled={busy}
                        onClick={() =>
                          void handleSettingsAction(
                            'delete_passkey',
                            { passkey_id: pk.id },
                            'パスキー削除の認証',
                            `「${pk.device_name}」を削除するために本人確認を行ってください。`
                          )
                        }
                        className="px-2.5 py-1 border border-[#d6d3cc] dark:border-[#32363f] text-[#991b1b] dark:text-[#c76d6d] cursor-pointer"
                      >
                        削除
                      </button>
                    </div>
                  ))}
                </div>
              )}

              <div className="flex flex-wrap items-end gap-4">
                <div className="min-w-[180px]">
                  <label
                    htmlFor="pk-name"
                    className="block text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1"
                  >
                    デバイス名
                  </label>
                  <input
                    id="pk-name"
                    type="text"
                    maxLength={50}
                    value={passkeyName}
                    onChange={(e) => setPasskeyName(e.target.value)}
                    className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] py-1.5 text-sm focus:outline-none"
                  />
                </div>
                <div className="min-w-[180px]">
                  <label
                    htmlFor="pk-cur-pw"
                    className="block text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1"
                  >
                    現在のパスワード
                  </label>
                  <input
                    id="pk-cur-pw"
                    type="password"
                    value={passkeyPw}
                    onChange={(e) => setPasskeyPw(e.target.value)}
                    autoComplete="current-password"
                    className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] py-1.5 text-sm focus:outline-none"
                  />
                </div>
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => void handleRegisterPasskey()}
                  className="px-3.5 py-2 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
                >
                  このデバイスをパスキー登録
                </button>
              </div>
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
            </section>

            {/* 5. Trusted Devices */}
            <section className="pt-6 border-t border-[#e2dfd9] dark:border-[#262930] space-y-4">
              <div className="flex items-center gap-2">
                <Laptop className="w-4 h-4 text-[#525252] dark:text-[#a1a1aa]" aria-hidden="true" />
                <h2 className="font-display text-base font-semibold">信頼済みデバイス（パスキー非対応環境向け）</h2>
              </div>

              <form
                onSubmit={async (e) => {
                  e.preventDefault();
                  const ok = await handleSettingsAction(
                    'save_trusted_device_enabled',
                    {
                      current_password: tdTogglePw,
                      trusted_device_enabled: tdEnabled ? '1' : '',
                    },
                    '信頼済みデバイス設定の認証',
                    '設定を変更するために本人確認を行ってください。'
                  );
                  if (ok) setTdTogglePw('');
                }}
                className="flex flex-wrap items-end gap-4 pb-4 border-b border-[#e2dfd9] dark:border-[#262930]"
              >
                <label className="inline-flex items-center gap-2 text-xs cursor-pointer py-1.5">
                  <input
                    type="checkbox"
                    checked={tdEnabled}
                    onChange={(e) => setTdEnabled(e.target.checked)}
                    className="accent-[#171717] dark:accent-[#ededef]"
                  />
                  <span>登録済みデバイスでの2段階認証スキップを有効にする</span>
                </label>
                <div className="min-w-[180px]">
                  <label
                    htmlFor="td-toggle-pw"
                    className="block text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1"
                  >
                    現在のパスワード
                  </label>
                  <input
                    id="td-toggle-pw"
                    type="password"
                    required
                    value={tdTogglePw}
                    onChange={(e) => setTdTogglePw(e.target.value)}
                    autoComplete="current-password"
                    className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] py-1.5 text-sm focus:outline-none"
                  />
                </div>
                <button
                  type="submit"
                  disabled={busy}
                  className="px-3.5 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
                >
                  設定を保存
                </button>
              </form>

              {data.trusted_devices.length > 0 && (
                <div className="divide-y divide-[#e2dfd9] dark:divide-[#262930]">
                  {data.trusted_devices.map((td) => (
                    <div key={td.id} className="py-2 flex items-center justify-between gap-4 text-xs">
                      <div>
                        <div className="font-medium text-sm">{td.device_name}</div>
                        <div className="text-[#6b6b6b] dark:text-[#8b8e95] font-mono">
                          登録: {formatDateSlash(td.created_at)} / 有効期限: {formatDateSlash(td.expires_at)}
                        </div>
                      </div>
                      <button
                        type="button"
                        disabled={busy}
                        onClick={() =>
                          void handleSettingsAction(
                            'delete_trusted_device',
                            { trusted_device_id: td.id },
                            '信頼済みデバイス削除の認証',
                            `「${td.device_name}」を削除するために本人確認を行ってください。`
                          )
                        }
                        className="px-2.5 py-1 border border-[#d6d3cc] dark:border-[#32363f] text-[#991b1b] dark:text-[#c76d6d] cursor-pointer"
                      >
                        削除
                      </button>
                    </div>
                  ))}
                </div>
              )}

              <form
                onSubmit={async (e) => {
                  e.preventDefault();
                  const ok = await handleSettingsAction(
                    'register_trusted_device',
                    {
                      trusted_device_name: trustedName.trim(),
                      current_password: trustedPw,
                    },
                    '信頼済みデバイス登録の認証',
                    'このデバイスを登録するために本人確認を行ってください。'
                  );
                  if (ok) setTrustedPw('');
                }}
                className="flex flex-wrap items-end gap-4"
              >
                <div className="min-w-[180px]">
                  <label
                    htmlFor="td-name"
                    className="block text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1"
                  >
                    登録デバイス名
                  </label>
                  <input
                    id="td-name"
                    type="text"
                    required
                    maxLength={80}
                    value={trustedName}
                    onChange={(e) => setTrustedName(e.target.value)}
                    className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] py-1.5 text-sm focus:outline-none"
                  />
                </div>
                <div className="min-w-[180px]">
                  <label
                    htmlFor="td-reg-pw"
                    className="block text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1"
                  >
                    現在のパスワード
                  </label>
                  <input
                    id="td-reg-pw"
                    type="password"
                    required
                    value={trustedPw}
                    onChange={(e) => setTrustedPw(e.target.value)}
                    autoComplete="current-password"
                    className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] py-1.5 text-sm focus:outline-none"
                  />
                </div>
                <button
                  type="submit"
                  disabled={busy}
                  className="px-3.5 py-2 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
                >
                  このデバイスを登録
                </button>
              </form>
            </section>

            {/* 6. Active Device Sessions (Native Client Sessions) */}
            <section className="pt-6 border-t border-[#e2dfd9] dark:border-[#262930] space-y-4">
              <div className="flex items-center gap-2">
                <Smartphone className="w-4 h-4 text-[#525252] dark:text-[#a1a1aa]" aria-hidden="true" />
                <h2 className="font-display text-base font-semibold">連携デバイスセッション</h2>
              </div>
              {deviceSessions.length === 0 ? (
                <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                  発行済みの長期デバイスセッションはありません。
                </p>
              ) : (
                <>
                  <div className="overflow-x-auto">
                    <table className="w-full border border-[#e2dfd9] dark:border-[#262930] border-collapse text-xs">
                      <thead>
                        <tr className="border-b border-[#e2dfd9] dark:border-[#262930] bg-[#f2f0ec] dark:bg-[#181a1e] text-left text-[#6b6b6b] dark:text-[#8b8e95]">
                          <th className="py-2 px-3 font-medium">デバイス名</th>
                          <th className="py-2 px-3 font-medium">最終使用</th>
                          <th className="py-2 px-3 font-medium">有効期限</th>
                          <th className="py-2 px-3 font-medium text-right">操作</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#e2dfd9] dark:divide-[#262930]">
                        {deviceSessions.map((ds) => (
                          <tr key={ds.id}>
                            <td className="py-2 px-3 font-medium">{ds.deviceName}</td>
                            <td className="py-2 px-3 font-mono text-[#6b6b6b] dark:text-[#8b8e95]">
                              {ds.lastUsedAt ? formatDateSlash(ds.lastUsedAt) : '—'}
                            </td>
                            <td className="py-2 px-3 font-mono text-[#6b6b6b] dark:text-[#8b8e95]">
                              {formatDateSlash(ds.expiresAt)}
                            </td>
                            <td className="py-2 px-3 text-right">
                              <button
                                type="button"
                                disabled={busy}
                                onClick={() =>
                                  void handleSettingsAction('revoke_device_session', {
                                    device_session_id: ds.id,
                                  })
                                }
                                className="px-2.5 py-1 border border-[#d6d3cc] dark:border-[#32363f] text-[#991b1b] dark:text-[#c76d6d] cursor-pointer"
                              >
                                解除
                              </button>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                  <form
                    onSubmit={async (e) => {
                      e.preventDefault();
                      const ok = await handleSettingsAction('revoke_device_session', {
                        revoke_all: '1',
                        current_password: revokeAllPw,
                      });
                      if (ok) setRevokeAllPw('');
                    }}
                    className="flex flex-wrap items-end gap-3"
                  >
                    <div className="min-w-[180px]">
                      <label
                        htmlFor="revoke-all-pw"
                        className="block text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1"
                      >
                        現在のパスワード（一括解除用）
                      </label>
                      <input
                        id="revoke-all-pw"
                        type="password"
                        required
                        value={revokeAllPw}
                        onChange={(e) => setRevokeAllPw(e.target.value)}
                        autoComplete="current-password"
                        className="w-full bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] py-1.5 text-sm focus:outline-none"
                      />
                    </div>
                    <button
                      type="submit"
                      disabled={busy}
                      className="px-3.5 py-1.5 text-xs border border-[#991b1b] dark:border-[#c76d6d] text-[#991b1b] dark:text-[#c76d6d] cursor-pointer"
                    >
                      すべてのセッションを解除
                    </button>
                  </form>
                </>
              )}
            </section>

            {/* 7. Data Export & Backup */}
            <section className="pt-6 border-t border-[#e2dfd9] dark:border-[#262930] space-y-5">
              <div className="flex items-center gap-2">
                <Download className="w-4 h-4 text-[#525252] dark:text-[#a1a1aa]" aria-hidden="true" />
                <h2 className="font-display text-base font-semibold">データエクスポート・バックアップ</h2>
              </div>

              {data.wallet_read_error && (
                <p className="text-xs text-[#991b1b] dark:text-[#c76d6d]">
                  一部のウォレットを復号できませんでした。一覧に表示されない場合があります。
                </p>
              )}

              {!data.has_any_2fa ? (
                <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                  エクスポートおよび暗号化バックアップには2段階認証（TOTP）またはパスキーの設定が必要です。
                </p>
              ) : (
                <>
                  <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div className="space-y-3">
                      <div className="text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95]">
                        ウォレット別取引履歴（CSV）
                      </div>
                      <div className="flex flex-wrap items-end gap-3">
                        <select
                          aria-label="エクスポート対象ウォレット"
                          value={exportWalletId}
                          onChange={(e) => setExportWalletId(e.target.value)}
                          className="flex-1 min-w-[160px] bg-transparent border-0 border-b border-[#d6d3cc] dark:border-[#32363f] py-1.5 text-sm focus:outline-none"
                        >
                          {wallets.map((w) => (
                            <option key={w.id} value={w.id} className="bg-[#faf9f7] dark:bg-[#111214]">
                              {w.name}
                            </option>
                          ))}
                        </select>
                        <button
                          type="button"
                          onClick={() => {
                            if (!exportWalletId) {
                              onFlash('error', 'ウォレットを選択してください。');
                              return;
                            }
                            onOpenReauth({
                              purpose: 'backup_wallet',
                              exportWalletId,
                              title: 'エクスポートの認証',
                              description: 'ウォレット別CSVをダウンロードするために本人確認を行ってください。',
                            });
                          }}
                          className="inline-flex items-center gap-1.5 px-3.5 py-1.5 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] whitespace-nowrap cursor-pointer"
                        >
                          <Download className="w-3.5 h-3.5" aria-hidden="true" />
                          <span>CSVダウンロード</span>
                        </button>
                      </div>
                    </div>

                    <div className="space-y-3">
                      <div className="text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95]">
                        全データ暗号化ZIPバックアップ
                      </div>
                      {data.reauth_done === 'backup' && data.backup_pw ? (
                        <div className="space-y-3 text-xs py-2 border-y border-[#2d6a4f]/40 dark:border-[#74a88e]/40">
                          <div className="flex flex-wrap items-center gap-2">
                            <span className="text-[#6b6b6b] dark:text-[#8b8e95]">解凍パスワード:</span>
                            <code className="font-mono select-all">{data.backup_pw}</code>
                            <button
                              type="button"
                              onClick={() => {
                                void navigator.clipboard?.writeText(data.backup_pw);
                                setCopiedBpw(true);
                                setTimeout(() => setCopiedBpw(false), 1800);
                              }}
                              className="inline-flex items-center gap-1 px-2 py-0.5 border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                            >
                              {copiedBpw ? <Check className="w-3 h-3" /> : <Copy className="w-3 h-3" />}
                              <span>{copiedBpw ? 'コピー済み' : 'コピー'}</span>
                            </button>
                          </div>
                          <div className="flex flex-wrap gap-2">
                            <button
                              type="button"
                              onClick={async () => {
                                const r = await apiDownload(
                                  'backup_download',
                                  {},
                                  'okodukai-backup.zip'
                                );
                                if (!r.ok) onFlash('error', r.error || 'ZIPのダウンロードに失敗しました。');
                              }}
                              className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] cursor-pointer"
                            >
                              <Download className="w-3.5 h-3.5" aria-hidden="true" />
                              <span>バックアップZIPをダウンロード</span>
                            </button>
                            <button
                              type="button"
                              onClick={async () => {
                                const r = await apiDownload(
                                  'backup_pw_download',
                                  {},
                                  'okodukai-pw.txt'
                                );
                                if (!r.ok) onFlash('error', r.error || 'PWファイルのダウンロードに失敗しました。');
                              }}
                              className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                            >
                              <Download className="w-3.5 h-3.5" aria-hidden="true" />
                              <span>パスワードTXT保存</span>
                            </button>
                          </div>
                        </div>
                      ) : (
                        <button
                          type="button"
                          onClick={() =>
                            onOpenReauth({
                              purpose: 'backup_full',
                              title: 'バックアップの認証',
                              description: 'パスワード付きZIPバックアップを作成するために本人確認を行ってください。',
                            })
                          }
                          className="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] whitespace-nowrap cursor-pointer"
                        >
                          <Download className="w-3.5 h-3.5" aria-hidden="true" />
                          <span>全データZIPバックアップを作成</span>
                        </button>
                      )}
                    </div>
                  </div>

                  <div className="space-y-2">
                    <div className="text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95]">
                      期間指定CSVエクスポート
                    </div>
                    <div className="flex flex-wrap items-end gap-4">
                      <div className="w-40">
                        <DatePickerField
                          id="exp-from"
                          label="開始日"
                          value={exportFrom}
                          onChange={setExportFrom}
                        />
                      </div>
                      <div className="w-40">
                        <DatePickerField
                          id="exp-to"
                          label="終了日"
                          value={exportTo}
                          onChange={setExportTo}
                        />
                      </div>
                      <button
                        type="button"
                        onClick={() =>
                          onOpenReauth({
                            purpose: 'backup_period',
                            exportPeriodFrom: exportFrom,
                            exportPeriodTo: exportTo,
                            title: 'エクスポートの認証',
                            description: '期間指定CSVをダウンロードするために本人確認を行ってください。',
                          })
                        }
                        className="inline-flex items-center gap-1.5 px-3.5 py-2 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] whitespace-nowrap cursor-pointer"
                      >
                        <Download className="w-3.5 h-3.5" aria-hidden="true" />
                        <span>期間指定CSV出力</span>
                      </button>
                    </div>
                  </div>
                </>
              )}
            </section>

            {/* 8. Data Import */}
            <section className="pt-6 border-t border-[#e2dfd9] dark:border-[#262930] space-y-4">
              <div className="flex items-center gap-2">
                <Upload className="w-4 h-4 text-[#525252] dark:text-[#a1a1aa]" aria-hidden="true" />
                <h2 className="font-display text-base font-semibold">データインポート（CSV）</h2>
              </div>
              <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                エクスポートしたCSVファイル（最大5MB）をアップロードして家計簿に取り込みます。
              </p>

              {data.import_ready ? (
                <div className="space-y-3 py-3 border-y border-[#2d6a4f]/40 dark:border-[#74a88e]/40 text-xs">
                  <div>
                    アップロード済みファイル:{' '}
                    <span className="font-mono font-semibold">{data.import_tmp_name || 'CSV'}</span>
                  </div>
                  <div className="flex gap-3">
                    <button
                      type="button"
                      disabled={busy}
                      onClick={async () => {
                        const ok = await handleSettingsAction('import_csv', {});
                        if (ok) onSetSettingsParams({ reauthDone: '' });
                      }}
                      className="px-4 py-2 text-xs font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] cursor-pointer"
                    >
                      インポートを実行
                    </button>
                    <button
                      type="button"
                      disabled={busy}
                      onClick={async () => {
                        await handleSettingsAction('cancel_import', {});
                        onSetSettingsParams({ reauthDone: '' });
                      }}
                      className="px-4 py-2 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                    >
                      キャンセル
                    </button>
                  </div>
                </div>
              ) : data.reauth_done === 'import' && data.reauth_valid_import ? (
                <form onSubmit={(e) => void handleImportUpload(e)} className="flex flex-wrap items-center gap-3">
                  <label className="inline-flex items-center gap-2 px-3.5 py-2 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer">
                    <Upload className="w-3.5 h-3.5" aria-hidden="true" />
                    <span>CSVファイルを選択</span>
                    <input
                      type="file"
                      accept=".csv,text/csv"
                      onChange={(e) => setImportFile(e.target.files?.[0] ?? null)}
                      className="hidden"
                    />
                  </label>
                  <span className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                    {importFile?.name || '未選択'}
                  </span>
                  <button
                    type="submit"
                    disabled={busy || !importFile}
                    className="px-4 py-2 text-xs font-semibold border border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] disabled:opacity-40 cursor-pointer"
                  >
                    アップロードして確認
                  </button>
                </form>
              ) : data.has_any_2fa ? (
                <button
                  type="button"
                  onClick={() =>
                    onOpenReauth({
                      purpose: 'import',
                      title: 'インポートの認証',
                      description: 'CSVをインポートするために本人確認を行ってください。',
                    })
                  }
                  className="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-medium border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
                >
                  <Upload className="w-3.5 h-3.5" aria-hidden="true" />
                  <span>認証してCSVを選択</span>
                </button>
              ) : (
                <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                  CSVインポートには2段階認証（TOTP）またはパスキーの設定が必要です。
                </p>
              )}
            </section>

            {/* 9. Danger / Delete All */}
            <section className="pt-6 border-t border-[#991b1b]/40 dark:border-[#c76d6d]/40 space-y-4">
              <div className="flex items-center gap-2 text-[#991b1b] dark:text-[#c76d6d]">
                <Trash2 className="w-4 h-4" aria-hidden="true" />
                <h2 className="font-display text-base font-semibold">家計簿データの完全削除</h2>
              </div>
              <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                すべての取引・ウォレット・カテゴリをサーバーから完全に削除します。
              </p>

              {data.reauth_done === 'delete_all' && data.reauth_valid_delete_all ? (
                <form
                  onSubmit={async (e) => {
                    e.preventDefault();
                    const ok = await handleSettingsAction('delete_all_confirmed', {
                      confirm_text: deleteConfirm,
                    });
                    if (ok) {
                      setDeleteConfirm('');
                      onSetSettingsParams({ reauthDone: '' });
                    }
                  }}
                  className="flex flex-wrap items-end gap-4"
                >
                  <div>
                    <label
                      htmlFor="delete-all-confirm"
                      className="block text-xs text-[#6b6b6b] dark:text-[#8b8e95] mb-1"
                    >
                      削除確認（DELETE と入力）
                    </label>
                    <input
                      id="delete-all-confirm"
                      type="text"
                      required
                      value={deleteConfirm}
                      onChange={(e) => setDeleteConfirm(e.target.value)}
                      placeholder="DELETE"
                      className="w-44 bg-transparent border-0 border-b border-[#991b1b]/50 dark:border-[#c76d6d]/50 py-1.5 text-sm font-mono focus:outline-none"
                    />
                  </div>
                  <button
                    type="submit"
                    disabled={busy || deleteConfirm.trim() !== 'DELETE'}
                    className="px-4 py-2 text-xs font-semibold border border-[#991b1b] dark:border-[#c76d6d] text-[#991b1b] dark:text-[#c76d6d] disabled:opacity-40 cursor-pointer"
                  >
                    すべてのデータを削除
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setDeleteConfirm('');
                      onSetSettingsParams({ reauthDone: '' });
                    }}
                    className="px-4 py-2 text-xs border border-[#d6d3cc] dark:border-[#32363f] cursor-pointer"
                  >
                    キャンセル
                  </button>
                </form>
              ) : data.has_any_2fa ? (
                <button
                  type="button"
                  onClick={() =>
                    onOpenReauth({
                      purpose: 'delete_all',
                      title: 'データ削除の認証',
                      description: 'すべての家計簿データを削除するために本人確認を行ってください。',
                    })
                  }
                  className="px-4 py-2 text-xs font-semibold border border-[#991b1b] dark:border-[#c76d6d] text-[#991b1b] dark:text-[#c76d6d] cursor-pointer"
                >
                  認証してデータ削除へ進む
                </button>
              ) : (
                <p className="text-xs text-[#6b6b6b] dark:text-[#8b8e95]">
                  一括削除には2段階認証（TOTP）またはパスキーの設定が必要です。
                </p>
              )}
            </section>
          </>
        )
      )}
      <section
        aria-label="バージョン情報"
        className="pt-6 border-t border-[#e2dfd9] dark:border-[#262930] text-xs text-[#6b6b6b] dark:text-[#8b8e95] font-mono space-y-0.5"
      >
        <p>Web {__OKODUKAI_WEB_VERSION__}</p>
        <p>Server {data?.app_version ?? '—'}</p>
        <p>
          API {data?.api_version ?? '—'}
          {data?.api_legacy_versions && data.api_legacy_versions.length > 0
            ? ` (Legacy: ${data.api_legacy_versions.join(', ')})`
            : ''}
        </p>
      </section>
    </div>
  );
}
