<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/webauthn.php';

require_once __DIR__ . '/includes/migration.php';

/** JSON応答して終了 */
function jsonOut(array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** JSON入力を安全に文字列へ（配列・オブジェクトは空文字。ネスト配列による500を防ぐ） */
function jsonStr(mixed $v): string {
    if (is_string($v)) return $v;
    if (is_int($v) || is_float($v)) return (string)$v;
    return '';
}

/** パスワード検証失敗時のメッセージ（レート制限中は別メッセージ） */
function pwFailMessage(): string {
    return Auth::$lastVerifyBlocked
        ? '試行回数が多すぎます。しばらく経ってから再度お試しください。'
        : '現在のパスワードが正しくありません。';
}

$page     = (string)($_GET['page'] ?? 'dashboard');
$isPublic = in_array($page, ['login','register','login_migrate'], true);

/* ========== POST: ログアウト / キャンセル（GET禁止・認証状態を問わず先に処理） ========== */
if ($_SERVER['REQUEST_METHOD']==='POST'
    && in_array($_POST['action'] ?? '', ['logout','cancel_wallet_delete'], true)) {
    verifyCsrf();
    if (($_POST['action'] ?? '') === 'logout') {
        (new Auth())->logout();
        redirect('index.php?page=login');
    }
    // cancel_wallet_delete: セッションの削除pending・再認証状態をクリア
    unset($_SESSION['pending_wallet_delete'], $_SESSION['reauth_ok'], $_SESSION['reauth_ok_time'],
          $_SESSION['reauth_purpose'], $_SESSION['reauth_extra'], $_SESSION['reauth_method']);
    redirect('index.php?page=wallets');
}

if (!$isPublic) Auth::requireLogin();

/* ========== POST: 非認証ページ ========== */
if ($_SERVER['REQUEST_METHOD']==='POST' && $isPublic) {
    verifyCsrf();
    $auth = new Auth();

    if ($page === 'login') {
        $step = $_GET['step'] ?? 'login';

        // Step2: TOTP / バックアップコード
        if ($step==='2fa_totp' && Auth::isPending2FA()) {
            $rl = Security::rate('otp', 'user:'.(int)($_SESSION['pending_uid'] ?? 0));
            if ($rl->isBlocked()) {
                $error = '試行回数が多すぎます。しばらく経ってから再度お試しください。（約'.$rl->retryAfter().'秒後）';
            } else {
                $code = trim($_POST['code'] ?? '');
                $uid2 = (int)($_SESSION['pending_uid'] ?? 0);
                $c = strtoupper(preg_replace('/[\s-]/','', $code));
                // バックアップコード消費は暗号文の書込みを伴うため、パスワード変更と直列化する
                $locked = true;
                try {
                    Auth::acquireUserWriteLock($uid2, false);
                } catch (LockTimeoutException $e) {
                    $locked = false;
                    $error = '他の処理が実行中です。しばらく待ってから再度お試しください。';
                } catch (Throwable $e) {
                    $locked = false;
                    $error = '認証を続行できませんでした。もう一度ログインしてください。';
                }
                if ($locked && !Auth::pendingKeyIsCurrent($uid2)) {
                    // 別セッションでパスワードが変更された等 → 古い鍵で書込まない
                    Auth::destroySession();
                    redirect('index.php?page=login');
                }
                if ($locked) {
                    $stepN = null; $totpOk = false;
                    try {
                        $totp = (new TwoFAModel())->getTOTP($uid2);
                        if ($totp && $totp['enabled']) {
                            $totpOk = TOTP::verify((string)$totp['secret'], $c, $stepN) && Auth::acceptOtpStep($uid2, (int)$stepN, 'login:'.$uid2);
                        }
                    } catch (Throwable $e) {
                        Audit::log('2fa_read_fail', $uid2);
                    }
                    // バックアップコードは TOTP が壊れていても検証できる（8文字以上のときのみ）
                    $ok = $totpOk || (strlen($c) >= 8 && strlen($c) <= 32 && (new TwoFAModel())->verifyBackupCode($uid2, $c));
                    if ($ok) {
                        $rl->recordSuccess();
                        $next = Auth::afterSecondFactor();
                        if (!empty($next['done']))     redirect('index.php?page=dashboard');
                        if (!empty($next['need_mig'])) redirect('index.php?page=login_migrate');
                        setFlash('error', 'ログインを完了できませんでした。もう一度お試しください。');
                        redirect('index.php?page=login');
                    } else {
                        Audit::log('2fa_fail', $uid2);
                        $rl->recordFailure();
                        $error = 'コードが正しくありません。使用済みのコードは再利用できません。次のコードをお試しください。';
                    }
                }
            }
        }
        // Step2: パスキー認証（サーバ側で署名検証）
        elseif ($step==='2fa_passkey' && Auth::isPending2FA()) {
            $rl = Security::rate('otp', 'user:'.(int)($_SESSION['pending_uid'] ?? 0));
            $failMsg   = 'ページの有効期限が切れました。再度認証してください。';
            $needRecord = false; // 実試行のみ失敗カウント
            // チャレンジはページ描画時に生成済みのものを使う（使い捨て）
            $challenge = Security::peekChallenge('login2fa');
            if ($challenge === null) {
                // チャレンジ無しは期限切れ扱い
            } elseif ($rl->isBlocked()) {
                $failMsg = '試行回数が多すぎます。しばらく経ってから再度お試しください。';
            } else {
                $needRecord = true;
                $cj = json_decode($_POST['credential_json'] ?? '{}', true);
                if (!is_array($cj)) $cj = [];
                $response = is_array($cj['response'] ?? null) ? $cj['response'] : [];
                $cdj = jsonStr($response['clientDataJSON'] ?? '');
                $ad  = jsonStr($response['authenticatorData'] ?? '');
                $sig = jsonStr($response['signature'] ?? '');
                $credId = trim(jsonStr($cj['id'] ?? ''));
                $rawId  = trim(jsonStr($cj['rawId'] ?? ''));
                $uid2   = (int)($_SESSION['pending_uid'] ?? 0);
                $pk     = (new TwoFAModel())->findByCredentialAny($credId, $rawId, $uid2);
                if (!$pk || (int)($pk['user_id'] ?? 0) !== $uid2) {
                    $failMsg = 'パスキーが一致しません。';
                } else {
                    // challenge 一度だけ使用（成否に関わらず破棄）
                    $res = WebAuthn::verifyAssertion((string)$pk['public_key'], (int)($pk['sign_count'] ?? 0),
                        $challenge, $cdj, $ad, $sig);
                    Security::clearChallenge('login2fa');
                    $failMsg = $res['error'] !== '' ? $res['error'] : 'パスキー認証に失敗しました。';
                    if ($res['ok']) {
                        if (!empty($res['signCountWarning'])) Audit::log('passkey_sign_count_regression', $uid2);
                        (new TwoFAModel())->updateSignCount((string)$pk['credential_id'], (int)$res['signCount'], $uid2);
                        $rl->recordSuccess();
                        $next = Auth::afterSecondFactor();
                        if (!empty($next['done']))     redirect('index.php?page=dashboard');
                        if (!empty($next['need_mig'])) redirect('index.php?page=login_migrate');
                        setFlash('error', 'ログインを完了できませんでした。もう一度お試しください。');
                        redirect('index.php?page=login');
                    }
                }
            }
            // チャレンジTTL切れも消費扱いにして、再描画時に新規発行させる
            Security::clearChallenge('login2fa');
            if ($needRecord) $rl->recordFailure();
            $error = $failMsg;
        }
        // Step1: パスワードログイン（レート制限つき）
        else {
            $uname = trim((string)($_POST['username'] ?? ''));
            $rl  = Security::rate('pw');                              // IP(+セッション)単位
            // DBの照合規則（大文字小文字・全半角・アクセント等を同一視）に合わせ、
            // 既存ユーザーなら保存済みの表記をレート制限キーに使う（表記ゆれでの制限回避を防ぐ）
            $canonicalName = $uname;
            try {
                $stU = Database::getInstance()->prepare('SELECT username FROM users WHERE username=? LIMIT 1');
                $stU->execute([$uname]);
                $uRow = $stU->fetchColumn();
                if (is_string($uRow) && $uRow !== '') $canonicalName = $uRow;
            } catch (Throwable $e) { /* 取得できなければ入力値で制限 */ }
            $rlu = Security::rate('pw_user', mb_strtolower($canonicalName));  // ユーザー名単位（分散ブルートフォース対策）
            if ($rl->isBlocked() || $rlu->isBlocked()) {
                $error = 'ログイン試行が多すぎます。しばらく経ってから再度お試しください。（約'.max($rl->retryAfter(), $rlu->retryAfter()).'秒後）';
            } else {
                $result = $auth->login($uname, (string)($_POST['password'] ?? ''));
                if (!($result['success'])) {
                    $rl->recordFailure();
                    $rlu->recordFailure();
                    $error = $result['message'];
                } elseif (!empty($result['need_2fa'])) {
                    // 2FA待ち状態へ（完全ログインはまだ）。パスワードは正しかったので誤入力カウンタは解除する
                    $rl->recordSuccess(); $rlu->recordSuccess();
                    redirect('index.php?page=login&step=2fa');
                } elseif (!empty($result['need_mig'])) {
                    $rl->recordSuccess(); $rlu->recordSuccess();
                    redirect('index.php?page=login_migrate');          // データ移行ゲートへ
                } elseif (!empty($result['failed'])) {
                    $rl->recordSuccess(); $rlu->recordSuccess();
                    setFlash('error', 'ログインを完了できませんでした。もう一度お試しください。');
                    redirect('index.php?page=login');
                } else {
                    $rl->recordSuccess(); $rlu->recordSuccess();
                    redirect('index.php?page=dashboard');
                }
            }
        }
    }
    elseif ($page === 'register') {
        $rl = Security::rate('register');
        if ($rl->isBlocked()) {
            $error = 'お試しください回数が多すぎます。しばらく経ってから再度お試しください。';
        } elseif ((string)($_POST['password'] ?? '') !== (string)($_POST['password_confirm'] ?? '')) {
            $rl->recordFailure();
            $error = '確認用パスワードが一致しません。';
        } else {
            $r = $auth->register(trim($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''));
            if ($r['success']) {
                // 成功も「試行」として同じバケットに計上する（無限にアカウントを作られないようにする）
                $rl->recordAttempt();
                setFlash('success', $r['message']);
                redirect('index.php?page=login');
            } else {
                $rl->recordFailure();
                $error = $r['message'];
            }
        }
    }
    /* データ移行ゲート（旧形式 → v3 の変換。ログイン後・ホーム画面の前に1回だけ） */
    elseif ($page === 'login_migrate') {
        if (!Auth::isPendingMigration()) jsonOut(['ok'=>false,'error'=>'session'], 401);
        Auth::touchPending();
        $step = (string)($_POST['mig_step'] ?? '');
        try {
            $mig = new MigrationGate();
        } catch (Throwable $e) {
            jsonOut(['ok'=>false,'error'=>'session'], 401);
        }
        if ($step === 'mig_init')   jsonOut($mig->init());
        if ($step === 'mig_batch')  jsonOut($mig->batch());
        if ($step === 'mig_commit') jsonOut($mig->commit());
        jsonOut(['ok'=>false,'error'=>'unknown step'], 400);
    }
}

/* ========== POST: 認証済みページ ========== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isPublic
    && !in_array($_POST['action'] ?? '', ['logout','cancel_wallet_delete'], true)) {
    verifyCsrf();
    $action = $_POST['action'] ?? '';
    $uid    = (int)$_SESSION['user_id'];

    // 暗号化データの書込みはユーザー単位で直列化（パスワード変更中の旧鍵書込みを防ぐ）
    try {
        Auth::acquireUserWriteLock($uid);
    } catch (StaleSessionException $e) {
        Auth::destroySession();
        redirect('index.php?page=login');
    } catch (LockTimeoutException $e) {
        setFlash('error', '他の処理が実行中です。少し待ってから再度お試しください。');
        redirect('index.php?page=dashboard');
    }

    /* ---------- バリデーションヘルパ ---------- */
    $validDate = static function(?string $d): ?string {
        $d = trim((string)$d);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
        [$y,$m,$day] = array_map('intval', explode('-', $d));
        return checkdate($m, $day, $y) ? $d : null;
    };
    $validAmount = static function($raw): ?int {
        $s = preg_replace('/[,\s¥￥]/u', '', (string)$raw);
        if (!preg_match('/^[1-9][0-9]{0,8}$/', $s)) return null;
        return (int)$s;
    };

    // ----- 取引 -----
    if ($action === 'add_transaction') {
        $amount = $validAmount($_POST['amount'] ?? '');
        $tDate  = $validDate($_POST['t_date'] ?? '');
        $type   = in_array($_POST['type'] ?? '', ['income','expense'], true) ? $_POST['type'] : '';
        $ok = $amount !== null && $tDate !== null && $type !== ''
            && (new TransactionModel())->create($uid, (int)($_POST['wallet_id'] ?? 0), (int)($_POST['category_id'] ?? 0),
                $amount, mb_substr(trim($_POST['description'] ?? ''), 0, 1000),
                mb_substr(trim($_POST['notes'] ?? ''), 0, 2000), $tDate, $type);
        setFlash($ok?'success':'error', $ok?'取引を追加しました。':'入力内容が正しくありません。');
        redirect('index.php?page=transactions&year='.(int)($_POST['year'] ?? date('Y')).'&month='.(int)($_POST['month'] ?? date('n')));
    }
    if ($action === 'edit_transaction') {
        $amount = $validAmount($_POST['amount'] ?? '');
        $tDate  = $validDate($_POST['t_date'] ?? '');
        $tid    = (int)($_POST['id'] ?? 0);
        $type   = in_array($_POST['type'] ?? '', ['income','expense'], true) ? $_POST['type']
                : (((new TransactionModel())->findById($tid, $uid))['type'] ?? 'expense');
        $ok = $amount !== null && $tDate !== null
            && (new TransactionModel())->update($tid, $uid, (int)($_POST['wallet_id'] ?? 0), (int)($_POST['category_id'] ?? 0),
                $amount, mb_substr(trim($_POST['description'] ?? ''), 0, 1000),
                mb_substr(trim($_POST['notes'] ?? ''), 0, 2000), $tDate, $type);
        setFlash($ok?'success':'error', $ok?'取引を更新しました。':'入力内容が正しくありません。');
        redirect('index.php?page=transactions&year='.(int)($_POST['year'] ?? date('Y')).'&month='.(int)($_POST['month'] ?? date('n')));
    }
    if ($action === 'delete_transaction') {
        $ok = (new TransactionModel())->delete((int)($_POST['id'] ?? 0), $uid);
        setFlash($ok?'success':'error', $ok?'取引を削除しました。':'削除に失敗しました。');
        redirect('index.php?page=transactions&year='.(int)($_POST['year'] ?? date('Y')).'&month='.(int)($_POST['month'] ?? date('n')));
    }

    // ----- ウォレット -----
    if ($action === 'add_wallet') {
        $wtype = in_array($_POST['type'] ?? '', ['cash','prepaid','gift'], true) ? $_POST['type'] : '';
        $name  = mb_substr(trim($_POST['name'] ?? ''), 0, 100);
        $gift  = mb_substr(trim((string)($_POST['gift_number'] ?? '')), 0, 100);
        $ok    = $wtype !== ''
            && (new WalletModel())->create($uid, $wtype, $name, $gift !== '' ? $gift : null);
        setFlash($ok?'success':'error', $ok?'ウォレットを追加しました。':'入力内容が正しくありません。');
        redirect('index.php?page=wallets');
    }
    if ($action === 'edit_wallet') {
        $gift = mb_substr(trim((string)($_POST['gift_number'] ?? '')), 0, 100);
        $ok = (new WalletModel())->update((int)($_POST['id'] ?? 0), $uid,
            mb_substr(trim($_POST['name'] ?? ''), 0, 100),
            $gift !== '' ? $gift : null);
        setFlash($ok?'success':'error', $ok?'ウォレットを更新しました。':'更新に失敗しました。');
        redirect('index.php?page=wallets');
    }
    if ($action === 'toggle_wallet') {
        (new WalletModel())->setActive((int)($_POST['id'] ?? 0), $uid, !empty($_POST['is_active']));
        redirect('index.php?page=wallets');
    }
    // ウォレット削除最終確認（再認証で発行されたpending＋ウォレット名入力確認）
    if ($action === 'delete_wallet_confirmed') {
        $wid = (int)($_POST['wallet_id'] ?? 0);
        $pending = (int)($_SESSION['pending_wallet_delete'] ?? 0);
        if ($pending === 0 || $pending !== $wid) {
            setFlash('error', '認証情報が無効または期限切れです。ウォレットの削除をやり直してください。');
            unset($_SESSION['pending_wallet_delete']);
            redirect('index.php?page=wallets');
        }
        $inputName = trim((string)($_POST['confirm_text'] ?? ''));
        $wdata = (new WalletModel())->findById($wid, $uid);
        $realName = (string)($wdata['name'] ?? '');
        if ($inputName === '' || $realName === '' || $inputName !== $realName) {
            // 再認証は消費せず、名前入力だけやり直せるようにする（5分の再認証TTL内）
            setFlash('error', 'ウォレット名が一致しません。正確に入力してください。');
            redirect('index.php?page=wallets&confirm_delete='.$wid);
        }
        if (!Security::consumeReauth('delete_wallet')) {
            setFlash('error', '認証情報が無効または期限切れです。ウォレットの削除をやり直してください。');
            unset($_SESSION['pending_wallet_delete']);
            redirect('index.php?page=wallets');
        }
        $ok = (new WalletModel())->delete($wid, $uid);
        if ($ok) Audit::log('wallet_deleted', $uid, "wallet#$wid");
        setFlash($ok ? 'success' : 'error', $ok ? 'ウォレットと関連取引を削除しました。' : '削除に失敗しました。');
        unset($_SESSION['pending_wallet_delete'], $_SESSION['reauth_ok'], $_SESSION['reauth_ok_time']);
        redirect('index.php?page=wallets');
    }

    // ----- カテゴリ -----
    if ($action === 'add_category') {
        $ctype = in_array($_POST['type'] ?? '', ['income','expense'], true) ? $_POST['type'] : '';
        $name  = mb_substr(trim($_POST['name'] ?? ''), 0, 50);
        $ok = $ctype !== '' && (new CategoryModel())->create($uid, $name, $ctype);
        setFlash($ok?'success':'error',$ok?'カテゴリを追加しました。':'入力内容が正しくありません。');
        redirect('index.php?page=categories');
    }
    if ($action === 'edit_category') {
        $ctype = in_array($_POST['type'] ?? '', ['income','expense'], true) ? $_POST['type'] : '';
        $name  = mb_substr(trim($_POST['name'] ?? ''), 0, 50);
        $ok = $ctype !== '' && (new CategoryModel())->update((int)($_POST['id'] ?? 0),$uid,$name,$ctype);
        setFlash($ok?'success':'error',$ok?'カテゴリを更新しました。':'更新できませんでした。使用中のカテゴリは種別を変更できません。');
        redirect('index.php?page=categories');
    }
    if ($action === 'delete_category') { $ok=(new CategoryModel())->delete((int)($_POST['id'] ?? 0),$uid); setFlash($ok?'success':'error',$ok?'カテゴリを削除しました。':'使用中のカテゴリは削除できません。'); redirect('index.php?page=categories'); }

    // ----- テーマ（AJAX対応：即時保存） -----
    if ($action === 'save_theme') {
        $theme = in_array($_POST['theme']??'', ['dark','light','system'], true) ? $_POST['theme'] : 'system';
        $saved = true;
        try {
            Database::getInstance()->prepare(
                'INSERT INTO user_settings (user_id,theme) VALUES (?,?) ON DUPLICATE KEY UPDATE theme=?'
            )->execute([$uid, $theme, $theme]);
        } catch (Throwable $e) {
            $saved = false;
            appLog('error', 'save_theme: ' . get_class($e));
        }
        $_SESSION['theme'] = $theme;
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            jsonOut(['ok' => $saved, 'theme' => $theme], $saved ? 200 : 500);
        }
        setFlash($saved ? 'success' : 'error', $saved ? 'テーマを保存しました。' : 'テーマの保存に失敗しました。');
        redirect('index.php?page=settings');
    }

    // ----- 2FA TOTP -----
    // 新規セット: 2FA無効時は現在パスワード、有効時は再認証(settings_change)が必要
    if ($action === 'setup_totp') {
        $tfm   = new TwoFAModel();
        $cur   = null; $totpBroken = false;
        try { $cur = $tfm->getTOTP($uid); } catch (Throwable $e) { $totpBroken = true; }
        $has2fa = $cur && $cur['enabled'];
        $hasAny2fa = $has2fa || $totpBroken || $tfm->hasPasskey($uid);
        if ($hasAny2fa) {
            if (!Security::reauthValid('settings_change')) {
                // 再認証後に確認パネルから続行するためのintent
                $_SESSION['settings_intent'] = 'setup_totp';
                $_SESSION['settings_intent_at'] = time();
                setFlash('error', 'この操作には再認証が必要です。認証ダイアログを開きます。');
                redirect('index.php?page=settings&reauth_step=auth&purpose=settings_change');
            }
        } else {
            if (!Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''))) {
                setFlash('error', pwFailMessage());
                redirect('index.php?page=settings');
            }
        }
        // DBにはまだ書かない（確定時に書く）。秘密はVaultに保存し10分で失効させる
        if (!Vault::put('totp_setup', TOTP::generateSecret())) {
            setFlash('error', 'セッションを開始できませんでした。Cookieを有効にして再度お試しください。');
            redirect('index.php?page=settings');
        }
        $_SESSION['totp_setup_at'] = time();
        unset($_SESSION['settings_intent']);
        redirect('index.php?page=settings&totp=setup');
    }
    if ($action === 'cancel_totp_setup') {
        Auth::clearTotpSetup();
        setFlash('success', '2段階認証の設定をキャンセルしました。');
        redirect('index.php?page=settings');
    }
    if ($action === 'verify_totp') {
        // 既存の2FAがある状態での「再設定の完了」は、開始時と同様に再認証を要求する
        $tfmChk = new TwoFAModel();
        $hasAny2faForSetup = false;
        try {
            $__t = $tfmChk->getTOTP($uid);
            $hasAny2faForSetup = ($__t && $__t['enabled']) || $tfmChk->hasPasskey($uid);
        } catch (Throwable $e) {
            $hasAny2faForSetup = true; // 破損時も回復操作として再認証を要求
        }
        if ($hasAny2faForSetup && !Security::reauthValid('settings_change')) {
            Auth::clearTotpSetup();
            setFlash('error', '認証の有効期限が切れました。2段階認証の設定を最初からやり直してください。');
            redirect('index.php?page=settings');
        }
        $rl = Security::rate('otp', 'user:'.$uid);
        if ($rl->isBlocked()) {
            setFlash('error', '試行回数が多すぎます。しばらく経ってから再度お試しください。');
            redirect('index.php?page=settings');
        }
        $secret = Auth::totpSetupSecret();
        $code   = trim((string)($_POST['code'] ?? ''));
        $step   = null;
        if ($secret !== '' && TOTP::verify($secret, $code, $step)) {
            $rl->recordSuccess();
            if ($hasAny2faForSetup && !Security::consumeReauth('settings_change')) {
                setFlash('error', '認証の有効期限が切れました。2段階認証の設定を最初からやり直してください。');
                redirect('index.php?page=settings');
            }
            $db = Database::getInstance();
            try {
                $db->beginTransaction();
                $tfm = new TwoFAModel();
                $tfm->saveTOTP($uid, $secret);
                $codes = $tfm->enableTOTP($uid);
                if (!Auth::acceptOtpStep($uid, (int)$step, 'settings:'.$uid)) {
                    throw new RuntimeException('otp step rejected'); // 使用済みコードの再利用を拒否（DB失敗時はロールバック）
                }
                $db->commit();
            } catch (Throwable $e) {
                DbTx::safeRollback($db);
                appLog('error', 'TOTP enable failed: ' . get_class($e));
                setFlash('error', '2段階認証の設定に失敗しました。もう一度お試しください。');
                redirect('index.php?page=settings&totp=setup');
            }
            Auth::clearTotpSetup();
            if (!Vault::put('totp_backup_codes', json_encode($codes))) {
                setFlash('error', 'バックアップコードを安全に保存できませんでした。2段階認証を再設定してください。');
                redirect('index.php?page=settings');
            }
            $backupNonce = bin2hex(random_bytes(16));
            $_SESSION['totp_backup_nonce'] = $backupNonce;
            $_SESSION['totp_backup_at'] = time();
            redirect('index.php?page=settings&totp=backup&k='.$backupNonce);
        } else {
            if ($secret === '') {
                setFlash('error', '設定の有効期限が切れました。最初からやり直してください。');
                redirect('index.php?page=settings');
            }
            $rl->recordFailure();
            setFlash('error', 'コードが正しくありません。');
            redirect('index.php?page=settings&totp=setup');
        }
    }
    if ($action === 'disable_totp') {
        if (!Security::consumeReauth('settings_change')) {
            $_SESSION['settings_intent'] = 'disable_totp';
            $_SESSION['settings_intent_at'] = time();
            setFlash('error', 'この操作には再認証が必要です。認証ダイアログを開きます。');
            redirect('index.php?page=settings&reauth_step=auth&purpose=settings_change');
        }
        (new TwoFAModel())->disableTOTP($uid);
        unset($_SESSION['settings_intent']);
        setFlash('success','TOTP（認証アプリ）を無効にしました。');
        redirect('index.php?page=settings');
    }
    if ($action === 'regenerate_backup_codes') {
        if (!Security::reauthValid('settings_change')) {
            $_SESSION['settings_intent'] = 'regenerate_backup_codes';
            $_SESSION['settings_intent_at'] = time();
            unset($_SESSION['settings_intent_data']);
            setFlash('error','この操作には再認証が必要です。認証後にもう一度お試しください。');
            redirect('index.php?page=settings&reauth_step=auth&purpose=settings_change');
        }
        try {
            $codes = (new TwoFAModel())->regenerateBackupCodes($uid);
        } catch (Throwable $e) {
            appLog('error', 'regenerate_backup_codes: ' . get_class($e));
            setFlash('error','バックアップコードの再生成に失敗しました。');
            redirect('index.php?page=settings');
        }
        if (!Vault::put('totp_backup_codes', json_encode($codes))) {
            setFlash('error','バックアップコードを安全に保存できませんでした。もう一度お試しください。');
            redirect('index.php?page=settings');
        }
        Security::consumeReauth('settings_change');
        $backupNonce = bin2hex(random_bytes(16));
        $_SESSION['totp_backup_nonce'] = $backupNonce;
        $_SESSION['totp_backup_at'] = time();
        redirect('index.php?page=settings&totp=backup&k='.$backupNonce);
    }

    // ----- パスキー設定 -----
    if ($action === 'delete_passkey') {
        if (!Security::consumeReauth('settings_change')) {
            $_SESSION['settings_intent']        = 'delete_passkey';
            $_SESSION['settings_intent_data']   = (int)($_POST['passkey_id'] ?? 0);
            $_SESSION['settings_intent_at']     = time();
            setFlash('error', 'この操作には再認証が必要です。認証ダイアログを開きます。');
            redirect('index.php?page=settings&reauth_step=auth&purpose=settings_change');
        }
        unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data']);
        $ok=(new TwoFAModel())->deletePasskey((int)($_POST['passkey_id'] ?? 0),$uid);
        if ($ok) {
            // 2FA手段の削除に合わせ、2FA免除権限を持つ信頼済みデバイスも失効させる
            try { Database::getInstance()->prepare('DELETE FROM user_trusted_devices WHERE user_id=?')->execute([$uid]); }
            catch (Throwable $e) { appLog('error', 'passkey delete trusted-device revoke: ' . get_class($e)); }
            Auth::clearTrustedDeviceCookie();
            Audit::log('passkey_deleted', $uid, 'trusted devices revoked');
        }
        setFlash($ok?'success':'error',$ok?'パスキーを削除しました。':'削除に失敗しました。');
        redirect('index.php?page=settings');
    }
    // パスキー登録（サーバ側で実検証 + 現在のパスワード確認）
    if ($action === 'passkey_register_complete') {
        // 既に2FAがある状態でのパスキー追加は「恒久的な2FA回避手段の追加」なので再認証を必須にする
        $tfmPk = new TwoFAModel();
        $pkTotp = null; $pkTotpBroken = false;
        try { $pkTotp = $tfmPk->getTOTP($uid); } catch (Throwable $e) { $pkTotpBroken = true; }
        if ((($pkTotp && $pkTotp['enabled']) || $pkTotpBroken || $tfmPk->hasPasskey($uid)) && !Security::reauthValid('settings_change')) {
            unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data']);
            setFlash('error', 'パスキーの追加には再認証が必要です。認証後にもう一度お試しください。');
            redirect('index.php?page=settings&reauth_step=auth&purpose=settings_change');
        }
        $cj = json_decode($_POST['credential_json'] ?? '{}', true);
        if (!is_array($cj)) $cj = [];
        $response = is_array($cj['response'] ?? null) ? $cj['response'] : [];
        $devName  = mb_substr(trim($_POST['device_name'] ?? 'デバイス'), 0, 100);
        $ok = false; $msg = 'パスキーデータが不正です。';
        // 現在のパスワード確認
        if (!Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''))) {
            $msg = pwFailMessage();
        } else {
            $challenge = Security::peekChallenge('pk_register');
            if ($challenge === null) {
                $msg = 'ページの有効期限が切れました。再読み込みしてください。';
            } else {
                Security::clearChallenge('pk_register'); // 一度だけ使用
                $res = WebAuthn::parseRegistrationCredential(
                    jsonStr($response['clientDataJSON'] ?? ''),
                    jsonStr($response['publicKey'] ?? ($response['attestationObject'] ?? '')),
                    $challenge
                );
                if (!$res['ok']) {
                    $msg = 'パスキー登録に失敗しました: '.($res['error'] ?: '検証に失敗しました');
                } else {
                    $credId = $res['credId'] !== '' ? $res['credId']
                            : (trim(jsonStr($cj['rawId'] ?? '')) ?: '');
                    if ($credId === '') {
                        $msg = 'クレデンシャルIDが取得できませんでした。';
                    } elseif ((new TwoFAModel())->findByCredentialAny($credId, jsonStr($cj['rawId'] ?? ''), $uid) !== null) {
                        $msg = 'このパスキーは既に登録されています。';
                    } else {
                        $ok = (new TwoFAModel())->savePasskey($uid, $credId, (string)$res['pem'], (int)$res['signCount'], $devName);
                        if ($ok) {
                            Audit::log('passkey_registered', $uid);
                            Security::consumeReauth('settings_change'); // 再認証を使った登録は1回で消費
                        }
                        $msg = $ok ? 'パスキーを登録しました。' : '登録に失敗しました。';
                    }
                }
            }
        }
        setFlash($ok?'success':'error', $msg);
        redirect('index.php?page=settings');
    }
    // 信頼済みデバイスは「2FAを免除する権限」の付与なので、パスワードに加えて直近の再認証(TOTP/パスキー)を必須にする
    if ($action === 'register_trusted_device') {
        $devName = mb_substr(trim($_POST['trusted_device_name'] ?? ''), 0, 100);
        $tfx = null; $tfxBroken = false;
        try { $tfx = (new TwoFAModel())->getTOTP($uid); } catch (Throwable $e) { $tfxBroken = true; }
        $hasAny2fa = ($tfx && $tfx['enabled']) || $tfxBroken || (new TwoFAModel())->hasPasskey($uid);
        if (!$hasAny2fa) {
            setFlash('error', '信頼済みデバイスは2段階認証（TOTPまたはパスキー）を有効にしてから登録できます。');
            redirect('index.php?page=settings');
        }
        if (!Security::reauthValid('settings_change')) {
            unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data']);
            setFlash('error', 'この操作には再認証が必要です。認証後に、もう一度「このデバイスを登録」を押してください。');
            redirect('index.php?page=settings&reauth_step=auth&purpose=settings_change');
        }
        $pwFail  = !Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''));
        if ($pwFail)            setFlash('error', pwFailMessage());
        elseif ($devName === '') setFlash('error', 'デバイス名を入力してください。');
        else {
            Security::consumeReauth('settings_change');
            $ok = Auth::registerTrustedDevice($uid, $devName);
            setFlash($ok ? 'success' : 'error', $ok ? '信頼済みデバイスを登録しました。' : '信頼済みデバイスの登録に失敗しました。');
        }
        redirect('index.php?page=settings');
    }
    if ($action === 'save_trusted_device_enabled') {
        $want = !empty($_POST['trusted_device_enabled']);
        if ($want && !Security::reauthValid('settings_change')) {
            unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data']);
            setFlash('error', 'この操作には再認証が必要です。認証後に、もう一度保存してください。');
            redirect('index.php?page=settings&reauth_step=auth&purpose=settings_change');
        }
        if (!Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''))) {
            setFlash('error', pwFailMessage());
        } else {
            if ($want) Security::consumeReauth('settings_change');
            if ((new TwoFAModel())->setTrustedDeviceEnabled($uid, $want)) {
                if (!$want) {
                    // 機能を無効化したら登録済みデバイスも失効させる（再有功化で旧権限が復活しないように）
                    try { Database::getInstance()->prepare('DELETE FROM user_trusted_devices WHERE user_id=?')->execute([$uid]); }
                    catch (Throwable $e) { appLog('error', 'trusted device disable revoke: ' . get_class($e)); }
                    Auth::clearTrustedDeviceCookie();
                }
                Audit::log($want ? 'trusted_device_enabled' : 'trusted_device_disabled', $uid, $want ? '' : 'devices revoked');
                setFlash('success','信頼済みデバイス設定を保存しました。');
            } else {
                setFlash('error','信頼済みデバイス設定の保存に失敗しました。');
            }
        }
        redirect('index.php?page=settings');
    }
    if ($action === 'delete_trusted_device') {
        if (!Security::reauthValid('settings_change')) {
            unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data']);
            setFlash('error', 'この操作には再認証が必要です。認証後にもう一度お試しください。');
            redirect('index.php?page=settings&reauth_step=auth&purpose=settings_change');
        }
        $ok = (new TrustedDeviceModel())->deleteById((int)($_POST['trusted_device_id'] ?? 0), $uid);
        if ($ok) {
            Security::consumeReauth('settings_change');
            Audit::log('trusted_device_deleted', $uid);
        }
        setFlash($ok ? 'success' : 'error', $ok ? '信頼済みデバイスを削除しました。' : '信頼済みデバイスの削除に失敗しました。');
        redirect('index.php?page=settings');
    }

    // ================================================
    // 共通再認証フロー
    // reauth_purpose: Security::PURPOSES のみ許可
    // ================================================
    if ($action === 'reauth_select') {
        $purpose = $_POST['reauth_purpose'] ?? '';
        if (!in_array($purpose, Security::PURPOSES, true)) {
            setFlash('error', '不正な認証要求です。');
            redirect('index.php?page=settings');
        }
        $_SESSION['reauth_purpose']              = $purpose;
        $_SESSION['reauth_method']               = ($_POST['reauth_method'] ?? 'totp') === 'passkey' ? 'passkey' : 'totp';
        $_SESSION['reauth_extra']                = (string)($_POST['reauth_extra'] ?? '');
        $_SESSION['reauth_export_wallet_id']     = (int)($_POST['export_wallet_id']  ?? 0);
        $_SESSION['reauth_export_period_from']   = trim((string)($_POST['export_period_from'] ?? ''));
        $_SESSION['reauth_export_period_to']     = trim((string)($_POST['export_period_to'] ?? ''));
        redirect('index.php?page=settings&reauth_step=auth&purpose='.urlencode($purpose));
    }

    // Step2-A: TOTPコードまたはバックアップコードの検証
    if ($action === 'reauth_totp_verify') {
        $rl = Security::rate('reauth', 'user:'.$uid);
        $purpose = trim((string)($_POST['reauth_purpose'] ?? ''));
        if ($purpose === '') $purpose = (string)($_SESSION['reauth_purpose'] ?? '');
        self_bind_reauth_params();
        $backUrl  = ($purpose === 'delete_wallet')
            ? 'index.php?page=wallets'
            : 'index.php?page=settings&reauth_step=auth&purpose='.urlencode($purpose);
        $fail = static function() use ($backUrl) {
            setFlash('error', 'コードが正しくありません。使用済みのコードは再利用できません。次のコードをお試しください。');
            redirect($backUrl);
        };
        if ($rl->isBlocked()) {
            setFlash('error', '試行回数が多すぎます。しばらく経ってから再度お試しください。');
            redirect($backUrl);
        }
        if (!in_array($purpose, Security::PURPOSES, true)) { $rl->recordFailure(); $fail(); }
        $_SESSION['reauth_purpose'] = $purpose; // 検証成功までの確定purpose
        if (!Auth::verifyReauth(trim((string)($_POST['code'] ?? '')))) {
            $rl->recordFailure();
            $fail();
        }
        $rl->recordSuccess();
        doReauthSuccess($uid, $purpose);
    }

    // Step2-B: パスキー認証（サーバ側で実署名検証）
    if ($action === 'reauth_passkey_verify') {
        $rl = Security::rate('reauth', 'user:'.$uid);
        $purpose = trim((string)($_POST['reauth_purpose'] ?? ''));
        if ($purpose === '') $purpose = (string)($_SESSION['reauth_purpose'] ?? '');
        self_bind_reauth_params();
        $backUrl  = ($purpose === 'delete_wallet')
            ? 'index.php?page=wallets'
            : 'index.php?page=settings&reauth_step=auth&purpose='.urlencode($purpose);
        $fail = static function(string $msg) use ($backUrl) {
            setFlash('error', $msg);
            redirect($backUrl);
        };
        if ($rl->isBlocked()) {
            setFlash('error', '試行回数が多すぎます。しばらく経ってから再度お試しください。');
            redirect($backUrl);
        }
        if (!in_array($purpose, Security::PURPOSES, true)) { $rl->recordFailure(); $fail('不正な認証要求です。'); }
        $_SESSION['reauth_purpose'] = $purpose; // 検証成功までの確定purpose
        $cj = json_decode($_POST['credential_json'] ?? '{}', true);
        if (!is_array($cj)) $cj = [];
        $response = is_array($cj['response'] ?? null) ? $cj['response'] : [];
        $credId = trim(jsonStr($cj['id'] ?? ''));
        $rawId  = trim(jsonStr($cj['rawId'] ?? ''));
        $pk     = (new TwoFAModel())->findByCredentialAny($credId, $rawId, $uid);
        $challenge = Security::peekChallenge('reauth');
        if ($challenge === null) {
            $rl->recordFailure();
            $fail('ページの有効期限が切れました。再度認証してください。');
        }
        if (!$pk || (int)$pk['user_id'] !== $uid) { $rl->recordFailure(); Security::clearChallenge('reauth'); $fail('パスキーが一致しません。'); }
        $res = WebAuthn::verifyAssertion((string)$pk['public_key'], (int)($pk['sign_count'] ?? 0), $challenge,
            jsonStr($response['clientDataJSON'] ?? ''),
            jsonStr($response['authenticatorData'] ?? ''),
            jsonStr($response['signature'] ?? ''));
        Security::clearChallenge('reauth'); // 使い捨て
        if (!$res['ok']) {
            $rl->recordFailure();
            $fail($res['error'] ?: 'パスキー認証に失敗しました。');
        }
        if (!empty($res['signCountWarning'])) Audit::log('passkey_sign_count_regression', $uid);
        (new TwoFAModel())->updateSignCount((string)$pk['credential_id'], (int)$res['signCount'], $uid);
        $rl->recordSuccess();
        doReauthSuccess($uid, $purpose);
    }

    // バックアップZIPダウンロード（再認証後・5分TTL。PW.txtとZIPのどちらを先に取得してもよい）
    if ($action === 'backup_download') {
        if (!Security::reauthValid('backup_full')) {
            setFlash('error','認証の有効期限が切れました。再度認証してください。');
            redirect('index.php?page=settings');
        }
        $bpw = Auth::backupPassword();
        if ($bpw === '') { setFlash('error','セッションが無効または期限切れです。再度認証してください。'); redirect('index.php?page=settings'); }
        Audit::log('backup_zip_download', $uid);
        outputPasswordZip($uid, (string)($_SESSION['username'] ?? 'user'), $bpw); // exit
    }
    if ($action === 'backup_pw_download') {
        if (!Security::reauthValid('backup_full')) {
            setFlash('error','認証の有効期限が切れました。再度認証してください。');
            redirect('index.php?page=settings');
        }
        $bpw  = Auth::backupPassword();
        if ($bpw === '') { setFlash('error','セッションが無効または期限切れです。'); redirect('index.php?page=settings'); }
        $safeUser = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($_SESSION['username'] ?? 'user'));
        if ($safeUser === '') $safeUser = 'user';
        $fname = 'okodukai-'.date('YmdHis').'-'.$safeUser.'-pw.txt';
        Audit::log('backup_pw_download', $uid);
        Auth::releaseUserWriteLock($uid);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // 出力中に他タブを待たせない
        while (ob_get_level() > 0) @ob_end_clean();
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="'.$fname.'"');
        echo "お小遣い帳バックアップパスワード\nユーザー: ".h($safeUser)."\n生成日時: ".date('Y/m/d H:i:s')."\n\nパスワード: $bpw\n";
        exit;
    }

    // 家計簿データ削除の最終確認（再認証必須・削除処理はトランザクション化済み）
    if ($action === 'delete_all_confirmed') {
        if (($_POST['confirm_text'] ?? '') !== 'DELETE') {
            setFlash('error', '"DELETE"と入力してください。');
            redirect('index.php?page=settings&reauth_done=delete_all');
        }
        if (!Security::consumeReauth('delete_all')) {
            setFlash('error', '認証の有効期限が切れました。再度認証してください。');
            redirect('index.php?page=settings');
        }
        try {
            (new DataModel())->deleteAllData($uid);
            setFlash('success', '家計簿データを削除しました。');
        } catch (Throwable $e) {
            appLog('error', 'delete_all: ' . get_class($e));
            setFlash('error', '削除中にエラーが発生しました。');
        }
        redirect('index.php?page=settings');
    }

    // パスワード変更（再認証 + 現在パスワード必須）
    if ($action === 'change_password') {
        $newPw  = (string)($_POST['new_password'] ?? '');
        $newPw2 = (string)($_POST['new_password_confirm'] ?? '');
        if ($newPw !== $newPw2) {
            setFlash('error', '確認用パスワードが一致しません。');
            redirect('index.php?page=settings&reauth_done=password_change');
        }
        $curPw = (string)($_POST['current_password'] ?? '');
        if ($curPw === '') {
            setFlash('error', '現在のパスワードを入力してください。');
            redirect('index.php?page=settings&reauth_done=password_change');
        }
        // パスワード検証のオラクルにしないため、現在パスワードの検証より先に再認証を消費する
        if (!Security::consumeReauth('password_change')) {
            setFlash('error', '認証の有効期限が切れました。再度認証してください。');
            redirect('index.php?page=settings');
        }
        $res = Auth::changePasswordWithReencrypt($uid, $curPw, $newPw); // 内部で verifyPassword（レート制限つき）
        setFlash($res['success'] ? 'success' : 'error', $res['message']);
        redirect('index.php?page=settings');
    }

    // インポート: アップロード済み一時ファイルのキャンセル（平文CSVを即時削除）
    if ($action === 'cancel_import') {
        $tmp = $_SESSION['import_tmp_path'] ?? '';
        if (is_string($tmp) && $tmp !== '' && is_file($tmp)) @unlink($tmp);
        unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
        setFlash('success', 'インポートをキャンセルしました。');
        redirect('index.php?page=settings');
    }

    // インポート（認証後に実行）
    if ($action === 'import_csv') {
        $tmpPath   = (string)($_SESSION['import_tmp_path'] ?? '');
        $uploadedAt = (int)($_SESSION['import_uploaded_at'] ?? 0);
        if ($tmpPath && is_file($tmpPath) && (time() - $uploadedAt) <= 600) {
            $rows = parseCsvFile($tmpPath);
            @unlink($tmpPath);
            if ($rows === 'too_many') {
                unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
                setFlash('error', 'CSVの行数が多すぎます（最大 '.DataModel::MAX_IMPORT_ROWS.' 行）。分割して取り込んでください。');
                redirect('index.php?page=settings');
            }
            unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
            if (is_array($rows)) {
                try {
                    $r = (new DataModel())->importTransactions($uid, $rows);
                    Audit::log('csv_import', $uid, "ok={$r['ok']} err={$r['err']}");
                    setFlash('success', "インポート完了: {$r['ok']}件成功、{$r['err']}件スキップ");
                } catch (Throwable $e) {
                    appLog('error', 'import_csv: ' . get_class($e));
                    setFlash('error', 'インポート中にエラーが発生しました。');
                }
            } else {
                setFlash('error', 'CSVの読み込みに失敗しました（ヘッダ行を確認してください）。');
            }
        } else {
            if ($tmpPath !== '' && is_file($tmpPath)) @unlink($tmpPath);
            unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
            setFlash('error', 'インポートファイルが見つからないか有効期限が切れています。再度アップロードしてください。');
        }
        redirect('index.php?page=settings');
    }

    // インポート: ファイルアップロード（事前に再認証済みであること）
    if ($action === 'import_upload') {
        $file = $_FILES['csv_file'] ?? null;
        $ok = false;
        if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
            && !empty($file['tmp_name']) && is_uploaded_file($file['tmp_name'])
            && ($file['size'] ?? 0) > 0 && ($file['size'] ?? 0) <= 5 * 1024 * 1024
            && strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION)) === 'csv') {
            // ファイル形式を確認してから再認証を消費する（無効なファイルで認証を無駄にしない）
            if (!Security::reauthValid('import')) {
                setFlash('error','認証の有効期限が切れました。再度認証してください。');
                redirect('index.php?page=settings');
            }
            // 古い一時ファイルが残っていれば先に消す
            $old = $_SESSION['import_tmp_path'] ?? '';
            if ($old && is_file($old)) @unlink($old);
            unset($_SESSION['import_tmp_path'], $_SESSION['import_uploaded_at'], $_SESSION['import_tmp_name']);
            $dest = sys_get_temp_dir().'/kakeibo_import_'.$uid.'_'.bin2hex(random_bytes(16)).'.csv';
            if (move_uploaded_file($file['tmp_name'], $dest)) {
                @chmod($dest, 0600);
                if (!Security::consumeReauth('import')) {
                    @unlink($dest); // 消費できなかった場合は保存しない
                    setFlash('error','認証の有効期限が切れました。再度認証してください。');
                    redirect('index.php?page=settings');
                }
                $_SESSION['import_tmp_path']    = $dest;
                $_SESSION['import_uploaded_at'] = time();
                $_SESSION['import_tmp_name']    = mb_substr(pathinfo((string)$file['name'], PATHINFO_FILENAME), 0, 64);
                redirect('index.php?page=settings&reauth_done=import');
            } else {
                setFlash('error', 'ファイルのアップロードに失敗しました。');
            }
        } else {
            setFlash('error', 'CSVファイル（5MBまで）を選択してください。');
        }
        redirect('index.php?page=settings');
    }
}

