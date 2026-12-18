<?php
if (!defined('APP_NAME')) { http_response_code(404); exit; }
?>
<!DOCTYPE html>
<?php
// チラつき防止：PHPでテーマを確定してhtmlタグに埋め込む
$serverTheme = $_SESSION['theme'] ?? 'system';
$htmlTheme   = ($serverTheme === 'system') ? 'dark' : $serverTheme;
$reauthPasskeyIds = [];
$reauthHasTotp    = false;
if (!empty($_SESSION['user_id'])) {
  try { $reauthPasskeyIds = (new TwoFAModel())->getCredentialIds((int)$_SESSION['user_id']); } catch (Exception $e) {}
  try { $__t = (new TwoFAModel())->getTOTP((int)$_SESSION['user_id']); $reauthHasTotp = (bool)($__t && $__t['enabled']); } catch (Exception $e) { $reauthHasTotp = true; } // 破損時もバックアップコードで回復できるよう入力口を残す
}
$reauthWaChallenge = Security::ensureChallenge('reauth');
?>
<html lang="ja" data-theme="<?= h($htmlTheme) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="お小遣い帳">
<meta name="theme-color" content="#6ee7b7" media="(prefers-color-scheme: dark)">
<meta name="theme-color" content="#059669" media="(prefers-color-scheme: light)">
<link rel="manifest" href="<?= h(appBase()) ?>manifest.json">
<link rel="apple-touch-icon" href="<?= h(appBase()) ?>assets/icons/icon-192.png">
<title><?= h(APP_NAME) ?><?= isset($pageTitle) ? ' | ' . h($pageTitle) : '' ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Noto+Sans+JP:wght@300;400;500;700&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
<?php $base = appBase(); ?>
<script>
/* テーマ即時適用（チラつき防止）*/
(function(){
  var ST = <?= jse($serverTheme) ?>;
  var LS = 'system';
  try { LS = localStorage.getItem('kakeibo_theme') || 'system'; } catch (e) {}
  var t  = (ST !== 'system') ? ST : LS;
  var r  = (t === 'system')
    ? (window.matchMedia('(prefers-color-scheme:dark)').matches ? 'dark' : 'light')
    : t;
  document.documentElement.setAttribute('data-theme', r);
  if (ST !== 'system') { try { localStorage.setItem('kakeibo_theme', ST); } catch (e) {} }
})();
</script>
<style>
/* ===== THEME ===== */
:root, [data-theme="dark"] {
  --bg:#0f0f13; --surface:#17171e; --surface2:#1f1f2a; --border:#2a2a38;
  --accent:#6ee7b7; --accent2:#818cf8; --danger:#f87171;
  --income:#34d399; --expense:#fb923c; --text:#e2e8f0; --muted:#64748b;
  --shadow:0 4px 24px rgba(0,0,0,.4); --radius:12px;
}
[data-theme="light"] {
  --bg:#f0f2f5; --surface:#fff; --surface2:#f8f9fa; --border:#e2e8f0;
  --accent:#059669; --accent2:#6366f1; --danger:#ef4444;
  --income:#059669; --expense:#ea580c; --text:#1e293b; --muted:#94a3b8;
  --shadow:0 2px 12px rgba(0,0,0,.08); --radius:12px;
}
*{box-sizing:border-box;margin:0;padding:0;}
body{font-family:'Noto Sans JP',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;line-height:1.6;transition:background .2s,color .2s;}

/* ===== DESKTOP LAYOUT ===== */
.app-wrapper{display:flex;min-height:100vh;}
.sidebar{width:220px;min-height:100vh;background:var(--surface);border-right:1px solid var(--border);display:flex;flex-direction:column;position:sticky;top:0;height:100vh;overflow-y:auto;flex-shrink:0;}
.main{flex:1;overflow:hidden;min-width:0;}
.content{max-width:1000px;margin:0 auto;padding:1.5rem 1.25rem 2rem;}

.sidebar-logo{padding:1.2rem 1.1rem .85rem;font-size:1rem;font-weight:700;color:var(--accent);border-bottom:1px solid var(--border);}
.sidebar-logo span{opacity:.5;font-weight:300;font-size:.7rem;display:block;margin-top:2px;}
.sidebar-user{padding:.55rem 1.1rem;font-size:.75rem;color:var(--muted);border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;}
nav.sidebar-nav{padding:.4rem 0;flex:1;}
.nav-link{display:flex;align-items:center;gap:.6rem;padding:.58rem 1.1rem;color:var(--muted);text-decoration:none;font-size:.85rem;transition:all .15s;border-left:3px solid transparent;}
.nav-link:hover{color:var(--text);background:var(--surface2);}
.nav-link.active{color:var(--accent);border-left-color:var(--accent);background:rgba(110,231,183,.06);}
[data-theme="light"] .nav-link.active{background:rgba(5,150,105,.06);}
.nav-icon{font-size:.95rem;width:18px;text-align:center;}
.nav-bottom{padding:.7rem 1.1rem;border-top:1px solid var(--border);}
.nav-bottom a{color:var(--muted);text-decoration:none;font-size:.8rem;}
.nav-bottom a:hover{color:var(--danger);}

/* ===== THEME BUTTON ===== */
.theme-btn{background:var(--surface2);border:1px solid var(--border);border-radius:99px;cursor:pointer;color:var(--text);font-size:.72rem;padding:.2rem .5rem;display:inline-flex;align-items:center;gap:.25rem;transition:all .15s;font-family:inherit;}
.theme-btn:hover{border-color:var(--accent);}

/* ===== MOBILE HEADER ===== */
.mobile-header{display:none;position:sticky;top:0;z-index:100;background:var(--surface);border-bottom:1px solid var(--border);padding:.65rem 1rem;align-items:center;justify-content:space-between;}
.mobile-header .logo{font-size:.9rem;font-weight:700;color:var(--accent);}

