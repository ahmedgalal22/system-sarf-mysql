<?php
/**
 * repositories/MainCapitalRepository.php — Main Capital Treasury data access (Phase 6)
 *
 * Independent capital tracking for dashboard.
 * Simple CRUD — no reversal logic, no reference linking.
 */

class MainCapitalRepository {
    public const MAX_AMOUNT_CENTS_STR = '9007199254740991';
    public const VALID_TYPES = ['deposit', 'withdraw'];
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const DATE_PATTERN = '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/';

    private PDO $db;
    public function __construct(PDO $db) { $this->db = $db; }

    /**
     * Compare a normalized unsigned decimal digit string against a positive max digit string.
     */
    private static function isWithinExactIntegerBounds(string $digits, string $maxAbsDigits): bool {
        $clean = ltrim($digits, '0');
        if ($clean === '') {
            $clean = '0';
        }
        $maxClean = ltrim($maxAbsDigits, '0');
        if ($maxClean === '') {
            $maxClean = '0';
        }
        $len = strlen($clean);
        $maxLen = strlen($maxClean);
        if ($len !== $maxLen) {
            return $len < $maxLen;
        }
        return strcmp($clean, $maxClean) <= 0;
    }

    /**
     * Parse an exact integer value returned by PDO/MariaDB without float conversion or truncation.
     * Accepts PHP int or canonical signed decimal integer string only.
     *
     * @param mixed $raw
     * @return ?array{negative: bool, digits: string}
     */
    private static function parseExactIntegerString($raw): ?array {
        if (is_int($raw)) {
            $str = (string)$raw;
            $negative = $str[0] === '-';
            $digits = ltrim($negative ? substr($str, 1) : $str, '0');
            return [
                'negative' => $negative && $digits !== '',
                'digits'   => $digits === '' ? '0' : $digits,
            ];
        }
        if (is_string($raw) && preg_match('/\A(-?)([0-9]+)\z/', $raw, $matches) === 1) {
            $digits = ltrim($matches[2], '0');
            return [
                'negative' => $matches[1] === '-' && $digits !== '',
                'digits'   => $digits === '' ? '0' : $digits,
            ];
        }
        return null;
    }

    /**
     * Strictly validate a Capital transaction creation payload before any INSERT.
     *
     * @param array<string, mixed> $data
     * @return array{
     *   username: string,
     *   type: string,
     *   amount: int,
     *   description: ?string,
     *   date: ?string,
     *   uuid: ?string
     * }
     */
    public static function validateCreatePayload(array $data): array {
        $username = $data['username'] ?? null;
        if (!is_string($username) || trim($username) === '') {
            throw new InvalidArgumentException('اسم المستخدم مطلوب');
        }

        if (!array_key_exists('type', $data) || !is_string($data['type']) || !in_array($data['type'], self::VALID_TYPES, true)) {
            throw new InvalidArgumentException('نوع الحركة غير صالح (deposit أو withdraw فقط)');
        }
        $type = $data['type'];

        if (!array_key_exists('amount', $data)) {
            throw new InvalidArgumentException('المبلغ مطلوب');
        }
        $rawAmount = $data['amount'];
        if (!is_int($rawAmount)) {
            if (
                PHP_INT_SIZE < 8
                && is_float($rawAmount)
                && is_finite($rawAmount)
                && floor($rawAmount) === $rawAmount
                && $rawAmount > PHP_INT_MAX
            ) {
                throw new InvalidArgumentException('المبلغ يتجاوز النطاق المدعوم على بيئة PHP 32-bit');
            }
            throw new InvalidArgumentException('المبلغ يجب أن يكون عدداً صحيحاً موجباً بالقرش');
        }
        if ($rawAmount <= 0) {
            throw new InvalidArgumentException('يجب أن يكون المبلغ أكبر من صفر');
        }
        if (!self::isWithinExactIntegerBounds((string)$rawAmount, self::MAX_AMOUNT_CENTS_STR)) {
            throw new InvalidArgumentException('المبلغ يتجاوز الحد الأقصى المسموح به');
        }

        $date = null;
        if (array_key_exists('date', $data) && $data['date'] !== null) {
            if (!is_string($data['date']) || preg_match(self::DATE_PATTERN, $data['date'], $dateParts) !== 1) {
                throw new InvalidArgumentException('تاريخ الحركة غير صالح (YYYY-MM-DD)');
            }
            if (!checkdate((int)$dateParts[2], (int)$dateParts[3], (int)$dateParts[1])) {
                throw new InvalidArgumentException('تاريخ الحركة غير صالح (YYYY-MM-DD)');
            }
            $date = $data['date'];
        }

        $uuid = null;
        if (array_key_exists('uuid', $data) && $data['uuid'] !== null) {
            if (!is_string($data['uuid']) || preg_match(self::UUID_PATTERN, $data['uuid']) !== 1) {
                throw new InvalidArgumentException('معرف الحركة (uuid) غير صالح');
            }
            $uuid = $data['uuid'];
        } elseif (array_key_exists('id', $data) && $data['id'] !== null) {
            if (!is_string($data['id']) || preg_match(self::UUID_PATTERN, $data['id']) !== 1) {
                throw new InvalidArgumentException('معرف الحركة (id) غير صالح');
            }
            $uuid = $data['id'];
        }

        if (array_key_exists('description', $data) && $data['description'] !== null && !is_string($data['description'])) {
            throw new InvalidArgumentException('البيان غير صالح');
        }
        if (array_key_exists('note', $data) && $data['note'] !== null && !is_string($data['note'])) {
            throw new InvalidArgumentException('الملاحظة غير صالحة');
        }
        $description = $data['description'] ?? $data['note'] ?? null;

        return [
            'username'    => $username,
            'type'        => $type,
            'amount'      => $rawAmount,
            'description' => $description,
            'date'        => $date,
            'uuid'        => $uuid,
        ];
    }

