<?php
if (!defined('APP_NAME')) { http_response_code(404); exit; }
$pageTitle = '収支明細';
$uid  = (int)$_SESSION['user_id'];
$base = appBase();
[$year, $month] = getCurrentYearMonth();

$tm           = new TransactionModel();
$wm           = new WalletModel();
$cm           = new CategoryModel();
$transactions = $tm->getMonthlyWithWalletBalances($uid, $year, $month);
$summary      = $tm->getMonthlySummary($uid, $year, $month);
$wallets      = $wm->getActive($uid);
$allWallets   = $wm->getAll($uid);
$categories   = $cm->getAll($uid);
[$prev, $next] = prevNextMonth($year, $month);
$today = date('Y-m-d');
?>

<div class="page-header">
  <div class="flex justify-between items-center">
    <div>
      <h1>収支明細</h1>
      <p><?= $year ?>年<?= $month ?>月 — <?= $summary['count'] ?>件</p>
    </div>
    <button class="btn btn-primary" data-modal-open="modal-add">＋ 追加</button>
  </div>
</div>

<div class="month-nav">
  <a href="<?= h($base) ?>index.php?page=transactions&year=<?= $prev['year'] ?>&month=<?= $prev['month'] ?>">← 前月</a>
  <h2><?= $year ?>年 <?= $month ?>月</h2>
  <a href="<?= h($base) ?>index.php?page=transactions&year=<?= $next['year'] ?>&month=<?= $next['month'] ?>">翌月 →</a>
</div>

<div class="grid-3 mb-2">
  <div class="card">
    <div class="card-title">収入</div>
    <div class="stat-value stat-income" style="font-size:1.1rem"><?= formatMoney($summary['income']) ?></div>
  </div>
  <div class="card">
    <div class="card-title">支出</div>
    <div class="stat-value stat-expense" style="font-size:1.1rem"><?= formatMoney($summary['expense']) ?></div>
  </div>
  <div class="card">
    <div class="card-title">収支</div>
    <?php $b=$summary['balance']; ?>
    <div class="stat-value <?= $b>=0?'stat-income':'stat-expense' ?>" style="font-size:1.1rem">
      <?= ($b>=0?'+':'').formatMoney($b) ?>
    </div>
  </div>
</div>

<?php if (empty($transactions)): ?>
<div class="card">
  <div class="empty-state">
    <div class="icon">📋</div>
    <div>この月の取引はありません</div>
  </div>
</div>
<?php else: ?>

<!-- デスクトップ: テーブル -->
<div class="card" id="desktop-list">
  <div class="table-wrap">
    <table>
      <thead><tr>
        <th>日付</th><th>種別</th><th>内容</th><th>カテゴリ</th><th>ウォレット</th>
        <th class="text-right" style="min-width:90px">金額</th><th class="text-right" style="min-width:110px">取引後残高</th><th style="min-width:100px"></th>
      </tr></thead>
      <tbody>
      <?php foreach ($transactions as $t): ?>
      <tr>
        <td class="text-muted text-sm" style="white-space:nowrap"><?= h(date('n/j (D)', strtotime($t['t_date']))) ?></td>
        <td><span class="badge badge-<?= h($t['type']) ?>"><?= $t['type']==='income'?'収入':'支出' ?></span></td>
        <td style="cursor:pointer;max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"
            onclick="showDetail(<?= h(jse(makeTxDetail($t))) ?>)"><?= h($t['description']?:'—') ?></td>
        <td class="text-sm"><?= h($t['cat_name']) ?></td>
        <td class="text-sm text-muted" style="white-space:nowrap"><?= walletTypeIcon($t['wallet_type']) ?> <?= h($t['wallet_name']) ?></td>
        <td class="text-right amount-<?= h($t['type']) ?>" style="white-space:nowrap;font-family:'DM Mono',monospace">
          <?= $t['type']==='income'?'+':'-' ?><?= formatMoney($t['amount']) ?>
        </td>
        <td class="text-right <?= ($t['post_wallet_balance'] ?? 0)>=0?'stat-income':'stat-expense' ?>" style="white-space:nowrap;font-family:'DM Mono',monospace;font-size:.78rem">
          <?= (($t['post_wallet_balance'] ?? 0)<0?'-':'') ?><?= formatMoney(abs($t['post_wallet_balance'] ?? 0)) ?>
        </td>
        <td>
          <div class="flex gap-sm">
            <button class="btn btn-secondary btn-sm" data-modal-open="modal-edit"
                    data-fill='<?= h(jse([
                      'id'=>$t['id'],'type'=>$t['type'],'wallet_id'=>$t['wallet_id'],
                      'category_id'=>$t['category_id'],'amount'=>$t['amount'],
                      'description'=>$t['description'],'notes'=>$t['notes'],
                      't_date'=>$t['t_date'],'year'=>$year,'month'=>$month,
                    ])) ?>'>編集</button>
            <form method="POST" style="display:inline" onsubmit="return confirm('削除しますか？')">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="delete_transaction">
              <input type="hidden" name="id" value="<?= $t['id'] ?>">
              <input type="hidden" name="year" value="<?= $year ?>">
              <input type="hidden" name="month" value="<?= $month ?>">
              <button type="submit" class="btn btn-danger btn-sm">削除</button>
            </form>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- モバイル: カードリスト -->
