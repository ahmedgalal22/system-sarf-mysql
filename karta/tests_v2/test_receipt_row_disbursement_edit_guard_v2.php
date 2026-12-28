<?php
/**
 * test_receipt_row_disbursement_edit_guard_v2.php
 *
 * Standalone stateful synthetic-PDO regression suite for:
 *   - Independent row-level disbursement edit/delete protection (cases 1-12)
 *   - Concurrency, atomicity, and transaction rollback (cases 13-17)
 *   - Receipt-level paid-receipt editing guard + notes-only compatibility (cases 18-19)
 *   - Payment & disbursement movement execution dates in Africa/Cairo
 *     using a deterministic injected clock (cases 20-27)
 *
 * Run with:
 *   php karta/tests_v2/test_receipt_row_disbursement_edit_guard_v2.php
 *
 * No MariaDB connection is used.
 */

require_once __DIR__ . '/../repositories/ReceiptRepository.php';
require_once __DIR__ . '/../repositories/TreasuryRepository2.php';
require_once __DIR__ . '/../repositories/VehicleLedgerRepository.php';
require_once __DIR__ . '/../repositories/OfficeRepository.php';
require_once __DIR__ . '/../repositories/VehicleOwnerRepository.php';

function guardAssert(bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
}

final class GuardStmt extends PDOStatement {
    private GuardPDO $db;
    private string $query;
    private array $rows = [];
    private int $affected = 0;

    public function __construct(GuardPDO $db, string $query) {
        $this->db = $db;
        $this->query = $query;
    }

    public function execute(?array $params = null): bool {
        $res = $this->db->runQuery($this->query, $params ?? []);
        $this->rows = $res['rows'];
        $this->affected = $res['affected'];
        return true;
    }

    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0
    ): mixed {
        return $this->rows[0] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        return $this->rows;
    }

    public function rowCount(): int {
        return $this->affected;
    }
}

final class GuardPDO extends PDO {
    public array $receipts = [];
    public array $treasury = [];
    public array $ledger = [];
    public array $offices = [];
    public array $owners = [];
    public int $nextTreasuryId = 1;
    public int $nextLedgerId = 1;
    public int $lastInsert = 0;
    public int $tick = 1;
    public array $mutationLog = [];
    public bool $inTx = false;
    /** @var array|null */
    private ?array $snapshot = null;

    public function __construct() {
        // Intentionally skip parent::__construct() — synthetic in-memory PDO.
    }

    public function beginTransaction(): bool {
        if ($this->inTx) {
            throw new RuntimeException('Nested transaction not supported');
        }
        $this->inTx = true;
        $this->snapshot = [
            'receipts'       => $this->receipts,
            'treasury'       => $this->treasury,
            'ledger'         => $this->ledger,
            'nextTreasuryId' => $this->nextTreasuryId,
            'nextLedgerId'   => $this->nextLedgerId,
            'lastInsert'     => $this->lastInsert,
            'tick'           => $this->tick,
            'mutationLog'    => $this->mutationLog,
        ];
        return true;
    }

    public function commit(): bool {
        if (!$this->inTx) {
            throw new RuntimeException('commit without active transaction');
        }
        $this->inTx = false;
        $this->snapshot = null;
        return true;
    }

    public function rollBack(): bool {
        if (!$this->inTx) {
            throw new RuntimeException('rollBack without active transaction');
        }
        if ($this->snapshot !== null) {
            $this->receipts = $this->snapshot['receipts'];
            $this->treasury = $this->snapshot['treasury'];
            $this->ledger = $this->snapshot['ledger'];
            $this->nextTreasuryId = $this->snapshot['nextTreasuryId'];
            $this->nextLedgerId = $this->snapshot['nextLedgerId'];
            $this->lastInsert = $this->snapshot['lastInsert'];
            $this->tick = $this->snapshot['tick'];
            $this->mutationLog = $this->snapshot['mutationLog'];
        }
        $this->inTx = false;
        $this->snapshot = null;
        return true;
    }

    public function inTransaction(): bool {
        return $this->inTx;
    }

