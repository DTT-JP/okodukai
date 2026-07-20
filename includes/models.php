<?php
/**
 * ウォレットモデル
 */
class WalletModel {
    private PDO $db;
    public function __construct() { $this->db = Database::getInstance(); }

    public function getAll(int $userId): array {
        $key  = Encryption::getSessionKey();
        $stmt = $this->db->prepare(
            'SELECT id, type, name_enc, gift_number_enc, is_active
             FROM wallets WHERE user_id = ? ORDER BY type, id'
        );
        $stmt->execute([$userId]);
        return array_map(function($row) use ($key) {
            $row['name']        = $key ? Encryption::decrypt($row['name_enc'], $key) : '（復号不可）';
            $row['gift_number'] = ($row['gift_number_enc'] && $key)
                ? Encryption::decrypt($row['gift_number_enc'], $key) : null;
            return $row;
        }, $stmt->fetchAll());
    }

    public function getActive(int $userId): array {
        return array_values(array_filter($this->getAll($userId), fn($w) => $w['is_active']));
    }

    public function getBalances(int $userId): array {
        $key      = Encryption::getSessionKey();
        $wallets  = $this->getActive($userId);
        $stmt     = $this->db->prepare('SELECT wallet_id, type, amount_enc FROM transactions WHERE user_id = ?');
        $stmt->execute([$userId]);
        $balances = array_column($wallets, null, 'id');
        foreach ($balances as &$w) { $w['balance'] = 0; } unset($w);
        foreach ($stmt->fetchAll() as $t) {
            if (!isset($balances[$t['wallet_id']])) continue;
            $a = (int)Encryption::decrypt($t['amount_enc'], $key);
            $balances[$t['wallet_id']]['balance'] += $t['type'] === 'income' ? $a : -$a;
        }
        return array_values($balances);
    }

    public function getTotalAssets(int $userId): int {
        return array_sum(array_column($this->getBalances($userId), 'balance'));
    }

    public function create(int $userId, string $type, string $name, ?string $giftNumber = null): bool {
        $key = Encryption::getSessionKey();
        return $this->db->prepare(
            'INSERT INTO wallets (user_id, type, name_enc, gift_number_enc) VALUES (?, ?, ?, ?)'
        )->execute([$userId, $type, Encryption::encrypt($name, $key),
            $giftNumber ? Encryption::encrypt($giftNumber, $key) : null]);
    }

    public function update(int $id, int $userId, string $name, ?string $giftNumber = null): bool {
        $key = Encryption::getSessionKey();
        return $this->db->prepare(
            'UPDATE wallets SET name_enc=?, gift_number_enc=? WHERE id=? AND user_id=?'
        )->execute([Encryption::encrypt($name, $key),
            $giftNumber ? Encryption::encrypt($giftNumber, $key) : null, $id, $userId]);
    }

    public function setActive(int $id, int $userId, bool $active): bool {
        return $this->db->prepare(
            'UPDATE wallets SET is_active=? WHERE id=? AND user_id=?'
        )->execute([(int)$active, $id, $userId]);
    }

    /** ウォレット削除（紐づく取引もすべて削除） */
    public function delete(int $id, int $userId): bool {
        try {
            $this->db->beginTransaction();
            $this->db->prepare('DELETE FROM transactions WHERE wallet_id=? AND user_id=?')->execute([$id, $userId]);
            $this->db->prepare('DELETE FROM wallets WHERE id=? AND user_id=?')->execute([$id, $userId]);
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            $this->db->rollBack();
            return false;
        }
    }

    public function findById(int $id, int $userId): ?array {
        foreach ($this->getAll($userId) as $w) { if ($w['id'] === $id) return $w; }
        return null;
    }
}

/**
 * カテゴリモデル
 */
class CategoryModel {
    private PDO $db;
    public function __construct() { $this->db = Database::getInstance(); }

