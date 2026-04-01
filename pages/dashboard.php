<?php
$pageTitle = 'ダッシュボード';
$uid  = (int)$_SESSION['user_id'];
$base = appBase();
[$year, $month] = getCurrentYearMonth();
$view = (($_GET['view'] ?? 'monthly') === 'yearly') ? 'yearly' : 'monthly';

$tm         = new TransactionModel();
$wm         = new WalletModel();
$cm         = new CategoryModel();
$summary    = $tm->getMonthlySummary($uid, $year, $month);
$monthly    = $tm->getYearlySummary($uid, $year);
$yearlyAssets = $tm->getYearlyAssets($uid, $year);
$dailySummary = $tm->getDailySummary($uid, $year, $month);
$dailyAssets  = $tm->getDailyAssets($uid, $year, $month);
$wallets    = $wm->getActive($uid);
$categories = $cm->getAll($uid);
[$prev, $next] = prevNextMonth($year, $month);
$today      = date('Y-m-d');

$isCurrentMonth = ($year === (int)date('Y') && $month === (int)date('n'));
$totalAssets    = $wm->getTotalAssets($uid);
$monthEnd = sprintf('%04d-%02d-%02d', $year, $month, cal_days_in_month(CAL_GREGORIAN, $month, $year));
$monthEndAssets = calcAssetsAt($uid, $monthEnd);

if ($view === 'yearly') {
    $from = sprintf('%04d-01-01', $year);
    $to   = sprintf('%04d-12-31', $year);
    $rows = $tm->getAll($uid, $from, $to);
    $income = 0; $expense = 0; $byExpCat = []; $byIncCat = [];
    foreach ($rows as $r) {
        $cn = $r['cat_name'] ?: 'その他';
        if ($r['type'] === 'income') { $income += $r['amount']; $byIncCat[$cn] = ($byIncCat[$cn] ?? 0) + $r['amount']; }
        else                         { $expense += $r['amount']; $byExpCat[$cn] = ($byExpCat[$cn] ?? 0) + $r['amount']; }
    }
    arsort($byExpCat); arsort($byIncCat);
    $summary = ['income'=>$income,'expense'=>$expense,'balance'=>$income-$expense,
                'by_category'=>$byExpCat,'by_inc_category'=>$byIncCat,'count'=>count($rows)];
}

// 日別グラフ用ラベル（その月の日数）
$daysInMonth = cal_days_in_month(CAL_GREGORIAN, $month, $year);
$dailyLabels = array_map(fn($d) => "{$d}日", range(1, $daysInMonth));
$dailyIncome  = array_values(array_map(fn($d) => $d['income'],  $dailySummary));
$dailyExpense = array_values(array_map(fn($d) => $d['expense'], $dailySummary));
$dailyAssetValues = array_values($dailyAssets);

// 円グラフデータ
$expCats = array_slice($summary['by_category'],     0, 6, true);
$incCats = array_slice($summary['by_inc_category'], 0, 6, true);
$isCurrentPeriod = ($view === 'monthly') ? $isCurrentMonth : ($year === (int)date('Y'));
$periodEndAssets = ($view === 'monthly') ? $monthEndAssets : calcAssetsAt($uid, sprintf('%04d-12-31', $year));
$periodTitle = ($view === 'monthly') ? "{$year}年{$month}月" : "{$year}年";
$prevYear = $year - 1; $nextYear = $year + 1;
?>

<div class="page-header">
  <div class="flex justify-between items-center">
    <div>
      <h1>ダッシュボード</h1>
      <p><?= h($periodTitle) ?>のサマリー</p>
    </div>
    <button class="btn btn-primary" data-modal-open="modal-quick-add">＋ 取引追加</button>
  </div>
</div>

<div style="display:flex;gap:.5rem;justify-content:flex-end;margin-bottom:.65rem">
  <a class="btn btn-secondary btn-sm" style="<?= $view==='monthly'?'border-color:var(--accent);color:var(--accent)':'' ?>"
     href="<?= h($base) ?>index.php?page=dashboard&view=monthly&year=<?= $year ?>&month=<?= $month ?>">月間</a>
  <a class="btn btn-secondary btn-sm" style="<?= $view==='yearly'?'border-color:var(--accent);color:var(--accent)':'' ?>"
     href="<?= h($base) ?>index.php?page=dashboard&view=yearly&year=<?= $year ?>&month=<?= $month ?>">年間</a>