    public function lastInsertId(?string $name = null): string|false {
        return (string)$this->lastInsert;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false {
        if (preg_match('/\bFOR\s+UPDATE\b/i', $query) === 1 && !$this->inTx) {
            throw new RuntimeException('FOR UPDATE executed outside transaction: ' . $query);
        }
        return new GuardStmt($this, $query);
    }

    private function nextTimestamp(): string {
        $ms = str_pad((string)($this->tick++ % 1000), 3, '0', STR_PAD_LEFT);
        return '2026-12-20 10:00:00.' . $ms;
    }

    private static function matchLike(string $value, string $pattern): bool {
        $regex = '/^' . str_replace('%', '.*', preg_quote($pattern, '/')) . '$/s';
        return preg_match($regex, $value) === 1;
    }

    public function runQuery(string $rawSql, array $params): array {
        $sql = preg_replace('/\s+/', ' ', trim($rawSql)) ?? trim($rawSql);

        // ── OFFICES ─────────────────────────────────────────────────────
        if (stripos($sql, 'FROM offices') !== false) {
            $u = $params[':u'] ?? null;
            $out = array_values(array_filter($this->offices, function ($o) use ($u) {
                return ($o['deleted_at'] ?? null) === null && ($u === null || $o['username'] === $u);
            }));
            return ['rows' => $out, 'affected' => count($out)];
        }

        // ── VEHICLE OWNERS ──────────────────────────────────────────────
        if (stripos($sql, 'FROM vehicle_owners') !== false) {
            $id = isset($params[':id']) ? (int)$params[':id'] : null;
            $uuid = $params[':uuid'] ?? null;
            $u = $params[':u'] ?? null;
            $out = array_values(array_filter($this->owners, function ($o) use ($id, $uuid, $u) {
                if (($o['deleted_at'] ?? null) !== null) return false;
                if ($id !== null && (int)$o['id'] !== $id) return false;
                if ($uuid !== null && (string)($o['uuid'] ?? '') !== (string)$uuid) return false;
                if ($u !== null && $o['username'] !== $u) return false;
                return true;
            }));
            return ['rows' => $out, 'affected' => count($out)];
        }

        // ── RECEIPTS SELECT ─────────────────────────────────────────────
        if (preg_match('/^SELECT \* FROM receipts WHERE id = :id/i', $sql) === 1) {
            $id = (int)($params[':id'] ?? 0);
            $r = $this->receipts[$id] ?? null;
            if (!$r || ($r['deleted_at'] ?? null) !== null) {
                return ['rows' => [], 'affected' => 0];
            }
            return ['rows' => [$r], 'affected' => 1];
        }

        // ── RECEIPTS UPDATE ─────────────────────────────────────────────
        if (preg_match('/^UPDATE receipts SET (.+) WHERE id = :id$/i', $sql, $m) === 1) {
            $id = (int)($params[':id'] ?? 0);
            guardAssert(isset($this->receipts[$id]), "Receipt {$id} must exist for UPDATE");
            $assignments = explode(',', $m[1]);
            foreach ($assignments as $assign) {
                $assign = trim($assign);
                if (preg_match('/^`?([a-z_]+)`?\s*=\s*NOW\(3\)$/i', $assign, $am) === 1) {
                    $this->receipts[$id][$am[1]] = $this->nextTimestamp();
                } elseif (preg_match('/^`?([a-z_]+)`?\s*=\s*(:[a-z_]+)$/i', $assign, $am) === 1) {
                    $this->receipts[$id][$am[1]] = $params[$am[2]] ?? null;
                }
            }
            $this->mutationLog[] = ['op' => 'update_receipt', 'id' => $id];
            return ['rows' => [], 'affected' => 1];
        }

        // ── TREASURY SELECT ─────────────────────────────────────────────
        if (stripos($sql, 'FROM treasury') !== false && stripos($sql, 'SELECT ') === 0) {
            $out = array_values(array_filter($this->treasury, function ($t) use ($sql, $params) {
                if (($t['deleted_at'] ?? null) !== null) return false;
                if (isset($params[':id']) && (int)$t['id'] !== (int)$params[':id']) return false;
                if (isset($params[':u']) && $t['username'] !== $params[':u']) return false;
                if (isset($params[':rid']) && (string)$t['reference_id'] !== (string)$params[':rid']) return false;
                if (isset($params[':rt']) && (string)$t['reference_type'] !== (string)$params[':rt']) return false;
                if (isset($params[':pfx']) && !self::matchLike((string)$t['reference_id'], (string)$params[':pfx'])) return false;
                if (stripos($sql, 'is_reversed = 0') !== false && (int)$t['is_reversed'] !== 0) return false;
                return true;
            }));
            return ['rows' => $out, 'affected' => count($out)];
        }

        // ── TREASURY INSERT ─────────────────────────────────────────────
        if (stripos($sql, 'INSERT INTO treasury') === 0) {
            $id = $this->nextTreasuryId++;
            $ts = $this->nextTimestamp();
            $this->treasury[$id] = [
                'id'             => $id,
                'uuid'           => $params[':uuid'] ?? null,
                'username'       => $params[':username'] ?? null,
                'type'           => $params[':type'] ?? null,
                'effect'         => $params[':effect'] ?? null,
                'account_type'   => $params[':account_type'] ?? 'cash',
                'entry_type'     => $params[':entry_type'] ?? null,
                'amount'         => (int)($params[':amount'] ?? 0),
                'reference_type' => $params[':reference_type'] ?? null,
                'reference_id'   => $params[':reference_id'] ?? null,
                'client_id'      => $params[':client_id'] ?? null,
                'client_type'    => $params[':client_type'] ?? null,
                'client_name'    => $params[':client_name'] ?? null,
                'agent_id'       => $params[':agent_id'] ?? null,
                'receipt_number' => $params[':receipt_number'] ?? null,
                'date'           => $params[':date'] ?? null,
                'applied_at'     => $params[':applied_at'] ?? null,
                'description'    => $params[':description'] ?? null,
                'note'           => $params[':note'] ?? null,
                'is_reversed'    => (int)($params[':is_reversed'] ?? 0),
                'reversed_at'    => null,
                'reversed_by'    => null,
                'created_by'     => $params[':created_by'] ?? null,
                'created_at'     => $ts,
                'updated_at'     => $ts,
                'deleted_at'     => null,
            ];
            $this->lastInsert = $id;
            $this->mutationLog[] = ['op' => 'insert_treasury', 'id' => $id, 'ref_type' => $params[':reference_type'], 'ref_id' => $params[':reference_id']];
            return ['rows' => [], 'affected' => 1];
        }

        // ── TREASURY REVERSE ────────────────────────────────────────────
        if (stripos($sql, 'UPDATE treasury') === 0 && stripos($sql, 'is_reversed = 1') !== false) {
            $count = 0;
            foreach ($this->treasury as $id => $t) {
                if (($t['deleted_at'] ?? null) !== null || (int)$t['is_reversed'] !== 0) continue;
                if (isset($params[':u']) && $t['username'] !== $params[':u']) continue;
                if ((string)$t['reference_id'] !== (string)($params[':rid'] ?? '')) continue;
                if ((string)$t['reference_type'] !== (string)($params[':rt'] ?? '')) continue;
                $this->treasury[$id]['is_reversed'] = 1;
                $this->treasury[$id]['reversed_at'] = $params[':now'] ?? $this->nextTimestamp();
                $this->treasury[$id]['reversed_by'] = $params[':rev_by'] ?? ($params[':u'] ?? null);
                $this->treasury[$id]['updated_at'] = $this->nextTimestamp();
                $count++;
                $this->mutationLog[] = ['op' => 'reverse_treasury', 'id' => $id, 'ref_type' => $t['reference_type'], 'ref_id' => $t['reference_id']];
            }
            return ['rows' => [], 'affected' => $count];
        }

        // ── VEHICLE LEDGER SELECT ───────────────────────────────────────
        if (stripos($sql, 'FROM vehicle_ledger') !== false && stripos($sql, 'SELECT ') === 0) {
            $out = array_values(array_filter($this->ledger, function ($l) use ($sql, $params) {
                if (($l['deleted_at'] ?? null) !== null) return false;
                if (isset($params[':id']) && (int)$l['id'] !== (int)$params[':id']) return false;
                if (isset($params[':u']) && $l['username'] !== $params[':u']) return false;
                if (isset($params[':rid']) && (string)$l['reference_id'] !== (string)$params[':rid']) return false;
                if (isset($params[':rt']) && (string)$l['reference_type'] !== (string)$params[':rt']) return false;
                if (isset($params[':pfx']) && !self::matchLike((string)$l['reference_id'], (string)$params[':pfx'])) return false;
                if (stripos($sql, 'is_reversed = 0') !== false && (int)$l['is_reversed'] !== 0) return false;
                return true;
            }));
            return ['rows' => $out, 'affected' => count($out)];
        }

        // ── VEHICLE LEDGER INSERT ───────────────────────────────────────
        if (stripos($sql, 'INSERT INTO vehicle_ledger') === 0) {
            $id = $this->nextLedgerId++;
            $ts = $this->nextTimestamp();
            $this->ledger[$id] = [
                'id'                 => $id,
                'uuid'               => $params[':uuid'] ?? null,
                'username'           => $params[':username'] ?? null,
                'vehicle_id'         => $params[':vehicle_id'] ?? null,
                'vehicle_plate'      => $params[':vehicle_plate'] ?? null,
                'vehicle_owner_id'   => $params[':vehicle_owner_id'] ?? null,
                'vehicle_owner_name' => $params[':vehicle_owner_name'] ?? null,
                'client_id'          => $params[':client_id'] ?? null,
                'client_type'        => $params[':client_type'] ?? null,
                'client_name'        => $params[':client_name'] ?? null,
                'type'               => $params[':type'] ?? null,
                'effect'             => $params[':effect'] ?? null,
                'amount'             => (int)($params[':amount'] ?? 0),
                'reference_type'     => $params[':reference_type'] ?? null,
                'reference_id'       => $params[':reference_id'] ?? null,
                'receipt_number'     => $params[':receipt_number'] ?? null,
                'date'               => $params[':date'] ?? null,
                'applied_at'         => $params[':applied_at'] ?? null,
                'note'               => $params[':note'] ?? null,
                'is_reversed'        => (int)($params[':is_reversed'] ?? 0),
                'reversed_at'        => null,
                'reversed_by'        => null,
                'created_by'         => $params[':created_by'] ?? null,
                'created_at'         => $ts,
                'updated_at'         => $ts,
                'deleted_at'         => null,
            ];
            $this->lastInsert = $id;
            $this->mutationLog[] = ['op' => 'insert_ledger', 'id' => $id, 'ref_type' => $params[':reference_type'], 'ref_id' => $params[':reference_id']];
            return ['rows' => [], 'affected' => 1];
        }

        // ── VEHICLE LEDGER REVERSE ──────────────────────────────────────
        if (stripos($sql, 'UPDATE vehicle_ledger') === 0 && stripos($sql, 'is_reversed = 1') !== false) {
            $isAutoOfficeWithdraw = stripos($sql, "type = 'OFFICE_WITHDRAW_AUTO'") !== false;
            $count = 0;
            foreach ($this->ledger as $id => $l) {
                if (($l['deleted_at'] ?? null) !== null || (int)$l['is_reversed'] !== 0) continue;
                if ($isAutoOfficeWithdraw) {
                    if ($l['reference_type'] !== 'receipt' || $l['client_type'] !== 'office' || $l['type'] !== 'OFFICE_WITHDRAW_AUTO') continue;
                } else {
                    if (isset($params[':u']) && $l['username'] !== $params[':u']) continue;
                    if ((string)$l['reference_type'] !== (string)($params[':rt'] ?? '')) continue;
                }
                if ((string)$l['reference_id'] !== (string)($params[':rid'] ?? '')) continue;
                $this->ledger[$id]['is_reversed'] = 1;
                $this->ledger[$id]['reversed_at'] = $params[':now'] ?? $this->nextTimestamp();
                $this->ledger[$id]['reversed_by'] = $params[':rev_by'] ?? ($params[':u'] ?? null);
                $this->ledger[$id]['updated_at'] = $this->nextTimestamp();
                $count++;
                $this->mutationLog[] = ['op' => 'reverse_ledger', 'id' => $id, 'ref_type' => $l['reference_type'], 'ref_id' => $l['reference_id']];
            }
            return ['rows' => [], 'affected' => $count];
        }

        throw new RuntimeException('Unhandled SQL in GuardPDO: ' . $sql);
    }
}

function makeRow(string $rowId, string $kartano, string $office, int $officeId, float $weight, float $noloon, float $sarf = 0): array {
    return [
        '_type'               => 'data',
        'row_id'              => $rowId,
        '_rowId'              => $rowId,
        'kartano'             => $kartano,
        'date'                => '2026-05-15',
        'data'                => 'سائق ' . $kartano,
        'vehicle_plate'       => 'ABC-' . $kartano,
        'vehicle_id'          => 'v-' . $kartano,
        'owner_id'            => '7',
        'owner_name'          => 'Test Owner',
        'office'              => $office,
        'office_id'           => $officeId,
        'loading'             => 'القاهرة',
        'taktik'              => 'طنطا',
        'type'                => 'اسمنت',
        'weight'              => $weight,
        'deficit'             => 0,
        'noloon'              => $noloon,
        'ohda'                => 100,
        'officeAmount'        => 50,
        'add'                 => 25,
        'sarf'                => $sarf,
        'disbursement_status' => 'unpaid',
        'payout_status'       => 'unpaid',
        'rowPayment'          => 'unpaid',
    ];
}

function makeWorld(string &$clockValue): array {
    $db = new GuardPDO();
    $db->offices = [
        ['id' => 10, 'username' => 'u1', 'name' => 'مكتب السلام', 'deleted_at' => null],
        ['id' => 20, 'username' => 'u1', 'name' => 'مكتب النور',   'deleted_at' => null],
    ];
    $db->owners = [
        ['id' => 7, 'uuid' => 'owner-uuid-7', 'username' => 'u1', 'name' => 'Test Owner', 'deleted_at' => null],
    ];
    $rows = [
        makeRow('r1', '101', 'مكتب السلام', 10, 10, 50, 0),
        makeRow('r2', '102', 'مكتب السلام', 10, 20, 40, 10),
        makeRow('r3', '103', 'مكتب السلام', 10, 30, 50, 20),
        makeRow('r4', '104', 'مكتب النور',  20, 15, 60, 0),
    ];
    $db->receipts[50] = [
        'id'                     => 50,
        'username'               => 'u1',
        'receipt_number'         => '50',
        'receipt_date'           => '2026-05-15',
        'client_id'              => '7',
        'client_type'            => 'owner',
        'client_name'            => 'Test Owner',
        'payment_status'         => 'unpaid',
        'payment_status_paid_at' => null,
        'paid'                   => 300000, // 3000.00
        'total'                  => 350000,
        'net_due'                => 350000,
        'net_total'              => 350000,
        'notes'                  => 'ملاحظة أصلية',
        'rows'                   => json_encode($rows, JSON_UNESCAPED_UNICODE),
        'updated_at'             => '2026-05-15 09:00:00.000',
        'deleted_at'             => null,
    ];

    $clock = static function () use (&$clockValue): string {
        return $clockValue;
    };

    $receiptRepo  = new ReceiptRepository($db, $clock);
    $treasuryRepo = new TreasuryRepo($db);
    $ledgerRepo   = new VehicleLedgerRepository($db);
    $officeRepo   = new OfficeRepository($db);
    $ownerRepo    = new VehicleOwnerRepository($db);

    return [$db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo];
}

function runTx(GuardPDO $db, callable $fn) {
    $db->beginTransaction();
    try {
        $res = $fn();
        $db->commit();
        return $res;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function runUpdateFlow(
    GuardPDO $db,
    ReceiptRepository $receiptRepo,
    TreasuryRepo $treasuryRepo,
    VehicleLedgerRepository $ledgerRepo,
    OfficeRepository $officeRepo,
    VehicleOwnerRepository $ownerRepo,
    array $patch,
    ?string $expectedUpdatedAt = null
): array {
    $db->beginTransaction();
    $res = $receiptRepo->updateReceipt(50, $patch, 'u1', $expectedUpdatedAt);
    if ($res['code'] !== ReceiptRepository::RESULT_OK) {
        $db->rollBack();
        return $res;
    }
    $rec = $receiptRepo->reconcileStatusMovementsOnReceiptUpdate(
        $res['previous'],
        $res['data'],
        'u1',
        $treasuryRepo,
        $ledgerRepo,
        $officeRepo,
        $ownerRepo
    );
    if ($rec['code'] !== ReceiptRepository::RESULT_OK) {
        $db->rollBack();
        return $rec;
    }
    $db->commit();
    return $res;
}

$passed = 0;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIOS 1–3: 4-row receipt, row 3 disbursed, edit row 2 succeeds & keeps row 3 untouched
// ══════════════════════════════════════════════════════════════════════════
$clockValue = '2026-12-20 14:30:45.123';
[$db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo] = makeWorld($clockValue);

$disbRes = runTx($db, fn() => $receiptRepo->transitionRowDisbursementStatus(50, 'r3', 'paid', 'u1', $treasuryRepo, $ledgerRepo, $officeRepo));
guardAssert($disbRes['code'] === ReceiptRepository::RESULT_OK && $disbRes['changed'] === true, 'Setup disburse row 3 failed');
$origT = $db->treasury;
$origL = $db->ledger;
$origRow3 = array_values(array_filter(json_decode($db->receipts[50]['rows'], true), fn($r) => $r['row_id'] === 'r3'))[0];

// Verify Scenario 23: execution date on disbursement is today's Cairo date (NOT receipt_date 2026-05-15)
$activeT = array_values($origT)[0];
$activeL = array_values($origL)[0];
guardAssert($activeT['date'] === '2026-12-20', 'Scenario 23: treasury.date must be Cairo execution date 2026-12-20');
guardAssert($activeL['date'] === '2026-12-20', 'Scenario 23: vehicle_ledger.date must be Cairo execution date 2026-12-20');
guardAssert($activeT['applied_at'] === '2026-12-20 14:30:45.123', 'Scenario 23: treasury.applied_at must preserve full ms precision');
guardAssert($activeL['applied_at'] === '2026-12-20 14:30:45.123', 'Scenario 23: ledger.applied_at must preserve full ms precision');
guardAssert($origRow3['status_updated_at'] === '2026-12-20 14:30:45.123', 'Scenario 23: row status_updated_at preserved');

// Now advance clock to next day and edit row 2 ONLY
$clockValue = '2026-12-21 09:00:00.500';
$rowsNow = json_decode($db->receipts[50]['rows'], true);
$rowsNow[1]['weight'] = 25; // edit row 2 (unpaid)
unset($rowsNow[2]['status_updated_at']); // simulate UI not submitting status_updated_at
unset($rowsNow[2]['office_id']); // simulate UI not submitting office_id
$upd = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $rowsNow]);
guardAssert($upd['code'] === ReceiptRepository::RESULT_OK, 'Scenario 1: editing row 2 must succeed');
$savedRows = json_decode($db->receipts[50]['rows'], true);
$savedRow3 = array_values(array_filter($savedRows, fn($r) => $r['row_id'] === 'r3'))[0];
guardAssert($savedRow3['disbursement_status'] === 'paid', 'Scenario 2: row 3 remains paid');
guardAssert($savedRow3['weight'] == 30 && $savedRow3['noloon'] == 50 && $savedRow3['sarf'] == 20, 'Scenario 2: row 3 financials unchanged');
guardAssert($savedRow3['status_updated_at'] === '2026-12-20 14:30:45.123', 'Scenario 2: row 3 status_updated_at preserved');
guardAssert($db->treasury === $origT, 'Scenario 3: row 3 treasury rows must be byte-for-byte identical');
guardAssert($db->ledger === $origL, 'Scenario 3: row 3 ledger rows must be byte-for-byte identical');
$passed += 3;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIOS 4–7: Edit financial field / office / delete / multi-row edit rejected atomically
// ══════════════════════════════════════════════════════════════════════════
$beforeReceipts = $db->receipts;
$beforeMutationCount = count($db->mutationLog);

// 4. Edit financial field in row 3
$bad = json_decode($db->receipts[50]['rows'], true);
$bad[2]['noloon'] = 55;
$r4 = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $bad]);
guardAssert($r4['code'] === ReceiptRepository::RESULT_CONFLICT, 'Scenario 4: editing row 3 financial field must be rejected');
guardAssert($db->receipts === $beforeReceipts && count($db->mutationLog) === $beforeMutationCount, 'Scenario 4: zero DB writes on rejection');

