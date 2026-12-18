<?php
/**
 * 旧形式 → 新形式(v3) データ移行ゲート
 *
 * 位置づけ: ログイン（パスワード＋2FA）完了後、ホーム画面へ入る前に1回だけ実行される。
 * 管理者は復号できないため、移行は「ユーザー自身のログイン時」にそのユーザーのデータだけを対象に行う。
 *
 * 安全設計（旧実装の「その場で上書き→失敗したら戻す」方式をやめ、以下に変更）:
 *   1. 変換結果は enc_migration_staging に積むだけ。本番テーブルは最後の入れ替えまで一切変更しない。
 *      → どこで失敗・中断しても本番データは移行前のまま（復元処理そのものが不要）。
 *   2. 各セルで「旧鍵で復号 → 新鍵で暗号化 → 新鍵で復号し直し → 元の平文と全文一致(===)」を確認してから積む。
 *   3. 入れ替えは単一のDBトランザクション。コミット直前に、全セルについて
 *      「旧暗号文の復号結果」と「DB上の新暗号文の復号結果」を再度 === で全文照合する。
 *      1セルでも不一致・欠落・競合があれば ROLLBACK（全て移行前のまま）。
 *   4. 成功時のみ、同一トランザクション内で旧暗号文(staging)を削除し users.enc_fmt=3 と形式MACを書く。
 *   5. 失敗しても「旧形式のままホームに入る」道は無い（旧形式モードを残すと下位互換経路が恒久化するため）。
 *      データは無傷のまま、再試行できる。
 */
final class MigrationGate {
    /** [テーブル, フィールド, カラム] */
    public const SPEC = [
        ['wallets',              'name',         'name_enc'        ],
        ['wallets',              'gift_number',  'gift_number_enc' ],
        ['categories',           'name',         'name_enc'        ],
        ['transactions',         'amount',       'amount_enc'      ],
        ['transactions',         'description',  'description_enc' ],
        ['transactions',         'notes',        'notes_enc'       ],
        ['user_2fa',             'secret',       'secret_enc'      ],
        ['user_2fa',             'backup_codes', 'backup_codes_enc'],
        ['user_passkeys',        'device_name',  'device_name_enc' ],
        ['user_trusted_devices', 'device_name',  'device_name_enc' ],
    ];
    private const BATCH_CELLS = 300;  // 1リクエストでステージングするセル数
    private const VERIFY_CHUNK = 500; // コミット前検証の読み出し単位
    private const LOCK_TTL = 600;     // 最終活動から10分でロック失効

    private PDO $db;
    private int $uid;
    private string $newKey;
    private string $legacyKey;
    private string $lockToken = '';

    private const LEGACY_COND = "{col} IS NOT NULL AND {col} <> '' AND {col} NOT LIKE 'v3:%'";
    /** NOT NULL 列（空文字セルは移行時に明示エラーにする） */
    private const NON_NULLABLE = [
        ['wallets', 'name_enc'], ['categories', 'name_enc'],
        ['transactions', 'amount_enc'], ['transactions', 'description_enc'],
        ['user_2fa', 'secret_enc'],
    ];

    public function __construct() {
        $this->db  = Database::getInstance();
        $this->uid = (int)($_SESSION['pending_uid'] ?? 0);
        $this->newKey    = (string)Vault::get('pending_enc_key');
        $this->legacyKey = (string)Vault::get('pending_legacy_key');
        $this->lockToken = (string)($_SESSION['mig_lock_token'] ?? '');
        if ($this->uid <= 0 || $this->newKey === '' || $this->legacyKey === '') {
            throw new RuntimeException('移行ゲートの前提条件を満たしていません。');
        }
    }

    private static function cond(string $col, string $tbl = ''): string {
        $c = str_replace('{col}', $col, self::LEGACY_COND);
        // 無効化済みの2FA行は移行対象外（壊れた秘密で移行全体を止めない）
        if ($tbl === 'user_2fa') $c .= ' AND enabled = 1';
        return $c;
    }