/* ========== 再認証成功処理 ========== */
function doReauthSuccess(int $uid, string $purpose): never {
    Security::grantReauth($purpose);
    unset($_SESSION['reauth_purpose'], $_SESSION['reauth_method']); // 使い切り

    switch ($purpose) {
        case 'backup_full':
            if (!Auth::setBackupPassword(bin2hex(random_bytes(20)))) { // 160bit
                setFlash('error', 'バックアップの準備に失敗しました。再度認証してください。');
                redirect('index.php?page=settings');
            }
            redirect('index.php?page=settings&reauth_done=backup');

        case 'backup_wallet':
            $wid  = (int)($_SESSION['reauth_export_wallet_id'] ?? 0);
            $rows = (new TransactionModel())->getByWallet($uid, $wid);
            $w    = (new WalletModel())->findById($wid, $uid);
            $safeName = preg_replace('/[^\w\-]/', '_', (string)($w['name'] ?? 'unknown'));
            $fname = 'wallet_'.$safeName.'_'.date('Ymd');
            unset($_SESSION['reauth_purpose']);
            Audit::log('csv_export', $uid, 'wallet#'.$wid);
            Auth::releaseUserWriteLock($uid);
            outputTransactionsCsv($rows, $fname);

        case 'backup_period':
            $validPeriod = static function (string $d): ?string {
                $d = str_replace('/', '-', trim($d));
                if ($d === '') return '';
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
                [$y, $m, $day] = array_map('intval', explode('-', $d));
                return checkdate($m, $day, $y) ? $d : null;
            };
            $from = $validPeriod((string)($_SESSION['reauth_export_period_from'] ?? ''));
            $to   = $validPeriod((string)($_SESSION['reauth_export_period_to'] ?? ''));
            if ($from === null || $to === null) {
                setFlash('error', '期間の日付が正しくありません。');
                redirect('index.php?page=settings');
            }
            if ($from !== '' && $to !== '' && $from > $to) { [$from, $to] = [$to, $from]; }
            $rows  = (new TransactionModel())->getAll($uid, $from ?: null, $to ?: null);
            $fname = 'period_'.date('Ymd');
            unset($_SESSION['reauth_purpose']);
            Audit::log('csv_export', $uid, 'period');
            Auth::releaseUserWriteLock($uid);
            outputTransactionsCsv($rows, $fname);

        case 'import':
            redirect('index.php?page=settings&reauth_done=import');

        case 'delete_wallet':
            $wid = (int)($_SESSION['reauth_extra'] ?? 0);
            $_SESSION['pending_wallet_delete'] = $wid;
            redirect('index.php?page=wallets&confirm_delete='.$wid);

        case 'delete_all':
            redirect('index.php?page=settings&reauth_done=delete_all');

        case 'password_change':
            redirect('index.php?page=settings&reauth_done=password_change');

        case 'settings_change':
            // 再認証後、保留中の設定変更 intent を settings ページで確認パネルとして表示する
            redirect('index.php?page=settings&reauth_done=settings_change');

        default:
            redirect('index.php?page=settings');
    }
}