/* ===== MOBILE BOTTOM TAB ===== */
.mobile-tab{display:none;position:fixed;bottom:0;left:0;right:0;z-index:200;background:var(--surface);border-top:1px solid var(--border);padding-bottom:env(safe-area-inset-bottom);}
.mobile-tab-nav{display:flex;}
.mobile-tab-link{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:.48rem .2rem;color:var(--muted);text-decoration:none;font-size:.6rem;gap:.12rem;border-top:2.5px solid transparent;transition:color .15s;}
.mobile-tab-link .ti{font-size:1.15rem;line-height:1;}
.mobile-tab-link.active{color:var(--accent);border-top-color:var(--accent);}

@media(max-width:768px){
  .sidebar{display:none;}
  .mobile-header{display:flex;}
  .mobile-tab{display:block;}
  .content{padding:.9rem .85rem 6rem;}
}

/* ===== PAGE HEADER ===== */
.page-header{margin-bottom:1.25rem;}
.page-header h1{font-size:1.2rem;font-weight:700;}
.page-header p{color:var(--muted);font-size:.82rem;margin-top:.18rem;}

/* ===== CARDS ===== */
.card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:1rem;box-shadow:var(--shadow);transition:background .2s,border-color .2s;}
.card-title{font-size:.68rem;font-weight:500;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);margin-bottom:.35rem;}
.stat-value{font-family:'DM Mono',monospace;font-size:1.45rem;font-weight:500;}
.stat-income{color:var(--income);} .stat-expense{color:var(--expense);} .stat-balance{color:var(--accent2);}

/* ===== GRID ===== */
.grid-3{display:grid;grid-template-columns:repeat(3,1fr);gap:.85rem;}
.grid-2{display:grid;grid-template-columns:repeat(2,1fr);gap:.85rem;}
@media(max-width:640px){
  .grid-3 .stat-value{font-size:1rem;}
  .grid-2{grid-template-columns:1fr;}
}
@media(max-width:380px){.grid-3{grid-template-columns:1fr;}}