    public function getAll(int $userId): array {
        $key  = Encryption::getSessionKey();
        $stmt = $this->db->prepare('SELECT id, name_enc, type FROM categories WHERE user_id = ? ORDER BY type, id');
        $stmt->execute([$userId]);
        return array_map(function($row) use ($key) {
            $row['name'] = $key ? Encryption::decrypt($row['name_enc'], $key) : '（復号不可）';
            return $row;
        }, $stmt->fetchAll());
    }

    public function getByType(int $userId, string $type): array {
        return array_values(array_filter($this->getAll($userId), fn($c) => $c['type'] === $type));
    }

    public function create(int $userId, string $name, string $type): bool {
        $key = Encryption::getSessionKey();
        return $this->db->prepare(
            'INSERT INTO categories (user_id, name_enc, type) VALUES (?, ?, ?)'
        )->execute([$userId, Encryption::encrypt($name, $key), $type]);
    }

    public function update(int $id, int $userId, string $name, string $type): bool {
        $key = Encryption::getSessionKey();
        return $this->db->prepare(
            'UPDATE categories SET name_enc=?, type=? WHERE id=? AND user_id=?'
        )->execute([Encryption::encrypt($name, $key), $type, $id, $userId]);
    }

    public function delete(int $id, int $userId): bool {
        $chk = $this->db->prepare('SELECT COUNT(*) FROM transactions WHERE category_id=? AND user_id=?');
        $chk->execute([$id, $userId]);
        if ($chk->fetchColumn() > 0) return false;
        return $this->db->prepare('DELETE FROM categories WHERE id=? AND user_id=?')->execute([$id, $userId]);
    }
}

/**
 * 取引モデル
 */
class TransactionModel {
    private PDO $db;
    public function __construct() { $this->db = Database::getInstance(); }

    private function decryptRow(array $row, string $key): array {
        $row['amount']      = (int)Encryption::decrypt($row['amount_enc'], $key);
        $row['description'] = Encryption::decrypt($row['description_enc'] ?? '', $key) ?? '';
        $row['notes']       = !empty($row['notes_enc']) ? (Encryption::decrypt($row['notes_enc'], $key) ?? '') : '';
        $row['wallet_name'] = Encryption::decrypt($row['wallet_name_enc'] ?? '', $key) ?? '';
        $row['wallet_type'] = $row['wallet_type_raw'] ?? 'cash';
        $row['cat_name']    = Encryption::decrypt($row['cat_name_enc'] ?? '', $key) ?? '';
        return $row;
    }

    private function baseSelect(): string {
        return 'SELECT t.id, t.wallet_id, t.category_id, t.amount_enc, t.description_enc,
                       t.notes_enc, t.t_date, t.type, t.created_at,
                       w.name_enc AS wallet_name_enc, w.type AS wallet_type_raw,
                       c.name_enc AS cat_name_enc, c.type AS cat_type
                FROM transactions t
                LEFT JOIN wallets    w ON w.id = t.wallet_id
                LEFT JOIN categories c ON c.id = t.category_id';
    }

    public function getMonthly(int $userId, int $year, int $month): array {
        $key  = Encryption::getSessionKey();
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to   = date('Y-m-t', strtotime($from));
        $stmt = $this->db->prepare($this->baseSelect() . ' WHERE t.user_id=? AND t.t_date BETWEEN ? AND ? ORDER BY t.t_date DESC, t.id DESC');
        $stmt->execute([$userId, $from, $to]);
        return array_map(fn($r) => $this->decryptRow($r, $key), $stmt->fetchAll());
    }

    /** 月別取引に「その取引後のウォレット残高」を付与 */
    public function getMonthlyWithWalletBalances(int $userId, int $year, int $month): array {
        $key  = Encryption::getSessionKey();
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to   = date('Y-m-t', strtotime($from));
        $stmt = $this->db->prepare($this->baseSelect() . ' WHERE t.user_id=? AND t.t_date <= ? ORDER BY t.t_date ASC, t.id ASC');
        $stmt->execute([$userId, $to]);

        $balances = [];
        $monthly  = [];
        foreach ($stmt->fetchAll() as $row) {
            $r = $this->decryptRow($row, $key);
            $wid = (int)$r['wallet_id'];
            $balances[$wid] = ($balances[$wid] ?? 0) + ($r['type'] === 'income' ? $r['amount'] : -$r['amount']);
            if ($r['t_date'] >= $from && $r['t_date'] <= $to) {
                $r['post_wallet_balance'] = $balances[$wid];
                $monthly[] = $r;
            }
        }
        return array_reverse($monthly);
    }

