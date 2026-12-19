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
            $row['id']        = (int)$row['id'];
            $row['is_active'] = (int)$row['is_active'];
            return $row;
        }, $stmt->fetchAll());
    }

    public function getActive(int $userId): array {
        return array_values(array_filter($this->getAll($userId), fn($w) => (int)$w['is_active'] === 1));
    }

    public function getBalances(int $userId, bool $activeOnly = true): array {
        $key      = Encryption::getSessionKey();
        if ($key === null) {
            throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
        }
        $wallets  = $activeOnly ? $this->getActive($userId) : $this->getAll($userId);
        $stmt     = $this->db->prepare('SELECT id, wallet_id, category_id, t_date, type, amount_enc FROM transactions WHERE user_id = ?');
        $stmt->execute([$userId]);
        $balances = array_column($wallets, null, 'id');
        foreach ($balances as &$w) { $w['balance'] = 0; } unset($w);
        foreach ($stmt->fetchAll() as $t) {
            $wid = (int)$t['wallet_id'];
            if (!isset($balances[$wid])) continue;
            $plain = Encryption::decrypt($t['amount_enc'], $key, TransactionModel::aadFor($t, 'amount', $userId));
            if ($plain === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $a = (int)$plain;
            $balances[$wid]['balance'] += $t['type'] === 'income' ? $a : -$a;
        }
        return array_values($balances);
    }

    public function getTotalAssets(int $userId): int {
        return array_sum(array_column($this->getBalances($userId), 'balance'));
    }

    public function create(int $userId, string $type, string $name, ?string $giftNumber = null): bool {
        $key = Encryption::getSessionKey();
        if ($key === null || trim($name) === '') return false;
        $tx = null;
        try {
            // AADに行IDをバインドするため、INSERT→lastInsertId→UPDATE の2段階で書き込む
            $tx = DbTx::begin($this->db);
            $this->db->prepare('INSERT INTO wallets (user_id, type, name_enc, gift_number_enc) VALUES (?, ?, ?, NULL)')
                ->execute([$userId, $type, '']);
            $newId = (int)$this->db->lastInsertId();
            $nameEnc = Encryption::encrypt($name, $key, Encryption::aad('wallets', $newId, 'name', $userId, $type));
            $giftEnc = ($giftNumber !== null && $giftNumber !== '')
                ? Encryption::encrypt($giftNumber, $key, Encryption::aad('wallets', $newId, 'gift_number', $userId, $type))
                : null;
            $this->db->prepare('UPDATE wallets SET name_enc=?, gift_number_enc=? WHERE id=? AND user_id=?')
                ->execute([$nameEnc, $giftEnc, $newId, $userId]);
            DbTx::commit($this->db, $tx);
            return true;
        } catch (Exception $e) {
            if ($tx !== null) DbTx::rollback($this->db, $tx);
            appLog('error', 'WalletModel::create: '.$e->getMessage());
            return false;
        }
    }

    public function update(int $id, int $userId, string $name, ?string $giftNumber = null): bool {
        $key = Encryption::getSessionKey();
        if ($key === null || trim($name) === '') return false;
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
        if ($stmt->rowCount() === 0) {
            // 同値更新では 0 行になるため、行が消えていないかを確認する
            $chk = $this->db->prepare('SELECT 1 FROM wallets WHERE id=? AND user_id=?');
            $chk->execute([$id, $userId]);
            return (bool)$chk->fetchColumn();
        }
        return true;
    }

    public function setActive(int $id, int $userId, bool $active): bool {
        return $this->db->prepare(
            'UPDATE wallets SET is_active=? WHERE id=? AND user_id=?'
        )->execute([(int)$active, $id, $userId]);
    }

    /** ウォレット削除（紐づく取引もすべて削除） */
    public function delete(int $id, int $userId): bool {
        $tx = null;
        try {
            $tx = DbTx::begin($this->db);
            $check = $this->db->prepare('SELECT 1 FROM wallets WHERE id=? AND user_id=?');
            $check->execute([$id, $userId]);
            if (!$check->fetchColumn()) {
                DbTx::rollback($this->db, $tx);
                return false;
            }
            $this->db->prepare('DELETE FROM transactions WHERE wallet_id=? AND user_id=?')->execute([$id, $userId]);
            $del = $this->db->prepare('DELETE FROM wallets WHERE id=? AND user_id=?');
            $del->execute([$id, $userId]);
            if ($del->rowCount() !== 1) {
                DbTx::rollback($this->db, $tx);
                return false;
            }
            DbTx::commit($this->db, $tx);
            return true;
        } catch (Exception $e) {
            if ($tx !== null) DbTx::rollback($this->db, $tx);
            return false;
        }
    }

    public function findById(int $id, int $userId): ?array {
        foreach ($this->getAll($userId) as $w) { if ((int)$w['id'] === $id) return $w; }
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
        if ($key === null || trim($name) === '') return false;
        $tx = null;
        try {
            $tx = DbTx::begin($this->db);
            $this->db->prepare('INSERT INTO categories (user_id, name_enc, type) VALUES (?, ?, ?)')
                ->execute([$userId, '', $type]);
            $newId = (int)$this->db->lastInsertId();
            $this->db->prepare('UPDATE categories SET name_enc=? WHERE id=? AND user_id=?')
                ->execute([Encryption::encrypt($name, $key, Encryption::aad('categories', $newId, 'name', $userId, $type)), $newId, $userId]);
            DbTx::commit($this->db, $tx);
            return true;
        } catch (Exception $e) {
            if ($tx !== null) DbTx::rollback($this->db, $tx);
            appLog('error', 'CategoryModel::create: '.$e->getMessage());
            return false;
        }
    }

    public function update(int $id, int $userId, string $name, string $type): bool {
        $key = Encryption::getSessionKey();
        if ($key === null || trim($name) === '') return false;
        $own = $this->db->prepare('SELECT type FROM categories WHERE id=? AND user_id=?');
        $own->execute([$id, $userId]);
        $currentType = $own->fetchColumn();
        if ($currentType === false) return false;
        // 取引で使用中のカテゴリの種別変更は、取引側との不整合になるため禁止する
        if ((string)$currentType !== $type) {
            $used = $this->db->prepare('SELECT 1 FROM transactions WHERE category_id=? AND user_id=? LIMIT 1');
            $used->execute([$id, $userId]);
            if ($used->fetchColumn()) return false;
        }
        $stmt = $this->db->prepare(
            'UPDATE categories SET name_enc=?, type=? WHERE id=? AND user_id=?'
        );
        $stmt->execute([Encryption::encrypt($name, $key, Encryption::aad('categories', $id, 'name', $userId, $type)), $type, $id, $userId]);
        if ($stmt->rowCount() === 0) {
            // 同値更新では 0 行になるため、行が消えていないかを確認する
            $chk = $this->db->prepare('SELECT 1 FROM categories WHERE id=? AND user_id=?');
            $chk->execute([$id, $userId]);
            return (bool)$chk->fetchColumn();
        }
        return true;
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
        $stmt = $this->db->prepare('SELECT id, t_date, wallet_id, category_id, type, amount_enc FROM transactions WHERE user_id=? AND t_date BETWEEN ? AND ?');
        $stmt->execute([$userId, sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)]);
        $monthly = array_fill(1, 12, ['income'=>0,'expense'=>0]);
        foreach ($stmt->fetchAll() as $r) {
            $plain = Encryption::decrypt($r['amount_enc'], $key, TransactionModel::aadFor($r, 'amount', $userId));
            if ($plain === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $m = (int)substr((string)$r['t_date'], 5, 2); $a = (int)$plain;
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
        $yearStart = sprintf('%04d-01-01', $year);
        // その年までの全取引（年末までの累積）を取得
        $stmt = $this->db->prepare(
            'SELECT id, t_date, wallet_id, category_id, type, amount_enc
             FROM transactions WHERE user_id=? AND t_date <= ?'.TransactionModel::ACTIVE_WALLET_SQL.' ORDER BY t_date ASC, id ASC'
        ); // 総資産(WalletModel::getTotalAssets)と同じく、非アクティブウォレットは集計から除外する
        $stmt->execute([$userId, sprintf('%04d-12-31', $year), $userId]);

        // 累積残高を月ごとに集計（年より前の取引は基準値としてのみ加算する）
        $running  = 0;
        $baseline = 0;
        $txByMonth = array_fill(1, 12, null);

        foreach ($stmt->fetchAll() as $r) {
            $plain = Encryption::decrypt($r['amount_enc'], $key, TransactionModel::aadFor($r, 'amount', $userId));
            if ($plain === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $a = (int)$plain;
            $running += ($r['type'] === 'income') ? $a : -$a;
            if ($r['t_date'] < $yearStart) { $baseline = $running; continue; }
            $txByMonth[(int)substr((string)$r['t_date'], 5, 2)] = $running;
        }

        // 各月末時点の資産 = その月までの最後の値（取引の無い月は直前の値を繰り越す）
        $byMonth = [];
        $lastVal = $baseline;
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
            'SELECT id, t_date, wallet_id, category_id, type, amount_enc
             FROM transactions WHERE user_id=? AND t_date BETWEEN ? AND ?'
        );
        $stmt->execute([$userId, $from, $to]);

        $daily = array_fill(1, $daysInMonth, ['income'=>0,'expense'=>0]);
        foreach ($stmt->fetchAll() as $r) {
            $plain = Encryption::decrypt($r['amount_enc'], $key, TransactionModel::aadFor($r, 'amount', $userId));
            if ($plain === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $d = (int)substr((string)$r['t_date'], 8, 2); $a = (int)$plain;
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
            'SELECT id, t_date, wallet_id, category_id, type, amount_enc
             FROM transactions WHERE user_id=? AND t_date BETWEEN ? AND ?'.TransactionModel::ACTIVE_WALLET_SQL.' ORDER BY t_date ASC'
        );
        $stmtMonth->execute([$userId, $from, $to, $userId]);

        $dailyDelta = array_fill(1, $daysInMonth, 0);
        foreach ($stmtMonth->fetchAll() as $r) {
            $plain = Encryption::decrypt($r['amount_enc'], $key, TransactionModel::aadFor($r, 'amount', $userId));
            if ($plain === null) {
                throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
            }
            $d = (int)substr((string)$r['t_date'], 8, 2); $a = (int)$plain;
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

    private function categoryTypeForUser(int $categoryId, int $userId): ?string {
        $stmt = $this->db->prepare('SELECT type FROM categories WHERE id=? AND user_id=?');
        $stmt->execute([$categoryId, $userId]);
        $t = $stmt->fetchColumn();
        return is_string($t) ? $t : null;
    }

    private function isValidDate(string $date): bool {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        return checkdate($m, $d, $y);
    }

    private function validateInput(int $userId, int $walletId, int $categoryId, int $amount, string $date, string $type): bool {
        if (!$this->walletBelongsToUser($walletId, $userId)) return false;
        $catType = $this->categoryTypeForUser($categoryId, $userId);
        if ($catType === null || $catType !== $type) return false; // 取引種別とカテゴリ種別を一致させる
        if (!in_array($type, ['income', 'expense'], true)) return false;
        if (!$this->isValidDate($date)) return false;
        if ($amount < 1 || $amount > 999999999) return false;
        return true;
    }

    /**
     * $idempotencyKey はクライアントが生成するUUID。指定時は (user_id, idempotency_key) で
     * 登録済みの取引を特定し、二重にINSERTしない（通信断でレスポンスを受け取れず
     * 再送されたケースの二重登録防止）。内容が同一ならそのまま成功とし、コミット後に
     * クライアント側で編集されて再送された場合は既存行を更新して成功とする
     * （編集済みの内容がキューから消えて失われるのを防ぐ）。
     * NULL の場合は従来どおり常に新規登録する。
     */
    public function create(int $userId, int $walletId, int $categoryId, int $amount, string $description, string $notes, string $date, string $type, ?string $idempotencyKey = null): bool {
        if (!$this->validateInput($userId, $walletId, $categoryId, $amount, $date, $type)) return false;
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        // 形式の不正なキーは列に収まらないため、キーなしとして扱う
        if ($idempotencyKey !== null && !preg_match('/^[A-Za-z0-9_-]{1,36}$/', $idempotencyKey)) {
            $idempotencyKey = null;
        }
        if ($idempotencyKey !== null) {
            $existing = $this->findByIdempotencyKey($userId, $idempotencyKey);
            if ($existing !== null) {
                return $this->applyIdempotentReplay($existing, $userId, $walletId, $categoryId, $amount, $description, $notes, $date, $type);
            }
        }
        $tx = null;
        try {
            // AADに行IDをバインドするため、INSERT→lastInsertId→UPDATE の2段階で書き込む
            $tx = DbTx::begin($this->db);
            $this->db->prepare('INSERT INTO transactions (user_id,wallet_id,category_id,amount_enc,description_enc,notes_enc,t_date,type,idempotency_key) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$userId,$walletId,$categoryId,'','',null,$date,$type,$idempotencyKey]);
            $newId = (int)$this->db->lastInsertId();
            $bind = Encryption::bindFor('transactions', ['type'=>$type,'t_date'=>$date,'wallet_id'=>$walletId,'category_id'=>$categoryId]);
            $amountEnc = Encryption::encrypt((string)$amount, $key, Encryption::aad('transactions', $newId, 'amount', $userId, $bind));
            $descEnc   = Encryption::encrypt($description,    $key, Encryption::aad('transactions', $newId, 'description', $userId, $bind));
            $notesEnc  = ($notes !== '')
                ? Encryption::encrypt($notes, $key, Encryption::aad('transactions', $newId, 'notes', $userId, $bind))
                : null;
            $this->db->prepare('UPDATE transactions SET amount_enc=?, description_enc=?, notes_enc=? WHERE id=? AND user_id=?')
                ->execute([$amountEnc, $descEnc, $notesEnc, $newId, $userId]);
            DbTx::commit($this->db, $tx);
            return true;
        } catch (PDOException $e) {
            if ($tx !== null) DbTx::rollback($this->db, $tx);
            // 同一キーの並行INSERTと競合した場合は既存行への再送として扱う
            if ($idempotencyKey !== null && (string)$e->getCode() === '23000') {
                $existing = $this->findByIdempotencyKey($userId, $idempotencyKey);
                if ($existing !== null) {
                    return $this->applyIdempotentReplay($existing, $userId, $walletId, $categoryId, $amount, $description, $notes, $date, $type);
                }
            }
            appLog('error', 'TransactionModel::create: '.$e->getMessage());
            return false;
        } catch (Exception $e) {
            if ($tx !== null) DbTx::rollback($this->db, $tx);
            appLog('error', 'TransactionModel::create: '.$e->getMessage());
            return false;
        }
    }

    /** 冪等キーで既存取引を検索する（復号済み行を返す） */
    private function findByIdempotencyKey(int $userId, string $idempotencyKey): ?array {
        $stmt = $this->db->prepare('SELECT id FROM transactions WHERE user_id=? AND idempotency_key=?');
        $stmt->execute([$userId, $idempotencyKey]);
        $id = $stmt->fetchColumn();
        if ($id === false) return null;
        return $this->findById((int)$id, $userId);
    }

    /**
     * 冪等キーで既に登録済みの取引への再送を解決する。
     * 内容が同一なら成功とし、異なる場合は既存行を今回の内容で更新して成功とする。
     */
    private function applyIdempotentReplay(array $existing, int $userId, int $walletId, int $categoryId, int $amount, string $description, string $notes, string $date, string $type): bool {
        $unchanged = (int)($existing['wallet_id'] ?? 0) === $walletId
            && (int)($existing['category_id'] ?? 0) === $categoryId
            && (int)($existing['amount'] ?? 0) === $amount
            && (string)($existing['description'] ?? '') === $description
            && (string)($existing['notes'] ?? '') === $notes
            && (string)($existing['t_date'] ?? '') === $date
            && (string)($existing['type'] ?? '') === $type;
        if ($unchanged) return true;
        return $this->update((int)$existing['id'], $userId, $walletId, $categoryId, $amount, $description, $notes, $date, $type);
    }

    public function update(int $id, int $userId, int $walletId, int $categoryId, int $amount, string $description, string $notes, string $date, string $type): bool {
        if (!$this->validateInput($userId, $walletId, $categoryId, $amount, $date, $type)) return false;
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        $own = $this->db->prepare('SELECT 1 FROM transactions WHERE id=? AND user_id=?');
        $own->execute([$id, $userId]);
        if (!$own->fetchColumn()) return false;
        $bind = Encryption::bindFor('transactions', ['type'=>$type,'t_date'=>$date,'wallet_id'=>$walletId,'category_id'=>$categoryId]);
        $stmt = $this->db->prepare(
            'UPDATE transactions SET wallet_id=?,category_id=?,amount_enc=?,description_enc=?,notes_enc=?,t_date=?,type=? WHERE id=? AND user_id=?');
        try {
            $stmt->execute([$walletId,$categoryId,
                Encryption::encrypt((string)$amount,$key,Encryption::aad('transactions',$id,'amount',$userId,$bind)),
                Encryption::encrypt($description,$key,Encryption::aad('transactions',$id,'description',$userId,$bind)),
                $notes!=='' ? Encryption::encrypt($notes,$key,Encryption::aad('transactions',$id,'notes',$userId,$bind)) : null,
                $date,$type,$id,$userId]);
        } catch (PDOException $e) {
            // ウォレット/カテゴリが同時に削除された場合の FK 違反は失敗として扱う
            if ((string)$e->getCode() === '23000') return false;
            throw $e;
        }
        if ($stmt->rowCount() === 0) {
            // 取引行自体が同時に削除された場合は失敗として扱う
            $chk = $this->db->prepare('SELECT 1 FROM transactions WHERE id=? AND user_id=?');
            $chk->execute([$id, $userId]);
            return (bool)$chk->fetchColumn();
        }
        return true;
    }

    public function delete(int $id, int $userId): bool {
        $stmt = $this->db->prepare('DELETE FROM transactions WHERE id=? AND user_id=?');
        $stmt->execute([$id,$userId]);
        return $stmt->rowCount() > 0;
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
        try {
            $dt = DateTime::createFromFormat('Y-m-d', $date);
        } catch (Throwable $e) {
            return null;
        }
        if (!$dt || $dt->format('Y-m-d') !== $date) return null;
        return $date;
    }

    public function exportAll(int $userId): array {
        // 3テーブルを同一スナップショットで読む（同時更新中でも矛盾したバックアップにしない）
        $own = !$this->db->inTransaction();
        if ($own && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        if ($own) $this->db->beginTransaction();
        try {
            $data = [
                'wallets'      => (new WalletModel())->getAll($userId),
                'categories'   => (new CategoryModel())->getAll($userId),
                'transactions' => (new TransactionModel())->getAll($userId),
            ];
            if ($own) $this->db->commit();
            return $data;
        } catch (Throwable $e) {
            if ($own) DbTx::safeRollback($this->db);
            throw $e;
        }
    }

    public function importTransactions(int $userId, array $rows): array {
        $wm = new WalletModel(); $cm = new CategoryModel(); $tm = new TransactionModel();
        $wallets    = $wm->getAll($userId); $categories = $cm->getAll($userId);
        // 同名ウォレットは曖昧なので取り込まない（カテゴリは名前|種別で区別する）
        $buildWMap = static function (array $ws): array {
            $m = []; $dup = [];
            foreach ($ws as $w) {
                $n = $w['name'];
                if (isset($m[$n])) $dup[$n] = true; else $m[$n] = (int)$w['id'];
            }
            return [$m, $dup];
        };
        [$wMap, $wDup] = $buildWMap($wallets);
        // 同名でも収入/支出は別カテゴリとして扱う。同名・同種別が複数ある場合は曖昧なので取り込まない
        $buildCMap = static function (array $cats): array {
            $m = []; $dup = [];
            foreach ($cats as $cc) {
                $k = $cc['name'] . '|' . $cc['type'];
                if (isset($m[$k])) $dup[$k] = true; else $m[$k] = (int)$cc['id'];
            }
            return [$m, $dup];
        };
        [$cMap, $cDup] = $buildCMap($categories);
        // エクスポート時の数式インジェクション対策（先頭 '）を往復で戻す
        $unsanitize = static function (string $v): string {
            return preg_match("/^'+\\s*[=+\\-@]/", $v) === 1 ? substr($v, 1) : $v;
        };
        $ok = 0; $err = 0; $newW = 0; $newC = 0;
        if (count($rows) > self::MAX_IMPORT_ROWS) throw new RuntimeException('行数が上限を超えています。');
        // 途中失敗で部分取り込み（再実行時の重複）が起きないよう、インポート全体を1トランザクションにする
        $own = !$this->db->inTransaction();
        if ($own && !$this->db->beginTransaction()) throw new RuntimeException('インポートを開始できませんでした。');
        try {
            foreach ($rows as $r) {
                // 不正な文字コード・非スカラー値の行は取り込まない（DBエラーや500を防ぐ）
                $bad = false;
                foreach ($r as $v) {
                    if (!is_scalar($v) || !mb_check_encoding((string)$v, 'UTF-8')) { $bad = true; break; }
                }
                if ($bad) { $err++; continue; }
                $dateRaw = trim((string)($r['date'] ?? ''));
                if ($dateRaw === '') $dateRaw = trim((string)($r['t_date'] ?? ''));
                if ($dateRaw === '') $dateRaw = trim((string)($r['日付'] ?? ''));
                $date   = $this->normalizeImportDate($dateRaw);
                $type   = trim((string)($r['type'] ?? $r['種別'] ?? ''));
                $amountRaw = preg_replace('/[,\s¥￥]/u', '', (string)($r['amount'] ?? $r['金額'] ?? '0'));
                $amountValid = preg_match('/^\d{1,9}$/', $amountRaw) === 1 && (int)$amountRaw >= 1;
                $amount = $amountValid ? (int)$amountRaw : 0;
                $desc   = mb_substr(trim($unsanitize((string)($r['description'] ?? $r['内容'] ?? ''))), 0, 1000);
                $notes  = mb_substr(trim($unsanitize((string)($r['notes'] ?? $r['メモ'] ?? ''))), 0, 2000);
                $wName  = mb_substr(trim($unsanitize((string)($r['wallet'] ?? $r['ウォレット'] ?? ''))), 0, 100);
                $cName  = mb_substr(trim($unsanitize((string)($r['category'] ?? $r['カテゴリ'] ?? ''))), 0, 50);
                if ($type==='収入') $type='income'; elseif ($type==='支出') $type='expense';
                if ($wName === '' || $cName === '') { $err++; continue; }
                if (!in_array($type,['income','expense'],true)||!$amountValid||!$date){$err++;continue;}
                if (isset($wDup[$wName])) { $err++; continue; } // 同名ウォレットは特定できない
                if (!isset($wMap[$wName])) {
                    if (++$newW > self::MAX_IMPORT_NEW_WALLETS) { $err++; continue; }
                    if (!$wm->create($userId,'cash',$wName)) { $err++; continue; }
                    $wallets=$wm->getAll($userId); [$wMap,$wDup]=$buildWMap($wallets);
                    if (isset($wDup[$wName]) || !isset($wMap[$wName])) { $err++; continue; }
                }
                $cKey = $cName . '|' . $type;
                if (isset($cDup[$cKey])) { $err++; continue; } // 同名・同種別カテゴリは特定できない
                if (!isset($cMap[$cKey])) {
                    if (++$newC > self::MAX_IMPORT_NEW_CATS) { $err++; continue; }
                    if (!$cm->create($userId,$cName,$type)) { $err++; continue; }
                    $categories=$cm->getAll($userId); [$cMap,$cDup]=$buildCMap($categories);
                    if (isset($cDup[$cKey]) || !isset($cMap[$cKey])) { $err++; continue; }
                }
                if ($tm->create($userId,$wMap[$wName],$cMap[$cKey],$amount,$desc,$notes,$date,$type)) $ok++; else $err++;
            }
            if ($own) $this->db->commit();
        } catch (Throwable $e) {
            if ($own) {
                try {
                    DbTx::safeRollback($this->db);
                } catch (Throwable $e2) {
                    appLog('error', 'import rollback failed: ' . get_class($e2));
                }
            }
            throw $e;
        }
        return ['ok'=>$ok,'err'=>$err];
    }

    public function deleteAllData(int $userId): void {
        $own = !$this->db->inTransaction();
        try {
            if ($own) $this->db->beginTransaction();
            // 「全データ削除」は家計簿データ（取引・ウォレット・カテゴリ）のみ。2FA・パスキー・信頼デバイス・設定は削除しない
            foreach (['transactions','wallets','categories'] as $tbl) {
                $this->db->prepare("DELETE FROM $tbl WHERE user_id=?")->execute([$userId]);
            }
            // 中断した移行の一時データ（暗号文）も残さない
            $this->db->prepare('DELETE FROM enc_migration_staging WHERE uid=?')->execute([$userId]);
            $this->db->prepare('DELETE FROM enc_migration_lock WHERE uid=?')->execute([$userId]);
            if ($own) $this->db->commit();
            Audit::log('delete_all_data', $userId);
        } catch (Throwable $e) {
            if ($own) DbTx::safeRollback($this->db);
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
            if ($own) DbTx::safeRollback($this->db);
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
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $rid = $this->find2faRowId($userId);
            if ($rid === null) {
                throw new RuntimeException('2FA設定が存在しません。');
            }
            $enc = Encryption::encrypt(json_encode($hashed), $key, Encryption::aad('user_2fa', $rid, 'backup_codes', $userId));
            $this->db->prepare('UPDATE user_2fa SET enabled=1, backup_codes_enc=? WHERE user_id=?')->execute([$enc, $userId]);
            // 2FA の秘密を（再）設定したら、以前の2FAを免除していた信頼済みデバイスは失効させる
            $this->db->prepare('DELETE FROM user_trusted_devices WHERE user_id=?')->execute([$userId]);
            Auth::resetOtpStep($userId); // 新しい秘密では使用済み step を引き継がない
            if ($own) $this->db->commit();
        } catch (Throwable $e) {
            if ($own) DbTx::safeRollback($this->db);
            throw $e;
        }
        Auth::clearTrustedDeviceCookie();
        Audit::log('totp_enabled', $userId);
        return $codes;
    }

    /**
     * バックアップコードだけを再生成する（TOTP秘密は変更しない）。
     * @return array 平文バックアップコード（この1回のみ表示用）
     */
    public function regenerateBackupCodes(int $userId): array {
        $key = Encryption::getSessionKey();
        if ($key === null) throw new RuntimeException('暗号化キーが取得できません。');
        $codes  = TOTP::generateBackupCodes(10);
        $hashed = array_map(fn($c) => password_hash($c, PASSWORD_ARGON2ID), $codes);
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $rid = $this->find2faRowId($userId);
            if ($rid === null) throw new RuntimeException('2FA設定が存在しません。');
            $enc = Encryption::encrypt(json_encode($hashed), $key, Encryption::aad('user_2fa', $rid, 'backup_codes', $userId));
            $st = $this->db->prepare('UPDATE user_2fa SET backup_codes_enc=? WHERE user_id=? AND enabled=1');
            $st->execute([$enc, $userId]);
            if ($st->rowCount() !== 1) throw new RuntimeException('2段階認証が有効ではありません。');
            if ($own) $this->db->commit();
        } catch (Throwable $e) {
            if ($own) DbTx::safeRollback($this->db);
            throw $e;
        }
        Audit::log('backup_codes_regenerated', $userId);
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
            if ($own) DbTx::safeRollback($this->db);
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
        $row['id']      = (int)$row['id'];
        $row['enabled'] = (int)$row['enabled'];
        // 無効化済みの行は秘密を復号しない（壊れた秘密でも「2FAなし」として扱い、再設定・ログインを可能にする）
        if ($row['enabled'] !== 1) {
            $row['secret'] = '';
            return $row;
        }
        $plain = $this->readCell((string)$row['secret_enc'], (int)$row['id'], 'secret', $userId);
        if ($plain === null || $plain === '') {
            throw new RuntimeException('データの復号に失敗しました（改ざんの可能性があります）。');
        }
        $row['secret'] = $plain;
        return $row;
    }

    /** バックアップコードで認証（使用したコードはその場で消費。更新後の一覧は新形式で保存） */
    public function verifyBackupCode(int $userId, string $code): bool {
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        // 外側トランザクションがある場合はそれを壊さない（commit/rollback は所有権があるときだけ）
        $own = !$this->db->inTransaction();
        try {
            if ($own) $this->db->beginTransaction();
            $sql = 'SELECT id, backup_codes_enc FROM user_2fa WHERE user_id=? AND enabled=1';
            // 行ロックは MySQL/MariaDB のみ（テスト用の SQLite 等では構文が無い）
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $sql .= ' FOR UPDATE';
            $stmt = $this->db->prepare($sql);
            $stmt->execute([$userId]);
            $row = $stmt->fetch();
            if (!$row || !$row['backup_codes_enc']) { if ($own) DbTx::safeRollback($this->db); return false; }
            $dec = $this->readCell((string)$row['backup_codes_enc'], (int)$row['id'], 'backup_codes', $userId);
            if ($dec === null) { if ($own) DbTx::safeRollback($this->db); return false; }
            $hashed = json_decode($dec, true);
            if (!is_array($hashed)) { if ($own) DbTx::safeRollback($this->db); return false; }
            $code = strtoupper((string)preg_replace('/[\s-]/', '', $code));
            foreach ($hashed as $i => $h) {
                if (is_string($h) && password_verify($code, $h)) {
                    unset($hashed[$i]);
                    $enc = Encryption::encrypt(json_encode(array_values($hashed)), $key, Encryption::aad('user_2fa', (int)$row['id'], 'backup_codes', $userId));
                    $this->db->prepare('UPDATE user_2fa SET backup_codes_enc=? WHERE user_id=?')->execute([$enc, $userId]);
                    if ($own) $this->db->commit();
                    Audit::log('backup_code_used', $userId);
                    return true;
                }
            }
            if ($own) DbTx::safeRollback($this->db);
            return false;
        } catch (Throwable $e) {
            if ($own) DbTx::safeRollback($this->db);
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

    public function setTrustedDeviceEnabled(int $userId, bool $val): bool {
        try {
            $this->db->prepare(
                'INSERT INTO user_settings (user_id,trusted_device_enabled) VALUES (?,?)
                 ON DUPLICATE KEY UPDATE trusted_device_enabled=?'
            )->execute([$userId,(int)$val,(int)$val]);
            return true;
        } catch (Exception $e) { return false; }
    }

    public function savePasskey(int $userId, string $credId, string $pubKey, int $signCount, string $devName=''): bool {
        $key = Encryption::getSessionKey();
        if ($key === null) return false;
        // 保存形式を base64url（パディングなし）に正規化する（旧データは照合側で両形式を受け付ける）
        $credId = rtrim(strtr(trim($credId), '+/', '-_'), '=');
        if ($credId === '' || strlen($credId) > 1364) return false;
        $signCount = max(0, $signCount);
        $own = !$this->db->inTransaction();
        try {
            if ($own) $this->db->beginTransaction();
            $this->db->prepare(
                'INSERT INTO user_passkeys (user_id,credential_id,public_key,sign_count,device_name_enc) VALUES (?,?,?,?,NULL)'
            )->execute([$userId,$credId,$pubKey,$signCount]);
            $newId = (int)$this->db->lastInsertId();
            if ($devName !== '') {
                $this->db->prepare('UPDATE user_passkeys SET device_name_enc=? WHERE id=? AND user_id=?')
                    ->execute([Encryption::encrypt($devName, $key, Encryption::aad('user_passkeys', $newId, 'device_name', $userId)), $newId, $userId]);
            }
            if ($own) $this->db->commit();
            return true;
        } catch (Exception $e) {
            if ($own) DbTx::safeRollback($this->db);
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
                // デバイス名は表示用。復号できなくても設定画面を壊さず、削除できるようにする
                $plain = $key === null ? null : Encryption::decrypt($r['device_name_enc'], $key, Encryption::aad('user_passkeys', (int)$r['id'], 'device_name', (int)$r['user_id']));
                $r['device_name'] = $plain ?? '（名称を復号できません）';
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
        $stmt = $this->db->prepare('DELETE FROM user_passkeys WHERE id=? AND user_id=?');
        $stmt->execute([$id,$userId]);
        return $stmt->rowCount() > 0;
    }

    /** credential_id の完全一致比較（MySQLは照合順序がciのためBINARY、他は既定でバイナリ比較） */
    private function credentialIdExpr(): string {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'BINARY credential_id' : 'credential_id';
    }

    public static function buildCredentialCandidates(string $credId = '', string $rawId = ''): array {
        $vals = [];
        foreach ([$credId, $rawId] as $src) {
            $s = trim((string)$src);
            if ($s !== '' && strlen($s) <= 1364) $vals[] = $s;
        }
        $add = static function(array &$arr, string $s): void {
            if ($s !== '' && !in_array($s, $arr, true)) $arr[] = $s;
        };
        foreach ($vals as $v) {
            $std = strtr($v, '-_', '+/');
            $stdNoPad = rtrim($std, '=');
            $stdPadded = str_pad($stdNoPad, (int)(ceil(strlen($stdNoPad) / 4) * 4), '=');
            $url = strtr($v, '+/', '-_');
            $urlNoPad = rtrim($url, '=');
            $add($vals, $std);
            $add($vals, $stdNoPad);
            $add($vals, $stdPadded);
            $add($vals, $url);
            $add($vals, $urlNoPad);
        }
        return $vals;
    }

    public function findByCredentialAny(string $credId = '', string $rawId = '', ?int $userId = null): ?array {
        $cands = self::buildCredentialCandidates($credId, $rawId);
        if (!$cands) return null;
        $ph = implode(',', array_fill(0, count($cands), '?'));
        $sql = 'SELECT * FROM user_passkeys WHERE ' . $this->credentialIdExpr() . " IN ($ph)";
        $params = $cands;
        if ($userId !== null) { $sql .= ' AND user_id=?'; $params[] = $userId; }
        $sql .= ' LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch() ?: null;
    }

    public function updateSignCount(string $credId, int $count, ?int $userId = null): void {
        $expr = $this->credentialIdExpr();
        if ($userId !== null) {
            $this->db->prepare("UPDATE user_passkeys SET sign_count=?,last_used_at=? WHERE {$expr}=? AND user_id=?")
                ->execute([$count,date('Y-m-d H:i:s'),$credId,$userId]);
        } else {
            $this->db->prepare("UPDATE user_passkeys SET sign_count=?,last_used_at=? WHERE {$expr}=?")
                ->execute([$count,date('Y-m-d H:i:s'),$credId]);
        }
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
        $own = !$this->db->inTransaction();
        try {
            if ($own) $this->db->beginTransaction();
            $this->db->prepare(
                'INSERT INTO user_trusted_devices (user_id,selector,token_hash,device_name_enc,expires_at) VALUES (?,?,?,?,?)'
            )->execute([$userId, $selector, $tokenHash, '', $expiresAt]);
            $newId = (int)$this->db->lastInsertId();
            $this->db->prepare('UPDATE user_trusted_devices SET device_name_enc=? WHERE id=? AND user_id=?')
                ->execute([Encryption::encrypt($deviceName, $key, Encryption::aad('user_trusted_devices', $newId, 'device_name', $userId)), $newId, $userId]);
            if ($own) $this->db->commit();
            return true;
        } catch (Exception $e) {
            if ($own) DbTx::safeRollback($this->db);
            appLog('error', 'TrustedDeviceModel::create: '.$e->getMessage());
            return false;
        }
    }

    public function findValidBySelector(int $userId, string $selector): ?array {
        // NOW() ではなく PHP 側の時刻で比較する（DBとPHPのタイムゾーン差異で期限がずれないように）
        $stmt = $this->db->prepare(
            'SELECT * FROM user_trusted_devices WHERE user_id=? AND selector=? AND expires_at > ? LIMIT 1'
        );
        $stmt->execute([$userId, $selector, date('Y-m-d H:i:s')]);
        return $stmt->fetch() ?: null;
    }

    public function touch(int $id): void {
        $this->db->prepare('UPDATE user_trusted_devices SET last_used_at=? WHERE id=?')->execute([date('Y-m-d H:i:s'), $id]);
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
                // デバイス名は表示用。復号できなくても設定画面を壊さず、削除できるようにする
                $plain = $key === null ? null : Encryption::decrypt($r['device_name_enc'], $key, Encryption::aad('user_trusted_devices', (int)$r['id'], 'device_name', (int)$r['user_id']));
                $r['device_name'] = $plain ?? '（名称を復号できません）';
            }
            return $r;
        }, $stmt->fetchAll());
    }

    public function deleteById(int $id, int $userId): bool {
        $stmt = $this->db->prepare('DELETE FROM user_trusted_devices WHERE id=? AND user_id=?');
        $stmt->execute([$id, $userId]);
        return $stmt->rowCount() > 0;
    }
}
