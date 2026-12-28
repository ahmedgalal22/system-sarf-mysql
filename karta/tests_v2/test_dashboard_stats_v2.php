<?php
/**
 * Standalone PHP mock-PDO contract tests for DashboardStatsRepository (Phase 1).
 *
 * IMPORTANT: SyntheticDashPDO is a PHP mock-PDO contract double — it validates the SQL
 * strings emitted by DashboardStatsRepository and evaluates fixtures in PHP. It is NOT
 * real MySQL/MariaDB SQL execution and does NOT prove MariaDB collation, strict modes,
 * BIGINT overflow, TRIM Unicode behavior, EXPLAIN plans, or the HTTP endpoint
 * GET /api/stats/dashboard-summary.php (verify all of those in local XAMPP/MariaDB).
 *
 * Run with: php karta/tests_v2/test_dashboard_stats_v2.php
 */

require_once __DIR__ . '/../repositories/DashboardStatsRepository.php';

function dsAssert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class SyntheticDashStmt extends PDOStatement {
    private SyntheticDashPDO $db;
    private string $sql;
    private array $bound = [];
    private array $rows = [];
    private int $cursor = 0;

    public function __construct(SyntheticDashPDO $db, string $sql) {
        $this->db = $db;
        $this->sql = $sql;
    }

    public function bindValue($param, $value, $type = PDO::PARAM_STR): bool {
        $this->bound[$param] = $value;
        return true;
    }

    public function execute(?array $params = null): bool {
        if ($params !== null) {
            foreach ($params as $k => $v) {
                $this->bound[$k] = $v;
            }
        }
        $this->rows = $this->db->runQuery($this->sql, $this->bound);
        $this->cursor = 0;
        return true;
    }

    public function fetch($mode = PDO::FETCH_DEFAULT, $cursorOrientation = PDO::FETCH_ORI_NEXT, $cursorOffset = 0) {
        if ($this->cursor >= count($this->rows)) return false;
        return $this->rows[$this->cursor++];
    }
}

final class SyntheticDashPDO extends PDO {
    public array $treasury = [];
    public array $owners = [];
    public array $ledger = [];
    public array $queries = [];
    public ?array $overrideRows = null;

    public function __construct() {
        // Skip parent::__construct (no live DB in unit tests).
    }

    public function prepare($query, $options = null): PDOStatement|false {
        return new SyntheticDashStmt($this, $query);
    }

    public function runQuery(string $sql, array $params): array {
        $this->queries[] = ['sql' => $sql, 'params' => $params];
        if ($this->overrideRows !== null) {
            return $this->overrideRows;
        }
        if (str_contains($sql, 'FROM treasury')) {
            return [['total_cents' => $this->evalTreasury($sql, $params)]];
        }
        if (str_contains($sql, 'FROM vehicle_owners o')) {
            return [['total_cents' => $this->evalPending($params)]];
        }
        throw new RuntimeException('Unexpected SQL: ' . $sql);
    }

    private function evalTreasury(string $sql, array $params): int {
        $norm = preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);

        // Fail loudly if any required production SELECT/FROM/filter/date clause is missing
        dsAssert(
            str_contains($norm, 'SELECT CAST(COALESCE(SUM(amount), 0) AS SIGNED) AS total_cents'),
            'Treasury aggregate SQL must select SUM(amount) as SIGNED total_cents: ' . $norm
        );
        dsAssert(str_contains($norm, 'FROM treasury'), 'Treasury aggregate SQL must query FROM treasury: ' . $norm);
        dsAssert(
            !preg_match('/\bvehicle_ledger\b|\bJOIN\b/i', $norm),
            'Treasury aggregate SQL must not reference vehicle_ledger or JOINs: ' . $norm
        );
        dsAssert(array_key_exists(':u', $params), 'Treasury aggregate query must bind :u');
        foreach (['username = :u', 'deleted_at IS NULL', 'is_reversed = 0'] as $requiredClause) {
            dsAssert(
                str_contains($norm, $requiredClause),
                "Treasury aggregate SQL missing required clause [{$requiredClause}]: {$norm}"
            );
        }