/* reauth_verify POSTのexportパラメータをセッションへ固定化（TOTP/パスキー兼用） */
function self_bind_reauth_params(): void {
    // purpose 以外の付帯パラメータを（有れば）上書き保存する
    if (isset($_POST['reauth_extra'])) {
        $_SESSION['reauth_extra'] = trim((string)$_POST['reauth_extra']);
    }
    if (isset($_POST['export_wallet_id'])) {
        $_SESSION['reauth_export_wallet_id'] = (int)$_POST['export_wallet_id'];
    }
    if (isset($_POST['export_period_from'])) {
        $_SESSION['reauth_export_period_from'] = trim((string)$_POST['export_period_from']);
    }
    if (isset($_POST['export_period_to'])) {
        $_SESSION['reauth_export_period_to'] = trim((string)$_POST['export_period_to']);
    }
}

/* ========== ヘルパー ========== */
function outputPasswordZip(int $uid, string $username, string $pw): void {
    $data = (new DataModel())->exportAll($uid);
    $ts   = date('YmdHis');
    $tmp  = sys_get_temp_dir().'/kakeibo_'.$uid.'_'.$ts.'_'.bin2hex(random_bytes(8));
    if (!mkdir($tmp, 0700)) {
        appLog('error', 'バックアップ一時ディレクトリの作成に失敗しました。');
        renderHttpErrorPage(500);
    }
    $cleanup = static function () use ($tmp): void {
        foreach ((array)glob($tmp.'/*') as $__f) @unlink($__f);
        @rmdir($tmp);
    };
    // 途中で致命的エラーが起きても平文CSV・ZIPを残さない
    register_shutdown_function($cleanup);
    $zipFile = $tmp.'/backup.zip';
    try {
        writeCsv($tmp.'/wallets.csv', ['id','type','name','gift_number','is_active'],
            array_map(fn($w)=>[$w['id'],$w['type'],$w['name'],$w['gift_number']??'',$w['is_active']], $data['wallets']));
        writeCsv($tmp.'/categories.csv', ['id','type','name'],
            array_map(fn($c)=>[$c['id'],$c['type'],$c['name']], $data['categories']));
        writeCsv($tmp.'/transactions.csv', ['date','type','amount','wallet','category','description','notes'],
            array_map(fn($r)=>[$r['t_date'],$r['type'],$r['amount'],$r['wallet_name'],$r['cat_name'],$r['description'],$r['notes']], $data['transactions']));
        // ZIPも 0700 の作業ディレクトリ内に作り、平文ZIPが外部に露出する瞬間を作らない
        // AES-256暗号化ZIP（ZipArchive）。パスワードをコマンドライン引数に出さない。
        // 旧ZipCrypto方式は既知平文攻撃に弱いため使わない。AES-256が使えない環境では作成を拒否する（平文/弱い暗号へはフォールバックしない）
        $zipOk = false;
        if (class_exists('ZipArchive') && defined('ZipArchive::EM_AES_256')) {
            $zip = new ZipArchive();
            if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::EXCL) === true) {
                $zipOk = (bool)$zip->setPassword($pw);
                foreach (['wallets.csv','categories.csv','transactions.csv'] as $name) {
                    if (!$zipOk) break;
                    if (!$zip->addFile($tmp.'/'.$name, $name)) { $zipOk = false; break; }
                    // 暗号化の適用に失敗したまま close すると「平文ZIP」ができてしまうため、必ず戻り値を確認する
                    if (!$zip->setEncryptionName($name, ZipArchive::EM_AES_256)) { $zipOk = false; break; }
                }
                $closed = $zip->close();
                $zipOk = $zipOk && $closed;
            }
        }
        if (!$zipOk || !file_exists($zipFile)) {
            $cleanup();
            appLog('error', 'AES-256 ZIPの作成に失敗しました（PHP zip拡張/libzip 1.2以上が必要）。弱い暗号・平文へのフォールバックは行いません。');
            setFlash('error', 'サーバの環境でAES-256暗号化ZIPを作成できませんでした。管理者に連絡してください。');
            redirect('index.php?page=settings');
        }
        @chmod($zipFile, 0600);
    } catch (Throwable $e) {
        $cleanup();
        throw $e;
    }
    $safeUser = preg_replace('/[^A-Za-z0-9_\-]/', '', $username);
    if ($safeUser === '') $safeUser = 'user';
    // ダウンロード全量をメモリ上の出力バッファに載せない（大量データのOOM防止）
    // データ読取り・ZIP作成は完了したので、ストリーミング中に他タブの書込みを待たせない
    Auth::releaseUserWriteLock($uid);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // ストリーミング中に同一セッションの別タブを待たせない
    while (ob_get_level() > 0) @ob_end_clean();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="okodukai-'.$ts.'-'.$safeUser.'-backup.zip"');
    readfile($zipFile);
    $cleanup();
    exit;
}

