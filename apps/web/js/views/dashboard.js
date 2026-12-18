window.Views = window.Views || {};
window.Views.dashboard = async function (params) {
  const esc = App.escHtml;
  const view = params.get('view') === 'yearly' ? 'yearly' : 'monthly';
  const res = await Api.get('dashboard', {
    view,
    year: params.get('year') || '',
    month: params.get('month') || '',
  });
  if (!res.data || !res.data.ok) {
    App.setFlash('error', (res.data && res.data.error) || 'ダッシュボードの読み込みに失敗しました。');
    App.renderAppShell('', 'dashboard');
    return;
  }
  const d = res.data;
  const year = d.year, month = d.month;
  const prevYear = year - 1, nextYear = year + 1;
  const sum = d.summary;
  const b = sum.balance;
  const dispAssets = d.is_current_period ? d.total_assets : d.period_end_assets;
  const expEntries = Object.entries(d.exp_cats || {});
  const incEntries = Object.entries(d.inc_cats || {});

  const EXP_PALETTE = ['#fb923c','#f87171','#fbbf24','#e879f9','#60a5fa','#f472b6','#a78bfa','#34d399','#22d3ee'];
  const INC_PALETTE = ['#34d399','#6ee7b7','#a7f3d0','#10b981','#059669','#047857','#d9f99d','#bef264','#86efac'];

  const renderCatList = (entries, total, colorVar, palette) => {
    const safeTotal = Math.max(1, Number(total || 0));
    return entries.map(([cat, amt], i) => `
      <div style="margin-bottom:.42rem;display:flex;align-items:center;gap:.4rem">
        <span style="width:8px;height:8px;border-radius:50%;display:inline-block;flex-shrink:0;background:${palette[i] || palette[0]}"></span>
        <div style="flex:1;min-width:0">
          <div style="display:flex;justify-content:space-between;font-size:.74rem;margin-bottom:.15rem">
            <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(cat)}</span>
            <span style="color:${colorVar};flex-shrink:0;margin-left:.3rem">${Number(amt).toLocaleString('ja-JP')}円 / ${(amt / safeTotal * 100).toFixed(2)}%</span>
          </div>
          <div class="progress-bar"><div class="progress-fill" style="width:${Math.round(amt / safeTotal * 100)}%;background:${palette[i] || palette[0]}"></div></div>
        </div>
      </div>`).join('');
  };

  const piesHtml = (expEntries.length || incEntries.length) ? `
    <div class="grid-2 mb-2">
      <div class="card">
        <div class="section-title">💸 カテゴリ別支出</div>
        ${!expEntries.length ? `<div class="empty-state" style="padding:1.2rem"><div>支出データなし</div></div>` : `
          <div style="display:flex;align-items:center;gap:.9rem;flex-wrap:wrap;">
            <div class="pie-container" style="flex-shrink:0"><canvas id="pieExp" width="150" height="150"></canvas></div>
            <div style="flex:1;min-width:110px">${renderCatList(expEntries, sum.expense, 'var(--expense)', EXP_PALETTE)}</div>
          </div>`}
      </div>
      <div class="card">
        <div class="section-title">💰 カテゴリ別収入</div>
        ${!incEntries.length ? `<div class="empty-state" style="padding:1.2rem"><div>収入データなし</div></div>` : `
          <div style="display:flex;align-items:center;gap:.9rem;flex-wrap:wrap;">
            <div class="pie-container" style="flex-shrink:0"><canvas id="pieInc" width="150" height="150"></canvas></div>
            <div style="flex:1;min-width:110px">${renderCatList(incEntries, sum.income, 'var(--income)', INC_PALETTE)}</div>
          </div>`}
      </div>
    </div>` : '';

  const walletOpts = (d.wallets || []).map(w =>
    `<option value="${w.id}">${App.walletTypeIcon(w.type)} ${esc(w.name)}</option>`
  ).join('');
  const catOpts = (d.categories || []).map(c =>
    `<option value="${c.id}" data-type="${esc(c.type)}">${esc(c.name)}</option>`
  ).join('');

  const html = `
    <div class="page-header">
      <div class="flex justify-between items-center">
        <div>
          <h1>ダッシュボード</h1>
          <p>${esc(d.period_title)}のサマリー</p>
        </div>
        <button class="btn btn-primary" data-modal-open="modal-quick-add">＋ 取引追加</button>
      </div>
    </div>
    <div style="display:flex;gap:.5rem;justify-content:flex-end;margin-bottom:.65rem">
      <a class="btn btn-secondary btn-sm" style="${view === 'monthly' ? 'border-color:var(--accent);color:var(--accent)' : ''}"
         href="#/dashboard?view=monthly&year=${year}&month=${month}">月間</a>
      <a class="btn btn-secondary btn-sm" style="${view === 'yearly' ? 'border-color:var(--accent);color:var(--accent)' : ''}"
         href="#/dashboard?view=yearly&year=${year}&month=${month}">年間</a>
    </div>
    <div class="month-nav">
      ${view === 'monthly'
        ? `<a href="#/dashboard?view=monthly&year=${d.prev.year}&month=${d.prev.month}">← 前月</a>
           <h2>${year}年 ${month}月</h2>
           <a href="#/dashboard?view=monthly&year=${d.next.year}&month=${d.next.month}">翌月 →</a>`
        : `<a href="#/dashboard?view=yearly&year=${prevYear}&month=${month}">← 前年</a>
           <h2>${year}年</h2>
           <a href="#/dashboard?view=yearly&year=${nextYear}&month=${month}">翌年 →</a>`}
    </div>
    <div class="summary-grid mb-2">
      <div class="card">
        <div class="card-title">📈 収入</div>
        <div class="stat-value stat-income">${App.formatMoney(sum.income)}</div>
      </div>
      <div class="card">
        <div class="card-title">📉 支出</div>
        <div class="stat-value stat-expense">${App.formatMoney(sum.expense)}</div>
      </div>
      <div class="card">
        <div class="card-title">⚖️ 収支</div>
        <div class="stat-value ${b >= 0 ? 'stat-income' : 'stat-expense'}">${(b >= 0 ? '+' : '') + App.formatMoney(b)}</div>
      </div>
      <div class="card">
        <div class="card-title">${d.is_current_period ? '💎 現在の総資産' : (view === 'monthly' ? '📅 月末時点の資産' : '📅 年末時点の資産')}</div>
        <div class="stat-value ${dispAssets >= 0 ? 'stat-income' : 'stat-expense'}">${App.formatMoney(dispAssets)}</div>
      </div>
    </div>
    ${piesHtml}
    <div class="card mb-2">
      <div class="section-title">📅 ${year}年 月間推移（収入・支出・総資産）</div>
      <div style="position:relative;height:180px;margin-top:.4rem"><canvas id="yearChart"></canvas></div>
    </div>
    ${view === 'monthly' ? `
    <div class="card mb-2">
      <div class="section-title">📆 ${year}年${month}月 日別推移（支出・収入・資産残高）</div>
      <div style="position:relative;height:180px;margin-top:.4rem"><canvas id="dailyChart"></canvas></div>
    </div>` : ''}
    <div class="modal-overlay" id="modal-quick-add">
      <div class="modal">
        <div class="modal-title">＋ 取引追加</div>
        <form id="form-quick-add">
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
          <div class="form-group"><label>ウォレット</label><select name="wallet_id" required><option value="">選択してください</option>${walletOpts}</select></div>
          <div class="form-group"><label>カテゴリ</label><select name="category_id" required><option value="">選択してください</option>${catOpts}</select></div>
          <div class="form-group"><label>内容（任意）</label><input type="text" name="description" maxlength="200" placeholder="例: ランチ"></div>
          <div class="form-group"><label>詳細メモ（任意）</label><textarea name="notes" maxlength="1000" rows="2" placeholder="詳細メモ..."></textarea></div>
          <div class="modal-actions">
            <button type="button" class="btn btn-secondary" data-modal-close="modal-quick-add">キャンセル</button>
            <button type="submit" class="btn btn-primary">追加する</button>
          </div>
        </form>
      </div>
    </div>`;

  App.renderAppShell(html, 'dashboard');

  const addModal = document.getElementById('modal-quick-add');
  if (addModal) App.filterCategories(addModal, 'expense');
  document.getElementById('form-quick-add')?.addEventListener('submit', async e => {
    e.preventDefault();
    const f = e.target;
    const r = await Api.post('add_transaction', {
      type: f.type.value,
      t_date: f.t_date.value,
      amount: f.amount.value,
      wallet_id: f.wallet_id.value,
      category_id: f.category_id.value,
      description: f.description.value,
      notes: f.notes.value,
      year: f.year.value,
      month: f.month.value,
    });
    App.setFlash(r.data.ok ? 'success' : 'error', r.data.message || r.data.error);
    if (r.data.ok) App.navigate('transactions', { year: f.year.value, month: f.month.value });
    else App.reload();
  });

  if (typeof Chart === 'undefined') return;
  const fmtYen = v => Number(v).toLocaleString('ja-JP') + '円';
  const fmtAxis = v => {
    if (v === 0) return '0';
    const av = Math.abs(v);
    let s = '';
    if (av >= 100000000) s = Math.floor(av / 100000000) + '億円';
    else if (av >= 10000) s = (av / 10000).toFixed(av % 10000 === 0 ? 0 : 1).replace(/\.0$/, '') + '万円';
    else if (av >= 1000) s = Math.floor(av / 1000) + '千円';
    else s = av + '円';
    return v < 0 ? '-' + s : s;
  };
  const pieOpts = total => ({
    responsive: false,
    plugins: { legend: { display: false }, tooltip: { callbacks: { label: ctx => ` ${(ctx.parsed / total * 100).toFixed(2)}%` } } },
    cutout: '65%',
  });
  if (expEntries.length && document.getElementById('pieExp')) {
    const expSum = expEntries.reduce((a, [, v]) => a + Number(v), 0);
    new Chart(document.getElementById('pieExp'), {
      type: 'doughnut',
      data: {
        labels: expEntries.map(([k]) => k),
        datasets: [{ data: expEntries.map(([, v]) => v), backgroundColor: EXP_PALETTE.slice(0, expEntries.length), borderWidth: 0, hoverOffset: 4 }],
      },
      options: pieOpts(expSum),
    });
  }
  if (incEntries.length && document.getElementById('pieInc')) {
    const incSum = incEntries.reduce((a, [, v]) => a + Number(v), 0);
    new Chart(document.getElementById('pieInc'), {
      type: 'doughnut',
      data: {
        labels: incEntries.map(([k]) => k),
        datasets: [{ data: incEntries.map(([, v]) => v), backgroundColor: INC_PALETTE.slice(0, incEntries.length), borderWidth: 0, hoverOffset: 4 }],
      },
      options: pieOpts(incSum),
    });
  }
  const monthly = d.monthly || [];
  new Chart(document.getElementById('yearChart'), {
    type: 'bar',
    data: {
      labels: ['1月','2月','3月','4月','5月','6月','7月','8月','9月','10月','11月','12月'],
      datasets: [
        { type: 'bar', label: '収入', data: monthly.map(m => m.income), backgroundColor: 'rgba(52,211,153,.65)', borderRadius: 4, yAxisID: 'yBar' },
        { type: 'bar', label: '支出', data: monthly.map(m => m.expense), backgroundColor: 'rgba(251,146,60,.65)', borderRadius: 4, yAxisID: 'yBar' },
        { type: 'line', label: '総資産', data: d.yearly_assets || [], borderColor: 'rgba(129,140,248,.9)', backgroundColor: 'rgba(129,140,248,.12)', borderWidth: 2, pointRadius: 3, pointHoverRadius: 5, fill: true, tension: 0.3, yAxisID: 'yLine', spanGaps: true },
      ],
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: { legend: { labels: { color: '#94a3b8', font: { size: 10 } } }, tooltip: { callbacks: { label: ctx => ` ${ctx.dataset.label}: ${fmtYen(ctx.parsed.y)}` } } },
      scales: {
        yBar: { type: 'linear', position: 'left', grid: { color: 'rgba(128,128,128,.1)' }, ticks: { color: '#64748b', font: { size: 10 }, callback: v => fmtAxis(v) } },
        yLine: { type: 'linear', position: 'right', grid: { drawOnChartArea: false }, ticks: { color: '#818cf8', font: { size: 10 }, callback: v => fmtAxis(v) } },
        x: { grid: { color: 'rgba(128,128,128,.1)' }, ticks: { color: '#64748b', font: { size: 10 } } },
      },
    },
  });
  if (view === 'monthly' && document.getElementById('dailyChart')) {
    const dailyLabels = d.daily_labels || [];
    new Chart(document.getElementById('dailyChart'), {
      type: 'bar',
      data: {
        labels: dailyLabels,
        datasets: [
          { type: 'bar', label: '収入', data: d.daily_income || [], backgroundColor: 'rgba(52,211,153,.65)', borderRadius: 3, yAxisID: 'yBar' },
          { type: 'bar', label: '支出', data: d.daily_expense || [], backgroundColor: 'rgba(251,146,60,.65)', borderRadius: 3, yAxisID: 'yBar' },
          { type: 'line', label: '資産残高', data: d.daily_assets || [], borderColor: 'rgba(129,140,248,.9)', backgroundColor: 'rgba(129,140,248,.1)', borderWidth: 2, pointRadius: 2, pointHoverRadius: 4, fill: true, tension: 0.3, yAxisID: 'yLine' },
        ],
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { labels: { color: '#94a3b8', font: { size: 10 } } }, tooltip: { mode: 'index', intersect: false, callbacks: { label: ctx => ` ${ctx.dataset.label}: ${fmtYen(ctx.parsed.y)}` } } },
        scales: {
          yBar: { type: 'linear', position: 'left', grid: { color: 'rgba(128,128,128,.1)' }, ticks: { color: '#64748b', font: { size: 9 }, callback: v => fmtAxis(v) }, stacked: false },
          yLine: { type: 'linear', position: 'right', grid: { drawOnChartArea: false }, ticks: { color: '#818cf8', font: { size: 9 }, callback: v => fmtAxis(v) } },
          x: { grid: { color: 'rgba(128,128,128,.08)' }, ticks: { color: '#64748b', font: { size: 9 }, maxRotation: 0, callback: (val, i) => (i % 5 === 0 || i === dailyLabels.length - 1) ? dailyLabels[i] : '' } },
        },
      },
    });
  }
};