</div>

<div class="month-nav">
  <?php if ($view === 'monthly'): ?>
    <a href="<?= h($base) ?>index.php?page=dashboard&view=monthly&year=<?= $prev['year'] ?>&month=<?= $prev['month'] ?>">← 前月</a>
    <h2><?= $year ?>年 <?= $month ?>月</h2>
    <a href="<?= h($base) ?>index.php?page=dashboard&view=monthly&year=<?= $next['year'] ?>&month=<?= $next['month'] ?>">翌月 →</a>
  <?php else: ?>
    <a href="<?= h($base) ?>index.php?page=dashboard&view=yearly&year=<?= $prevYear ?>&month=<?= $month ?>">← 前年</a>
    <h2><?= $year ?>年</h2>
    <a href="<?= h($base) ?>index.php?page=dashboard&view=yearly&year=<?= $nextYear ?>&month=<?= $month ?>">翌年 →</a>
  <?php endif; ?>
</div>

<!-- サマリーカード 4枚 -->
<div class="summary-grid mb-2">
  <div class="card">
    <div class="card-title">📈 収入</div>
    <div class="stat-value stat-income"><?= formatMoney($summary['income']) ?></div>
  </div>
  <div class="card">
    <div class="card-title">📉 支出</div>
    <div class="stat-value stat-expense"><?= formatMoney($summary['expense']) ?></div>
  </div>
  <div class="card">
    <div class="card-title">⚖️ 収支</div>
    <?php $b=$summary['balance']; ?>
    <div class="stat-value <?= $b>=0?'stat-income':'stat-expense' ?>">
      <?= ($b>=0?'+':'').formatMoney($b) ?>
    </div>
  </div>
  <div class="card">
    <div class="card-title"><?= $isCurrentPeriod ? '💎 現在の総資産' : ($view==='monthly'?'📅 月末時点の資産':'📅 年末時点の資産') ?></div>
    <?php $disp = $isCurrentPeriod ? $totalAssets : $periodEndAssets; ?>
    <div class="stat-value <?= $disp>=0?'stat-income':'stat-expense' ?>">
      <?= ($disp<0?'-':'').formatMoney(abs($disp)) ?>
    </div>
  </div>
</div>

