<?php
/**
 * repositories/MainCapitalRepository.php — Main Capital Treasury data access (Phase 6)
 *
 * Independent capital tracking for dashboard.
 * Simple CRUD — no reversal logic, no reference linking.
 */

class MainCapitalRepository {
    private PDO $db;
    public function __construct(PDO $db) { $this->db = $db; }

    public function getById(int $id): ?array {
        $stmt = $this->db->prepare('SELECT *, description AS note FROM main_capital_treasury WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([':id' => $id]);
        $r = $stmt->fetch(); return $r ?: null;
    }

    public function getAllByUsername(string $username): array {
        $stmt = $this->db->prepare(
            'SELECT *, description AS note
             FROM main_capital_treasury
             WHERE username = :u AND deleted_at IS NULL
             ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute([':u' => $username]);
        return $stmt->fetchAll();
    }

    /**
     * Compute the complete active Capital Treasury balance in integer cents
     * strictly for $username, independent of search terms or pagination.
     * Preserves the approved deposit/withdrawal rule: deposit = +amount, else -amount.
     */
    public function getBalanceCents(string $username): int {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(SUM(
                CASE
                    WHEN type = 'deposit' THEN amount
                    ELSE -amount
                END
            ), 0) AS balance_cents
            FROM main_capital_treasury
            WHERE username = :u AND deleted_at IS NULL"
        );
        $stmt->bindValue(':u', $username, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !array_key_exists('balance_cents', $row) || $row['balance_cents'] === null) {
            throw new RuntimeException('Failed to compute capital balance');
        }
        return (int)$row['balance_cents'];
    }

    /**
     * Build a parameterized SQL search predicate matching the existing searchable fields:
     * date, Arabic type label ('إيداع' / 'سحب') and raw type, decimal amount, description/note, created_by.
     * Uses distinct named placeholders (compatible with ATTR_EMULATE_PREPARES => false).
     *
     * @param array<string, string> $params
     */
    private static function appendSearchClause(string $search, array &$clauses, array &$params): void {
        $trimmed = trim($search);
        if ($trimmed === '') {
            return;
        }
        $normalized = function_exists('mb_strtolower')
            ? mb_strtolower($trimmed, 'UTF-8')
            : strtolower($trimmed);
        $escaped = strtr($normalized, [
            '!' => '!!',
            '%' => '!%',
            '_' => '!_',
        ]);
        $like = '%' . $escaped . '%';

        $clauses[] = "(
            CASE WHEN type = 'deposit' THEN 'إيداع' ELSE 'سحب' END LIKE :q_type_ar ESCAPE '!'
            OR LOWER(COALESCE(type, '')) LIKE :q_type ESCAPE '!'
            OR COALESCE(CAST(date AS CHAR), '') LIKE :q_date ESCAPE '!'
            OR LOWER(COALESCE(description, '')) LIKE :q_desc ESCAPE '!'
            OR LOWER(COALESCE(created_by, '')) LIKE :q_by ESCAPE '!'
            OR CAST(amount / 100 AS DECIMAL(20, 2)) LIKE :q_amt ESCAPE '!'
        )";
        $params[':q_type_ar'] = $like;
        $params[':q_type']    = $like;
        $params[':q_date']    = $like;
        $params[':q_desc']    = $like;
        $params[':q_by']      = $like;
        $params[':q_amt']     = $like;
    }

    /**
     * Fetch a deterministically ordered page of Capital Treasury rows (created_at DESC, id DESC)
     * using keyset cursor pagination to avoid duplicate or skipped rows across equal timestamps
     * or concurrent inserts.
     *
     * @return array{
     *   items: array<int, array<string, mixed>>,
     *   has_more: bool,
     *   next_cursor: ?array{created_at: string, id: int},
     *   limit: int,
     *   balance_cents: ?int
     * }
     */
    public function getPage(
        string $username,
        int $limit = 100,
        ?string $beforeCreatedAt = null,
        ?int $beforeId = null,
        string $search = '',
        bool $includeBalance = false
    ): array {
        $safeLimit = max(1, min(100, $limit));
        $clauses = ['username = :u', 'deleted_at IS NULL'];
        $params = [':u' => $username];

        self::appendSearchClause($search, $clauses, $params);

        if ($beforeCreatedAt !== null && $beforeId !== null) {
            $clauses[] = '(created_at < :cursor_dt OR (created_at = :cursor_dt_eq AND id < :cursor_id))';
            $params[':cursor_dt']    = $beforeCreatedAt;
            $params[':cursor_dt_eq'] = $beforeCreatedAt;
        }

        $sql = 'SELECT *, description AS note
                FROM main_capital_treasury
                WHERE ' . implode(' AND ', $clauses) . '
                ORDER BY created_at DESC, id DESC
                LIMIT :limit_plus_one';

        $stmt = $this->db->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, PDO::PARAM_STR);
        }
        if ($beforeCreatedAt !== null && $beforeId !== null) {
            $stmt->bindValue(':cursor_id', $beforeId, PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit_plus_one', $safeLimit + 1, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($rows) > $safeLimit;
        $items = $hasMore ? array_slice($rows, 0, $safeLimit) : $rows;

        $nextCursor = null;
        if ($hasMore && count($items) > 0) {
            $last = $items[count($items) - 1];
            $nextCursor = [
                'created_at' => (string)$last['created_at'],
                'id'         => (int)$last['id'],
            ];
        }

        return [
            'items'         => $items,
            'has_more'      => $hasMore,
            'next_cursor'   => $nextCursor,
            'limit'         => $safeLimit,
            'balance_cents' => $includeBalance ? $this->getBalanceCents($username) : null,
        ];
    }

    /**
     * Fetch ALL active rows matching the optional search query (no LIMIT),
     * ordered deterministically for complete printing.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllMatchingForPrint(string $username, string $search = ''): array {
        $clauses = ['username = :u', 'deleted_at IS NULL'];
        $params = [':u' => $username];

        self::appendSearchClause($search, $clauses, $params);

        $sql = 'SELECT *, description AS note
                FROM main_capital_treasury
                WHERE ' . implode(' AND ', $clauses) . '
                ORDER BY created_at DESC, id DESC';

        $stmt = $this->db->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, PDO::PARAM_STR);
        }
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function create(array $data): array {
        $uuid = $data['uuid'] ?? $data['id'] ?? $this->uuid();
        $stmt = $this->db->prepare(
            'INSERT INTO main_capital_treasury (uuid, username, type, amount, description, date,
                created_by, created_at, updated_at)
             VALUES (:uuid, :username, :type, :amount, :description, :date,
                :created_by, NOW(3), NOW(3))'
        );
        $stmt->execute([
            ':uuid'            => $uuid,
            ':username'        => $data['username'],
            ':type'            => $data['type'] ?? 'deposit',
            ':amount'          => intval($data['amount'] ?? 0),
            ':description'     => $data['description'] ?? $data['note'] ?? null,
            ':date'            => $data['date'] ?? null,
            ':created_by'      => $data['username'],
        ]);
        return $this->getById((int)$this->db->lastInsertId());
    }

    public function softDelete(int $id, string $username): bool {
        $stmt = $this->db->prepare('UPDATE main_capital_treasury SET deleted_at = NOW(3), deleted_by = :u WHERE id = :id AND deleted_at IS NULL');
        $stmt->execute([':id' => $id, ':u' => $username]);
        return $stmt->rowCount() > 0;
    }

    private function uuid(): string {
        $d = random_bytes(16); $d[6] = chr(ord($d[6]) & 0x0f | 0x40); $d[8] = chr(ord($d[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }
}