    /** 指定ウォレットの残高推移 */
    public function getWalletLedger(int $userId, int $walletId): array {
        $key  = Encryption::getSessionKey();
        $stmt = $this->db->prepare($this->baseSelect() . ' WHERE t.user_id=? AND t.wallet_id=? ORDER BY t.t_date ASC, t.id ASC');
        $stmt->execute([$userId, $walletId]);

        $running = 0;
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $r = $this->decryptRow($row, $key);
            $running += $r['type'] === 'income' ? $r['amount'] : -$r['amount'];
            $r['post_wallet_balance'] = $running;
            $rows[] = $r;
        }
        return array_reverse($rows);
    }

    public function getAll(int $userId, ?string $from = null, ?string $to = null): array {
        $key    = Encryption::getSessionKey();
        $sql    = $this->baseSelect() . ' WHERE t.user_id=?';
        $params = [$userId];
        if ($from) { $sql .= ' AND t.t_date >= ?'; $params[] = $from; }
        if ($to)   { $sql .= ' AND t.t_date <= ?'; $params[] = $to; }
        $sql .= ' ORDER BY t.t_date DESC, t.id DESC';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return array_map(fn($r) => $this->decryptRow($r, $key), $stmt->fetchAll());
    }

    public function getByWallet(int $userId, int $walletId): array {
        $key  = Encryption::getSessionKey();
        $stmt = $this->db->prepare($this->baseSelect() . ' WHERE t.user_id=? AND t.wallet_id=? ORDER BY t.t_date DESC, t.id DESC');
        $stmt->execute([$userId, $walletId]);
        return array_map(fn($r) => $this->decryptRow($r, $key), $stmt->fetchAll());
    }

    public function getMonthlySummary(int $userId, int $year, int $month): array {
        $rows = $this->getMonthly($userId, $year, $month);
        $income = 0; $expense = 0; $byExpCat = []; $byIncCat = [];
        foreach ($rows as $r) {
            $cn = $r['cat_name'] ?: 'その他';
            if ($r['type'] === 'income') { $income += $r['amount']; $byIncCat[$cn] = ($byIncCat[$cn] ?? 0) + $r['amount']; }
            else                         { $expense += $r['amount']; $byExpCat[$cn] = ($byExpCat[$cn] ?? 0) + $r['amount']; }
        }
        arsort($byExpCat); arsort($byIncCat);
        return ['income'=>$income,'expense'=>$expense,'balance'=>$income-$expense,
                'by_category'=>$byExpCat,'by_inc_category'=>$byIncCat,'count'=>count($rows)];
    }

    public function getYearlySummary(int $userId, int $year): array {
        $key  = Encryption::getSessionKey();
        $stmt = $this->db->prepare('SELECT MONTH(t_date) AS month, type, amount_enc FROM transactions WHERE user_id=? AND YEAR(t_date)=?');
        $stmt->execute([$userId, $year]);
        $monthly = array_fill(1, 12, ['income'=>0,'expense'=>0]);
        foreach ($stmt->fetchAll() as $r) {
            $m = (int)$r['month']; $a = (int)Encryption::decrypt($r['amount_enc'], $key);
            if ($r['type']==='income') $monthly[$m]['income'] += $a; else $monthly[$m]['expense'] += $a;
        }
        return $monthly;
    }

    /** 月別・月末時点の総資産（12ヶ月分） */
    public function getYearlyAssets(int $userId, int $year): array {
        $key  = Encryption::getSessionKey();
        // その年の全取引（年末までの累積）を取得
        $stmt = $this->db->prepare(
            'SELECT MONTH(t_date) AS month, DAY(t_date) AS day, type, amount_enc
             FROM transactions WHERE user_id=? AND t_date <= ? ORDER BY t_date ASC'
        );
        $stmt->execute([$userId, sprintf('%04d-12-31', $year)]);

        // 累積残高を月ごとに集計
        $running = 0;
        $byMonth = array_fill(1, 12, null); // null = データなし
        $txByMonth = array_fill(1, 12, 0);

        foreach ($stmt->fetchAll() as $r) {
            $m = (int)$r['month'];
            $a = (int)Encryption::decrypt($r['amount_enc'], $key);
            $running += ($r['type'] === 'income') ? $a : -$a;
            $txByMonth[$m] = $running;
        }

        // 各月末時点の資産 = その月までの最後の値
        $lastVal = null;
        for ($m = 1; $m <= 12; $m++) {
            if ($txByMonth[$m] !== 0 || $lastVal !== null) {
                $lastVal = $txByMonth[$m] ?: $lastVal;
            }
            $byMonth[$m] = $lastVal;
        }
        return $byMonth;
    }

    /** 日別サマリー（指定月） */
    public function getDailySummary(int $userId, int $year, int $month): array {
        $key  = Encryption::getSessionKey();
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to   = date('Y-m-t', strtotime($from));
        $daysInMonth = (int)date('t', strtotime($from));

        $stmt = $this->db->prepare(
            'SELECT DAY(t_date) AS day, type, amount_enc
             FROM transactions WHERE user_id=? AND t_date BETWEEN ? AND ?'
        );
        $stmt->execute([$userId, $from, $to]);

        $daily = array_fill(1, $daysInMonth, ['income'=>0,'expense'=>0]);
        foreach ($stmt->fetchAll() as $r) {
            $d = (int)$r['day']; $a = (int)Encryption::decrypt($r['amount_enc'], $key);
            if ($r['type']==='income') $daily[$d]['income'] += $a; else $daily[$d]['expense'] += $a;
        }
        return $daily;
    }

    /** 日別累積資産（指定月）: 月初前の累積 + 月内日別変化 */
    public function getDailyAssets(int $userId, int $year, int $month): array {
        $key  = Encryption::getSessionKey();
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to   = date('Y-m-t', strtotime($from));
        $daysInMonth = (int)date('t', strtotime($from));

        // 月初前の累積資産
        $stmtPrev = $this->db->prepare(
            'SELECT type, amount_enc FROM transactions WHERE user_id=? AND t_date < ?'
        );
        $stmtPrev->execute([$userId, $from]);
        $base = 0;
        foreach ($stmtPrev->fetchAll() as $r) {
            $a = (int)Encryption::decrypt($r['amount_enc'], $key);
            $base += ($r['type'] === 'income') ? $a : -$a;
        }

        // 月内の日別変化
        $stmtMonth = $this->db->prepare(
            'SELECT DAY(t_date) AS day, type, amount_enc
             FROM transactions WHERE user_id=? AND t_date BETWEEN ? AND ? ORDER BY t_date ASC'
        );
        $stmtMonth->execute([$userId, $from, $to]);

        $dailyDelta = array_fill(1, $daysInMonth, 0);
        foreach ($stmtMonth->fetchAll() as $r) {
            $d = (int)$r['day']; $a = (int)Encryption::decrypt($r['amount_enc'], $key);
            $dailyDelta[$d] += ($r['type'] === 'income') ? $a : -$a;
        }

        // 累積
        $assets = []; $running = $base;
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $running += $dailyDelta[$d];
            $assets[$d] = $running;
        }
        return $assets;
    }

    public function create(int $userId, int $walletId, int $categoryId, int $amount, string $description, string $notes, string $date, string $type): bool {
        $key = Encryption::getSessionKey();
        return $this->db->prepare(
            'INSERT INTO transactions (user_id,wallet_id,category_id,amount_enc,description_enc,notes_enc,t_date,type) VALUES (?,?,?,?,?,?,?,?)'
        )->execute([$userId,$walletId,$categoryId,
            Encryption::encrypt((string)$amount,$key), Encryption::encrypt($description,$key),
            $notes!=='' ? Encryption::encrypt($notes,$key) : null, $date, $type]);
    }

    public function update(int $id, int $userId, int $walletId, int $categoryId, int $amount, string $description, string $notes, string $date, string $type): bool {
        $key = Encryption::getSessionKey();
        return $this->db->prepare(
            'UPDATE transactions SET wallet_id=?,category_id=?,amount_enc=?,description_enc=?,notes_enc=?,t_date=?,type=? WHERE id=? AND user_id=?'
        )->execute([$walletId,$categoryId,
            Encryption::encrypt((string)$amount,$key), Encryption::encrypt($description,$key),
            $notes!=='' ? Encryption::encrypt($notes,$key) : null, $date,$type,$id,$userId]);
    }

    public function delete(int $id, int $userId): bool {
        return $this->db->prepare('DELETE FROM transactions WHERE id=? AND user_id=?')->execute([$id,$userId]);
    }

    public function findById(int $id, int $userId): ?array {
        $key  = Encryption::getSessionKey();
        $stmt = $this->db->prepare($this->baseSelect() . ' WHERE t.id=? AND t.user_id=?');
        $stmt->execute([$id,$userId]);
        $row = $stmt->fetch();
        return $row ? $this->decryptRow($row, $key) : null;
    }
}