<!-- カテゴリ別支出・収入（円グラフ＋横棒グラフ） -->
<?php if (!empty($expCats) || !empty($incCats)): ?>
<div class="grid-2 mb-2">
  <!-- 支出カテゴリ -->
  <div class="card">
    <div class="section-title">💸 カテゴリ別支出</div>
    <?php if (empty($expCats)): ?>
      <div class="empty-state" style="padding:1.2rem"><div>支出データなし</div></div>
    <?php else: ?>
    <div style="display:flex;align-items:center;gap:.9rem;flex-wrap:wrap;">
      <div class="pie-container" style="flex-shrink:0"><canvas id="pieExp" width="150" height="150"></canvas></div>
      <div style="flex:1;min-width:110px">
        <?php $expTotal=max(1,$summary['expense']); $ei=0; ?>
        <?php foreach ($expCats as $cat => $amt): ?>
        <div style="margin-bottom:.42rem;display:flex;align-items:center;gap:.4rem">
          <span class="pie-dot" data-index="<?= $ei++ ?>" data-type="exp" style="width:8px;height:8px;border-radius:50%;display:inline-block;flex-shrink:0"></span>
          <div style="flex:1;min-width:0">
            <div style="display:flex;justify-content:space-between;font-size:.74rem;margin-bottom:.15rem">
              <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= h($cat) ?></span>
              <span style="color:var(--expense);flex-shrink:0;margin-left:.3rem"><?= number_format($amt) ?>円 / <?= number_format($amt/$expTotal*100, 2) ?>%</span>
            </div>
            <div class="progress-bar"><div class="progress-fill pie-bar" data-index="<?= $ei-1 ?>" data-type="exp" style="width:<?= round($amt/$expTotal*100) ?>%"></div></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <!-- 収入カテゴリ -->
  <div class="card">
    <div class="section-title">💰 カテゴリ別収入</div>
    <?php if (empty($incCats)): ?>
      <div class="empty-state" style="padding:1.2rem"><div>収入データなし</div></div>
    <?php else: ?>
    <div style="display:flex;align-items:center;gap:.9rem;flex-wrap:wrap;">
      <div class="pie-container" style="flex-shrink:0"><canvas id="pieInc" width="150" height="150"></canvas></div>
      <div style="flex:1;min-width:110px">
        <?php $incTotal=max(1,$summary['income']); $ii=0; ?>
        <?php foreach ($incCats as $cat => $amt): ?>
        <div style="margin-bottom:.42rem;display:flex;align-items:center;gap:.4rem">
          <span class="pie-dot" data-index="<?= $ii++ ?>" data-type="inc" style="width:8px;height:8px;border-radius:50%;display:inline-block;flex-shrink:0"></span>
          <div style="flex:1;min-width:0">
            <div style="display:flex;justify-content:space-between;font-size:.74rem;margin-bottom:.15rem">
              <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= h($cat) ?></span>
              <span style="color:var(--income);flex-shrink:0;margin-left:.3rem"><?= number_format($amt) ?>円 / <?= number_format($amt/$incTotal*100, 2) ?>%</span>
            </div>
            <div class="progress-bar"><div class="progress-fill pie-bar" data-index="<?= $ii-1 ?>" data-type="inc" style="width:<?= round($amt/$incTotal*100) ?>%"></div></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<!-- 年間月別推移（棒グラフ＋総資産折れ線） -->
<div class="card mb-2">
  <div class="section-title">📅 <?= $year ?>年 月間推移（収入・支出・総資産）</div>
  <div style="position:relative;height:180px;margin-top:.4rem">
    <canvas id="yearChart"></canvas>
  </div>
</div>

<?php if ($view === 'monthly'): ?>
<!-- 日別グラフ（棒グラフ＋資産折れ線） -->
<div class="card mb-2">
  <div class="section-title">📆 <?= $year ?>年<?= $month ?>月 日別推移（支出・収入・資産残高）</div>
  <div style="position:relative;height:180px;margin-top:.4rem">
    <canvas id="dailyChart"></canvas>
  </div>
</div>
<?php endif; ?>

<?= renderAddModal($wallets, $categories, $today, $year, $month, $base) ?>

<style>
.summary-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:.85rem;}
@media(max-width:900px){.summary-grid{grid-template-columns:repeat(2,1fr);}}
@media(max-width:480px){.summary-grid{grid-template-columns:1fr;}}
</style>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
// カテゴリ色パレット
const EXP_PALETTE = ['#fb923c','#f87171','#fbbf24','#e879f9','#60a5fa','#f472b6','#a78bfa','#34d399','#22d3ee'];
const INC_PALETTE = ['#34d399','#6ee7b7','#a7f3d0','#10b981','#059669','#047857','#d9f99d','#bef264','#86efac'];

// 凡例ドット・プログレスバーに色適用
function applyPieColors(type, palette){
  document.querySelectorAll(`.pie-dot[data-type="${type}"]`).forEach(el=>{
    el.style.background = palette[parseInt(el.dataset.index)||0];
  });
  document.querySelectorAll(`.pie-bar[data-type="${type}"]`).forEach(el=>{
    el.style.background = palette[parseInt(el.dataset.index)||0];
  });
}
applyPieColors('exp', EXP_PALETTE);
applyPieColors('inc', INC_PALETTE);

// 金額フォーマット（1円単位、コンマ区切り）
function fmtYen(v){ return Number(v).toLocaleString('ja-JP')+'円'; }
// 縦軸用（n万円など）
function fmtAxis(v){
  if(v===0) return '0';
  const av = Math.abs(v);
  let s = '';
  if(av>=100000000) s = Math.floor(av/100000000)+'億円';
  else if(av>=10000) s = (av/10000).toFixed(av%10000===0?0:1).replace(/\.0$/,'')+'万円';
  else if(av>=1000)  s = Math.floor(av/1000)+'千円';
  else               s = av+'円';
  return v < 0 ? '-'+s : s;
}

