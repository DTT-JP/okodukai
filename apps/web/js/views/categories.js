window.Views = window.Views || {};
window.Views.categories = async function () {
  const esc = App.escHtml;
  const res = await Api.get('categories');
  if (!res.data || !res.data.ok) {
    App.setFlash('error', (res.data && res.data.error) || 'カテゴリの読み込みに失敗しました。');
    App.renderAppShell('', 'categories');
    return;
  }
  const categories = res.data.categories || [];
  const incomes = categories.filter(c => c.type === 'income');
  const expenses = categories.filter(c => c.type === 'expense');

  const renderRows = (list, type, label) => {
    if (!list.length) return `<div class="empty-state" style="padding:1.1rem"><div>なし</div></div>`;
    return list.map(c => {
      const fill = JSON.stringify({ id: c.id, name: c.name, type: c.type });
      return `
        <div style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;padding:.48rem 0;border-bottom:1px solid var(--border);flex-wrap:wrap">
          <div style="display:flex;align-items:center;gap:.4rem;min-width:0;flex:1">
            <span class="badge badge-${type}" style="flex-shrink:0">${label}</span>
            <span style="font-size:.875rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(c.name)}</span>
          </div>
          <div class="flex gap-sm" style="flex-shrink:0">
            <button class="btn btn-secondary btn-sm" data-modal-open="modal-edit-cat" data-fill='${esc(fill)}'>編集</button>
            <button class="btn btn-danger btn-sm btn-del-cat" data-id="${c.id}">削除</button>
          </div>
        </div>`;
    }).join('');
  };

  const html = `
    <div class="page-header">
      <div class="flex justify-between items-center">
        <div><h1>カテゴリ管理</h1><p>収入・支出カテゴリの追加・編集・削除</p></div>
        <button class="btn btn-primary" data-modal-open="modal-add-cat">＋ 追加</button>
      </div>
    </div>
    <div class="grid-2">
      <div class="card">
        <div class="section-title">📈 収入カテゴリ</div>
        ${renderRows(incomes, 'income', '収入')}
      </div>
      <div class="card">
        <div class="section-title">📉 支出カテゴリ</div>
        ${renderRows(expenses, 'expense', '支出')}
      </div>
    </div>
    <div class="modal-overlay" id="modal-add-cat">
      <div class="modal">
        <div class="modal-title">＋ カテゴリ追加</div>
        <form id="form-add-cat">
          <div class="form-group">
            <label>種別</label>
            <div class="radio-group">
              <label class="radio-expense"><input type="radio" name="type" value="expense" checked> 💸 支出用</label>
              <label class="radio-income"><input type="radio" name="type" value="income"> 💰 収入用</label>
            </div>
          </div>
          <div class="form-group">
            <label>カテゴリ名</label>
            <input type="text" name="name" required maxlength="50" placeholder="例: 食費、給与">
          </div>
          <div class="modal-actions">
            <button type="button" class="btn btn-secondary" data-modal-close="modal-add-cat">キャンセル</button>
            <button type="submit" class="btn btn-primary">追加する</button>
          </div>
        </form>
      </div>
    </div>
    <div class="modal-overlay" id="modal-edit-cat">
      <div class="modal">
        <div class="modal-title">✏️ カテゴリ編集</div>
        <form id="form-edit-cat">
          <input type="hidden" name="id" value="">
          <div class="form-group">
            <label>種別</label>
            <div class="radio-group">
              <label class="radio-expense"><input type="radio" name="type" value="expense"> 💸 支出用</label>
              <label class="radio-income"><input type="radio" name="type" value="income"> 💰 収入用</label>
            </div>
          </div>
          <div class="form-group">
            <label>カテゴリ名</label>
            <input type="text" name="name" required maxlength="50">
          </div>
          <div class="modal-actions">
            <button type="button" class="btn btn-secondary" data-modal-close="modal-edit-cat">キャンセル</button>
            <button type="submit" class="btn btn-primary">更新する</button>
          </div>
        </form>
      </div>
    </div>`;

  App.renderAppShell(html, 'categories');

  document.getElementById('form-add-cat').addEventListener('submit', async e => {
    e.preventDefault();
    const r = await Api.post('add_category', {
      type: e.target.type.value,
      name: e.target.name.value,
    });
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    App.reload();
  });
  document.getElementById('form-edit-cat').addEventListener('submit', async e => {
    e.preventDefault();
    const r = await Api.post('edit_category', {
      id: e.target.id.value,
      type: e.target.type.value,
      name: e.target.name.value,
    });
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    App.reload();
  });
  document.querySelectorAll('.btn-del-cat').forEach(btn => {
    btn.addEventListener('click', async () => {
      if (!confirm('削除しますか？')) return;
      const r = await Api.post('delete_category', { id: btn.dataset.id });
      App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
      App.reload();
    });
  });
};
