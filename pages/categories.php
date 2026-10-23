<?php
if (!defined('APP_NAME')) { http_response_code(404); exit; }
$pageTitle  = 'カテゴリ管理';
$uid        = (int)$_SESSION['user_id'];
$base       = appBase();
$cm         = new CategoryModel();
$categories = $cm->getAll($uid);
$incomes    = array_values(array_filter($categories, fn($c) => $c['type']==='income'));
$expenses   = array_values(array_filter($categories, fn($c) => $c['type']==='expense'));
?>

<div class="page-header">
  <div class="flex justify-between items-center">
    <div><h1>カテゴリ管理</h1><p>収入・支出カテゴリの追加・編集・削除</p></div>
    <button class="btn btn-primary" data-modal-open="modal-add-cat">＋ 追加</button>
  </div>
</div>

<div class="grid-2">
  <!-- 収入カテゴリ -->
  <div class="card">
    <div class="section-title">📈 収入カテゴリ</div>
    <?php if (empty($incomes)): ?>
      <div class="empty-state" style="padding:1.1rem"><div>なし</div></div>
    <?php else: ?>
      <?php foreach ($incomes as $c): ?>
      <div style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;padding:.48rem 0;border-bottom:1px solid var(--border);flex-wrap:wrap">
        <div style="display:flex;align-items:center;gap:.4rem;min-width:0;flex:1">
          <span class="badge badge-income" style="flex-shrink:0">収入</span>
          <span style="font-size:.875rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= h($c['name']) ?></span>
        </div>
        <div class="flex gap-sm" style="flex-shrink:0">
          <button class="btn btn-secondary btn-sm" data-modal-open="modal-edit-cat"
                  data-fill='<?= h(jse(['id'=>$c['id'],'name'=>$c['name'],'type'=>$c['type']])) ?>'>編集</button>
          <form method="POST" action="<?= h($base) ?>index.php?page=categories" onsubmit="return confirm('削除しますか？')">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="delete_category">
            <input type="hidden" name="id" value="<?= $c['id'] ?>">
            <button type="submit" class="btn btn-danger btn-sm">削除</button>
          </form>
        </div>
      </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <!-- 支出カテゴリ -->
  <div class="card">
    <div class="section-title">📉 支出カテゴリ</div>
    <?php if (empty($expenses)): ?>
      <div class="empty-state" style="padding:1.1rem"><div>なし</div></div>
    <?php else: ?>
      <?php foreach ($expenses as $c): ?>
      <div style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;padding:.48rem 0;border-bottom:1px solid var(--border);flex-wrap:wrap">
        <div style="display:flex;align-items:center;gap:.4rem;min-width:0;flex:1">
          <span class="badge badge-expense" style="flex-shrink:0">支出</span>
          <span style="font-size:.875rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= h($c['name']) ?></span>
        </div>
        <div class="flex gap-sm" style="flex-shrink:0">
          <button class="btn btn-secondary btn-sm" data-modal-open="modal-edit-cat"
                  data-fill='<?= h(jse(['id'=>$c['id'],'name'=>$c['name'],'type'=>$c['type']])) ?>'>編集</button>
          <form method="POST" action="<?= h($base) ?>index.php?page=categories" onsubmit="return confirm('削除しますか？')">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="delete_category">
            <input type="hidden" name="id" value="<?= $c['id'] ?>">
            <button type="submit" class="btn btn-danger btn-sm">削除</button>
          </form>
        </div>
      </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</div>

<!-- 追加モーダル -->
<div class="modal-overlay" id="modal-add-cat">
  <div class="modal">
    <div class="modal-title">＋ カテゴリ追加</div>
    <form method="POST" action="<?= h($base) ?>index.php?page=categories">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="add_category">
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

<!-- 編集モーダル -->
<div class="modal-overlay" id="modal-edit-cat">
  <div class="modal">
    <div class="modal-title">✏️ カテゴリ編集</div>
    <form method="POST" action="<?= h($base) ?>index.php?page=categories">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="edit_category">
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
</div>