        $hasFromParam = array_key_exists(':from_date', $params);
        $hasToParam = array_key_exists(':to_date', $params);
        if ($hasFromParam) {
            dsAssert(str_contains($norm, '`date` >= :from_date'), 'Missing `date` >= :from_date clause: ' . $norm);
        } else {
            dsAssert(!str_contains($norm, ':from_date'), 'Unexpected :from_date clause without bound parameter: ' . $norm);
        }
        $toAllowsNull = false;
        if ($hasToParam) {
            if ($hasFromParam) {
                dsAssert(
                    str_contains($norm, '`date` <= :to_date') && !str_contains($norm, '(`date` IS NULL OR `date` <= :to_date)'),
                    'Both-bounds SQL must use strict `date` <= :to_date: ' . $norm
                );
            } else {
                $toAllowsNull = str_contains($norm, '(`date` IS NULL OR `date` <= :to_date)');
                dsAssert($toAllowsNull, 'to_date-only SQL must include (`date` IS NULL OR `date` <= :to_date): ' . $norm);
            }
        } else {
            dsAssert(!str_contains($norm, ':to_date'), 'Unexpected :to_date clause without bound parameter: ' . $norm);
        }

        $sum = 0;
        $u = (string) $params[':u'];
        $from = $params[':from_date'] ?? null;
        $to = $params[':to_date'] ?? null;

        if (str_contains($norm, "effect IN ('salfa', 'receipt_payout')")) {
            $mode = 'card_payouts';
        } elseif (str_contains($norm, "reference_type = 'receipt_row_disbursement'")) {
            foreach ([
                "reference_type = 'receipt_row_disbursement'",
                "effect = 'row_disbursement'",
                "`type` = 'deposit'",
                "client_type = 'office'",
            ] as $officeClause) {
                dsAssert(
                    str_contains($norm, $officeClause),
                    "Office collections SQL missing required clause [{$officeClause}]: {$norm}"
                );
            }
            $mode = 'office_collections';
        } elseif (str_contains($norm, "effect IN ('expense', 'salary')")) {
            $mode = 'expenses_and_salaries';
        } else {
            throw new RuntimeException('Unrecognized treasury aggregate query: ' . $norm);
        }

        foreach ($this->treasury as $r) {
            if (($r['username'] ?? '') !== $u) continue;
            if (($r['deleted_at'] ?? null) !== null) continue;
            if ((int) ($r['is_reversed'] ?? 0) !== 0) continue;

            $d = $r['date'] ?? null;
            if ($from !== null && ($d === null || $d < $from)) continue;
            if ($to !== null) {
                if ($d === null) {
                    if (!$toAllowsNull) continue;
                } elseif ($d > $to) {
                    continue;
                }
            }

            if ($mode === 'card_payouts') {
                if (!in_array($r['effect'] ?? '', ['salfa', 'receipt_payout'], true)) continue;
            } elseif ($mode === 'office_collections') {
                if (($r['reference_type'] ?? '') !== 'receipt_row_disbursement') continue;
                if (($r['effect'] ?? '') !== 'row_disbursement') continue;
                if (($r['type'] ?? '') !== 'deposit') continue;
                if (($r['client_type'] ?? '') !== 'office') continue;
            } elseif ($mode === 'expenses_and_salaries') {
                if (!in_array($r['effect'] ?? '', ['expense', 'salary'], true)) continue;
            }

            $sum += (int) ($r['amount'] ?? 0);
        }
        return $sum;
    }

    private function evalPending(array $params): int {
        $ownerU = (string) ($params[':owner_u'] ?? '');
        $ledgerU = (string) ($params[':ledger_u'] ?? '');
        $balances = [];

        foreach ($this->owners as $o) {
            if (($o['username'] ?? '') !== $ownerU) continue;
            if (($o['deleted_at'] ?? null) !== null) continue;
            if (trim((string) ($o['name'] ?? '')) === '') continue;

            $oid = (string) $o['id'];
            $bal = 0;
            $hasRows = false;
            foreach ($this->ledger as $l) {
                if (($l['username'] ?? '') !== $ledgerU) continue;
                if (($l['client_type'] ?? '') !== 'owner') continue;
                if ((string) ($l['client_id'] ?? '') !== $oid) continue;
                if (($l['deleted_at'] ?? null) !== null) continue;
                if ((int) ($l['is_reversed'] ?? 0) !== 0) continue;

                $hasRows = true;
                $amt = (int) ($l['amount'] ?? 0);
                $type = (string) ($l['type'] ?? '');
                if ($type === 'deposit') $bal += $amt;
                elseif ($type === 'withdraw') $bal -= $amt;
                elseif ($type === 'OFFICE_DEPOSIT' || $type === 'receipt_due') $bal += $amt;
                elseif ($type === 'OFFICE_WITHDRAW_AUTO' || $type === 'receipt_payment') $bal -= abs($amt);
            }
            if ($hasRows) {
                $balances[$oid] = $bal;
            }
        }

        $pending = 0;
        foreach ($balances as $bal) {
            if ($bal < 0) $pending += abs($bal);
        }
        return $pending;
    }
}