/* ===== FLASH ===== */
.flash{padding:.62rem .95rem;border-radius:8px;margin-bottom:.9rem;font-size:.85rem;}
.flash-success{background:rgba(52,211,153,.12);border:1px solid rgba(52,211,153,.3);color:var(--income);}
.flash-error{background:rgba(248,113,113,.12);border:1px solid rgba(248,113,113,.3);color:var(--danger);}
[data-theme="light"] .flash-success{background:#ecfdf5;border-color:#6ee7b7;}
[data-theme="light"] .flash-error{background:#fef2f2;border-color:#fca5a5;}

/* ===== FORM ===== */
.form-group{margin-bottom:.85rem;}
label{display:block;font-size:.78rem;font-weight:500;color:var(--muted);margin-bottom:.3rem;}
input[type=text],input[type=password],input[type=number],input[type=email],select,textarea{width:100%;padding:.56rem .82rem;background:var(--surface2);border:1px solid var(--border);border-radius:8px;color:var(--text);font-size:.875rem;font-family:inherit;outline:none;transition:border-color .15s;appearance:none;-webkit-appearance:none;}
input:focus,select:focus,textarea:focus{border-color:var(--accent);}
textarea{resize:vertical;min-height:72px;}

/* 日付ピッカー */
.date-input-wrap{display:flex;gap:.4rem;align-items:stretch;position:relative;}
.date-display{flex:1;padding:.56rem .82rem;background:var(--surface2);border:1px solid var(--border);border-radius:8px;color:var(--text);font-size:.875rem;font-family:'DM Mono',monospace;outline:none;transition:border-color .15s;cursor:text;}
.date-display:focus{border-color:var(--accent);}
.date-hidden{display:none;}
.date-cal-btn{padding:0 .75rem;background:var(--surface2);border:1px solid var(--border);border-radius:8px;cursor:pointer;color:var(--text);font-size:.95rem;transition:border-color .15s;display:flex;align-items:center;font-family:inherit;flex-shrink:0;}
.date-cal-btn:hover{border-color:var(--accent);}

/* ラジオ */
.radio-group{display:flex;gap:.5rem;flex-wrap:wrap;}
.radio-group label{display:flex;align-items:center;gap:.35rem;cursor:pointer;font-size:.85rem;color:var(--text);margin:0;padding:.4rem .75rem;background:var(--surface2);border:1px solid var(--border);border-radius:8px;transition:all .15s;}
.radio-group input[type=radio]{display:none;}
.radio-income:has(input:checked){border-color:var(--income)!important;color:var(--income)!important;background:rgba(52,211,153,.08)!important;}
.radio-expense:has(input:checked){border-color:var(--expense)!important;color:var(--expense)!important;background:rgba(251,146,60,.08)!important;}

/* ===== BUTTONS ===== */
.btn{display:inline-flex;align-items:center;gap:.35rem;padding:.48rem .9rem;border-radius:8px;font-size:.85rem;font-weight:500;font-family:inherit;cursor:pointer;border:none;transition:all .15s;text-decoration:none;}
.btn-primary{background:var(--accent);color:#0f0f13;}
.btn-primary:hover{filter:brightness(1.1);}
.btn-secondary{background:var(--surface2);color:var(--text);border:1px solid var(--border);}
.btn-secondary:hover{border-color:var(--accent);}
.btn-danger{background:rgba(248,113,113,.15);color:var(--danger);border:1px solid rgba(248,113,113,.3);}
.btn-danger:hover{background:rgba(248,113,113,.25);}
.btn-sm{padding:.28rem .6rem;font-size:.75rem;}

/* ===== DESKTOP TABLE ===== */
.table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch;}
table{width:100%;border-collapse:collapse;}
th{text-align:left;padding:.5rem .72rem;font-size:.68rem;text-transform:uppercase;letter-spacing:.06em;color:var(--muted);border-bottom:1px solid var(--border);white-space:nowrap;}
td{padding:.55rem .72rem;border-bottom:1px solid var(--border);font-size:.85rem;}
tr:last-child td{border-bottom:none;}
tr:hover td{background:rgba(255,255,255,.02);}
[data-theme="light"] tr:hover td{background:rgba(0,0,0,.015);}
.amount-income{color:var(--income);font-family:'DM Mono',monospace;}
.amount-expense{color:var(--expense);font-family:'DM Mono',monospace;}

/* ===== MOBILE TRANSACTION LIST ===== */
.tx-list{display:flex;flex-direction:column;gap:.55rem;}
.tx-card{background:var(--surface);border:1px solid var(--border);border-radius:10px;padding:.7rem .85rem;cursor:pointer;transition:border-color .15s;}
.tx-card:hover{border-color:var(--accent);}
.tx-row1{display:flex;align-items:center;justify-content:space-between;margin-bottom:.22rem;}
.tx-row2{display:flex;align-items:center;gap:.45rem;flex-wrap:wrap;}
.tx-date{font-size:.72rem;color:var(--muted);white-space:nowrap;}
.tx-amount{font-family:'DM Mono',monospace;font-size:1rem;font-weight:600;white-space:nowrap;}
.tx-desc{font-size:.85rem;font-weight:500;flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.tx-meta{font-size:.72rem;color:var(--muted);display:flex;align-items:center;gap:.3rem;}

/* ===== BADGES ===== */
.badge{display:inline-block;padding:.15rem .45rem;border-radius:99px;font-size:.68rem;font-weight:500;}
.badge-income{background:rgba(52,211,153,.15);color:var(--income);}
.badge-expense{background:rgba(251,146,60,.15);color:var(--expense);}
.badge-cash{background:rgba(110,231,183,.1);color:var(--accent);}
.badge-prepaid{background:rgba(129,140,248,.1);color:var(--accent2);}
.badge-gift{background:rgba(251,191,36,.1);color:#d97706;}
[data-theme="light"] .badge-gift{color:#b45309;}

/* ===== MONTH NAV ===== */
.month-nav{display:flex;align-items:center;gap:.5rem;margin-bottom:1rem;}
.month-nav h2{font-size:.92rem;font-weight:600;flex:1;text-align:center;}
.month-nav a{padding:.3rem .7rem;border-radius:8px;background:var(--surface);border:1px solid var(--border);color:var(--text);text-decoration:none;font-size:.82rem;transition:all .15s;white-space:nowrap;}
.month-nav a:hover{border-color:var(--accent);}

/* ===== PROGRESS BAR ===== */
.progress-bar{background:var(--surface2);border-radius:99px;height:5px;overflow:hidden;}
.progress-fill{height:100%;border-radius:99px;background:var(--accent);transition:width .3s;}

/* ===== AUTH ===== */
.auth-wrapper{min-height:100vh;display:flex;align-items:center;justify-content:center;background:var(--bg);padding:1rem;}
.auth-card{width:100%;max-width:380px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:1.6rem;box-shadow:var(--shadow);}
.auth-title{font-size:1.15rem;font-weight:700;color:var(--accent);margin-bottom:.2rem;}
.auth-sub{color:var(--muted);font-size:.8rem;margin-bottom:1.25rem;}

/* ===== MODAL ===== */
.modal-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:1000;align-items:flex-end;justify-content:center;}
.modal-overlay.open{display:flex;}
.modal{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius) var(--radius) 0 0;padding:1.3rem 1.15rem;width:100%;max-width:520px;max-height:92vh;overflow-y:auto;box-shadow:0 -8px 40px rgba(0,0,0,.4);animation:slideUp .2s ease;}
@keyframes slideUp{from{transform:translateY(28px);opacity:0;}to{transform:none;opacity:1;}}
@media(min-width:600px){.modal-overlay{align-items:center;}.modal{border-radius:var(--radius);}}
.modal-title{font-size:.95rem;font-weight:600;margin-bottom:.95rem;}
.modal-actions{display:flex;gap:.55rem;justify-content:flex-end;margin-top:.95rem;}

/* 詳細ポップアップ */
.detail-modal .modal{max-width:440px;}
.detail-row{display:flex;gap:.75rem;padding:.55rem 0;border-bottom:1px solid var(--border);align-items:flex-start;}
.detail-row:last-child{border-bottom:none;}
.detail-label{font-size:.72rem;color:var(--muted);width:80px;flex-shrink:0;padding-top:.1rem;}
.detail-value{font-size:.875rem;flex:1;word-break:break-word;}

/* ===== WALLET CARD ===== */
.wallet-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(195px,1fr));gap:.85rem;}
@media(max-width:600px){.wallet-grid{grid-template-columns:1fr!important;}}
.wallet-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:.95rem;transition:border-color .15s;}
.wallet-card:hover{border-color:var(--accent);}
.wallet-card.inactive{opacity:.45;}
.wallet-icon{font-size:1.3rem;margin-bottom:.35rem;}
.wallet-name{font-size:.875rem;font-weight:600;margin-bottom:.18rem;}
.wallet-balance{font-family:'DM Mono',monospace;font-size:1rem;margin-bottom:.55rem;}
.wallet-balance.positive{color:var(--income);}
.wallet-balance.negative{color:var(--danger);}
.wallet-actions{display:flex;gap:.38rem;flex-wrap:wrap;}

/* ===== MISC ===== */
.section-title{font-size:.68rem;font-weight:600;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);margin-bottom:.7rem;padding-bottom:.38rem;border-bottom:1px solid var(--border);}
.empty-state{text-align:center;padding:2.2rem 1rem;color:var(--muted);}
.empty-state .icon{font-size:1.9rem;margin-bottom:.5rem;}
.flex{display:flex;} .items-center{align-items:center;} .justify-between{justify-content:space-between;}
.gap-sm{gap:.38rem;} .gap{gap:.8rem;}
.mt-1{margin-top:.5rem;} .mt-2{margin-top:.9rem;} .mb-1{margin-bottom:.5rem;} .mb-2{margin-bottom:.9rem;}
.text-muted{color:var(--muted);} .text-sm{font-size:.8rem;} .text-right{text-align:right;} .full-width{width:100%;}

