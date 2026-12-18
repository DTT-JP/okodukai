window.Views = window.Views || {};
window.Views.wallet_detail = async function (params) {
  const esc = App.escHtml;
  const res = await Api.get('wallet_detail', { wallet_id: params.get('wallet_id') || '' });
  if (!res.data || !res.data.ok) {
    App.setFlash('error', (res.data && res.data.error) || 'ウォレット残高推移の読み込みに失敗しました。');
    App.renderAppShell('', 'wallet_detail');
    return;
  }
  const d = res.data;
  const wallets = d.wallets || [];
  const wallet = d.wallet;
  const txs = d.transactions || [];
  const curBal = Number(d.current_balance || 0);

  const opts = wallets.map(w =>
    `<option value="${w.id}" ${Number(w.id) === Number(d.wallet_id) ? 'selected' : ''}>${App.walletTypeIcon(w.type)} ${esc(w.name)}${w.is_active ? '' : '（非表示）'}</option>`
  ).join('');

  let bodyHtml = '';
  if (!wallet) {
    bodyHtml = `<div class="card"><div class="empty-state"><div class="icon">💳</div><div>ウォレットがありません</div></div></div>`;
  } else {
    bodyHtml = `
      <div class="card mb-2">
        <div class="card-title">現在のウォレット残高</div>
        <div style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap">
          <div style="font-weight:600">${App.walletTypeIcon(wallet.type)} ${esc(wallet.name)}</div>
          <div class="stat-value ${curBal >= 0 ? 'stat-income' : 'stat-expense'}" style="font-size:1.25rem">${App.formatMoney(curBal)}</div>
        </div>
      </div>`;
    if (!txs.length) {
      bodyHtml += `<div class="card"><div class="empty-state"><div class="icon">📋</div><div>このウォレットの取引はありません</div></div></div>`;
    } else {
      bodyHtml += `
        <div class="card" id="desktop-list">
          <div class="table-wrap">
            <table>
              <thead><tr><th>日付</th><th>種別</th><th>内容</th><th>カテゴリ</th><th class="text-right">入出金</th><th class="text-right">取引後残高</th></tr></thead>
              <tbody>
                ${txs.map(t => {
                  const pwb = Number(t.post_wallet_balance ?? 0);
                  return `
                    <tr>
                      <td class="text-muted text-sm" style="white-space:nowrap">${esc(App.formatSlashDate(t.t_date))}</td>
                      <td><span class="badge badge-${esc(t.type)}">${t.type === 'income' ? '収入' : '支出'}</span></td>
                      <td>${esc(t.description || '—')}</td>
                      <td class="text-sm">${esc(t.cat_name)}</td>
                      <td class="text-right amount-${esc(t.type)}" style="white-space:nowrap;font-family:'DM Mono',monospace">${t.type === 'income' ? '+' : '-'}${App.formatMoney(t.amount)}</td>
                      <td class="text-right ${pwb >= 0 ? 'stat-income' : 'stat-expense'}" style="white-space:nowrap;font-family:'DM Mono',monospace">${App.formatMoney(pwb)}</td>
                    </tr>`;
                }).join('')}
              </tbody>
            </table>
          </div>
        </div>
        <div class="tx-list" id="mobile-list">
          ${txs.map(t => {
            const pwb = Number(t.post_wallet_balance ?? 0);
            return `
              <div class="tx-card">
                <div class="tx-row1">
                  <div style="display:flex;align-items:center;gap:.4rem">
                    <span class="tx-date">${esc(App.formatSlashDate(t.t_date))}</span>
                    <span class="badge badge-${esc(t.type)}">${t.type === 'income' ? '収入' : '支出'}</span>
                  </div>
                  <span class="tx-amount ${t.type === 'income' ? 'amount-income' : 'amount-expense'}">${t.type === 'income' ? '+' : '-'}${App.formatMoney(t.amount)}</span>
                </div>
                <div style="font-size:.875rem;font-weight:500;margin-bottom:.28rem;color:var(--text)">${esc(t.description || '（内容なし）')}</div>
                <div class="tx-row2" style="justify-content:space-between">
                  <span class="tx-meta">${esc(t.cat_name)}</span>
                  <span class="tx-meta" style="font-family:'DM Mono',monospace">取引後 ${App.formatMoney(pwb)}</span>
                </div>
              </div>`;
          }).join('')}
        </div>`;
    }
  }

  const html = `
    <div class="page-header">
      <div class="flex justify-between items-center" style="gap:.75rem;flex-wrap:wrap">
        <div><h1>ウォレット残高推移</h1><p>ウォレットごとの入出金内容と取引後残高</p></div>
        <a class="btn btn-secondary" href="#/wallets">← ウォレット管理へ</a>
      </div>
    </div>
    <div class="card mb-2">
      <form id="form-wallet-select" class="grid-2" style="align-items:end">
        <div class="form-group" style="margin-bottom:0">
          <label>ウォレットを選択</label>
          <select name="wallet_id" id="wallet-detail-select" required>${opts}</select>
        </div>
        <button class="btn btn-primary" type="submit">表示する</button>
      </form>
    </div>
    ${bodyHtml}`;

  App.renderAppShell(html, 'wallet_detail');

  const updateDisplay = () => {
    const dt = document.getElementById('desktop-list');
    const mb = document.getElementById('mobile-list');
    if (!dt || !mb) return;
    const isWide = window.innerWidth >= 769;
    dt.style.display = isWide ? '' : 'none';
    mb.style.display = isWide ? 'none' : '';
  };
  updateDisplay();
  App.setResizeHandler(updateDisplay);

  document.getElementById('wallet-detail-select')?.addEventListener('change', e => {
    App.navigate('wallet_detail', { wallet_id: e.target.value });
  });
  document.getElementById('form-wallet-select')?.addEventListener('submit', e => {
    e.preventDefault();
    App.navigate('wallet_detail', { wallet_id: e.target.wallet_id.value });
  });
};