<div class="tx-list" id="mobile-list">
  <?php foreach ($transactions as $t): ?>
  <div class="tx-card">
    <!-- 行1: 日付 種別 / 金額 -->
    <div class="tx-row1" style="margin-bottom:.3rem">
      <div style="display:flex;align-items:center;gap:.4rem">
        <span class="tx-date"><?= h(date('n/j', strtotime($t['t_date']))) ?></span>
        <span class="badge badge-<?= h($t['type']) ?>"><?= $t['type']==='income'?'収入':'支出' ?></span>
      </div>
      <span class="tx-amount <?= $t['type']==='income'?'amount-income':'amount-expense' ?>">
        <?= $t['type']==='income'?'+':'-' ?><?= formatMoney($t['amount']) ?>
      </span>
    </div>
    <div class="text-right text-muted" style="font-size:.72rem;font-family:'DM Mono',monospace;margin-top:-.2rem;margin-bottom:.3rem">
      取引後 <?= (($t['post_wallet_balance'] ?? 0)<0?'-':'') ?><?= formatMoney(abs($t['post_wallet_balance'] ?? 0)) ?>
    </div>
    <!-- 行2: 内容（クリックで詳細） -->
    <div style="font-size:.875rem;font-weight:500;margin-bottom:.28rem;cursor:pointer;color:var(--text)"
         onclick="showDetail(<?= h(jse(makeTxDetail($t))) ?>)">
      <?= h($t['description'] ?: '（内容なし）') ?>
    </div>
    <!-- 行3: カテゴリ・ウォレット -->
    <div class="tx-row2" style="margin-bottom:.45rem">
      <span class="tx-meta"><?= h($t['cat_name']) ?></span>
      <span class="tx-meta"><?= walletTypeIcon($t['wallet_type']) ?> <?= h($t['wallet_name']) ?></span>
    </div>
    <!-- 行4: 編集・削除ボタン -->
    <div class="flex gap-sm">
      <button class="btn btn-secondary btn-sm" style="flex:1" data-modal-open="modal-edit"
              data-fill='<?= h(jse([
                'id'=>$t['id'],'type'=>$t['type'],'wallet_id'=>$t['wallet_id'],
                'category_id'=>$t['category_id'],'amount'=>$t['amount'],
                'description'=>$t['description'],'notes'=>$t['notes'],
                't_date'=>$t['t_date'],'year'=>$year,'month'=>$month,
              ])) ?>'>✏️ 編集</button>
      <form method="POST" style="flex:1" onsubmit="return confirm('削除しますか？')">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="delete_transaction">
        <input type="hidden" name="id" value="<?= $t['id'] ?>">
        <input type="hidden" name="year" value="<?= $year ?>">
        <input type="hidden" name="month" value="<?= $month ?>">
        <button type="submit" class="btn btn-danger btn-sm" style="width:100%">🗑️ 削除</button>
      </form>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<?php endif; ?>

