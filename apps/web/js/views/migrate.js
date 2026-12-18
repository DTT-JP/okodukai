window.Views = window.Views || {};
window.Views.migrate = function (params, state) {
  const esc = App.escHtml;
  const html = `
    <div class="auth-wrapper">
      <div class="auth-card mig-card">
        <div class="auth-title">🔐 データを移行しています</div>
        <div class="auth-sub">ログイン処理中 — ${esc(state.pending_username || '')} さんのデータを、より安全性の高い暗号化形式（改ざん検知付き）に変換しています。</div>
        <div id="mig-running">
          <div class="mig-stage"><span class="mig-dot" id="dot-count"></span>データ量を確認中</div>
          <div class="mig-stage"><span class="mig-dot" id="dot-conv"></span>暗号化形式の変換</div>
          <div class="mig-stage"><span class="mig-dot" id="dot-veri"></span>1件ずつ値の照合検証</div>
          <div class="mig-bar"><div id="mig-fill"></div></div>
          <div class="mig-stats">
            <span id="mig-count">… / …</span>
            <span id="mig-eta">残り時間を算出中…</span>
          </div>
          <div class="mig-stats" style="justify-content:flex-start;margin-top:.2rem">
            <span><span class="mig-spinner"></span>安全のため変換前のデータを退避しながら処理しています</span>
          </div>
        </div>
        <div id="mig-done" style="display:none">
          <div class="mig-done">✅ <strong>データ移行が完了しました。</strong><br>
            <span style="font-size:.8rem;color:var(--muted)">変換したセル数: <span id="mig-total"></span> 件／所要時間: <span id="mig-time"></span></span>
          </div>
          <button class="mig-continue" id="btn-continue">続行して ホーム へ</button>
        </div>
        <div id="mig-failed" style="display:none">
          <div class="mig-fail">
            ⚠️ <strong>データの移行を完了できませんでした。</strong><br>
            <span id="mig-failmsg"></span>
            <span style="color:var(--muted)">お使いのデータは一切変更されていません（移行前のまま安全に保たれています）。</span>
          </div>
          <button class="mig-continue" id="btn-retry">もう一度移行する</button>
          <button type="button" class="mig-continue" id="btn-mig-logout" style="margin-top:.6rem;background:var(--surface2,#333);color:var(--text,#fff)">ログアウト</button>
        </div>
      </div>
    </div>`;
  App.renderAuthShell(html, 'login_migrate');

  const els = id => document.getElementById(id);
  let startT = performance.now();
  let migTotal = 0, migDone = 0;

  function showDot(id, st) {
    const d = els(id);
    if (!d) return;
    d.classList.remove('active');
    d.classList.toggle('done', st === 'done');
    if (st === 'active') d.classList.add('active');
  }
  function fmtTime(sec) {
    if (!isFinite(sec) || sec < 0) return '算出中…';
    if (sec < 1) return 'まもなく完了';
    if (sec < 60) return Math.ceil(sec) + ' 秒';
    return Math.ceil(sec / 60) + ' 分';
  }
  function updateUi() {
    const pct = migTotal > 0 ? Math.min(100, Math.round(migDone / migTotal * 100)) : 100;
    els('mig-fill').style.width = pct + '%';
    els('mig-count').textContent = migDone + ' / ' + migTotal + ' 件';
    const el = (performance.now() - startT) / 1000;
    els('mig-eta').textContent = '残り時間: ' + fmtTime((migTotal - migDone) * (migDone > 0 ? el / migDone : 0));
  }
  async function postStep(step) {
    const res = await Api.post('migrate', { mig_step: step });
    if (res.status === 401) {
      App.navigate('login');
      throw new Error('session');
    }
    return res.data;
  }
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  const REASONS = {
    decrypt: '一部のデータを旧形式として読み取れませんでした。',
    verify: '変換後の値が元の値と一致しなかったため、安全のため中止しました。',
    conflict: '移行中にデータが変更されたため中止しました。',
    empty: '必須データが空のセルがあります。管理者に連絡してください。',
    system: 'サーバ側の処理に失敗しました。',
  };
  function showFailed(reason) {
    els('mig-running').style.display = 'none';
    els('mig-failmsg').textContent = (REASONS[reason] || '') + ' ';
    els('mig-failed').style.display = 'block';
  }
  async function run() {
    startT = performance.now();
    migDone = 0;
    els('mig-failed').style.display = 'none';
    els('mig-running').style.display = 'block';
    showDot('dot-count', 'active'); showDot('dot-conv', ''); showDot('dot-veri', '');

    let init, busy = 0;
    while (true) {
      init = await postStep('mig_init');
      if (!init.busy) break;
      if (++busy > 40) { showFailed('system'); return; }
      await sleep(500);
    }
    if (init.failed) { showFailed(init.reason); return; }
    if (!init.ok) { showFailed('system'); return; }
    migTotal = init.total;
    showDot('dot-count', 'done');
    showDot('dot-conv', migTotal > 0 ? 'active' : 'done');
    updateUi();

    while (migTotal > 0) {
      const r = await postStep('mig_batch');
      if (r.busy) { if (++busy > 40) { showFailed('system'); return; } await sleep(500); continue; }
      if (r.failed) { showFailed(r.reason); return; }
      migDone = r.done;
      updateUi();
      if (r.complete) break;
    }
    showDot('dot-conv', 'done');
    showDot('dot-veri', 'active');
    const c = await postStep('mig_commit');
    if (c.busy) { showFailed('system'); return; }
    if (c.failed) { showFailed(c.reason); return; }
    showDot('dot-veri', 'done');
    els('mig-running').style.display = 'none';
    els('mig-total').textContent = (c.cells ?? migTotal) + ' 件';
    els('mig-time').textContent = (Math.round((performance.now() - startT) / 100) / 10) + ' 秒';
    els('mig-done').style.display = 'block';
    const b = els('btn-continue');
    b.onclick = () => {
      b.disabled = true;
      const target = (c.relogin || String(c.redirect || '').includes('login')) ? 'login' : 'dashboard';
      App.navigate(target);
    };
    b.focus();
  }
  els('btn-retry').onclick = () => { run().catch(() => showFailed('system')); };
  els('btn-mig-logout').onclick = async () => {
    await Api.post('logout');
    App.navigate('login');
  };
  run().catch(() => showFailed('system'));
};
