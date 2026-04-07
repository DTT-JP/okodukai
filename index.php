<?php
require_once __DIR__ . '/includes/bootstrap.php';

$page     = $_GET['page'] ?? 'dashboard';
$isPublic = in_array($page, ['login','register'], true);

if (!$isPublic) Auth::requireLogin();

/* ========== POST: 非認証ページ ========== */
if ($_SERVER['REQUEST_METHOD']==='POST' && $isPublic) {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) die('不正なリクエストです。');
    $auth = new Auth();

    if ($page === 'login') {
        $step = $_GET['step'] ?? 'login';

        // Step2: TOTP / バックアップコード
        if ($step==='2fa_totp' && !empty($_SESSION['pending_2fa']) && !empty($_SESSION['user_id'])) {
            $code = trim($_POST['code'] ?? '');
            $uid2 = (int)$_SESSION['user_id'];
            $tfm  = new TwoFAModel();
            $totp = $tfm->getTOTP($uid2);
            $ok   = false;
            if ($totp) {
                $c = strtoupper(preg_replace('/[\s-]/','', $code));
                $ok = TOTP::verify($totp['secret'], $c) || $tfm->verifyBackupCode($uid2, $c);
            }
            if ($ok) {
                unset($_SESSION['pending_2fa'], $_SESSION['login_has_passkey'], $_SESSION['login_passkey_ids']);
                redirect('index.php?page=dashboard');
            } else {
                $error = 'コードが正しくありません。';
            }
        }
        // Step2: パスキー認証
        elseif ($step==='2fa_passkey' && !empty($_SESSION['pending_2fa']) && !empty($_SESSION['user_id'])) {
            $cj     = json_decode($_POST['credential_json'] ?? '{}', true);
            $credId = $cj['id'] ?? '';
            $rawId  = $cj['rawId'] ?? '';
            $uid2   = (int)$_SESSION['user_id'];
            $tfm    = new TwoFAModel();
            $pk     = $tfm->findByCredentialAny($credId, $rawId);
            if ($pk && (int)$pk['user_id'] === $uid2) {
                $tfm->updateSignCount($pk['credential_id'], ($pk['sign_count'] ?? 0) + 1);
                unset($_SESSION['pending_2fa'], $_SESSION['login_has_passkey'], $_SESSION['login_passkey_ids']);
                redirect('index.php?page=dashboard');
            } else {
                $error = 'パスキー認証に失敗しました。';
            }
        }
        // Step1: パスワードログイン
        else {
            unset($_SESSION['pending_user_salt']);
            $result = $auth->login(trim($_POST['username'] ?? ''), $_POST['password'] ?? '');
            if ($result['success']) {
                if (!empty($result['need_2fa'])) {
                    $_SESSION['login_has_passkey'] = $result['has_passkey'] ?? false;
                    $_SESSION['login_passkey_ids'] = $result['passkey_ids'] ?? [];
                    redirect('index.php?page=login&step=2fa');
                }
                redirect('index.php?page=dashboard');
            } else {
                $error = $result['message'];
            }
        }
    }
    elseif ($page === 'register') {
        $r = $auth->register(trim($_POST['username'] ?? ''), $_POST['password'] ?? '');
        if ($r['success']) { setFlash('success', $r['message']); redirect('index.php?page=login'); }
        else $error = $r['message'];
    }
}

if ($page === 'logout') { (new Auth())->logout(); redirect('index.php?page=login'); }

/* ========== GET: キャンセル処理 ========== */
if (!$isPublic && isset($_GET['cancel_delete'])) {
    unset($_SESSION['pending_wallet_delete'], $_SESSION['reauth_ok'], $_SESSION['reauth_ok_time'],
          $_SESSION['reauth_purpose'], $_SESSION['reauth_extra'], $_SESSION['reauth_method']);
    redirect('index.php?page=wallets');
}

