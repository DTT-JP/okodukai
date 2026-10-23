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
        return array_map(function($row) use ($key, $userId) {
            if ($key === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $rid  = (int)$row['id'];
            $name = Encryption::decrypt($row['name_enc'], $key, Encryption::aad('wallets', $rid, 'name', $userId, (string)$row['type']));
            if ($name === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $row['name']        = $name;
            $row['gift_number'] = null;
            if (!empty($row['gift_number_enc'])) {
                $gift = Encryption::decrypt($row['gift_number_enc'], $key, Encryption::aad('wallets', $rid, 'gift_number', $userId, (string)$row['type']));
                if ($gift === null) {
                    throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
                }
                $row['gift_number'] = $gift;
            }
            return $row;
        }, $stmt->fetchAll());
    }

    public function getActive(int $userId): array {
        return array_values(array_filter($this->getAll($userId), fn($w) => $w['is_active']));
    }

    public function getBalances(int $userId): array {
        $key      = Encryption::getSessionKey();
        if ($key === null) {
            throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
        }
        $wallets  = $this->getActive($userId);
        $stmt     = $this->db->prepare('SELECT id, wallet_id, category_id, t_date, type, amount_enc FROM transactions WHERE user_id = ?');
        $stmt->execute([$userId]);
        $balances = array_column($wallets, null, 'id');
        foreach ($balances as &$w) { $w['balance'] = 0; } unset($w);
        foreach ($stmt->fetchAll() as $t) {
            if (!isset($balances[$t['wallet_id']])) continue;
            $plain = Encryption::decrypt($t['amount_enc'], $key, TransactionModel::aadFor($t, 'amount', $userId));
            if ($plain === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $a = (int)$plain;
            $balances[$t['wallet_id']]['balance'] += $t['type'] === 'income' ? $a : -$a;
        }
        return array_values($balances);
    }

    public function getTotalAssets(int $userId): int {
        return array_sum(array_column($this->getBalances($userId), 'balance'));
    }

    public function create(int $userId, string $type, string $name, ?string $giftNumber = null): bool {
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        try {
            // AADに行IDをバインドするため、INSERT→lastInsertId→UPDATE の2段階で書き込む
            $this->db->beginTransaction();
            $this->db->prepare('INSERT INTO wallets (user_id, type, name_enc, gift_number_enc) VALUES (?, ?, ?, NULL)')
                ->execute([$userId, $type, '']);
            $newId = (int)$this->db->lastInsertId();
            $nameEnc = Encryption::encrypt($name, $key, Encryption::aad('wallets', $newId, 'name', $userId, $type));
            $giftEnc = ($giftNumber !== null && $giftNumber !== '')
                ? Encryption::encrypt($giftNumber, $key, Encryption::aad('wallets', $newId, 'gift_number', $userId, $type))
                : null;
            $this->db->prepare('UPDATE wallets SET name_enc=?, gift_number_enc=? WHERE id=? AND user_id=?')
                ->execute([$nameEnc, $giftEnc, $newId, $userId]);
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            appLog('error', 'WalletModel::create: '.$e->getMessage());
            return false;
        }
    }

    public function update(int $id, int $userId, string $name, ?string $giftNumber = null): bool {
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        $st = $this->db->prepare('SELECT type FROM wallets WHERE id=? AND user_id=?');
        $st->execute([$id, $userId]);
        $type = $st->fetchColumn();
        if ($type === false) return false;
        $stmt = $this->db->prepare('UPDATE wallets SET name_enc=?, gift_number_enc=? WHERE id=? AND user_id=?');
        $stmt->execute([
            Encryption::encrypt($name, $key, Encryption::aad('wallets', $id, 'name', $userId, (string)$type)),
            ($giftNumber !== null && $giftNumber !== '')
                ? Encryption::encrypt($giftNumber, $key, Encryption::aad('wallets', $id, 'gift_number', $userId, (string)$type))
                : null,
            $id, $userId]);
        return true;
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
            if ($this->db->inTransaction()) $this->db->rollBack();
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
        return array_map(function($row) use ($key, $userId) {
            if ($key === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $name = Encryption::decrypt($row['name_enc'], $key, Encryption::aad('categories', (int)$row['id'], 'name', $userId, (string)$row['type']));
            if ($name === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $row['name'] = $name;
            return $row;
        }, $stmt->fetchAll());
    }

    public function getByType(int $userId, string $type): array {
        return array_values(array_filter($this->getAll($userId), fn($c) => $c['type'] === $type));
    }

    public function create(int $userId, string $name, string $type): bool {
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        try {
            $this->db->beginTransaction();
            $this->db->prepare('INSERT INTO categories (user_id, name_enc, type) VALUES (?, ?, ?)')
                ->execute([$userId, '', $type]);
            $newId = (int)$this->db->lastInsertId();
            $this->db->prepare('UPDATE categories SET name_enc=? WHERE id=? AND user_id=?')
                ->execute([Encryption::encrypt($name, $key, Encryption::aad('categories', $newId, 'name', $userId, $type)), $newId, $userId]);
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            appLog('error', 'CategoryModel::create: '.$e->getMessage());
            return false;
        }
    }

    public function update(int $id, int $userId, string $name, string $type): bool {
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        return $this->db->prepare(
            'UPDATE categories SET name_enc=?, type=? WHERE id=? AND user_id=?'
        )->execute([Encryption::encrypt($name, $key, Encryption::aad('categories', $id, 'name', $userId, $type)), $type, $id, $userId]);
    }

    public function delete(int $id, int $userId): bool {
        try {
            // 使用中チェックと削除を1文で原子的に行う（TOCTOU回避）。FK違反や0行は失敗扱い
            $stmt = $this->db->prepare(
                'DELETE FROM categories WHERE id=? AND user_id=?
                 AND NOT EXISTS (SELECT 1 FROM transactions t WHERE t.category_id=categories.id AND t.user_id=categories.user_id)');
            $stmt->execute([$id, $userId]);
            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            return false;
        }
    }
}

/**
 * 取引モデル
 */
class TransactionModel {
    /** 資産集計は「アクティブなウォレットの取引のみ」（プレースホルダ: user_id） */
    public const ACTIVE_WALLET_SQL = ' AND wallet_id IN (SELECT id FROM wallets WHERE user_id=? AND is_active=1)';
    private PDO $db;
    public function __construct() { $this->db = Database::getInstance(); }

    /** 取引セルのAAD（type/t_date/wallet_id/category_id を束縛 = 平文カラム改ざんを検知） */
    public static function aadFor(array $row, string $field, int $userId): string {
        return Encryption::aad('transactions', (int)$row['id'], $field, $userId, Encryption::bindFor('transactions', $row));
    }

    private function decryptRow(array $row, ?string $key): array {
        if ($key === null) {
            throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
        }
        $userId = (int)($row['user_id'] ?? 0);
        $rid    = (int)($row['id'] ?? 0);
        $upd = static function(string $enc, string $field) use ($key, $row, $userId): string {
            $p = Encryption::decrypt($enc, $key, TransactionModel::aadFor($row, $field, $userId));
            if ($p === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            return $p;
        };
        $row['amount']      = (int)$upd($row['amount_enc'], 'amount');
        $row['description'] = $upd($row['description_enc'], 'description');

        $row['notes'] = '';
        if (!empty($row['notes_enc'])) {
            $row['notes'] = $upd($row['notes_enc'], 'notes');
        }

        $row['wallet_name'] = '';
        if (!empty($row['wallet_name_enc'])) {
            $wpk = (int)($row['wallet_pk'] ?? 0);
            $p = Encryption::decrypt($row['wallet_name_enc'], $key, Encryption::aad('wallets', $wpk, 'name', $userId, (string)($row['wallet_type_raw'] ?? '')));
            if ($p === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $row['wallet_name'] = $p;
        }
        $row['wallet_type'] = $row['wallet_type_raw'] ?? 'cash';

        $row['cat_name'] = '';
        if (!empty($row['cat_name_enc'])) {
            $cpk = (int)($row['cat_pk'] ?? 0);
            $p = Encryption::decrypt($row['cat_name_enc'], $key, Encryption::aad('categories', $cpk, 'name', $userId, (string)($row['cat_type'] ?? '')));
            if ($p === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $row['cat_name'] = $p;
        }
        return $row;
    }

    private function baseSelect(): string {
        return 'SELECT t.id, t.user_id, t.wallet_id, t.category_id, t.amount_enc, t.description_enc,
                       t.notes_enc, t.t_date, t.type, t.created_at,
                       w.id AS wallet_pk, w.name_enc AS wallet_name_enc, w.type AS wallet_type_raw,
                       c.id AS cat_pk, c.name_enc AS cat_name_enc, c.type AS cat_type
                FROM transactions t
                LEFT JOIN wallets    w ON w.id = t.wallet_id AND w.user_id = t.user_id
                LEFT JOIN categories c ON c.id = t.category_id AND c.user_id = t.user_id';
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
        if ($key === null) {
            throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
        }
        $stmt = $this->db->prepare('SELECT id, MONTH(t_date) AS month, t_date, wallet_id, category_id, type, amount_enc FROM transactions WHERE user_id=? AND YEAR(t_date)=?');
        $stmt->execute([$userId, $year]);
        $monthly = array_fill(1, 12, ['income'=>0,'expense'=>0]);
        foreach ($stmt->fetchAll() as $r) {
            $plain = Encryption::decrypt($r['amount_enc'], $key, TransactionModel::aadFor($r, 'amount', $userId));
            if ($plain === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $m = (int)$r['month']; $a = (int)$plain;
            if ($r['type']==='income') $monthly[$m]['income'] += $a; else $monthly[$m]['expense'] += $a;
        }
        return $monthly;
    }

    /** 月別・月末時点の総資産（12ヶ月分） */
    public function getYearlyAssets(int $userId, int $year): array {
        $key  = Encryption::getSessionKey();
        if ($key === null) {
            throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
        }
        // その年の全取引（年末までの累積）を取得
        $stmt = $this->db->prepare(
            'SELECT id, MONTH(t_date) AS month, DAY(t_date) AS day, t_date, wallet_id, category_id, type, amount_enc
             FROM transactions WHERE user_id=? AND t_date <= ?'.TransactionModel::ACTIVE_WALLET_SQL.' ORDER BY t_date ASC, id ASC'
        ); // 総資産(WalletModel::getTotalAssets)と同じく、非アクティブウォレットは集計から除外する
        $stmt->execute([$userId, sprintf('%04d-12-31', $year), $userId]);

        // 累積残高を月ごとに集計
        $running = 0;
        $byMonth = array_fill(1, 12, null); // null = データなし
        $txByMonth = array_fill(1, 12, null);

        foreach ($stmt->fetchAll() as $r) {
            $plain = Encryption::decrypt($r['amount_enc'], $key, TransactionModel::aadFor($r, 'amount', $userId));
            if ($plain === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $m = (int)$r['month'];
            $a = (int)$plain;
            $running += ($r['type'] === 'income') ? $a : -$a;
            $txByMonth[$m] = $running;
        }

        // 各月末時点の資産 = その月までの最後の値
        // 取引のあった月だけ値を更新（残高ちょうど0円の月も正しく0として扱う）
        $lastVal = null;
        for ($m = 1; $m <= 12; $m++) {
            if ($txByMonth[$m] !== null) $lastVal = $txByMonth[$m];
            $byMonth[$m] = $lastVal;
        }
        return $byMonth;
    }

    /** 日別サマリー（指定月） */
    public function getDailySummary(int $userId, int $year, int $month): array {
        $key  = Encryption::getSessionKey();
        if ($key === null) {
            throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
        }
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to   = date('Y-m-t', strtotime($from));
        $daysInMonth = (int)date('t', strtotime($from));

        $stmt = $this->db->prepare(
            'SELECT id, DAY(t_date) AS day, t_date, wallet_id, category_id, type, amount_enc
             FROM transactions WHERE user_id=? AND t_date BETWEEN ? AND ?'
        );
        $stmt->execute([$userId, $from, $to]);

        $daily = array_fill(1, $daysInMonth, ['income'=>0,'expense'=>0]);
        foreach ($stmt->fetchAll() as $r) {
            $plain = Encryption::decrypt($r['amount_enc'], $key, TransactionModel::aadFor($r, 'amount', $userId));
            if ($plain === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $d = (int)$r['day']; $a = (int)$plain;
            if ($r['type']==='income') $daily[$d]['income'] += $a; else $daily[$d]['expense'] += $a;
        }
        return $daily;
    }

    /** 日別累積資産（指定月）: 月初前の累積 + 月内日別変化 */
    public function getDailyAssets(int $userId, int $year, int $month): array {
        $key  = Encryption::getSessionKey();
        if ($key === null) {
            throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
        }
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to   = date('Y-m-t', strtotime($from));
        $daysInMonth = (int)date('t', strtotime($from));

        // 月初前の累積資産
        $stmtPrev = $this->db->prepare(
            'SELECT id, t_date, wallet_id, category_id, type, amount_enc FROM transactions WHERE user_id=? AND t_date < ?'.TransactionModel::ACTIVE_WALLET_SQL
        );
        $stmtPrev->execute([$userId, $from, $userId]);
        $base = 0;
        foreach ($stmtPrev->fetchAll() as $r) {
            $plain = Encryption::decrypt($r['amount_enc'], $key, TransactionModel::aadFor($r, 'amount', $userId));
            if ($plain === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $a = (int)$plain;
            $base += ($r['type'] === 'income') ? $a : -$a;
        }

        // 月内の日別変化
        $stmtMonth = $this->db->prepare(
            'SELECT id, DAY(t_date) AS day, t_date, wallet_id, category_id, type, amount_enc
             FROM transactions WHERE user_id=? AND t_date BETWEEN ? AND ?'.TransactionModel::ACTIVE_WALLET_SQL.' ORDER BY t_date ASC'
        );
        $stmtMonth->execute([$userId, $from, $to, $userId]);

        $dailyDelta = array_fill(1, $daysInMonth, 0);
        foreach ($stmtMonth->fetchAll() as $r) {
            $plain = Encryption::decrypt($r['amount_enc'], $key, TransactionModel::aadFor($r, 'amount', $userId));
            if ($plain === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $d = (int)$r['day']; $a = (int)$plain;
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

    private function walletBelongsToUser(int $walletId, int $userId): bool {
        $stmt = $this->db->prepare('SELECT id FROM wallets WHERE id=? AND user_id=?');
        $stmt->execute([$walletId, $userId]);
        return (bool)$stmt->fetchColumn();
    }

    private function categoryBelongsToUser(int $categoryId, int $userId): bool {
        $stmt = $this->db->prepare('SELECT id FROM categories WHERE id=? AND user_id=?');
        $stmt->execute([$categoryId, $userId]);
        return (bool)$stmt->fetchColumn();
    }

    private function isValidDate(string $date): bool {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        return checkdate($m, $d, $y);
    }

    private function validateInput(int $userId, int $walletId, int $categoryId, int $amount, string $date, string $type): bool {
        if (!$this->walletBelongsToUser($walletId, $userId)) return false;
        if (!$this->categoryBelongsToUser($categoryId, $userId)) return false;
        if (!in_array($type, ['income', 'expense'], true)) return false;
        if (!$this->isValidDate($date)) return false;
        if ($amount < 1 || $amount > 999999999) return false;
        return true;
    }

    public function create(int $userId, int $walletId, int $categoryId, int $amount, string $description, string $notes, string $date, string $type): bool {
        if (!$this->validateInput($userId, $walletId, $categoryId, $amount, $date, $type)) return false;
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        try {
            // AADに行IDをバインドするため、INSERT→lastInsertId→UPDATE の2段階で書き込む
            $this->db->beginTransaction();
            $this->db->prepare('INSERT INTO transactions (user_id,wallet_id,category_id,amount_enc,description_enc,notes_enc,t_date,type) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$userId,$walletId,$categoryId,'','',null,$date,$type]);
            $newId = (int)$this->db->lastInsertId();
            $bind = Encryption::bindFor('transactions', ['type'=>$type,'t_date'=>$date,'wallet_id'=>$walletId,'category_id'=>$categoryId]);
            $amountEnc = Encryption::encrypt((string)$amount, $key, Encryption::aad('transactions', $newId, 'amount', $userId, $bind));
            $descEnc   = Encryption::encrypt($description,    $key, Encryption::aad('transactions', $newId, 'description', $userId, $bind));
            $notesEnc  = ($notes !== '')
                ? Encryption::encrypt($notes, $key, Encryption::aad('transactions', $newId, 'notes', $userId, $bind))
                : null;
            $this->db->prepare('UPDATE transactions SET amount_enc=?, description_enc=?, notes_enc=? WHERE id=? AND user_id=?')
                ->execute([$amountEnc, $descEnc, $notesEnc, $newId, $userId]);
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            appLog('error', 'TransactionModel::create: '.$e->getMessage());
            return false;
        }
    }

    public function update(int $id, int $userId, int $walletId, int $categoryId, int $amount, string $description, string $notes, string $date, string $type): bool {
        if (!$this->validateInput($userId, $walletId, $categoryId, $amount, $date, $type)) return false;
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        $bind = Encryption::bindFor('transactions', ['type'=>$type,'t_date'=>$date,'wallet_id'=>$walletId,'category_id'=>$categoryId]);
        $stmt = $this->db->prepare(
            'UPDATE transactions SET wallet_id=?,category_id=?,amount_enc=?,description_enc=?,notes_enc=?,t_date=?,type=? WHERE id=? AND user_id=?');
        $stmt->execute([$walletId,$categoryId,
            Encryption::encrypt((string)$amount,$key,Encryption::aad('transactions',$id,'amount',$userId,$bind)),
            Encryption::encrypt($description,$key,Encryption::aad('transactions',$id,'description',$userId,$bind)),
            $notes!=='' ? Encryption::encrypt($notes,$key,Encryption::aad('transactions',$id,'notes',$userId,$bind)) : null,
            $date,$type,$id,$userId]);
        return true;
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
    public const MAX_IMPORT_ROWS     = 5000; // CSVインポートの行数上限
    public const MAX_IMPORT_NEW_WALLETS = 30;  // インポートで自動作成するウォレット数の上限
    public const MAX_IMPORT_NEW_CATS    = 60;  // 同カテゴリ数の上限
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
        $ok = 0; $err = 0; $newW = 0; $newC = 0;
        if (count($rows) > self::MAX_IMPORT_ROWS) throw new RuntimeException('行数が上限を超えています。');
        foreach ($rows as $r) {
            $date   = $this->normalizeImportDate($r['date'] ?? $r['t_date'] ?? '');
            $type   = trim($r['type'] ?? '');
            $amountRaw = str_replace([',','¥',' '], '', (string)($r['amount'] ?? '0'));
            $amountValid = preg_match('/^\d{1,9}$/', $amountRaw) === 1 && (int)$amountRaw >= 1;
            $amount = $amountValid ? (int)$amountRaw : 0;
            $desc   = trim($r['description'] ?? $r['内容'] ?? '');
            $notes  = trim($r['notes'] ?? $r['メモ'] ?? '');
            $wName  = trim($r['wallet'] ?? $r['ウォレット'] ?? '');
            $cName  = trim($r['category'] ?? $r['カテゴリ'] ?? '');
            if ($type==='収入') $type='income'; elseif ($type==='支出') $type='expense';
            if ($wName === '' || $cName === '') { $err++; continue; }
            if (!in_array($type,['income','expense'],true)||!$amountValid||!$date){$err++;continue;}
            if (!isset($wMap[$wName])) {
                if (++$newW > self::MAX_IMPORT_NEW_WALLETS) { $err++; continue; }
                $wm->create($userId,'cash',$wName);
                $wallets=$wm->getAll($userId); $wMap=array_column($wallets,'id','name');
            }
            if (!isset($cMap[$cName])) {
                if (++$newC > self::MAX_IMPORT_NEW_CATS) { $err++; continue; }
                $cm->create($userId,$cName,$type);
                $categories=$cm->getAll($userId); $cMap=array_column($categories,'id','name');
            }
            if ($tm->create($userId,$wMap[$wName],$cMap[$cName],$amount,$desc,$notes,$date,$type)) $ok++; else $err++;
        }
        return ['ok'=>$ok,'err'=>$err];
    }

    public function deleteAllData(int $userId): void {
        try {
            $this->db->beginTransaction();
            // 「全データ削除」は家計簿データ（取引・ウォレット・カテゴリ）のみ。2FA・パスキー・信頼デバイス・設定は削除しない
            foreach (['transactions','wallets','categories'] as $tbl) {
                $this->db->prepare("DELETE FROM $tbl WHERE user_id=?")->execute([$userId]);
            }
            $this->db->commit();
            Audit::log('delete_all_data', $userId);
        } catch (Exception $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}

/**
 * 2FA / パスキーモデル
 */
class TwoFAModel {
    private PDO $db;
    public function __construct() { $this->db = Database::getInstance(); }

    /** user_2fa 行の主キー取得（AADバインドに必要） */
    private function find2faRowId(int $userId): ?int {
        $stmt = $this->db->prepare('SELECT id FROM user_2fa WHERE user_id=?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return $row ? (int)$row['id'] : null;
    }

    /**
     * user_2fa のセルを読む。
     *  - v3 は通常どおり復号
     *  - 旧形式は「旧形式ユーザーの認証途中（移行ゲート前）」のセッションに限り、読取専用で旧鍵復号する
     *    （2FA検証はデータ移行より前に行うため、TOTP秘密鍵だけは旧形式のまま読む必要がある）
     */
    private function readCell(string $enc, int $rowId, string $field, int $userId): ?string {
        $key = Encryption::getSessionKey();
        if ($key === null) return null;
        if (Encryption::isV3($enc)) {
            return Encryption::decrypt($enc, $key, Encryption::aad('user_2fa', $rowId, $field, $userId));
        }
        if (Auth::isPendingLegacy() && (int)($_SESSION['pending_uid'] ?? 0) === $userId) {
            $lk = Vault::get('pending_legacy_key');
            return $lk === null ? null : LegacyCrypto::decrypt($enc, $lk, $rowId, 'user_2fa', $field, $userId);
        }
        return null;
    }

    public function saveTOTP(int $userId, string $secret): void {
        $key  = Encryption::getSessionKey();
        if ($key === null) {
            throw new RuntimeException('暗号化キーが取得できません。');
        }
        // 途中失敗で空セルが残らないよう、全体を1トランザクションにする
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $rid = $this->find2faRowId($userId);
            if ($rid === null) {
                $this->db->prepare('INSERT INTO user_2fa (user_id, secret_enc, enabled) VALUES (?, ?, 0)')
                    ->execute([$userId, '']);
                $rid = (int)$this->db->lastInsertId();
            }
            $enc = Encryption::encrypt($secret, $key, Encryption::aad('user_2fa', $rid, 'secret', $userId));
            $this->db->prepare('UPDATE user_2fa SET secret_enc=?, enabled=0 WHERE id=? AND user_id=?')
                ->execute([$enc, $rid, $userId]);
            if ($own) $this->db->commit();
        } catch (Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * TOTP有効化 + バックアップコード生成・保存
     * @return array 平文バックアップコード（この1回のみ表示用）
     */
    public function enableTOTP(int $userId): array {
        $key   = Encryption::getSessionKey();
        if ($key === null) {
            throw new RuntimeException('暗号化キーが取得できません。');
        }
        $codes  = TOTP::generateBackupCodes(10);
        $hashed = array_map(fn($c) => password_hash($c, PASSWORD_ARGON2ID), $codes);
        $rid = $this->find2faRowId($userId);
        if ($rid === null) {
            throw new RuntimeException('2FA設定が存在しません。');
        }
        $enc = Encryption::encrypt(json_encode($hashed), $key, Encryption::aad('user_2fa', $rid, 'backup_codes', $userId));
        $this->db->prepare('UPDATE user_2fa SET enabled=1, backup_codes_enc=? WHERE user_id=?')->execute([$enc, $userId]);
        Audit::log('totp_enabled', $userId);
        return $codes;
    }

    /** 2FA無効化。信頼済みデバイス（2FA免除の権限）も同時に失効させる */
    public function disableTOTP(int $userId): void {
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM user_2fa WHERE user_id=?')->execute([$userId]);
            $this->db->prepare('DELETE FROM user_trusted_devices WHERE user_id=?')->execute([$userId]);
            if ($own) $this->db->commit();
        } catch (Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        Auth::clearTrustedDeviceCookie();
        Audit::log('totp_disabled', $userId, 'trusted devices revoked');
    }

    public function getTOTP(int $userId): ?array {
        $key  = Encryption::getSessionKey();
        if ($key === null) {
            throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
        }
        $stmt = $this->db->prepare('SELECT id, secret_enc, enabled FROM user_2fa WHERE user_id=?');
        $stmt->execute([$userId]);
        $row  = $stmt->fetch();
        if (!$row) return null;
        $plain = $this->readCell((string)$row['secret_enc'], (int)$row['id'], 'secret', $userId);
        if ($plain === null) {
            throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
        }
        $row['secret'] = $plain;
        return $row;
    }

    /** バックアップコードで認証（使用したコードはその場で消費。更新後の一覧は新形式で保存） */
    public function verifyBackupCode(int $userId, string $code): bool {
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        try {
            $this->db->beginTransaction();
            $stmt = $this->db->prepare('SELECT id, backup_codes_enc FROM user_2fa WHERE user_id=? AND enabled=1 FOR UPDATE');
            $stmt->execute([$userId]);
            $row = $stmt->fetch();
            if (!$row || !$row['backup_codes_enc']) { $this->db->rollBack(); return false; }
            $dec = $this->readCell((string)$row['backup_codes_enc'], (int)$row['id'], 'backup_codes', $userId);
            if ($dec === null) { $this->db->rollBack(); return false; }
            $hashed = json_decode($dec, true);
            if (!is_array($hashed)) { $this->db->rollBack(); return false; }
            $code = strtoupper(preg_replace('/[\s-]/', '', $code));
            foreach ($hashed as $i => $h) {
                if (is_string($h) && password_verify($code, $h)) {
                    unset($hashed[$i]);
                    $enc = Encryption::encrypt(json_encode(array_values($hashed)), $key, Encryption::aad('user_2fa', (int)$row['id'], 'backup_codes', $userId));
                    $this->db->prepare('UPDATE user_2fa SET backup_codes_enc=? WHERE user_id=?')->execute([$enc, $userId]);
                    $this->db->commit();
                    Audit::log('backup_code_used', $userId);
                    return true;
                }
            }
            $this->db->rollBack();
            return false;
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return false;
        }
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
        if ($key === null) return false;
        try {
            $this->db->beginTransaction();
            $this->db->prepare(
                'INSERT INTO user_passkeys (user_id,credential_id,public_key,sign_count,device_name_enc) VALUES (?,?,?,?,NULL)'
            )->execute([$userId,$credId,$pubKey,$signCount]);
            $newId = (int)$this->db->lastInsertId();
            if ($devName !== '') {
                $this->db->prepare('UPDATE user_passkeys SET device_name_enc=? WHERE id=? AND user_id=?')
                    ->execute([Encryption::encrypt($devName, $key, Encryption::aad('user_passkeys', $newId, 'device_name', $userId)), $newId, $userId]);
            }
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            appLog('error', 'TwoFAModel::savePasskey: '.$e->getMessage());
            return false;
        }
    }

    public function getPasskeys(int $userId): array {
        $key  = Encryption::getSessionKey();
        $stmt = $this->db->prepare('SELECT * FROM user_passkeys WHERE user_id=? ORDER BY created_at DESC');
        $stmt->execute([$userId]);
        return array_map(function($r) use ($key) {
            $r['device_name'] = '不明なデバイス';
            if (!empty($r['device_name_enc'])) {
                if ($key === null) {
                    throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
                }
                $plain = Encryption::decrypt($r['device_name_enc'], $key, Encryption::aad('user_passkeys', (int)$r['id'], 'device_name', (int)$r['user_id']));
                if ($plain === null) {
                    throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
                }
                $r['device_name'] = $plain;
            }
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
    public function __construct() { $this->db = Database::getInstance(); }

    public function create(int $userId, string $selector, string $tokenHash, string $deviceName, string $expiresAt): bool {
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        try {
            $this->db->beginTransaction();
            $this->db->prepare(
                'INSERT INTO user_trusted_devices (user_id,selector,token_hash,device_name_enc,expires_at) VALUES (?,?,?,?,?)'
            )->execute([$userId, $selector, $tokenHash, '', $expiresAt]);
            $newId = (int)$this->db->lastInsertId();
            $this->db->prepare('UPDATE user_trusted_devices SET device_name_enc=? WHERE id=? AND user_id=?')
                ->execute([Encryption::encrypt($deviceName, $key, Encryption::aad('user_trusted_devices', $newId, 'device_name', $userId)), $newId, $userId]);
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            appLog('error', 'TrustedDeviceModel::create: '.$e->getMessage());
            return false;
        }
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
            'SELECT id, user_id, selector, device_name_enc, expires_at, last_used_at, created_at
             FROM user_trusted_devices WHERE user_id=? ORDER BY created_at DESC'
        );
        $stmt->execute([$userId]);
        return array_map(function($r) use ($key) {
            $r['device_name'] = '';
            if (!empty($r['device_name_enc'])) {
                if ($key === null) {
                    throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
                }
                $plain = Encryption::decrypt($r['device_name_enc'], $key, Encryption::aad('user_trusted_devices', (int)$r['id'], 'device_name', (int)$r['user_id']));
                if ($plain === null) {
                    throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
                }
                $r['device_name'] = $plain;
            }
            return $r;
        }, $stmt->fetchAll());
    }

    public function deleteById(int $id, int $userId): bool {
        return $this->db->prepare('DELETE FROM user_trusted_devices WHERE id=? AND user_id=?')->execute([$id, $userId]);
    }
}