/**
 * データ入出力モデル
 */
class DataModel {
    private PDO $db;
    public function __construct() { $this->db = Database::getInstance(); }

    private function normalizeImportDate(string $date): ?string {
        $date = str_replace('/', '-', trim($date));
        if ($date === '') return null;
        $dt = DateTime::createFromFormat('Y-m-d', $date);
        if (!$dt || $dt->format('Y-m-d') !== $date) return null;
        return $date;
    }

    public function exportAll(int $userId): array {
        return [
            'wallets'      => (new WalletModel())->getAll($userId),
            'categories'   => (new CategoryModel())->getAll($userId),
            'transactions' => (new TransactionModel())->getAll($userId),
        ];
    }

    public function importTransactions(int $userId, array $rows): array {
        $wm = new WalletModel(); $cm = new CategoryModel(); $tm = new TransactionModel();
        $wallets    = $wm->getAll($userId); $categories = $cm->getAll($userId);
        $wMap = array_column($wallets,'id','name'); $cMap = array_column($categories,'id','name');
        $ok = 0; $err = 0;
        foreach ($rows as $r) {
            $date   = $this->normalizeImportDate($r['date'] ?? $r['t_date'] ?? '');
            $type   = trim($r['type'] ?? '');
            $amount = (int)str_replace([',','¥',' '], '', $r['amount'] ?? '0');
            $desc   = trim($r['description'] ?? $r['内容'] ?? '');
            $notes  = trim($r['notes'] ?? $r['メモ'] ?? '');
            $wName  = trim($r['wallet'] ?? $r['ウォレット'] ?? '');
            $cName  = trim($r['category'] ?? $r['カテゴリ'] ?? '');
            if ($type==='収入') $type='income'; elseif ($type==='支出') $type='expense';
            if ($wName === '' || $cName === '') { $err++; continue; }
            if (!in_array($type,['income','expense'],true)||!$amount||!$date){$err++;continue;}
            if (!isset($wMap[$wName])) {
                $wm->create($userId,'cash',$wName);
                $wallets=$wm->getAll($userId); $wMap=array_column($wallets,'id','name');
            }
            if (!isset($cMap[$cName])) {
                $cm->create($userId,$cName,$type);
                $categories=$cm->getAll($userId); $cMap=array_column($categories,'id','name');
            }
            if ($tm->create($userId,$wMap[$wName],$cMap[$cName],$amount,$desc,$notes,$date,$type)) $ok++; else $err++;
        }
        return ['ok'=>$ok,'err'=>$err];
    }