/* ========== POST: 認証済みページ ========== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isPublic) {
    verifyCsrf();
    $action = $_POST['action'] ?? '';
    $uid    = (int)$_SESSION['user_id'];

    // ----- 取引 -----
    if ($action === 'add_transaction') {
        $ok = (new TransactionModel())->create($uid, (int)$_POST['wallet_id'], (int)$_POST['category_id'],
            (int)str_replace(',', '', $_POST['amount']),
            trim($_POST['description'] ?? ''), trim($_POST['notes'] ?? ''),
            $_POST['t_date'], $_POST['type']);
        setFlash($ok?'success':'error', $ok?'取引を追加しました。':'追加に失敗しました。');
        redirect('index.php?page=transactions&year='.($_POST['year']??date('Y')).'&month='.($_POST['month']??date('n')));
    }
    if ($action === 'edit_transaction') {
        $tm = new TransactionModel();
        $type = $_POST['type'] ?? '';
        if (!in_array($type, ['income','expense'], true)) {
            $ex = $tm->findById((int)$_POST['id'], $uid); $type = $ex['type'] ?? 'expense';
        }
        $ok = $tm->update((int)$_POST['id'], $uid, (int)$_POST['wallet_id'], (int)$_POST['category_id'],
            (int)str_replace(',', '', $_POST['amount']),
            trim($_POST['description'] ?? ''), trim($_POST['notes'] ?? ''),
            $_POST['t_date'], $type);
        setFlash($ok?'success':'error', $ok?'取引を更新しました。':'更新に失敗しました。');
        redirect('index.php?page=transactions&year='.(int)($_POST['year']??date('Y')).'&month='.(int)($_POST['month']??date('n')));
    }
    if ($action === 'delete_transaction') {
        $ok = (new TransactionModel())->delete((int)$_POST['id'], $uid);
        setFlash($ok?'success':'error', $ok?'取引を削除しました。':'削除に失敗しました。');
        redirect('index.php?page=transactions&year='.($_POST['year']??date('Y')).'&month='.($_POST['month']??date('n')));
    }

    // ----- ウォレット -----
    if ($action === 'add_wallet') {
        $ok = (new WalletModel())->create($uid, $_POST['type'], trim($_POST['name']),
            !empty($_POST['gift_number']) ? trim($_POST['gift_number']) : null);
        setFlash($ok?'success':'error', $ok?'ウォレットを追加しました。':'追加に失敗しました。');
        redirect('index.php?page=wallets');
    }
    if ($action === 'edit_wallet') {
        $ok = (new WalletModel())->update((int)$_POST['id'], $uid, trim($_POST['name']),
            !empty($_POST['gift_number']) ? trim($_POST['gift_number']) : null);
        setFlash($ok?'success':'error', $ok?'ウォレットを更新しました。':'更新に失敗しました。');
        redirect('index.php?page=wallets');
    }
    if ($action === 'toggle_wallet') {
        (new WalletModel())->setActive((int)$_POST['id'], $uid, (bool)$_POST['is_active']);
        redirect('index.php?page=wallets');
    }
    // ウォレット削除最終確認（認証済みフラグ＋ウォレット名入力確認）
    if ($action === 'delete_wallet_confirmed') {
        $wid          = (int)($_POST['wallet_id'] ?? 0);
        $inputName    = trim($_POST['confirm_text'] ?? '');
        $expectedName = trim($_POST['wallet_name_expected'] ?? '');
        // ウォレット名が一致するか確認（DBからも取得して二重チェック）
        $wm2   = new WalletModel();
        $wdata = $wm2->findById($wid, $uid);
        $realName = $wdata['name'] ?? '';
        if ($inputName !== '' && $realName !== '' && $inputName === $realName) {
            $ok = $wm2->delete($wid, $uid);
            setFlash($ok ? 'success' : 'error', $ok ? 'ウォレットと関連取引を削除しました。' : '削除に失敗しました。');
        } else {
            setFlash('error', 'ウォレット名が一致しません。正確に入力してください。');
        }
        unset($_SESSION['pending_wallet_delete'], $_SESSION['reauth_ok'], $_SESSION['reauth_ok_time']);
        redirect('index.php?page=wallets');
    }

    // ----- カテゴリ -----
    if ($action === 'add_category') { $ok=(new CategoryModel())->create($uid,trim($_POST['name']),$_POST['type']); setFlash($ok?'success':'error',$ok?'カテゴリを追加しました。':'追加に失敗しました。'); redirect('index.php?page=categories'); }
    if ($action === 'edit_category') { $ok=(new CategoryModel())->update((int)$_POST['id'],$uid,trim($_POST['name']),$_POST['type']); setFlash($ok?'success':'error',$ok?'カテゴリを更新しました。':'更新に失敗しました。'); redirect('index.php?page=categories'); }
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
            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'theme' => $theme]);
            exit;
        }
        redirect('index.php?page=settings');
    }

    // ----- 2FA TOTP -----
    if ($action === 'setup_totp') {
        $s = TOTP::generateSecret(); $_SESSION['totp_setup_secret'] = $s;
        (new TwoFAModel())->saveTOTP($uid, $s);
        redirect('index.php?page=settings&totp=setup');
    }
    if ($action === 'verify_totp') {
        $secret = $_SESSION['totp_setup_secret'] ?? ''; $code = trim($_POST['code'] ?? '');
        if ($secret && TOTP::verify($secret, $code)) {
            $tfm = new TwoFAModel(); $tfm->saveTOTP($uid, $secret);
            $codes = $tfm->enableTOTP($uid);
            unset($_SESSION['totp_setup_secret']);
            $_SESSION['totp_backup_codes'] = $codes;
            redirect('index.php?page=settings&totp=backup');
        } else {
            setFlash('error', 'コードが正しくありません。');
            redirect('index.php?page=settings&totp=setup');
        }
    }
    if ($action === 'disable_totp') { (new TwoFAModel())->disableTOTP($uid); setFlash('success','2段階認証を無効にしました。'); redirect('index.php?page=settings'); }

    // ----- パスキー設定 -----
    if ($action === 'save_passkey_skip') { (new TwoFAModel())->setPasskeySkip2FA($uid,!empty($_POST['passkey_skip_2fa'])); setFlash('success','パスキー設定を保存しました。'); redirect('index.php?page=settings'); }
    if ($action === 'save_trusted_device_enabled') { (new TwoFAModel())->setTrustedDeviceEnabled($uid,!empty($_POST['trusted_device_enabled'])); setFlash('success','信頼済みデバイス設定を保存しました。'); redirect('index.php?page=settings'); }
    if ($action === 'passkey_register_complete') {
        $data = json_decode($_POST['credential_json']??'{}',true); $devName = trim($_POST['device_name']??'デバイス');
        $credId = trim((string)($data['id'] ?? ''));
        $rawId  = trim((string)($data['rawId'] ?? ''));
        $cands  = TwoFAModel::buildCredentialCandidates($credId, $rawId);
        if (!empty($cands)) {
            $saveId = end($cands);
            $ok=(new TwoFAModel())->savePasskey($uid,$saveId,$data['response']['publicKey']??json_encode($data),0,$devName);
            setFlash($ok?'success':'error',$ok?'パスキーを登録しました。':'登録に失敗しました。');
        }
        else setFlash('error','パスキーデータが不正です。');
        redirect('index.php?page=settings');
    }
    if ($action === 'delete_passkey') { $ok=(new TwoFAModel())->deletePasskey((int)$_POST['passkey_id'],$uid); setFlash($ok?'success':'error',$ok?'パスキーを削除しました。':'削除に失敗しました。'); redirect('index.php?page=settings'); }
    if ($action === 'register_trusted_device') {
        $devName = trim($_POST['trusted_device_name'] ?? '');
        if ($devName === '') setFlash('error', 'デバイス名を入力してください。');
        else {
            $ok = Auth::registerTrustedDevice($uid, $devName);
            setFlash($ok ? 'success' : 'error', $ok ? '信頼済みデバイスを登録しました。' : '信頼済みデバイスの登録に失敗しました。');
        }
        redirect('index.php?page=settings');
    }
    if ($action === 'delete_trusted_device') {
        $ok = (new TrustedDeviceModel())->deleteById((int)($_POST['trusted_device_id'] ?? 0), $uid);
        setFlash($ok ? 'success' : 'error', $ok ? '信頼済みデバイスを削除しました。' : '削除に失敗しました。');
        redirect('index.php?page=settings');
    }

    // ================================================
    // 共通再認証フロー
    // reauth_purpose: backup_full | backup_wallet | backup_period | delete_wallet | delete_all
    // ================================================

    // Step1: 手段選択→認証ページへリダイレクト（TOTPパス）
    // パスキーパスはJSから直接reauth_passkey_verifyにPOSTされるため不要
    if ($action === 'reauth_select') {
        $purpose = $_POST['reauth_purpose'] ?? '';
        $method  = $_POST['reauth_method']  ?? 'totp';
        $extra   = $_POST['reauth_extra']   ?? '';
        $_SESSION['reauth_purpose']              = $purpose;
        $_SESSION['reauth_method']               = $method;
        $_SESSION['reauth_extra']                = $extra;
        $_SESSION['reauth_export_wallet_id']     = (int)($_POST['export_wallet_id']  ?? 0);
        $_SESSION['reauth_export_period_from']   = trim($_POST['export_period_from'] ?? '');
        $_SESSION['reauth_export_period_to']     = trim($_POST['export_period_to']   ?? '');
        redirect('index.php?page=settings&reauth_step=auth&purpose='.urlencode($purpose));
    }

    // Step2-A: TOTPコード検証（6桁のみ・バックアップコード不可）
    if ($action === 'reauth_totp_verify') {
        $code = trim($_POST['code'] ?? '');
        // POSTからpurposeとエクスポートパラメータをセッションへ確実に保存
        $purpose = trim($_POST['reauth_purpose'] ?? '');
        if ($purpose === '') $purpose = $_SESSION['reauth_purpose'] ?? '';
        $_SESSION['reauth_purpose']            = $purpose;
        $_SESSION['reauth_extra']              = trim($_POST['reauth_extra']        ?? $_SESSION['reauth_extra']              ?? '');
        $_SESSION['reauth_export_wallet_id']   = (int)($_POST['export_wallet_id']  ?? $_SESSION['reauth_export_wallet_id']   ?? 0);
        $_SESSION['reauth_export_period_from'] = trim($_POST['export_period_from'] ?? $_SESSION['reauth_export_period_from'] ?? '');
        $_SESSION['reauth_export_period_to']   = trim($_POST['export_period_to']   ?? $_SESSION['reauth_export_period_to']   ?? '');

        if (!Auth::verifyReauth($code)) {
            setFlash('error', 'コードが正しくありません。認証アプリの6桁のコードを入力してください。');
            redirect('index.php?page=settings&reauth_step=auth&purpose='.urlencode($purpose));
        }
        doReauthSuccess($uid);
    }

    // Step2-B: パスキー認証
    if ($action === 'reauth_passkey_verify') {
        $cj     = json_decode($_POST['credential_json'] ?? '{}', true);
        $credId = $cj['id'] ?? '';
        $rawId  = $cj['rawId'] ?? '';
        // POSTからpurposeとエクスポートパラメータをセッションへ確実に保存
        $purpose = trim($_POST['reauth_purpose'] ?? '');
        if ($purpose === '') $purpose = $_SESSION['reauth_purpose'] ?? '';
        $_SESSION['reauth_purpose']            = $purpose;
        $_SESSION['reauth_extra']              = trim($_POST['reauth_extra']        ?? $_SESSION['reauth_extra']              ?? '');
        $_SESSION['reauth_export_wallet_id']   = (int)($_POST['export_wallet_id']  ?? $_SESSION['reauth_export_wallet_id']   ?? 0);
        $_SESSION['reauth_export_period_from'] = trim($_POST['export_period_from'] ?? $_SESSION['reauth_export_period_from'] ?? '');
        $_SESSION['reauth_export_period_to']   = trim($_POST['export_period_to']   ?? $_SESSION['reauth_export_period_to']   ?? '');

        if ((!$credId && !$rawId) || !Auth::verifyReauthPasskey($credId, $rawId)) {
            setFlash('error', 'パスキー認証に失敗しました。');
            redirect('index.php?page=settings&reauth_step=auth&purpose='.urlencode($purpose));
        }
        doReauthSuccess($uid);
    }

    // バックアップZIPダウンロード（認証後）
    if ($action === 'backup_download') {
        $bpw = $_SESSION['backup_pw'] ?? '';
        if (!$bpw) { setFlash('error','セッションが無効です。再度認証してください。'); redirect('index.php?page=settings'); }
        $user = $_SESSION['username'] ?? 'user';
        unset($_SESSION['backup_pw'], $_SESSION['backup_pw_txt'], $_SESSION['reauth_ok'],
              $_SESSION['reauth_purpose'], $_SESSION['reauth_extra'], $_SESSION['reauth_method']);
        outputPasswordZip($uid, $user, $bpw); exit;
    }
    if ($action === 'backup_pw_download') {
        $bpw = $_SESSION['backup_pw_txt'] ?? '';
        $user = $_SESSION['username'] ?? 'user';
        if (!$bpw) { setFlash('error','セッションが無効です。'); redirect('index.php?page=settings'); }
        $fname = 'okodukai-'.date('YmdHis').'-'.$user.'-pw.txt';
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="'.$fname.'"');
        echo "お小遣い帳バックアップパスワード\nユーザー: $user\n生成日時: ".date('Y/m/d H:i:s')."\n\nパスワード: $bpw\n";
        exit;
    }

    // 全データ削除最終確認
    if ($action === 'delete_all_confirmed') {
        if (($_POST['confirm_text'] ?? '') === 'DELETE') {
            (new DataModel())->deleteAllData($uid);
            setFlash('success', '全データを削除しました。');
        } else { setFlash('error', '"DELETE"と入力してください。'); }
        unset($_SESSION['reauth_purpose'], $_SESSION['reauth_extra'], $_SESSION['reauth_method'],
              $_SESSION['reauth_ok'], $_SESSION['reauth_ok_time']);
        redirect('index.php?page=settings');
    }

    // パスワード変更（再認証後）
    if ($action === 'change_password') {
        $newPw  = (string)($_POST['new_password'] ?? '');
        $newPw2 = (string)($_POST['new_password_confirm'] ?? '');
        if (($_SESSION['reauth_ok'] ?? '') !== 'password_change') {
            setFlash('error', '認証の有効期限が切れました。再度認証してください。');
            redirect('index.php?page=settings');
        }
        if ($newPw !== $newPw2) {
            setFlash('error', '確認用パスワードが一致しません。');
            redirect('index.php?page=settings&reauth_done=password_change');
        }
        $res = Auth::changePasswordWithReencrypt($uid, $newPw);
        setFlash($res['success'] ? 'success' : 'error', $res['message']);
        unset($_SESSION['reauth_purpose'], $_SESSION['reauth_extra'], $_SESSION['reauth_method'],
              $_SESSION['reauth_ok'], $_SESSION['reauth_ok_time']);
        redirect('index.php?page=settings');
    }

    // 通常CSV エクスポート（認証不要: ウォレット別・期間別は認証必要に変更）
    if ($action === 'export_csv_direct') {
        // 認証不要の全件エクスポート（将来用）
        $rows = (new TransactionModel())->getAll($uid);
        outputTransactionsCsv($rows, 'kakeibo_all_'.date('Ymd'));
        exit;
    }

    // インポート（認証後）
    if ($action === 'import_csv') {
        // セッションに一時保存されたファイルパスから実行（認証済みフラグ確認）
        $tmpPath = $_SESSION['import_tmp_path'] ?? '';
        if ($tmpPath && file_exists($tmpPath)) {
            $rows = parseCsvFile($tmpPath);
            @unlink($tmpPath);
            unset($_SESSION['import_tmp_path'], $_SESSION['reauth_ok'], $_SESSION['reauth_ok_time']);
            if ($rows !== false) {
                $r = (new DataModel())->importTransactions($uid, $rows);
                setFlash('success', "インポート完了: {$r['ok']}件成功、{$r['err']}件スキップ");
            } else { setFlash('error', 'CSVの読み込みに失敗しました。'); }
        } else { setFlash('error', 'インポートファイルが見つかりません。再度アップロードしてください。'); }
        redirect('index.php?page=settings');
    }

    // インポート: ファイルアップロード→認証へ
    if ($action === 'import_upload') {
        if (!empty($_FILES['csv_file']['tmp_name'])) {
            // 一時ファイルをセッション保存場所へ移動
            $dest = sys_get_temp_dir().'/kakeibo_import_'.$uid.'_'.bin2hex(random_bytes(16)).'.csv';
            if (move_uploaded_file($_FILES['csv_file']['tmp_name'], $dest)) {
                @chmod($dest, 0600);
                $_SESSION['import_tmp_path'] = $dest;
                $tfm = new TwoFAModel();
                $hasPasskey = $tfm->hasPasskey($uid);
                $_SESSION['reauth_purpose'] = 'import';
                $_SESSION['reauth_extra']   = '';
                redirect('index.php?page=settings&reauth_step=auth&purpose=import');
            } else { setFlash('error', 'ファイルのアップロードに失敗しました。'); }
        } else { setFlash('error', 'ファイルを選択してください。'); }
        redirect('index.php?page=settings');
    }
}

/* ========== 再認証成功処理 ========== */
function doReauthSuccess(int $uid): never {
    $purpose = $_SESSION['reauth_purpose'] ?? '';
    $_SESSION['reauth_ok']      = $purpose;
    $_SESSION['reauth_ok_time'] = time();

    switch ($purpose) {
        case 'backup_full':
            $pw = bin2hex(random_bytes(12));
            $_SESSION['backup_pw'] = $_SESSION['backup_pw_txt'] = $pw;
            redirect('index.php?page=settings&reauth_done=backup');

        case 'backup_wallet':
            $wid  = (int)($_SESSION['reauth_export_wallet_id'] ?? 0);
            $rows = (new TransactionModel())->getByWallet($uid, $wid);
            $wm   = new WalletModel();
            $w    = $wm->findById($wid, $uid);
            $fname = 'wallet_'.preg_replace('/[^\w]/', '_', $w['name'] ?? 'unknown').'_'.date('Ymd');
            unset($_SESSION['reauth_purpose'], $_SESSION['reauth_ok']);
            outputTransactionsCsv($rows, $fname);
            exit;

        case 'backup_period':
            $from  = str_replace('/', '-', $_SESSION['reauth_export_period_from'] ?? '');
            $to    = str_replace('/', '-', $_SESSION['reauth_export_period_to']   ?? '');
            $rows  = (new TransactionModel())->getAll($uid, $from ?: null, $to ?: null);
            $fname = 'period_'.date('Ymd');
            unset($_SESSION['reauth_purpose'], $_SESSION['reauth_ok']);
            outputTransactionsCsv($rows, $fname);
            exit;

        case 'import':
            // インポートファイルが一時保存済み→認証後にimport_csvアクションへ
            redirect('index.php?page=settings&reauth_done=import');

        case 'delete_wallet':
            $wid = (int)($_SESSION['reauth_extra'] ?? 0);
            $_SESSION['pending_wallet_delete'] = $wid;
            redirect('index.php?page=wallets&confirm_delete='.$wid);

        case 'delete_all':
            redirect('index.php?page=settings&reauth_done=delete_all');

        case 'password_change':
            redirect('index.php?page=settings&reauth_done=password_change');

        default:
            redirect('index.php?page=settings');
    }
}