// ===== 円グラフ（ドーナツ）=====
const pieOpts = (total) => ({
  responsive:false,
  plugins:{legend:{display:false},tooltip:{callbacks:{
    label: ctx => ` ${(ctx.parsed/total*100).toFixed(2)}%`
  }}},
  cutout:'65%'
});

<?php if (!empty($expCats)): ?>
const expTotal = <?= array_sum($expCats) ?>;
new Chart(document.getElementById('pieExp'),{
  type:'doughnut',
  data:{
    labels: <?= json_encode(array_keys($expCats)) ?>,
    datasets:[{data:<?= json_encode(array_values($expCats)) ?>,
      backgroundColor:EXP_PALETTE.slice(0,<?= count($expCats) ?>),borderWidth:0,hoverOffset:4}]
  },
  options: pieOpts(expTotal)
});
<?php endif; ?>

<?php if (!empty($incCats)): ?>
const incTotal = <?= array_sum($incCats) ?>;
new Chart(document.getElementById('pieInc'),{
  type:'doughnut',
  data:{
    labels: <?= json_encode(array_keys($incCats)) ?>,
    datasets:[{data:<?= json_encode(array_values($incCats)) ?>,
      backgroundColor:INC_PALETTE.slice(0,<?= count($incCats) ?>),borderWidth:0,hoverOffset:4}]
  },
  options: pieOpts(incTotal)
});
<?php endif; ?>

// ===== 年間月別棒グラフ＋総資産折れ線 =====
const monthly = <?= json_encode(array_values($monthly)) ?>;
const yearlyAssets = <?= json_encode(array_values($yearlyAssets)) ?>; // null = データなし

new Chart(document.getElementById('yearChart'),{
  type:'bar',
  data:{
    labels:['1月','2月','3月','4月','5月','6月','7月','8月','9月','10月','11月','12月'],
    datasets:[
      {
        type:'bar', label:'収入',
        data:monthly.map(m=>m.income),
        backgroundColor:'rgba(52,211,153,.65)', borderRadius:4, yAxisID:'yBar'
      },
      {
        type:'bar', label:'支出',
        data:monthly.map(m=>m.expense),
        backgroundColor:'rgba(251,146,60,.65)', borderRadius:4, yAxisID:'yBar'
      },
      {
        type:'line', label:'総資産',
        data:yearlyAssets,
        borderColor:'rgba(129,140,248,.9)', backgroundColor:'rgba(129,140,248,.12)',
        borderWidth:2, pointRadius:3, pointHoverRadius:5,
        fill:true, tension:0.3, yAxisID:'yLine',
        spanGaps:true
      },
    ]
  },
  options:{
    responsive:true, maintainAspectRatio:false,
    plugins:{
      legend:{labels:{color:'#94a3b8',font:{size:10}}},
      tooltip:{callbacks:{
        label: ctx => ` ${ctx.dataset.label}: ${fmtYen(ctx.parsed.y)}`
      }}
    },
    scales:{
      yBar:{
        type:'linear', position:'left',
        grid:{color:'rgba(128,128,128,.1)'},
        ticks:{color:'#64748b',font:{size:10},callback:v=>fmtAxis(v)}
      },
      yLine:{
        type:'linear', position:'right',
        grid:{drawOnChartArea:false},
        ticks:{color:'#818cf8',font:{size:10},callback:v=>fmtAxis(v)}
      },
      x:{grid:{color:'rgba(128,128,128,.1)'},ticks:{color:'#64748b',font:{size:10}}}
    }
  }
});

<?php if ($view === 'monthly'): ?>
// ===== 日別棒グラフ＋資産折れ線 =====
const dailyIncome  = <?= json_encode($dailyIncome) ?>;
const dailyExpense = <?= json_encode($dailyExpense) ?>;
const dailyAssets  = <?= json_encode($dailyAssetValues) ?>;
const dailyLabels  = <?= json_encode($dailyLabels) ?>;