<!-- 追加モーダル -->
<div class="modal-overlay" id="modal-add">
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
        <input type="text" name="description" maxlength="200" placeholder="例: スーパーで買い物">
      </div>
      <div class="form-group">
        <label>詳細メモ（任意）</label>
        <textarea name="notes" maxlength="1000" placeholder="詳細な内容、領収書番号など..." rows="3"></textarea>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" data-modal-close="modal-add">キャンセル</button>
        <button type="submit" class="btn btn-primary">追加する</button>
      </div>
    </form>
  </div>
</div>

<!-- 編集モーダル -->
<div class="modal-overlay" id="modal-edit">
  <div class="modal">
    <div class="modal-title">✏️ 取引編集</div>
    <form method="POST" action="<?= h($base) ?>index.php?page=transactions&year=<?= $year ?>&month=<?= $month ?>">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="edit_transaction">
      <input type="hidden" name="id" value="">
      <input type="hidden" name="year"  value="<?= $year ?>">
      <input type="hidden" name="month" value="<?= $month ?>">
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
      <div class="form-group">
        <label>金額</label>
        <input type="number" name="amount" min="1" required>
      </div>
      <div class="form-group">
        <label>ウォレット</label>
        <select name="wallet_id" required>
          <option value="">選択してください</option>
          <?php foreach ($allWallets as $w): ?>
          <option value="<?= $w['id'] ?>"><?= walletTypeIcon($w['type']) ?> <?= h($w['name']) ?><?= $w['is_active'] ? '' : '（非表示）' ?></option>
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
        <label>内容</label>
        <input type="text" name="description" maxlength="200">
      </div>
      <div class="form-group">
        <label>詳細メモ</label>
        <textarea name="notes" maxlength="1000" rows="3"></textarea>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" data-modal-close="modal-edit">キャンセル</button>
        <button type="submit" class="btn btn-primary">更新する</button>
      </div>
    </form>
  </div>
</div>

<script>
// デスクトップ/モバイル切り替え
function updateDisplay(){
  const dt = document.getElementById('desktop-list');
  const mb = document.getElementById('mobile-list');
  if(!dt||!mb) return;
  const isWide = window.innerWidth >= 769;
  dt.style.display = isWide ? '' : 'none';
  mb.style.display = isWide ? 'none' : '';
}
updateDisplay();
window.addEventListener('resize', updateDisplay);

// 追加モーダル初期フィルタ（支出のみ）。共通関数はレイアウト末尾で定義されるため DOMContentLoaded 後に実行
document.addEventListener('DOMContentLoaded', () => {
  const addM = document.getElementById('modal-add');
  if(addM) filterCategories(addM, 'expense');

  // 編集モーダルのカテゴリフィルタ
  document.querySelectorAll('#modal-edit input[name="type"]').forEach(r=>{
    r.addEventListener('change',()=>filterCategories(document.getElementById('modal-edit'), r.value));
  });
});
</script>

<?php
function makeTxDetail(array $t): array {
    return [
        'date'        => date('Y年n月j日', strtotime($t['t_date'])),
        'type'        => $t['type'],
        'amount'      => $t['amount'],
        'cat_name'    => $t['cat_name'],
        'wallet_name' => $t['wallet_name'],
        'wallet_icon' => walletTypeIcon($t['wallet_type']),
        'description' => $t['description'],
        'notes'       => $t['notes'],
        'post_wallet_balance' => $t['post_wallet_balance'] ?? null,
    ];
}
?>