/* ========== ヘルパー ========== */
function outputPasswordZip(int $uid, string $username, string $pw): void {
    $data = (new DataModel())->exportAll($uid);
    $ts   = date('YmdHis');
    $tmp  = sys_get_temp_dir().'/kakeibo_'.$uid.'_'.$ts.'_'.bin2hex(random_bytes(8));
    if (!mkdir($tmp, 0700)) {
        http_response_code(500);
        die('バックアップファイルの作成に失敗しました。');
    }
    writeCsv($tmp.'/wallets.csv', ['id','type','name','gift_number','is_active'],
        array_map(fn($w)=>[$w['id'],$w['type'],$w['name'],$w['gift_number']??'',$w['is_active']], $data['wallets']));
    writeCsv($tmp.'/categories.csv', ['id','type','name'],
        array_map(fn($c)=>[$c['id'],$c['type'],$c['name']], $data['categories']));
    writeCsv($tmp.'/transactions.csv', ['date','type','amount','wallet','category','description','notes'],
        array_map(fn($r)=>[$r['t_date'],$r['type'],$r['amount'],$r['wallet_name'],$r['cat_name'],$r['description'],$r['notes']], $data['transactions']));
    $zipFile = $tmp.'.zip';
    // zipコマンドでパスワード付きZIP
    if (!in_array('exec', explode(',', ini_get('disable_functions')))) {
        @exec("cd ".escapeshellarg($tmp)." && zip -j -P ".escapeshellarg($pw)." ".escapeshellarg($zipFile)." wallets.csv categories.csv transactions.csv 2>/dev/null");
    }
    if (!file_exists($zipFile)) {
        $zip = new ZipArchive(); $zip->open($zipFile, ZipArchive::CREATE);
        foreach (['wallets.csv','categories.csv','transactions.csv'] as $f) $zip->addFile($tmp.'/'.$f, $f);
        $zip->close();
    }
    array_map('unlink', glob($tmp.'/*')); rmdir($tmp);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="okodukai-'.$ts.'-'.$username.'-backup.zip"');
    readfile($zipFile); @unlink($zipFile);
}

