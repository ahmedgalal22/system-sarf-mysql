<?php
/**
 * Standalone synthetic-PDO regression tests for karta/api/entities/receipts/update.php.
 * Run with: php karta/tests_v2/test_receipt_notes_only_update_v2.php
 * No real MySQL database connection or customer data is used.
 */

function rnAssert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Child-process worker mode:
 * Reads a JSON test spec from STDIN, runs the real
 * karta/api/entities/receipts/update.php (with only bootstrap/auth require_once
 * lines stripped and replaced by stubs, using the real errorMapper.php, real
 * ReceiptRepository.php, and real versionTracker.php) against an in-memory
 * PDO double, and emits the full captured result JSON.
 */
if (isset($argv[1]) && $argv[1] === '--worker') {
    require_once __DIR__ . '/../core/errorMapper.php';
    require_once __DIR__ . '/../repositories/ReceiptRepository.php';
    require_once __DIR__ . '/../core/versionTracker.php';

    $spec = json_decode((string) file_get_contents('php://stdin'), true);
    if (!is_array($spec)) {
        fwrite(STDERR, "Invalid worker spec\n");
        exit(2);
    }

    final class SyntheticReceiptStatement extends PDOStatement {
        private SyntheticReceiptPDO $db;
        private string $sql;
        private array $rows = [];
        private int $cursor = 0;
        private int $affected = 0;

        public function __construct(SyntheticReceiptPDO $db, string $sql) {
            $this->db = $db;
            $this->sql = $sql;
        }

        public function execute(?array $params = null): bool {
            [$this->rows, $this->affected] = $this->db->runQuery($this->sql, $params ?? []);
            $this->cursor = 0;
            return true;
        }

        public function fetch(
            int $mode = PDO::FETCH_DEFAULT,
            int $cursorOrientation = PDO::FETCH_ORI_NEXT,
            int $cursorOffset = 0
        ): mixed {
            if ($this->cursor >= count($this->rows)) {
                return false;
            }
            return $this->rows[$this->cursor++];
        }

        public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
            $remaining = array_slice($this->rows, $this->cursor);
            $this->cursor = count($this->rows);
            return $remaining;
        }

        public function rowCount(): int {
            return $this->affected;
        }
    }

    final class SyntheticReceiptPDO extends PDO {
        public array $receipts;
        public array $bumpedVersions = [];
        public array $versionCounts = [
            'receipts'       => 1,
            'treasury'       => 1,
            'vehicle_ledger' => 1,
            'offices'        => 1,
            'vehicle_owners' => 1,
            'hamola_details' => 1,
        ];
        public array $txEvents = [];
        public array $queries = [];
        public bool $inTx = false;
        private array $snapshot = [];
        private int $updateSeq = 1;
        private ?string $failOn;

        public function __construct(array $receipts, ?string $failOn = null) {
            $this->receipts = $receipts;
            $this->failOn = $failOn;
        }

        public function inTransaction(): bool {
            return $this->inTx;
        }

        public function beginTransaction(): bool {
            $this->inTx = true;
            $this->snapshot = [
                'receipts'       => $this->receipts,
                'bumpedVersions' => $this->bumpedVersions,
                'versionCounts'  => $this->versionCounts,
                'updateSeq'      => $this->updateSeq,
            ];
            $this->txEvents[] = 'BEGIN';
            return true;
        }

        public function commit(): bool {
            $this->inTx = false;
            $this->snapshot = [];
            $this->txEvents[] = 'COMMIT';
            return true;
        }

        public function rollBack(): bool {
            $this->inTx = false;
            if (!empty($this->snapshot)) {
                $this->receipts       = $this->snapshot['receipts'];
                $this->bumpedVersions = $this->snapshot['bumpedVersions'];
                $this->versionCounts  = $this->snapshot['versionCounts'];
                $this->updateSeq      = $this->snapshot['updateSeq'];
                $this->snapshot       = [];
            }
            $this->txEvents[] = 'ROLLBACK';
            return true;
        }

        public function prepare(string $query, array $options = []): PDOStatement|false {
            if (preg_match('/\bFOR\s+UPDATE\b/i', $query) === 1 && !$this->inTx) {
                throw new RuntimeException('FOR UPDATE executed outside transaction: ' . $query);
            }
            return new SyntheticReceiptStatement($this, $query);
        }

        public function runQuery(string $sql, array $params): array {
            $norm = preg_replace('/\s+/', ' ', trim($sql));
            $this->queries[] = ['sql' => $norm, 'params' => $params, 'in_tx' => $this->inTx];

            // 1. Exclusive row lock lookup inside ReceiptRepository::updateReceipt()
            if (stripos($norm, 'SELECT * FROM receipts WHERE id = :id AND deleted_at IS NULL FOR UPDATE') === 0) {
                $id = intval($params[':id'] ?? 0);
                if (isset($this->receipts[$id]) && $this->receipts[$id]['deleted_at'] === null) {
                    return [[$this->receipts[$id]], 1];
                }
                return [[], 0];
            }

            // 2. Notes-only UPDATE inside ReceiptRepository::updateReceipt()
            if (stripos($norm, 'UPDATE receipts SET `notes` = :notes, updated_by = :updated_by, updated_at = NOW(3) WHERE id = :id') === 0) {
                if ($this->failOn === 'update_receipt') {
                    throw new PDOException('Simulated receipt update failure');
                }
                $id = intval($params[':id'] ?? 0);
                if (!isset($this->receipts[$id])) {
                    return [[], 0];
                }
                $ms = str_pad((string) ($this->updateSeq++), 3, '0', STR_PAD_LEFT);
                $this->receipts[$id]['notes'] = $params[':notes'] ?? null;
                $this->receipts[$id]['updated_by'] = $params[':updated_by'] ?? null;
                $this->receipts[$id]['updated_at'] = "2026-12-19 12:05:00.{$ms}";
                return [[], 1];
            }

            // 3. Post-update / conflict normalized read inside ReceiptRepository::findById()
            if (stripos($norm, 'SELECT * FROM receipts WHERE id = :id AND deleted_at IS NULL LIMIT 1') === 0) {
                $id = intval($params[':id'] ?? 0);
                if (isset($this->receipts[$id]) && $this->receipts[$id]['deleted_at'] === null) {
                    return [[$this->receipts[$id]], 1];
                }
                return [[], 0];
            }

            // 4. Version bump inside real versionTracker.php::bumpVersion()
            if (stripos($norm, 'UPDATE data_versions SET version = version + 1') === 0) {
                if ($this->failOn === 'bump_version') {
                    throw new PDOException('Simulated version bump failure');
                }
                $entity = (string) ($params[':name'] ?? '');
                $this->bumpedVersions[] = $entity;
                $this->versionCounts[$entity] = ($this->versionCounts[$entity] ?? 0) + 1;
                return [[], 1];
            }

            // Any other SQL (including treasury, vehicle_ledger, offices, vehicle_owners,
            // hamola_details, or non-notes receipt columns) fails loudly.
            throw new RuntimeException('Unexpected SQL in synthetic test: ' . $norm);
        }
    }

    $body = $spec['body'] ?? [];
    if (!empty($spec['raw_notes_kind']) && $spec['raw_notes_kind'] === 'object') {
        $body['notes'] = (object) ['nested' => 'bad'];
    }

    $GLOBALS['__rn_db'] = new SyntheticReceiptPDO(
        $spec['receipts'] ?? [],
        $spec['fail_on'] ?? null
    );
    $GLOBALS['__rn_db_called'] = false;
    $GLOBALS['__rn_body'] = $body;
    $GLOBALS['__rn_status'] = 200;
    $authUser = ['username' => $spec['username'] ?? 'admin'];
    $_SERVER['REQUEST_METHOD'] = $spec['method'] ?? 'PUT';
    http_response_code(200);

    function isMethod(string $method): bool {
        return strtoupper($_SERVER['REQUEST_METHOD']) === strtoupper($method);
    }
    function requireJsonBody(): array {
        return $GLOBALS['__rn_body'];
    }
    function getDB(): PDO {
        $GLOBALS['__rn_db_called'] = true;
        return $GLOBALS['__rn_db'];
    }
    function jsonSuccess($data = null, string $message = 'OK', int $status = 200, ?array $meta = null): void {
        $GLOBALS['__rn_status'] = $status;
        http_response_code($status);
        echo json_encode([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(0);
    }
    function jsonError(string $message, int $status = 400, array $errors = []): void {
        $GLOBALS['__rn_status'] = $status;
        http_response_code($status);
        echo json_encode([
            'success' => false,
            'message' => $message,
            'errors'  => $errors,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(0);
    }
    function jsonMethodNotAllowed(string $allowed = 'POST'): void {
        $GLOBALS['__rn_status'] = 405;
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'message' => "Method not allowed. Use {$allowed}.",
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(0);
    }

    ob_start();
    register_shutdown_function(static function (): void {
        $raw = (string) ob_get_clean();
        $decoded = json_decode($raw, true);
        $code = http_response_code();
        $status = (is_int($code) && $code >= 100) ? $code : $GLOBALS['__rn_status'];
        /** @var SyntheticReceiptPDO $db */
        $db = $GLOBALS['__rn_db'];
        echo json_encode([
            'status'          => $status,
            'body'            => is_array($decoded) ? $decoded : null,
            'raw_body'        => $raw,
            'db_called'       => $GLOBALS['__rn_db_called'],
            'receipts'        => $db->receipts,
            'bumped_versions' => $db->bumpedVersions,
            'version_counts'  => $db->versionCounts,
            'tx_events'       => $db->txEvents,
            'queries'         => $db->queries,
            'last_error'      => error_get_last(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    });

    $endpointPath = __DIR__ . '/../api/entities/receipts/update.php';
    $source = (string) file_get_contents($endpointPath);
    $source = preg_replace('/^\s*require_once\s+__DIR__\s*\.\s*[^;]+;\s*$/m', '', $source);
    $source = preg_replace('/^\s*<\?php\b/', '', $source, 1);
    $source = str_replace('__DIR__', var_export(dirname($endpointPath), true), $source);
    eval($source);
    exit(0);
}

// ── Test runner (parent process) ──────────────────────────────────────────────

function runNotesCase(
    array $body,
    array $receipts,
    string $username = 'admin',
    ?string $failOn = null,
    string $method = 'PUT',
    ?string $rawNotesKind = null
): array {
    $cmd = [PHP_BINARY, '-d', 'display_errors=0', __FILE__, '--worker'];
    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to spawn worker process');
    }
    fwrite($pipes[0], json_encode([
        'body'           => $body,
        'receipts'       => $receipts,
        'username'       => $username,
        'fail_on'        => $failOn,
        'method'         => $method,
        'raw_notes_kind' => $rawNotesKind,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fclose($pipes[0]);

    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exit = proc_close($proc);

    if ($exit !== 0) {
        throw new RuntimeException("Worker exited {$exit}: stdout={$stdout} stderr={$stderr}");
    }
    $decoded = json_decode($stdout, true);
    if (!is_array($decoded)) {
        throw new RuntimeException("Invalid worker JSON: {$stdout} stderr={$stderr}");
    }
    return $decoded;
}

$makeReceipts = static fn (): array => [
    10 => [
        'id'                     => 10,
        'uuid'                   => '10000000-0000-4000-8000-000000000010',
        'username'               => 'admin',
        'receipt_number'         => '1001',
        'receipt_date'           => '2026-12-19',
        'client_id'              => '5',
        'client_type'            => 'owner',
        'client_name'            => 'أحمد علي',
        'payment_status'         => 'unpaid',
        'payment_status_paid_at' => null,
        'paid_at'                => null,
        'account_type'           => 'cash',
        'total'                  => 100000,
        'net_due'                => 100000,
        'net_total'              => 100000,
        'paid'                   => 0,
        'previous_balance'       => 0,
        'general_add'            => 0,
        'rows'                   => json_encode([
            [
                '_type'               => 'data',
                'row_id'              => 'r1',
                'vehicle_plate'       => 'ABC-123',
                'net'                 => 1000,
                'sarf'                => 0,
                'disbursement_status' => 'unpaid',
            ],
        ], JSON_UNESCAPED_UNICODE),
        'notes'                  => 'ملاحظة قديمة',
        'shipping_number'        => 'SHP-1',
        'request_id'             => '20000000-0000-4000-8000-000000000010',
        'created_by'             => 'admin',
        'updated_by'             => 'admin',
        'deleted_by'             => null,
        'created_at'             => '2026-12-19 10:00:00.000',
        'updated_at'             => '2026-12-19 10:00:00.000',
        'deleted_at'             => null,
    ],
    11 => [
        'id'                     => 11,
        'uuid'                   => '10000000-0000-4000-8000-000000000011',
        'username'               => 'admin',
        'receipt_number'         => '1002',
        'receipt_date'           => '2026-12-19',
        'client_id'              => '5',
        'client_type'            => 'owner',
        'client_name'            => 'إيصال محذوف',
        'payment_status'         => 'unpaid',
        'payment_status_paid_at' => null,
        'paid_at'                => null,
        'account_type'           => 'cash',
        'total'                  => 50000,
        'net_due'                => 50000,
        'net_total'              => 50000,
        'paid'                   => 0,
        'previous_balance'       => 0,
        'general_add'            => 0,
        'rows'                   => '[]',
        'notes'                  => 'محذوف',
        'shipping_number'        => null,
        'request_id'             => '20000000-0000-4000-8000-000000000011',
        'created_by'             => 'admin',
        'updated_by'             => 'admin',
        'deleted_by'             => 'admin',
        'created_at'             => '2026-12-19 10:00:00.000',
        'updated_at'             => '2026-12-19 10:00:00.000',
        'deleted_at'             => '2026-12-19 11:00:00.000',
    ],
    12 => [
        'id'                     => 12,
        'uuid'                   => '10000000-0000-4000-8000-000000000012',
        'username'               => 'other_user',
        'receipt_number'         => '1003',
        'receipt_date'           => '2026-12-19',
        'client_id'              => '6',
        'client_type'            => 'owner',
        'client_name'            => 'مستخدم آخر',
        'payment_status'         => 'unpaid',
        'payment_status_paid_at' => null,
        'paid_at'                => null,
        'account_type'           => 'cash',
        'total'                  => 50000,
        'net_due'                => 50000,
        'net_total'              => 50000,
        'paid'                   => 0,
        'previous_balance'       => 0,
        'general_add'            => 0,
        'rows'                   => '[]',
        'notes'                  => 'ملاحظة خاصة',
        'shipping_number'        => null,
        'request_id'             => '20000000-0000-4000-8000-000000000012',
        'created_by'             => 'other_user',
        'updated_by'             => 'other_user',
        'deleted_by'             => null,
        'created_at'             => '2026-12-19 10:00:00.000',
        'updated_at'             => '2026-12-19 10:00:00.000',
        'deleted_at'             => null,
    ],
];

$assertOnlyNotesSql = static function (array $queries, string $label): void {
    rnAssert(count($queries) === 4, "{$label}: expected exactly 4 SQL queries, got " . count($queries));
    rnAssert(stripos($queries[0]['sql'], 'SELECT * FROM receipts WHERE id = :id AND deleted_at IS NULL FOR UPDATE') === 0, "{$label}: query 1 must lock receipt row");
    rnAssert($queries[1]['sql'] === 'UPDATE receipts SET `notes` = :notes, updated_by = :updated_by, updated_at = NOW(3) WHERE id = :id', "{$label}: query 2 must update only notes, updated_by, updated_at");
    rnAssert(stripos($queries[2]['sql'], 'SELECT * FROM receipts WHERE id = :id AND deleted_at IS NULL LIMIT 1') === 0, "{$label}: query 3 must re-read normalized receipt");
    rnAssert(stripos($queries[3]['sql'], 'UPDATE data_versions SET version = version + 1') === 0 && ($queries[3]['params'][':name'] ?? null) === 'receipts', "{$label}: query 4 must bump only receipts version");

    foreach ($queries as $q) {
        rnAssert($q['in_tx'] === true, "{$label}: all queries must run inside transaction");
        foreach (['treasury', 'vehicle_ledger', 'offices', 'vehicle_owners', 'hamola_details'] as $forbiddenTable) {
            rnAssert(stripos($q['sql'], $forbiddenTable) === false, "{$label}: forbidden table {$forbiddenTable} referenced in SQL: {$q['sql']}");
        }
    }
};

$assertRejected = static function (
    array $body,
    string $label,
    int $expectedStatus = 400,
    bool $expectDbCalled = false,
    string $method = 'PUT',
    ?string $rawNotesKind = null
) use ($makeReceipts): void {
    $receipts = $makeReceipts();
    $r = runNotesCase($body, $receipts, 'admin', null, $method, $rawNotesKind);
    rnAssert($r['status'] === $expectedStatus, "{$label}: expected HTTP {$expectedStatus}, got {$r['status']} raw={$r['raw_body']}");
    rnAssert(($r['body']['success'] ?? true) === false, "{$label}: expected success=false");
    rnAssert($r['db_called'] === $expectDbCalled, "{$label}: unexpected db_called=" . var_export($r['db_called'], true));
    if (!$expectDbCalled) {
        rnAssert($r['tx_events'] === [], "{$label}: transaction must not start on validation failure");
        rnAssert($r['queries'] === [], "{$label}: no SQL must run on validation failure");
    }
    rnAssert($r['bumped_versions'] === [], "{$label}: no version bump allowed on rejection");
    rnAssert($r['receipts'][10]['notes'] === 'ملاحظة قديمة', "{$label}: receipt 10 notes must remain unchanged");
};

$passed = 0;

// ── 1. Successful note updates ────────────────────────────────────────────────

// 1a. Text notes trimmed and stored, omitted updated_at, normalized receipt returned, receipts-only bump & exact SQL
$r = runNotesCase(['id' => 10, 'notes' => '  ملاحظة جديدة  '], $makeReceipts());
rnAssert($r['status'] === 200 && ($r['body']['success'] ?? false) === true, '1a: valid note update returns 200');
rnAssert($r['receipts'][10]['notes'] === 'ملاحظة جديدة', '1a: note trimmed and saved');
rnAssert($r['receipts'][10]['updated_by'] === 'admin', '1a: updated_by uses session username');
rnAssert($r['receipts'][10]['updated_at'] !== '2026-12-19 10:00:00.000', '1a: updated_at refreshed');
rnAssert(is_array($r['body']['data']['rows'] ?? null) && $r['body']['data']['rows'][0]['row_id'] === 'r1', '1a: response contains normalized decoded rows');
rnAssert(($r['body']['data']['payment_status'] ?? null) === 'unpaid', '1a: response contains normalized payment_status');
rnAssert(($r['body']['data']['notes'] ?? null) === 'ملاحظة جديدة', '1a: response reflects updated note');
rnAssert($r['bumped_versions'] === ['receipts'], '1a: only receipts version bumped');
rnAssert($r['version_counts']['receipts'] === 2, '1a: receipts version incremented');
rnAssert($r['version_counts']['treasury'] === 1 && $r['version_counts']['vehicle_ledger'] === 1 && $r['version_counts']['offices'] === 1 && $r['version_counts']['vehicle_owners'] === 1 && $r['version_counts']['hamola_details'] === 1, '1a: non-receipt versions untouched');
rnAssert($r['tx_events'] === ['BEGIN', 'COMMIT'], '1a: single BEGIN/COMMIT transaction');
$assertOnlyNotesSql($r['queries'], '1a');
$passed++;

// 1b. Null notes accepted and stored as null
$r = runNotesCase(['id' => 10, 'notes' => null], $makeReceipts());
rnAssert($r['status'] === 200 && $r['receipts'][10]['notes'] === null, '1b: null notes stored as null');
rnAssert($r['bumped_versions'] === ['receipts'], '1b: only receipts version bumped');
$assertOnlyNotesSql($r['queries'], '1b');
$passed++;

// 1c. Whitespace-only notes normalized to null
$r = runNotesCase(['id' => 10, 'notes' => "   \t\n  "], $makeReceipts());
rnAssert($r['status'] === 200 && $r['receipts'][10]['notes'] === null, '1c: whitespace-only notes normalized to null');
rnAssert($r['bumped_versions'] === ['receipts'], '1c: only receipts version bumped');
$assertOnlyNotesSql($r['queries'], '1c');
$passed++;

// 1d. Canonical positive integer string ID accepted
$r = runNotesCase(['id' => '10', 'notes' => 'معرف نصي'], $makeReceipts());
rnAssert($r['status'] === 200 && $r['receipts'][10]['notes'] === 'معرف نصي', '1d: canonical positive integer string id accepted');
rnAssert($r['bumped_versions'] === ['receipts'], '1d: only receipts version bumped');
$assertOnlyNotesSql($r['queries'], '1d');
$passed++;

// 1e. Matching updated_at succeeds and refreshes updated_at
$r = runNotesCase([
    'id'         => 10,
    'notes'      => 'متطابق',
    'updated_at' => '2026-12-19 10:00:00.000',
], $makeReceipts());
rnAssert($r['status'] === 200 && $r['receipts'][10]['notes'] === 'متطابق', '1e: matching updated_at succeeds');
rnAssert($r['body']['data']['updated_at'] !== '2026-12-19 10:00:00.000', '1e: updated_at refreshed after optimistic-locked update');
rnAssert($r['bumped_versions'] === ['receipts'], '1e: only receipts version bumped');
$assertOnlyNotesSql($r['queries'], '1e');
$passed++;

// 1f. Explicit null updated_at skips optimistic locking
$r = runNotesCase([
    'id'         => 10,
    'notes'      => 'بدون قفل',
    'updated_at' => null,
], $makeReceipts());
rnAssert($r['status'] === 200 && $r['receipts'][10]['notes'] === 'بدون قفل', '1f: null updated_at accepted');
$assertOnlyNotesSql($r['queries'], '1f');
$passed++;

// 1g. Exactly 65535 bytes accepted
$maxNotes = str_repeat('a', 65535);
$r = runNotesCase(['id' => 10, 'notes' => $maxNotes], $makeReceipts());
rnAssert($r['status'] === 200 && $r['receipts'][10]['notes'] === $maxNotes, '1g: 65535-byte note accepted');
$passed++;

// ── 2. Method & input validation (no DB access) ───────────────────────────────

$assertRejected(['id' => 10, 'notes' => 'x'], '2a: POST rejected with 405', 405, false, 'POST');
$passed++;
$assertRejected(['id' => 10, 'notes' => 'x'], '2b: GET rejected with 405', 405, false, 'GET');
$passed++;

$invalidCases = [
    // id
    ['missing id', ['notes' => 'x'], null],
    ['zero id', ['id' => 0, 'notes' => 'x'], null],
    ['negative id', ['id' => -1, 'notes' => 'x'], null],
    ['float id', ['id' => 10.5, 'notes' => 'x'], null],
    ['bool id', ['id' => true, 'notes' => 'x'], null],
    ['array id', ['id' => [10], 'notes' => 'x'], null],
    ['leading-zero string id', ['id' => '010', 'notes' => 'x'], null],
    ['zero string id', ['id' => '0', 'notes' => 'x'], null],
    ['malformed string id', ['id' => '10abc', 'notes' => 'x'], null],
    ['empty string id', ['id' => '', 'notes' => 'x'], null],

    // notes
    ['missing notes key', ['id' => 10], null],
    ['array notes', ['id' => 10, 'notes' => ['a']], null],
    ['object notes', ['id' => 10, 'notes' => null], 'object'],
    ['bool true notes', ['id' => 10, 'notes' => true], null],
    ['bool false notes', ['id' => 10, 'notes' => false], null],
    ['int notes', ['id' => 10, 'notes' => 123], null],
    ['float notes', ['id' => 10, 'notes' => 12.5], null],
    ['oversized notes (65536 bytes)', ['id' => 10, 'notes' => str_repeat('a', 65536)], null],

    // updated_at
    ['empty string updated_at', ['id' => 10, 'notes' => 'x', 'updated_at' => ''], null],
    ['whitespace updated_at', ['id' => 10, 'notes' => 'x', 'updated_at' => '   '], null],
    ['int updated_at', ['id' => 10, 'notes' => 'x', 'updated_at' => 12345], null],
    ['bool updated_at', ['id' => 10, 'notes' => 'x', 'updated_at' => false], null],
    ['array updated_at', ['id' => 10, 'notes' => 'x', 'updated_at' => ['2026-12-19 10:00:00.000']], null],

    // Every rejected financial / edit / identity / extra field
    ['reject receipt_date', ['id' => 10, 'notes' => 'x', 'receipt_date' => '2026-12-20'], null],
    ['reject receipt_number', ['id' => 10, 'notes' => 'x', 'receipt_number' => '9999'], null],
    ['reject client_id', ['id' => 10, 'notes' => 'x', 'client_id' => '9'], null],
    ['reject client_type', ['id' => 10, 'notes' => 'x', 'client_type' => 'office'], null],
    ['reject client_name', ['id' => 10, 'notes' => 'x', 'client_name' => 'اسم جديد'], null],
    ['reject payment_status', ['id' => 10, 'notes' => 'x', 'payment_status' => 'paid'], null],
    ['reject paid_at', ['id' => 10, 'notes' => 'x', 'paid_at' => '2026-12-19 12:00:00.000'], null],
    ['reject payment_status_paid_at', ['id' => 10, 'notes' => 'x', 'payment_status_paid_at' => '2026-12-19 12:00:00.000'], null],
    ['reject account_type', ['id' => 10, 'notes' => 'x', 'account_type' => 'bank'], null],
    ['reject total', ['id' => 10, 'notes' => 'x', 'total' => 999], null],
    ['reject net_due', ['id' => 10, 'notes' => 'x', 'net_due' => 999], null],
    ['reject net_total', ['id' => 10, 'notes' => 'x', 'net_total' => 999], null],
    ['reject paid', ['id' => 10, 'notes' => 'x', 'paid' => 500], null],
    ['reject previous_balance', ['id' => 10, 'notes' => 'x', 'previous_balance' => 100], null],
    ['reject general_add', ['id' => 10, 'notes' => 'x', 'general_add' => 50], null],
    ['reject rows', ['id' => 10, 'notes' => 'x', 'rows' => []], null],
    ['reject shipping_number', ['id' => 10, 'notes' => 'x', 'shipping_number' => 'SHP-2'], null],
    ['reject username', ['id' => 10, 'notes' => 'x', 'username' => 'other_user'], null],
    ['reject uuid', ['id' => 10, 'notes' => 'x', 'uuid' => '11111111-1111-4111-8111-111111111111'], null],
    ['reject request_id', ['id' => 10, 'notes' => 'x', 'request_id' => '22222222-2222-4222-8222-222222222222'], null],
    ['reject arbitrary extra field', ['id' => 10, 'notes' => 'x', 'unexpected' => true], null],
];

foreach ($invalidCases as [$label, $payload, $rawNotesKind]) {
    $assertRejected($payload, $label, 400, false, 'PUT', $rawNotesKind);
    $passed++;
}

// ── 3. Existence and ownership checks ─────────────────────────────────────────

$assertRejected(['id' => 999, 'notes' => 'x'], '3a: missing receipt returns 404', 404, true);
$passed++;
$assertRejected(['id' => 11, 'notes' => 'x'], '3b: soft-deleted receipt returns 404', 404, true);
$passed++;
$assertRejected(['id' => 12, 'notes' => 'x'], '3c: wrong owner returns 403', 403, true);
$passed++;

// ── 4. Optimistic locking conflict ────────────────────────────────────────────

$r = runNotesCase([
    'id'         => 10,
    'notes'      => 'ملاحظة متعارضة',
    'updated_at' => '2026-12-19 09:59:59.999',
], $makeReceipts());
rnAssert($r['status'] === 409, "4a: stale updated_at returns 409, got {$r['status']}");
rnAssert(($r['body']['success'] ?? true) === false && ($r['body']['conflict'] ?? false) === true, '4a: conflict envelope returned');
rnAssert(($r['body']['latest']['notes'] ?? null) === 'ملاحظة قديمة', '4a: conflict response includes latest notes');
rnAssert(is_array($r['body']['latest']['rows'] ?? null) && $r['body']['latest']['rows'][0]['row_id'] === 'r1', '4a: conflict latest receipt is normalized');
rnAssert($r['receipts'][10]['notes'] === 'ملاحظة قديمة', '4a: receipt notes unchanged on conflict');
rnAssert($r['bumped_versions'] === [], '4a: no version bump on conflict');
rnAssert($r['tx_events'] === ['BEGIN', 'ROLLBACK'], '4a: transaction rolled back on conflict');
$passed++;

// ── 5. Atomic rollback on UPDATE and version-bump failures ────────────────────

$r = runNotesCase(['id' => 10, 'notes' => 'لن تحفظ'], $makeReceipts(), 'admin', 'update_receipt');
rnAssert($r['status'] === 500 && ($r['body']['success'] ?? true) === false, '5a: update failure returns 500');
rnAssert($r['receipts'][10]['notes'] === 'ملاحظة قديمة', '5a: notes unchanged after update failure');
rnAssert($r['bumped_versions'] === [], '5a: no version bump after update failure');
rnAssert($r['version_counts']['receipts'] === 1, '5a: version count unchanged');
rnAssert($r['tx_events'] === ['BEGIN', 'ROLLBACK'], '5a: rolled back after update failure');
rnAssert(stripos((string) ($r['body']['message'] ?? ''), 'Simulated') === false, '5a: raw exception message not exposed in production');
$passed++;

$r = runNotesCase(['id' => 10, 'notes' => 'سيتراجع'], $makeReceipts(), 'admin', 'bump_version');
rnAssert($r['status'] === 500 && ($r['body']['success'] ?? true) === false, '5b: bump failure returns 500');
rnAssert($r['receipts'][10]['notes'] === 'ملاحظة قديمة', '5b: note update rolled back when bumpVersion throws');
rnAssert($r['bumped_versions'] === [], '5b: no committed version bump');
rnAssert($r['version_counts']['receipts'] === 1, '5b: version count unchanged');
rnAssert($r['tx_events'] === ['BEGIN', 'ROLLBACK'], '5b: rolled back after bump failure');
rnAssert(stripos((string) ($r['body']['message'] ?? ''), 'Simulated') === false, '5b: raw exception message not exposed in production');
$passed++;

echo "PASS: {$passed} test groups passed\n";
