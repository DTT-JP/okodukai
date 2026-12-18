window.Views = window.Views || {};
window.Views.settings = async function (params) {
  const esc = App.escHtml;
  const res = await Api.get('settings', {
    totp: params.get('totp') || '',
    k: params.get('k') || '',
    reauth_done: params.get('reauth_done') || '',
  });
  if (!res.data || !res.data.ok) {
    App.setFlash('error', (res.data && res.data.error) || '設定画面の読み込みに失敗しました。');
    App.renderAppShell('', 'settings');
    return;
  }
  const d = res.data;
  const hasAny2fa = Boolean(d.has_any_2fa);
  const hasPasskey = Boolean(d.has_passkey);
  const THEME_NAMES = { system: 'システム連動', dark: 'ダーク', light: 'ライト' };

  const intentLabel = {
    setup_totp: '2段階認証の再設定',
    disable_totp: 'TOTP（認証アプリ）の無効化',
    delete_passkey: 'パスキーの削除',
    regenerate_backup_codes: 'バックアップコードの再生成',
  }[d.settings_intent] || '操作';

  const intentHtml = d.settings_intent ? `
    <div class="settings-section" style="border-color:rgba(110,231,183,.45)">
      <h3>🔐 認証が完了しました</h3>
      <p style="font-size:.82rem;color:var(--muted);margin-bottom:.7rem">${esc(intentLabel)}を続行しますか？</p>
      <div style="display:flex;gap:.5rem;flex-wrap:wrap">
        <button type="button" class="btn btn-primary btn-sm" id="btn-intent-continue">続行する</button>
        <a href="#/settings" class="btn btn-secondary btn-sm">キャンセル</a>
      </div>
    </div>` : '';

  const themeRadiosHtml = Object.entries({ system: '🔆 システム連動', dark: '🌙 ダーク', light: '☀️ ライト' }).map(([val, lbl]) => `
    <label class="theme-radio-label" style="cursor:pointer;${d.theme === val ? 'border-color:var(--accent);color:var(--accent)' : ''}">
      <input type="radio" name="theme_choice" value="${val}" ${d.theme === val ? 'checked' : ''}> ${lbl}
    </label>`).join('');

  const pwChangeHtml = (d.reauth_done === 'password_change' && d.reauth_valid_password_change) ? `
    <div style="margin-top:.9rem;background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.3);border-radius:8px;padding:.85rem">
      <p style="font-size:.82rem;font-weight:600;color:var(--income);margin-bottom:.6rem">✅ 認証完了 — 新しいパスワードを設定してください</p>
      <form id="form-change-pw">
        <div class="form-group"><label>現在のパスワード</label><input type="password" name="current_password" required autocomplete="current-password"></div>
        <div class="form-group">
          <label>新しいパスワード（8文字以上・1024バイトまで）</label>
          <div style="display:flex;gap:.45rem;align-items:center;max-width:460px">
            <input type="password" name="new_password" id="new-password" required minlength="8" autocomplete="new-password">
            <button type="button" class="btn btn-secondary btn-sm" onclick="togglePw('new-password', this)">表示</button>
          </div>
        </div>
        <div style="display:flex;align-items:center;gap:.5rem;margin:-.2rem 0 .6rem;max-width:360px">
          <div style="flex:1;height:8px;background:var(--surface);border:1px solid var(--border);border-radius:99px;overflow:hidden">
            <div id="new-password-meter" style="height:100%;width:0%;background:var(--danger);transition:width .15s"></div>
          </div>
          <span id="new-password-label" style="font-size:.78rem;color:var(--muted);min-width:78px">未入力</span>
        </div>
        <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:.7rem">
          <button type="button" class="btn btn-secondary btn-sm" data-gen-pw="new-password">🎲 強力なパスワードを生成</button>
          <button type="button" class="btn btn-secondary btn-sm" data-copy-pw="new-password">📋 現在のPWをコピー</button>
        </div>
        <div class="form-group">
          <label>新しいパスワード（確認）</label>
          <div style="display:flex;gap:.45rem;align-items:center;max-width:460px">
            <input type="password" name="new_password_confirm" id="new-password-confirm" required minlength="8" autocomplete="new-password">
            <button type="button" class="btn btn-secondary btn-sm" onclick="togglePw('new-password-confirm', this)">表示</button>
          </div>
        </div>
        <div class="flex gap-sm">
          <button type="submit" class="btn btn-primary btn-sm">保存する</button>
          <a href="#/settings" class="btn btn-secondary btn-sm">キャンセル</a>
        </div>
      </form>
    </div>` : '';

  let totpHtml = '';
  if (d.show_backup && d.backup_codes && d.backup_codes.length) {
    totpHtml = `
      <div style="background:rgba(251,191,36,.1);border:1px solid rgba(251,191,36,.3);border-radius:10px;padding:1rem;margin-bottom:1rem">
        <p style="font-size:.875rem;font-weight:600;color:#d97706;margin-bottom:.6rem">✅ 2段階認証が有効になりました</p>
        <p style="font-size:.8rem;color:var(--muted);margin-bottom:.8rem">
          ⚠️ 以下のバックアップコードを安全な場所に保存してください。<strong style="color:var(--text)">このページを離れると二度と表示されません。</strong>
        </p>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:.4rem;margin-bottom:.8rem">
          ${d.backup_codes.map(c => `<code style="background:var(--surface2);border:1px solid var(--border);border-radius:6px;padding:.3rem .6rem;font-family:'DM Mono',monospace;font-size:.88rem;text-align:center;letter-spacing:.1em">${esc(c)}</code>`).join('')}
        </div>
        <div style="display:flex;gap:.5rem;flex-wrap:wrap">
          <button type="button" id="btn-copy-bk" class="btn btn-secondary btn-sm">📋 コピー</button>
          <button type="button" id="btn-dl-bk" class="btn btn-secondary btn-sm">⬇️ ダウンロード</button>
        </div>
      </div>`;
  } else if (d.totp_setup && d.totp_secret) {
    const manualRows = [
      ['発行者', d.totp_issuer], ['アカウント', d.username], ['シークレット', d.totp_secret],
      ['種類', 'TOTP'], ['アルゴリズム', 'SHA-1'], ['桁数', '6'], ['期間', '30秒'],
    ].map(([l, v]) => `
      <div style="display:flex;gap:.5rem;align-items:baseline;flex-wrap:wrap;margin-bottom:.3rem">
        <span style="font-size:.72rem;color:var(--muted);width:72px;flex-shrink:0">${esc(l)}</span>
        <code style="font-family:'DM Mono',monospace;font-size:.82rem;color:var(--accent);word-break:break-all;user-select:all">${esc(v)}</code>
      </div>`).join('');
    totpHtml = `
      <p style="font-size:.85rem;color:var(--muted);margin-bottom:.85rem"><strong>Step 1:</strong> 認証アプリ（Google Authenticator / Authy など）でQRコードをスキャン</p>
      <div id="qr-section" style="text-align:center;margin-bottom:.85rem">
        <div id="qr-totp" style="display:inline-block;background:#fff;padding:8px;border-radius:8px"></div>
      </div>
      <div style="margin-bottom:.85rem">
        <button type="button" class="btn btn-secondary btn-sm" id="btn-toggle-manual">📱 QRコードが読めない場合は ▼</button>
        <div id="manual-info" style="display:none;margin-top:.65rem;background:var(--surface2);border:1px solid var(--border);border-radius:8px;padding:.85rem">
          <p style="font-size:.75rem;color:var(--muted);margin-bottom:.6rem;font-weight:600">認証アプリに手動で入力する情報</p>
          ${manualRows}
        </div>
      </div>
      <p style="font-size:.85rem;color:var(--muted);margin-bottom:.75rem"><strong>Step 2:</strong> アプリの6桁コードを入力して有効化</p>
      <p style="font-size:.75rem;color:var(--muted);margin:-.4rem 0 .6rem">※ 直前に認証で使用したコードは再利用できません。その場合は次のコードをお試しください。</p>
      <form id="form-verify-totp">
        <div class="form-group">
          <input type="text" name="code" required maxlength="6" pattern="[0-9]{6}" inputmode="numeric"
                 autocomplete="one-time-code" autofocus placeholder="000000"
                 style="font-family:'DM Mono',monospace;font-size:1.4rem;text-align:center;letter-spacing:.3em;padding:.65rem">
        </div>
        <div class="flex gap-sm"><button type="submit" class="btn btn-primary">有効化</button></div>
      </form>
      <button type="button" id="btn-cancel-totp" class="btn btn-secondary btn-sm" style="margin-top:.5rem">キャンセル</button>`;
  } else if (d.has_2fa || d.totp_broken) {
    totpHtml = `
      <div style="display:flex;align-items:center;gap:.75rem;margin-bottom:.85rem">
        ${d.totp_broken
          ? '<span style="color:var(--danger);font-size:.9rem;font-weight:600">⚠️ 2段階認証データを読み取れません。再設定または無効化してください。</span>'
          : '<span style="color:var(--income);font-size:.9rem;font-weight:600">✅ 有効</span>'}
      </div>
      <div style="display:flex;flex-direction:column;gap:.6rem;align-items:flex-start">
        <button type="button" id="btn-disable-totp" class="btn btn-danger btn-sm">TOTP（認証アプリ）を無効にする</button>
        <button type="button" id="btn-reset-totp" class="btn btn-secondary btn-sm">2段階認証を再設定する (再認証)</button>
        <button type="button" id="btn-regen-bk" class="btn btn-secondary btn-sm">🔁 バックアップコードを再生成 (再認証)</button>
      </div>`;
  } else {
    totpHtml = `
      <p style="font-size:.85rem;color:var(--muted);margin-bottom:.85rem">Google Authenticator・Authy などのTOTPアプリで2段階認証を設定できます。</p>
      <form id="form-setup-totp">
        <div class="form-group">
          <label>現在のパスワード</label>
          <input type="password" name="current_password" required autocomplete="current-password" style="max-width:280px">
        </div>
        <button type="submit" class="btn btn-primary btn-sm">2段階認証を設定する</button>
      </form>`;
  }

  const passkeysListHtml = (d.passkeys || []).length ? `
    <div style="margin-bottom:.85rem">
      ${d.passkeys.map(pk => `
        <div style="display:flex;align-items:center;justify-content:space-between;padding:.5rem 0;border-bottom:1px solid var(--border);gap:.5rem;flex-wrap:wrap">
          <div>
            <div style="font-size:.875rem">🔑 ${esc(pk.device_name)}</div>
            <div style="font-size:.72rem;color:var(--muted)">
              登録: ${esc(App.formatYmdSlash(pk.created_at))}
              ${pk.last_used_at ? ' / 最終使用: ' + esc(App.formatYmdSlash(pk.last_used_at)) : ''}
            </div>
          </div>
          <button type="button" class="btn btn-danger btn-sm btn-del-pk" data-id="${pk.id}">削除</button>
        </div>`).join('')}
    </div>` : '';

  const trustedListHtml = (d.trusted_devices || []).length ? `
    <div style="margin-bottom:.85rem">
      ${d.trusted_devices.map(td => `
        <div style="display:flex;align-items:center;justify-content:space-between;padding:.5rem 0;border-bottom:1px solid var(--border);gap:.5rem;flex-wrap:wrap">
          <div>
            <div style="font-size:.875rem">🖥️ ${esc(td.device_name)}</div>
            <div style="font-size:.72rem;color:var(--muted)">
              登録: ${esc(App.formatYmdSlash(td.created_at))}
              ${td.last_used_at ? ' / 最終使用: ' + esc(App.formatYmdSlash(td.last_used_at)) : ''}
              / 期限: ${esc(App.formatYmdSlash(td.expires_at))}
            </div>
          </div>
          <button type="button" class="btn btn-danger btn-sm btn-del-td" data-id="${td.id}">削除</button>
        </div>`).join('')}
    </div>` : '';

  const walletOpts = (d.wallets || []).map(w =>
    `<option value="${w.id}">${App.walletTypeIcon(w.type)} ${esc(w.name)}</option>`
  ).join('');

  const backupHtml = d.backup_pw ? `
    <div style="background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.3);border-radius:8px;padding:.85rem;margin-bottom:.75rem">
      <p style="font-size:.82rem;font-weight:600;color:var(--income);margin-bottom:.55rem">✅ 認証完了 — バックアップの準備ができました</p>
      <p style="font-size:.8rem;color:var(--muted);margin-bottom:.55rem">以下のパスワードでZIPを保護します。メモしてください。</p>
      <div style="display:flex;gap:.5rem;align-items:center;margin-bottom:.75rem;flex-wrap:wrap">
        <code style="font-family:'DM Mono',monospace;font-size:1.05rem;letter-spacing:.1em;background:var(--surface2);padding:.35rem .7rem;border-radius:6px;border:1px solid var(--border)">${esc(d.backup_pw)}</code>
        <button type="button" class="btn btn-secondary btn-sm" id="btn-copy-bpw">📋 コピー</button>
        <button type="button" class="btn btn-secondary btn-sm" id="btn-dl-bpw">⬇️ PW.txt</button>
      </div>
      <button type="button" class="btn btn-primary btn-sm" id="btn-dl-bzip">📦 バックアップZIPをダウンロード</button>
    </div>` : (hasAny2fa ? `
      <button type="button" class="btn btn-secondary btn-sm" id="btn-start-backup">📦 バックアップZIPを作成</button>`
      : `<div style="font-size:.82rem;color:var(--muted)">バックアップには2段階認証（TOTP）またはパスキーの設定が必要です。</div>`);

  let importHtml = '';
  if (d.import_ready) {
    importHtml = `
      <div style="background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.3);border-radius:8px;padding:.85rem;margin-bottom:.75rem">
        <p style="font-size:.82rem;font-weight:600;color:var(--income);margin-bottom:.55rem">✅ 認証完了 — インポートの準備ができました</p>
        <p style="font-size:.8rem;color:var(--muted);margin-bottom:.55rem">対象ファイル: <strong style="color:var(--text)">${esc(d.import_tmp_name)}</strong></p>
        <div style="display:flex;gap:.5rem;flex-wrap:wrap">
          <button type="button" id="btn-exec-import" class="btn btn-primary btn-sm">インポート実行</button>
          <button type="button" id="btn-cancel-import" class="btn btn-secondary btn-sm">キャンセル</button>
        </div>
      </div>`;
  } else if (hasAny2fa && d.reauth_valid_import) {
    importHtml = `
      <form id="form-import-upload">
        <div class="form-group">
          <label>CSVファイルを選択</label>
          <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
            <label style="display:inline-flex;align-items:center;gap:.4rem;padding:.5rem .9rem;background:var(--surface2);border:1px solid var(--border);border-radius:8px;cursor:pointer;font-size:.875rem;color:var(--text);margin:0">
              📂 ファイルを選択
              <input type="file" name="csv_file" id="csv-file-input" accept=".csv" required style="display:none">
            </label>
            <span id="csv-fname" style="font-size:.82rem;color:var(--muted)">選択なし</span>
          </div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">アップロードする</button>
      </form>`;
  } else if (hasAny2fa) {
    importHtml = `<button type="button" class="btn btn-primary btn-sm" id="btn-start-import">🔐 認証してファイルを選択</button>`;
  } else {
    importHtml = `<div style="font-size:.82rem;color:var(--muted)">インポートには2段階認証（TOTP）またはパスキーの設定が必要です。</div>`;
  }

  const deleteAllHtml = (d.reauth_done === 'delete_all' && d.reauth_valid_delete_all) ? `
    <div style="background:rgba(248,113,113,.1);border:1px solid rgba(248,113,113,.3);border-radius:8px;padding:.85rem">
      <p style="font-size:.85rem;color:var(--danger);font-weight:600;margin-bottom:.65rem">⚠️ 認証完了 — 最終確認</p>
      <form id="form-delete-all">
        <div class="form-group"><label>確認のため <strong>DELETE</strong> と入力</label><input type="text" name="confirm_text" required placeholder="DELETE" style="max-width:180px"></div>
        <div class="flex gap-sm">
          <button type="submit" class="btn btn-danger">家計簿データを削除する</button>
          <a href="#/settings" class="btn btn-secondary">キャンセル</a>
        </div>
      </form>
    </div>` : (hasAny2fa ? `
      <button type="button" class="btn btn-danger btn-sm" id="btn-start-delete-all">🗑️ 家計簿データを削除する</button>`
      : `<div style="font-size:.82rem;color:var(--muted)">家計簿データ削除には2段階認証（TOTP）またはパスキーの設定が必要です。</div>`);

  const html = `
    ${intentHtml}
    <div class="page-header"><h1>⚙️ 設定</h1><p>テーマ・セキュリティ・データ管理</p></div>

    <div class="settings-section">
      <h3>🎨 テーマ設定</h3>
      <p style="font-size:.8rem;color:var(--muted);margin-bottom:.75rem">「システム連動」は端末のダーク/ライト設定に追従します。選択で即時保存・適用されます。</p>
      <div class="radio-group" id="theme-radios">${themeRadiosHtml}</div>
      <div id="theme-save-status" style="margin-top:.55rem;font-size:.78rem;color:var(--income);min-height:1.2em"></div>
    </div>

    <div class="settings-section">
      <h3>👤 アカウント設定</h3>
      <div style="font-size:.85rem;color:var(--muted);margin-bottom:.8rem">ユーザー名: <strong style="color:var(--text)">${esc(d.username)}</strong></div>
      <div style="background:var(--surface2);border:1px solid var(--border);border-radius:8px;padding:.85rem;margin-bottom:.8rem">
        <div style="font-size:.8rem;color:var(--muted);margin-bottom:.45rem">パスワード強度チェッカー（入力内容は送信されません）</div>
        <div class="form-group" style="margin-bottom:.5rem">
          <div style="display:flex;gap:.45rem;align-items:center;max-width:460px">
            <input type="password" id="pw-checker" placeholder="強度確認用パスワードを入力" autocomplete="off" style="max-width:360px">
            <button type="button" class="btn btn-secondary btn-sm" onclick="togglePw('pw-checker', this)">表示</button>
          </div>
        </div>
        <div style="display:flex;align-items:center;gap:.5rem;margin-bottom:.4rem;max-width:360px">
          <div style="flex:1;height:8px;background:var(--surface);border:1px solid var(--border);border-radius:99px;overflow:hidden">
            <div id="pw-checker-meter" style="height:100%;width:0%;background:var(--danger);transition:width .15s"></div>
          </div>
          <span id="pw-checker-label" style="font-size:.78rem;color:var(--muted);min-width:78px">未入力</span>
        </div>
        <div style="display:flex;gap:.5rem;flex-wrap:wrap">
          <button type="button" class="btn btn-secondary btn-sm" data-gen-pw="pw-checker">🎲 強力なパスワードを生成</button>
          <button type="button" class="btn btn-secondary btn-sm" data-copy-pw="pw-checker">📋 現在のPWをコピー</button>
        </div>
      </div>
      ${hasAny2fa
        ? `<button type="button" class="btn btn-primary btn-sm" id="btn-start-pw-change">🔑 パスワードを変更する</button>`
        : `<div style="font-size:.82rem;color:var(--muted)">パスワード変更には2段階認証（TOTP）またはパスキーの設定が必要です。</div>`}
      ${pwChangeHtml}
    </div>

    <div class="settings-section">
      <h3>🔐 2段階認証（認証アプリ TOTP）</h3>
      ${totpHtml}
    </div>

    <div class="settings-section">
      <h3>🔑 パスキー（生体認証・PIN）</h3>
      <p style="font-size:.82rem;color:var(--muted);margin-bottom:.85rem">ログイン時の2段階認証として、TOTPの代わりにパスキー（指紋・顔・PIN）を使用できます。</p>
      ${passkeysListHtml}
      <div class="form-group"><label>デバイス名</label><input type="text" id="passkey-device-name" maxlength="50" placeholder="自動取得中..." style="max-width:280px"></div>
      <div class="form-group"><label>現在のパスワード</label><input type="password" id="passkey-current-password" autocomplete="current-password" style="max-width:280px"></div>
      <button type="button" class="btn btn-primary btn-sm" id="btn-register-pk">＋ パスキーを登録</button>
      <div id="passkey-status" style="margin-top:.6rem;font-size:.8rem;color:var(--muted)"></div>
    </div>

    <div class="settings-section">
      <h3>🧩 パスキー非対応デバイス向け（非推奨）</h3>
      <p style="font-size:.8rem;color:var(--muted);margin-bottom:.75rem">パスキーが使えない環境向けに、デバイスを記憶して2段階認証をスキップできます。セキュリティ上はパスキー利用を推奨します。</p>
      <div style="background:var(--surface2);border:1px solid var(--border);border-radius:8px;padding:.8rem;margin-bottom:.9rem">
        <form id="form-td-enabled">
          <div class="form-group"><label>現在のパスワード</label><input type="password" name="current_password" required autocomplete="current-password" style="max-width:280px"></div>
          <label style="display:flex;align-items:flex-start;gap:.65rem;cursor:pointer;color:var(--text)">
            <input type="checkbox" name="trusted_device_enabled" value="1" ${d.trusted_device_enabled ? 'checked' : ''} style="width:auto;margin-top:.2rem;flex-shrink:0">
            <div>
              <div style="font-size:.875rem;font-weight:500;margin-bottom:.18rem">信頼済みデバイス機能を有効化</div>
              <div style="font-size:.75rem;color:var(--muted)">有効化中のみ、登録済みデバイスで2段階認証をスキップします</div>
            </div>
          </label>
          <button type="submit" class="btn btn-secondary btn-sm" style="margin-top:.6rem">保存</button>
        </form>
      </div>
      ${trustedListHtml}
      <form id="form-td-register">
        <div class="form-group"><label>デバイス名</label><input type="text" name="trusted_device_name" id="trusted-device-name" maxlength="80" placeholder="自動取得中..." style="max-width:320px" required></div>
        <div class="form-group"><label>現在のパスワード</label><input type="password" name="current_password" required autocomplete="current-password" style="max-width:280px"></div>
        <button type="submit" class="btn btn-secondary btn-sm">＋ このデバイスを登録</button>
      </form>
    </div>

    <div class="settings-section">
      <h3>📤 データエクスポート</h3>
      ${d.wallet_read_error ? `<div class="flash flash-error" style="margin-bottom:.75rem">一部のウォレットを復号できませんでした。ウォレット別エクスポートの一覧に表示されない場合があります。</div>` : ''}
      <div style="display:flex;flex-direction:column;gap:1rem">
        <div>
          <p style="font-size:.8rem;color:var(--muted);margin-bottom:.55rem">ウォレット別取引履歴</p>
          <div style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:flex-end">
            <div style="flex:1;min-width:160px"><select id="export-wallet-select"><option value="">ウォレットを選択</option>${walletOpts}</select></div>
            ${hasAny2fa ? `<button type="button" class="btn btn-secondary btn-sm" id="btn-export-wallet">📥 CSVダウンロード</button>` : `<span style="font-size:.78rem;color:var(--muted)">エクスポートには2段階認証またはパスキーが必要です。</span>`}
          </div>
        </div>
        <div>
          <p style="font-size:.8rem;color:var(--muted);margin-bottom:.55rem">期間指定</p>
          <div style="display:flex;gap:.6rem;flex-wrap:wrap;align-items:flex-end">
            <div>
              <label style="font-size:.75rem;display:block;margin-bottom:.25rem">開始日</label>
              <div class="date-input-wrap">
                <input class="date-display" id="exp-from-disp" type="text" placeholder="yyyy/mm/dd" autocomplete="off" maxlength="10" style="width:140px">
                <input class="date-hidden" id="exp-from-val" type="hidden">
                <button type="button" class="date-cal-btn">📅</button>
              </div>
            </div>
            <div>
              <label style="font-size:.75rem;display:block;margin-bottom:.25rem">終了日</label>
              <div class="date-input-wrap">
                <input class="date-display" id="exp-to-disp" type="text" placeholder="yyyy/mm/dd" autocomplete="off" maxlength="10" style="width:140px">
                <input class="date-hidden" id="exp-to-val" type="hidden">
                <button type="button" class="date-cal-btn">📅</button>
              </div>
            </div>
            ${hasAny2fa ? `<button type="button" class="btn btn-secondary btn-sm" style="align-self:flex-end" id="btn-export-period">📥 CSVダウンロード</button>` : `<span style="font-size:.78rem;color:var(--muted)">エクスポートには2段階認証またはパスキーが必要です。</span>`}
          </div>
        </div>
        <div>
          <p style="font-size:.8rem;color:var(--muted);margin-bottom:.55rem">家計簿データのバックアップ（パスワード付きZIP）</p>
          ${backupHtml}
        </div>
      </div>
    </div>

    <div class="settings-section">
      <h3>📥 データインポート</h3>
      <p style="font-size:.8rem;color:var(--muted);margin-bottom:.75rem">バックアップZIP内の <code style="font-size:.8rem">transactions.csv</code> またはエクスポートしたCSVを読み込みます。認証が必要です。</p>
      ${importHtml}
    </div>

    <div class="settings-section danger-zone">
      <h3 style="color:var(--danger)">🗑️ 家計簿データ削除</h3>
      <p style="font-size:.8rem;color:var(--muted);margin-bottom:.75rem">取引・ウォレット・カテゴリを含む<strong style="color:var(--danger)">家計簿データ</strong>を削除します（2段階認証・パスキー・設定は残ります）。元に戻せません。</p>
      ${deleteAllHtml}
    </div>

    <div style="text-align:center;color:var(--muted);font-size:.76rem;margin-top:1.2rem;opacity:.9">現在のバージョン: v${esc(d.app_version)}</div>`;

  App.renderAppShell(html, 'settings');

  // Helper to handle API action that may require reauth
  const handleSettingsAction = async (action, payload, onOk) => {
    const r = await Api.post(action, payload);
    if (r.data && r.data.require_reauth) {
      App.setFlash('error', r.data.error);
      App.openReauthModal(r.data.purpose || 'settings_change', '', '🔐 設定変更の認証', '設定を変更するために認証してください。', hasPasskey);
      return;
    }
    if (r.data && r.data.ok) {
      if (onOk) { onOk(r.data); return; }
      App.setFlash('success', r.data.message || '保存しました。');
      App.reload();
    } else {
      App.setFlash('error', (r.data && (r.data.error || r.data.message)) || '処理に失敗しました。');
      App.reload();
    }
  };

  // Intent continuation
  document.getElementById('btn-intent-continue')?.addEventListener('click', () => {
    const payload = d.settings_intent === 'delete_passkey' ? { passkey_id: d.settings_intent_data } : {};
    handleSettingsAction(d.settings_intent, payload, data => {
      if (data.totp === 'setup') App.navigate('settings', { totp: 'setup' });
      else if (data.totp === 'backup') App.navigate('settings', { totp: 'backup', k: data.k });
      else { App.setFlash('success', data.message || '完了しました。'); App.navigate('settings'); }
    });
  });

  // Theme radios
  document.querySelectorAll('#theme-radios .theme-radio-label').forEach(lbl => {
    const r = lbl.querySelector('input');
    r.addEventListener('change', async () => {
      document.querySelectorAll('#theme-radios .theme-radio-label').forEach(l => {
        const ri = l.querySelector('input');
        l.style.borderColor = ri.checked ? 'var(--accent)' : '';
        l.style.color = ri.checked ? 'var(--accent)' : '';
      });
      App.applyTheme(r.value, true);
      App.setState({ theme: r.value });
      const st = document.getElementById('theme-save-status');
      st.textContent = '保存中...'; st.style.color = 'var(--muted)';
      const resp = await Api.post('save_theme', { theme: r.value });
      if (resp.data && resp.data.ok) {
        const msg = `${THEME_NAMES[r.value] || r.value}：保存しました`;
        st.textContent = msg; st.style.color = 'var(--income)';
        try { sessionStorage.setItem('kk_theme_saved', msg); } catch (e) {}
      } else {
        st.textContent = '保存に失敗しました'; st.style.color = 'var(--danger)';
        try { sessionStorage.removeItem('kk_theme_saved'); } catch (e) {}
      }
    });
  });
  try {
    const msg = sessionStorage.getItem('kk_theme_saved');
    if (msg) {
      const st = document.getElementById('theme-save-status');
      if (st) { st.textContent = msg; st.style.color = 'var(--income)'; }
    }
  } catch (e) {}

  // Password strength checker & generator
  const evalStrength = pw => {
    let score = 0;
    if (!pw) return { score: 0, label: '未入力', color: 'var(--muted)' };
    if (pw.length >= 8) score++;
    if (pw.length >= 12) score++;
    if (/[a-z]/.test(pw) && /[A-Z]/.test(pw)) score++;
    if (/\d/.test(pw)) score++;
    if (/[^A-Za-z0-9]/.test(pw)) score++;
    const pct = Math.min(100, score * 20);
    if (pct >= 80) return { score: pct, label: '強い', color: 'var(--income)' };
    if (pct >= 60) return { score: pct, label: '普通', color: '#f59e0b' };
    return { score: pct, label: '弱い', color: 'var(--danger)' };
  };
  const bindStrength = (inpId, meterId, lblId) => {
    const inp = document.getElementById(inpId), meter = document.getElementById(meterId), lbl = document.getElementById(lblId);
    if (!inp || !meter || !lbl) return;
    const apply = () => {
      const r = evalStrength(inp.value || '');
      meter.style.width = `${r.score}%`;
      meter.style.background = r.color;
      lbl.textContent = r.label;
      lbl.style.color = r.color;
    };
    inp.addEventListener('input', apply); apply();
  };
  bindStrength('pw-checker', 'pw-checker-meter', 'pw-checker-label');
  bindStrength('new-password', 'new-password-meter', 'new-password-label');

  document.querySelectorAll('[data-gen-pw]').forEach(btn => {
    btn.addEventListener('click', () => {
      const inp = document.getElementById(btn.dataset.genPw);
      if (!inp || !window.crypto?.getRandomValues) { alert('このブラウザでは安全な乱数を利用できません。'); return; }
      const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*()-_=+[]{}';
      const limit = 256 - (256 % chars.length);
      let out = '';
      while (out.length < 20) {
        const bytes = new Uint8Array(32);
        crypto.getRandomValues(bytes);
        for (const b of bytes) { if (b < limit) { out += chars[b % chars.length]; if (out.length >= 20) break; } }
      }
      inp.value = out;
      inp.dispatchEvent(new Event('input'));
      inp.focus(); inp.select();
    });
  });
  document.querySelectorAll('[data-copy-pw]').forEach(btn => {
    btn.addEventListener('click', () => {
      const inp = document.getElementById(btn.dataset.copyPw);
      if (!inp || !inp.value) { alert('コピーするパスワードがありません。'); return; }
      App.kkCopyText(inp.value, 'パスワードをコピーしました。');
    });
  });

  // Password change
  document.getElementById('btn-start-pw-change')?.addEventListener('click', () => {
    App.openReauthModal('password_change', '', '🔐 パスワード変更の認証', 'パスワード変更のために認証してください。', hasPasskey);
  });
  document.getElementById('form-change-pw')?.addEventListener('submit', async e => {
    e.preventDefault();
    const f = e.target;
    const r = await Api.post('change_password', {
      current_password: f.current_password.value,
      new_password: f.new_password.value,
      new_password_confirm: f.new_password_confirm.value,
    });
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    App.navigate('settings');
  });

  // TOTP QR
  if (d.totp_setup && d.totp_uri && document.getElementById('qr-totp')) {
    try {
      new QRCode(document.getElementById('qr-totp'), {
        text: d.totp_uri, width: 200, height: 200, correctLevel: QRCode.CorrectLevel.M,
      });
    } catch (e) {
      document.getElementById('qr-section').style.display = 'none';
      document.getElementById('manual-info').style.display = '';
    }
  }
  document.getElementById('btn-toggle-manual')?.addEventListener('click', e => {
    const el = document.getElementById('manual-info');
    const open = el.style.display !== 'none';
    el.style.display = open ? 'none' : '';
    e.target.textContent = open ? '📱 QRコードが読めない場合は ▼' : '📱 QRコードが読めない場合は ▲';
  });
  document.getElementById('btn-copy-bk')?.addEventListener('click', () => {
    App.kkCopyText((d.backup_codes || []).join('\n'), 'バックアップコードをコピーしました。');
  });
  document.getElementById('btn-dl-bk')?.addEventListener('click', () => {
    const txt = 'お小遣い帳 バックアップコード\nユーザー: ' + d.username +
      '\n生成日時: ' + new Date().toLocaleString('ja-JP') +
      '\n\n' + (d.backup_codes || []).join('\n') +
      '\n\n※ 各コードは1回のみ使用できます。大切に保管してください。';
    const blob = new Blob([txt], { type: 'text/plain;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'okodukai-' + d.username.replace(/[^A-Za-z0-9_\-]/g, '_') + '-backupcode.txt';
    document.body.appendChild(a); a.click(); document.body.removeChild(a); URL.revokeObjectURL(url);
  });
  document.getElementById('form-setup-totp')?.addEventListener('submit', e => {
    e.preventDefault();
    handleSettingsAction('setup_totp', { current_password: e.target.current_password.value }, () => App.navigate('settings', { totp: 'setup' }));
  });
  document.getElementById('form-verify-totp')?.addEventListener('submit', e => {
    e.preventDefault();
    handleSettingsAction('verify_totp', { code: e.target.code.value }, data => App.navigate('settings', { totp: 'backup', k: data.k }));
  });
  document.getElementById('btn-cancel-totp')?.addEventListener('click', () => handleSettingsAction('cancel_totp_setup', {}));
  document.getElementById('btn-disable-totp')?.addEventListener('click', () => {
    if (!confirm('TOTP（認証アプリ）を無効にしますか？パスキーは残りますが、バックアップコードは無効になります。')) return;
    handleSettingsAction('disable_totp', {});
  });
  document.getElementById('btn-reset-totp')?.addEventListener('click', () => {
    handleSettingsAction('setup_totp', {}, () => App.navigate('settings', { totp: 'setup' }));
  });
  document.getElementById('btn-regen-bk')?.addEventListener('click', () => {
    if (!confirm('バックアップコードを再生成しますか？古いコードは使えなくなります。')) return;
    handleSettingsAction('regenerate_backup_codes', {}, data => App.navigate('settings', { totp: 'backup', k: data.k }));
  });

  // Device name auto-detect
  (async function () {
    const passkeyInp = document.getElementById('passkey-device-name');
    const trustedInp = document.getElementById('trusted-device-name');
    if (!passkeyInp && !trustedInp) return;
    const ua = navigator.userAgent || '';
    let os = /iPhone/.test(ua) ? 'iPhone' : /iPad/.test(ua) ? 'iPad' : /Android/.test(ua) ? 'Android'
      : /Macintosh/.test(ua) ? 'Mac' : /Windows/.test(ua) ? 'Windows' : /Linux/.test(ua) ? 'Linux' : 'デバイス';
    let model = '';
    try {
      if (navigator.userAgentData?.getHighEntropyValues) {
        const v = await navigator.userAgentData.getHighEntropyValues(['model', 'platform']);
        model = (v.model || '').trim();
        if (!os && v.platform) os = v.platform;
      }
    } catch (e) {}
    if (!model) {
      const m = ua.match(/Android\s[\d.]+;\s*([^;)]+)[;)]/i);
      if (m && m[1]) model = m[1].trim();
    }
    const name = model ? `${model} (${os})` : os;
    if (passkeyInp && !passkeyInp.value) passkeyInp.value = name;
    if (trustedInp && !trustedInp.value) trustedInp.value = name;
  })();

  // Passkey register & delete
  document.querySelectorAll('.btn-del-pk').forEach(btn => {
    btn.addEventListener('click', () => {
      if (!confirm('削除しますか？')) return;
      handleSettingsAction('delete_passkey', { passkey_id: btn.dataset.id });
    });
  });
  document.getElementById('btn-register-pk')?.addEventListener('click', async () => {
    const st = document.getElementById('passkey-status');
    if (!window.PublicKeyCredential) {
      st.textContent = 'このブラウザはパスキーに対応していません。'; st.style.color = 'var(--danger)'; return;
    }
    st.textContent = '登録中...'; st.style.color = 'var(--muted)';
    try {
      const cred = await navigator.credentials.create({
        publicKey: {
          challenge: App.base64AnyToArrayBuffer(d.pk_register_challenge),
          rp: { name: 'お小遣い帳', id: d.rp_id },
          user: { id: new Uint8Array(d.user_id_bytes || []), name: d.username, displayName: d.username },
          pubKeyCredParams: [{ type: 'public-key', alg: -7 }, { type: 'public-key', alg: -257 }],
          authenticatorSelection: {
            userVerification: d.require_uv ? 'required' : 'preferred',
            residentKey: 'preferred', requireResidentKey: false,
          },
          timeout: 120000, attestation: 'none',
        },
      });
      let pubKey = '';
      try { if (typeof cred.response.getPublicKey === 'function') { const b = cred.response.getPublicKey(); if (b) pubKey = App.bufToBase64(b); } } catch (e) {}
      if (!pubKey) { try { pubKey = App.bufToBase64(cred.response.attestationObject); } catch (e) {} }
      const data = {
        id: cred.id, rawId: App.bufToBase64(cred.rawId),
        response: {
          publicKey: pubKey,
          clientDataJSON: App.bufToBase64(cred.response.clientDataJSON),
          attestationObject: App.bufToBase64(cred.response.attestationObject),
        },
        type: cred.type,
      };
      await handleSettingsAction('passkey_register_complete', {
        credential_json: JSON.stringify(data),
        device_name: document.getElementById('passkey-device-name').value,
        current_password: document.getElementById('passkey-current-password').value,
      });
    } catch (e) {
      const msgs = {
        NotAllowedError: 'キャンセルされました。', NotSupportedError: 'このデバイスはパスキー登録に対応していません。',
        InvalidStateError: 'このデバイスは既に登録されています。', SecurityError: 'セキュリティエラー（HTTPSが必要です）。',
        AbortError: 'タイムアウトしました。再度お試しください。',
      };
      st.textContent = msgs[e.name] || ('エラー: ' + (e.message || e.name)); st.style.color = 'var(--danger)';
    }
  });

  // Trusted devices
  document.getElementById('form-td-enabled')?.addEventListener('submit', e => {
    e.preventDefault();
    const f = e.target;
    handleSettingsAction('save_trusted_device_enabled', {
      current_password: f.current_password.value,
      trusted_device_enabled: f.trusted_device_enabled.checked ? '1' : '',
    });
  });
  document.getElementById('form-td-register')?.addEventListener('submit', e => {
    e.preventDefault();
    const f = e.target;
    handleSettingsAction('register_trusted_device', {
      trusted_device_name: f.trusted_device_name.value,
      current_password: f.current_password.value,
    });
  });
  document.querySelectorAll('.btn-del-td').forEach(btn => {
    btn.addEventListener('click', () => {
      if (!confirm('信頼済みデバイスを削除しますか？')) return;
      handleSettingsAction('delete_trusted_device', { trusted_device_id: btn.dataset.id });
    });
  });

  // Export & Backup
  document.getElementById('btn-export-wallet')?.addEventListener('click', () => {
    const sel = document.getElementById('export-wallet-select');
    if (!sel || !sel.value) { alert('ウォレットを選択してください。'); return; }
    App.openReauthModal('backup_wallet', '', '🔐 エクスポートの認証', 'ウォレット別CSVをエクスポートするために認証してください。', hasPasskey, { wallet_id: sel.value });
  });
  document.getElementById('btn-export-period')?.addEventListener('click', () => {
    App.openReauthModal('backup_period', '', '🔐 エクスポートの認証', '期間別CSVをエクスポートするために認証してください。', hasPasskey, {
      period_from: document.getElementById('exp-from-val')?.value || '',
      period_to: document.getElementById('exp-to-val')?.value || '',
    });
  });
  document.getElementById('btn-start-backup')?.addEventListener('click', () => {
    App.openReauthModal('backup_full', '', '🔐 バックアップの認証', 'バックアップを開始するために認証してください。', hasPasskey);
  });
  document.getElementById('btn-copy-bpw')?.addEventListener('click', () => App.kkCopyText(d.backup_pw));
  document.getElementById('btn-dl-bpw')?.addEventListener('click', async () => {
    const r = await Api.download('backup_pw_download', {}, 'okodukai-pw.txt');
    if (!r.ok) { App.setFlash('error', r.data?.error || 'ダウンロードに失敗しました。'); App.reload(); }
  });
  document.getElementById('btn-dl-bzip')?.addEventListener('click', async () => {
    const r = await Api.download('backup_download', {}, 'okodukai-backup.zip');
    if (!r.ok) { App.setFlash('error', r.data?.error || 'ダウンロードに失敗しました。'); App.reload(); }
  });

  // Import
  document.getElementById('btn-start-import')?.addEventListener('click', () => {
    App.openReauthModal('import', '', '🔐 インポートの認証', 'CSVをインポートするために認証してください。', hasPasskey);
  });
  document.getElementById('csv-file-input')?.addEventListener('change', e => {
    const lbl = document.getElementById('csv-fname');
    if (lbl) lbl.textContent = e.target.files?.[0]?.name || '選択なし';
  });
  document.getElementById('form-import-upload')?.addEventListener('submit', async e => {
    e.preventDefault();
    const inp = document.getElementById('csv-file-input');
    if (!inp?.files?.length) { alert('CSVファイルを選択してください。'); return; }
    const fd = new FormData();
    fd.append('csv_file', inp.files[0]);
    const r = await Api.post('import_upload', fd);
    if (r.data && r.data.ok) App.navigate('settings', { reauth_done: 'import' });
    else { App.setFlash('error', r.data?.error || 'アップロードに失敗しました。'); App.reload(); }
  });
  document.getElementById('btn-exec-import')?.addEventListener('click', async () => {
    if (!confirm('CSVをインポートしますか？')) return;
    const r = await Api.post('import_csv', {});
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    App.navigate('settings');
  });
  document.getElementById('btn-cancel-import')?.addEventListener('click', async () => {
    const r = await Api.post('cancel_import', {});
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    App.navigate('settings');
  });

  // Delete all
  document.getElementById('btn-start-delete-all')?.addEventListener('click', () => {
    App.openReauthModal('delete_all', '', '🔐 家計簿データ削除の認証', '家計簿データを削除するために認証してください。', hasPasskey);
  });
  document.getElementById('form-delete-all')?.addEventListener('submit', async e => {
    e.preventDefault();
    if (!confirm('本当に家計簿データを削除しますか？')) return;
    const r = await Api.post('delete_all_confirmed', { confirm_text: e.target.confirm_text.value });
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    App.navigate('settings');
  });
};
