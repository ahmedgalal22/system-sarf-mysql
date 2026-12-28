<?php
/**
 * Standalone synthetic-PDO regression tests for Capital hardening:
 *   - karta/api/entities/capital/create.php
 *   - karta/api/entities/capital/delete.php
 *   - karta/api/entities/capital/list.php (balance summary metadata)
 *   - karta/repositories/MainCapitalRepository.php
 *
 * Run with: php karta/tests_v2/test_capital_create_validation_v2.php
 * No real MySQL database connection or customer data is used.
 */

function capAssert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Child-process worker mode:
 * Reads a JSON test spec from STDIN, runs the real Capital endpoint
 * (with only its bootstrap/auth/repository require_once lines replaced by synthetic stubs
 * and the real MainCapitalRepository) against an in-memory PDO double, and emits the full
 * captured result JSON on shutdown.
 */
if (isset($argv[1]) && $argv[1] === '--worker') {
    require_once __DIR__ . '/../repositories/MainCapitalRepository.php';

    $spec = json_decode((string) file_get_contents('php://stdin'), true);
    if (!is_array($spec)) {
        fwrite(STDERR, "Invalid worker spec\n");
        exit(2);
    }

    final class SyntheticCapitalStatement extends PDOStatement {
        private SyntheticCapitalPDO $db;
        private string $sql;
        private array $params = [];
        private array $rows = [];
        private int $cursor = 0;
        private int $affected = 0;

        public function __construct(SyntheticCapitalPDO $db, string $sql) {
            $this->db = $db;
            $this->sql = $sql;
        }

        public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool {
            $this->params[$param] = $value;
            return true;
        }

        public function execute(?array $params = null): bool {
            $merged = $params !== null ? array_merge($this->params, $params) : $this->params;
            [$this->rows, $this->affected] = $this->db->runQuery($this->sql, $merged);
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

    final class SyntheticCapitalPDO extends PDO {
        public array $rows;
        public array $bumpedVersions = [];
        public array $queries = [];
        public ?string $failMode;
        public ?array $forcedSummaryRow;
        private int $nextId;
        private int $lastId = 0;

        public function __construct(array $rows = [], ?string $failMode = null, ?array $forcedSummaryRow = null) {
            $this->rows = $rows;
            $this->failMode = $failMode;
            $this->forcedSummaryRow = $forcedSummaryRow;
            $maxId = 0;
            foreach ($rows as $row) {
                $rid = is_int($row['id'] ?? null) ? $row['id'] : (int) ($row['id'] ?? 0);
                if ($rid > $maxId) {
                    $maxId = $rid;
                }
            }
            $this->nextId = $maxId + 1;
        }

        public function lastInsertId(?string $name = null): string|false {
            return (string) $this->lastId;
        }

        public function prepare(string $query, array $options = []): PDOStatement|false {
            return new SyntheticCapitalStatement($this, $query);
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
            throw new RuntimeException('Unexpected non-prepared query: ' . $query);
        }

        public function exec(string $statement): int|false {
            throw new RuntimeException('Unexpected exec: ' . $statement);
        }

        public function runQuery(string $sql, array $params): array {
            $this->queries[] = ['sql' => $sql, 'params' => $params];
            $norm = preg_replace('/\s+/', ' ', trim($sql));

            if ($this->failMode === 'duplicate') {
                $e = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'x' for key 'uq_uuid'", 23000);
                $e->errorInfo = ['23000', 1062, "Duplicate entry 'x' for key 'uq_uuid'"];
                throw $e;
            }
            if ($this->failMode === 'unrelated_23000') {
                $e = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1048 Column 'type' cannot be null", 23000);
                $e->errorInfo = ['23000', 1048, "Column 'type' cannot be null"];
                throw $e;
            }
            if ($this->failMode === 'duplicate_primary_23000') {
                $e = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '1' for key 'PRIMARY'", 23000);
                $e->errorInfo = ['23000', 1062, "Duplicate entry '1' for key 'PRIMARY'"];
                throw $e;
            }
            if ($this->failMode === 'inconsistent_1062_hy000') {
                $e = new PDOException("SQLSTATE[HY000]: General error: 1062 Duplicate entry 'x' for key 'uq_uuid'", 23000);
                $e->errorInfo = ['HY000', 1062, "Duplicate entry 'x' for key 'uq_uuid'"];
                throw $e;
            }
            if ($this->failMode === 'inconsistent_1062_code') {
                $e = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'x' for key 'uq_uuid'", 0);
                $e->errorInfo = ['23000', 1062, "Duplicate entry 'x' for key 'uq_uuid'"];
                $ref = new ReflectionProperty(Exception::class, 'code');
                $ref->setValue($e, 'HY000');
                throw $e;
            }
            if ($this->failMode === 'pdo') {
                $e = new PDOException('SQLSTATE[HY000]: General error: synthetic DB failure', 0);
                $e->errorInfo = ['HY000', 2006, 'Server has gone away'];
                throw $e;
            }
            if ($this->failMode === 'throwable') {
                throw new RuntimeException('Synthetic unexpected failure');
            }

            // 1. Balance summary query (BINARY type + exact max bound, independent invalid_row_count)
            if (stripos($norm, 'valid_balance_cents') !== false && stripos($norm, 'invalid_row_count') !== false) {
                if ($this->forcedSummaryRow !== null) {
                    return [[$this->forcedSummaryRow], 1];
                }
                $u = (string) ($params[':u'] ?? '');
                $validBalance = '0';
                $invalidCount = 0;
                $maxDigits = MainCapitalRepository::MAX_AMOUNT_CENTS_STR;
                $withinMax = static function (string $digits) use ($maxDigits): bool {
                    $c = ltrim($digits, '0');
                    if ($c === '') {
                        return true;
                    }
                    return strlen($c) !== strlen($maxDigits)
                        ? strlen($c) < strlen($maxDigits)
                        : strcmp($c, $maxDigits) <= 0;
                };
                foreach ($this->rows as $r) {
                    if (($r['username'] ?? null) !== $u || ($r['deleted_at'] ?? null) !== null) {
                        continue;
                    }
                    $t = $r['type'] ?? null;
                    $a = $r['amount'] ?? null;
                    $isValidType = is_string($t) && ($t === 'deposit' || $t === 'withdraw');
                    $amtDigits = null;
                    if (is_int($a) && $a > 0) {
                        $amtDigits = (string) $a;
                    } elseif (is_string($a) && preg_match('/\A[1-9][0-9]*\z/', $a) === 1) {
                        $amtDigits = $a;
                    }
                    if (!$isValidType || $amtDigits === null || !$withinMax($amtDigits)) {
                        $invalidCount++;
                        continue;
                    }
                    $delta = ($t === 'deposit' ? 1 : -1) * (int) $amtDigits;
                    $validBalance = (string) ((int) $validBalance + $delta);
                }
                return [[[
                    'valid_balance_cents' => $validBalance,
                    'invalid_row_count'   => (string) $invalidCount,
                ]], 1];
            }

            // 2. INSERT INTO main_capital_treasury
            if (stripos($norm, 'INSERT INTO main_capital_treasury') === 0) {
                $uuid = $params[':uuid'] ?? '';
                foreach ($this->rows as $existing) {
                    if (($existing['uuid'] ?? null) === $uuid) {
                        $e = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '{$uuid}' for key 'uq_uuid'", 23000);
                        $e->errorInfo = ['23000', 1062, "Duplicate entry '{$uuid}' for key 'uq_uuid'"];
                        throw $e;
                    }
                }
                $id = $this->nextId++;
                $this->lastId = $id;
                $row = [
                    'id'          => $id,
                    'uuid'        => $uuid,
                    'username'    => $params[':username'] ?? null,
                    'type'        => $params[':type'] ?? null,
                    'amount'      => $params[':amount'] ?? null,
                    'description' => $params[':description'] ?? null,
                    'note'        => $params[':description'] ?? null,
                    'date'        => $params[':date'] ?? null,
                    'created_by'  => $params[':created_by'] ?? null,
                    'created_at'  => '2026-12-19 12:00:00.000',
                    'updated_at'  => '2026-12-19 12:00:00.000',
                    'deleted_at'  => null,
                ];
                $this->rows[] = $row;
                return [[], 1];
            }

            // 3. SELECT by id
            if (stripos($norm, 'SELECT *, description AS note FROM main_capital_treasury WHERE id = :id') === 0) {
                $id = (int) ($params[':id'] ?? 0);
                foreach ($this->rows as $r) {
                    if ((int) ($r['id'] ?? 0) === $id && ($r['deleted_at'] ?? null) === null) {
                        return [[$r], 1];
                    }
                }
                return [[], 0];
            }

            // 4. UPDATE soft delete
            if (stripos($norm, 'UPDATE main_capital_treasury SET deleted_at') === 0) {
                $id = (int) ($params[':id'] ?? 0);
                $u = (string) ($params[':u'] ?? '');
                foreach ($this->rows as &$r) {
                    if ((int) ($r['id'] ?? 0) === $id && ($r['username'] ?? null) === $u && ($r['deleted_at'] ?? null) === null) {
                        $r['deleted_at'] = '2026-12-19 12:05:00.000';
                        return [[], 1];
                    }
                }
                return [[], 0];
            }

            // 5. Paginated list SELECT
            if (stripos($norm, 'SELECT *, description AS note FROM main_capital_treasury WHERE username = :u') === 0) {
                $u = (string) ($params[':u'] ?? '');
                $matched = [];
                foreach ($this->rows as $r) {
                    if (($r['username'] ?? null) === $u && ($r['deleted_at'] ?? null) === null) {
                        $matched[] = $r;
                    }
                }
                usort($matched, static function (array $a, array $b): int {
                    $c = strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
                    return $c !== 0 ? $c : ((int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0));
                });
                $limit = (int) ($params[':limit_plus_one'] ?? $params[':limit'] ?? 100);
                return [array_slice($matched, 0, $limit), count($matched)];
            }

            throw new RuntimeException('Unexpected SQL in synthetic Capital test: ' . $norm);
        }
    }

    $GLOBALS['__cap_db'] = new SyntheticCapitalPDO(
        $spec['rows'] ?? [],
        $spec['fail_mode'] ?? null,
        $spec['forced_summary_row'] ?? null
    );
    $GLOBALS['__cap_db_called'] = false;
    $GLOBALS['__cap_body'] = $spec['body'] ?? [];
    $GLOBALS['__cap_emitted'] = false;
    $authUser = ['username' => $spec['username'] ?? 'admin'];
    $_SERVER['REQUEST_METHOD'] = $spec['method'] ?? 'POST';
    $_GET = $spec['get'] ?? [];

    function isMethod(string $method): bool {
        return strtoupper($method) === strtoupper($_SERVER['REQUEST_METHOD']);
    }
    function requireJsonBody(): array {
        return $GLOBALS['__cap_body'];
    }
    function getDB(): PDO {
        $GLOBALS['__cap_db_called'] = true;
        return $GLOBALS['__cap_db'];
    }
    function bumpVersion(PDO $db, string $entity): void {
        /** @var SyntheticCapitalPDO $db */
        $db->bumpedVersions[] = $entity;
    }
    function capEmit(array $payload): void {
        $GLOBALS['__cap_emitted'] = true;
        /** @var SyntheticCapitalPDO $db */
        $db = $GLOBALS['__cap_db'];
        echo json_encode([
            'response'        => $payload,
            'db_called'       => $GLOBALS['__cap_db_called'],
            'rows'            => array_values($db->rows),
            'bumped_versions' => $db->bumpedVersions,
            'queries'         => $db->queries,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(0);
    }
    function jsonSuccess($data = null, string $message = 'OK', int $status = 200, array $meta = []): void {
        $out = ['status' => $status, 'success' => true, 'message' => $message, 'data' => $data];
        if ($meta !== []) {
            $out['meta'] = $meta;
        }
        capEmit($out);
    }
    function jsonError(string $message, int $status = 400, array $errors = []): void {
        capEmit(['status' => $status, 'success' => false, 'message' => $message, 'errors' => $errors]);
    }
    function jsonMethodNotAllowed(string $allowed = 'POST'): void {
        capEmit(['status' => 405, 'success' => false, 'message' => "Method not allowed. Use {$allowed}."]);
    }

    $endpoint = $spec['endpoint'] ?? 'create';
    $endpointMap = [
        'create' => __DIR__ . '/../api/entities/capital/create.php',
        'delete' => __DIR__ . '/../api/entities/capital/delete.php',
        'list'   => __DIR__ . '/../api/entities/capital/list.php',
    ];
    if (!isset($endpointMap[$endpoint])) {
        fwrite(STDERR, "Unknown endpoint: {$endpoint}\n");
        exit(2);
    }
    $source = (string) file_get_contents($endpointMap[$endpoint]);
    $source = preg_replace('/^\s*require_once\s+__DIR__\s*\.\s*[^;]+;\s*$/m', '', $source);
    $source = preg_replace('/^\s*<\?php\b/', '', $source, 1);
    eval($source);

    if (!$GLOBALS['__cap_emitted']) {
        capEmit(['status' => 500, 'success' => false, 'message' => 'Endpoint exited without emitting response']);
    }
    exit(0);
}

// ── Test runner (parent process) ──────────────────────────────────────────────

function runCapitalEndpoint(array $spec): array {
    $cmd = [PHP_BINARY, '-d', 'display_errors=0', __FILE__, '--worker'];
    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to spawn worker process');
    }
    fwrite($pipes[0], json_encode(
        $spec,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
    ));
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    if ($exitCode !== 0) {
        throw new RuntimeException("Worker exited with {$exitCode}: {$stderr}");
    }
    $decoded = json_decode($stdout, true);
    if (!is_array($decoded)) {
        throw new RuntimeException("Invalid JSON from worker: {$stdout}");
    }
    return $decoded;
}

// 1. capital/create.php — valid cases
$validCreate = runCapitalEndpoint([
    'endpoint' => 'create',
    'method'   => 'POST',
    'username' => 'alice',
    'body'     => [
        'id'       => '11111111-2222-3333-4444-555555555555',
        'username' => 'spoofed-user',
        'type'     => 'deposit',
        'amount'   => 12550,
        'date'     => '2026-12-19',
        'note'     => 'إيداع اختبار',
    ],
]);
capAssert($validCreate['response']['status'] === 201, 'Valid create must return 201');
capAssert($validCreate['rows'][0]['username'] === 'alice', 'Create must scope username to authUser');
capAssert($validCreate['rows'][0]['uuid'] === '11111111-2222-3333-4444-555555555555', 'Create must preserve valid client uuid/id');
capAssert($validCreate['rows'][0]['amount'] === 12550, 'Create must persist exact integer cents');
capAssert($validCreate['bumped_versions'] === ['main_capital'], 'Create must bump main_capital version');

// Unified max boundary (64-bit PHP)
if (PHP_INT_SIZE >= 8) {
    $maxCreate = runCapitalEndpoint([
        'endpoint' => 'create',
        'method'   => 'POST',
        'username' => 'alice',
        'body'     => ['type' => 'withdraw', 'amount' => 9007199254740991, 'date' => null],
    ]);
    capAssert($maxCreate['response']['status'] === 201, 'Exact MAX_SAFE_INTEGER (9007199254740991) must succeed');

    $overMaxCreate = runCapitalEndpoint([
        'endpoint' => 'create',
        'method'   => 'POST',
        'username' => 'alice',
        'body'     => ['type' => 'deposit', 'amount' => 9007199254740992],
    ]);
    capAssert($overMaxCreate['response']['status'] === 400, '9007199254740992 must be rejected with 400');
    capAssert(count($overMaxCreate['rows']) === 0, 'Rejected over-max create must not insert');
}

// Server-generated UUID fallback when omitted
$autoUuid = runCapitalEndpoint([
    'endpoint' => 'create',
    'method'   => 'POST',
    'username' => 'alice',
    'body'     => ['type' => 'deposit', 'amount' => 1],
]);
capAssert($autoUuid['response']['status'] === 201, 'Create without uuid/id must succeed with generated UUID');
capAssert(preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', (string) $autoUuid['rows'][0]['uuid']) === 1, 'Generated UUID must match 36-char format');

// Duplicate UUID -> 409 Conflict
$dup = runCapitalEndpoint([
    'endpoint' => 'create',
    'method'   => 'POST',
    'username' => 'alice',
    'rows'     => [[
        'id' => 1, 'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', 'username' => 'alice',
        'type' => 'deposit', 'amount' => 100, 'description' => 'existing', 'note' => 'existing',
        'date' => '2026-12-19', 'created_by' => 'alice', 'created_at' => '2026-12-19 10:00:00.000', 'deleted_at' => null,
    ]],
    'body'     => [
        'uuid'   => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
        'type'   => 'deposit',
        'amount' => 100,
    ],
]);
capAssert($dup['response']['status'] === 409, 'Duplicate UUID (23000/1062) must return 409');
capAssert($dup['bumped_versions'] === [], 'Duplicate UUID must not bump version');

// Non-object JSON & invalid payloads -> 400 with ZERO inserts
$invalidCreateCases = [
    'empty array body'         => [],
    'list JSON body'           => [['type' => 'deposit', 'amount' => 100]],
    'missing type'             => ['amount' => 100],
    'uppercase Deposit'        => ['type' => 'Deposit', 'amount' => 100],
    'unknown type'             => ['type' => 'adjust', 'amount' => 100],
    'missing amount'           => ['type' => 'deposit'],
    'null amount'              => ['type' => 'deposit', 'amount' => null],
    'bool amount'              => ['type' => 'deposit', 'amount' => true],
    'float amount 12.0'        => ['type' => 'deposit', 'amount' => 12.0],
    'float amount 12.5'        => ['type' => 'deposit', 'amount' => 12.5],
    'string amount'            => ['type' => 'deposit', 'amount' => '100'],
    'zero amount'              => ['type' => 'deposit', 'amount' => 0],
    'negative amount'          => ['type' => 'withdraw', 'amount' => -50],
    'invalid calendar date'    => ['type' => 'deposit', 'amount' => 100, 'date' => '2026-02-29'],
    'malformed date format'    => ['type' => 'deposit', 'amount' => 100, 'date' => '19-12-2026'],
    'invalid uuid format'      => ['type' => 'deposit', 'amount' => 100, 'uuid' => 'not-a-uuid'],
    'invalid id format'        => ['type' => 'deposit', 'amount' => 100, 'id' => '12345'],
    'non-string description'   => ['type' => 'deposit', 'amount' => 100, 'description' => ['bad']],
    'non-string note'          => ['type' => 'deposit', 'amount' => 100, 'note' => 42],
];
foreach ($invalidCreateCases as $label => $badBody) {
    $res = runCapitalEndpoint([
        'endpoint' => 'create',
        'method'   => 'POST',
        'username' => 'alice',
        'body'     => $badBody,
    ]);
    capAssert($res['response']['status'] === 400, "create.php rejected case '{$label}' expected 400, got {$res['response']['status']}");
    capAssert(count($res['rows']) === 0, "create.php rejected case '{$label}' must not insert");
    capAssert($res['bumped_versions'] === [], "create.php rejected case '{$label}' must not bump version");
}

// Generic PDO / Throwable & tightened duplicate-key error mapping -> 500
foreach ([
    'unrelated_23000',
    'duplicate_primary_23000',
    'inconsistent_1062_hy000',
    'inconsistent_1062_code',
    'pdo',
    'throwable',
] as $failMode) {
    $res = runCapitalEndpoint([
        'endpoint'  => 'create',
        'method'    => 'POST',
        'username'  => 'alice',
        'fail_mode' => $failMode,
        'body'      => ['type' => 'deposit', 'amount' => 100],
    ]);
    capAssert($res['response']['status'] === 500, "create.php {$failMode} must return 500, got {$res['response']['status']}");
    capAssert($res['response']['message'] === 'خطأ في الخادم', "create.php {$failMode} must return generic Arabic 500 message");
}

// 2. capital/delete.php — strict ID validation
$seedRows = [[
    'id' => 42, 'uuid' => '11111111-1111-1111-1111-111111111111', 'username' => 'alice',
    'type' => 'deposit', 'amount' => 500, 'description' => 'ok', 'note' => 'ok',
    'date' => '2026-12-19', 'created_by' => 'alice', 'created_at' => '2026-12-19 10:00:00.000', 'deleted_at' => null,
]];

$delInt = runCapitalEndpoint(['endpoint' => 'delete', 'method' => 'DELETE', 'username' => 'alice', 'rows' => $seedRows, 'body' => ['id' => 42]]);
capAssert($delInt['response']['status'] === 200, 'delete.php must accept positive int ID');
capAssert($delInt['rows'][0]['deleted_at'] !== null, 'delete.php must soft-delete row');
capAssert($delInt['bumped_versions'] === ['main_capital'], 'delete.php must bump version');

$delStr = runCapitalEndpoint(['endpoint' => 'delete', 'method' => 'DELETE', 'username' => 'alice', 'rows' => $seedRows, 'body' => ['id' => '42']]);
capAssert($delStr['response']['status'] === 200, 'delete.php must accept canonical positive digit string ID');

$del403 = runCapitalEndpoint(['endpoint' => 'delete', 'method' => 'DELETE', 'username' => 'bob', 'rows' => $seedRows, 'body' => ['id' => 42]]);
capAssert($del403['response']['status'] === 403, 'delete.php must preserve 403 for other user');

$del404 = runCapitalEndpoint(['endpoint' => 'delete', 'method' => 'DELETE', 'username' => 'alice', 'rows' => $seedRows, 'body' => ['id' => 999]]);
capAssert($del404['response']['status'] === 404, 'delete.php must preserve 404 when row missing');

$invalidDeleteBodies = [
    'empty array'       => [],
    'list JSON'         => [['id' => 42]],
    'missing id'        => ['other' => 1],
    'zero'              => ['id' => 0],
    'negative'          => ['id' => -1],
    'float'             => ['id' => 42.0],
    'bool'              => ['id' => true],
    'leading zero str'  => ['id' => '042'],
    'whitespace str'    => ['id' => ' 42 '],
    'alphanumeric str'  => ['id' => '42abc'],
    'over INT UNSIGNED' => ['id' => '4294967296'],
];
foreach ($invalidDeleteBodies as $label => $badBody) {
    $res = runCapitalEndpoint(['endpoint' => 'delete', 'method' => 'DELETE', 'username' => 'alice', 'rows' => $seedRows, 'body' => $badBody]);
    capAssert($res['response']['status'] === 400, "delete.php rejected case '{$label}' expected 400, got {$res['response']['status']}");
    capAssert($res['rows'][0]['deleted_at'] === null, "delete.php rejected case '{$label}' must not delete");
}

$del500 = runCapitalEndpoint(['endpoint' => 'delete', 'method' => 'DELETE', 'username' => 'alice', 'rows' => $seedRows, 'fail_mode' => 'throwable', 'body' => ['id' => 42]]);
capAssert($del500['response']['status'] === 500, 'delete.php Throwable must return 500');

// 3. capital/list.php — independent invalid_row_count & balance_overflow reporting
$cleanList = runCapitalEndpoint([
    'endpoint' => 'list',
    'method'   => 'GET',
    'username' => 'alice',
    'get'      => ['include_balance' => '1'],
    'rows'     => [
        ['id' => 1, 'username' => 'alice', 'type' => 'deposit', 'amount' => 10000, 'description' => 'a', 'note' => 'a', 'date' => '2026-12-19', 'created_by' => 'alice', 'created_at' => '2026-12-19 10:00:01.000', 'deleted_at' => null],
        ['id' => 2, 'username' => 'alice', 'type' => 'withdraw', 'amount' => 2500, 'description' => 'b', 'note' => 'b', 'date' => '2026-12-19', 'created_by' => 'alice', 'created_at' => '2026-12-19 10:00:02.000', 'deleted_at' => null],
    ],
]);
capAssert($cleanList['response']['meta']['balance_cents'] === 7500, 'Clean balance must equal 7500');
capAssert(!array_key_exists('invalid_row_count', $cleanList['response']['meta']), 'Clean response must omit invalid_row_count');
capAssert(!array_key_exists('balance_overflow', $cleanList['response']['meta']), 'Clean response must omit balance_overflow');

$invalidOnlyList = runCapitalEndpoint([
    'endpoint'           => 'list',
    'method'             => 'GET',
    'username'           => 'alice',
    'get'                => ['include_balance' => '1'],
    'forced_summary_row' => ['valid_balance_cents' => '5000', 'invalid_row_count' => '2'],
]);
capAssert($invalidOnlyList['response']['meta']['balance_cents'] === null, 'Invalid rows must return balance_cents: null');
capAssert($invalidOnlyList['response']['meta']['invalid_row_count'] === 2, 'Must emit exact invalid_row_count');
capAssert(!array_key_exists('balance_overflow', $invalidOnlyList['response']['meta']), 'Overflow flag must be omitted when false');

$overflowOnlyList = runCapitalEndpoint([
    'endpoint'           => 'list',
    'method'             => 'GET',
    'username'           => 'alice',
    'get'                => ['include_balance' => '1'],
    'forced_summary_row' => ['valid_balance_cents' => '9007199254740992', 'invalid_row_count' => '0'],
]);
capAssert($overflowOnlyList['response']['meta']['balance_cents'] === null, 'Overflow must return balance_cents: null');
capAssert($overflowOnlyList['response']['meta']['balance_overflow'] === true, 'Overflow must emit balance_overflow: true');
capAssert(!array_key_exists('invalid_row_count', $overflowOnlyList['response']['meta']), 'invalid_row_count must be omitted when 0');

$bothList = runCapitalEndpoint([
    'endpoint'           => 'list',
    'method'             => 'GET',
    'username'           => 'alice',
    'get'                => ['include_balance' => '1'],
    'forced_summary_row' => ['valid_balance_cents' => '-9007199254740992', 'invalid_row_count' => '3'],
]);
capAssert($bothList['response']['meta']['balance_cents'] === null, 'Simultaneous invalid+overflow must return balance_cents: null');
capAssert($bothList['response']['meta']['invalid_row_count'] === 3, 'Simultaneous invalid+overflow must preserve invalid_row_count');
capAssert($bothList['response']['meta']['balance_overflow'] === true, 'Simultaneous invalid+overflow must preserve balance_overflow: true');

// Case-sensitive BINARY type semantics (via synthetic summary evaluator)
$caseMismatchList = runCapitalEndpoint([
    'endpoint' => 'list',
    'method'   => 'GET',
    'username' => 'alice',
    'get'      => ['include_balance' => '1'],
    'rows'     => [
        ['id' => 1, 'username' => 'alice', 'type' => 'Deposit', 'amount' => 1000, 'description' => 'bad', 'note' => 'bad', 'date' => '2026-12-19', 'created_by' => 'alice', 'created_at' => '2026-12-19 10:00:01.000', 'deleted_at' => null],
        ['id' => 2, 'username' => 'alice', 'type' => 'WITHDRAW', 'amount' => 500, 'description' => 'bad', 'note' => 'bad', 'date' => '2026-12-19', 'created_by' => 'alice', 'created_at' => '2026-12-19 10:00:02.000', 'deleted_at' => null],
    ],
]);
capAssert($caseMismatchList['response']['meta']['balance_cents'] === null, 'Case-mismatched types must produce balance_cents: null');
capAssert($caseMismatchList['response']['meta']['invalid_row_count'] === 2, 'Case-mismatched types must increment invalid_row_count');

// Cancelling pair of oversized legacy rows (deposit + withdraw > 9007199254740991, net 0)
$oversizedPairList = runCapitalEndpoint([
    'endpoint' => 'list',
    'method'   => 'GET',
    'username' => 'alice',
    'get'      => ['include_balance' => '1'],
    'rows'     => [
        ['id' => 1, 'username' => 'alice', 'type' => 'deposit',  'amount' => '9007199254740992', 'description' => 'big in',  'note' => 'big in',  'date' => '2026-12-19', 'created_by' => 'alice', 'created_at' => '2026-12-19 10:00:01.000', 'deleted_at' => null],
        ['id' => 2, 'username' => 'alice', 'type' => 'withdraw', 'amount' => '9007199254740992', 'description' => 'big out', 'note' => 'big out', 'date' => '2026-12-19', 'created_by' => 'alice', 'created_at' => '2026-12-19 10:00:02.000', 'deleted_at' => null],
    ],
]);
capAssert($oversizedPairList['response']['meta']['balance_cents'] === null, 'Cancelling oversized legacy pair must return balance_cents: null');
capAssert($oversizedPairList['response']['meta']['invalid_row_count'] === 2, 'Cancelling oversized legacy pair must count both oversized rows as invalid');
$summarySql = '';
foreach ($oversizedPairList['queries'] as $q) {
    if (stripos($q['sql'], 'valid_balance_cents') !== false) {
        $summarySql = $q['sql'];
        break;
    }
}
capAssert(stripos($summarySql, 'amount <= 9007199254740991') !== false, 'Balance SQL must exclude rows > 9007199254740991 from sum');
capAssert(stripos($summarySql, 'amount > 9007199254740991') !== false, 'Balance SQL must count rows > 9007199254740991 as invalid');
capAssert(stripos($summarySql, "BINARY type = 'deposit'") !== false && stripos($summarySql, "BINARY type = 'withdraw'") !== false, 'Balance SQL must use BINARY comparisons');
capAssert(preg_match('/CAST\s*\([^)]*AS\s+SIGNED\)/i', $summarySql) !== 1, 'Balance SQL must NOT use CAST(... AS SIGNED)');

// Small integer-valued float message must NOT emit the 32-bit overflow error message
$smallFloatErr = runCapitalEndpoint([
    'endpoint' => 'create',
    'method'   => 'POST',
    'username' => 'alice',
    'body'     => ['type' => 'deposit', 'amount' => 12.0],
]);
capAssert($smallFloatErr['response']['status'] === 400, 'Float 12.0 must return 400');
capAssert(strpos($smallFloatErr['response']['message'], '32-bit') === false, 'Small float 12.0 must NOT emit 32-bit overflow message');

// 4. Direct MainCapitalRepository::getBalanceCents() throws on invalid rows or overflow
require_once __DIR__ . '/../repositories/MainCapitalRepository.php';
$makeDirectRepo = static function (array $summaryRow): MainCapitalRepository {
    $pdo = new class($summaryRow) extends PDO {
        private array $summaryRow;
        public function __construct(array $summaryRow) { $this->summaryRow = $summaryRow; }
        public function prepare(string $query, array $options = []): PDOStatement|false {
            $row = $this->summaryRow;
            return new class($row) extends PDOStatement {
                private array $row;
                public function __construct(array $row) { $this->row = $row; }
                public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool { return true; }
                public function execute(?array $params = null): bool { return true; }
                public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
                    return $this->row;
                }
            };
        }
    };
    return new MainCapitalRepository($pdo);
};

foreach ([
    'invalid rows'       => ['valid_balance_cents' => '100', 'invalid_row_count' => '1'],
    'positive overflow'  => ['valid_balance_cents' => '9007199254740992', 'invalid_row_count' => '0'],
    'negative overflow'  => ['valid_balance_cents' => '-9007199254740992', 'invalid_row_count' => '0'],
    'malformed string'   => ['valid_balance_cents' => '12.34', 'invalid_row_count' => '0'],
] as $label => $row) {
    $threw = false;
    try {
        $makeDirectRepo($row)->getBalanceCents('alice');
    } catch (RuntimeException $e) {
        $threw = true;
    }
    capAssert($threw, "getBalanceCents() must throw RuntimeException for {$label}");
}

$bothSummary = $makeDirectRepo(['valid_balance_cents' => '9007199254740992', 'invalid_row_count' => '4'])->getBalanceSummary('alice');
capAssert($bothSummary['balance_cents'] === null, 'getBalanceSummary() must return null balance_cents when both flags trigger');
capAssert($bothSummary['invalid_row_count'] === 4, 'getBalanceSummary() must preserve invalid_row_count when overflow also triggers');
capAssert($bothSummary['balance_overflow'] === true, 'getBalanceSummary() must preserve balance_overflow when invalid rows also trigger');

echo "ALL CAPITAL-HARDENING VALIDATION TESTS PASSED\n";
