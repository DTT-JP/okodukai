<?php
if (!defined('APP_NAME')) { http_response_code(404); exit; }
$pageTitle = 'ウォレット残高推移';
$uid  = (int)$_SESSION['user_id'];
$base = appBase();
$wm   = new WalletModel();
$tm   = new TransactionModel();

$wallets = $wm->getAll($uid);
$walletId = (int)($_GET['wallet_id'] ?? ($wallets[0]['id'] ?? 0));
$wallet = $walletId ? $wm->findById($walletId, $uid) : null;
if (!$wallet && $wallets) {
    $wallet = $wallets[0];
    $walletId = (int)$wallet['id'];
}
$transactions = $wallet ? $tm->getWalletLedger($uid, $walletId) : [];
$currentBalance = $transactions[0]['post_wallet_balance'] ?? 0;
?>

<div class="page-header">
  <div class="flex justify-between items-center" style="gap:.75rem;flex-wrap:wrap">
    <div>
      <h1>ウォレット残高推移</h1>
      <p>ウォレットごとの入出金内容と取引後残高</p>
    </div>
    <a class="btn btn-secondary" href="<?= h($base) ?>index.php?page=wallets">← ウォレット管理へ</a>
  </div>
</div>

<div class="card mb-2">
  <form method="GET" action="<?= h($base) ?>index.php" class="grid-2" style="align-items:end">
    <input type="hidden" name="page" value="wallet_detail">
    <div class="form-group" style="margin-bottom:0">
      <label>ウォレットを選択</label>
      <select name="wallet_id" required onchange="this.form.submit()">
        <?php foreach ($wallets as $w): ?>
        <option value="<?= $w['id'] ?>" <?= (int)$w['id']===$walletId?'selected':'' ?>>
          <?= walletTypeIcon($w['type']) ?> <?= h($w['name']) ?><?= $w['is_active'] ? '' : '（非表示）' ?>
        </option>
        <?php endforeach; ?>
      </select>
    </div>
    <button class="btn btn-primary" type="submit">表示する</button>
  </form>
</div>

<?php if (!$wallet): ?>
<div class="card"><div class="empty-state"><div class="icon">💳</div><div>ウォレットがありません</div></div></div>
<?php else: ?>
<div class="card mb-2">
  <div class="card-title">現在のウォレット残高</div>
  <div style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap">
    <div style="font-weight:600"><?= walletTypeIcon($wallet['type']) ?> <?= h($wallet['name']) ?></div>
    <div class="stat-value <?= $currentBalance>=0?'stat-income':'stat-expense' ?>" style="font-size:1.25rem">
      <?= $currentBalance<0?'-':'' ?><?= formatMoney(abs($currentBalance)) ?>
    </div>
  </div>
</div>

<?php if (empty($transactions)): ?>
<div class="card"><div class="empty-state"><div class="icon">📋</div><div>このウォレットの取引はありません</div></div></div>
<?php else: ?>
<div class="card" id="desktop-list">
  <div class="table-wrap">
    <table>
      <thead><tr>
        <th>日付</th><th>種別</th><th>内容</th><th>カテゴリ</th>
        <th class="text-right">入出金</th><th class="text-right">取引後残高</th>
      </tr></thead>
      <tbody>
      <?php foreach ($transactions as $t): ?>
      <tr>
        <td class="text-muted text-sm" style="white-space:nowrap"><?= h(date('Y/n/j', strtotime($t['t_date']))) ?></td>
        <td><span class="badge badge-<?= h($t['type']) ?>"><?= $t['type']==='income'?'収入':'支出' ?></span></td>
        <td><?= h($t['description'] ?: '—') ?></td>
        <td class="text-sm"><?= h($t['cat_name']) ?></td>
        <td class="text-right amount-<?= h($t['type']) ?>" style="white-space:nowrap;font-family:'DM Mono',monospace">
          <?= $t['type']==='income'?'+':'-' ?><?= formatMoney($t['amount']) ?>
        </td>
        <td class="text-right <?= $t['post_wallet_balance']>=0?'stat-income':'stat-expense' ?>" style="white-space:nowrap;font-family:'DM Mono',monospace">
          <?= $t['post_wallet_balance']<0?'-':'' ?><?= formatMoney(abs($t['post_wallet_balance'])) ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="tx-list" id="mobile-list">
  <?php foreach ($transactions as $t): ?>
  <div class="tx-card">
    <div class="tx-row1">
      <div style="display:flex;align-items:center;gap:.4rem">
        <span class="tx-date"><?= h(date('Y/n/j', strtotime($t['t_date']))) ?></span>
        <span class="badge badge-<?= h($t['type']) ?>"><?= $t['type']==='income'?'収入':'支出' ?></span>
      </div>
      <span class="tx-amount <?= $t['type']==='income'?'amount-income':'amount-expense' ?>">
        <?= $t['type']==='income'?'+':'-' ?><?= formatMoney($t['amount']) ?>
      </span>
    </div>
    <div style="font-size:.875rem;font-weight:500;margin-bottom:.28rem;color:var(--text)"><?= h($t['description'] ?: '（内容なし）') ?></div>
    <div class="tx-row2" style="justify-content:space-between">
      <span class="tx-meta"><?= h($t['cat_name']) ?></span>
      <span class="tx-meta" style="font-family:'DM Mono',monospace">取引後 <?= $t['post_wallet_balance']<0?'-':'' ?><?= formatMoney(abs($t['post_wallet_balance'])) ?></span>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<script>
function updateWalletDetailDisplay(){
  const dt = document.getElementById('desktop-list');
  const mb = document.getElementById('mobile-list');
  if(!dt||!mb) return;
  const isWide = window.innerWidth >= 769;
  dt.style.display = isWide ? '' : 'none';
  mb.style.display = isWide ? 'none' : '';
}
updateWalletDetailDisplay();
window.addEventListener('resize', updateWalletDetailDisplay);
</script>
<?php endif; ?>
<?php endif; ?>