new Chart(document.getElementById('dailyChart'),{
  type:'bar',
  data:{
    labels: dailyLabels,
    datasets:[
      {
        type:'bar', label:'収入',
        data: dailyIncome,
        backgroundColor:'rgba(52,211,153,.65)', borderRadius:3, yAxisID:'yBar'
      },
      {
        type:'bar', label:'支出',
        data: dailyExpense,
        backgroundColor:'rgba(251,146,60,.65)', borderRadius:3, yAxisID:'yBar'
      },
      {
        type:'line', label:'資産残高',
        data: dailyAssets,
        borderColor:'rgba(129,140,248,.9)', backgroundColor:'rgba(129,140,248,.1)',
        borderWidth:2, pointRadius:2, pointHoverRadius:4,
        fill:true, tension:0.3, yAxisID:'yLine'
      },
    ]
  },
  options:{
    responsive:true, maintainAspectRatio:false,
    plugins:{
      legend:{labels:{color:'#94a3b8',font:{size:10}}},
      tooltip:{
        mode:'index', intersect:false,
        callbacks:{
          label: ctx => ` ${ctx.dataset.label}: ${fmtYen(ctx.parsed.y)}`
        }
      }
    },
    scales:{
      yBar:{
        type:'linear', position:'left',
        grid:{color:'rgba(128,128,128,.1)'},
        ticks:{color:'#64748b',font:{size:9},callback:v=>fmtAxis(v)},
        stacked:false
      },
      yLine:{
        type:'linear', position:'right',
        grid:{drawOnChartArea:false},
        ticks:{color:'#818cf8',font:{size:9},callback:v=>fmtAxis(v)}
      },
      x:{
        grid:{color:'rgba(128,128,128,.08)'},
        ticks:{color:'#64748b',font:{size:9},maxRotation:0,
          callback:(val,i)=>(i%5===0||i===dailyLabels.length-1)?dailyLabels[i]:''
        }
      }
    }
  }
});
<?php endif; ?>

// 追加モーダル初期フィルタ
const addModal = document.getElementById('modal-quick-add');
if(addModal) filterCategories(addModal,'expense');
</script>

<?php
function calcAssetsAt(int $uid, string $dateStr): int {
    $db   = Database::getInstance();
    $key  = Encryption::getSessionKey();
    $stmt = $db->prepare('SELECT wallet_id,type,amount_enc FROM transactions WHERE user_id=? AND t_date<=?');
    $stmt->execute([$uid, $dateStr]);
    $bal = [];
    foreach ($stmt->fetchAll() as $r) {
        $a = (int)Encryption::decrypt($r['amount_enc'], $key);
        $bal[$r['wallet_id']] = ($bal[$r['wallet_id']] ?? 0) + ($r['type']==='income' ? $a : -$a);
    }
    return array_sum($bal);
}

function renderTransactionTable(array $txs): string {
    ob_start(); ?>
    <table>
      <thead><tr>
        <th>日付</th><th>種別</th><th>内容</th><th>カテゴリ</th><th>ウォレット</th>
        <th class="text-right">金額</th>
      </tr></thead>
      <tbody>
      <?php foreach ($txs as $t): ?>
      <tr style="cursor:pointer" onclick="showDetail(<?= h(json_encode([
        'date'        => date('Y年n月j日', strtotime($t['t_date'])),
        'type'        => $t['type'],
        'amount'      => $t['amount'],
        'cat_name'    => $t['cat_name'],
        'wallet_name' => $t['wallet_name'],
        'wallet_icon' => walletTypeIcon($t['wallet_type']),
        'description' => $t['description'],
        'notes'       => $t['notes'],
      ])) ?>)">
        <td class="text-muted text-sm" style="white-space:nowrap"><?= h(date('n/j', strtotime($t['t_date']))) ?></td>
        <td><span class="badge badge-<?= h($t['type']) ?>"><?= $t['type']==='income'?'収入':'支出' ?></span></td>
        <td><?= h($t['description']?:'—') ?></td>
        <td class="text-sm"><?= h($t['cat_name']) ?></td>
        <td class="text-sm text-muted"><?= walletTypeIcon($t['wallet_type']) ?> <?= h($t['wallet_name']) ?></td>
        <td class="text-right amount-<?= h($t['type']) ?>" style="white-space:nowrap">
          <?= $t['type']==='income'?'+':'-' ?><?= formatMoney($t['amount']) ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php return ob_get_clean();
}

