<?php
/**
 * repositories/DashboardStatsRepository.php — Read-only SQL aggregates for Dashboard cards (Phase 1)
 *
 * Returns the 4 independently aggregated values (BIGINT integer cents):
 *   1. total_card_payouts_cents    — treasury (`effect IN ('salfa', 'receipt_payout')`) by treasury.date
 *   2. office_collections_cents    — treasury (`receipt_row_disbursement` / `row_disbursement` deposits) by treasury.date
 *   3. expenses_and_salaries_cents — treasury (`effect IN ('expense', 'salary')`) by treasury.date
 *   4. pending_amounts_cents       — vehicle_owners + vehicle_ledger negative current balances (period-independent)
 *
 * Net Profit is intentionally NOT calculated or returned here; Phase 2 calculates it in
 * frontend JavaScript from the three displayed period-sensitive card values.
 *
 * RULES:
 *   - Read-only; never mutates data or financial state.
 *   - Always scoped strictly to the authenticated username.
 *   - Uses distinct named PDO placeholders (compatible with ATTR_EMULATE_PREPARES => false).
 *   - Aggregates inside MySQL/MariaDB; never loads full tables.
 *   - Throws RuntimeException if an aggregate query fails to return a valid integer result.
 */

require_once __DIR__ . '/../core/allFormsSearchDates.php';

class DashboardStatsRepository {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    /**
     * Validate optional inclusive YYYY-MM-DD date boundaries for period-scoped cards.
     * Reuses core/allFormsSearchDates.php and rejects reversed ranges (to_date < from_date).
     *
     * @param array<string, mixed> $query
     * @return array{from_date: ?string, to_date: ?string}
     */
    public static function parseDateBounds(array $query): array {
        $dates = parseAllFormsSearchDates($query);
        if ($dates['from_date'] !== null && $dates['to_date'] !== null && $dates['to_date'] < $dates['from_date']) {
            throw new InvalidArgumentException('تاريخ النهاية لا يمكن أن يكون أقدم من تاريخ البداية');
        }
        return $dates;
    }

    /**
     * Append optional inclusive YYYY-MM-DD bounds on `treasury.date`.
     * Matches TreasuryRepository2.php and dashboard.js: when only to_date is supplied,
     * rows with NULL date remain included.
     *
     * @param array<int, string> $clauses
     * @param array<string, string> $params
     */
    private static function applyDateBounds(array &$clauses, array &$params, ?string $fromDate, ?string $toDate): void {
        if ($fromDate !== null) {
            $clauses[] = '`date` >= :from_date';
            $params[':from_date'] = $fromDate;
        }
        if ($toDate !== null) {
            $clauses[] = $fromDate !== null
                ? '`date` <= :to_date'
                : '(`date` IS NULL OR `date` <= :to_date)';
            $params[':to_date'] = $toDate;
        }
    }