    /**
     * Strictly validate a Capital transaction update payload before any UPDATE.
     * Only amount, description and date are editable; type, uuid and all
     * identity/audit fields are never accepted here. Date is required.
     *
     * @param array<string, mixed> $data
     * @return array{
     *   amount: int,
     *   description: ?string,
     *   date: string
     * }
     */
    public static function validateUpdatePayload(array $data): array {
        if (!array_key_exists('amount', $data)) {
            throw new InvalidArgumentException('المبلغ مطلوب');
        }
        $rawAmount = $data['amount'];
        if (!is_int($rawAmount)) {
            if (
                PHP_INT_SIZE < 8
                && is_float($rawAmount)
                && is_finite($rawAmount)
                && floor($rawAmount) === $rawAmount
                && $rawAmount > PHP_INT_MAX
            ) {
                throw new InvalidArgumentException('المبلغ يتجاوز النطاق المدعوم على بيئة PHP 32-bit');
            }
            throw new InvalidArgumentException('المبلغ يجب أن يكون عدداً صحيحاً موجباً بالقرش');
        }
        if ($rawAmount <= 0) {
            throw new InvalidArgumentException('يجب أن يكون المبلغ أكبر من صفر');
        }
        if (!self::isWithinExactIntegerBounds((string)$rawAmount, self::MAX_AMOUNT_CENTS_STR)) {
            throw new InvalidArgumentException('المبلغ يتجاوز الحد الأقصى المسموح به');
        }

        if (
            !array_key_exists('date', $data)
            || !is_string($data['date'])
            || preg_match(self::DATE_PATTERN, $data['date'], $dateParts) !== 1
            || !checkdate((int)$dateParts[2], (int)$dateParts[3], (int)$dateParts[1])
        ) {
            throw new InvalidArgumentException('تاريخ الحركة غير صالح (YYYY-MM-DD)');
        }
        $date = $data['date'];

        if (array_key_exists('description', $data) && $data['description'] !== null && !is_string($data['description'])) {
            throw new InvalidArgumentException('البيان غير صالح');
        }
        if (array_key_exists('note', $data) && $data['note'] !== null && !is_string($data['note'])) {
            throw new InvalidArgumentException('الملاحظة غير صالحة');
        }
        $description = $data['description'] ?? $data['note'] ?? null;

        return [
            'amount'      => $rawAmount,
            'description' => $description,
            'date'        => $date,
        ];
    }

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
     * Compute the complete active Capital Treasury balance summary strictly for $username,
     * independent of search terms or pagination.
     *
     * Uses BINARY comparisons for exact case-sensitive type matching regardless of collation.
     * Evaluates `invalid_row_count` and `balance_overflow` independently so both are reported
     * when present simultaneously, and never exposes a partial or unsafe balance.
     *
     * @return array{
     *   balance_cents: ?int,
     *   invalid_row_count: int,
     *   balance_overflow: bool
     * }
     */
    public function getBalanceSummary(string $username): array {
        $maxAmountSql = self::MAX_AMOUNT_CENTS_STR;
        $stmt = $this->db->prepare(
            "SELECT
                COALESCE(SUM(
                    CASE
                        WHEN BINARY type = 'deposit'  AND amount > 0 AND amount <= {$maxAmountSql} THEN amount
                        WHEN BINARY type = 'withdraw' AND amount > 0 AND amount <= {$maxAmountSql} THEN -amount
                        ELSE 0
                    END
                ), 0) AS valid_balance_cents,
                COALESCE(SUM(
                    CASE
                        WHEN type IS NULL
                          OR BINARY type NOT IN ('deposit', 'withdraw')
                          OR amount IS NULL
                          OR amount <= 0
                          OR amount > {$maxAmountSql}
                        THEN 1
                        ELSE 0
                    END
                ), 0) AS invalid_row_count
            FROM main_capital_treasury
            WHERE username = :u AND deleted_at IS NULL"
        );
        $stmt->bindValue(':u', $username, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (
            !is_array($row)
            || !array_key_exists('valid_balance_cents', $row)
            || !array_key_exists('invalid_row_count', $row)
            || $row['valid_balance_cents'] === null
            || $row['invalid_row_count'] === null
        ) {
            throw new RuntimeException('Failed to compute capital balance');
        }

        $parsedInvalid = self::parseExactIntegerString($row['invalid_row_count']);
        if ($parsedInvalid === null || $parsedInvalid['negative']) {
            throw new RuntimeException('Failed to parse capital invalid row count');
        }
        if (!self::isWithinExactIntegerBounds($parsedInvalid['digits'], (string)PHP_INT_MAX)) {
            throw new RuntimeException('Capital invalid row count exceeds runtime integer range');
        }
        $invalidRowCount = (int)$parsedInvalid['digits'];

        $parsedBalance = self::parseExactIntegerString($row['valid_balance_cents']);
        if ($parsedBalance === null) {
            throw new RuntimeException('Failed to parse capital balance aggregate');
        }

        $safeMaxStr = PHP_INT_SIZE >= 8 ? self::MAX_AMOUNT_CENTS_STR : (string)PHP_INT_MAX;
        $balanceOverflow = !self::isWithinExactIntegerBounds($parsedBalance['digits'], $safeMaxStr);

        $balanceCents = null;
        if ($invalidRowCount === 0 && !$balanceOverflow) {
            $magnitude = (int)$parsedBalance['digits'];
            $balanceCents = $parsedBalance['negative'] ? -$magnitude : $magnitude;
        }

        return [
            'balance_cents'     => $balanceCents,
            'invalid_row_count' => $invalidRowCount,
            'balance_overflow'  => $balanceOverflow,
        ];
    }

    /**
     * Safe compatibility method returning the complete active balance in integer cents.
     * Throws RuntimeException instead of returning a partial or unsafe balance when
     * invalid legacy rows or aggregate overflow are detected.
     */
    public function getBalanceCents(string $username): int {
        $summary = $this->getBalanceSummary($username);
        if ($summary['invalid_row_count'] > 0) {
            throw new RuntimeException('Cannot compute capital balance: invalid legacy rows detected');
        }
        if ($summary['balance_overflow']) {
            throw new RuntimeException('Cannot compute capital balance: aggregate exceeds safe integer range');
        }
        return $summary['balance_cents'];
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

        $balanceSummary = $includeBalance ? $this->getBalanceSummary($username) : null;

        return [
            'items'             => $items,
            'has_more'          => $hasMore,
            'next_cursor'       => $nextCursor,
            'limit'             => $safeLimit,
            'balance_cents'     => $balanceSummary !== null ? $balanceSummary['balance_cents'] : null,
            'invalid_row_count' => $balanceSummary !== null ? $balanceSummary['invalid_row_count'] : 0,
            'balance_overflow'  => $balanceSummary !== null ? $balanceSummary['balance_overflow'] : false,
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
        $validated = self::validateCreatePayload($data);
        $uuid = $validated['uuid'] ?? $this->uuid();
        $stmt = $this->db->prepare(
            'INSERT INTO main_capital_treasury (uuid, username, type, amount, description, date,
                created_by, created_at, updated_at)
             VALUES (:uuid, :username, :type, :amount, :description, :date,
                :created_by, NOW(3), NOW(3))'
        );
        $stmt->bindValue(':uuid', $uuid, PDO::PARAM_STR);
        $stmt->bindValue(':username', $validated['username'], PDO::PARAM_STR);
        $stmt->bindValue(':type', $validated['type'], PDO::PARAM_STR);
        $stmt->bindValue(':amount', $validated['amount'], PDO::PARAM_INT);
        $stmt->bindValue(
            ':description',
            $validated['description'],
            $validated['description'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR
        );
        $stmt->bindValue(
            ':date',
            $validated['date'],
            $validated['date'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR
        );
        $stmt->bindValue(':created_by', $validated['username'], PDO::PARAM_STR);
        $stmt->execute();
        return $this->getById((int)$this->db->lastInsertId());
    }

    public function update(int $id, string $username, array $data): ?array {
        $validated = self::validateUpdatePayload($data);
        $stmt = $this->db->prepare(
            'UPDATE main_capital_treasury
             SET amount = :amount, description = :description, date = :date,
                 updated_by = :updated_by, updated_at = NOW(3)
             WHERE id = :id AND username = :u AND deleted_at IS NULL'
        );
        $stmt->bindValue(':amount', $validated['amount'], PDO::PARAM_INT);
        $stmt->bindValue(
            ':description',
            $validated['description'],
            $validated['description'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR
        );
        $stmt->bindValue(':date', $validated['date'], PDO::PARAM_STR);
        $stmt->bindValue(':updated_by', $username, PDO::PARAM_STR);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':u', $username, PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->rowCount() > 0) {
            return $this->getById($id);
        }
        // rowCount() === 0 is ambiguous: values unchanged, or the row was
        // concurrently deleted / is not owned. Re-fetch and verify strict
        // ownership and active status before reporting success.
        $fresh = $this->getById($id);
        return ($fresh !== null && $fresh['username'] === $username) ? $fresh : null;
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
