<?php
if (!defined('APP_NAME')) { http_response_code(404); exit; }
$pageTitle = 'ウォレット管理';
$uid  = (int)$_SESSION['user_id'];
$base = appBase();
$wm   = new WalletModel();
$tfm2 = new TwoFAModel();

$wallets    = $wm->getAll($uid);
$balances   = $wm->getBalances($uid, false);
$balMap     = array_column($balances, 'balance', 'id');
$totpInfo   = null; $totpBroken = false;
try { $totpInfo = $tfm2->getTOTP($uid); } catch (RuntimeException $e) { $totpBroken = true; }
$has2fa     = ($totpInfo && $totpInfo['enabled']) || $totpBroken;
$hasPasskey = $tfm2->hasPasskey($uid);

// 削除確認ステップ（認証済みフラグ確認）
$confirmDeleteId = (int)($_GET['confirm_delete'] ?? 0);
$pendingDelete   = (int)($_SESSION['pending_wallet_delete'] ?? 0);
$showDeleteConfirm = ($confirmDeleteId > 0 && $confirmDeleteId === $pendingDelete && Security::reauthValid('delete_wallet'));
?>
<style>
@media(max-width:600px){.wallet-grid{grid-template-columns:1fr!important;}}
</style>

<div class="page-header">
  <div class="flex justify-between items-center">
    <div><h1>ウォレット管理</h1><p>現金・プリペイド・ギフトの管理</p></div>
    <button class="btn btn-primary" data-modal-open="modal-add-wallet">＋ 追加</button>
  </div>
</div>

<?php if ($showDeleteConfirm):
  $dw = $wm->findById($confirmDeleteId, $uid);
  $dwName = $dw['name'] ?? '';
?>
<!-- 削除最終確認パネル（認証済み後に表示） -->
<div class="card" style="border-color:rgba(248,113,113,.4);margin-bottom:1rem">
  <div style="color:var(--danger);font-weight:600;margin-bottom:.65rem">
    🗑️「<?= h($dwName) ?>」削除確認
  </div>
  <div style="font-size:.85rem;color:var(--muted);margin-bottom:.85rem">
    このウォレットの<strong style="color:var(--danger)">すべての取引も削除</strong>されます。<br>
    確認のため、ウォレット名「<strong><?= h($dwName) ?></strong>」を入力してください。
  </div>
  <div style="display:flex;gap:.6rem;align-items:center;flex-wrap:wrap">
  <form method="POST" action="<?= h($base) ?>index.php?page=wallets" id="wallet-del-confirm-form" style="display:flex;gap:.6rem;align-items:center;flex-wrap:wrap">
    <input type="hidden" name="csrf_token"    value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action"         value="delete_wallet_confirmed">
    <input type="hidden" name="wallet_id"      value="<?= $confirmDeleteId ?>">
    <input type="text" name="confirm_text" required
           placeholder="<?= h($dwName) ?>"
           style="max-width:220px;font-family:'DM Mono',monospace;letter-spacing:.05em">
    <button type="submit" class="btn btn-danger"
            onclick="return confirm(<?= h(jse('本当に「'.$dwName.'」を削除しますか？')) ?>)">削除実行</button>
  </form>
  <form method="POST" action="<?= h($base) ?>index.php">
    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="cancel_wallet_delete">
    <button type="submit" class="btn btn-secondary">キャンセル</button>
  </form>
  </div>
</div>
<?php endif; ?>

<div class="wallet-grid">
  <?php foreach ($wallets as $w): ?>
  <?php $balance = $balMap[$w['id']] ?? 0; ?>
  <div class="wallet-card <?= $w['is_active']?'':'inactive' ?>">
    <div class="wallet-icon"><?= walletTypeIcon($w['type']) ?></div>
    <div class="wallet-name"><?= h($w['name']) ?></div>
    <div style="margin-bottom:.4rem">
      <span class="badge badge-<?= h($w['type']) ?>"><?= walletTypeLabel($w['type']) ?></span>
      <?php if (!$w['is_active']): ?>
        <span class="badge" style="background:rgba(100,116,139,.2);color:var(--muted)">非表示</span>
      <?php endif; ?>
    </div>
    <?php if ($w['type']==='gift' && $w['gift_number']): ?>
    <div class="text-sm text-muted" style="margin-bottom:.35rem;font-family:'DM Mono',monospace;font-size:.72rem"><?= h($w['gift_number']) ?></div>
    <?php endif; ?>
    <div class="wallet-balance <?= $balance>=0?'positive':'negative' ?>">
      <?= ($balance<0?'-':'').formatMoney(abs($balance)) ?>
    </div>
    <div class="wallet-actions">
      <a class="btn btn-primary btn-sm" href="<?= h($base) ?>index.php?page=wallet_detail&wallet_id=<?= $w['id'] ?>">📈 推移</a>
      <button class="btn btn-secondary btn-sm" data-modal-open="modal-edit-wallet"
              data-fill='<?= h(jse(['id'=>$w['id'],'name'=>$w['name'],'gift_number'=>$w['gift_number']??''])) ?>'>
        ✏️ 編集
      </button>
      <form method="POST" action="<?= h($base) ?>index.php?page=wallets" style="display:inline">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="toggle_wallet">
        <input type="hidden" name="id" value="<?= $w['id'] ?>">
        <input type="hidden" name="is_active" value="<?= $w['is_active']?'0':'1' ?>">
        <button type="submit" class="btn btn-secondary btn-sm"><?= $w['is_active']?'非表示':'表示' ?></button>
      </form>
      <?php if ($has2fa || $hasPasskey): ?>
      <button class="btn btn-danger btn-sm"
              onclick="openReauthModal('delete_wallet',<?= h(jse((string)$w['id'])) ?>,<?= h(jse('🗑️ ウォレット削除の認証')) ?>,<?= h(jse('「'.$w['name'].'」を削除するために認証してください。')) ?>,<?= h(jse($hasPasskey)) ?>)">
        🗑️ 削除
      </button>
      <?php else: ?>
      <span class="btn btn-danger btn-sm" style="opacity:.4;cursor:not-allowed" title="2FA設定後に使用可能">🗑️ 削除</span>
      <?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
  <?php if (empty($wallets)): ?>
  <div class="empty-state" style="grid-column:1/-1"><div class="icon">💳</div><div>ウォレットがありません</div></div>
  <?php endif; ?>
</div>

<!-- 追加モーダル -->
<div class="modal-overlay" id="modal-add-wallet">
  <div class="modal">
    <div class="modal-title">＋ ウォレット追加</div>
    <form method="POST" action="<?= h($base) ?>index.php?page=wallets">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="add_wallet">
      <div class="form-group">
        <label>種別</label>
        <select name="type" required onchange="document.getElementById('gift-add').style.display=this.value==='gift'?'':'none'">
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

<!-- 編集モーダル -->
<div class="modal-overlay" id="modal-edit-wallet">
  <div class="modal">
    <div class="modal-title">✏️ ウォレット編集</div>
    <form method="POST" action="<?= h($base) ?>index.php?page=wallets">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="edit_wallet">
      <input type="hidden" name="id" value="">
      <div class="form-group"><label>名称</label><input type="text" name="name" required maxlength="50"></div>
      <div class="form-group"><label>ギフト券番号（任意）</label><input type="text" name="gift_number" maxlength="50"></div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" data-modal-close="modal-edit-wallet">キャンセル</button>
        <button type="submit" class="btn btn-primary">更新する</button>
      </div>
    </form>
  </div>
</div>