// 5a. Change row 3 office name
$bad = json_decode($db->receipts[50]['rows'], true);
$bad[2]['office'] = 'مكتب النور';
$r5a = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $bad]);
guardAssert($r5a['code'] === ReceiptRepository::RESULT_CONFLICT, 'Scenario 5a: changing row 3 office name must be rejected');

// 5b. Change row 3 office_id with SAME displayed office name
$bad = json_decode($db->receipts[50]['rows'], true);
$bad[2]['office_id'] = 20;
$r5b = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $bad]);
guardAssert($r5b['code'] === ReceiptRepository::RESULT_CONFLICT, 'Scenario 5b: forging row 3 office_id must be rejected');

// 6. Delete row 3
$bad = array_values(array_filter(json_decode($db->receipts[50]['rows'], true), fn($r) => $r['row_id'] !== 'r3'));
$r6 = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $bad]);
guardAssert($r6['code'] === ReceiptRepository::RESULT_CONFLICT, 'Scenario 6: deleting row 3 must be rejected');

// 7 & 16. Modify row 1 AND row 3 together -> entire update rejected, row 1 unchanged
$bad = json_decode($db->receipts[50]['rows'], true);
$bad[0]['weight'] = 999;
$bad[2]['sarf'] = 99;
$r7 = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $bad]);
guardAssert($r7['code'] === ReceiptRepository::RESULT_CONFLICT, 'Scenario 7: multi-row edit including row 3 must be rejected');
guardAssert($db->receipts === $beforeReceipts && $db->treasury === $origT && $db->ledger === $origL, 'Scenario 7/16: zero partial writes');
$passed += 4;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIOS 8–12: Add unpaid row, forged statuses, reorder, formatting
// ══════════════════════════════════════════════════════════════════════════
// 8. Add new unpaid row alongside row 3
$withNew = json_decode($db->receipts[50]['rows'], true);
$withNew[] = makeRow('r5', '105', 'مكتب النور', 20, 12, 35, 0);
$r8 = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $withNew]);
guardAssert($r8['code'] === ReceiptRepository::RESULT_OK, 'Scenario 8: adding new unpaid row must succeed');
guardAssert(count(json_decode($db->receipts[50]['rows'], true)) === 5, 'Scenario 8: 5 rows persisted');
guardAssert($db->treasury === $origT && $db->ledger === $origL, 'Scenario 8: row 3 movements untouched');

// 9. Submit forged unpaid status for row 3 -> ignored safely, row 3 stays paid
$forgedUnpaid = json_decode($db->receipts[50]['rows'], true);
$forgedUnpaid[2]['disbursement_status'] = 'unpaid';
$forgedUnpaid[2]['payout_status'] = 'unpaid';
$forgedUnpaid[2]['rowPayment'] = 'unpaid';
$r9 = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $forgedUnpaid]);
guardAssert($r9['code'] === ReceiptRepository::RESULT_OK, 'Scenario 9: forged unpaid status ignored safely');
$row3After9 = array_values(array_filter(json_decode($db->receipts[50]['rows'], true), fn($r) => $r['row_id'] === 'r3'))[0];
guardAssert($row3After9['disbursement_status'] === 'paid', 'Scenario 9: row 3 MUST remain paid');

// 10. Submit forged paid status for unpaid row (via multiple aliases) -> rejected
foreach (['disbursement_status', 'row_status', 'payout_status', 'status', 'rowPayment'] as $alias) {
    $forgedPaid = json_decode($db->receipts[50]['rows'], true);
    $forgedPaid[0][$alias] = 'paid';
    $threw = false;
    try {
        runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $forgedPaid]);
    } catch (InvalidArgumentException $e) {
        $threw = true;
        if ($db->inTransaction()) $db->rollBack();
    }
    guardAssert($threw, "Scenario 10: forged paid via {$alias} must throw InvalidArgumentException");
}

// 11. Reorder rows keeping stable IDs -> allowed
$reordered = array_reverse(json_decode($db->receipts[50]['rows'], true));
$r11 = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $reordered]);
guardAssert($r11['code'] === ReceiptRepository::RESULT_OK, 'Scenario 11: reordering rows must succeed');

// 12. Harmless formatting & derived metadata changes on row 3 -> allowed
$formatted = json_decode($db->receipts[50]['rows'], true);
foreach ($formatted as &$fr) {
    if ($fr['row_id'] === 'r3') {
        $fr['weight'] = '30.00';
        $fr['deficit'] = '';
        $fr['noloon'] = '50.000';
        $fr['office'] = '  مكتب   السلام  ';
        $fr['driver_name'] = 'اسم مشتق مختلف';
        $fr['owner_name'] = 'عرض مختلف';
        $fr['bolsa'] = null;
        $fr['net'] = '999999.99'; // formula inputs present -> derived string ignored
        unset($fr['office_id']);
    }
}
unset($fr);
$r12 = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $formatted]);
guardAssert($r12['code'] === ReceiptRepository::RESULT_OK, 'Scenario 12: harmless formatting/metadata must succeed');
guardAssert($db->treasury === $origT && $db->ledger === $origL, 'Scenario 12: movements untouched');
$passed += 5;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIOS 13–17 & 26: Concurrency, rollback, and receipt_date-only edit
// ══════════════════════════════════════════════════════════════════════════
// Scenario 26: Change receipt_date ONLY -> row 3 movements NOT rewritten!
$r26 = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['receipt_date' => '2026-05-20']);
guardAssert($r26['code'] === ReceiptRepository::RESULT_OK, 'Scenario 26: receipt_date-only edit succeeds');
guardAssert($db->treasury === $origT && $db->ledger === $origL, 'Scenario 26: existing movement history MUST NOT be rewritten');