$pdo = new SyntheticDashPDO();
$pdo->treasury = [
    // Card 1: effect-based inclusion regardless of reference_type, type, or client_id
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'salfa',            'reference_type' => 'salfa',                    'client_id' => '1',  'client_type' => 'owner',  'amount' => 40000, 'date' => '2026-11-28', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'salfa',            'reference_type' => null,                       'client_id' => null, 'client_type' => null,     'amount' => 30000, 'date' => '2026-12-03', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'receipt_payout',   'reference_type' => 'receipt_payment_status',   'client_id' => '1',  'client_type' => 'owner',  'amount' => 25000, 'date' => '2026-12-10', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'receipt_payout',   'reference_type' => 'receipt',                  'client_id' => '1',  'client_type' => 'owner',  'amount' => 5000,  'date' => '2026-12-12', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'salfa',            'reference_type' => 'legacy_salfa',             'client_id' => null, 'client_type' => null,     'amount' => 15000, 'date' => null,         'is_reversed' => 0, 'deleted_at' => null],
    // Excluded from Card 1
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'owner_deduction',  'reference_type' => 'owner_deduction',          'client_id' => '1',  'client_type' => 'owner',  'amount' => 9999,  'date' => '2026-12-05', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'salfa',            'reference_type' => 'salfa',                    'client_id' => '1',  'client_type' => 'owner',  'amount' => 11111, 'date' => '2026-12-05', 'is_reversed' => 1, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'receipt_payout',   'reference_type' => 'receipt_payment_status',   'client_id' => '1',  'client_type' => 'owner',  'amount' => 22222, 'date' => '2026-12-05', 'is_reversed' => 0, 'deleted_at' => '2026-12-06 00:00:00'],
    ['username' => 'u2', 'type' => 'withdraw', 'effect' => 'salfa',            'reference_type' => 'salfa',                    'client_id' => '1',  'client_type' => 'owner',  'amount' => 77777, 'date' => '2026-12-05', 'is_reversed' => 0, 'deleted_at' => null],

    // Card 2: Office Collections
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'client_id' => '10', 'client_type' => 'office', 'amount' => 150000, 'date' => '2026-12-01', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'client_id' => '11', 'client_type' => 'office', 'amount' => 50000,  'date' => '2026-12-15', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'client_id' => '10', 'client_type' => 'office', 'amount' => 10000,  'date' => null,         'is_reversed' => 0, 'deleted_at' => null],
    // Excluded from Card 2
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'client_id' => '10', 'client_type' => 'owner',  'amount' => 8888,   'date' => '2026-12-05', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'client_id' => '10', 'client_type' => 'office', 'amount' => 7777,   'date' => '2026-12-05', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'client_id' => '10', 'client_type' => 'office', 'amount' => 6666,   'date' => '2026-12-05', 'is_reversed' => 1, 'deleted_at' => null],
    ['username' => 'u2', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'client_id' => '10', 'client_type' => 'office', 'amount' => 99999,  'date' => '2026-12-05', 'is_reversed' => 0, 'deleted_at' => null],

    // Card 3: Expenses & Salaries
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'expense',          'reference_type' => 'expense',                  'amount' => 12000, 'date' => '2026-12-02', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'salary',           'reference_type' => 'salary',                   'amount' => 38000, 'date' => '2026-12-10', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'expense',          'reference_type' => 'expense',                  'amount' => 3000,  'date' => null,         'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'expense',          'reference_type' => 'expense',                  'amount' => 4444,  'date' => '2026-12-10', 'is_reversed' => 1, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'salary',           'reference_type' => 'salary',                   'amount' => 5555,  'date' => '2026-12-10', 'is_reversed' => 0, 'deleted_at' => '2026-12-11 00:00:00'],
    ['username' => 'u2', 'type' => 'withdraw', 'effect' => 'expense',          'reference_type' => 'expense',                  'amount' => 9999,  'date' => '2026-12-10', 'is_reversed' => 0, 'deleted_at' => null],
];