function writeCsv(string $path, array $headers, array $rows): void {
    $f = @fopen($path, 'w');
    if ($f === false) throw new RuntimeException('CSVの一時ファイルを作成できませんでした。');
    if (fputs($f, "\xEF\xBB\xBF") === false) { fclose($f); throw new RuntimeException('CSVの書込みに失敗しました。'); }
    // escape は既定値依存だと PHP 8.4 で非推奨。既存エクスポートと同じ挙動になるよう明示する
    if (fputcsv($f, $headers, ',', '"', '\\') === false) { fclose($f); throw new RuntimeException('CSVの書込みに失敗しました。'); }
    foreach ($rows as $r) {
        if (fputcsv($f, array_map('sanitizeCsvCell', $r), ',', '"', '\\') === false) {
            fclose($f);
            throw new RuntimeException('CSVの書込みに失敗しました。');
        }
    }
    if (!fclose($f)) throw new RuntimeException('CSVの書込みに失敗しました。');
}

function outputTransactionsCsv(array $rows, string $fname): void {
    // ダウンロード全量をメモリ上の出力バッファに載せない（大量データのOOM防止）
    while (ob_get_level() > 0) @ob_end_clean();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // 出力中に同一セッションの別タブを待たせない
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.preg_replace('/[^\w\-]/','_',$fname).'.csv"');
    $o = fopen('php://output','w');
    if ($o === false) { appLog('error', 'CSV output stream could not be opened'); exit; }
    $writeFailed = false;
    if (fputs($o, "\xEF\xBB\xBF") === false
        || fputcsv($o, ['date','type','amount','wallet','category','description','notes'], ',', '"', '\\') === false) {
        $writeFailed = true;
    }
    if (!$writeFailed) {
        foreach ($rows as $r) {
            if (fputcsv($o, array_map('sanitizeCsvCell', [$r['t_date'],$r['type'],$r['amount'],$r['wallet_name'],$r['cat_name'],$r['description'],$r['notes']]), ',', '"', '\\') === false) {
                $writeFailed = true;
                break;
            }
        }
    }
    if (!fclose($o) || $writeFailed) appLog('error', 'CSV export was incomplete');
    exit;
}