// Scenario 13–15, 17: Open form when r1 is unpaid, disburse r1 concurrently, then save edited r1
$staleUpdatedAt = $db->receipts[50]['updated_at'];
$staleRows = json_decode($db->receipts[50]['rows'], true);
$r1Idx = null;
foreach ($staleRows as $i => $sr) {
    if ($sr['row_id'] === 'r1') {
        $r1Idx = $i;
        break;
    }
}
$staleRows[$r1Idx]['weight'] = 88;
$clockValue = '2026-12-21 15:00:00.001';
runTx($db, fn() => $receiptRepo->transitionRowDisbursementStatus(50, 'r1', 'paid', 'u1', $treasuryRepo, $ledgerRepo, $officeRepo));
$snapReceipts = $db->receipts;
$snapTreasury = $db->treasury;
$snapLedger = $db->ledger;
$snapLogCount = count($db->mutationLog);

// Reject via optimistic lock
$r13a = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $staleRows], $staleUpdatedAt);
guardAssert($r13a['code'] === ReceiptRepository::RESULT_CONFLICT, 'Scenario 13a: stale optimistic lock must reject');
// Reject even when client omits updated_at (server FOR UPDATE authoritative check)
$r13b = runUpdateFlow($db, $receiptRepo, $treasuryRepo, $ledgerRepo, $officeRepo, $ownerRepo, ['rows' => $staleRows], null);
guardAssert($r13b['code'] === ReceiptRepository::RESULT_CONFLICT, 'Scenario 13b: server FOR UPDATE check must reject even without updated_at');
guardAssert($db->receipts === $snapReceipts && $db->treasury === $snapTreasury && $db->ledger === $snapLedger, 'Scenario 14/17: rollback leaves DB unchanged');
guardAssert(count($db->mutationLog) === $snapLogCount, 'Scenario 15: zero reversals or creations on rejected update');
$passed += 6;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIOS 24–25: Un-disburse preserves history; re-disburse uses new execution date
// ══════════════════════════════════════════════════════════════════════════
$origR3TId = array_key_first($origT);
$origR3LId = array_key_first($origL);
$clockValue = '2026-12-22 11:00:00.222';
$undisb = runTx($db, fn() => $receiptRepo->transitionRowDisbursementStatus(50, 'r3', 'unpaid', 'u1', $treasuryRepo, $ledgerRepo, $officeRepo));
guardAssert($undisb['code'] === ReceiptRepository::RESULT_OK, 'Scenario 24: un-disburse succeeds');
guardAssert($db->treasury[$origR3TId]['is_reversed'] === 1, 'Scenario 24: old treasury row reversed');
guardAssert($db->treasury[$origR3TId]['date'] === '2026-12-20', 'Scenario 24: old treasury date preserved');
guardAssert($db->treasury[$origR3TId]['applied_at'] === '2026-12-20 14:30:45.123', 'Scenario 24: old treasury applied_at preserved');
guardAssert($db->ledger[$origR3LId]['date'] === '2026-12-20', 'Scenario 24: old ledger date preserved');
guardAssert($db->ledger[$origR3LId]['applied_at'] === '2026-12-20 14:30:45.123', 'Scenario 24: old ledger applied_at preserved');

$clockValue = '2026-12-23 08:45:12.789';
$redisb = runTx($db, fn() => $receiptRepo->transitionRowDisbursementStatus(50, 'r3', 'paid', 'u1', $treasuryRepo, $ledgerRepo, $officeRepo));
guardAssert($redisb['code'] === ReceiptRepository::RESULT_OK, 'Scenario 25: re-disburse succeeds');
guardAssert($redisb['treasury']['date'] === '2026-12-23', 'Scenario 25: new treasury date uses new execution date');
guardAssert($redisb['treasury']['applied_at'] === '2026-12-23 08:45:12.789', 'Scenario 25: new treasury applied_at uses new timestamp');
guardAssert($redisb['ledger']['date'] === '2026-12-23', 'Scenario 25: new ledger date uses new execution date');
guardAssert($redisb['ledger']['applied_at'] === '2026-12-23 08:45:12.789', 'Scenario 25: new ledger applied_at uses new timestamp');
guardAssert($db->treasury[$origR3TId]['date'] === '2026-12-20', 'Scenario 25: prior reversed row still untouched');
$passed += 2;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIOS 18–22: Paid-receipt guard + payment execution dates
// ══════════════════════════════════════════════════════════════════════════
$clockValue = '2026-12-24 16:20:30.456';
[$pDb, $pReceiptRepo, $pTreasuryRepo, $pLedgerRepo, $pOfficeRepo, $pOwnerRepo] = makeWorld($clockValue);

// 20. Pay old-dated receipt (2026-05-15) -> uses today's Cairo date (2026-12-24)
$payRes = runTx($pDb, fn() => $pReceiptRepo->transitionReceiptPaymentStatus(50, 'paid', 'u1', $pTreasuryRepo, $pLedgerRepo, $pOwnerRepo));
guardAssert($payRes['code'] === ReceiptRepository::RESULT_OK && $payRes['changed'] === true, 'Scenario 20: pay receipt succeeds');
guardAssert($payRes['treasury']['date'] === '2026-12-24', 'Scenario 20: treasury.date must be 2026-12-24');
guardAssert($payRes['ledger']['date'] === '2026-12-24', 'Scenario 20: ledger.date must be 2026-12-24');
guardAssert($payRes['treasury']['applied_at'] === '2026-12-24 16:20:30.456', 'Scenario 20: treasury.applied_at preserved');
guardAssert($pDb->receipts[50]['payment_status_paid_at'] === '2026-12-24 16:20:30.456', 'Scenario 20: payment_status_paid_at preserved');
$origPayTId = $payRes['treasury']['id'];
$origPayLId = $payRes['ledger']['id'];

// 18. Paid receipt non-notes edit blocked; notes-only update allowed
$r18 = runUpdateFlow($pDb, $pReceiptRepo, $pTreasuryRepo, $pLedgerRepo, $pOfficeRepo, $pOwnerRepo, ['receipt_date' => '2026-06-01']);
guardAssert($r18['code'] === ReceiptRepository::RESULT_CONFLICT, 'Scenario 18: paid receipt edit must be blocked');
$r18Notes = runTx($pDb, fn() => $pReceiptRepo->updateReceipt(50, ['notes' => 'ملاحظة جديدة'], 'u1'));
guardAssert($r18Notes['code'] === ReceiptRepository::RESULT_OK, 'Scenario 18: notes-only update remains allowed');

// 21. Unpay preserves old movement dates & applied_at
$clockValue = '2026-12-25 10:00:00.000';
$unpayRes = runTx($pDb, fn() => $pReceiptRepo->transitionReceiptPaymentStatus(50, 'unpaid', 'u1', $pTreasuryRepo, $pLedgerRepo, $pOwnerRepo));
guardAssert($unpayRes['code'] === ReceiptRepository::RESULT_OK, 'Scenario 21: unpay succeeds');
guardAssert($pDb->treasury[$origPayTId]['date'] === '2026-12-24', 'Scenario 21: old payment treasury date preserved');
guardAssert($pDb->treasury[$origPayTId]['applied_at'] === '2026-12-24 16:20:30.456', 'Scenario 21: old payment treasury applied_at preserved');
guardAssert($pDb->ledger[$origPayLId]['date'] === '2026-12-24', 'Scenario 21: old payment ledger date preserved');
guardAssert($pDb->ledger[$origPayLId]['applied_at'] === '2026-12-24 16:20:30.456', 'Scenario 21: old payment ledger applied_at preserved');
guardAssert($pDb->receipts[50]['payment_status_paid_at'] === null, 'Scenario 21: payment_status_paid_at cleared');

// 19. After unpay, editing receipt is allowed again
$r19 = runUpdateFlow($pDb, $pReceiptRepo, $pTreasuryRepo, $pLedgerRepo, $pOfficeRepo, $pOwnerRepo, ['receipt_date' => '2026-06-01']);
guardAssert($r19['code'] === ReceiptRepository::RESULT_OK, 'Scenario 19: editing unpaid receipt allowed');

// 22. Re-pay on new date -> new pair uses new execution date; old reversed pair unchanged
$clockValue = '2026-12-26 12:34:56.789';
$repayRes = runTx($pDb, fn() => $pReceiptRepo->transitionReceiptPaymentStatus(50, 'paid', 'u1', $pTreasuryRepo, $pLedgerRepo, $pOwnerRepo));
guardAssert($repayRes['code'] === ReceiptRepository::RESULT_OK, 'Scenario 22: re-pay succeeds');
guardAssert($repayRes['treasury']['date'] === '2026-12-26', 'Scenario 22: new treasury date is 2026-12-26');
guardAssert($repayRes['ledger']['date'] === '2026-12-26', 'Scenario 22: new ledger date is 2026-12-26');
guardAssert($pDb->treasury[$origPayTId]['date'] === '2026-12-24', 'Scenario 22: reversed old payment date untouched');
$passed += 5;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIO 27: OFFICE_WITHDRAW_AUTO continues to use receipt_date
// ══════════════════════════════════════════════════════════════════════════
$autoRows = json_decode($pDb->receipts[50]['rows'], true);
$autoCreated = runTx($pDb, fn() => $pLedgerRepo->syncOfficeDeductionsForReceipt('u1', '50', '50', '2026-05-15', $autoRows, $pOfficeRepo, 'Test Owner', '7'));
guardAssert(!empty($autoCreated), 'Scenario 27: OFFICE_WITHDRAW_AUTO entries created');
foreach ($autoCreated as $entry) {
    guardAssert($entry['type'] === 'OFFICE_WITHDRAW_AUTO', 'Scenario 27: entry type unchanged');
    guardAssert($entry['date'] === '2026-05-15', 'Scenario 27: OFFICE_WITHDRAW_AUTO preserves receipt_date');
}
$passed += 1;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIOS 28–32: Strict vehicle_id & office_id NULL->value immutability
// ══════════════════════════════════════════════════════════════════════════