    /** 開始: ロック取得 → 前回の積み残しを破棄 → 対象セル数を数える */
    public function init(): array {
        if (!$this->acquireLock()) return ['ok'=>true,'busy'=>true];
        $this->clearStaging();
        // 旧版の障害で残った「NOT NULL 列なのに空文字」のセルは黙って飛ばさず明示エラーにする
        $empty = 0;
        foreach (self::NON_NULLABLE as [$tbl, $col]) {
            $extra = $tbl === 'user_2fa' ? ' AND enabled=1' : '';
            $st = $this->db->prepare("SELECT COUNT(*) FROM {$tbl} WHERE user_id=?{$extra} AND {$col}=''");
            $st->execute([$this->uid]);
            $empty += (int)$st->fetchColumn();
        }
        if ($empty > 0) {
            Audit::log('migration_failed', $this->uid, 'empty required cells');
            $this->releaseLock();
            return ['ok'=>true,'failed'=>true,'reason'=>'empty'];
        }
        $total = 0;
        foreach (self::SPEC as [$tbl, , $col]) {
            $st = $this->db->prepare("SELECT COUNT(*) FROM {$tbl} WHERE user_id=? AND " . self::cond($col, $tbl));
            $st->execute([$this->uid]);
            $total += (int)$st->fetchColumn();
        }
        $_SESSION['mig_state'] = ['total'=>$total, 'done'=>0, 'spec'=>0, 'cursor'=>0, 'staged'=>($total === 0)];
        unset($_SESSION['mig_failed']);
        Audit::log('migration_start', $this->uid, "cells=$total");
        return ['ok'=>true,'total'=>$total,'done'=>0,'complete'=>($total === 0)];
    }