    public function deleteAllData(int $userId): void {
        foreach (['transactions','wallets','categories','user_2fa','user_passkeys','user_settings','user_trusted_devices'] as $tbl) {
            $this->db->prepare("DELETE FROM $tbl WHERE user_id=?")->execute([$userId]);
        }
    }
}

/**
 * 2FA / パスキーモデル
 */
class TwoFAModel {
    private PDO $db;
    public function __construct() { $this->db = Database::getInstance(); }

    public function saveTOTP(int $userId, string $secret): void {
        $key = Encryption::getSessionKey();
        $enc = Encryption::encrypt($secret, $key);
        $this->db->prepare(
            'INSERT INTO user_2fa (user_id,secret_enc,enabled) VALUES (?,?,0)
             ON DUPLICATE KEY UPDATE secret_enc=?,enabled=0,backup_codes_enc=NULL'
        )->execute([$userId,$enc,$enc]);
    }

    /**
     * TOTP有効化 + バックアップコード生成・保存
     * @return array 平文バックアップコード（この1回のみ表示用）
     */
    public function enableTOTP(int $userId): array {
        $key   = Encryption::getSessionKey();
        $codes = TOTP::generateBackupCodes(10);
        // ハッシュ化して保存（平文は返すだけ）
        $hashed = array_map(fn($c) => password_hash($c, PASSWORD_ARGON2ID), $codes);
        $enc    = Encryption::encrypt(json_encode($hashed), $key);
        $this->db->prepare(
            'UPDATE user_2fa SET enabled=1, backup_codes_enc=? WHERE user_id=?'
        )->execute([$enc, $userId]);
        return $codes;
    }