/* ===== CALENDAR POPOVER ===== */
.cal-popover{position:fixed;z-index:2000;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:0 8px 32px rgba(0,0,0,.35);padding:.8rem;width:268px;animation:fadeIn .15s ease;}
@keyframes fadeIn{from{opacity:0;transform:translateY(-5px);}to{opacity:1;transform:none;}}
.cal-header{display:flex;align-items:center;justify-content:space-between;margin-bottom:.65rem;}
.cal-header span{font-size:.85rem;font-weight:600;}
.cal-nav-btn{background:none;border:none;cursor:pointer;color:var(--text);padding:.2rem .42rem;border-radius:6px;font-size:.95rem;font-family:inherit;}
.cal-nav-btn:hover{background:var(--surface2);}
.cal-grid{display:grid;grid-template-columns:repeat(7,1fr);gap:1px;}
.cal-dow{text-align:center;font-size:.6rem;color:var(--muted);padding:.15rem 0;font-weight:500;}
.cal-day{text-align:center;font-size:.76rem;padding:.3rem .05rem;border-radius:50%;cursor:pointer;transition:background .1s;user-select:none;}
.cal-day:hover:not(.other-month){background:var(--surface2);}
.cal-day.today{color:var(--accent);font-weight:700;}
.cal-day.selected{background:var(--accent);color:#0f0f13!important;font-weight:700;}
.cal-day.other-month{color:var(--border);cursor:default;}
.cal-day.sun:not(.other-month){color:var(--danger);}
.cal-day.sat:not(.other-month){color:var(--accent2);}

/* ===== PIE CHART CONTAINER ===== */
.pie-container{position:relative;max-width:180px;margin:0 auto;}

/* ===== SETTINGS ===== */
.settings-section{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:1rem;margin-bottom:.85rem;}
.settings-section h3{font-size:.82rem;font-weight:600;margin-bottom:.8rem;color:var(--text);}
.danger-zone{border-color:rgba(248,113,113,.3);}
</style>
</head>
<body>
<?php if ($isPublic): ?>
<?php require_once $pageFile; ?>
<?php else: ?>

<header class="mobile-header">
  <div class="logo">💰 <?= h(APP_NAME) ?></div>
  <div style="display:flex;align-items:center;gap:.65rem">
    <span style="font-size:.75rem;color:var(--muted)">👤 <?= h($_SESSION['username']??'') ?></span>
    <a href="<?= h($base) ?>index.php?page=settings" style="font-size:.9rem;text-decoration:none">⚙️</a>
    <form method="POST" action="<?= h($base) ?>index.php" style="margin:0">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
      <input type="hidden" name="action" value="logout">
      <button type="submit" style="font-size:.8rem;color:var(--muted);text-decoration:none;background:none;border:none;padding:0;cursor:pointer;font-family:inherit;line-height:1">🚪</button>
    </form>
  </div>
</header>

<div class="app-wrapper">
  <aside class="sidebar">
    <div class="sidebar-logo">💰 <?= h(APP_NAME) ?><span>家計管理アプリ</span></div>
    <div class="sidebar-user">
      <span>👤 <?= h($_SESSION['username']??'') ?></span>
    </div>
    <nav class="sidebar-nav">
      <?php foreach([
        ['dashboard',    '📊', 'ダッシュボード'],
        ['transactions', '📝', '収支明細'],
        ['wallets',      '💳', 'ウォレット'],
        ['categories',   '🏷️',  'カテゴリ'],
        ['settings',     '⚙️',  '設定'],
      ] as [$p,$ic,$lb]): ?>
      <a href="<?= h($base) ?>index.php?page=<?= $p ?>" class="nav-link <?= $page===$p?'active':'' ?>">
        <span class="nav-icon"><?= $ic ?></span><?= h($lb) ?>
      </a>
      <?php endforeach; ?>
    </nav>
    <div class="nav-bottom">
      <form method="POST" action="<?= h($base) ?>index.php" style="margin:0">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
        <input type="hidden" name="action" value="logout">
        <button type="submit" style="color:var(--muted);text-decoration:none;font-size:.8rem;background:none;border:none;padding:0;cursor:pointer;font-family:inherit">🚪 ログアウト</button>
      </form>
    </div>
  </aside>

  <main class="main">
    <div class="content">
      <?php
      // 2FA未設定警告バナー（2FAデータが壊れている場合は未設定扱いにせず、再設定を促す）
      $tfm2      = new TwoFAModel();
      $totpNow   = null;
      $totpError = false;
      try { $totpNow = $tfm2->getTOTP((int)$_SESSION['user_id']); } catch (Throwable $e) { $totpError = true; }
      $has2fa    = $totpNow && $totpNow['enabled'];
      if (($totpError || (!$has2fa && empty($reauthPasskeyIds))) && $page !== 'settings'):
      ?>
      <div style="background:rgba(251,146,60,.12);border:1px solid rgba(251,146,60,.4);border-radius:8px;
                  padding:.65rem 1rem;margin-bottom:.9rem;font-size:.82rem;display:flex;align-items:center;
                  justify-content:space-between;gap:.75rem;flex-wrap:wrap">
        <span style="color:#fb923c"><?php if ($totpError): ?>
          ⚠️ <strong>2段階認証のデータを読み取れませんでした。</strong>設定画面から再設定してください。
        <?php else: ?>
          ⚠️ <strong>2段階認証が設定されていません。</strong>
          セキュリティのため認証アプリの設定を推奨します。
        <?php endif; ?></span>
        <a href="<?= h($base) ?>index.php?page=settings" class="btn btn-sm"
           style="background:rgba(251,146,60,.2);color:#fb923c;border:1px solid rgba(251,146,60,.4);flex-shrink:0">
          設定を開く
        </a>
      </div>
      <?php endif; ?>

      <?php $flash=getFlash(); if($flash): ?>
      <div class="flash flash-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></div>
      <?php endif; ?>
      <?php require_once $pageFile; ?>
    </div>
  </main>
</div>

<div class="mobile-tab">
  <div class="mobile-tab-nav">
    <?php foreach([
      ['dashboard',    '📊', 'ダッシュボード'],
      ['transactions', '📝', '収支明細'],
      ['wallets',      '💳', 'ウォレット'],
      ['categories',   '🏷️',  'カテゴリ'],
      ['settings',     '⚙️',  '設定'],
    ] as [$p,$ic,$lb]): ?>
    <a href="<?= h($base) ?>index.php?page=<?= $p ?>" class="mobile-tab-link <?= $page===$p?'active':'' ?>">
      <span class="ti"><?= $ic ?></span><span><?= h($lb) ?></span>
    </a>
    <?php endforeach; ?>
  </div>
</div>

<?php endif; ?>

<!-- 取引詳細モーダル -->
<div class="modal-overlay detail-modal" id="modal-detail">
  <div class="modal">
    <div class="modal-title">📋 取引詳細</div>
    <div id="detail-body"></div>
    <div class="modal-actions">
      <button class="btn btn-secondary" data-modal-close="modal-detail">閉じる</button>
    </div>
  </div>
</div>

<!-- 共通再認証モーダル -->
<div class="modal-overlay" id="modal-reauth">
  <div class="modal" style="max-width:420px">
    <div class="modal-title" id="reauth-title">🔐 認証が必要です</div>
    <p id="reauth-desc" style="font-size:.82rem;color:var(--muted);margin-bottom:1rem"></p>

    <!-- Step1: 手段選択 -->
    <div id="reauth-step1">
      <form method="POST" id="reauth-select-form">
        <!-- action はJS側でページに合わせて動的に設定 -->
        <input type="hidden" name="csrf_token"         value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
        <input type="hidden" name="action"             value="reauth_select">
        <input type="hidden" name="reauth_purpose"     id="reauth-purpose-field"     value="">
        <input type="hidden" name="reauth_extra"       id="reauth-extra-field"       value="">
        <input type="hidden" name="reauth_method"      id="reauth-method-field"      value="totp">
        <input type="hidden" name="export_wallet_id"   id="reauth-wallet-id"         value="">
        <input type="hidden" name="export_period_from" id="reauth-period-from"       value="">
        <input type="hidden" name="export_period_to"   id="reauth-period-to"         value="">
        <div style="display:flex;flex-direction:column;gap:.55rem;margin-bottom:1rem">
          <?php if ($reauthHasTotp): ?>
          <button type="button" class="btn btn-primary" onclick="reauthChoose('totp')">
            📱 TOTPコードで認証
          </button>
          <?php endif; ?>
          <div id="reauth-passkey-btn-wrap">
            <button type="button" class="btn btn-secondary" style="width:100%" onclick="reauthChoose('passkey')">
              🔑 パスキーで認証
            </button>
          </div>
        </div>
        <div class="modal-actions" style="margin-top:.5rem">
          <button type="button" class="btn btn-secondary" onclick="closeReauth()">キャンセル</button>
        </div>
      </form>
    </div>

    <!-- Step2a: TOTP / バックアップコード入力 -->
    <div id="reauth-step2-totp" style="display:none">
      <form method="POST" id="reauth-totp-form">
        <input type="hidden" name="csrf_token"          value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
        <input type="hidden" name="action"              value="reauth_totp_verify">
        <input type="hidden" name="reauth_purpose"      id="reauth-totp-purpose"      value="">
        <input type="hidden" name="reauth_extra"        id="reauth-totp-extra"        value="">
        <input type="hidden" name="export_wallet_id"    id="reauth-totp-wallet-id"    value="">
        <input type="hidden" name="export_period_from"  id="reauth-totp-period-from"  value="">
        <input type="hidden" name="export_period_to"    id="reauth-totp-period-to"    value="">
        <div class="form-group">
          <label>認証コードを入力</label>
          <input type="text" name="code" required
                 maxlength="32" minlength="6" placeholder="6桁コード / バックアップコード"
                 autocomplete="one-time-code"
                 style="font-family:'DM Mono',monospace;font-size:1.1rem;text-align:center;letter-spacing:.15em">
          <div style="font-size:.73rem;color:var(--muted);margin-top:.35rem">
            ※ TOTPコード（6桁）またはバックアップコードを入力できます
          </div>
        </div>
        <div class="modal-actions">
          <button type="button" class="btn btn-secondary" onclick="reauthBack()">← 戻る</button>
          <button type="submit" class="btn btn-primary">認証する</button>
        </div>
      </form>
    </div>

    <!-- Step2b: パスキー -->
    <div id="reauth-step2-passkey" style="display:none">
      <p style="font-size:.875rem;text-align:center;margin-bottom:1rem">パスキーを使って認証します</p>
      <form method="POST" id="reauth-pk-form">
        <input type="hidden" name="csrf_token"         value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
        <input type="hidden" name="action"             value="reauth_passkey_verify">
        <input type="hidden" name="credential_json"    id="reauth-pk-cred">
        <!-- purposeとエクスポートパラメータをパスキーフォームにも含める -->
        <input type="hidden" name="reauth_purpose"     id="reauth-pk-purpose"     value="">
        <input type="hidden" name="reauth_extra"       id="reauth-pk-extra"       value="">
        <input type="hidden" name="export_wallet_id"   id="reauth-pk-wallet-id"   value="">
        <input type="hidden" name="export_period_from" id="reauth-pk-period-from" value="">
        <input type="hidden" name="export_period_to"   id="reauth-pk-period-to"   value="">
      </form>
      <button class="btn btn-primary" style="width:100%" onclick="execPasskeyReauth()">🔑 パスキーで認証する</button>
      <div id="reauth-pk-status" style="margin-top:.55rem;font-size:.8rem;color:var(--muted);text-align:center"></div>
      <div class="modal-actions" style="margin-top:.75rem">
        <button type="button" class="btn btn-secondary" onclick="reauthBack()">← 戻る</button>
      </div>
    </div>
  </div>
</div>

<script>
/* ===== PWA ===== */
if('serviceWorker' in navigator) navigator.serviceWorker.register(<?= jse($base.'sw.js') ?>).catch(()=>{});

/* ===== パスキーサポート動的チェック（Firefox Android対応） ===== */
// Firefox Android は PublicKeyCredential があっても実際に動かない場合があるため
// isUserVerifyingPlatformAuthenticatorAvailable で実際に使えるか確認
(function(){
  if (!window.PublicKeyCredential) {
    // パスキーボタンを非表示
    document.querySelectorAll('.passkey-btn-wrap, #reauth-passkey-btn-wrap').forEach(el => {
      el.style.display = 'none';
    });
  }
  // platform authenticator が使えるか非同期チェック
  // 使えない場合でも cross-platform（セキュリティキー等）は使えるので完全には隠さない
})();

/* ===== テーマ（設定ページの値を最優先） ===== */
const THEME_KEY    = 'kakeibo_theme';
const SERVER_THEME = <?= jse($serverTheme) ?>;

function getSystemTheme(){
  return window.matchMedia('(prefers-color-scheme:dark)').matches ? 'dark' : 'light';
}
function resolveTheme(t){ return (t==='system') ? getSystemTheme() : t; }
function applyTheme(t, save){
  document.documentElement.setAttribute('data-theme', resolveTheme(t));
  if (save!==false) { try { localStorage.setItem(THEME_KEY, t); } catch (e) {} }
}
// システムテーマ変更をリアルタイム監視
const _mqDark = window.matchMedia('(prefers-color-scheme:dark)');
if (_mqDark.addEventListener) _mqDark.addEventListener('change', ()=>{
  let ls = 'system'; try { ls = localStorage.getItem(THEME_KEY) || 'system'; } catch (e) {}
  const cur = SERVER_THEME==='system' ? 'system' : ls;
  if (cur==='system') document.documentElement.setAttribute('data-theme', getSystemTheme());
});

/* ===== 共通再認証モーダル ===== */
const _reauthBase = <?= jse($base) ?>;
const _waReauthChallenge = <?= jse($reauthWaChallenge) ?>;

/**
 * openReauthModal(purpose, extra, title, desc, hasPasskey, exportParams)
 * exportParams: {wallet_id, period_from, period_to} - エクスポート用
 */
function openReauthModal(purpose, extra, title, desc, hasPasskey, exportParams){
  exportParams = exportParams || {};
  const base = _reauthBase;

  // 全フォームのactionを設定
  document.getElementById('reauth-select-form').action = base+'index.php?page=settings';
  document.getElementById('reauth-totp-form').action   = base+'index.php?page=settings';
  document.getElementById('reauth-pk-form').action     = base+'index.php?page=settings';

  // purpose / extra / exportParams を【全フォーム】に同期
  const wid  = exportParams.wallet_id   || '';
  const pfr  = exportParams.period_from || '';
  const pto  = exportParams.period_to   || '';
  const ex   = extra || '';

  const fieldMap = {
    // select フォーム
    'reauth-purpose-field'  : purpose,
    'reauth-extra-field'    : ex,
    'reauth-wallet-id'      : wid,
    'reauth-period-from'    : pfr,
    'reauth-period-to'      : pto,
    // TOTP フォーム（★ここが抜けていたのが原因）
    'reauth-totp-purpose'   : purpose,
    'reauth-totp-extra'     : ex,
    'reauth-totp-wallet-id' : wid,
    'reauth-totp-period-from': pfr,
    'reauth-totp-period-to' : pto,
    // パスキー フォーム
    'reauth-pk-purpose'     : purpose,
    'reauth-pk-extra'       : ex,
    'reauth-pk-wallet-id'   : wid,
    'reauth-pk-period-from' : pfr,
    'reauth-pk-period-to'   : pto,
  };
  Object.entries(fieldMap).forEach(([id, val]) => {
    const el = document.getElementById(id);
    if (el) el.value = val;
  });

  document.getElementById('reauth-title').textContent = title||'🔐 認証が必要です';
  document.getElementById('reauth-desc').textContent  = desc||'';
  document.getElementById('reauth-passkey-btn-wrap').style.display = hasPasskey ? '' : 'none';

  // ステップリセット
  document.getElementById('reauth-step1').style.display         = '';
  document.getElementById('reauth-step2-totp').style.display    = 'none';
  document.getElementById('reauth-step2-passkey').style.display = 'none';
  document.getElementById('modal-reauth').classList.add('open');
}

function closeReauth(){ document.getElementById('modal-reauth').classList.remove('open'); }

function reauthChoose(method){
  document.getElementById('reauth-method-field').value = method;
  document.getElementById('reauth-step1').style.display = 'none';
  if (method === 'totp') {
    document.getElementById('reauth-step2-totp').style.display = '';
    setTimeout(()=>document.querySelector('#reauth-step2-totp input[name="code"]')?.focus(), 50);
  } else {
    document.getElementById('reauth-step2-passkey').style.display = '';
  }
}

function reauthBack(){
  document.getElementById('reauth-step1').style.display         = '';
  document.getElementById('reauth-step2-totp').style.display    = 'none';
  document.getElementById('reauth-step2-passkey').style.display = 'none';
}

async function execPasskeyReauth(){
  const st = document.getElementById('reauth-pk-status');
  // ブラウザサポート確認
  if (!window.PublicKeyCredential) {
    st.textContent = 'このブラウザはパスキーに対応していません。';
    st.style.color = 'var(--danger)'; return;
  }
  st.textContent = 'パスキーを確認中...'; st.style.color = 'var(--muted)';
  try {
    const ch   = _base64AnyToArrayBuffer(_waReauthChallenge);
    const rpId = <?= jse(WebAuthn::rpId()) ?>;
    const publicKey = {
      challenge: ch,
      timeout: 120000,
      userVerification: <?= jse(WebAuthn::requireUv() ? 'required' : 'preferred') ?>,
      rpId: rpId,
    };
    const ids = <?= jse(array_values($reauthPasskeyIds)) ?>;
    const allowCredentials = ids.map(id => {
      const buf = _base64AnyToArrayBuffer(id);
      return buf ? { type: 'public-key', id: buf } : null;
    }).filter(Boolean);
    if (allowCredentials.length) publicKey.allowCredentials = allowCredentials;
    const asr  = await navigator.credentials.get({ publicKey });
    const data = {
      id:    asr.id,
      rawId: _bufToBase64(asr.rawId),
      response: {
        clientDataJSON:    _bufToBase64(asr.response.clientDataJSON),
        authenticatorData: _bufToBase64(asr.response.authenticatorData),
        signature:         _bufToBase64(asr.response.signature),
        userHandle: asr.response.userHandle ? _bufToBase64(asr.response.userHandle) : null,
      },
      type: asr.type,
    };
    document.getElementById('reauth-pk-cred').value = JSON.stringify(data);
    document.getElementById('reauth-pk-form').submit();
  } catch(e) {
    const msgs = {
      NotAllowedError:  'キャンセルされました。',
      NotSupportedError:'このデバイスはパスキーに対応していません。',
      SecurityError:    'セキュリティエラー（HTTPSが必要です）。',
      AbortError:       'タイムアウトしました。再度お試しください。',
      InvalidStateError:'パスキーが見つかりません。',
    };
    st.textContent = msgs[e.name] || ('エラー: ' + (e.message || e.name));
    st.style.color = 'var(--danger)';
  }
}

// ArrayBuffer → Base64（Firefox Android対応・apply版）
// スプレッド演算子は大きなバッファでFF Androidがクラッシュするため apply を使用
function _bufToBase64(buf) {
  if (!buf) return '';
  const bytes = new Uint8Array(buf instanceof ArrayBuffer ? buf : buf);
  let bin = '';
  const cs = 4096; // チャンクサイズ（スタック制限対策）
  for (let i = 0; i < bytes.length; i += cs)
    bin += String.fromCharCode.apply(null, bytes.subarray(i, i + cs));
  return btoa(bin);
}

function _base64AnyToArrayBuffer(s) {
  if (!s) return null;
  try {
    let n = String(s).replace(/-/g, '+').replace(/_/g, '/').replace(/\s+/g, '');
    while (n.length % 4) n += '=';
    const bin = atob(n);
    const out = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
  } catch (e) {
    return null;
  }
}

/* ===== モーダル ===== */
function openModal(id, fillData){
  const modal = document.getElementById(id);
  if(!modal) return;
  modal.classList.add('open');
  if(!fillData) return;
  Object.entries(fillData).forEach(([k,v])=>{
    const radios = modal.querySelectorAll(`input[type=radio][name="${k}"]`);
    if(radios.length){ radios.forEach(r=>r.checked=(r.value===String(v))); return; }
    const el = modal.querySelector(`[name="${k}"]`);
    if(el) el.value=(v===null||v===undefined)?'':v;
  });
  modal.querySelectorAll('.date-hidden').forEach(hd=>{
    const wrap=hd.closest('.date-input-wrap');
    const d=wrap?.querySelector('.date-display');
    if(d&&hd.value) d.value=hd.value.replace(/-/g,'/');
  });
  // フィルタを必ず実行（typeの値を確認してから）
  const tr = modal.querySelector('input[name="type"]:checked');
  if(tr) filterCategories(modal, tr.value);
}
document.querySelectorAll('[data-modal-open]').forEach(btn=>{
  btn.addEventListener('click',()=>{
    const fill = btn.dataset.fill ? JSON.parse(btn.dataset.fill) : null;
    openModal(btn.dataset.modalOpen, fill);
  });
});
document.querySelectorAll('[data-modal-close]').forEach(btn=>{
  btn.addEventListener('click',()=>document.getElementById(btn.dataset.modalClose)?.classList.remove('open'));
});
document.querySelectorAll('.modal-overlay').forEach(o=>{
  o.addEventListener('click',e=>{ if(e.target===o) o.classList.remove('open'); });
});

/* ===== カテゴリフィルタ（根本修正版） ===== */
function filterCategories(scope, type){
  // scopeがdocumentかdocument要素の場合に対応
  const sel = (scope instanceof Document ? document : scope).querySelector('select[name="category_id"]');
  if (!sel) return;
  let firstValid = null;
  Array.from(sel.options).forEach(opt=>{
    if (!opt.value) return; // 「選択してください」はスキップ
    const optType = opt.dataset.type;
    if (optType && optType !== type) {
      opt.hidden   = true;
      opt.disabled = true;
    } else {
      opt.hidden   = false;
      opt.disabled = false;
      if (!firstValid) firstValid = opt;
    }
  });
  // 現在の選択が非表示なら空に
  const cur = sel.options[sel.selectedIndex];
  if (cur && (cur.hidden || cur.disabled)) sel.value = '';
}

// typeラジオ変更でフィルタ
document.querySelectorAll('input[name="type"]').forEach(r=>{
  r.addEventListener('change',()=>{
    const scope = r.closest('.modal') || document;
    filterCategories(scope, r.value);
  });
});

/* ===== 取引詳細ポップアップ ===== */
function showDetail(data){
  const typeLabel = data.type==='income'?'💰 収入':'💸 支出';
  const typeColor = data.type==='income'?'var(--income)':'var(--expense)';
  const sign      = data.type==='income'?'+':'-';
  document.getElementById('detail-body').innerHTML = `
    <div class="detail-row"><span class="detail-label">日付</span><span class="detail-value">${escHtml(data.date)}</span></div>
    <div class="detail-row"><span class="detail-label">種別</span><span class="detail-value" style="color:${typeColor}">${typeLabel}</span></div>
    <div class="detail-row"><span class="detail-label">金額</span><span class="detail-value" style="color:${typeColor};font-family:'DM Mono',monospace;font-size:1.1rem;font-weight:600">${sign}¥${Number(data.amount).toLocaleString()}</span></div>
    <div class="detail-row"><span class="detail-label">カテゴリ</span><span class="detail-value">${escHtml(data.cat_name)}</span></div>
    <div class="detail-row"><span class="detail-label">ウォレット</span><span class="detail-value">${escHtml(data.wallet_icon)} ${escHtml(data.wallet_name)}</span></div>
    <div class="detail-row"><span class="detail-label">内容</span><span class="detail-value">${escHtml(data.description)||'—'}</span></div>
    ${data.notes?`<div class="detail-row"><span class="detail-label">メモ</span><span class="detail-value" style="white-space:pre-wrap">${escHtml(data.notes)}</span></div>`:''}
  `;
  document.getElementById('modal-detail').classList.add('open');
}
function escHtml(s){ const d=document.createElement('div'); d.textContent=(s===null||s===undefined)?'':String(s); return d.innerHTML; }

/* クリップボード（非対応環境では execCommand にフォールバック） */
function kkCopyText(text, okMessage){
  text = String(text);
  const fallback = () => {
    try {
      const ta = document.createElement('textarea');
      ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
      document.body.appendChild(ta); ta.select();
      const ok = document.execCommand('copy'); ta.remove();
      alert(ok ? (okMessage || 'コピーしました。') : 'コピーできませんでした。');
    } catch (e) { alert('コピーできませんでした。'); }
  };
  if (navigator.clipboard?.writeText) {
    navigator.clipboard.writeText(text)
      .then(() => alert(okMessage || 'コピーしました。'))
      .catch(fallback);
  } else {
    fallback();
  }
}

/* ===== カレンダーピッカー ===== */
let _calTarget=null;
function toDisp(s){ return s?s.replace(/-/g,'/'):''; }
function toIso(s){
  if(!s) return '';
  const m = String(s).match(/^(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})$/);
  if (m) return `${m[1]}-${m[2].padStart(2,'0')}-${m[3].padStart(2,'0')}`;
  return String(s).replace(/\//g,'-');
}
function localIsoDate(d){
  d = d || new Date();
  return `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;
}
function buildCal(displayEl, hiddenEl){
  const ex=document.getElementById('kk-cal');
  if(ex){ ex.remove(); if(_calTarget===displayEl){_calTarget=null;return;} }
  _calTarget=displayEl;
  const raw=hiddenEl.value||localIsoDate();
  const [iy,im]=raw.split('-').map(Number);
  let vy=iy||new Date().getFullYear(), vm=(im||new Date().getMonth()+1)-1;
  const todayStr=localIsoDate(), selStr=hiddenEl.value;
  function render(){
    const pop=document.createElement('div'); pop.id='kk-cal'; pop.className='cal-popover';
    const mn='1月,2月,3月,4月,5月,6月,7月,8月,9月,10月,11月,12月'.split(',');
    pop.innerHTML=`<div class="cal-header"><button class="cal-nav-btn" id="kk-p">&#8249;</button><span>${vy}年 ${mn[vm]}</span><button class="cal-nav-btn" id="kk-n">&#8250;</button></div><div class="cal-grid" id="kk-g"></div>`;
    const g=pop.querySelector('#kk-g');
    '日,月,火,水,木,金,土'.split(',').forEach((d,i)=>{const c=document.createElement('div');c.className='cal-dow'+(i===0?' sun':i===6?' sat':'');c.textContent=d;g.appendChild(c);});
    const first=new Date(vy,vm,1),sd=first.getDay(),dim=new Date(vy,vm+1,0).getDate(),pd=new Date(vy,vm,0).getDate();
    for(let i=0;i<sd;i++){const c=document.createElement('div');c.className='cal-day other-month';c.textContent=pd-sd+1+i;g.appendChild(c);}
    for(let d=1;d<=dim;d++){
      const c=document.createElement('div');
      const iso=`${vy}-${String(vm+1).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
      const dw=(sd+d-1)%7;
      c.className='cal-day'+(iso===todayStr?' today':'')+(iso===selStr?' selected':'')+(dw===0?' sun':dw===6?' sat':'');
      c.textContent=d;
      c.addEventListener('click',()=>{hiddenEl.value=iso;displayEl.value=toDisp(iso);pop.remove();_calTarget=null;});
      g.appendChild(c);
    }
    pop.querySelector('#kk-p').addEventListener('click',e=>{e.stopPropagation();vm--;if(vm<0){vm=11;vy--;}pop.remove();render();});
    pop.querySelector('#kk-n').addEventListener('click',e=>{e.stopPropagation();vm++;if(vm>11){vm=0;vy++;}pop.remove();render();});
    const rect=displayEl.getBoundingClientRect();
    let top=rect.bottom+6,left=rect.left;
    if(top+310>window.innerHeight) top=rect.top-310;
    if(left+268>window.innerWidth) left=window.innerWidth-276;
    pop.style.top=top+'px'; pop.style.left=Math.max(4,left)+'px';
    document.body.appendChild(pop);
  }
  render();
}
document.addEventListener('click',e=>{const p=document.getElementById('kk-cal');if(p&&!p.contains(e.target)&&!e.target.classList.contains('date-cal-btn')&&!e.target.classList.contains('date-display')){p.remove();_calTarget=null;}});
function initDatePickers(root){
  (root||document).querySelectorAll('.date-input-wrap').forEach(wrap=>{
    if(wrap._di) return; wrap._di=true;
    const disp=wrap.querySelector('.date-display'),hid=wrap.querySelector('.date-hidden'),btn=wrap.querySelector('.date-cal-btn');
    if(!disp||!hid) return;
    if(hid.value) disp.value=toDisp(hid.value);
    btn?.addEventListener('click',e=>{e.stopPropagation();buildCal(disp,hid);});
    disp.addEventListener('input',()=>{const iso=toIso(disp.value);if(/^\d{4}-\d{2}-\d{2}$/.test(iso)) hid.value=iso;});
    disp.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();const iso=toIso(disp.value);if(/^\d{4}-\d{2}-\d{2}$/.test(iso)) hid.value=iso;}});
  });
}
initDatePickers();
document.querySelectorAll('.modal-overlay').forEach(o=>{
  new MutationObserver(()=>initDatePickers(o)).observe(o,{attributes:true,attributeFilter:['class']});
});
</script>
</body>
</html>
