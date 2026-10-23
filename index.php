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

/** パスワード検証失敗時のメッセージ（レート制限中は別メッセージ） */
function pwFailMessage(): string {
    return Auth::$lastVerifyBlocked
        ? '試行回数が多すぎます。しばらく経ってから再度お試しください。'
        : '現在のパスワードが正しくありません。';
}

$page     = (string)($_GET['page'] ?? 'dashboard');
$isPublic = in_array($page, ['login','register','login_migrate'], true);

if (!$isPublic) Auth::requireLogin();

/* ========== POST: 非認証ページ ========== */
if ($_SERVER['REQUEST_METHOD']==='POST' && $isPublic) {
    verifyCsrf();
    $auth = new Auth();

    if ($page === 'login') {
        $step = $_GET['step'] ?? 'login';

        // Step2: TOTP / バックアップコード
        if ($step==='2fa_totp' && Auth::isPending2FA()) {
            $rl = Security::rate('otp');
            if ($rl->isBlocked()) {
                $error = '試行回数が多すぎます。しばらく経ってから再度お試しください。（約'.$rl->retryAfter().'秒後）';
            } else {
                $code = trim($_POST['code'] ?? '');
                $uid2 = (int)($_SESSION['pending_uid'] ?? 0);
                $totp = (new TwoFAModel())->getTOTP($uid2);
                $c = strtoupper(preg_replace('/[\s-]/','', $code));
                $stepN = null;
                $ok = $totp
                    && (TOTP::verify((string)$totp['secret'], $c, $stepN) && Security::isNewOtpStep('login', (int)$stepN)
                        || (new TwoFAModel())->verifyBackupCode($uid2, $c));
                if ($ok) {
                    $rl->recordSuccess();
                    $next = Auth::afterSecondFactor();
                    if (!empty($next['done']))     redirect('index.php?page=dashboard');
                    if (!empty($next['need_mig'])) redirect('index.php?page=login_migrate');
                    redirect('index.php?page=login');
                } else {
                    Audit::log('2fa_fail', $uid2);
                    $rl->recordFailure();
                    $error = 'コードが正しくありません。';
                }
            }
        }
        // Step2: パスキー認証（サーバ側で署名検証）
        elseif ($step==='2fa_passkey' && Auth::isPending2FA()) {
            $rl = Security::rate('otp');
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
                $response = is_array($cj['response'] ?? null) ? $cj['response'] : [];
                $cdj = (string)($response['clientDataJSON'] ?? '');
                $ad  = (string)($response['authenticatorData'] ?? '');
                $sig = (string)($response['signature'] ?? '');
                $credId = trim((string)($cj['id'] ?? ''));
                $rawId  = trim((string)($cj['rawId'] ?? ''));
                $uid2   = (int)($_SESSION['pending_uid'] ?? 0);
                $pk     = (new TwoFAModel())->findByCredentialAny($credId, $rawId);
                if (!$pk || (int)($pk['user_id'] ?? 0) !== $uid2) {
                    $failMsg = 'パスキーが一致しません。';
                } else {
                    // challenge 一度だけ使用（成否に関わらず破棄）
                    $res = WebAuthn::verifyAssertion((string)$pk['public_key'], (int)($pk['sign_count'] ?? 0),
                        $challenge, $cdj, $ad, $sig);
                    Security::clearChallenge('login2fa');
                    $failMsg = $res['error'] !== '' ? $res['error'] : 'パスキー認証に失敗しました。';
                    if ($res['ok']) {
                        (new TwoFAModel())->updateSignCount((string)$pk['credential_id'], (int)$res['signCount']);
                        $rl->recordSuccess();
                        $next = Auth::afterSecondFactor();
                        if (!empty($next['done']))     redirect('index.php?page=dashboard');
                        if (!empty($next['need_mig'])) redirect('index.php?page=login_migrate');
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
            $rlu = Security::rate('pw_user', mb_strtolower($uname));  // ユーザー名単位（分散ブルートフォース対策）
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
        } else {
            $r = $auth->register(trim($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''));
            if ($r['success']) {
                $rl->recordSuccess();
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
        $mig = new MigrationGate();
        if ($step === 'mig_init')   jsonOut($mig->init());
        if ($step === 'mig_batch')  jsonOut($mig->batch());
        if ($step === 'mig_commit') jsonOut($mig->commit());
        jsonOut(['ok'=>false,'error'=>'unknown step'], 400);
    }
}

/* ========== POST: ログアウト / キャンセル（GET禁止） ========== */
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

/* ========== POST: 認証済みページ ========== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isPublic
    && !in_array($_POST['action'] ?? '', ['logout','cancel_wallet_delete'], true)) {
    verifyCsrf();
    $action = $_POST['action'] ?? '';
    $uid    = (int)$_SESSION['user_id'];

    /* ---------- バリデーションヘルパ ---------- */
    $validDate = static function(?string $d): ?string {
        $d = trim((string)$d);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
        [$y,$m,$day] = array_map('intval', explode('-', $d));
        return checkdate($m, $day, $y) ? $d : null;
    };
    $validAmount = static function($raw): ?int {
        $s = preg_replace('/[,\s¥]/u', '', (string)$raw);
        if (!preg_match('/^[1-9][0-9]{0,8}$/', $s)) return null;
        return (int)$s;
    };

    // ----- 取引 -----
    if ($action === 'add_transaction') {
        $amount = $validAmount($_POST['amount'] ?? '');
        $tDate  = $validDate($_POST['t_date'] ?? '');
        $type   = in_array($_POST['type'] ?? '', ['income','expense'], true) ? $_POST['type'] : '';
        $ok = $amount !== null && $tDate !== null && $type !== ''
            && (new TransactionModel())->create($uid, (int)$_POST['wallet_id'], (int)$_POST['category_id'],
                $amount, mb_substr(trim($_POST['description'] ?? ''), 0, 1000),
                mb_substr(trim($_POST['notes'] ?? ''), 0, 2000), $tDate, $type);
        setFlash($ok?'success':'error', $ok?'取引を追加しました。':'入力内容が正しくありません。');
        redirect('index.php?page=transactions&year='.(int)($_POST['year'] ?? date('Y')).'&month='.(int)($_POST['month'] ?? date('n')));
    }
    if ($action === 'edit_transaction') {
        $amount = $validAmount($_POST['amount'] ?? '');
        $tDate  = $validDate($_POST['t_date'] ?? '');
        $type   = in_array($_POST['type'] ?? '', ['income','expense'], true) ? $_POST['type']
                : (((new TransactionModel())->findById((int)$_POST['id'], $uid))['type'] ?? 'expense');
        $ok = $amount !== null && $tDate !== null
            && (new TransactionModel())->update((int)$_POST['id'], $uid, (int)$_POST['wallet_id'], (int)$_POST['category_id'],
                $amount, mb_substr(trim($_POST['description'] ?? ''), 0, 1000),
                mb_substr(trim($_POST['notes'] ?? ''), 0, 2000), $tDate, $type);
        setFlash($ok?'success':'error', $ok?'取引を更新しました。':'入力内容が正しくありません。');
        redirect('index.php?page=transactions&year='.(int)($_POST['year'] ?? date('Y')).'&month='.(int)($_POST['month'] ?? date('n')));
    }
    if ($action === 'delete_transaction') {
        $ok = (new TransactionModel())->delete((int)$_POST['id'], $uid);
        setFlash($ok?'success':'error', $ok?'取引を削除しました。':'削除に失敗しました。');
        redirect('index.php?page=transactions&year='.(int)($_POST['year'] ?? date('Y')).'&month='.(int)($_POST['month'] ?? date('n')));
    }

    // ----- ウォレット -----
    if ($action === 'add_wallet') {
        $wtype = in_array($_POST['type'] ?? '', ['cash','prepaid','gift'], true) ? $_POST['type'] : '';
        $name  = mb_substr(trim($_POST['name'] ?? ''), 0, 100);
        $ok    = $wtype !== ''
            && (new WalletModel())->create($uid, $wtype, $name,
                !empty($_POST['gift_number']) ? mb_substr(trim($_POST['gift_number']), 0, 100) : null);
        setFlash($ok?'success':'error', $ok?'ウォレットを追加しました。':'入力内容が正しくありません。');
        redirect('index.php?page=wallets');
    }
    if ($action === 'edit_wallet') {
        $ok = (new WalletModel())->update((int)$_POST['id'], $uid,
            mb_substr(trim($_POST['name'] ?? ''), 0, 100),
            !empty($_POST['gift_number']) ? mb_substr(trim($_POST['gift_number']), 0, 100) : null);
        setFlash($ok?'success':'error', $ok?'ウォレットを更新しました。':'更新に失敗しました。');
        redirect('index.php?page=wallets');
    }
    if ($action === 'toggle_wallet') {
        (new WalletModel())->setActive((int)$_POST['id'], $uid, !empty($_POST['is_active']));
        redirect('index.php?page=wallets');
    }
    // ウォレット削除最終確認（再認証で発行されたpending＋ウォレット名入力確認）
    if ($action === 'delete_wallet_confirmed') {
        $wid = (int)($_POST['wallet_id'] ?? 0);
        $pending = (int)($_SESSION['pending_wallet_delete'] ?? 0);
        if ($pending === 0 || $pending !== $wid || !Security::consumeReauth('delete_wallet')) {
            setFlash('error', '認証情報が無効または期限切れです。ウォレットの削除をやり直してください。');
            unset($_SESSION['pending_wallet_delete']);
        } else {
            $inputName = trim($_POST['confirm_text'] ?? '');
            $wdata = (new WalletModel())->findById($wid, $uid);
            $realName = (string)($wdata['name'] ?? '');
            if ($inputName !== '' && $realName !== '' && $inputName === $realName) {
                $ok = (new WalletModel())->delete($wid, $uid);
                if ($ok) Audit::log('wallet_deleted', $uid, "wallet#$wid");
                setFlash($ok ? 'success' : 'error', $ok ? 'ウォレットと関連取引を削除しました。' : '削除に失敗しました。');
            } else {
                setFlash('error', 'ウォレット名が一致しません。正確に入力してください。');
            }
            unset($_SESSION['pending_wallet_delete'], $_SESSION['reauth_ok'], $_SESSION['reauth_ok_time']);
        }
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
        $ok = $ctype !== '' && (new CategoryModel())->update((int)$_POST['id'],$uid,$name,$ctype);
        setFlash($ok?'success':'error',$ok?'カテゴリを更新しました。':'入力内容が正しくありません。');
        redirect('index.php?page=categories');
    }
    if ($action === 'delete_category') { $ok=(new CategoryModel())->delete((int)$_POST['id'],$uid); setFlash($ok?'success':'error',$ok?'カテゴリを削除しました。':'使用中のカテゴリは削除できません。'); redirect('index.php?page=categories'); }

    // ----- テーマ（AJAX対応：即時保存） -----
    if ($action === 'save_theme') {
        $theme = in_array($_POST['theme']??'', ['dark','light','system']) ? $_POST['theme'] : 'system';
        try {
            Database::getInstance()->prepare(
                'INSERT INTO user_settings (user_id,theme) VALUES (?,?) ON DUPLICATE KEY UPDATE theme=?'
            )->execute([$uid, $theme, $theme]);
        } catch (Exception $e) {}
        $_SESSION['theme'] = $theme;
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            jsonOut(['ok' => true, 'theme' => $theme]);
        }
        redirect('index.php?page=settings');
    }

    // ----- 2FA TOTP -----
    // 新規セット: 2FA無効時は現在パスワード、有効時は再認証(settings_change)が必要
    if ($action === 'setup_totp') {
        $tfm   = new TwoFAModel();
        $cur   = $tfm->getTOTP($uid);
        $has2fa = $cur && $cur['enabled'];
        if ($has2fa) {
            if (!Security::consumeReauth('settings_change')) {
                // 再認証後に自動でこの操作を完了させるためのintent
                $_SESSION['settings_intent'] = 'setup_totp';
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
        Vault::put('totp_setup', TOTP::generateSecret());
        $_SESSION['totp_setup_at'] = time();
        unset($_SESSION['settings_intent']);
        redirect('index.php?page=settings&totp=setup');
    }
    if ($action === 'verify_totp') {
        $rl = Security::rate('otp');
        if ($rl->isBlocked()) {
            setFlash('error', '試行回数が多すぎます。しばらく経ってから再度お試しください。');
            redirect('index.php?page=settings');
        }
        $secret = Auth::totpSetupSecret();
        $code   = trim((string)($_POST['code'] ?? ''));
        $step   = null;
        if ($secret !== '' && TOTP::verify($secret, $code, $step) && Security::isNewOtpStep('settings', (int)$step)) {
            $rl->recordSuccess();
            $tfm = new TwoFAModel();
            $tfm->saveTOTP($uid, $secret);
            $codes = $tfm->enableTOTP($uid);
            Auth::clearTotpSetup();
            $_SESSION['totp_backup_codes'] = $codes;
            redirect('index.php?page=settings&totp=backup');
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
            setFlash('error', 'この操作には再認証が必要です。認証ダイアログを開きます。');
            redirect('index.php?page=settings&reauth_step=auth&purpose=settings_change');
        }
        (new TwoFAModel())->disableTOTP($uid);
        unset($_SESSION['settings_intent']);
        setFlash('success','2段階認証を無効にしました。');
        redirect('index.php?page=settings');
    }

    // ----- パスキー設定 -----
    if ($action === 'delete_passkey') {
        if (!Security::consumeReauth('settings_change')) {
            $_SESSION['settings_intent']        = 'delete_passkey';
            $_SESSION['settings_intent_data']   = (int)($_POST['passkey_id'] ?? 0);
            setFlash('error', 'この操作には再認証が必要です。認証ダイアログを開きます。');
            redirect('index.php?page=settings&reauth_step=auth&purpose=settings_change');
        }
        unset($_SESSION['settings_intent'], $_SESSION['settings_intent_data']);
        $ok=(new TwoFAModel())->deletePasskey((int)$_POST['passkey_id'],$uid);
        setFlash($ok?'success':'error',$ok?'パスキーを削除しました。':'削除に失敗しました。');
        redirect('index.php?page=settings');
    }
    // パスキー登録（サーバ側で実検証 + 現在のパスワード確認）
    if ($action === 'passkey_register_complete') {
        $cj = json_decode($_POST['credential_json'] ?? '{}', true);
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
                    (string)($response['clientDataJSON'] ?? ''),
                    (string)($response['publicKey'] ?? ($response['attestationObject'] ?? '')),
                    $challenge
                );
                if (!$res['ok']) {
                    $msg = 'パスキー登録に失敗しました: '.($res['error'] ?: '検証に失敗しました');
                } else {
                    $credId = $res['credId'] !== '' ? $res['credId']
                            : (trim((string)($cj['rawId'] ?? '')) ?: '');
                    if ($credId === '') {
                        $msg = 'クレデンシャルIDが取得できませんでした。';
                    } elseif ((new TwoFAModel())->findByCredentialAny($credId, $credId) !== null) {
                        $msg = 'このパスキーは既に登録されています。';
                    } else {
                        $ok = (new TwoFAModel())->savePasskey($uid, $credId, (string)$res['pem'], (int)$res['signCount'], $devName);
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
        $tfx = (new TwoFAModel())->getTOTP($uid);
        if (!$tfx || !$tfx['enabled']) {
            setFlash('error', '信頼済みデバイスは2段階認証を有効にしてから登録できます。');
            redirect('index.php?page=settings');
        }
        if (!Security::reauthValid('settings_change')) {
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
            setFlash('error', 'この操作には再認証が必要です。認証後に、もう一度保存してください。');
            redirect('index.php?page=settings&reauth_step=auth&purpose=settings_change');
        }
        if (!Auth::verifyPassword($uid, (string)($_POST['current_password'] ?? ''))) {
            setFlash('error', pwFailMessage());
        } else {
            if ($want) Security::consumeReauth('settings_change');
            Audit::log($want ? 'trusted_device_enabled' : 'trusted_device_disabled', $uid);
            (new TwoFAModel())->setTrustedDeviceEnabled($uid, $want);
            setFlash('success','信頼済みデバイス設定を保存しました。');
        }
        redirect('index.php?page=settings');
    }
    if ($action === 'delete_trusted_device') {
        $ok = (new TrustedDeviceModel())->deleteById((int)($_POST['trusted_device_id'] ?? 0), $uid);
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

    // Step2-A: TOTPコード検証（6桁のみ・バックアップコード不可）
    if ($action === 'reauth_totp_verify') {
        $rl = Security::rate('reauth');
        $purpose = trim((string)($_POST['reauth_purpose'] ?? ''));
        if ($purpose === '') $purpose = (string)($_SESSION['reauth_purpose'] ?? '');
        self_bind_reauth_params();
        $backUrl  = ($purpose === 'delete_wallet')
            ? 'index.php?page=wallets'
            : 'index.php?page=settings&reauth_step=auth&purpose='.urlencode($purpose);
        $fail = static function() use ($backUrl) {
            setFlash('error', 'コードが正しくありません。認証アプリの6桁のコードを入力してください。');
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
        $rl = Security::rate('reauth');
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
        $response = is_array($cj['response'] ?? null) ? $cj['response'] : [];
        $credId = trim((string)($cj['id'] ?? ''));
        $rawId  = trim((string)($cj['rawId'] ?? ''));
        $pk     = (new TwoFAModel())->findByCredentialAny($credId, $rawId);
        $challenge = Security::peekChallenge('reauth');
        if ($challenge === null) {
            $rl->recordFailure();
            $fail('ページの有効期限が切れました。再度認証してください。');
        }
        if (!$pk || (int)$pk['user_id'] !== $uid) { $rl->recordFailure(); Security::clearChallenge('reauth'); $fail('パスキーが一致しません。'); }
        $res = WebAuthn::verifyAssertion((string)$pk['public_key'], (int)($pk['sign_count'] ?? 0), $challenge,
            (string)($response['clientDataJSON'] ?? ''),
            (string)($response['authenticatorData'] ?? ''),
            (string)($response['signature'] ?? ''));
        Security::clearChallenge('reauth'); // 使い捨て
        if (!$res['ok']) {
            $rl->recordFailure();
            $fail($res['error'] ?: 'パスキー認証に失敗しました。');
        }
        (new TwoFAModel())->updateSignCount((string)$pk['credential_id'], (int)$res['signCount']);
        $rl->recordSuccess();
        doReauthSuccess($uid, $purpose);
    }

    // バックアップZIPダウンロード（再認証後・一度きり）
    if ($action === 'backup_download') {
        if (!Security::consumeReauth('backup_full')) {
            setFlash('error','認証の有効期限が切れました。再度認証してください。');
            redirect('index.php?page=settings');
        }
        $bpw = Auth::backupPassword();
        if ($bpw === '') { setFlash('error','セッションが無効または期限切れです。再度認証してください。'); redirect('index.php?page=settings'); }
        Auth::clearBackupPassword();
        Audit::log('backup_zip_download', $uid);
        outputPasswordZip($uid, (string)($_SESSION['username'] ?? 'user'), $bpw); // exit
    }
    if ($action === 'backup_pw_download') {
        if (!Security::consumeReauth('backup_full')) {
            setFlash('error','認証の有効期限が切れました。再度認証してください。');
            redirect('index.php?page=settings');
        }
        $bpw  = Auth::backupPassword();
        if ($bpw === '') { setFlash('error','セッションが無効または期限切れです。'); redirect('index.php?page=settings'); }
        Auth::clearBackupPassword();
        $safeUser = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($_SESSION['username'] ?? 'user'));
        if ($safeUser === '') $safeUser = 'user';
        $fname = 'okodukai-'.date('YmdHis').'-'.$safeUser.'-pw.txt';
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="'.$fname.'"');
        echo "お小遣い帳バックアップパスワード\nユーザー: ".h($safeUser)."\n生成日時: ".date('Y/m/d H:i:s')."\n\nパスワード: $bpw\n";
        exit;
    }

    // 全データ削除最終確認（再認証必須・削除処理はトランザクション化済み）
    if ($action === 'delete_all_confirmed') {
        if (!Security::consumeReauth('delete_all')) {
            setFlash('error', '認証の有効期限が切れました。再度認証してください。');
            redirect('index.php?page=settings');
        }
        if (($_POST['confirm_text'] ?? '') === 'DELETE') {
            try {
                (new DataModel())->deleteAllData($uid);
                setFlash('success', '全データを削除しました。');
            } catch (RuntimeException $e) {
                setFlash('error', '削除中にエラーが発生しました。');
            }
        } else {
            setFlash('error', '"DELETE"と入力してください。');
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
        if (!Security::consumeReauth('password_change')) {
            setFlash('error', '認証の有効期限が切れました。再度認証してください。');
            redirect('index.php?page=settings');
        }
        $res = Auth::changePasswordWithReencrypt($uid, $curPw, $newPw); // 内部で verifyPassword（レート制限つき）
        setFlash($res['success'] ? 'success' : 'error', $res['message']);
        redirect('index.php?page=settings');
    }

    // インポート（認証後に実行）
    if ($action === 'import_csv') {
        $tmpPath   = (string)($_SESSION['import_tmp_path'] ?? '');
        $uploadedAt = (int)($_SESSION['import_uploaded_at'] ?? 0);
        if ($tmpPath && file_exists($tmpPath) && (time() - $uploadedAt) <= 600) {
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
                    setFlash('success', "インポート完了: {$r['ok']}件成功、{$r['err']}件スキップ");
                } catch (RuntimeException $e) {
                    setFlash('error', 'インポート中にエラーが発生しました。');
                }
            } else {
                setFlash('error', 'CSVの読み込みに失敗しました（ヘッダ行を確認してください）。');
            }
        } else {
            setFlash('error', 'インポートファイルが見つからないか有効期限が切れています。再度アップロードしてください。');
        }
        redirect('index.php?page=settings');
    }

    // インポート: ファイルアップロード（事前に再認証済みであること）
    if ($action === 'import_upload') {
        if (!Security::consumeReauth('import')) {
            setFlash('error','認証の有効期限が切れました。再度認証してください。');
            redirect('index.php?page=settings');
        }
        $file = $_FILES['csv_file'] ?? null;
        $ok = false;
        if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
            && !empty($file['tmp_name']) && is_uploaded_file($file['tmp_name'])
            && ($file['size'] ?? 0) > 0 && ($file['size'] ?? 0) <= 5 * 1024 * 1024
            && strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION)) === 'csv') {
            // 古い一時ファイルが残っていれば先に消す
            $old = $_SESSION['import_tmp_path'] ?? '';
            if ($old && is_file($old)) @unlink($old);
            $dest = sys_get_temp_dir().'/kakeibo_import_'.$uid.'_'.bin2hex(random_bytes(16)).'.csv';
            if (move_uploaded_file($file['tmp_name'], $dest)) {
                @chmod($dest, 0600);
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
            Auth::setBackupPassword(bin2hex(random_bytes(20))); // 160bit
            redirect('index.php?page=settings&reauth_done=backup');

        case 'backup_wallet':
            $wid  = (int)($_SESSION['reauth_export_wallet_id'] ?? 0);
            $rows = (new TransactionModel())->getByWallet($uid, $wid);
            $w    = (new WalletModel())->findById($wid, $uid);
            $safeName = preg_replace('/[^\w\-]/', '_', (string)($w['name'] ?? 'unknown'));
            $fname = 'wallet_'.$safeName.'_'.date('Ymd');
            unset($_SESSION['reauth_purpose']);
            outputTransactionsCsv($rows, $fname);

        case 'backup_period':
            $from  = str_replace('/', '-', (string)($_SESSION['reauth_export_period_from'] ?? ''));
            $to    = str_replace('/', '-', (string)($_SESSION['reauth_export_period_to'] ?? ''));
            $rows  = (new TransactionModel())->getAll($uid, $from ?: null, $to ?: null);
            $fname = 'period_'.date('Ymd');
            unset($_SESSION['reauth_purpose']);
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
            // 再認証後、保留中の「設定変更intent」を settings ページで自動実行させる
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
    writeCsv($tmp.'/wallets.csv', ['id','type','name','gift_number','is_active'],
        array_map(fn($w)=>[$w['id'],$w['type'],$w['name'],$w['gift_number']??'',$w['is_active']], $data['wallets']));
    writeCsv($tmp.'/categories.csv', ['id','type','name'],
        array_map(fn($c)=>[$c['id'],$c['type'],$c['name']], $data['categories']));
    writeCsv($tmp.'/transactions.csv', ['date','type','amount','wallet','category','description','notes'],
        array_map(fn($r)=>[$r['t_date'],$r['type'],$r['amount'],$r['wallet_name'],$r['cat_name'],$r['description'],$r['notes']], $data['transactions']));
    $zipFile = $tmp.'.zip';
    // AES-256暗号化ZIP（ZipArchive）。パスワードをコマンドライン引数に出さない。
    // 旧ZipCrypto方式は既知平文攻撃に弱いため使わない。AES-256が使えない環境では作成を拒否する（平文/弱い暗号へはフォールバックしない）
    $zipOk = false;
    if (class_exists('ZipArchive') && defined('ZipArchive::EM_AES_256')) {
        $zip = new ZipArchive();
        if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::EXCL) === true) {
            $zip->setPassword($pw);
            foreach (['wallets.csv','categories.csv','transactions.csv'] as $name) {
                $zip->addFile($tmp.'/'.$name, $name);
                $zip->setEncryptionName($name, ZipArchive::EM_AES_256);
            }
            $zipOk = $zip->close();
        }
    }
    if (!$zipOk || !file_exists($zipFile)) {
        array_map('unlink', glob($tmp.'/*'));
        @rmdir($tmp);
        @unlink($zipFile);
        appLog('error', 'AES-256 ZIPの作成に失敗しました（PHP zip拡張/libzip 1.2以上が必要）。弱い暗号・平文へのフォールバックは行いません。');
        setFlash('error', 'サーバの環境でAES-256暗号化ZIPを作成できませんでした。管理者に連絡してください。');
        redirect('index.php?page=settings');
    }
    array_map('unlink', glob($tmp.'/*')); rmdir($tmp);
    $safeUser = preg_replace('/[^A-Za-z0-9_\-]/', '', $username);
    if ($safeUser === '') $safeUser = 'user';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="okodukai-'.$ts.'-'.$safeUser.'-backup.zip"');
    readfile($zipFile); @unlink($zipFile);
    exit;
}

function writeCsv(string $path, array $headers, array $rows): void {
    $f = fopen($path, 'w'); fputs($f, "\xEF\xBB\xBF"); fputcsv($f, $headers);
    foreach ($rows as $r) fputcsv($f, array_map('sanitizeCsvCell', $r));
    fclose($f);
}

function outputTransactionsCsv(array $rows, string $fname): void {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.preg_replace('/[^\w\-]/','_',$fname).'.csv"');
    $o = fopen('php://output','w'); fputs($o,"\xEF\xBB\xBF");
    fputcsv($o, ['date','type','amount','wallet','category','description','notes']);
    foreach ($rows as $r) {
        fputcsv($o, array_map('sanitizeCsvCell', [$r['t_date'],$r['type'],$r['amount'],$r['wallet_name'],$r['cat_name'],$r['description'],$r['notes']]));
    }
    fclose($o);
    exit;
}

function sanitizeCsvCell(mixed $value): string {
    $v = (string)$value;
    if ($v !== '' && preg_match('/^[=+\-@]/', ltrim($v))) return "'".$v;
    return $v;
}

function parseCsvFile(string $file): array|string|false {
    $h = fopen($file,'r'); if (!$h) return false;
    $bom = fread($h,3); if ($bom !== "\xEF\xBB\xBF") rewind($h);
    $rows=[]; $headers=null;
    while (($row=fgetcsv($h))!==false) {
        if (!$headers){
            $headers = array_map(fn($c)=>trim((string)$c), $row);
            // ヘッダ検査: date / t_date のどちらかが必須
            if (!in_array('date', $headers, true) && !in_array('t_date', $headers, true)) {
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
    fclose($h); return $rows;
}

/* ========== ページルーティング ========== */
// 状態に応じたガードは、layout.php が出力を始める「前」に行う（出力後は redirect() できない）
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($page === 'login_migrate') {
        if (Auth::check()) redirect('index.php?page=dashboard');
        if (!Auth::isPendingMigration()) redirect('index.php?page=login');
    }
    if (in_array($page, ['login', 'register'], true) && Auth::check()) redirect('index.php?page=dashboard');
}
$pageFile = __DIR__.'/pages/'.preg_replace('/[^a-z_]/','', $page).'.php';
if (!file_exists($pageFile)) renderHttpErrorPage(404);
require_once __DIR__.'/pages/layout.php';
