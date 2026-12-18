<?php
/**
 * データ移行ゲートページ（ログインフロー内・ホーム画面の前）
 *  - Auth::isPendingMigration() 中のみ表示
 *  - JS: mig_init → mig_batch(繰り返し) → mig_commit（単一トランザクションで入れ替え＋全文照合）→ ホームへ
 *  - 失敗時: 本番データは一切変更されていない。再試行 or ログアウトのみ（旧形式のまま入る選択肢は無い）
 */
if (!defined('APP_NAME')) { http_response_code(404); exit; }

// 状態ガード（未認証・移行済み等のリダイレクト）は index.php のルーティングで出力前に実施

$pageTitle = 'データ移行中';
$base      = appBase();
$username  = (string)($_SESSION['pending_username'] ?? '');
?>
<style>
.mig-card{max-width:560px;margin:0 auto;text-align:left}
.mig-stage{display:flex;align-items:center;gap:.5rem;font-size:.82rem;color:var(--muted);margin-top:.35rem}
.mig-dot{width:8px;height:8px;border-radius:50%;background:var(--border);flex-shrink:0;transition:all .25s}
.mig-dot.active{background:var(--accent);box-shadow:0 0 6px var(--accent)}
.mig-dot.done{background:var(--accent)}
.mig-bar{height:12px;background:var(--border);border-radius:99px;overflow:hidden;margin-top:1rem}
.mig-bar > div{height:100%;width:0;background:linear-gradient(90deg,var(--accent),#3b82f6);transition:width .3s}
.mig-stats{display:flex;justify-content:space-between;font-size:.78rem;color:var(--muted);margin-top:.45rem}
.mig-spinner{display:inline-block;width:16px;height:16px;border:2px solid var(--border);border-top-color:var(--accent);
  border-radius:50%;animation:migSpin .8s linear infinite;vertical-align:-3px;margin-right:.4rem}
@keyframes migSpin{to{transform:rotate(360deg)}}
.mig-done{margin-top:1.1rem;padding:1rem;border-radius:10px;background:rgba(110,231,183,.1);
  color:var(--accent);font-size:.9rem}
.mig-fail{margin-top:1.1rem;padding:1rem;border-radius:10px;background:rgba(239,68,68,.08);
  color:var(--danger,var(--accent));font-size:.86rem;line-height:1.6}
.mig-continue{margin-top:1rem;width:100%;padding:.75rem;border:0;border-radius:8px;background:var(--accent);
  color:var(--bg);font-size:.95rem;font-weight:600;cursor:pointer}
.mig-continue:disabled{opacity:.6;cursor:default}
.mig-errdetail{margin-top:.7rem;font-family:monospace;font-size:.72rem;color:var(--muted);max-height:7rem;overflow:auto;white-space:pre-wrap}
</style>

<div class="auth-wrapper">
  <div class="auth-card mig-card">
    <div class="auth-title">🔐 データを移行しています</div>
    <div class="auth-sub">ログイン処理中 — <?= h($username) ?> さんのデータを、より安全性の高い暗号化形式（改ざん検知付き）に変換しています。</div>

    <!-- 進行中 -->
    <div id="mig-running">
      <div class="mig-stage">
        <span class="mig-dot" id="dot-count"></span>データ量を確認中
      </div>
      <div class="mig-stage">
        <span class="mig-dot" id="dot-conv"></span>暗号化形式の変換
      </div>
      <div class="mig-stage">
        <span class="mig-dot" id="dot-veri"></span>1件ずつ値の照合検証
      </div>

      <div class="mig-bar"><div id="mig-fill"></div></div>
      <div class="mig-stats">
        <span id="mig-count">… / …</span>
        <span id="mig-eta">残り時間を算出中…</span>
      </div>
      <div class="mig-stats" style="justify-content:flex-start;margin-top:.2rem">
        <span><span class="mig-spinner"></span>安全のため変換前のデータを退避しながら処理しています</span>
      </div>
    </div>

    <!-- 完了 -->
    <div id="mig-done" style="display:none">
      <div class="mig-done">✅ <strong>データ移行が完了しました。</strong><br>
        <span style="font-size:.8rem;color:var(--muted)">変換したセル数: <span id="mig-total"></span> 件／所要時間: <span id="mig-time"></span></span>
      </div>
      <button class="mig-continue" id="btn-continue">続行して ホーム へ</button>
    </div>

    <!-- 失敗（データは無傷） -->
    <div id="mig-failed" style="display:none">
      <div class="mig-fail">
        ⚠️ <strong>データの移行を完了できませんでした。</strong><br>
        <span id="mig-failmsg"></span>
        <span style="color:var(--muted)">お使いのデータは一切変更されていません（移行前のまま安全に保たれています）。</span>
      </div>
      <button class="mig-continue" id="btn-retry">もう一度移行する</button>
      <form method="POST" action="<?= h($base) ?>index.php?page=login" style="margin-top:.6rem">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="logout">
        <button type="submit" class="mig-continue" style="background:var(--surface2,#333);color:var(--text,#fff)">ログアウト</button>
      </form>
    </div>
  </div>
</div>

<script>
const MIG_CSRF = <?= jse($_SESSION['csrf_token'] ?? '') ?>;
const BASE = <?= jse($base) ?>;
const els = id => document.getElementById(id);
let startT = performance.now();
let migTotal = 0, migDone = 0;

function showDot(id, state){ const d = els(id); if (!d) return;
  d.classList.remove('active'); d.classList.toggle('done', state === 'done');
  if (state === 'active') d.classList.add('active'); }
function fmtTime(sec){ if (!isFinite(sec) || sec < 0) return '算出中…';
  if (sec < 1) return 'まもなく完了'; if (sec < 60) return Math.ceil(sec) + ' 秒'; return Math.ceil(sec / 60) + ' 分'; }
function updateUi(){
  const pct = migTotal > 0 ? Math.min(100, Math.round(migDone / migTotal * 100)) : 100;
  els('mig-fill').style.width = pct + '%';
  els('mig-count').textContent = migDone + ' / ' + migTotal + ' 件';
  const el = (performance.now() - startT) / 1000;
  els('mig-eta').textContent = '残り時間: ' + fmtTime((migTotal - migDone) * (migDone > 0 ? el / migDone : 0));
}
async function post(step){
  const body = new URLSearchParams({ csrf_token: MIG_CSRF, mig_step: step });
  const res = await fetch(BASE + 'index.php?page=login_migrate', { method:'POST', credentials:'same-origin', body });
  if (res.status === 401) { location.href = BASE + 'index.php?page=login'; throw new Error('session'); }
  return await res.json();
}
const sleep = ms => new Promise(r => setTimeout(r, ms));
const REASONS = {
  decrypt:  '一部のデータを旧形式として読み取れませんでした。',
  verify:   '変換後の値が元の値と一致しなかったため、安全のため中止しました。',
  conflict: '移行中にデータが変更されたため中止しました。',
  empty:    '必須データが空のセルがあります。管理者に連絡してください。',
  system:   'サーバ側の処理に失敗しました。',
};
function showFailed(reason){
  els('mig-running').style.display = 'none';
  els('mig-failmsg').textContent = (REASONS[reason] || '') + ' ';
  els('mig-failed').style.display = 'block';
}

async function run(){
  startT = performance.now(); migDone = 0;
  els('mig-failed').style.display = 'none'; els('mig-running').style.display = 'block';
  showDot('dot-count','active'); showDot('dot-conv',''); showDot('dot-veri','');

  let init, busy = 0;
  while (true) {
    init = await post('mig_init');
    if (!init.busy) break;
    if (++busy > 40) { showFailed('system'); return; }   // 他デバイスが移行中 → 最大約20秒待つ
    await sleep(500);
  }
  if (init.failed) { showFailed(init.reason); return; }
  if (!init.ok) { showFailed('system'); return; }
  migTotal = init.total; showDot('dot-count','done'); showDot('dot-conv', migTotal > 0 ? 'active' : 'done'); updateUi();

  while (migTotal > 0) {
    const r = await post('mig_batch');
    if (r.busy) { if (++busy > 40) { showFailed('system'); return; } await sleep(500); continue; }
    if (r.failed) { showFailed(r.reason); return; }
    migDone = r.done; updateUi();
    if (r.complete) break;
  }
  showDot('dot-conv','done'); showDot('dot-veri','active');
  const c = await post('mig_commit');       // 単一トランザクションで入れ替え＋コミット前の全文照合
  if (c.busy) { showFailed('system'); return; }
  if (c.failed) { showFailed(c.reason); return; }
  showDot('dot-veri','done');
  els('mig-running').style.display = 'none';
  els('mig-total').textContent = (c.cells ?? migTotal) + ' 件';
  els('mig-time').textContent = (Math.round((performance.now() - startT) / 100) / 10) + ' 秒';
  els('mig-done').style.display = 'block';
  const b = els('btn-continue');
  b.onclick = () => { b.disabled = true; location.href = BASE + (c.redirect || 'index.php?page=dashboard'); };
  b.focus();
}
els('btn-retry').onclick = () => { run().catch(() => showFailed('system')); };
run().catch(() => showFailed('system'));
</script>