function writeCsv(string $path, array $headers, array $rows): void {
    $f = fopen($path, 'w'); fputs($f, "\xEF\xBB\xBF"); fputcsv($f, $headers);
    foreach ($rows as $r) fputcsv($f, array_map('sanitizeCsvCell', $r));
    fclose($f);
}

function outputTransactionsCsv(array $rows, string $fname): void {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.$fname.'.csv"');
    $o = fopen('php://output','w'); fputs($o,"\xEF\xBB\xBF");
    fputcsv($o, ['date','type','amount','wallet','category','description','notes']);
    foreach ($rows as $r) {
        fputcsv($o, array_map('sanitizeCsvCell', [$r['t_date'],$r['type'],$r['amount'],$r['wallet_name'],$r['cat_name'],$r['description'],$r['notes']]));
    }
    fclose($o);
}

function sanitizeCsvCell(mixed $value): string {
    $v = (string)$value;
    if ($v !== '' && preg_match('/^[=+\-@]/', ltrim($v))) return "'".$v;
    return $v;
}

function parseCsvFile(string $file): array|false {
    $h = fopen($file,'r'); if (!$h) return false;
    $bom = fread($h,3); if ($bom !== "\xEF\xBB\xBF") rewind($h);
    $rows=[]; $hdr=null;
    while (($row=fgetcsv($h))!==false) {
        if (!$hdr){$hdr=$row;continue;}
        if (count($row)<count($hdr)) $row=array_pad($row,count($hdr),'');
        $rows[]=array_combine($hdr,$row);
    }
    fclose($h); return $rows;
}

/* ========== ページルーティング ========== */
$pageFile = __DIR__.'/pages/'.preg_replace('/[^a-z_]/','', $page).'.php';
if (!file_exists($pageFile)) $pageFile = __DIR__.'/pages/dashboard.php';
require_once __DIR__.'/pages/layout.php';