function sanitizeCsvCell(mixed $value): string {
    $v = (string)$value;
    // 先頭に空白や既存の ' があっても数式として解釈され得るため、その場合も無害化する
    if ($v !== '' && preg_match("/^'*\\s*[=+\\-@]/", $v)) return "'".$v;
    return $v;
}

function parseCsvFile(string $file): array|string|false {
    $h = @fopen($file,'r'); if (!$h) return false;
    $bom = fread($h,3); if ($bom !== "\xEF\xBB\xBF") rewind($h);
    $rows=[]; $headers=null;
    // escape は既定値依存だと PHP 8.4 で非推奨。旧エクスポート（既定のバックスラッシュ）と互換の値を明示する
    while (($row=fgetcsv($h, null, ',', '"', '\\'))!==false) {
        if (!$headers){
            $headers = array_map(fn($c)=>trim((string)$c), $row);
            // ヘッダ検査: date / t_date / 日付 のいずれかが必須
            if (!in_array('date', $headers, true) && !in_array('t_date', $headers, true) && !in_array('日付', $headers, true)) {
                fclose($h);
                return false;
            }
            continue;
        }
        if (count($row)<count($headers)) {
            $row = array_pad($row, count($headers), '');
        }
        if (count($row)>count($headers)) {
            $row = array_slice($row, 0, count($headers));
        }
        $rows[]=array_combine($headers, $row);
        if (count($rows) > DataModel::MAX_IMPORT_ROWS) { fclose($h); return 'too_many'; }
    }
    fclose($h); return $headers === null ? false : $rows;
}

/* ========== ページルーティング ========== */
// 状態に応じたガードは、layout.php が出力を始める「前」に行う（出力後は redirect() できない）
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($page === 'login_migrate') {
        if (Auth::check()) redirect('index.php?page=dashboard');
        if (!Auth::isPendingMigration()) redirect('index.php?page=login');
    }
    if (in_array($page, ['login', 'register'], true) && Auth::check()) redirect('index.php?page=dashboard');
}
$pageFile = __DIR__.'/pages/'.preg_replace('/[^a-z_]/','', $page).'.php';
if (!file_exists($pageFile)) renderHttpErrorPage(404);
// ページ側の $pageTitle は head 描画後に実行されるため、ここで先に確定させる
$__pageTitles = [
    'dashboard'     => 'ダッシュボード',
    'transactions'  => '収支明細',
    'wallets'       => 'ウォレット管理',
    'wallet_detail' => 'ウォレット残高推移',
    'categories'    => 'カテゴリ管理',
    'settings'      => '設定',
    'login'         => 'ログイン',
    'register'      => '新規登録',
    'login_migrate' => 'データ移行中',
];
$pageTitle = $__pageTitles[$page] ?? '';
unset($__pageTitles);
require_once __DIR__.'/pages/layout.php';
