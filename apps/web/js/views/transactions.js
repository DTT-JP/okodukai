window.Views = window.Views || {};
window.Views.transactions = async function (params) {
  const esc = App.escHtml;
  const res = await Api.get('transactions', {
    year: params.get('year') || '',
    month: params.get('month') || '',
  });
  if (!res.data || !res.data.ok) {
    App.setFlash('error', (res.data && res.data.error) || '収支明細の読み込みに失敗しました。');
    App.renderAppShell('', 'transactions');
    return;
  }
  const d = res.data;
  const year = d.year, month = d.month;
  const sum = d.summary;
  const txs = d.transactions || [];
  const b = sum.balance;

  const makeDetail = t => ({
    date: App.formatDateJp(t.t_date),
    type: t.type,
    amount: t.amount,
    cat_name: t.cat_name,
    wallet_name: t.wallet_name,
    wallet_icon: App.walletTypeIcon(t.wallet_type),
    description: t.description,
    notes: t.notes,
    post_wallet_balance: t.post_wallet_balance ?? null,
  });

  const makeFill = t => JSON.stringify({
    id: t.id, type: t.type, wallet_id: t.wallet_id, category_id: t.category_id,
    amount: t.amount, description: t.description, notes: t.notes, t_date: t.t_date,
    year, month,
  });

  const listHtml = !txs.length ? `
    <div class="card"><div class="empty-state"><div class="icon">📋</div><div>この月の取引はありません</div></div></div>` : `
    <div class="card" id="desktop-list">
      <div class="table-wrap">
        <table>
          <thead><tr>
            <th>日付</th><th>種別</th><th>内容</th><th>カテゴリ</th><th>ウォレット</th>
            <th class="text-right" style="min-width:90px">金額</th><th class="text-right" style="min-width:110px">取引後残高</th><th style="min-width:100px"></th>
          </tr></thead>
          <tbody>
            ${txs.map((t, idx) => {
              const pwb = Number(t.post_wallet_balance ?? 0);
              return `
                <tr>
                  <td class="text-muted text-sm" style="white-space:nowrap">${esc(App.formatShortDateDow(t.t_date))}</td>
                  <td><span class="badge badge-${esc(t.type)}">${t.type === 'income' ? '収入' : '支出'}</span></td>
                  <td style="cursor:pointer;max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"
                      class="tx-detail-trigger" data-idx="${idx}">${esc(t.description || '—')}</td>
                  <td class="text-sm">${esc(t.cat_name)}</td>
                  <td class="text-sm text-muted" style="white-space:nowrap">${App.walletTypeIcon(t.wallet_type)} ${esc(t.wallet_name)}</td>
                  <td class="text-right amount-${esc(t.type)}" style="white-space:nowrap;font-family:'DM Mono',monospace">
                    ${t.type === 'income' ? '+' : '-'}${App.formatMoney(t.amount)}
                  </td>
                  <td class="text-right ${pwb >= 0 ? 'stat-income' : 'stat-expense'}" style="white-space:nowrap;font-family:'DM Mono',monospace;font-size:.78rem">
                    ${App.formatMoney(pwb)}
                  </td>
                  <td>
                    <div class="flex gap-sm">
                      <button class="btn btn-secondary btn-sm" data-modal-open="modal-edit" data-fill='${esc(makeFill(t))}'>編集</button>
                      <button class="btn btn-danger btn-sm btn-del-tx" data-id="${t.id}">削除</button>
                    </div>
                  </td>
                </tr>`;
            }).join('')}
          </tbody>
        </table>
      </div>
    </div>
    <div class="tx-list" id="mobile-list">
      ${txs.map((t, idx) => {
        const pwb = Number(t.post_wallet_balance ?? 0);
        return `
          <div class="tx-card">
            <div class="tx-row1" style="margin-bottom:.3rem">
              <div style="display:flex;align-items:center;gap:.4rem">
                <span class="tx-date">${esc(App.formatShortDate(t.t_date))}</span>
                <span class="badge badge-${esc(t.type)}">${t.type === 'income' ? '収入' : '支出'}</span>
              </div>
              <span class="tx-amount ${t.type === 'income' ? 'amount-income' : 'amount-expense'}">
                ${t.type === 'income' ? '+' : '-'}${App.formatMoney(t.amount)}
              </span>
            </div>
            <div class="text-right text-muted" style="font-size:.72rem;font-family:'DM Mono',monospace;margin-top:-.2rem;margin-bottom:.3rem">
              取引後 ${App.formatMoney(pwb)}
            </div>
            <div style="font-size:.875rem;font-weight:500;margin-bottom:.28rem;cursor:pointer;color:var(--text)"
                 class="tx-detail-trigger" data-idx="${idx}">${esc(t.description || '（内容なし）')}</div>
            <div class="tx-row2" style="margin-bottom:.45rem">
              <span class="tx-meta">${esc(t.cat_name)}</span>
              <span class="tx-meta">${App.walletTypeIcon(t.wallet_type)} ${esc(t.wallet_name)}</span>
            </div>
            <div class="flex gap-sm">
              <button class="btn btn-secondary btn-sm" style="flex:1" data-modal-open="modal-edit" data-fill='${esc(makeFill(t))}'>✏️ 編集</button>
              <button class="btn btn-danger btn-sm btn-del-tx" style="flex:1" data-id="${t.id}">🗑️ 削除</button>
            </div>
          </div>`;
      }).join('')}
    </div>`;

  const activeWalletOpts = (d.wallets || []).map(w =>
    `<option value="${w.id}">${App.walletTypeIcon(w.type)} ${esc(w.name)}</option>`
  ).join('');
  const allWalletOpts = (d.all_wallets || []).map(w =>
    `<option value="${w.id}">${App.walletTypeIcon(w.type)} ${esc(w.name)}${w.is_active ? '' : '（非表示）'}</option>`
  ).join('');
  const catOpts = (d.categories || []).map(c =>
    `<option value="${c.id}" data-type="${esc(c.type)}">${esc(c.name)}</option>`
  ).join('');

  const html = `
    <div class="page-header">
      <div class="flex justify-between items-center">
        <div><h1>収支明細</h1><p>${year}年${month}月 — ${sum.count}件</p></div>
        <button class="btn btn-primary" data-modal-open="modal-add">＋ 追加</button>
      </div>
    </div>
    <div class="month-nav">
      <a href="#/transactions?year=${d.prev.year}&month=${d.prev.month}">← 前月</a>
      <h2>${year}年 ${month}月</h2>
      <a href="#/transactions?year=${d.next.year}&month=${d.next.month}">翌月 →</a>
    </div>
    <div class="grid-3 mb-2">
      <div class="card"><div class="card-title">収入</div><div class="stat-value stat-income" style="font-size:1.1rem">${App.formatMoney(sum.income)}</div></div>
      <div class="card"><div class="card-title">支出</div><div class="stat-value stat-expense" style="font-size:1.1rem">${App.formatMoney(sum.expense)}</div></div>
      <div class="card"><div class="card-title">収支</div><div class="stat-value ${b >= 0 ? 'stat-income' : 'stat-expense'}" style="font-size:1.1rem">${(b >= 0 ? '+' : '') + App.formatMoney(b)}</div></div>
    </div>
    ${listHtml}
    <div class="modal-overlay" id="modal-add">
      <div class="modal">
        <div class="modal-title">＋ 取引追加</div>
        <form id="form-add-tx">
          <input type="hidden" name="year" value="${year}">
          <input type="hidden" name="month" value="${month}">
          <div class="form-group">
            <label>種別</label>
            <div class="radio-group">
              <label class="radio-expense"><input type="radio" name="type" value="expense" checked> 💸 支出</label>
              <label class="radio-income"><input type="radio" name="type" value="income"> 💰 収入</label>
            </div>
          </div>
          <div class="form-group">
            <label>日付</label>
            <div class="date-input-wrap">
              <input class="date-display" type="text" placeholder="yyyy/mm/dd" autocomplete="off" maxlength="10">
              <input class="date-hidden" type="hidden" name="t_date" value="${esc(d.today)}" required>
              <button type="button" class="date-cal-btn">📅</button>
            </div>
          </div>
          <div class="form-group"><label>金額</label><input type="number" name="amount" min="1" required placeholder="例: 1500"></div>
          <div class="form-group"><label>ウォレット</label><select name="wallet_id" required><option value="">選択してください</option>${activeWalletOpts}</select></div>
          <div class="form-group"><label>カテゴリ</label><select name="category_id" required><option value="">選択してください</option>${catOpts}</select></div>
          <div class="form-group"><label>内容（任意）</label><input type="text" name="description" maxlength="200" placeholder="例: スーパーで買い物"></div>
          <div class="form-group"><label>詳細メモ（任意）</label><textarea name="notes" maxlength="1000" placeholder="詳細な内容、領収書番号など..." rows="3"></textarea></div>
          <div class="modal-actions">
            <button type="button" class="btn btn-secondary" data-modal-close="modal-add">キャンセル</button>
            <button type="submit" class="btn btn-primary">追加する</button>
          </div>
        </form>
      </div>
    </div>
    <div class="modal-overlay" id="modal-edit">
      <div class="modal">
        <div class="modal-title">✏️ 取引編集</div>
        <form id="form-edit-tx">
          <input type="hidden" name="id" value="">
          <input type="hidden" name="year" value="${year}">
          <input type="hidden" name="month" value="${month}">
          <div class="form-group">
            <label>種別</label>
            <div class="radio-group">
              <label class="radio-expense"><input type="radio" name="type" value="expense"> 💸 支出</label>
              <label class="radio-income"><input type="radio" name="type" value="income"> 💰 収入</label>
            </div>
          </div>
          <div class="form-group">
            <label>日付</label>
            <div class="date-input-wrap">
              <input class="date-display" type="text" placeholder="yyyy/mm/dd" autocomplete="off" maxlength="10">
              <input class="date-hidden" type="hidden" name="t_date" value="" required>
              <button type="button" class="date-cal-btn">📅</button>
            </div>
          </div>
          <div class="form-group"><label>金額</label><input type="number" name="amount" min="1" required></div>
          <div class="form-group"><label>ウォレット</label><select name="wallet_id" required><option value="">選択してください</option>${allWalletOpts}</select></div>
          <div class="form-group"><label>カテゴリ</label><select name="category_id" required><option value="">選択してください</option>${catOpts}</select></div>
          <div class="form-group"><label>内容</label><input type="text" name="description" maxlength="200"></div>
          <div class="form-group"><label>詳細メモ</label><textarea name="notes" maxlength="1000" rows="3"></textarea></div>
          <div class="modal-actions">
            <button type="button" class="btn btn-secondary" data-modal-close="modal-edit">キャンセル</button>
            <button type="submit" class="btn btn-primary">更新する</button>
          </div>
        </form>
      </div>
    </div>`;

  App.renderAppShell(html, 'transactions');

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

  const addM = document.getElementById('modal-add');
  if (addM) App.filterCategories(addM, 'expense');

  document.querySelectorAll('.tx-detail-trigger').forEach(el => {
    el.addEventListener('click', () => {
      const t = txs[Number(el.dataset.idx)];
      if (t) App.showDetail(makeDetail(t));
    });
  });

  document.getElementById('form-add-tx').addEventListener('submit', async e => {
    e.preventDefault();
    const f = e.target;
    const r = await Api.post('add_transaction', {
      type: f.type.value, t_date: f.t_date.value, amount: f.amount.value,
      wallet_id: f.wallet_id.value, category_id: f.category_id.value,
      description: f.description.value, notes: f.notes.value,
      year: f.year.value, month: f.month.value,
    });
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    App.reload();
  });
  document.getElementById('form-edit-tx').addEventListener('submit', async e => {
    e.preventDefault();
    const f = e.target;
    const r = await Api.post('edit_transaction', {
      id: f.id.value, type: f.type.value, t_date: f.t_date.value, amount: f.amount.value,
      wallet_id: f.wallet_id.value, category_id: f.category_id.value,
      description: f.description.value, notes: f.notes.value,
      year: f.year.value, month: f.month.value,
    });
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    App.reload();
  });
  document.querySelectorAll('.btn-del-tx').forEach(btn => {
    btn.addEventListener('click', async () => {
      if (!confirm('削除しますか？')) return;
      const r = await Api.post('delete_transaction', { id: btn.dataset.id, year, month });
      App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
      App.reload();
    });
  });
};