    /** ステージング（本番テーブルは変更しない） */
    public function batch(): array {
        $state = $_SESSION['mig_state'] ?? null;
        if (!is_array($state) || !$this->holdLock()) return ['ok'=>true,'busy'=>true];
        if (!empty($_SESSION['mig_failed'])) return $this->failResult('previous');
        $this->heartbeat();

        $budget = self::BATCH_CELLS;
        try {
            $this->db->beginTransaction(); // ステージング書込み用（本番には触れない）
            while ($budget > 0 && $state['spec'] < count(self::SPEC)) {
                [$tbl, $field, $col] = self::SPEC[$state['spec']];
                $st = $this->db->prepare(
                    "SELECT id, {$col} AS enc_val" . Encryption::bindColumns($tbl) .
                    " FROM {$tbl} WHERE user_id=? AND id>? AND " . self::cond($col, $tbl) .
                    " ORDER BY id LIMIT " . (int)$budget);
                $st->execute([$this->uid, (int)$state['cursor']]);
                $rows = $st->fetchAll();
                if (!$rows) { $state['spec']++; $state['cursor'] = 0; continue; }

                $ins = $this->db->prepare('INSERT INTO enc_migration_staging (uid,tbl,pk,fld,old_enc,new_enc) VALUES (?,?,?,?,?,?)');
                foreach ($rows as $r) {
                    $rid = (int)$r['id'];
                    $old = (string)$r['enc_val'];
                    $plain = LegacyCrypto::decrypt($old, $this->legacyKey, $rid, $tbl, $field, $this->uid);
                    if ($plain === null) return $this->abort("decrypt {$tbl}.{$field}#{$rid}", 'decrypt');
                    $aad = Encryption::aad($tbl, $rid, $field, $this->uid, Encryption::bindFor($tbl, $r));
                    $new = Encryption::encrypt($plain, $this->newKey, $aad);
                    // 新暗号文を復号し直し、元の平文と「全文一致」することを確認してから積む
                    $back = Encryption::decrypt($new, $this->newKey, $aad);
                    if ($back === null || $back !== $plain) return $this->abort("roundtrip {$tbl}.{$field}#{$rid}", 'verify');
                    $ins->execute([$this->uid, $tbl, $rid, $field, $old, $new]);
                    $state['cursor'] = $rid;
                    $state['done']++;
                    $budget--;
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            DbTx::safeRollback($this->db);
            return $this->abort('batch exception ' . get_class($e) . ': ' . $e->getMessage(), 'system');
        }
        $complete = $state['spec'] >= count(self::SPEC);
        $state['staged'] = $complete;
        $_SESSION['mig_state'] = $state;
        return ['ok'=>true,'total'=>$state['total'],'done'=>$state['done'],'complete'=>$complete,'failed'=>false];
    }

    /** 確定: 単一トランザクションで入れ替え → 全文照合 → 旧データ破棄 → 形式フラグ。失敗は全ROLLBACK */
    public function commit(): array {
        $state = $_SESSION['mig_state'] ?? null;
        if (!is_array($state) || !$this->holdLock()) return ['ok'=>true,'busy'=>true];
        if (!empty($_SESSION['mig_failed']) || empty($state['staged'])) return $this->failResult('not-staged');
        @set_time_limit(0);

        $swapped = 0; $verified = 0;
        try {
            $this->db->beginTransaction();

            // commit 中はロック行を保持する（TTL切れで別セッションに staging を消されないように）
            $lockSql = 'SELECT token FROM enc_migration_lock WHERE uid=?';
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $lockSql .= ' FOR UPDATE';
            $lockSt = $this->db->prepare($lockSql);
            $lockSt->execute([$this->uid]);
            if ((string)$lockSt->fetchColumn() !== $this->lockToken) {
                return $this->abort('lock lost before commit', 'conflict');
            }
            $this->db->prepare('UPDATE enc_migration_lock SET taken_at=? WHERE uid=?')->execute([time(), $this->uid]);

            // (a) 本番側の旧形式セル数 = ステージング件数 でなければ（積み残し/増加）中止
            $live = 0;
            foreach (self::SPEC as [$tbl, , $col]) {
                $st = $this->db->prepare("SELECT COUNT(*) FROM {$tbl} WHERE user_id=? AND " . self::cond($col, $tbl));
                $st->execute([$this->uid]);
                $live += (int)$st->fetchColumn();
            }
            $st = $this->db->prepare('SELECT COUNT(*) FROM enc_migration_staging WHERE uid=?');
            $st->execute([$this->uid]);
            $staged = (int)$st->fetchColumn();
            if ($live !== $staged || $staged !== (int)$state['done']) {
                return $this->abort("count mismatch live=$live staged=$staged done={$state['done']}", 'conflict');
            }

            // (b) 入れ替え: 旧暗号文が「ステージ時と同一」の場合のみ更新（compare-and-swap）
            $last = 0;
            while (true) {
                $st = $this->db->prepare('SELECT sid,tbl,pk,fld,old_enc,new_enc FROM enc_migration_staging WHERE uid=? AND sid>? ORDER BY sid LIMIT ' . self::VERIFY_CHUNK);
                $st->execute([$this->uid, $last]);
                $rows = $st->fetchAll();
                if (!$rows) break;
                foreach ($rows as $r) {
                    $col = $this->colOf((string)$r['tbl'], (string)$r['fld']);
                    $up = $this->db->prepare("UPDATE {$r['tbl']} SET {$col}=? WHERE id=? AND user_id=? AND {$col}=?");
                    $up->execute([$r['new_enc'], (int)$r['pk'], $this->uid, $r['old_enc']]);
                    if ($up->rowCount() !== 1) return $this->abort("cas {$r['tbl']}.{$r['fld']}#{$r['pk']}", 'conflict');
                    $swapped++;
                    $last = (int)$r['sid'];
                }
            }

            // (c) コミット前の最終検証: 旧暗号文の復号結果 === DB上の新暗号文の復号結果（全セル・全文一致）
            $last = 0;
            while (true) {
                $st = $this->db->prepare('SELECT sid,tbl,pk,fld,old_enc,new_enc FROM enc_migration_staging WHERE uid=? AND sid>? ORDER BY sid LIMIT ' . self::VERIFY_CHUNK);
                $st->execute([$this->uid, $last]);
                $rows = $st->fetchAll();
                if (!$rows) break;
                foreach ($rows as $r) {
                    $tbl = (string)$r['tbl']; $fld = (string)$r['fld']; $pk = (int)$r['pk'];
                    $col = $this->colOf($tbl, $fld);
                    $q = $this->db->prepare("SELECT {$col} AS enc_val" . Encryption::bindColumns($tbl) . " FROM {$tbl} WHERE id=? AND user_id=?");
                    $q->execute([$pk, $this->uid]);
                    $row = $q->fetch();
                    if (!$row || (string)$row['enc_val'] !== (string)$r['new_enc']) return $this->abort("readback {$tbl}.{$fld}#{$pk}", 'verify');
                    $oldPlain = LegacyCrypto::decrypt((string)$r['old_enc'], $this->legacyKey, $pk, $tbl, $fld, $this->uid);
                    $newPlain = Encryption::decrypt((string)$row['enc_val'], $this->newKey,
                        Encryption::aad($tbl, $pk, $fld, $this->uid, Encryption::bindFor($tbl, $row)));
                    if ($oldPlain === null || $newPlain === null || $oldPlain !== $newPlain) {
                        return $this->abort("final-compare {$tbl}.{$fld}#{$pk}", 'verify');
                    }
                    $verified++;
                    $last = (int)$r['sid'];
                }
            }
            if ($verified !== $staged || $swapped !== $staged) return $this->abort("verify count $verified/$swapped/$staged", 'verify');

            // (d) 旧形式セルが1つも残っていないこと
            foreach (self::SPEC as [$tbl, , $col]) {
                $st = $this->db->prepare("SELECT COUNT(*) FROM {$tbl} WHERE user_id=? AND " . self::cond($col, $tbl));
                $st->execute([$this->uid]);
                if ((int)$st->fetchColumn() !== 0) return $this->abort("legacy remains in {$tbl}", 'verify');
            }

            // (e) 旧データ破棄 + 形式フラグ（同一トランザクション）
            $this->db->prepare('DELETE FROM enc_migration_staging WHERE uid=?')->execute([$this->uid]);
            $up = $this->db->prepare('UPDATE users SET enc_fmt=?, fmt_mac=? WHERE id=? AND enc_fmt<>?');
            $up->execute([Auth::FMT_CURRENT, Encryption::formatMac($this->newKey, $this->uid), $this->uid, Auth::FMT_CURRENT]);
            if ($up->rowCount() !== 1) {
                // 既に別経路で移行済みなら、鍵が一致することを確認して成功扱い（再試行の冪等性）
                $chk = $this->db->prepare('SELECT enc_fmt, fmt_mac FROM users WHERE id=?');
                $chk->execute([$this->uid]);
                $urow = $chk->fetch();
                if (!$urow || (int)$urow['enc_fmt'] !== Auth::FMT_CURRENT
                    || !hash_equals(Encryption::formatMac($this->newKey, $this->uid), (string)$urow['fmt_mac'])) {
                    return $this->abort('users.enc_fmt update', 'conflict');
                }
            }

            $this->db->commit();
        } catch (Throwable $e) {
            DbTx::safeRollback($this->db);
            return $this->abort('commit exception ' . get_class($e) . ': ' . $e->getMessage(), 'system');
        }

        Audit::log('migration_ok', $this->uid, "cells=$verified");
        $this->releaseLock();
        $_SESSION['pending_fmt'] = Auth::FMT_CURRENT;
        unset($_SESSION['migrate_gate'], $_SESSION['mig_state'], $_SESSION['mig_lock_token'], $_SESSION['mig_failed']);
        if (!Auth::completeFromPending()) {
            // DBは移行済み。ログインだけやり直せば良い
            return ['ok'=>true,'failed'=>false,'relogin'=>true,'cells'=>$verified,'redirect'=>'index.php?page=login'];
        }
        return ['ok'=>true,'failed'=>false,'cells'=>$verified,'redirect'=>'index.php?page=dashboard'];
    }

    /* ---------- 内部 ---------- */

    private function colOf(string $tbl, string $fld): string {
        foreach (self::SPEC as [$t, $f, $c]) if ($t === $tbl && $f === $fld) return $c;
        throw new RuntimeException('未定義の移行対象です。');
    }

    /** 失敗: 本番変更はロールバック済み。積み残しも破棄し、サーバログには詳細（セルの位置のみ・平文なし） */
    private function abort(string $detail, string $reason): array {
        DbTx::safeRollback($this->db);
        appLog('error', "migration aborted uid={$this->uid}: $detail");
        Audit::log('migration_failed', $this->uid, $reason);
        $this->clearStaging();
        $_SESSION['mig_failed'] = true;
        $this->releaseLock();
        return $this->failResult($reason);
    }

    private function failResult(string $reason): array {
        return ['ok'=>true,'failed'=>true,'reason'=>$reason];
    }

    private function clearStaging(): void {
        try { $this->db->prepare('DELETE FROM enc_migration_staging WHERE uid=?')->execute([$this->uid]); }
        catch (Throwable $e) { appLog('error', 'clearStaging: ' . get_class($e)); }
    }

    /** 同一ユーザーの並行移行を排除（トークンはセッションに保持し、リクエストをまたいで同一所有者と判定） */
    private function acquireLock(): bool {
        try {
            $now = time();
            $this->db->prepare('DELETE FROM enc_migration_lock WHERE taken_at < ?')->execute([$now - self::LOCK_TTL]);
            $token = bin2hex(random_bytes(16));
            try {
                $this->db->prepare('INSERT INTO enc_migration_lock (uid, token, taken_at) VALUES (?,?,?)')
                    ->execute([$this->uid, $token, $now]);
                $this->lockToken = $token;
                $_SESSION['mig_lock_token'] = $token;
                return true;
            } catch (PDOException $e) {
                // 既にロック行がある: 自分が保持している場合だけ続行
                if ($this->holdLock()) return true;
                return false;
            }
        } catch (Throwable $e) {
            appLog('error', 'acquireLock: ' . get_class($e));
            return false;
        }
    }
    private function holdLock(): bool {
        if ($this->lockToken === '') return false;
        try {
            $st = $this->db->prepare('SELECT COUNT(*) FROM enc_migration_lock WHERE uid=? AND token=?');
            $st->execute([$this->uid, $this->lockToken]);
            return (int)$st->fetchColumn() > 0;
        } catch (Throwable $e) { return false; }
    }
    private function heartbeat(): void {
        try { $this->db->prepare('UPDATE enc_migration_lock SET taken_at=? WHERE uid=? AND token=?')->execute([time(), $this->uid, $this->lockToken]); }
        catch (Throwable $e) { /* best effort */ }
    }
    private function releaseLock(): void {
        if ($this->lockToken === '') return;
        try { $this->db->prepare('DELETE FROM enc_migration_lock WHERE uid=? AND token=?')->execute([$this->uid, $this->lockToken]); }
        catch (Throwable $e) { /* best effort */ }
        $this->lockToken = '';
        unset($_SESSION['mig_lock_token']);
    }
}
