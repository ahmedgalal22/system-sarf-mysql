<?php
/**
 * repositories/TreasuryRepository2.php — Treasury data access (Phase 6)
 *
 * Named TreasuryRepository2 to avoid confusion with frontend treasuryRepository.js.
 * Handles: deposits, withdrawals, salfa, expenses, payouts, reversals.
 *
 * RULES:
 *   - BIGINT cents only (no floats)
 *   - reference_id is NOT unique (multiple entries per receipt)
 *   - Reversal = is_reversed flag (NOT soft-delete)
 *   - Soft-delete = deleted_at (separate from reversal)
 */

class TreasuryRepo {
    public const ALLOWED_TABS = ['all', 'payouts', 'expenses'];
    public const ALLOWED_EFFECT_FILTERS = [
        'capital_deposit',
        'owner_deduction',
        'salfa',
        'receipt_adjustment',
        'expense',
        'salary',
    ];
    public const PAYOUT_EFFECTS = ['receipt_payout', 'salfa'];
    public const EXPENSE_EFFECTS = ['expense', 'salary'];
    public const MANDOUB_EFFECTS = [
        'bolsa_deduction',
        'mandoub_cash_out',
        'mandoub_cash_in',
        'custody_deposit',
        'custody_return',
    ];
    public const DEFAULT_LIMIT = 100;
    public const MAX_LIMIT = 100;
    public const MAX_PRINT_LIMIT = 5000;

    private PDO $db;
    public function __construct(PDO $db) { $this->db = $db; }