    public function disableTOTP(int $userId): void {
        $this->db->prepare('DELETE FROM user_2fa WHERE user_id=?')->execute([$userId]);
    }

    public function getTOTP(int $userId): ?array {
        $key  = Encryption::getSessionKey();
        $stmt = $this->db->prepare('SELECT * FROM user_2fa WHERE user_id=?');
        $stmt->execute([$userId]);
        $row  = $stmt->fetch();
        if (!$row) return null;
        $row['secret'] = Encryption::decrypt($row['secret_enc'], $key);
        return $row;
    }

    /** バックアップコードで認証（使用済みは無効化しない実装: 簡易版） */
    public function verifyBackupCode(int $userId, string $code): bool {
        $key  = Encryption::getSessionKey();
        $stmt = $this->db->prepare('SELECT backup_codes_enc FROM user_2fa WHERE user_id=? AND enabled=1');
        $stmt->execute([$userId]);
        $row  = $stmt->fetch();
        if (!$row || !$row['backup_codes_enc']) return false;
        $hashed = json_decode(Encryption::decrypt($row['backup_codes_enc'], $key), true);
        if (!is_array($hashed)) return false;
        $code = strtoupper(preg_replace('/[\s-]/', '', $code));
        foreach ($hashed as $h) {
            if (password_verify($code, $h)) return true;
        }
        return false;
    }

    /** パスキーのみでTOTPスキップ設定 */
    public function getPasskeySkip2FA(int $userId): bool {
        try {
            $stmt = $this->db->prepare('SELECT passkey_skip_2fa FROM user_settings WHERE user_id=?');
            $stmt->execute([$userId]);
            $row = $stmt->fetch();
            return $row ? (bool)$row['passkey_skip_2fa'] : false;
        } catch (Exception $e) { return false; }
    }

    public function setPasskeySkip2FA(int $userId, bool $val): void {
        try {
            $this->db->prepare(
                'INSERT INTO user_settings (user_id,passkey_skip_2fa) VALUES (?,?)
                 ON DUPLICATE KEY UPDATE passkey_skip_2fa=?'
            )->execute([$userId,(int)$val,(int)$val]);
        } catch (Exception $e) {}
    }