    /**
     * Execute a single-value integer-cents aggregate query using strict string bindings.
     * Fails explicitly if the expected `total_cents` column is missing or null.
     *
     * @param array<string, string> $params
     */
    private function fetchAggregateCents(string $sql, array $params): int {
        $stmt = $this->db->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !array_key_exists('total_cents', $row) || $row['total_cents'] === null) {
            throw new RuntimeException('Dashboard aggregate query returned a missing or null result');
        }
        return (int) $row['total_cents'];
    }

    /**
     * Card 1: Total Card Payouts (إجمالي صرف الكارتات).
     *
     * Matches established treasury reporting semantics (TreasuryRepository2.php, treasury.js,
     * financialCalculator.js): effect-based inclusion of 'salfa' and 'receipt_payout' without
     * restricting `reference_type`, `type`, `client_id`, or `client_type`.
     * Excludes owner_deduction, row_disbursement, unrelated effects, reversals, and soft-deleted rows.
     */
    public function getCardPayoutsCents(string $username, ?string $fromDate = null, ?string $toDate = null): int {
        $clauses = [
            'username = :u',
            'deleted_at IS NULL',
            'is_reversed = 0',
            "effect IN ('salfa', 'receipt_payout')",
        ];
        $params = [':u' => $username];
        self::applyDateBounds($clauses, $params, $fromDate, $toDate);

        $sql = 'SELECT CAST(COALESCE(SUM(amount), 0) AS SIGNED) AS total_cents'
             . ' FROM treasury'
             . ' WHERE ' . implode(' AND ', $clauses);

        return $this->fetchAggregateCents($sql, $params);
    }

    /**
     * Card 2: Office Collections (إجمالي المحصل من المكاتب).
     *
     * Approved exact predicates on treasury filtered by `treasury.date`.
     */
    public function getOfficeCollectionsCents(string $username, ?string $fromDate = null, ?string $toDate = null): int {
        $clauses = [
            'username = :u',
            "reference_type = 'receipt_row_disbursement'",
            "effect = 'row_disbursement'",
            "`type` = 'deposit'",
            "client_type = 'office'",
            'is_reversed = 0',
            'deleted_at IS NULL',
        ];
        $params = [':u' => $username];
        self::applyDateBounds($clauses, $params, $fromDate, $toDate);

        $sql = 'SELECT CAST(COALESCE(SUM(amount), 0) AS SIGNED) AS total_cents'
             . ' FROM treasury'
             . ' WHERE ' . implode(' AND ', $clauses);

        return $this->fetchAggregateCents($sql, $params);
    }

    /**
     * Card 3: Expenses and Salaries (المصروفات والمرتبات).
     *
     * Mirrors TreasuryRepository2.php and dashboard.js rules:
     * deleted_at IS NULL, is_reversed = 0, effect IN ('expense', 'salary'), filtered by `treasury.date`.
     */
    public function getExpensesAndSalariesCents(string $username, ?string $fromDate = null, ?string $toDate = null): int {
        $clauses = [
            'username = :u',
            'deleted_at IS NULL',
            'is_reversed = 0',
            "effect IN ('expense', 'salary')",
        ];
        $params = [':u' => $username];
        self::applyDateBounds($clauses, $params, $fromDate, $toDate);

        $sql = 'SELECT CAST(COALESCE(SUM(amount), 0) AS SIGNED) AS total_cents'
             . ' FROM treasury'
             . ' WHERE ' . implode(' AND ', $clauses);

        return $this->fetchAggregateCents($sql, $params);
    }

    /**
     * Card 4 (backend): Pending Amounts (المبالغ المعلقة).
     *
     * Replaces the frontend N+1 getClientBalance() fan-out with a single period-independent SQL aggregate.
     * Mirrors dashboard.js:calculatePendingCustomerBalances(), financial.js:getClientBalance(),
     * and VehicleOwnerListRepository.php:VehicleOwnerListScan::leg():
     *   - deposit                               -> +amount
     *   - withdraw                              -> -amount (signed, NOT -ABS)
     *   - OFFICE_DEPOSIT, receipt_due           -> +amount
     *   - OFFICE_WITHDRAW_AUTO, receipt_payment -> -ABS(amount)
     *   - any other type                        -> 0
     *
     * Note on MySQL limitations:
     *   - TRIM(o.name) strips ASCII space (0x20) only (unlike JS String.trim() Unicode whitespace).
     *   - ABS()/CAST(... AS SIGNED) assume balances stay within signed 64-bit BIGINT bounds.
     */
    public function getPendingAmountsCents(string $username): int {
        $sql = "SELECT CAST(COALESCE(SUM(ABS(owner_balances.balance_cents)), 0) AS SIGNED) AS total_cents
                FROM (
                    SELECT
                        o.id AS owner_id,
                        SUM(
                            CASE
                                WHEN l.`type` = 'deposit' THEN l.amount
                                WHEN l.`type` = 'withdraw' THEN -l.amount
                                WHEN l.`type` IN ('OFFICE_DEPOSIT', 'receipt_due') THEN l.amount
                                WHEN l.`type` IN ('OFFICE_WITHDRAW_AUTO', 'receipt_payment') THEN -ABS(l.amount)
                                ELSE 0
                            END
                        ) AS balance_cents
                    FROM vehicle_owners o
                    INNER JOIN vehicle_ledger l
                        ON l.client_id = CAST(o.id AS CHAR)
                       AND l.username = :ledger_u
                       AND l.client_type = 'owner'
                       AND l.deleted_at IS NULL
                       AND l.is_reversed = 0
                    WHERE o.username = :owner_u
                      AND o.deleted_at IS NULL
                      AND TRIM(o.name) <> ''
                    GROUP BY o.id
                ) AS owner_balances
                WHERE owner_balances.balance_cents < 0";

        return $this->fetchAggregateCents($sql, [
            ':ledger_u' => $username,
            ':owner_u'  => $username,
        ]);
    }

    /**
     * Return the 4 independently aggregated Dashboard card values (integer cents).
     *
     * @return array{
     *   total_card_payouts_cents: int,
     *   office_collections_cents: int,
     *   expenses_and_salaries_cents: int,
     *   pending_amounts_cents: int
     * }
     */
    public function getSummary(string $username, ?string $fromDate = null, ?string $toDate = null): array {
        return [
            'total_card_payouts_cents'    => $this->getCardPayoutsCents($username, $fromDate, $toDate),
            'office_collections_cents'    => $this->getOfficeCollectionsCents($username, $fromDate, $toDate),
            'expenses_and_salaries_cents' => $this->getExpensesAndSalariesCents($username, $fromDate, $toDate),
            'pending_amounts_cents'       => $this->getPendingAmountsCents($username),
        ];
    }
}