$pdo->owners = [
    ['id' => 1, 'username' => 'u1', 'name' => 'أحمد', 'deleted_at' => null],
    ['id' => 2, 'username' => 'u1', 'name' => 'محمد', 'deleted_at' => null],
    ['id' => 3, 'username' => 'u1', 'name' => '   ',  'deleted_at' => null],
    ['id' => 4, 'username' => 'u1', 'name' => 'محذوف', 'deleted_at' => '2026-12-01 00:00:00'],
    ['id' => 5, 'username' => 'u2', 'name' => 'مستخدم آخر', 'deleted_at' => null],
];

$pdo->ledger = [
    ['username' => 'u1', 'client_id' => '1', 'client_type' => 'owner',  'type' => 'receipt_due',     'amount' => 10000, 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'client_id' => '1', 'client_type' => 'owner',  'type' => 'receipt_payment', 'amount' => 15000, 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'client_id' => '1', 'client_type' => 'owner',  'type' => 'withdraw',        'amount' => 90000, 'is_reversed' => 1, 'deleted_at' => null],
    ['username' => 'u1', 'client_id' => '1', 'client_type' => 'owner',  'type' => 'withdraw',        'amount' => 90000, 'is_reversed' => 0, 'deleted_at' => '2026-12-01 00:00:00'],
    ['username' => 'u1', 'client_id' => '1', 'client_type' => 'office', 'type' => 'withdraw',        'amount' => 90000, 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u2', 'client_id' => '1', 'client_type' => 'owner',  'type' => 'withdraw',        'amount' => 90000, 'is_reversed' => 0, 'deleted_at' => null],
    // Signed withdraw: -(-2000) = +2000 (not pending)
    ['username' => 'u1', 'client_id' => '2', 'client_type' => 'owner',  'type' => 'withdraw',        'amount' => -2000, 'is_reversed' => 0, 'deleted_at' => null],
    // Blank / deleted / other user owners ignored
    ['username' => 'u1', 'client_id' => '3', 'client_type' => 'owner',  'type' => 'withdraw',        'amount' => 50000, 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'client_id' => '4', 'client_type' => 'owner',  'type' => 'withdraw',        'amount' => 50000, 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u2', 'client_id' => '5', 'client_type' => 'owner',  'type' => 'withdraw',        'amount' => 50000, 'is_reversed' => 0, 'deleted_at' => null],
];

$repo = new DashboardStatsRepository($pdo);

// Exactly 4 approved fields — no net_profit_cents
$dec = $repo->getSummary('u1', '2026-12-01', '2026-12-31');
dsAssert(
    array_keys($dec) === [
        'total_card_payouts_cents',
        'office_collections_cents',
        'expenses_and_salaries_cents',
        'pending_amounts_cents',
    ],
    'getSummary must return exactly the 4 approved fields (no net_profit_cents)'
);
dsAssert($dec['total_card_payouts_cents'] === 60000, 'Dec card payouts = 30000 + 25000 + 5000 (reference_type independent)');
dsAssert($dec['office_collections_cents'] === 200000, 'Dec office collections = 150000 + 50000 (NULL date excluded with both bounds)');
dsAssert($dec['expenses_and_salaries_cents'] === 50000, 'Dec expenses & salaries = 12000 + 38000 (NULL date excluded with both bounds)');
dsAssert($dec['pending_amounts_cents'] === 5000, 'Pending amounts = 5000 (period-independent)');
dsAssert(count($pdo->queries) === 4, 'getSummary must run exactly 4 SQL queries');

// to_date-only includes NULL treasury.date on all 3 period-sensitive cards
$toOnly = $repo->getSummary('u1', null, '2026-12-10');
dsAssert($toOnly['total_card_payouts_cents'] === 110000, 'to_date-only includes Nov 40000 + Dec 30000 + Dec 25000 + NULL 15000');
dsAssert($toOnly['office_collections_cents'] === 160000, 'to_date-only includes Dec 1 150000 + NULL 10000');
dsAssert($toOnly['expenses_and_salaries_cents'] === 53000, 'to_date-only includes Dec 2 12000 + Dec 10 38000 + NULL 3000');

// Unbounded includes NULL treasury.date
$all = $repo->getSummary('u1', null, null);
dsAssert($all['total_card_payouts_cents'] === 115000, 'Unbounded card payouts includes all non-reversed active rows');

// Phase 4A: scope=period / scope=pending individual method checks
$pdo->queries = [];
$periodOnly = [
    'total_card_payouts_cents'    => $repo->getCardPayoutsCents('u1', '2026-12-01', '2026-12-31'),
    'office_collections_cents'    => $repo->getOfficeCollectionsCents('u1', '2026-12-01', '2026-12-31'),
    'expenses_and_salaries_cents' => $repo->getExpensesAndSalariesCents('u1', '2026-12-01', '2026-12-31'),
];
dsAssert(count($pdo->queries) === 3, 'scope=period must run exactly 3 treasury SQL queries (no pending query)');
dsAssert($periodOnly['office_collections_cents'] === 200000, 'period-only office collections match');

$pdo->queries = [];
$pendingOnly = $repo->getPendingAmountsCents('u1');
dsAssert(count($pdo->queries) === 1, 'scope=pending must run exactly 1 pending SQL query (no treasury queries)');
dsAssert($pendingOnly === 5000, 'pending-only matches getSummary pending_amounts_cents');

// Date validation
$d = DashboardStatsRepository::parseDateBounds(['from_date' => '2026-12-01', 'to_date' => '2026-12-31']);
dsAssert($d === ['from_date' => '2026-12-01', 'to_date' => '2026-12-31'], 'Valid range parsed');
$emptyDates = DashboardStatsRepository::parseDateBounds(['from_date' => '  ', 'to_date' => '']);
dsAssert($emptyDates === ['from_date' => null, 'to_date' => null], 'Whitespace dates normalized to null');

foreach ([
    ['from_date' => '2026-12-31', 'to_date' => '2026-12-01'],
    ['from_date' => '2026-02-30'],
    ['to_date' => 'not-a-date'],
] as $badQuery) {
    $threw = false;
    try {
        DashboardStatsRepository::parseDateBounds($badQuery);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    dsAssert($threw, 'Invalid or reversed date range must throw InvalidArgumentException');
}

// Explicit failure on missing/null aggregate result (must never silently return 0)
foreach ([[], [['wrong_col' => 10]], [['total_cents' => null]]] as $malformed) {
    $pdo->overrideRows = $malformed;
    $threw = false;
    try {
        $repo->getCardPayoutsCents('u1');
    } catch (RuntimeException $e) {
        $threw = true;
    }
    dsAssert($threw, 'Malformed aggregate row must throw RuntimeException');
}

// Office collections edge cases against DashboardStatsRepository::getOfficeCollectionsCents()
$edgePdo = new SyntheticDashPDO();
$edgePdo->treasury = [
    // Multiple offices, including historical row referencing a later-deleted office (99)
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'reference_id' => 'rec-1:r1', 'client_id' => '10', 'client_type' => 'office', 'amount' => 865000, 'date' => '2026-12-01', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'reference_id' => 'rec-1:r2', 'client_id' => '11', 'client_type' => 'office', 'amount' => 332500, 'date' => '2026-12-15', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'reference_id' => 'rec-2:r1', 'client_id' => '99', 'client_type' => 'office', 'amount' => 100000, 'date' => '2026-12-18', 'is_reversed' => 0, 'deleted_at' => null],
    // Same-period reversal + re-disbursement with identical reference_id -> counts active once
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'reference_id' => 'rec-4:r1', 'client_id' => '10', 'client_type' => 'office', 'amount' => 250000, 'date' => '2026-12-06', 'is_reversed' => 1, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'reference_id' => 'rec-4:r1', 'client_id' => '10', 'client_type' => 'office', 'amount' => 250000, 'date' => '2026-12-20', 'is_reversed' => 0, 'deleted_at' => null],
    // Cross-period reversal (Dec) + re-disbursement (Jan)
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'reference_id' => 'rec-5:r1', 'client_id' => '11', 'client_type' => 'office', 'amount' => 400000, 'date' => '2026-12-10', 'is_reversed' => 1, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'reference_id' => 'rec-5:r1', 'client_id' => '11', 'client_type' => 'office', 'amount' => 400000, 'date' => '2027-01-03', 'is_reversed' => 0, 'deleted_at' => null],
    // Payment-status-only & unrelated movements -> excluded
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'receipt_payout',   'reference_type' => 'receipt_payment_status',   'reference_id' => 'rec-6',    'client_id' => '1',  'client_type' => 'owner',  'amount' => 430000, 'date' => '2026-12-12', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'receipt_payout',   'reference_type' => 'receipt_payment_status',   'reference_id' => 'rec-6',    'client_id' => '10', 'client_type' => 'office', 'amount' => 430000, 'date' => '2026-12-12', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'manual_deposit',   'reference_type' => 'manual',                   'reference_id' => 'man-1',    'client_id' => '10', 'client_type' => 'office', 'amount' => 999900, 'date' => '2026-12-12', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'OFFICE_WITHDRAW_AUTO', 'effect' => 'office_deduction', 'reference_type' => 'receipt_auto_deduction', 'reference_id' => 'rec-6:r1', 'client_id' => '10', 'client_type' => 'office', 'amount' => 440000, 'date' => '2026-12-12', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'expense',          'reference_type' => 'expense',                  'reference_id' => 'exp-1',    'client_id' => null, 'client_type' => null,     'amount' => 50000,  'date' => '2026-12-12', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'withdraw', 'effect' => 'salary',           'reference_type' => 'salary',                   'reference_id' => 'sal-1',    'client_id' => null, 'client_type' => null,     'amount' => 80000,  'date' => '2026-12-12', 'is_reversed' => 0, 'deleted_at' => null],
    ['username' => 'u1', 'type' => 'deposit',  'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'reference_id' => 'rec-7:r1', 'client_id' => '10', 'client_type' => 'office', 'amount' => 777700, 'date' => '2026-12-12', 'is_reversed' => 0, 'deleted_at' => '2026-12-13 00:00:00'],
];
// Paired vehicle_ledger rows must never be queried or double-counted
$edgePdo->ledger = [
    ['username' => 'u1', 'client_id' => '10', 'client_type' => 'office', 'type' => 'OFFICE_DEPOSIT', 'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'reference_id' => 'rec-1:r1', 'amount' => 865000, 'is_reversed' => 0, 'deleted_at' => null],
];
$edgeRepo = new DashboardStatsRepository($edgePdo);
dsAssert($edgeRepo->getOfficeCollectionsCents('u1', '2026-12-01', '2026-12-31') === 1547500, 'Dec office collections = 865000 + 332500 + 100000 + 250000');
dsAssert($edgeRepo->getOfficeCollectionsCents('u1', '2027-01-01', '2027-01-31') === 400000, 'Jan office collections includes cross-period re-disbursement');
dsAssert($edgeRepo->getOfficeCollectionsCents('u1', null, null) === 1947500, 'Unbounded office collections equals Dec + Jan');
dsAssert(count($edgePdo->queries) === 3, 'Office collections edge suite must run exactly 3 treasury queries');
foreach ($edgePdo->queries as $q) {
    dsAssert(str_contains($q['sql'], 'FROM treasury') && !str_contains($q['sql'], 'vehicle_ledger'), 'Office collections must query treasury only');
}

// Isolated reversed-only fixture must return exactly zero (bounded and unbounded)
$revOnlyPdo = new SyntheticDashPDO();
$revOnlyPdo->treasury = [
    ['username' => 'u1', 'type' => 'deposit', 'effect' => 'row_disbursement', 'reference_type' => 'receipt_row_disbursement', 'reference_id' => 'rec-rev-only:r1', 'client_id' => '10', 'client_type' => 'office', 'amount' => 250000, 'date' => '2026-12-05', 'is_reversed' => 1, 'deleted_at' => null],
];
$revOnlyRepo = new DashboardStatsRepository($revOnlyPdo);
dsAssert($revOnlyRepo->getOfficeCollectionsCents('u1', '2026-12-01', '2026-12-31') === 0, 'Isolated reversed-only office collection (bounded) must be 0');
dsAssert($revOnlyRepo->getOfficeCollectionsCents('u1', null, null) === 0, 'Isolated reversed-only office collection (unbounded) must be 0');

echo "PASS: test_dashboard_stats_v2.php\n";