    public function getTrustedDeviceEnabled(int $userId): bool {
        try {
            $stmt = $this->db->prepare('SELECT trusted_device_enabled FROM user_settings WHERE user_id=?');
            $stmt->execute([$userId]);
            $row = $stmt->fetch();
            return $row ? (bool)$row['trusted_device_enabled'] : false;
        } catch (Exception $e) { return false; }
    }

    public function setTrustedDeviceEnabled(int $userId, bool $val): void {
        try {
            $this->db->prepare(
                'INSERT INTO user_settings (user_id,trusted_device_enabled) VALUES (?,?)
                 ON DUPLICATE KEY UPDATE trusted_device_enabled=?'
            )->execute([$userId,(int)$val,(int)$val]);
        } catch (Exception $e) {}
    }

    public function savePasskey(int $userId, string $credId, string $pubKey, int $signCount, string $devName=''): bool {
        $key = Encryption::getSessionKey();
        return $this->db->prepare(
            'INSERT INTO user_passkeys (user_id,credential_id,public_key,sign_count,device_name_enc) VALUES (?,?,?,?,?)'
        )->execute([$userId,$credId,$pubKey,$signCount,$devName?Encryption::encrypt($devName,$key):null]);
    }

    public function getPasskeys(int $userId): array {
        $key  = Encryption::getSessionKey();
        $stmt = $this->db->prepare('SELECT * FROM user_passkeys WHERE user_id=? ORDER BY created_at DESC');
        $stmt->execute([$userId]);
        return array_map(function($r) use ($key) {
            $r['device_name'] = $r['device_name_enc'] ? Encryption::decrypt($r['device_name_enc'],$key) : '不明なデバイス';
            return $r;
        }, $stmt->fetchAll());
    }

    public function hasPasskey(int $userId): bool {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM user_passkeys WHERE user_id=?');
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn() > 0;
    }

    public function getCredentialIds(int $userId): array {
        $stmt = $this->db->prepare('SELECT credential_id FROM user_passkeys WHERE user_id=?');
        $stmt->execute([$userId]);
        return array_values(array_filter(array_map(fn($r)=>$r['credential_id'] ?? '', $stmt->fetchAll())));
    }

    public function deletePasskey(int $id, int $userId): bool {
        return $this->db->prepare('DELETE FROM user_passkeys WHERE id=? AND user_id=?')->execute([$id,$userId]);
    }

    public function findByCredentialId(string $credId): ?array {
        $stmt = $this->db->prepare('SELECT * FROM user_passkeys WHERE credential_id=?');
        $stmt->execute([$credId]);
        return $stmt->fetch() ?: null;
    }

    public static function buildCredentialCandidates(string $credId = '', string $rawId = ''): array {
        $vals = [];
        foreach ([$credId, $rawId] as $src) {
            $s = trim((string)$src);
            if ($s !== '') $vals[] = $s;
        }
        $add = static function(array &$arr, string $s): void {
            if ($s !== '' && !in_array($s, $arr, true)) $arr[] = $s;
        };
        foreach ($vals as $v) {
            $add($vals, strtr($v, '-_', '+/')); // base64url -> base64
            $add($vals, rtrim(strtr($v, '+/', '-_'), '=')); // base64 -> base64url
        }
        return $vals;
    }

    public function findByCredentialAny(string $credId = '', string $rawId = ''): ?array {
        $cands = self::buildCredentialCandidates($credId, $rawId);
        if (!$cands) return null;
        $ph = implode(',', array_fill(0, count($cands), '?'));
        $stmt = $this->db->prepare("SELECT * FROM user_passkeys WHERE credential_id IN ($ph) LIMIT 1");
        $stmt->execute($cands);
        return $stmt->fetch() ?: null;
    }

    public function updateSignCount(string $credId, int $count): void {
        $this->db->prepare('UPDATE user_passkeys SET sign_count=?,last_used_at=NOW() WHERE credential_id=?')->execute([$count,$credId]);
    }
}

/**
 * 信頼済みデバイス（2FAスキップ用）モデル
 */
