<?php
/**
 * Standalone synthetic-PDO regression tests for Capital update endpoint:
 *   - karta/api/entities/capital/update.php
 *   - karta/repositories/MainCapitalRepository.php (validateUpdatePayload + update)
 *
 * Run with: php karta/tests_v2/test_capital_update_validation_v2.php
 * No real MySQL database connection or customer data is used.
 */

function capuAssert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

const CAPU_NOW = '2026-12-19 12:10:00.000';

/**
 * Child-process worker mode:
 * Reads a JSON test spec from STDIN, runs the real Capital update endpoint
 * (with only its require_once lines replaced by synthetic stubs and the real
 * MainCapitalRepository) against an in-memory PDO double, and emits the full
 * captured result JSON on shutdown.
 */
if (isset($argv[1]) && $argv[1] === '--worker') {
    require_once __DIR__ . '/../repositories/MainCapitalRepository.php';

    $spec = json_decode((string) file_get_contents('php://stdin'), true);
    if (!is_array($spec)) {
        fwrite(STDERR, "Invalid worker spec\n");
        exit(2);
    }

    final class SyntheticCapitalUpdateStatement extends PDOStatement {
        private SyntheticCapitalUpdatePDO $db;
        private string $sql;
        private array $params = [];
        private array $rows = [];
        private int $cursor = 0;
        private int $affected = 0;

        public function __construct(SyntheticCapitalUpdatePDO $db, string $sql) {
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

    final class SyntheticCapitalUpdatePDO extends PDO {
        public array $rows;
        public array $bumpedVersions = [];
        public array $queries = [];
        public ?string $failMode;

        public function __construct(array $rows = [], ?string $failMode = null) {
            $this->rows = $rows;
            $this->failMode = $failMode;
        }

        public function prepare(string $query, array $options = []): PDOStatement|false {
            return new SyntheticCapitalUpdateStatement($this, $query);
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

            if ($this->failMode === 'pdo') {
                $e = new PDOException('SQLSTATE[HY000]: General error: synthetic DB failure', 0);
                $e->errorInfo = ['HY000', 2006, 'Server has gone away'];
                throw $e;
            }
            if ($this->failMode === 'throwable') {
                throw new RuntimeException('Synthetic unexpected failure');
            }

            // 1. Edit UPDATE (single atomic statement)
            if (stripos($norm, 'UPDATE main_capital_treasury SET amount') === 0) {
                $id = (int) ($params[':id'] ?? 0);
                $u = (string) ($params[':u'] ?? '');
                foreach ($this->rows as &$r) {
                    if ((int) ($r['id'] ?? 0) !== $id || ($r['username'] ?? null) !== $u || ($r['deleted_at'] ?? null) !== null) {
                        continue;
                    }
                    if ($this->failMode === 'concurrent_delete') {
                        // Simulate a racing soft-delete landing before the UPDATE.
                        $r['deleted_at'] = CAPU_NOW;
                        $r['deleted_by'] = $u;
                        return [[], 0];
                    }
                    $changed = ($r['amount'] ?? null) !== ($params[':amount'] ?? null)
                        || (($r['description'] ?? null) !== null ? $r['description'] : null) !== (($params[':description'] ?? null) !== null ? $params[':description'] : null)
                        || (($r['date'] ?? null) !== null ? $r['date'] : null) !== (($params[':date'] ?? null) !== null ? $params[':date'] : null)
                        || (($r['updated_at'] ?? null) !== CAPU_NOW);
                    $r['amount'] = $params[':amount'] ?? null;
                    $r['description'] = $params[':description'] ?? null;
                    $r['note'] = $params[':description'] ?? null;
                    $r['date'] = $params[':date'] ?? null;
                    $r['updated_by'] = $params[':updated_by'] ?? null;
                    $r['updated_at'] = CAPU_NOW;
                    return [[], $changed ? 1 : 0];
                }
                unset($r);
                return [[], 0];
            }

            // 2. SELECT by id (getById — active rows only)
            if (stripos($norm, 'SELECT *, description AS note FROM main_capital_treasury WHERE id = :id') === 0) {
                $id = (int) ($params[':id'] ?? 0);
                foreach ($this->rows as $r) {
                    if ((int) ($r['id'] ?? 0) === $id && ($r['deleted_at'] ?? null) === null) {
                        return [[$r], 1];
                    }
                }
                return [[], 0];
            }

            throw new RuntimeException('Unexpected SQL in synthetic Capital update test: ' . $norm);
        }
    }

    $GLOBALS['__capu_db'] = new SyntheticCapitalUpdatePDO(
        $spec['rows'] ?? [],
        $spec['fail_mode'] ?? null
    );
    $GLOBALS['__capu_db_called'] = false;
    $GLOBALS['__capu_body'] = $spec['body'] ?? [];
    $GLOBALS['__capu_emitted'] = false;
    $authUser = ['username' => $spec['username'] ?? 'alice'];
    $_SERVER['REQUEST_METHOD'] = $spec['method'] ?? 'PUT';
    $_GET = $spec['get'] ?? [];

    function isMethod(string $method): bool {
        return strtoupper($method) === strtoupper($_SERVER['REQUEST_METHOD']);
    }
    function requireJsonBody(): array {
        return $GLOBALS['__capu_body'];
    }
    function getDB(): PDO {
        $GLOBALS['__capu_db_called'] = true;
        return $GLOBALS['__capu_db'];
    }
    function bumpVersion(PDO $db, string $entity): void {
        /** @var SyntheticCapitalUpdatePDO $db */
        $db->bumpedVersions[] = $entity;
    }
    function capuEmit(array $payload): void {
        $GLOBALS['__capu_emitted'] = true;
        /** @var SyntheticCapitalUpdatePDO $db */
        $db = $GLOBALS['__capu_db'];
        echo json_encode([
            'response'        => $payload,
            'db_called'       => $GLOBALS['__capu_db_called'],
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
        capuEmit($out);
    }
    function jsonError(string $message, int $status = 400, array $errors = []): void {
        capuEmit(['status' => $status, 'success' => false, 'message' => $message, 'errors' => $errors]);
    }
    function jsonMethodNotAllowed(string $allowed = 'POST'): void {
        capuEmit(['status' => 405, 'success' => false, 'message' => "Method not allowed. Use {$allowed}."]);
    }

    $source = (string) file_get_contents(__DIR__ . '/../api/entities/capital/update.php');
    $source = preg_replace('/^\s*require_once\s+__DIR__\s*\.\s*[^;]+;\s*$/m', '', $source);
    $source = preg_replace('/^\s*<\?php\b/', '', $source, 1);
    eval($source);

    if (!$GLOBALS['__capu_emitted']) {
        capuEmit(['status' => 500, 'success' => false, 'message' => 'Endpoint exited without emitting response']);
    }
    exit(0);
}

// ── Test runner (parent process) ──────────────────────────────────────────────

require_once __DIR__ . '/../repositories/MainCapitalRepository.php';

function runCapitalUpdateEndpoint(array $spec): array {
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

function capuRow(array $overrides = []): array {
    return array_merge([
        'id'          => 7,
        'uuid'        => '11111111-2222-4333-8444-555555555555',
        'username'    => 'alice',
        'type'        => 'deposit',
        'amount'      => 12550,
        'description' => 'إيداع أصلي',
        'note'        => 'إيداع أصلي',
        'date'        => '2026-12-18',
        'created_by'  => 'alice',
        'updated_by'  => null,
        'deleted_by'  => null,
        'created_at'  => '2026-12-18 10:00:00.000',
        'updated_at'  => '2026-12-18 10:00:00.000',
        'deleted_at'  => null,
    ], $overrides);
}

function capuSpec(array $body, array $rows, string $username = 'alice', array $extra = []): array {
    return array_merge([
        'method'   => 'PUT',
        'username' => $username,
        'rows'     => $rows,
        'body'     => $body,
    ], $extra);
}

function capuAssertRowUnchanged(array $result, array $original, string $label): void {
    capuAssert(count($result['rows']) === 1, $label . ': must keep exactly one row');
    foreach (['id', 'uuid', 'username', 'type', 'amount', 'description', 'date', 'created_by', 'created_at', 'deleted_at'] as $field) {
        capuAssert(($result['rows'][0][$field] ?? null) === ($original[$field] ?? null), $label . ": field {$field} must be unchanged");
    }
    capuAssert($result['bumped_versions'] === [], $label . ': must not bump version');
}

// ── Direct validator tests ────────────────────────────────────────────────────

capuAssert(
    MainCapitalRepository::validateUpdatePayload(['amount' => 1, 'date' => '2024-02-29', 'description' => '']) === ['amount' => 1, 'description' => '', 'date' => '2024-02-29'],
    'Validator must accept minimum amount, leap date and empty description'
);
capuAssert(
    MainCapitalRepository::validateUpdatePayload(['amount' => 100, 'date' => '2026-12-19', 'note' => 'via note'])['description'] === 'via note',
    'Validator must accept note alias for description'
);
foreach ([
    'float amount'      => ['amount' => 12.0, 'date' => '2026-12-19'],
    'string amount'     => ['amount' => '100', 'date' => '2026-12-19'],
    'null amount'       => ['amount' => null, 'date' => '2026-12-19'],
    'missing amount'    => ['date' => '2026-12-19'],
    'zero amount'       => ['amount' => 0, 'date' => '2026-12-19'],
    'negative amount'   => ['amount' => -1, 'date' => '2026-12-19'],
    'missing date'      => ['amount' => 100],
    'null date'         => ['amount' => 100, 'date' => null],
    'impossible date'   => ['amount' => 100, 'date' => '2026-02-30'],
    'non-string desc'   => ['amount' => 100, 'date' => '2026-12-19', 'description' => ['x']],
] as $label => $payload) {
    $threw = false;
    try {
        MainCapitalRepository::validateUpdatePayload($payload);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    capuAssert($threw, "Validator must reject {$label}");
}

// ── Endpoint: valid update ────────────────────────────────────────────────────

$original = capuRow();
$valid = runCapitalUpdateEndpoint(capuSpec(
    ['id' => 7, 'amount' => 20000, 'date' => '2026-12-19', 'description' => 'بيان معدّل'],
    [$original]
));
capuAssert($valid['response']['status'] === 200, 'Valid update must return 200');
capuAssert($valid['response']['success'] === true, 'Valid update must succeed');
$row = $valid['rows'][0];
capuAssert($row['id'] === 7 && $row['uuid'] === $original['uuid'] && $row['username'] === 'alice', 'Update must preserve id/uuid/username');
capuAssert($row['type'] === 'deposit', 'Update must preserve movement type');
capuAssert($row['amount'] === 20000 && $row['date'] === '2026-12-19' && $row['description'] === 'بيان معدّل', 'Update must persist amount/date/description');
capuAssert($row['created_by'] === 'alice' && $row['created_at'] === $original['created_at'], 'Update must preserve creation metadata');
capuAssert($row['updated_by'] === 'alice' && $row['updated_at'] === CAPU_NOW, 'Update must set updated_by/updated_at');
capuAssert($row['deleted_at'] === null && $row['deleted_by'] === null, 'Update must preserve deletion metadata (still active)');
capuAssert($valid['bumped_versions'] === ['main_capital'], 'Successful update must bump main_capital version');
capuAssert(count($valid['rows']) === 1, 'Update must not create a replacement row');
foreach ($valid['queries'] as $q) {
    capuAssert(stripos($q['sql'], 'INSERT') !== 0, 'Update must never INSERT');
}

// Minimum and maximum safe amounts
$min = runCapitalUpdateEndpoint(capuSpec(['id' => 7, 'amount' => 1, 'date' => '2026-12-19', 'description' => 'x'], [capuRow()]));
capuAssert($min['response']['status'] === 200 && $min['rows'][0]['amount'] === 1, 'Minimum amount 1 cent must succeed');
if (PHP_INT_SIZE >= 8) {
    $max = runCapitalUpdateEndpoint(capuSpec(['id' => 7, 'amount' => 9007199254740991, 'date' => '2026-12-19', 'description' => 'x'], [capuRow()]));
    capuAssert($max['response']['status'] === 200 && $max['rows'][0]['amount'] === 9007199254740991, 'Exact MAX_SAFE_INTEGER amount must succeed');

    $overMax = runCapitalUpdateEndpoint(capuSpec(['id' => 7, 'amount' => 9007199254740992, 'date' => '2026-12-19'], [capuRow()]));
    capuAssert($overMax['response']['status'] === 400, 'Amount above MAX_SAFE_INTEGER must return 400');
    capuAssertRowUnchanged($overMax, capuRow(), 'Over-max amount');
}

// Unchanged-value update must succeed (rowCount() === 0 path)
$unchangedRow = capuRow(['updated_at' => CAPU_NOW]);
$unchanged = runCapitalUpdateEndpoint(capuSpec(
    ['id' => 7, 'amount' => 12550, 'date' => '2026-12-18', 'description' => 'إيداع أصلي'],
    [$unchangedRow]
));
capuAssert($unchanged['response']['status'] === 200, 'Unchanged-value update must succeed with 200');
capuAssert($unchanged['rows'][0]['amount'] === 12550 && $unchanged['rows'][0]['updated_at'] === CAPU_NOW, 'Unchanged update must keep values');
capuAssert($unchanged['bumped_versions'] === ['main_capital'], 'Unchanged successful update must bump version');

// Empty / null / missing description and note alias
$emptyDesc = runCapitalUpdateEndpoint(capuSpec(['id' => 7, 'amount' => 100, 'date' => '2026-12-19', 'description' => ''], [capuRow()]));
capuAssert($emptyDesc['response']['status'] === 200 && $emptyDesc['rows'][0]['description'] === '', 'Cleared description must be stored as empty string');

$nullDesc = runCapitalUpdateEndpoint(capuSpec(['id' => 7, 'amount' => 100, 'date' => '2026-12-19', 'description' => null], [capuRow()]));
capuAssert($nullDesc['response']['status'] === 200 && $nullDesc['rows'][0]['description'] === null, 'Null description must be stored as NULL');

$noteAlias = runCapitalUpdateEndpoint(capuSpec(['id' => 7, 'amount' => 100, 'date' => '2026-12-19', 'note' => 'عبر note'], [capuRow()]));
capuAssert($noteAlias['response']['status'] === 200 && $noteAlias['rows'][0]['description'] === 'عبر note', 'Note alias must persist as description');

// Canonical string ID accepted (delete.php parity)
$strId = runCapitalUpdateEndpoint(capuSpec(['id' => '7', 'amount' => 100, 'date' => '2026-12-19'], [capuRow()]));
capuAssert($strId['response']['status'] === 200, 'Canonical string ID must be accepted');

// ── Endpoint: invalid amounts / dates / descriptions → 400, row untouched ────

$invalidBodies = [
    'zero amount'        => ['id' => 7, 'amount' => 0, 'date' => '2026-12-19'],
    'negative amount'    => ['id' => 7, 'amount' => -50, 'date' => '2026-12-19'],
    'float amount 12.0'  => ['id' => 7, 'amount' => 12.0, 'date' => '2026-12-19'],
    'float amount 12.5'  => ['id' => 7, 'amount' => 12.5, 'date' => '2026-12-19'],
    'string amount'      => ['id' => 7, 'amount' => '100', 'date' => '2026-12-19'],
    'bool amount'        => ['id' => 7, 'amount' => true, 'date' => '2026-12-19'],
    'null amount'        => ['id' => 7, 'amount' => null, 'date' => '2026-12-19'],
    'missing amount'     => ['id' => 7, 'date' => '2026-12-19'],
    'missing date'       => ['id' => 7, 'amount' => 100],
    'null date'          => ['id' => 7, 'amount' => 100, 'date' => null],
    'empty date'         => ['id' => 7, 'amount' => 100, 'date' => ''],
    'impossible date'    => ['id' => 7, 'amount' => 100, 'date' => '2026-02-30'],
    'bad month date'     => ['id' => 7, 'amount' => 100, 'date' => '2026-13-01'],
    'reordered date'     => ['id' => 7, 'amount' => 100, 'date' => '19-12-2026'],
    'int date'           => ['id' => 7, 'amount' => 100, 'date' => 20261219],
    'array description'  => ['id' => 7, 'amount' => 100, 'date' => '2026-12-19', 'description' => ['x']],
    'int description'    => ['id' => 7, 'amount' => 100, 'date' => '2026-12-19', 'description' => 5],
    'array note'         => ['id' => 7, 'amount' => 100, 'date' => '2026-12-19', 'note' => ['x']],
];
foreach ($invalidBodies as $label => $body) {
    $res = runCapitalUpdateEndpoint(capuSpec($body, [capuRow()]));
    capuAssert($res['response']['status'] === 400, "{$label} must return 400");
    capuAssert($res['response']['success'] === false, "{$label} must fail");
    capuAssertRowUnchanged($res, capuRow(), $label);
}

// ── Endpoint: forbidden keys → 400, row untouched ─────────────────────────────

foreach ([
    'type'        => 'withdraw',
    'uuid'        => '22222222-3333-4444-8555-666666666666',
    'username'    => 'mallory',
    'created_by'  => 'mallory',
    'created_at'  => '2020-01-01 00:00:00.000',
    'updated_by'  => 'mallory',
    'updated_at'  => '2020-01-01 00:00:00.000',
    'deleted_by'  => 'mallory',
    'deleted_at'  => '2020-01-01 00:00:00.000',
    'anything'    => 'else',
] as $forbiddenKey => $forbiddenValue) {
    $body = ['id' => 7, 'amount' => 100, 'date' => '2026-12-19'];
    $body[$forbiddenKey] = $forbiddenValue;
    $res = runCapitalUpdateEndpoint(capuSpec($body, [capuRow()]));
    capuAssert($res['response']['status'] === 400, "Forbidden key {$forbiddenKey} must return 400");
    capuAssertRowUnchanged($res, capuRow(), "Forbidden key {$forbiddenKey}");
}

// ── Endpoint: strict ID validation → 400 ──────────────────────────────────────

foreach ([
    'missing id'        => ['amount' => 100, 'date' => '2026-12-19'],
    'zero id'           => ['id' => 0, 'amount' => 100, 'date' => '2026-12-19'],
    'negative id'       => ['id' => -7, 'amount' => 100, 'date' => '2026-12-19'],
    'float id'          => ['id' => 7.5, 'amount' => 100, 'date' => '2026-12-19'],
    'leading zero id'   => ['id' => '07', 'amount' => 100, 'date' => '2026-12-19'],
    'scientific id'     => ['id' => '1e3', 'amount' => 100, 'date' => '2026-12-19'],
    'alpha id'          => ['id' => 'abc', 'amount' => 100, 'date' => '2026-12-19'],
    'padded id'         => ['id' => ' 7', 'amount' => 100, 'date' => '2026-12-19'],
    'bool id'           => ['id' => true, 'amount' => 100, 'date' => '2026-12-19'],
    'null id'           => ['id' => null, 'amount' => 100, 'date' => '2026-12-19'],
] as $label => $body) {
    $res = runCapitalUpdateEndpoint(capuSpec($body, [capuRow()]));
    capuAssert($res['response']['status'] === 400, "{$label} must return 400");
    capuAssertRowUnchanged($res, capuRow(), $label);
}
if (PHP_INT_SIZE >= 8) {
    $bigId = runCapitalUpdateEndpoint(capuSpec(['id' => 4294967296, 'amount' => 100, 'date' => '2026-12-19'], [capuRow()]));
    capuAssert($bigId['response']['status'] === 400, 'ID above INT UNSIGNED max must return 400');
    capuAssertRowUnchanged($bigId, capuRow(), 'Oversized ID');
}

// ── Endpoint: missing / deleted / other-user rows ─────────────────────────────

$missing = runCapitalUpdateEndpoint(capuSpec(['id' => 999, 'amount' => 100, 'date' => '2026-12-19'], [capuRow()]));
capuAssert($missing['response']['status'] === 404, 'Missing row must return 404');
capuAssert($missing['bumped_versions'] === [], 'Missing row must not bump version');

$deletedRow = capuRow(['deleted_at' => '2026-12-19 11:00:00.000', 'deleted_by' => 'alice']);
$deleted = runCapitalUpdateEndpoint(capuSpec(['id' => 7, 'amount' => 100, 'date' => '2026-12-19'], [$deletedRow]));
capuAssert($deleted['response']['status'] === 404, 'Soft-deleted row must return 404');
capuAssert($deleted['rows'][0]['deleted_at'] === '2026-12-19 11:00:00.000' && $deleted['rows'][0]['amount'] === 12550, 'Deleted row must stay deleted and unchanged');
capuAssert($deleted['bumped_versions'] === [], 'Deleted row update must not bump version');

$otherUser = runCapitalUpdateEndpoint(capuSpec(['id' => 7, 'amount' => 100, 'date' => '2026-12-19'], [capuRow()], 'bob'));
capuAssert($otherUser['response']['status'] === 403, "Another user's row must return 403");
capuAssertRowUnchanged($otherUser, capuRow(), 'Other-user update');

$caseVariant = runCapitalUpdateEndpoint(capuSpec(['id' => 7, 'amount' => 100, 'date' => '2026-12-19'], [capuRow()], 'Alice'));
capuAssert($caseVariant['response']['status'] === 403, 'Case-variant username must return 403 (strict ownership)');
capuAssertRowUnchanged($caseVariant, capuRow(), 'Case-variant update');

// Concurrent deletion between pre-check and UPDATE → 404, no resurrection
$concurrent = runCapitalUpdateEndpoint(capuSpec(
    ['id' => 7, 'amount' => 777, 'date' => '2026-12-19', 'description' => 'racer'],
    [capuRow()],
    'alice',
    ['fail_mode' => 'concurrent_delete']
));
capuAssert($concurrent['response']['status'] === 404, 'Concurrently deleted row must return 404');
capuAssert($concurrent['rows'][0]['amount'] === 12550, 'Concurrently deleted row must not be updated/resurrected');
capuAssert($concurrent['rows'][0]['deleted_at'] === CAPU_NOW, 'Racing soft-delete must remain in effect');
capuAssert($concurrent['bumped_versions'] === [], 'Concurrent-delete update must not bump version');

// ── Endpoint: method / body shape / generic failures ──────────────────────────

foreach (['POST', 'GET', 'DELETE'] as $method) {
    $res = runCapitalUpdateEndpoint(capuSpec(['id' => 7, 'amount' => 100, 'date' => '2026-12-19'], [capuRow()], 'alice', ['method' => $method]));
    capuAssert($res['response']['status'] === 405, "{$method} must return 405");
    capuAssertRowUnchanged($res, capuRow(), "{$method} request");
}

$emptyBody = runCapitalUpdateEndpoint(capuSpec([], [capuRow()]));
capuAssert($emptyBody['response']['status'] === 400, 'Empty body must return 400');

$listBody = runCapitalUpdateEndpoint(capuSpec([['id' => 7, 'amount' => 100]], [capuRow()]));
capuAssert($listBody['response']['status'] === 400, 'List JSON body must return 400');

foreach (['pdo', 'throwable'] as $failMode) {
    $res = runCapitalUpdateEndpoint(capuSpec(
        ['id' => 7, 'amount' => 100, 'date' => '2026-12-19'],
        [capuRow()],
        'alice',
        ['fail_mode' => $failMode]
    ));
    capuAssert($res['response']['status'] === 500, "DB failure mode {$failMode} must return generic 500");
    capuAssert(($res['response']['message'] ?? '') === 'خطأ في الخادم', "DB failure mode {$failMode} must not leak internal details");
    capuAssert($res['bumped_versions'] === [], "DB failure mode {$failMode} must not bump version");
}

echo "All Capital update validation tests passed\n";
