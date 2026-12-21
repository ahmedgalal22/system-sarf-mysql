<?php
/**
 * Standalone synthetic-PDO regression tests for karta/api/entities/vehicle-ledger/create.php.
 * Run with: php karta/tests_v2/test_vehicle_ledger_create_validation_v2.php
 * No real MySQL database connection or customer data is used.
 */

function vlAssert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Child-process worker mode:
 * Reads a JSON test spec from STDIN, runs the real
 * karta/api/entities/vehicle-ledger/create.php (with only bootstrap/auth require_once
 * lines replaced by stubs, using the real VehicleLedgerRepository and real
 * versionTracker.php) against an in-memory PDO double, and emits the full
 * captured result JSON.
 */
if (isset($argv[1]) && $argv[1] === '--worker') {
    require_once __DIR__ . '/../repositories/VehicleLedgerRepository.php';
    require_once __DIR__ . '/../core/versionTracker.php';

    $spec = json_decode((string) file_get_contents('php://stdin'), true);
    if (!is_array($spec)) {
        fwrite(STDERR, "Invalid worker spec\n");
        exit(2);
    }

    final class SyntheticLedgerStatement extends PDOStatement {
        private SyntheticLedgerPDO $db;
        private string $sql;
        private array $rows = [];
        private int $cursor = 0;
        private int $affected = 0;

        public function __construct(SyntheticLedgerPDO $db, string $sql) {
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

    final class SyntheticLedgerPDO extends PDO {
        public array $owners;
        public array $offices;
        public array $ledgerRows = [];
        public array $bumpedVersions = [];
        public array $versionCounts = ['vehicle_ledger' => 1];
        public array $txEvents = [];
        public array $queries = [];
        public bool $inTx = false;
        private array $snapshot = [];
        private int $nextLedgerId = 1;
        private int $lastId = 0;
        private ?string $failOn;

        public function __construct(array $owners, array $offices, ?string $failOn = null) {
            $this->owners = $owners;
            $this->offices = $offices;
            $this->failOn = $failOn;
        }

        public function inTransaction(): bool {
            return $this->inTx;
        }

        public function beginTransaction(): bool {
            $this->inTx = true;
            $this->snapshot = [
                'ledgerRows'     => $this->ledgerRows,
                'bumpedVersions' => $this->bumpedVersions,
                'versionCounts'  => $this->versionCounts,
                'nextLedgerId'   => $this->nextLedgerId,
                'lastId'         => $this->lastId,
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
                $this->ledgerRows     = $this->snapshot['ledgerRows'];
                $this->bumpedVersions = $this->snapshot['bumpedVersions'];
                $this->versionCounts  = $this->snapshot['versionCounts'];
                $this->nextLedgerId   = $this->snapshot['nextLedgerId'];
                $this->lastId         = $this->snapshot['lastId'];
                $this->snapshot       = [];
            }
            $this->txEvents[] = 'ROLLBACK';
            return true;
        }

        public function lastInsertId(?string $name = null): string|false {
            return (string) $this->lastId;
        }

        public function prepare(string $query, array $options = []): PDOStatement|false {
            if (preg_match('/\bFOR\s+UPDATE\b/i', $query) === 1 && !$this->inTx) {
                throw new RuntimeException('FOR UPDATE executed outside transaction: ' . $query);
            }
            return new SyntheticLedgerStatement($this, $query);
        }

        public function runQuery(string $sql, array $params): array {
            $norm = preg_replace('/\s+/', ' ', trim($sql));
            $this->queries[] = ['sql' => $norm, 'params' => $params, 'in_tx' => $this->inTx];

            // 1. Active owner lookup FOR UPDATE
            if (stripos($norm, 'SELECT id, username, name FROM vehicle_owners WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE') === 0) {
                $id = intval($params[':id'] ?? 0);
                foreach ($this->owners as $row) {
                    if (intval($row['id']) === $id && $row['deleted_at'] === null) {
                        return [[$row], 1];
                    }
                }
                return [[], 0];
            }

            // 2. Active office lookup FOR UPDATE
            if (stripos($norm, 'SELECT id, username, name FROM offices WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE') === 0) {
                $id = intval($params[':id'] ?? 0);
                foreach ($this->offices as $row) {
                    if (intval($row['id']) === $id && $row['deleted_at'] === null) {
                        return [[$row], 1];
                    }
                }
                return [[], 0];
            }

            // 3. vehicle_ledger INSERT
            if (stripos($norm, 'INSERT INTO vehicle_ledger') === 0) {
                if ($this->failOn === 'insert') {
                    throw new PDOException('Simulated ledger insert failure');
                }
                $id = $this->nextLedgerId++;
                $this->lastId = $id;
                $this->ledgerRows[$id] = [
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
                    'amount'             => $params[':amount'] ?? null,
                    'reference_type'     => $params[':reference_type'] ?? null,
                    'reference_id'       => $params[':reference_id'] ?? null,
                    'receipt_number'     => $params[':receipt_number'] ?? null,
                    'date'               => $params[':date'] ?? null,
                    'applied_at'         => $params[':applied_at'] ?? null,
                    'note'               => $params[':note'] ?? null,
                    'is_reversed'        => $params[':is_reversed'] ?? null,
                    'reversed_at'        => null,
                    'reversed_by'        => null,
                    'created_by'         => $params[':created_by'] ?? null,
                    'updated_by'         => null,
                    'deleted_by'         => null,
                    'created_at'         => '2026-12-19 12:00:00.000',
                    'updated_at'         => '2026-12-19 12:00:00.000',
                    'deleted_at'         => null,
                ];
                return [[], 1];
            }

            // 4. vehicle_ledger SELECT by id (inside VehicleLedgerRepository::create())
            if (stripos($norm, 'SELECT * FROM vehicle_ledger WHERE id = :id AND deleted_at IS NULL LIMIT 1') === 0) {
                $id = intval($params[':id'] ?? 0);
                if (isset($this->ledgerRows[$id]) && $this->ledgerRows[$id]['deleted_at'] === null) {
                    return [[$this->ledgerRows[$id]], 1];
                }
                return [[], 0];
            }

            // 5. data_versions bump (inside real versionTracker.php::bumpVersion())
            if (stripos($norm, 'UPDATE data_versions SET version = version + 1') === 0) {
                if ($this->failOn === 'bump_version') {
                    throw new PDOException('Simulated version bump failure');
                }
                $entity = (string) ($params[':name'] ?? '');
                $this->bumpedVersions[] = $entity;
                $this->versionCounts[$entity] = ($this->versionCounts[$entity] ?? 0) + 1;
                return [[], 1];
            }

            throw new RuntimeException('Unexpected SQL in synthetic test: ' . $norm);
        }
    }

    $GLOBALS['__vl_db'] = new SyntheticLedgerPDO(
        $spec['owners'] ?? [],
        $spec['offices'] ?? [],
        $spec['fail_on'] ?? null
    );
    $GLOBALS['__vl_db_called'] = false;
    $GLOBALS['__vl_body'] = $spec['body'];
    $GLOBALS['__vl_emitted'] = false;
    $authUser = ['username' => $spec['username'] ?? 'admin'];
    $_SERVER['REQUEST_METHOD'] = $spec['method'] ?? 'POST';

    function isMethod(string $method): bool {
        return strtoupper($_SERVER['REQUEST_METHOD']) === strtoupper($method);
    }
    function requireJsonBody(): array {
        return $GLOBALS['__vl_body'];
    }
    function getDB(): PDO {
        $GLOBALS['__vl_db_called'] = true;
        return $GLOBALS['__vl_db'];
    }
    function vlEmit(array $payload): void {
        $GLOBALS['__vl_emitted'] = true;
        /** @var SyntheticLedgerPDO $db */
        $db = $GLOBALS['__vl_db'];
        echo json_encode([
            'response'        => $payload,
            'db_called'       => $GLOBALS['__vl_db_called'],
            'ledger_rows'     => array_values($db->ledgerRows),
            'bumped_versions' => $db->bumpedVersions,
            'version_counts'  => $db->versionCounts,
            'tx_events'       => $db->txEvents,
            'queries'         => $db->queries,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(0);
    }
    function jsonSuccess($data = null, string $message = 'OK', int $status = 200): void {
        vlEmit(['status' => $status, 'success' => true, 'message' => $message, 'data' => $data]);
    }
    function jsonError(string $message, int $status = 400, array $errors = []): void {
        vlEmit(['status' => $status, 'success' => false, 'message' => $message, 'errors' => $errors]);
    }
    function jsonMethodNotAllowed(string $allowed = 'POST'): void {
        vlEmit(['status' => 405, 'success' => false, 'message' => "Method not allowed. Use {$allowed}."]);
    }

    $endpointPath = __DIR__ . '/../api/entities/vehicle-ledger/create.php';
    $source = (string) file_get_contents($endpointPath);
    $source = preg_replace('/^\s*require_once\s+__DIR__\s*\.\s*[^;]+;\s*$/m', '', $source);
    $source = preg_replace('/^\s*<\?php\b/', '', $source, 1);
    eval($source);

    if (!$GLOBALS['__vl_emitted']) {
        vlEmit(['status' => 500, 'success' => false, 'message' => 'Endpoint exited without emitting response']);
    }
    exit(0);
}

// ── Test runner (parent process) ──────────────────────────────────────────────

function runLedgerCase(
    array $body,
    array $owners = [],
    array $offices = [],
    string $username = 'admin',
    ?string $failOn = null,
    string $method = 'POST'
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
        'body'     => $body,
        'owners'   => $owners,
        'offices'  => $offices,
        'username' => $username,
        'fail_on'  => $failOn,
        'method'   => $method,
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

$owners = [
    ['id' => 10, 'username' => 'admin', 'name' => 'أحمد علي', 'deleted_at' => null],
    ['id' => 11, 'username' => 'admin', 'name' => 'مالك محذوف', 'deleted_at' => '2026-12-01 10:00:00.000'],
    ['id' => 12, 'username' => 'other_user', 'name' => 'مالك مستخدم آخر', 'deleted_at' => null],
];
$offices = [
    ['id' => 20, 'username' => 'admin', 'name' => 'مكتب النور', 'deleted_at' => null],
    ['id' => 21, 'username' => 'admin', 'name' => 'مكتب محذوف', 'deleted_at' => '2026-12-01 10:00:00.000'],
    ['id' => 22, 'username' => 'other_user', 'name' => 'مكتب مستخدم آخر', 'deleted_at' => null],
];

$baseValidOwnerDeposit = static fn (array $override = []): array => array_merge([
    'client_id'      => '10',
    'client_type'    => 'owner',
    'client_name'    => 'اسم مزيف من العميل',
    'type'           => 'deposit',
    'amount'         => 150050,
    'reference_type' => 'client_balance',
    'reference_id'   => '11111111-1111-4111-8111-111111111111',
    'date'           => '2026-12-19',
    'applied_at'     => '2026-12-19T14:30:00',
    'is_reversed'    => false,
    'note'           => '  إيداع رصيد يدوي  ',
], $override);

$baseValidOfficeWithdraw = static fn (array $override = []): array => array_merge([
    'client_id'      => '20',
    'client_type'    => 'office',
    'client_name'    => 'اسم مكتب مزيف',
    'type'           => 'withdraw',
    'amount'         => 25000,
    'reference_type' => 'client_balance',
    'reference_id'   => '22222222-2222-4222-8222-222222222222',
    'date'           => '2026-12-19',
    'applied_at'     => '2026-12-19T15:00:00',
    'is_reversed'    => false,
    'note'           => 'سحب رصيد',
], $override);

$assertRejected = static function (
    array $body,
    string $label,
    int $expectedStatus = 400,
    bool $expectDbCalled = false
) use ($owners, $offices): void {
    $r = runLedgerCase($body, $owners, $offices);
    vlAssert($r['response']['status'] === $expectedStatus, "{$label}: expected HTTP {$expectedStatus}, got {$r['response']['status']} ({$r['response']['message']})");
    vlAssert($r['response']['success'] === false, "{$label}: expected success=false");
    vlAssert($r['db_called'] === $expectDbCalled, "{$label}: unexpected db_called=" . var_export($r['db_called'], true));
    vlAssert(count($r['ledger_rows']) === 0, "{$label}: must not insert ledger rows");
    vlAssert($r['bumped_versions'] === [], "{$label}: must not bump versions");
};

$uuidV4Regex = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
$passed = 0;

// ── 1. Valid requests ─────────────────────────────────────────────────────────

// 1a. Valid owner deposit (also verifies authoritative client_name, ignored username, trimmed note, applied_at, auto uuid, version bump)
$r = runLedgerCase($baseValidOwnerDeposit(['username' => 'spoofed_user']), $owners, $offices);
vlAssert($r['response']['status'] === 201 && $r['response']['success'] === true, '1a: owner deposit returns 201');
vlAssert(count($r['ledger_rows']) === 1, '1a: exactly one ledger row inserted');
$row = $r['ledger_rows'][0];
vlAssert($row['username'] === 'admin', '1a: session username overrides body username');
vlAssert($row['created_by'] === 'admin', '1a: created_by uses session username');
vlAssert($row['client_id'] === '10' && $row['client_type'] === 'owner', '1a: client identity preserved');
vlAssert($row['client_name'] === 'أحمد علي', '1a: authoritative owner name from DB used');
vlAssert($row['type'] === 'deposit' && $row['amount'] === 150050, '1a: type and integer-cent amount stored');
vlAssert($row['reference_type'] === 'client_balance', '1a: reference_type stored');
vlAssert($row['reference_id'] === '11111111-1111-4111-8111-111111111111', '1a: reference_id preserved');
vlAssert($row['date'] === '2026-12-19', '1a: date stored');
vlAssert($row['applied_at'] === '2026-12-19T14:30:00', '1a: applied_at preserved');
vlAssert($row['note'] === 'إيداع رصيد يدوي', '1a: note trimmed and preserved');
vlAssert($row['is_reversed'] === 0, '1a: is_reversed stored as 0');
vlAssert($row['effect'] === null, '1a: effect is null');
vlAssert($row['vehicle_id'] === null && $row['vehicle_plate'] === null, '1a: vehicle fields are null');
vlAssert($row['vehicle_owner_id'] === null && $row['vehicle_owner_name'] === null, '1a: vehicle_owner fields are null');
vlAssert($row['receipt_number'] === null, '1a: receipt_number is null');
vlAssert(is_string($row['uuid']) && preg_match($uuidV4Regex, $row['uuid']) === 1, '1a: omitted uuid generated as UUID v4');
vlAssert($r['bumped_versions'] === ['vehicle_ledger'], '1a: vehicle_ledger bumped exactly once');
vlAssert($r['version_counts']['vehicle_ledger'] === 2, '1a: version counter incremented from 1 to 2');
vlAssert($r['tx_events'] === ['BEGIN', 'COMMIT'], '1a: single BEGIN/COMMIT transaction');
$passed++;

// 1b. Valid owner withdrawal with positive int client_id and canonical integer-string amount
$r = runLedgerCase($baseValidOwnerDeposit([
    'client_id' => 10,
    'type'      => 'withdraw',
    'amount'    => '150050',
]), $owners, $offices);
vlAssert($r['response']['status'] === 201, '1b: owner withdraw with string amount returns 201');
vlAssert($r['ledger_rows'][0]['type'] === 'withdraw' && $r['ledger_rows'][0]['amount'] === 150050, '1b: canonical string amount stored as int cents');
vlAssert($r['ledger_rows'][0]['client_id'] === '10', '1b: int client_id stored as string');
vlAssert($r['bumped_versions'] === ['vehicle_ledger'], '1b: version bumped once');
$passed++;

// 1c. Valid office withdrawal
$r = runLedgerCase($baseValidOfficeWithdraw(), $owners, $offices);
vlAssert($r['response']['status'] === 201, '1c: office withdraw returns 201');
vlAssert($r['ledger_rows'][0]['client_type'] === 'office', '1c: office client_type stored');
vlAssert($r['ledger_rows'][0]['client_name'] === 'مكتب النور', '1c: authoritative office name from DB used');
vlAssert($r['ledger_rows'][0]['type'] === 'withdraw' && $r['ledger_rows'][0]['amount'] === 25000, '1c: office withdraw amount stored');
vlAssert($r['bumped_versions'] === ['vehicle_ledger'], '1c: office withdraw bumps vehicle_ledger once');
$passed++;

// 1d. Valid supplied UUID v4 + blank optional note normalized to null + is_reversed=0/'0'/null
$suppliedUuid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
$r = runLedgerCase($baseValidOwnerDeposit([
    'uuid'        => $suppliedUuid,
    'note'        => '   ',
    'is_reversed' => '0',
]), $owners, $offices);
vlAssert($r['response']['status'] === 201, '1d: supplied UUID v4 returns 201');
vlAssert($r['ledger_rows'][0]['uuid'] === $suppliedUuid, '1d: supplied UUID v4 preserved');
vlAssert($r['ledger_rows'][0]['note'] === null, '1d: whitespace-only note normalized to null');
vlAssert($r['ledger_rows'][0]['is_reversed'] === 0, '1d: is_reversed string 0 stored as int 0');
$passed++;

// 1e. Optional fields omitted cleanly (reference_id, applied_at, note, is_reversed, uuid) + null forged fields allowed
$r = runLedgerCase([
    'client_id'          => '10',
    'client_type'        => 'owner',
    'type'               => 'deposit',
    'amount'             => 500,
    'date'               => '2026-12-19',
    'reference_type'     => 'client_balance',
    'effect'             => null,
    'vehicle_id'         => null,
    'vehicle_plate'      => null,
    'vehicle_owner_id'   => null,
    'vehicle_owner_name' => null,
    'receipt_number'     => null,
], $owners, $offices);
vlAssert($r['response']['status'] === 201, '1e: minimal payload with null metadata fields returns 201');
vlAssert($r['ledger_rows'][0]['reference_id'] === null && $r['ledger_rows'][0]['applied_at'] === null && $r['ledger_rows'][0]['note'] === null, '1e: omitted optional fields are null');
$passed++;

// 1f. Non-POST method rejected with 405
$r = runLedgerCase($baseValidOwnerDeposit(), $owners, $offices, 'admin', null, 'GET');
vlAssert($r['response']['status'] === 405, '1f: GET method returns 405');
$passed++;

// ── 2. Invalid requests ───────────────────────────────────────────────────────

$invalidCases = [
    // client_type
    ['missing client_type', (function () use ($baseValidOwnerDeposit) { $b = $baseValidOwnerDeposit(); unset($b['client_type']); return $b; })()],
    ['empty client_type', $baseValidOwnerDeposit(['client_type' => ''])],
    ['unsupported client_type', $baseValidOwnerDeposit(['client_type' => 'broker'])],
    ['non-string client_type', $baseValidOwnerDeposit(['client_type' => 1])],

    // client_id
    ['missing client_id', (function () use ($baseValidOwnerDeposit) { $b = $baseValidOwnerDeposit(); unset($b['client_id']); return $b; })()],
    ['zero client_id', $baseValidOwnerDeposit(['client_id' => 0])],
    ['negative client_id', $baseValidOwnerDeposit(['client_id' => -5])],
    ['leading-zero string client_id', $baseValidOwnerDeposit(['client_id' => '010'])],
    ['float client_id', $baseValidOwnerDeposit(['client_id' => 10.5])],
    ['bool client_id', $baseValidOwnerDeposit(['client_id' => true])],
    ['array client_id', $baseValidOwnerDeposit(['client_id' => [10]])],
    ['non-numeric client_id', $baseValidOwnerDeposit(['client_id' => 'abc'])],

    // type
    ['missing type', (function () use ($baseValidOwnerDeposit) { $b = $baseValidOwnerDeposit(); unset($b['type']); return $b; })()],
    ['invalid type receipt_due', $baseValidOwnerDeposit(['type' => 'receipt_due'])],
    ['invalid type OFFICE_DEPOSIT', $baseValidOwnerDeposit(['type' => 'OFFICE_DEPOSIT'])],
    ['non-string type', $baseValidOwnerDeposit(['type' => ['deposit']])],

    // amount
    ['missing amount', (function () use ($baseValidOwnerDeposit) { $b = $baseValidOwnerDeposit(); unset($b['amount']); return $b; })()],
    ['zero amount', $baseValidOwnerDeposit(['amount' => 0])],
    ['zero string amount', $baseValidOwnerDeposit(['amount' => '0'])],
    ['negative amount', $baseValidOwnerDeposit(['amount' => -100])],
    ['float amount', $baseValidOwnerDeposit(['amount' => 150.5])],
    ['bool amount', $baseValidOwnerDeposit(['amount' => true])],
    ['null amount', $baseValidOwnerDeposit(['amount' => null])],
    ['array amount', $baseValidOwnerDeposit(['amount' => [100]])],
    ['leading-zero string amount', $baseValidOwnerDeposit(['amount' => '01500'])],
    ['decimal string amount', $baseValidOwnerDeposit(['amount' => '150.50'])],
    ['non-numeric amount', $baseValidOwnerDeposit(['amount' => 'abc'])],

    // date
    ['missing date', (function () use ($baseValidOwnerDeposit) { $b = $baseValidOwnerDeposit(); unset($b['date']); return $b; })()],
    ['non-string date', $baseValidOwnerDeposit(['date' => 20261219])],
    ['wrong format date', $baseValidOwnerDeposit(['date' => '19-12-2026'])],
    ['impossible calendar date Feb 30', $baseValidOwnerDeposit(['date' => '2026-02-30'])],
    ['impossible non-leap Feb 29', $baseValidOwnerDeposit(['date' => '2026-02-29'])],
    ['garbage date', $baseValidOwnerDeposit(['date' => 'not-a-date'])],

    // reference_type
    ['missing reference_type', (function () use ($baseValidOwnerDeposit) { $b = $baseValidOwnerDeposit(); unset($b['reference_type']); return $b; })()],
    ['reference_type receipt', $baseValidOwnerDeposit(['reference_type' => 'receipt'])],
    ['reference_type salfa', $baseValidOwnerDeposit(['reference_type' => 'salfa'])],
    ['reference_type owner_deduction', $baseValidOwnerDeposit(['reference_type' => 'owner_deduction'])],
    ['reference_type office_deposit', $baseValidOwnerDeposit(['reference_type' => 'office_deposit'])],

    // uuid
    ['malformed uuid string', $baseValidOwnerDeposit(['uuid' => 'not-a-uuid'])],
    ['empty uuid string', $baseValidOwnerDeposit(['uuid' => ''])],
    ['non-v4 uuid', $baseValidOwnerDeposit(['uuid' => '11111111-1111-1111-8111-111111111111'])],
    ['non-string uuid', $baseValidOwnerDeposit(['uuid' => 12345])],

    // reference_id
    ['non-string reference_id', $baseValidOwnerDeposit(['reference_id' => 12345])],
    ['oversized reference_id', $baseValidOwnerDeposit(['reference_id' => str_repeat('a', 51)])],

    // applied_at
    ['non-string applied_at', $baseValidOwnerDeposit(['applied_at' => 123456])],
    ['oversized applied_at', $baseValidOwnerDeposit(['applied_at' => str_repeat('1', 31)])],

    // note
    ['non-string note', $baseValidOwnerDeposit(['note' => ['bad']])],
    ['bool note', $baseValidOwnerDeposit(['note' => true])],

    // is_reversed
    ['is_reversed true', $baseValidOwnerDeposit(['is_reversed' => true])],
    ['is_reversed 1', $baseValidOwnerDeposit(['is_reversed' => 1])],
    ['is_reversed string 1', $baseValidOwnerDeposit(['is_reversed' => '1'])],
    ['is_reversed string true', $baseValidOwnerDeposit(['is_reversed' => 'true'])],

    // forged financial / vehicle / receipt metadata
    ['forged effect', $baseValidOwnerDeposit(['effect' => 'receipt_payout'])],
    ['forged effect salfa', $baseValidOwnerDeposit(['effect' => 'salfa'])],
    ['forged vehicle_id', $baseValidOwnerDeposit(['vehicle_id' => '5'])],
    ['forged vehicle_plate', $baseValidOwnerDeposit(['vehicle_plate' => 'ABC-123'])],
    ['forged vehicle_owner_id', $baseValidOwnerDeposit(['vehicle_owner_id' => '10'])],
    ['forged vehicle_owner_name', $baseValidOwnerDeposit(['vehicle_owner_name' => 'أحمد علي'])],
    ['forged receipt_number', $baseValidOwnerDeposit(['receipt_number' => '999'])],

    // unsupported extra fields
    ['unsupported extra field', $baseValidOwnerDeposit(['unexpected_field' => 'x'])],
];

foreach ($invalidCases as [$label, $payload]) {
    $assertRejected($payload, $label, 400, false);
    $passed++;
}

// ── 3. Ownership and active-record checks ─────────────────────────────────────

$assertRejected($baseValidOwnerDeposit(['client_id' => '999']), 'missing owner returns 404', 404, true);
$passed++;
$assertRejected($baseValidOwnerDeposit(['client_id' => '11']), 'soft-deleted owner returns 404', 404, true);
$passed++;
$assertRejected($baseValidOwnerDeposit(['client_id' => '12']), 'other user owner returns 403', 403, true);
$passed++;
$assertRejected($baseValidOfficeWithdraw(['client_id' => '999']), 'missing office returns 404', 404, true);
$passed++;
$assertRejected($baseValidOfficeWithdraw(['client_id' => '21']), 'soft-deleted office returns 404', 404, true);
$passed++;
$assertRejected($baseValidOfficeWithdraw(['client_id' => '22']), 'other user office returns 403', 403, true);
$passed++;

// ── 4. Transaction rollback & version-bump atomicity ──────────────────────────

// 4a. Failed ledger insert rolls back transaction and does not bump version
$r = runLedgerCase($baseValidOwnerDeposit(), $owners, $offices, 'admin', 'insert');
vlAssert($r['response']['status'] === 500 && $r['response']['success'] === false, '4a: insert failure returns 500');
vlAssert(count($r['ledger_rows']) === 0, '4a: no ledger row persisted after insert failure');
vlAssert($r['bumped_versions'] === [], '4a: no version bump after insert failure');
vlAssert($r['version_counts']['vehicle_ledger'] === 1, '4a: version count unchanged');
vlAssert($r['tx_events'] === ['BEGIN', 'ROLLBACK'], '4a: transaction rolled back');
$passed++;

// 4b. Failed version bump rolls back the inserted ledger row atomically
$r = runLedgerCase($baseValidOwnerDeposit(), $owners, $offices, 'admin', 'bump_version');
vlAssert($r['response']['status'] === 500 && $r['response']['success'] === false, '4b: bump failure returns 500');
vlAssert(count($r['ledger_rows']) === 0, '4b: inserted ledger row rolled back when bumpVersion throws');
vlAssert($r['bumped_versions'] === [], '4b: no committed version bump');
vlAssert($r['version_counts']['vehicle_ledger'] === 1, '4b: version count unchanged');
vlAssert($r['tx_events'] === ['BEGIN', 'ROLLBACK'], '4b: transaction rolled back');
$passed++;

echo "PASS: {$passed} test groups passed\n";