// 28a. Non-legacy disbursed row with existing vehicle_id='v-103': reject UUID->other, UUID->null, UUID->''
$clockValue = '2026-12-27 10:00:00.000';
[$vDb, $vReceiptRepo, $vTreasuryRepo, $vLedgerRepo, $vOfficeRepo, $vOwnerRepo] = makeWorld($clockValue);
$vDisb = runTx($vDb, fn() => $vReceiptRepo->transitionRowDisbursementStatus(50, 'r3', 'paid', 'u1', $vTreasuryRepo, $vLedgerRepo, $vOfficeRepo));
guardAssert($vDisb['code'] === ReceiptRepository::RESULT_OK, 'Scenario 28a setup failed');
$vSnapReceipts = $vDb->receipts;
$vSnapT = $vDb->treasury;
$vSnapL = $vDb->ledger;
$vSnapLogCount = count($vDb->mutationLog);

foreach (['v-999', null, ''] as $badVid) {
    $rows = json_decode($vDb->receipts[50]['rows'], true);
    $rows[2]['vehicle_id'] = $badVid;
    $res = runUpdateFlow($vDb, $vReceiptRepo, $vTreasuryRepo, $vLedgerRepo, $vOfficeRepo, $vOwnerRepo, ['rows' => $rows]);
    $desc = $badVid === null ? 'null' : ($badVid === '' ? "''" : $badVid);
    guardAssert($res['code'] === ReceiptRepository::RESULT_CONFLICT, "Scenario 28a: vehicle_id v-103 -> {$desc} must be rejected");
    guardAssert($vDb->receipts === $vSnapReceipts && $vDb->treasury === $vSnapT && $vDb->ledger === $vSnapL, "Scenario 28a: zero writes for {$desc}");
    guardAssert(count($vDb->mutationLog) === $vSnapLogCount, "Scenario 28a: mutationLog unchanged for {$desc}");
}
$passed += 1;