    public function getById(int $id): ?array {
        $stmt = $this->db->prepare('SELECT * FROM treasury WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([':id' => $id]);
        $r = $stmt->fetch(); return $r ?: null;
    }

    public function getByUuid(string $uuid): ?array {
        $stmt = $this->db->prepare('SELECT * FROM treasury WHERE uuid = :uuid AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([':uuid' => $uuid]);
        $r = $stmt->fetch(); return $r ?: null;
    }

    /**
     * Escape SQL LIKE wildcard characters so user input is matched literally
     * when paired with ESCAPE '\\'.
     */
    public static function escapeLikePattern(string $value): string {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Build the single authoritative parameterized WHERE clause shared by
     * Treasury summary, count, paginated search, and print queries.
     *
     * Strictly enforces:
     *   - authenticated user ownership (username)
     *   - deleted_at IS NULL
     *   - is_reversed = 0
     *   - tab effect semantics (preserving NULL effect rows on 'all')
     *   - inclusive YYYY-MM-DD date boundaries
     *   - exact effect match for the fixed 6 dropdown options
     *   - general text search strictly on client_name and description only
     *
     * @return array{where: string, params: array<string, string>}
     */
    public static function buildSearchConditions(string $username, array $params): array {
        $clauses = [
            'username = :u',
            'deleted_at IS NULL',
            'is_reversed = 0',
        ];
        $bind = [':u' => $username];

        $tab = $params['tab'] ?? 'all';
        if ($tab === 'payouts') {
            $clauses[] = "effect IN ('receipt_payout', 'salfa')";
        } elseif ($tab === 'expenses') {
            $clauses[] = "effect IN ('expense', 'salary')";
        } else {
            // Preserve NULL effect rows on 'all' (matches JS !TREASURY_MANDOUB_EFFECTS.includes(null))
            $clauses[] = "COALESCE(effect, '') NOT IN ('bolsa_deduction', 'mandoub_cash_out', 'mandoub_cash_in', 'custody_deposit', 'custody_return')";
        }

        $hasFrom = !empty($params['from_date']);
        $hasTo = !empty($params['to_date']);
        if ($hasFrom) {
            $clauses[] = '`date` >= :from_date';
            $bind[':from_date'] = $params['from_date'];
        }
        if ($hasTo) {
            // Preserve previous JS parity: when only to_date is supplied, NULL dates remain included.
            $clauses[] = $hasFrom ? '`date` <= :to_date' : '(`date` IS NULL OR `date` <= :to_date)';
            $bind[':to_date'] = $params['to_date'];
        }

        $effect = $params['effect'] ?? '';
        if ($effect !== '') {
            $clauses[] = 'effect = :effect';
            $bind[':effect'] = $effect;
        }

        $q = trim((string)($params['q'] ?? ''));
        if ($q !== '') {
            $pattern = '%' . self::escapeLikePattern($q) . '%';
            // Distinct placeholders required because PDO::ATTR_EMULATE_PREPARES => false.
            $clauses[] = "(client_name LIKE :q_client ESCAPE '\\\\' OR description LIKE :q_desc ESCAPE '\\\\')";
            $bind[':q_client'] = $pattern;
            $bind[':q_desc'] = $pattern;
        }

        return [
            'where'  => implode(' AND ', $clauses),
            'params' => $bind,
        ];
    }

    /**
     * Search treasury entries for a user with server-side filtering,
     * single-pass summary aggregation over the full filtered set, deterministic
     * ordering, and SQL LIMIT/OFFSET pagination (or capped print retrieval).
     *
     * @return array{
     *   records: array<int, array<string, mixed>>,
     *   total: int,
     *   summary: array<string, int>,
     *   exceeds_print_limit?: bool
     * }
     */
    public function searchForUser(string $username, array $params): array {
        $built = self::buildSearchConditions($username, $params);
        $whereSql = $built['where'];
        $bind = $built['params'];

        $forPrint = !empty($params['for_print']);
        $limit = $forPrint ? self::MAX_PRINT_LIMIT : (int)($params['limit'] ?? self::DEFAULT_LIMIT);
        $offset = $forPrint ? 0 : (int)($params['offset'] ?? 0);

        // Single-pass count + summary over ALL rows matching the full filter set.
        // Mirrors _computeFilteredSummary() formulas and NULL-effect exclusions exactly.
        $summarySql = "
            SELECT
                COUNT(*) AS total_count,
                CAST(COALESCE(SUM(CASE
                    WHEN COALESCE(effect, '') NOT IN ('bolsa_deduction','mandoub_cash_out','mandoub_cash_in','custody_deposit','custody_return')
                     AND type = 'deposit'
                     AND COALESCE(effect, '') <> 'custody_return_in'
                    THEN amount ELSE 0 END), 0) AS SIGNED) AS total_in,
                CAST(COALESCE(SUM(CASE
                    WHEN COALESCE(effect, '') NOT IN ('bolsa_deduction','mandoub_cash_out','mandoub_cash_in','custody_deposit','custody_return')
                     AND type = 'deposit'
                    THEN amount ELSE 0 END), 0) AS SIGNED) AS balance_in,
                CAST(COALESCE(SUM(CASE
                    WHEN COALESCE(effect, '') NOT IN ('bolsa_deduction','mandoub_cash_out','mandoub_cash_in','custody_deposit','custody_return')
                     AND type = 'withdraw'
                    THEN amount ELSE 0 END), 0) AS SIGNED) AS balance_out,
                CAST(COALESCE(SUM(CASE
                    WHEN COALESCE(effect, '') NOT IN ('bolsa_deduction','mandoub_cash_out','mandoub_cash_in','custody_deposit','custody_return')
                     AND effect = 'receipt_payout'
                    THEN amount ELSE 0 END), 0) AS SIGNED) AS total_payout,
                CAST(COALESCE(SUM(CASE
                    WHEN COALESCE(effect, '') NOT IN ('bolsa_deduction','mandoub_cash_out','mandoub_cash_in','custody_deposit','custody_return')
                     AND effect = 'salfa'
                    THEN amount ELSE 0 END), 0) AS SIGNED) AS total_salfa,
                CAST(COALESCE(SUM(CASE
                    WHEN COALESCE(effect, '') NOT IN ('bolsa_deduction','mandoub_cash_out','mandoub_cash_in','custody_deposit','custody_return')
                     AND effect IN ('expense', 'salary')
                    THEN amount ELSE 0 END), 0) AS SIGNED) AS total_expense
            FROM treasury
            WHERE {$whereSql}
        ";

        $summaryStmt = $this->db->prepare($summarySql);
        foreach ($bind as $key => $value) {
            $summaryStmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $summaryStmt->execute();
        $summaryRow = $summaryStmt->fetch() ?: [];

        $total = (int)($summaryRow['total_count'] ?? 0);
        $balanceIn = (int)($summaryRow['balance_in'] ?? 0);
        $balanceOut = (int)($summaryRow['balance_out'] ?? 0);

        $summary = [
            'balance'       => $balanceIn - $balanceOut,
            'total_in'      => (int)($summaryRow['total_in'] ?? 0),
            'total_payout'  => (int)($summaryRow['total_payout'] ?? 0),
            'total_salfa'   => (int)($summaryRow['total_salfa'] ?? 0),
            'total_expense' => (int)($summaryRow['total_expense'] ?? 0),
        ];

        // Print cap enforcement: never fetch or return partial rows above MAX_PRINT_LIMIT.
        if ($forPrint && $total > self::MAX_PRINT_LIMIT) {
            return [
                'records'             => [],
                'total'               => $total,
                'summary'             => $summary,
                'exceeds_print_limit' => true,
            ];
        }

        if ($total === 0 || ($offset >= $total && !$forPrint)) {
            $result = [
                'records' => [],
                'total'   => $total,
                'summary' => $summary,
            ];
            if ($forPrint) {
                $result['exceeds_print_limit'] = false;
            }
            return $result;
        }

        $dataSql = "
            SELECT *
            FROM treasury
            WHERE {$whereSql}
            ORDER BY
                COALESCE(
                    NULLIF(REPLACE(REPLACE(TRIM(applied_at), 'T', ' '), 'Z', ''), ''),
                    CASE WHEN `date` IS NOT NULL THEN CONCAT(`date`, ' 00:00:00') ELSE NULL END,
                    '1970-01-01 00:00:00'
                ) DESC,
                id DESC
            LIMIT :limit OFFSET :offset
        ";

        $dataStmt = $this->db->prepare($dataSql);
        foreach ($bind as $key => $value) {
            $dataStmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $dataStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $dataStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $dataStmt->execute();
        $records = $dataStmt->fetchAll();

        foreach ($records as &$row) {
            if (array_key_exists('amount', $row)) {
                $row['amount'] = (int)$row['amount'];
            }
            if (array_key_exists('is_reversed', $row)) {
                $row['is_reversed'] = (int)$row['is_reversed'];
            }
        }
        unset($row);

        $result = [
            'records' => $records,
            'total'   => $total,
            'summary' => $summary,
        ];
        if ($forPrint) {
            $result['exceeds_print_limit'] = false;
        }
        return $result;
    }

    public function getAllByUsername(string $username): array {
        $stmt = $this->db->prepare(
            'SELECT * FROM treasury WHERE username = :u AND deleted_at IS NULL ORDER BY created_at DESC'
        );
        $stmt->execute([':u' => $username]);
        return $stmt->fetchAll();
    }

    public function getByReference(string $referenceId): array {
        $stmt = $this->db->prepare(
            'SELECT * FROM treasury WHERE reference_id = :rid AND deleted_at IS NULL ORDER BY created_at DESC'
        );
        $stmt->execute([':rid' => $referenceId]);
        return $stmt->fetchAll();
    }

    /**
     * Get active (non-reversed) entries for a reference — used for _assertNotApplied equivalent.
     */
    public function getActiveByReference(string $referenceId, string $referenceType): array {
        $stmt = $this->db->prepare(
            'SELECT * FROM treasury WHERE reference_id = :rid AND reference_type = :rt AND is_reversed = 0 AND deleted_at IS NULL'
        );
        $stmt->execute([':rid' => $referenceId, ':rt' => $referenceType]);
        return $stmt->fetchAll();
    }

    /**
     * Get active (non-reversed, non-deleted) entries for a user + reference.
     * Supports optional FOR UPDATE locking inside an active transaction.
     */
    public function getActiveByReferenceForUser(
        string $username,
        string $referenceId,
        string $referenceType,
        bool $forUpdate = false
    ): array {
        $sql = 'SELECT * FROM treasury
                WHERE username = :u
                  AND reference_id = :rid
                  AND reference_type = :rt
                  AND is_reversed = 0
                  AND deleted_at IS NULL';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':u'   => $username,
            ':rid' => $referenceId,
            ':rt'  => $referenceType,
        ]);
        return $stmt->fetchAll();
    }

    public function getByIndex(string $username, string $indexName, $value): array {
        $allowed = ['type', 'effect', 'account_type', 'reference_type', 'client_id', 'is_reversed'];
        if (!in_array($indexName, $allowed, true)) return [];
        $stmt = $this->db->prepare(
            "SELECT * FROM treasury WHERE username = :u AND `{$indexName}` = :v AND deleted_at IS NULL ORDER BY created_at DESC"
        );
        $stmt->execute([':u' => $username, ':v' => $value]);
        return $stmt->fetchAll();
    }

    public function create(array $data): array {
        $uuid = $data['uuid'] ?? $this->uuid();
        $stmt = $this->db->prepare(
            'INSERT INTO treasury (uuid, username, type, effect, account_type, entry_type, amount,
                reference_type, reference_id, client_id, client_type, client_name, agent_id, receipt_number,
                date, applied_at, description, note, is_reversed,
                created_by, created_at, updated_at)
             VALUES (:uuid, :username, :type, :effect, :account_type, :entry_type, :amount,
                :reference_type, :reference_id, :client_id, :client_type, :client_name, :agent_id, :receipt_number,
                :date, :applied_at, :description, :note, :is_reversed,
                :created_by, NOW(3), NOW(3))'
        );
        $stmt->execute([
            ':uuid'            => $uuid,
            ':username'        => $data['username'],
            ':type'            => $data['type'] ?? 'deposit',
            ':effect'          => $data['effect'] ?? null,
            ':account_type'    => $data['account_type'] ?? 'cash',
            ':entry_type'      => $data['entry_type'] ?? null,
            ':amount'          => intval($data['amount'] ?? 0),
            ':reference_type'  => $data['reference_type'] ?? null,
            ':reference_id'    => $data['reference_id'] ?? null,
            ':client_id'       => $data['client_id'] ?? null,
            ':client_type'     => $data['client_type'] ?? null,
            ':client_name'     => $data['client_name'] ?? null,
            ':agent_id'        => $data['agent_id'] ?? null,
            ':receipt_number'  => $data['receipt_number'] ?? null,
            ':date'            => $data['date'] ?? null,
            ':applied_at'      => $data['applied_at'] ?? null,
            ':description'     => $data['description'] ?? null,
            ':note'            => $data['note'] ?? null,
            ':is_reversed'     => intval($data['is_reversed'] ?? 0),
            ':created_by'      => $data['username'],
        ]);
        return $this->getById((int)$this->db->lastInsertId());
    }

    public function update(int $id, array $patch, string $username, ?string $expectedUpdatedAt = null): ?array {
        if ($expectedUpdatedAt !== null) {
            $cur = $this->getById($id);
            if ($cur && $cur['updated_at'] !== $expectedUpdatedAt) return null;
        }
        $allowed = ['type','effect','account_type','amount','date','description','note',
                     'is_reversed','reversed_at','reversed_by','client_id','client_type','client_name',
                     'receipt_number'];
        $fields = []; $params = [':id' => $id, ':updated_by' => $username];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $patch)) {
                $fields[] = "`{$f}` = :{$f}";
                $params[":{$f}"] = $patch[$f];
            }
        }
        if (empty($fields)) return $this->getById($id);
        $fields[] = 'updated_by = :updated_by';
        $fields[] = 'updated_at = NOW(3)';
        $this->db->prepare('UPDATE treasury SET ' . implode(', ', $fields) . ' WHERE id = :id AND deleted_at IS NULL')->execute($params);
        return $this->getById($id);
    }

    /**
     * Reverse all active entries matching a reference — sets is_reversed = true.
     * Returns count of reversed entries.
     */
    public function reverseByReference(string $referenceId, string $referenceType, string $username): int {
        $now = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d H:i:s.v');
        $stmt = $this->db->prepare(
            'UPDATE treasury SET is_reversed = 1, reversed_at = :now, reversed_by = :u, updated_at = NOW(3)
             WHERE reference_id = :rid AND reference_type = :rt AND is_reversed = 0 AND deleted_at IS NULL'
        );
        $stmt->execute([':rid' => $referenceId, ':rt' => $referenceType, ':u' => $username, ':now' => $now]);
        return $stmt->rowCount();
    }

    /**
     * Reverse all active entries matching a reference scoped to a specific user.
     */
    public function reverseByReferenceForUser(
        string $username,
        string $referenceId,
        string $referenceType
    ): int {
        $now = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d H:i:s.v');
        $stmt = $this->db->prepare(
            'UPDATE treasury
             SET is_reversed = 1, reversed_at = :now, reversed_by = :rev_by, updated_at = NOW(3)
             WHERE username = :u
               AND reference_id = :rid
               AND reference_type = :rt
               AND is_reversed = 0
               AND deleted_at IS NULL'
        );
        $stmt->execute([
            ':rev_by' => $username,
            ':u'      => $username,
            ':rid'    => $referenceId,
            ':rt'     => $referenceType,
            ':now'    => $now,
        ]);
        return $stmt->rowCount();
    }

    public function softDelete(int $id, string $username): bool {
        $stmt = $this->db->prepare('UPDATE treasury SET deleted_at = NOW(3), deleted_by = :u WHERE id = :id AND deleted_at IS NULL');
        $stmt->execute([':id' => $id, ':u' => $username]);
        return $stmt->rowCount() > 0;
    }

    private function uuid(): string {
        $d = random_bytes(16); $d[6] = chr(ord($d[6]) & 0x0f | 0x40); $d[8] = chr(ord($d[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }
}