class TrustedDeviceModel {
    private PDO $db;
    public function __construct() {
        $this->db = Database::getInstance();
        $this->ensureTable();
    }

    private function ensureTable(): void {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS user_trusted_devices (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                selector VARCHAR(64) NOT NULL,
                token_hash CHAR(64) NOT NULL,
                device_name_enc TEXT NOT NULL,
                expires_at DATETIME NOT NULL,
                last_used_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uk_selector (selector),
                KEY idx_user (user_id),
                CONSTRAINT fk_utd_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    public function create(int $userId, string $selector, string $tokenHash, string $deviceName, string $expiresAt): bool {
        $key = Encryption::getSessionKey();
        return $this->db->prepare(
            'INSERT INTO user_trusted_devices (user_id,selector,token_hash,device_name_enc,expires_at) VALUES (?,?,?,?,?)'
        )->execute([$userId, $selector, $tokenHash, Encryption::encrypt($deviceName, $key), $expiresAt]);
    }

    public function findValidBySelector(int $userId, string $selector): ?array {
        $stmt = $this->db->prepare(
            'SELECT * FROM user_trusted_devices WHERE user_id=? AND selector=? AND expires_at > NOW() LIMIT 1'
        );
        $stmt->execute([$userId, $selector]);
        return $stmt->fetch() ?: null;
    }

    public function touch(int $id): void {
        $this->db->prepare('UPDATE user_trusted_devices SET last_used_at=NOW() WHERE id=?')->execute([$id]);
    }

    public function getByUser(int $userId): array {
        $key = Encryption::getSessionKey();
        $stmt = $this->db->prepare(
            'SELECT id,selector,device_name_enc,expires_at,last_used_at,created_at
             FROM user_trusted_devices WHERE user_id=? ORDER BY created_at DESC'
        );
        $stmt->execute([$userId]);
        return array_map(function($r) use ($key) {
            $r['device_name'] = Encryption::decrypt($r['device_name_enc'], $key);
            return $r;
        }, $stmt->fetchAll());
    }

    public function deleteById(int $id, int $userId): bool {
        return $this->db->prepare('DELETE FROM user_trusted_devices WHERE id=? AND user_id=?')->execute([$id, $userId]);
    }
}

/**
 * 再認証セッションモデル
 * 削除・バックアップ操作前の認証トークンを一時保存
 */
class ReauthModel {
    private PDO $db;
    private const TTL = 300; // 5分

    public function __construct() {
        $this->db = Database::getInstance();
    }

    /** 認証トークン発行 */
    public function issue(int $userId, string $purpose, array $payload = []): string {
        $token = bin2hex(random_bytes(32));
        $exp   = date('Y-m-d H:i:s', time() + self::TTL);
        // 古いトークンをクリア
        $this->db->prepare('DELETE FROM reauth_sessions WHERE user_id=? AND purpose=?')->execute([$userId, $purpose]);
        $this->db->prepare(
            'INSERT INTO reauth_sessions (user_id,token,purpose,payload,expires_at) VALUES (?,?,?,?,?)'
        )->execute([$userId, $token, $purpose, json_encode($payload), $exp]);
        return $token;
    }

    /** トークン検証・消費（1回のみ有効） */
    public function consume(int $userId, string $token, string $purpose): ?array {
        $stmt = $this->db->prepare(
            'SELECT payload FROM reauth_sessions WHERE user_id=? AND token=? AND purpose=? AND expires_at > NOW()'
        );
        $stmt->execute([$userId, $token, $purpose]);
        $row = $stmt->fetch();
        if (!$row) return null;
        // 使用済みは即削除
        $this->db->prepare('DELETE FROM reauth_sessions WHERE token=?')->execute([$token]);
        return json_decode($row['payload'], true) ?? [];
    }

    /** 期限切れトークン掃除 */
    public function cleanup(): void {
        $this->db->prepare('DELETE FROM reauth_sessions WHERE expires_at < NOW()')->execute();
    }
}