// 28b & 29. Legacy disbursed row with vehicle_id = NULL and office_id = NULL
foreach ([null, ''] as $legacyVid) {
    $clockValue = '2026-12-27 11:00:00.000';
    [$lDb, $lReceiptRepo, $lTreasuryRepo, $lLedgerRepo, $lOfficeRepo, $lOwnerRepo] = makeWorld($clockValue);
    $lRows = json_decode($lDb->receipts[50]['rows'], true);
    $lRows[2]['vehicle_id'] = $legacyVid;
    $lRows[2]['office_id'] = null;
    $lDb->receipts[50]['rows'] = json_encode($lRows, JSON_UNESCAPED_UNICODE);

    $lDisb = runTx($lDb, fn() => $lReceiptRepo->transitionRowDisbursementStatus(50, 'r3', 'paid', 'u1', $lTreasuryRepo, $lLedgerRepo, $lOfficeRepo));
    guardAssert($lDisb['code'] === ReceiptRepository::RESULT_OK, 'Scenario 28b setup failed');
    // Re-null office_id on the saved legacy row so we test true NULL original office_id
    $afterDisbRows = json_decode($lDb->receipts[50]['rows'], true);
    $afterDisbRows[2]['office_id'] = null;
    $lDb->receipts[50]['rows'] = json_encode($afterDisbRows, JSON_UNESCAPED_UNICODE);

    $lSnapReceipts = $lDb->receipts;
    $lSnapT = $lDb->treasury;
    $lSnapL = $lDb->ledger;
    $lSnapLogCount = count($lDb->mutationLog);
    $vidLabel = $legacyVid === null ? 'NULL' : "''";

    // Reject vehicle_id NULL/'' -> UUID (even with same vehicle_plate)
    $attempt = json_decode($lDb->receipts[50]['rows'], true);
    $attempt[2]['vehicle_id'] = 'v-103';
    $resVid = runUpdateFlow($lDb, $lReceiptRepo, $lTreasuryRepo, $lLedgerRepo, $lOfficeRepo, $lOwnerRepo, ['rows' => $attempt]);
    guardAssert($resVid['code'] === ReceiptRepository::RESULT_CONFLICT, "Scenario 28b: vehicle_id {$vidLabel} -> v-103 must be rejected");
    guardAssert($lDb->receipts === $lSnapReceipts && count($lDb->mutationLog) === $lSnapLogCount, "Scenario 28b: zero writes for {$vidLabel} -> v-103");

    // 30a. Reject office_id NULL -> 20 (different office, same name) with active offices present
    $attempt = json_decode($lDb->receipts[50]['rows'], true);
    $attempt[2]['office_id'] = 20;
    $resOfc20 = runUpdateFlow($lDb, $lReceiptRepo, $lTreasuryRepo, $lLedgerRepo, $lOfficeRepo, $lOwnerRepo, ['rows' => $attempt]);
    guardAssert($resOfc20['code'] === ReceiptRepository::RESULT_CONFLICT, "Scenario 30a: office_id NULL -> 20 must be rejected ({$vidLabel})");
    guardAssert($lDb->receipts === $lSnapReceipts && count($lDb->mutationLog) === $lSnapLogCount, 'Scenario 30a: zero writes');

    // 30b. Reject office_id NULL -> 10 (even matching resolved active office ID)
    $attempt = json_decode($lDb->receipts[50]['rows'], true);
    $attempt[2]['office_id'] = 10;
    $resOfc10 = runUpdateFlow($lDb, $lReceiptRepo, $lTreasuryRepo, $lLedgerRepo, $lOfficeRepo, $lOwnerRepo, ['rows' => $attempt]);
    guardAssert($resOfc10['code'] === ReceiptRepository::RESULT_CONFLICT, "Scenario 30b: office_id NULL -> 10 must be rejected ({$vidLabel})");
    guardAssert($lDb->receipts === $lSnapReceipts && count($lDb->mutationLog) === $lSnapLogCount, 'Scenario 30b: zero writes');

    // 30c. Reject office_id NULL -> 999 even when active offices collection is EMPTY
    $savedOffices = $lDb->offices;
    $lDb->offices = [];
    $lSnapEmpty = $lDb->receipts;
    $lSnapEmptyLog = count($lDb->mutationLog);
    $attempt = json_decode($lDb->receipts[50]['rows'], true);
    $attempt[2]['office_id'] = 999;
    $resOfcEmpty = runUpdateFlow($lDb, $lReceiptRepo, $lTreasuryRepo, $lLedgerRepo, $lOfficeRepo, $lOwnerRepo, ['rows' => $attempt]);
    guardAssert($resOfcEmpty['code'] === ReceiptRepository::RESULT_CONFLICT, "Scenario 30c: office_id NULL -> 999 with empty offices must be rejected ({$vidLabel})");
    guardAssert($lDb->receipts === $lSnapEmpty && count($lDb->mutationLog) === $lSnapEmptyLog, 'Scenario 30c: zero writes with empty offices');
    $lDb->offices = $savedOffices;

    // 31. Salfa-style updateReceipt(['paid' => ...]) still succeeds untouched
    $resSalfa = runTx($lDb, fn() => $lReceiptRepo->updateReceipt(50, ['paid' => 250000], 'u1'));
    guardAssert($resSalfa['code'] === ReceiptRepository::RESULT_OK, "Scenario 31: salfa paid-only update must succeed ({$vidLabel})");
    guardAssert((int)$lDb->receipts[50]['paid'] === 250000, 'Scenario 31: paid updated');
    guardAssert($lDb->treasury === $lSnapT && $lDb->ledger === $lSnapL, 'Scenario 31: movements untouched');

    // 29. Edit unrelated unpaid row 2 while leaving legacy disbursed row 3 untouched -> succeeds
    $editRow2 = json_decode($lDb->receipts[50]['rows'], true);
    $editRow2[1]['weight'] = 25;
    $resRow2 = runUpdateFlow($lDb, $lReceiptRepo, $lTreasuryRepo, $lLedgerRepo, $lOfficeRepo, $lOwnerRepo, ['rows' => $editRow2]);
    guardAssert($resRow2['code'] === ReceiptRepository::RESULT_OK, "Scenario 29: editing row 2 with legacy row 3 must succeed ({$vidLabel})");
    $savedAfter = json_decode($lDb->receipts[50]['rows'], true);
    $savedR3 = array_values(array_filter($savedAfter, fn($r) => $r['row_id'] === 'r3'))[0];
    guardAssert($savedR3['vehicle_id'] === $legacyVid, "Scenario 29: row 3 vehicle_id preserved ({$vidLabel})");
    guardAssert($savedR3['disbursement_status'] === 'paid', 'Scenario 29: row 3 stays paid');
    guardAssert($lDb->treasury === $lSnapT && $lDb->ledger === $lSnapL, 'Scenario 29: row 3 movements byte-for-byte identical');
}
$passed += 4;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIOS 33–35: M-2 Notes-only isolation (repository-level contract;
// full HTTP endpoint orchestration is not directly executable in GuardPDO)
// ══════════════════════════════════════════════════════════════════════════
$clockValue = '2026-12-28 09:30:00.000';
[$nDb, $nReceiptRepo, $nTreasuryRepo, $nLedgerRepo, $nOfficeRepo, $nOwnerRepo] = makeWorld($clockValue);
$nPay = runTx($nDb, fn() => $nReceiptRepo->transitionReceiptPaymentStatus(50, 'paid', 'u1', $nTreasuryRepo, $nLedgerRepo, $nOwnerRepo));
guardAssert($nPay['code'] === ReceiptRepository::RESULT_OK, 'Scenario 33 setup pay failed');
$nSnapT = $nDb->treasury;
$nSnapL = $nDb->ledger;
$nLogBefore = count($nDb->mutationLog);

// 33. Paid receipt notes-only patch succeeds and performs zero movement mutations
$notesPatch = ['notes' => 'ملاحظة محدثة فقط'];
guardAssert(array_keys($notesPatch) === ['notes'], 'Scenario 33: notes-only patch predicate');
$r33 = runTx($nDb, fn() => $nReceiptRepo->updateReceipt(50, $notesPatch, 'u1'));
guardAssert($r33['code'] === ReceiptRepository::RESULT_OK, 'Scenario 33: notes-only update on paid receipt succeeds');
guardAssert($nDb->receipts[50]['notes'] === 'ملاحظة محدثة فقط', 'Scenario 33: notes persisted');
guardAssert($nDb->treasury === $nSnapT && $nDb->ledger === $nSnapL, 'Scenario 33: zero treasury/ledger mutations');
guardAssert(count($nDb->mutationLog) === $nLogBefore + 1 && $nDb->mutationLog[$nLogBefore]['op'] === 'update_receipt', 'Scenario 33: only update_receipt executed');

// 34. Paid receipt patch with notes + non-notes field is still rejected with zero writes
$nSnapReceipts34 = $nDb->receipts;
$nLogBefore34 = count($nDb->mutationLog);
$r34 = runTx($nDb, fn() => $nReceiptRepo->updateReceipt(50, ['notes' => 'مرفوض', 'receipt_date' => '2026-06-01'], 'u1'));
guardAssert($r34['code'] === ReceiptRepository::RESULT_CONFLICT, 'Scenario 34: paid receipt notes+non-notes must be rejected');
guardAssert($nDb->receipts === $nSnapReceipts34 && count($nDb->mutationLog) === $nLogBefore34, 'Scenario 34: zero writes on rejection');

// 35. Unpaid receipt with disbursed row: notes-only patch leaves row & movements untouched
$clockValue = '2026-12-28 10:30:00.000';
[$uDb, $uReceiptRepo, $uTreasuryRepo, $uLedgerRepo, $uOfficeRepo, $uOwnerRepo] = makeWorld($clockValue);
$uDisb = runTx($uDb, fn() => $uReceiptRepo->transitionRowDisbursementStatus(50, 'r3', 'paid', 'u1', $uTreasuryRepo, $uLedgerRepo, $uOfficeRepo));
guardAssert($uDisb['code'] === ReceiptRepository::RESULT_OK, 'Scenario 35 setup disburse failed');
$uSnapT = $uDb->treasury;
$uSnapL = $uDb->ledger;
$uLogBefore = count($uDb->mutationLog);
$r35 = runTx($uDb, fn() => $uReceiptRepo->updateReceipt(50, ['notes' => 'ملاحظة إيصال جزئي'], 'u1'));
guardAssert($r35['code'] === ReceiptRepository::RESULT_OK, 'Scenario 35: notes-only update succeeds');
guardAssert($uDb->receipts[50]['notes'] === 'ملاحظة إيصال جزئي', 'Scenario 35: notes persisted');
guardAssert($uDb->treasury === $uSnapT && $uDb->ledger === $uSnapL, 'Scenario 35: zero movement mutations');
guardAssert(count($uDb->mutationLog) === $uLogBefore + 1 && $uDb->mutationLog[$uLogBefore]['op'] === 'update_receipt', 'Scenario 35: only update_receipt executed');
$passed += 3;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIO 36: Populated-vehicle_id disbursed row identity preservation
// alongside receipt-level client_id change / unpaid row edit, plus forged
// owner_id / vehicle_id / vehicle_plate rejection with zero writes
// ══════════════════════════════════════════════════════════════════════════
$clockValue = '2026-12-28 11:00:00.000';
[$pDb, $pReceiptRepo, $pTreasuryRepo, $pLedgerRepo, $pOfficeRepo, $pOwnerRepo] = makeWorld($clockValue);
$pDisb = runTx($pDb, fn() => $pReceiptRepo->transitionRowDisbursementStatus(50, 'r3', 'paid', 'u1', $pTreasuryRepo, $pLedgerRepo, $pOfficeRepo));
guardAssert($pDisb['code'] === ReceiptRepository::RESULT_OK, 'Scenario 36 setup disburse failed');
$pSnapT = $pDb->treasury;
$pSnapL = $pDb->ledger;

$pClientRows = json_decode($pDb->receipts[50]['rows'], true);
$pClientRows[1]['weight'] = 24;
$pOk = runUpdateFlow($pDb, $pReceiptRepo, $pTreasuryRepo, $pLedgerRepo, $pOfficeRepo, $pOwnerRepo, [
    'client_id'   => '8',
    'client_name' => 'Other Client',
    'rows'        => $pClientRows,
]);
guardAssert($pOk['code'] === ReceiptRepository::RESULT_OK, 'Scenario 36a: client_id change + unpaid row edit with preserved disbursed row succeeds');
$pSaved = json_decode($pDb->receipts[50]['rows'], true);
$pSavedR3 = array_values(array_filter($pSaved, fn($r) => $r['row_id'] === 'r3'))[0];
guardAssert($pSavedR3['vehicle_id'] === 'v-103' && $pSavedR3['owner_id'] === '7' && $pSavedR3['vehicle_plate'] === 'ABC-103', 'Scenario 36a: disbursed row identity preserved');
guardAssert($pDb->treasury === $pSnapT && $pDb->ledger === $pSnapL, 'Scenario 36a: movements byte-for-byte identical');

$pSnapReceipts = $pDb->receipts;
$pSnapLog = count($pDb->mutationLog);
foreach ([
    ['owner_id' => '8'],
    ['vehicle_id' => 'v-other'],
    ['vehicle_plate' => 'XYZ-999'],
] as $forgedPatch) {
    $attempt = json_decode($pDb->receipts[50]['rows'], true);
    foreach ($forgedPatch as $k => $v) {
        $attempt[2][$k] = $v;
    }
    $resForged = runUpdateFlow($pDb, $pReceiptRepo, $pTreasuryRepo, $pLedgerRepo, $pOfficeRepo, $pOwnerRepo, ['rows' => $attempt]);
    guardAssert($resForged['code'] === ReceiptRepository::RESULT_CONFLICT, 'Scenario 36b: forged ' . implode(',', array_keys($forgedPatch)) . ' must be rejected');
    guardAssert($pDb->receipts === $pSnapReceipts && count($pDb->mutationLog) === $pSnapLog, 'Scenario 36b: zero writes on forged patch');
}
$passed += 1;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIO 37: EDIT-GUARD-13 — Immutable legacy office_id & strict
// vehicle_id (NULL vs '') preservation on disbursed rows
// ══════════════════════════════════════════════════════════════════════════
foreach ([
    ['label' => 'office_null',    'has_office_key' => true,  'office_id' => null, 'vehicle_id' => null],
    ['label' => 'office_empty',   'has_office_key' => true,  'office_id' => '',   'vehicle_id' => ''],
    ['label' => 'office_omitted', 'has_office_key' => false, 'office_id' => null, 'vehicle_id' => null],
] as $case) {
    $clockValue = '2026-12-28 12:00:00.000';
    [$eDb, $eReceiptRepo, $eTreasuryRepo, $eLedgerRepo, $eOfficeRepo, $eOwnerRepo] = makeWorld($clockValue);

    $eRows = json_decode($eDb->receipts[50]['rows'], true);
    $eRows[2]['vehicle_id'] = $case['vehicle_id'];
    if ($case['has_office_key']) {
        $eRows[2]['office_id'] = $case['office_id'];
    } else {
        unset($eRows[2]['office_id']);
    }
    $eDb->receipts[50]['rows'] = json_encode($eRows, JSON_UNESCAPED_UNICODE);

    $eDisb = runTx($eDb, fn() => $eReceiptRepo->transitionRowDisbursementStatus(50, 'r3', 'paid', 'u1', $eTreasuryRepo, $eLedgerRepo, $eOfficeRepo));
    guardAssert($eDisb['code'] === ReceiptRepository::RESULT_OK, "Scenario 37 setup failed ({$case['label']})");

    // Re-apply the exact legacy office_id representation after disbursement setup
    $afterSetup = json_decode($eDb->receipts[50]['rows'], true);
    $afterSetup[2]['vehicle_id'] = $case['vehicle_id'];
    if ($case['has_office_key']) {
        $afterSetup[2]['office_id'] = $case['office_id'];
    } else {
        unset($afterSetup[2]['office_id']);
    }
    $eDb->receipts[50]['rows'] = json_encode($afterSetup, JSON_UNESCAPED_UNICODE);

    $eSnapReceipts = $eDb->receipts;
    $eSnapT = $eDb->treasury;
    $eSnapL = $eDb->ledger;
    $eSnapLog = count($eDb->mutationLog);

    // 37a. Reject strict vehicle_id swap NULL <-> '' with zero writes
    $swapVid = $case['vehicle_id'] === null ? '' : null;
    $badVidRows = json_decode($eDb->receipts[50]['rows'], true);
    $badVidRows[2]['vehicle_id'] = $swapVid;
    $resSwap = runUpdateFlow($eDb, $eReceiptRepo, $eTreasuryRepo, $eLedgerRepo, $eOfficeRepo, $eOwnerRepo, ['rows' => $badVidRows]);
    guardAssert($resSwap['code'] === ReceiptRepository::RESULT_CONFLICT, "Scenario 37a: vehicle_id swap must be rejected ({$case['label']})");
    guardAssert($eDb->receipts === $eSnapReceipts && $eDb->treasury === $eSnapT && $eDb->ledger === $eSnapL, "Scenario 37a: zero writes ({$case['label']})");
    guardAssert(count($eDb->mutationLog) === $eSnapLog, "Scenario 37a: mutationLog unchanged ({$case['label']})");

    // 37b. Reject explicit office_id backfill/mutation (10 and 20) with zero writes
    foreach ([10, 20] as $badOfficeId) {
        $badOfcRows = json_decode($eDb->receipts[50]['rows'], true);
        $badOfcRows[2]['office_id'] = $badOfficeId;
        $resOfc = runUpdateFlow($eDb, $eReceiptRepo, $eTreasuryRepo, $eLedgerRepo, $eOfficeRepo, $eOwnerRepo, ['rows' => $badOfcRows]);
        guardAssert($resOfc['code'] === ReceiptRepository::RESULT_CONFLICT, "Scenario 37b: explicit office_id {$badOfficeId} must be rejected ({$case['label']})");
        guardAssert($eDb->receipts === $eSnapReceipts && count($eDb->mutationLog) === $eSnapLog, "Scenario 37b: zero writes ({$case['label']})");
    }

    // 37c. Unrelated edit to unpaid row 2 succeeds AND does NOT backfill disbursed row 3's office_id
    // while still resolving office_id on unpaid row 2
    $okRows = json_decode($eDb->receipts[50]['rows'], true);
    $okRows[1]['weight'] = 28;
    $okRows[1]['office'] = 'مكتب النور';
    unset($okRows[1]['office_id']);
    unset($okRows[2]['office_id']); // simulate UI omitting office_id
    $resOk = runUpdateFlow($eDb, $eReceiptRepo, $eTreasuryRepo, $eLedgerRepo, $eOfficeRepo, $eOwnerRepo, ['rows' => $okRows]);
    guardAssert($resOk['code'] === ReceiptRepository::RESULT_OK, "Scenario 37c: unpaid edit must succeed ({$case['label']})");

    $savedRows = json_decode($eDb->receipts[50]['rows'], true);
    $savedR2 = array_values(array_filter($savedRows, fn($r) => $r['row_id'] === 'r2'))[0];
    $savedR3 = array_values(array_filter($savedRows, fn($r) => $r['row_id'] === 'r3'))[0];

    guardAssert(($savedR2['office_id'] ?? null) === 20, "Scenario 37c: unpaid row 2 must still resolve office_id=20 ({$case['label']})");
    guardAssert($savedR3['vehicle_id'] === $case['vehicle_id'], "Scenario 37c: disbursed row 3 vehicle_id exact match ({$case['label']})");
    if ($case['has_office_key']) {
        guardAssert(array_key_exists('office_id', $savedR3) && $savedR3['office_id'] === $case['office_id'], "Scenario 37c: disbursed row 3 office_id preserved verbatim ({$case['label']})");
    } else {
        guardAssert(!array_key_exists('office_id', $savedR3), "Scenario 37c: omitted office_id stays omitted ({$case['label']})");
    }
    guardAssert($eDb->treasury === $eSnapT && $eDb->ledger === $eSnapL, "Scenario 37c: movements byte-for-byte identical ({$case['label']})");
}
$passed += 1;

// ══════════════════════════════════════════════════════════════════════════
// SCENARIO 38: EDIT-GUARD-17 — Independent validation of all 5 row-status
// aliases across existing unpaid update, newly added row, and create
// ══════════════════════════════════════════════════════════════════════════
$clockValue = '2026-12-28 13:00:00.000';
[$sDb, $sReceiptRepo, $sTreasuryRepo, $sLedgerRepo, $sOfficeRepo, $sOwnerRepo] = makeWorld($clockValue);
$sDisb = runTx($sDb, fn() => $sReceiptRepo->transitionRowDisbursementStatus(50, 'r3', 'paid', 'u1', $sTreasuryRepo, $sLedgerRepo, $sOfficeRepo));
guardAssert($sDisb['code'] === ReceiptRepository::RESULT_OK, 'Scenario 38 setup disburse failed');
$sSnapReceipts = $sDb->receipts;
$sSnapT = $sDb->treasury;
$sSnapL = $sDb->ledger;
$sSnapLog = count($sDb->mutationLog);

$allAliases = ['disbursement_status', 'row_status', 'payout_status', 'status', 'rowPayment'];

// 38a. Existing unpaid row update: forged 'paid' or 'تم صرفه' via ANY alias must throw even when disbursement_status='unpaid'
foreach ($allAliases as $alias) {
    foreach (['paid', 'تم صرفه'] as $forgedVal) {
        $rows = json_decode($sDb->receipts[50]['rows'], true);
        $rows[0]['disbursement_status'] = 'unpaid';
        $rows[0][$alias] = $forgedVal;
        $threw = false;
        try {
            runUpdateFlow($sDb, $sReceiptRepo, $sTreasuryRepo, $sLedgerRepo, $sOfficeRepo, $sOwnerRepo, ['rows' => $rows]);
        } catch (InvalidArgumentException $e) {
            $threw = true;
            if ($sDb->inTransaction()) $sDb->rollBack();
        }
        guardAssert($threw, "Scenario 38a: existing unpaid row forged {$alias}={$forgedVal} must throw InvalidArgumentException");
        guardAssert($sDb->receipts === $sSnapReceipts && count($sDb->mutationLog) === $sSnapLog, "Scenario 38a: zero writes for {$alias}={$forgedVal}");
    }
}

// 38a-invalid. Invalid non-empty primary alias ('disbursement_status' / 'row_status') must still throw
foreach (['disbursement_status', 'row_status'] as $primaryAlias) {
    $rows = json_decode($sDb->receipts[50]['rows'], true);
    $rows[0]['disbursement_status'] = 'unpaid';
    $rows[0][$primaryAlias] = 'bogus_status';
    $threw = false;
    try {
        runUpdateFlow($sDb, $sReceiptRepo, $sTreasuryRepo, $sLedgerRepo, $sOfficeRepo, $sOwnerRepo, ['rows' => $rows]);
    } catch (InvalidArgumentException $e) {
        $threw = true;
        if ($sDb->inTransaction()) $sDb->rollBack();
    }
    guardAssert($threw, "Scenario 38a-invalid: invalid {$primaryAlias} must throw InvalidArgumentException");
    guardAssert($sDb->receipts === $sSnapReceipts && count($sDb->mutationLog) === $sSnapLog, "Scenario 38a-invalid: zero writes for {$primaryAlias}");
}

// 38b. Newly added row on existing receipt: forged 'paid' via ANY alias must throw even when disbursement_status='unpaid'
foreach ($allAliases as $alias) {
    $rows = json_decode($sDb->receipts[50]['rows'], true);
    $newRow = makeRow('r-new-forged', '199', 'مكتب السلام', 10, 12, 30, 0);
    $newRow['disbursement_status'] = 'unpaid';
    $newRow[$alias] = 'paid';
    $rows[] = $newRow;
    $threw = false;
    try {
        runUpdateFlow($sDb, $sReceiptRepo, $sTreasuryRepo, $sLedgerRepo, $sOfficeRepo, $sOwnerRepo, ['rows' => $rows]);
    } catch (InvalidArgumentException $e) {
        $threw = true;
        if ($sDb->inTransaction()) $sDb->rollBack();
    }
    guardAssert($threw, "Scenario 38b: new row forged {$alias}=paid must throw InvalidArgumentException");
    guardAssert($sDb->receipts === $sSnapReceipts && count($sDb->mutationLog) === $sSnapLog, "Scenario 38b: zero writes for new row {$alias}=paid");
}

// 38c. New receipt creation (prepareRowsForCreate): forged 'paid' via ANY alias must throw even when disbursement_status='unpaid'
foreach ($allAliases as $alias) {
    $createRow = makeRow('r-create-forged', '201', 'مكتب السلام', 10, 15, 40, 0);
    $createRow['disbursement_status'] = 'unpaid';
    $createRow[$alias] = 'paid';
    $threw = false;
    try {
        ReceiptRepository::prepareRowsForCreate([$createRow]);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    guardAssert($threw, "Scenario 38c: create forged {$alias}=paid must throw InvalidArgumentException");
}

// 38d. Legitimate unpaid rows (including legacy rowPayment='pending'), new unpaid row, and unchanged disbursed row still succeed
$legitCreate = makeRow('r-create-ok', '202', 'مكتب السلام', 10, 15, 40, 0);
$legitCreate['rowPayment'] = 'pending';
$preparedCreate = ReceiptRepository::prepareRowsForCreate([$legitCreate]);
guardAssert($preparedCreate[0]['disbursement_status'] === 'unpaid', 'Scenario 38d: legitimate create row stays unpaid');

$okRows = json_decode($sDb->receipts[50]['rows'], true);
$okRows[0]['rowPayment'] = 'pending';
$okRows[1]['weight'] = 23;
$okRows[] = makeRow('r-new-ok', '203', 'مكتب السلام', 10, 12, 30, 0);
$r38Ok = runUpdateFlow($sDb, $sReceiptRepo, $sTreasuryRepo, $sLedgerRepo, $sOfficeRepo, $sOwnerRepo, ['rows' => $okRows]);
guardAssert($r38Ok['code'] === ReceiptRepository::RESULT_OK, 'Scenario 38d: legitimate update with unpaid + new row + unchanged disbursed row succeeds');
$saved38 = json_decode($sDb->receipts[50]['rows'], true);
$saved38R3 = array_values(array_filter($saved38, fn($r) => $r['row_id'] === 'r3'))[0];
guardAssert($saved38R3['disbursement_status'] === 'paid', 'Scenario 38d: disbursed row r3 stays paid');
guardAssert($sDb->treasury === $sSnapT && $sDb->ledger === $sSnapL, 'Scenario 38d: movements byte-for-byte identical');
$passed += 1;

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 39: VehicleLedgerRepository::resolveOfficeForRow()
//   - Normalized name matching (trim, collapse whitespace, case folding)
//   - office_id fallback when row office name is empty or renamed/stale
//   - Name match takes priority over stale office_id
//   - Returns null when no active office resolves
// ─────────────────────────────────────────────────────────────────────────────
$resolveOffices = [
    ['id' => 10, 'username' => 'u1', 'name' => 'مكتب السلام',  'deleted_at' => null],
    ['id' => 20, 'username' => 'u1', 'name' => 'Office Alpha', 'deleted_at' => null],
];

$r39NameNorm = VehicleLedgerRepository::resolveOfficeForRow(
    ['office' => '  مكتب   السلام  ', 'office_id' => 20],
    $resolveOffices
);
guardAssert($r39NameNorm !== null && (int)$r39NameNorm['id'] === 10, 'Scenario 39a: trimmed/collapsed Arabic name matches active office and takes priority over stale office_id');

$r39CaseNorm = VehicleLedgerRepository::resolveOfficeForRow(
    ['office' => '  office   ALPHA  '],
    $resolveOffices
);
guardAssert($r39CaseNorm !== null && (int)$r39CaseNorm['id'] === 20, 'Scenario 39b: case-insensitive collapsed whitespace name matches active office');

$r39EmptyFallback = VehicleLedgerRepository::resolveOfficeForRow(
    ['office' => '   ', 'office_id' => 20],
    $resolveOffices
);
guardAssert($r39EmptyFallback !== null && (int)$r39EmptyFallback['id'] === 20, 'Scenario 39c: empty office name falls back to office_id');

$r39RenamedFallback = VehicleLedgerRepository::resolveOfficeForRow(
    ['office' => 'مكتب قديم بعد التغيير', 'office_id' => 10],
    $resolveOffices
);
guardAssert($r39RenamedFallback !== null && (int)$r39RenamedFallback['id'] === 10, 'Scenario 39d: unmatched renamed office name falls back to office_id');

$r39Unresolved = VehicleLedgerRepository::resolveOfficeForRow(
    ['office' => 'مكتب غير موجود', 'office_id' => 999],
    $resolveOffices
);
guardAssert($r39Unresolved === null, 'Scenario 39e: unknown name and unknown office_id return null');

$r39EmptyBoth = VehicleLedgerRepository::resolveOfficeForRow(
    ['office' => '', 'office_id' => 0],
    $resolveOffices
);
guardAssert($r39EmptyBoth === null, 'Scenario 39f: empty name and invalid office_id return null');
$passed += 1;

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 40: ReceiptRepository::validateRowDisbursementPair()
//   - Single active treasury + ledger pair accepted
//   - Duplicate (>1) active treasury rows rejected (RESULT_INCONSISTENT_LEDGER)
//   - Duplicate (>1) active vehicle_ledger rows rejected
//   - Reversed and soft-deleted historical rows ignored
//   - Reversed-only rows accepted when expectedState === 'unpaid'
// ─────────────────────────────────────────────────────────────────────────────
$pClock = '2026-12-21 12:00:00.000';
[$pDb, $pReceiptRepo, $pTreasuryRepo, $pLedgerRepo, $pOfficeRepo] = makeWorld($pClock);
$pPayRes = runTx($pDb, fn() => $pReceiptRepo->transitionRowDisbursementStatus(50, 'r3', 'paid', 'u1', $pTreasuryRepo, $pLedgerRepo, $pOfficeRepo));
guardAssert($pPayRes['code'] === ReceiptRepository::RESULT_OK, 'Scenario 40 setup: initial r3 disbursement succeeds');
$r3RefId = ReceiptRepository::buildRowDisbursementRefId(50, 'r3');
$r3ExpectedCents = VehicleLedgerRepository::calculateRowNetAndSarfCents(
    array_values(array_filter(json_decode($pDb->receipts[50]['rows'], true), fn($r) => $r['row_id'] === 'r3'))[0]
)['total_cents'];

// 40a. Exactly one active pair is accepted
$pairOk = runTx($pDb, fn() => ReceiptRepository::validateRowDisbursementPair('u1', $r3RefId, 'paid', $r3ExpectedCents, '10', $pTreasuryRepo, $pLedgerRepo));
guardAssert($pairOk['valid'] === true && count($pairOk['treasury']) === 1 && count($pairOk['ledger']) === 1, 'Scenario 40a: single active pair is valid');

// 40b. Reversed and soft-deleted rows alongside the active pair are ignored
$origPairT = reset($pDb->treasury);
$origPairL = reset($pDb->ledger);
$pDb->treasury[9001] = array_merge($origPairT, ['id' => 9001, 'is_reversed' => 1, 'deleted_at' => null]);
$pDb->treasury[9002] = array_merge($origPairT, ['id' => 9002, 'is_reversed' => 0, 'deleted_at' => '2026-12-21 12:01:00.000']);
$pDb->ledger[9001]   = array_merge($origPairL, ['id' => 9001, 'is_reversed' => 1, 'deleted_at' => null]);
$pDb->ledger[9002]   = array_merge($origPairL, ['id' => 9002, 'is_reversed' => 0, 'deleted_at' => '2026-12-21 12:01:00.000']);
$pairWithHist = runTx($pDb, fn() => ReceiptRepository::validateRowDisbursementPair('u1', $r3RefId, 'paid', $r3ExpectedCents, '10', $pTreasuryRepo, $pLedgerRepo));
guardAssert($pairWithHist['valid'] === true, 'Scenario 40b: reversed and soft-deleted rows are excluded from active pair validation');

// 40c. Duplicate (>1) active treasury rows rejected directly and via transitionRowDisbursementStatus
$pDb->treasury[9003] = array_merge($origPairT, ['id' => 9003, 'is_reversed' => 0, 'deleted_at' => null]);
$dupTreasuryCheck = runTx($pDb, fn() => ReceiptRepository::validateRowDisbursementPair('u1', $r3RefId, 'paid', $r3ExpectedCents, '10', $pTreasuryRepo, $pLedgerRepo));
guardAssert($dupTreasuryCheck['valid'] === false, 'Scenario 40c: duplicate active treasury rows must fail validation');
$dupTransition = runTx($pDb, fn() => $pReceiptRepo->transitionRowDisbursementStatus(50, 'r3', 'paid', 'u1', $pTreasuryRepo, $pLedgerRepo, $pOfficeRepo));
guardAssert($dupTransition['code'] === ReceiptRepository::RESULT_INCONSISTENT_LEDGER, 'Scenario 40c: duplicate active treasury rows return RESULT_INCONSISTENT_LEDGER');
unset($pDb->treasury[9003]);

// 40d. Duplicate (>1) active vehicle_ledger rows rejected
$pDb->ledger[9003] = array_merge($origPairL, ['id' => 9003, 'is_reversed' => 0, 'deleted_at' => null]);
$dupLedgerCheck = runTx($pDb, fn() => ReceiptRepository::validateRowDisbursementPair('u1', $r3RefId, 'paid', $r3ExpectedCents, '10', $pTreasuryRepo, $pLedgerRepo));
guardAssert($dupLedgerCheck['valid'] === false, 'Scenario 40d: duplicate active vehicle_ledger rows must fail validation');
unset($pDb->ledger[9003]);

// 40e. Reversed-only rows accepted when expectedState === 'unpaid'
$origTKey = array_key_first($pDb->treasury);
$origLKey = array_key_first($pDb->ledger);
$pDb->treasury[$origTKey]['is_reversed'] = 1;
$pDb->ledger[$origLKey]['is_reversed'] = 1;
$unpaidRevCheck = runTx($pDb, fn() => ReceiptRepository::validateRowDisbursementPair('u1', $r3RefId, 'unpaid', 0, '10', $pTreasuryRepo, $pLedgerRepo));
guardAssert($unpaidRevCheck['valid'] === true && $unpaidRevCheck['treasury'] === [] && $unpaidRevCheck['ledger'] === [], 'Scenario 40e: reversed-only rows are valid for unpaid state');
$passed += 1;

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 41: OfficeRepository::getAllByUsername()
//   - Returns active offices for requested username only
//   - Excludes soft-deleted offices and other users' active offices
//   - Soft-deleted office cannot be resolved for new row disbursements
// ─────────────────────────────────────────────────────────────────────────────
$oClock = '2026-12-22 09:00:00.000';
[$oDb, $oReceiptRepo, $oTreasuryRepo, $oLedgerRepo, $oOfficeRepo] = makeWorld($oClock);
$oDb->offices[] = ['id' => 30, 'username' => 'u1', 'name' => 'مكتب محذوف', 'deleted_at' => '2026-12-01 00:00:00.000'];
$oDb->offices[] = ['id' => 40, 'username' => 'u2', 'name' => 'مكتب مستخدم آخر', 'deleted_at' => null];

$u1Offices = $oOfficeRepo->getAllByUsername('u1');
$u1OfficeIds = array_map(fn($o) => (int)$o['id'], $u1Offices);
sort($u1OfficeIds);
guardAssert($u1OfficeIds === [10, 20], 'Scenario 41a: getAllByUsername(u1) returns only active u1 offices (excludes deleted 30 and u2 office 40)');

$u2Offices = $oOfficeRepo->getAllByUsername('u2');
$u2OfficeIds = array_map(fn($o) => (int)$o['id'], $u2Offices);
guardAssert($u2OfficeIds === [40], 'Scenario 41b: getAllByUsername(u2) returns only u2 active offices');

// Paying a row linked solely to soft-deleted office 30 must be rejected with RESULT_INVALID
$oRows = json_decode($oDb->receipts[50]['rows'], true);
$oRows[] = makeRow('r-del-office', '199', 'مكتب محذوف', 30, 10, 20, 0);
$oDb->receipts[50]['rows'] = json_encode($oRows, JSON_UNESCAPED_UNICODE);
$delOfficePay = runTx($oDb, fn() => $oReceiptRepo->transitionRowDisbursementStatus(50, 'r-del-office', 'paid', 'u1', $oTreasuryRepo, $oLedgerRepo, $oOfficeRepo));
guardAssert($delOfficePay['code'] === ReceiptRepository::RESULT_INVALID, 'Scenario 41c: soft-deleted office cannot receive new row disbursement');
$passed += 1;

echo "PASS: {$passed} scenario groups verified\n";
