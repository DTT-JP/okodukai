window.Views = window.Views || {};
window.Views.wallets = async function (params) {
  const esc = App.escHtml;
  const res = await Api.get('wallets', { confirm_delete: params.get('confirm_delete') || '' });
  if (!res.data || !res.data.ok) {
    App.setFlash('error', (res.data && res.data.error) || 'ウォレットの読み込みに失敗しました。');
    App.renderAppShell('', 'wallets');
    return;
  }
  const d = res.data;
  const wallets = d.wallets || [];
  const hasAny2fa = Boolean(d.has_2fa || d.has_passkey);

  const deleteConfirmHtml = d.show_delete_confirm ? `
    <div class="card" style="border-color:rgba(248,113,113,.4);margin-bottom:1rem">
      <div style="color:var(--danger);font-weight:600;margin-bottom:.65rem">🗑️「${esc(d.delete_wallet_name)}」削除確認</div>
      <div style="font-size:.85rem;color:var(--muted);margin-bottom:.85rem">
        このウォレットの<strong style="color:var(--danger)">すべての取引も削除</strong>されます。<br>
        確認のため、ウォレット名「<strong>${esc(d.delete_wallet_name)}</strong>」を入力してください。
      </div>
      <div style="display:flex;gap:.6rem;align-items:center;flex-wrap:wrap">
        <form id="wallet-del-confirm-form" style="display:flex;gap:.6rem;align-items:center;flex-wrap:wrap">
          <input type="text" name="confirm_text" required placeholder="${esc(d.delete_wallet_name)}"
                 style="max-width:220px;font-family:'DM Mono',monospace;letter-spacing:.05em">
          <button type="submit" class="btn btn-danger">削除実行</button>
        </form>
        <button type="button" class="btn btn-secondary" id="btn-cancel-wallet-del">キャンセル</button>
      </div>
    </div>` : '';

  const cardsHtml = wallets.length ? wallets.map(w => {
    const bal = Number(w.balance || 0);
    const fill = JSON.stringify({ id: w.id, name: w.name, gift_number: w.gift_number || '' });
    return `
      <div class="wallet-card ${w.is_active ? '' : 'inactive'}">
        <div class="wallet-icon">${App.walletTypeIcon(w.type)}</div>
        <div class="wallet-name">${esc(w.name)}</div>
        <div style="margin-bottom:.4rem">
          <span class="badge badge-${esc(w.type)}">${App.walletTypeLabel(w.type)}</span>
          ${!w.is_active ? '<span class="badge" style="background:rgba(100,116,139,.2);color:var(--muted)">非表示</span>' : ''}
        </div>
        ${(w.type === 'gift' && w.gift_number) ? `<div class="text-sm text-muted" style="margin-bottom:.35rem;font-family:'DM Mono',monospace;font-size:.72rem">${esc(w.gift_number)}</div>` : ''}
        <div class="wallet-balance ${bal >= 0 ? 'positive' : 'negative'}">${App.formatMoney(bal)}</div>
        <div class="wallet-actions">
          <a class="btn btn-primary btn-sm" href="#/wallet_detail?wallet_id=${w.id}">📈 推移</a>
          <button class="btn btn-secondary btn-sm" data-modal-open="modal-edit-wallet" data-fill='${esc(fill)}'>✏️ 編集</button>
          <button class="btn btn-secondary btn-sm btn-toggle-wallet" data-id="${w.id}" data-next="${w.is_active ? '0' : '1'}">${w.is_active ? '非表示' : '表示'}</button>
          ${hasAny2fa
            ? `<button class="btn btn-danger btn-sm btn-req-del-wallet" data-id="${w.id}" data-name="${esc(w.name)}">🗑️ 削除</button>`
            : `<span class="btn btn-danger btn-sm" style="opacity:.4;cursor:not-allowed" title="2FA設定後に使用可能">🗑️ 削除</span>`}
        </div>
      </div>`;
  }).join('') : `<div class="empty-state" style="grid-column:1/-1"><div class="icon">💳</div><div>ウォレットがありません</div></div>`;

  const html = `
    <div class="page-header">
      <div class="flex justify-between items-center">
        <div><h1>ウォレット管理</h1><p>現金・プリペイド・ギフトの管理</p></div>
        <button class="btn btn-primary" data-modal-open="modal-add-wallet">＋ 追加</button>
      </div>
    </div>
    ${deleteConfirmHtml}
    <div class="wallet-grid">${cardsHtml}</div>
    <div class="modal-overlay" id="modal-add-wallet">
      <div class="modal">
        <div class="modal-title">＋ ウォレット追加</div>
        <form id="form-add-wallet">
          <div class="form-group">
            <label>種別</label>
            <select name="type" required id="add-wallet-type">
              <option value="cash">💴 現金</option>
              <option value="prepaid">💳 プリペイド</option>
              <option value="gift">🎁 ギフト</option>
            </select>
          </div>
          <div class="form-group"><label>名称</label><input type="text" name="name" required maxlength="50" placeholder="例: PayPay、図書カード"></div>
          <div class="form-group" id="gift-add" style="display:none">
            <label>ギフト券番号（任意）</label>
            <input type="text" name="gift_number" maxlength="50" placeholder="例: 1234-5678-9012">
          </div>
          <div class="modal-actions">
            <button type="button" class="btn btn-secondary" data-modal-close="modal-add-wallet">キャンセル</button>
            <button type="submit" class="btn btn-primary">追加する</button>
          </div>
        </form>
      </div>
    </div>
    <div class="modal-overlay" id="modal-edit-wallet">
      <div class="modal">
        <div class="modal-title">✏️ ウォレット編集</div>
        <form id="form-edit-wallet">
          <input type="hidden" name="id" value="">
          <div class="form-group"><label>名称</label><input type="text" name="name" required maxlength="50"></div>
          <div class="form-group"><label>ギフト券番号（任意）</label><input type="text" name="gift_number" maxlength="50"></div>
          <div class="modal-actions">
            <button type="button" class="btn btn-secondary" data-modal-close="modal-edit-wallet">キャンセル</button>
            <button type="submit" class="btn btn-primary">更新する</button>
          </div>
        </form>
      </div>
    </div>`;

  App.renderAppShell(html, 'wallets');

  document.getElementById('add-wallet-type')?.addEventListener('change', e => {
    document.getElementById('gift-add').style.display = e.target.value === 'gift' ? '' : 'none';
  });
  document.getElementById('form-add-wallet')?.addEventListener('submit', async e => {
    e.preventDefault();
    const f = e.target;
    const r = await Api.post('add_wallet', { type: f.type.value, name: f.name.value, gift_number: f.gift_number.value });
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    App.reload();
  });
  document.getElementById('form-edit-wallet')?.addEventListener('submit', async e => {
    e.preventDefault();
    const f = e.target;
    const r = await Api.post('edit_wallet', { id: f.id.value, name: f.name.value, gift_number: f.gift_number.value });
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    App.reload();
  });
  document.querySelectorAll('.btn-toggle-wallet').forEach(btn => {
    btn.addEventListener('click', async () => {
      await Api.post('toggle_wallet', { id: btn.dataset.id, is_active: btn.dataset.next === '1' ? '1' : '' });
      App.reload();
    });
  });
  document.querySelectorAll('.btn-req-del-wallet').forEach(btn => {
    btn.addEventListener('click', () => {
      App.openReauthModal(
        'delete_wallet',
        btn.dataset.id,
        '🗑️ ウォレット削除の認証',
        `「${btn.dataset.name}」を削除するために認証してください。`,
        Boolean(d.has_passkey)
      );
    });
  });
  document.getElementById('wallet-del-confirm-form')?.addEventListener('submit', async e => {
    e.preventDefault();
    if (!confirm(`本当に「${d.delete_wallet_name}」を削除しますか？`)) return;
    const r = await Api.post('delete_wallet_confirmed', {
      wallet_id: d.confirm_delete_id,
      confirm_text: e.target.confirm_text.value,
    });
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    if (r.data.confirm_delete) App.navigate('wallets', { confirm_delete: r.data.confirm_delete });
    else App.navigate('wallets');
  });
  document.getElementById('btn-cancel-wallet-del')?.addEventListener('click', async () => {
    await Api.post('cancel_wallet_delete');
    App.navigate('wallets');
  });
};