function renderTransactionCards(array $txs): string {
    ob_start(); ?>
    <?php foreach ($txs as $t): ?>
    <div class="tx-card" onclick="showDetail(<?= h(json_encode([
      'date'        => date('Y年n月j日', strtotime($t['t_date'])),
      'type'        => $t['type'],
      'amount'      => $t['amount'],
      'cat_name'    => $t['cat_name'],
      'wallet_name' => $t['wallet_name'],
      'wallet_icon' => walletTypeIcon($t['wallet_type']),
      'description' => $t['description'],
      'notes'       => $t['notes'],
    ])) ?>)">
      <div class="tx-row1">
        <div style="display:flex;align-items:center;gap:.4rem;min-width:0">
          <span class="tx-date"><?= h(date('n/j', strtotime($t['t_date']))) ?></span>
          <span class="badge badge-<?= h($t['type']) ?>"><?= $t['type']==='income'?'収入':'支出' ?></span>
          <span class="tx-desc"><?= h($t['description']?:'—') ?></span>
        </div>
        <span class="tx-amount <?= $t['type']==='income'?'amount-income':'amount-expense' ?>">
          <?= $t['type']==='income'?'+':'-' ?><?= formatMoney($t['amount']) ?>
        </span>
      </div>
      <div class="tx-row2">
        <span class="tx-meta"><?= h($t['cat_name']) ?></span>
        <span class="tx-meta" style="margin-left:auto"><?= walletTypeIcon($t['wallet_type']) ?> <?= h($t['wallet_name']) ?></span>
      </div>
    </div>
    <?php endforeach;
    return ob_get_clean();
}

function renderAddModal(array $wallets, array $categories, string $today, int $year, int $month, string $base): string {
    ob_start(); ?>
    <div class="modal-overlay" id="modal-quick-add">
      <div class="modal">
        <div class="modal-title">＋ 取引追加</div>
        <form method="POST" action="<?= h($base) ?>index.php?page=transactions&year=<?= $year ?>&month=<?= $month ?>">
          <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
          <input type="hidden" name="action" value="add_transaction">
          <input type="hidden" name="year"  value="<?= $year ?>">
          <input type="hidden" name="month" value="<?= $month ?>">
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
              <input class="date-hidden" type="hidden" name="t_date" value="<?= h($today) ?>" required>
              <button type="button" class="date-cal-btn">📅</button>
            </div>
          </div>
          <div class="form-group">
            <label>金額</label>
            <input type="number" name="amount" min="1" required placeholder="例: 1500">
          </div>
          <div class="form-group">
            <label>ウォレット</label>
            <select name="wallet_id" required>
              <option value="">選択してください</option>
              <?php foreach ($wallets as $w): ?>
              <option value="<?= $w['id'] ?>"><?= walletTypeIcon($w['type']) ?> <?= h($w['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>カテゴリ</label>
            <select name="category_id" required>
              <option value="">選択してください</option>
              <?php foreach ($categories as $c): ?>
              <option value="<?= $c['id'] ?>" data-type="<?= h($c['type']) ?>"><?= h($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>内容（任意）</label>
            <input type="text" name="description" maxlength="200" placeholder="例: ランチ">
          </div>
          <div class="form-group">
            <label>詳細メモ（任意）</label>
            <textarea name="notes" maxlength="1000" rows="2" placeholder="詳細メモ..."></textarea>
          </div>
          <div class="modal-actions">
            <button type="button" class="btn btn-secondary" data-modal-close="modal-quick-add">キャンセル</button>
            <button type="submit" class="btn btn-primary">追加する</button>
          </div>
        </form>
      </div>
    </div>
    <?php return ob_get_clean();
}
?>
