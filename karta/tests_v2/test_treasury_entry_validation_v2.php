<?php
/**
 * Standalone synthetic-PDO regression tests for generic treasury-entry.php validation.
 * Run with: php karta/tests_v2/test_treasury_entry_validation_v2.php
 * No real MySQL database connection or customer data is used.
 */

function teAssert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Child-process worker mode:
 * Reads a JSON test spec from STDIN, runs the real karta/api/financial/treasury-entry.php
 * (with only its bootstrap/auth/repository require_once lines replaced by synthetic stubs
 * and real repository classes) against an in-memory PDO double, and emits the full
 * captured result JSON on shutdown.
 */
if (isset($argv[1]) && $argv[1] === '--worker') {
    require_once __DIR__ . '/../repositories/TreasuryRepository2.php';
    require_once __DIR__ . '/../repositories/VehicleLedgerRepository.php';
    require_once __DIR__ . '/../repositories/ReceiptRepository.php';

    $spec = json_decode((string) file_get_contents('php://stdin'), true);
    if (!is_array($spec)) {
        fwrite(STDERR, "Invalid worker spec\n");
        exit(2);
    }

    final class SyntheticTreasuryStatement extends PDOStatement {
        private SyntheticTreasuryPDO $db;
        private string $sql;
        private array $rows = [];
        private int $cursor = 0;
        private int $affected = 0;

        public function __construct(SyntheticTreasuryPDO $db, string $sql) {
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

    final class SyntheticTreasuryPDO extends PDO {
        public array $owners;
        public array $receipts;
        public array $treasuryRows = [];
        public array $ledgerRows = [];
        public array $bumpedVersions = [];
        public array $txEvents = [];
        public array $queries = [];
        public bool $inTx = false;
        private int $nextTreasuryId = 1;
        private int $nextLedgerId = 1;
        private int $lastId = 0;

        public function __construct(array $owners, array $receipts) {
            $this->owners = $owners;
            $this->receipts = $receipts;
        }

        public function inTransaction(): bool {
            return $this->inTx;
        }

        public function beginTransaction(): bool {
            $this->inTx = true;
            $this->txEvents[] = 'BEGIN';
            return true;
        }

        public function commit(): bool {
            $this->inTx = false;
            $this->txEvents[] = 'COMMIT';
            return true;
        }

        public function rollBack(): bool {
            $this->inTx = false;
            $this->txEvents[] = 'ROLLBACK';
            $this->treasuryRows = [];
            $this->ledgerRows = [];
            $this->bumpedVersions = [];
            return true;
        }

        public function lastInsertId(?string $name = null): string|false {
            return (string) $this->lastId;
        }

        public function prepare(string $query, array $options = []): PDOStatement|false {
            if (preg_match('/\bFOR\s+UPDATE\b/i', $query) === 1 && !$this->inTx) {
                throw new RuntimeException('FOR UPDATE outside active transaction: ' . $query);
            }
            return new SyntheticTreasuryStatement($this, $query);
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

            // 1. vehicle_owners lookup (with FOR UPDATE)
            if (stripos($norm, 'FROM vehicle_owners') !== false) {
                $id = intval($params[':id'] ?? 0);
                $u = (string) ($params[':u'] ?? '');
                foreach ($this->owners as $owner) {
                    if (intval($owner['id']) === $id && $owner['username'] === $u && $owner['deleted_at'] === null) {
                        return [[$owner], 1];
                    }
                }
                return [[], 0];
            }

            // 2. treasury INSERT
            if (stripos($norm, 'INSERT INTO treasury') === 0) {
                $id = $this->nextTreasuryId++;
                $row = [
                    'id'             => $id,
                    'uuid'           => $params[':uuid'] ?? null,
                    'username'       => $params[':username'] ?? null,
                    'type'           => $params[':type'] ?? null,
                    'effect'         => $params[':effect'] ?? null,
                    'account_type'   => $params[':account_type'] ?? null,
                    'entry_type'     => $params[':entry_type'] ?? null,
                    'amount'         => $params[':amount'] ?? null,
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
                    'is_reversed'    => $params[':is_reversed'] ?? null,
                    'created_by'     => $params[':created_by'] ?? null,
                    'deleted_at'     => null,
                ];
                $this->treasuryRows[$id] = $row;
                $this->lastId = $id;
                return [[], 1];
            }

            // 3. treasury SELECT by id
            if (stripos($norm, 'SELECT * FROM treasury WHERE id = :id') === 0) {
                $id = intval($params[':id'] ?? 0);
                if (isset($this->treasuryRows[$id]) && $this->treasuryRows[$id]['deleted_at'] === null) {
                    return [[$this->treasuryRows[$id]], 1];
                }
                return [[], 0];
            }

            // 4. treasury UPDATE
            if (stripos($norm, 'UPDATE treasury SET') === 0) {
                $id = intval($params[':id'] ?? 0);
                if (!isset($this->treasuryRows[$id])) {
                    return [[], 0];
                }
                foreach ($params as $k => $v) {
                    if ($k === ':id') continue;
                    $col = ltrim($k, ':');
                    $this->treasuryRows[$id][$col] = $v;
                }
                return [[], 1];
            }

            // 5. vehicle_ledger INSERT
            if (stripos($norm, 'INSERT INTO vehicle_ledger') === 0) {
                $id = $this->nextLedgerId++;
                $row = [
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
                    'created_by'         => $params[':created_by'] ?? null,
                    'deleted_at'         => null,
                ];
                $this->ledgerRows[$id] = $row;
                $this->lastId = $id;
                return [[], 1];
            }

            // 6. vehicle_ledger SELECT by id
            if (stripos($norm, 'SELECT * FROM vehicle_ledger WHERE id = :id') === 0) {
                $id = intval($params[':id'] ?? 0);
                if (isset($this->ledgerRows[$id]) && $this->ledgerRows[$id]['deleted_at'] === null) {
                    return [[$this->ledgerRows[$id]], 1];
                }
                return [[], 0];
            }

            // 7. receipts findAll (salfa advance allocation)
            if (stripos($norm, 'SELECT * FROM receipts WHERE username = :username') === 0) {
                $u = (string) ($params[':username'] ?? '');
                $cid = isset($params[':client_id']) ? strval($params[':client_id']) : null;
                $ps = $params[':payment_status'] ?? null;
                $matched = [];
                foreach ($this->receipts as $r) {
                    if ($r['username'] !== $u || $r['deleted_at'] !== null) continue;
                    if ($cid !== null && strval($r['client_id']) !== $cid) continue;
                    if ($ps !== null && ($r['payment_status'] ?? 'unpaid') !== $ps) continue;
                    $matched[] = $r;
                }
                usort($matched, static function (array $a, array $b): int {
                    $c = strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
                    return $c !== 0 ? $c : (intval($b['id']) <=> intval($a['id']));
                });
                return [$matched, count($matched)];
            }

            // 8. receipts SELECT by id (updateReceipt lock / reload)
            if (stripos($norm, 'SELECT * FROM receipts WHERE id = :id') === 0) {
                $id = intval($params[':id'] ?? 0);
                foreach ($this->receipts as $r) {
                    if (intval($r['id']) === $id && $r['deleted_at'] === null) {
                        return [[$r], 1];
                    }
                }
                return [[], 0];
            }

            // 9. receipts UPDATE
            if (stripos($norm, 'UPDATE receipts SET') === 0) {
                $id = intval($params[':id'] ?? 0);
                foreach ($this->receipts as &$r) {
                    if (intval($r['id']) === $id) {
                        foreach ($params as $k => $v) {
                            if ($k === ':id') continue;
                            $r[ltrim($k, ':')] = $v;
                        }
                        return [[], 1];
                    }
                }
                return [[], 0];
            }

            // 10. data_versions bump
            if (stripos($norm, 'UPDATE data_versions') === 0) {
                $this->bumpedVersions[] = $params[':name'] ?? null;
                return [[], 1];
            }

            throw new RuntimeException('Unexpected SQL in synthetic test: ' . $norm);
        }
    }

    $GLOBALS['__te_db'] = new SyntheticTreasuryPDO($spec['owners'] ?? [], $spec['receipts'] ?? []);
    $GLOBALS['__te_db_called'] = false;
    $GLOBALS['__te_body'] = $spec['body'];
    $GLOBALS['__te_emitted'] = false;
    $authUser = ['username' => $spec['username'] ?? 'admin'];
    $_SERVER['REQUEST_METHOD'] = 'POST';

    function isMethod(string $method): bool {
        return strtoupper($method) === 'POST';
    }
    function requireJsonBody(): array {
        return $GLOBALS['__te_body'];
    }
    function getDB(): PDO {
        $GLOBALS['__te_db_called'] = true;
        return $GLOBALS['__te_db'];
    }
    function nowEgypt(): string {
        return '2026-12-19 12:00:00';
    }
    function bumpVersions(PDO $db, array $entities): void {
        foreach ($entities as $entity) {
            $stmt = $db->prepare('UPDATE data_versions SET version = version + 1, updated_at = NOW() WHERE entity_name = :name');
            $stmt->execute([':name' => $entity]);
        }
    }
    function teEmit(array $payload): void {
        $GLOBALS['__te_emitted'] = true;
        /** @var SyntheticTreasuryPDO $db */
        $db = $GLOBALS['__te_db'];
        echo json_encode([
            'response'        => $payload,
            'db_called'       => $GLOBALS['__te_db_called'],
            'treasury_rows'   => array_values($db->treasuryRows),
            'ledger_rows'     => array_values($db->ledgerRows),
            'receipts'        => array_values($db->receipts),
            'bumped_versions' => $db->bumpedVersions,
            'tx_events'       => $db->txEvents,
            'queries'         => $db->queries,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(0);
    }
    function jsonSuccess($data = null, string $message = 'OK', int $status = 200): void {
        teEmit(['status' => $status, 'success' => true, 'message' => $message, 'data' => $data]);
    }
    function jsonError(string $message, int $status = 400, array $errors = []): void {
        teEmit(['status' => $status, 'success' => false, 'message' => $message, 'errors' => $errors]);
    }
    function jsonMethodNotAllowed(string $allowed = 'POST'): void {
        teEmit(['status' => 405, 'success' => false, 'message' => "Method not allowed. Use {$allowed}."]);
    }

    $endpointPath = __DIR__ . '/../api/financial/treasury-entry.php';
    $source = (string) file_get_contents($endpointPath);
    $source = preg_replace('/^\s*require_once\s+__DIR__\s*\.\s*[^;]+;\s*$/m', '', $source);
    $source = preg_replace('/^\s*<\?php\b/', '', $source, 1);
    eval($source);

    if (!$GLOBALS['__te_emitted']) {
        teEmit(['status' => 500, 'success' => false, 'message' => 'Endpoint exited without emitting response']);
    }
    exit(0);
}

// ── Test runner (parent process) ──────────────────────────────────────────────

function runEntryCase(array $body, array $owners = [], array $receipts = [], string $username = 'admin'): array {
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
        'receipts' => $receipts,
        'username' => $username,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    if ($exitCode !== 0) {
        throw new RuntimeException("Worker failed (exit {$exitCode}): {$stderr} | {$stdout}");
    }
    $decoded = json_decode($stdout, true);
    if (!is_array($decoded)) {
        throw new RuntimeException("Invalid worker JSON: {$stdout} | stderr: {$stderr}");
    }
    return $decoded;
}

$defaultOwners = [
    ['id' => 7, 'username' => 'admin', 'name' => 'أحمد علي', 'deleted_at' => null],
    ['id' => 8, 'username' => 'admin', 'name' => 'مالك محذوف', 'deleted_at' => '2026-01-01 00:00:00'],
    ['id' => 9, 'username' => 'other-user', 'name' => 'مالك آخر', 'deleted_at' => null],
];

$defaultReceipts = [
    [
        'id'                     => 101,
        'username'               => 'admin',
        'client_id'              => '7',
        'payment_status'         => 'unpaid',
        'payment_status_paid_at' => null,
        'paid'                   => 20000,
        'net_total'              => 50000,
        'rows'                   => '[]',
        'created_at'             => '2026-12-10 10:00:00.000',
        'deleted_at'             => null,
    ],
    [
        'id'                     => 102,
        'username'               => 'admin',
        'client_id'              => '7',
        'payment_status'         => 'unpaid',
        'payment_status_paid_at' => null,
        'paid'                   => 15000,
        'net_total'              => 40000,
        'rows'                   => '[]',
        'created_at'             => '2026-12-18 10:00:00.000',
        'deleted_at'             => null,
    ],
];

$assertRejected = static function (string $name, array $body, array $owners = null, array $receipts = null) use ($defaultOwners, $defaultReceipts): void {
    $res = runEntryCase($body, $owners ?? $defaultOwners, $receipts ?? $defaultReceipts);
    $status = $res['response']['status'] ?? 0;
    teAssert($status === 400 && ($res['response']['success'] ?? true) === false, "[{$name}] Expected HTTP 400 rejection, got status={$status} msg=" . ($res['response']['message'] ?? ''));
    teAssert(count($res['treasury_rows']) === 0, "[{$name}] Rejected request must not create treasury rows");
    teAssert(count($res['ledger_rows']) === 0, "[{$name}] Rejected request must not create ledger rows");
    teAssert(count($res['bumped_versions']) === 0, "[{$name}] Rejected request must not bump versions");
    $expectedReceipts = $receipts ?? $defaultReceipts;
    teAssert($res['receipts'] === $expectedReceipts, "[{$name}] Rejected request must not modify receipts");
    echo "PASS (rejected): {$name}\n";
};

// ── 1. Valid Requests ─────────────────────────────────────────────────────────

// 1a. Capital deposit
$r = runEntryCase([
    'type' => 'deposit',
    'effect' => 'capital_deposit',
    'amount' => 100000,
    'account_type' => 'cash',
    'reference_type' => 'capital',
    'reference_id' => '11111111-1111-4111-8111-111111111111',
    'date' => '2026-12-19',
    'applied_at' => '2026-12-19T10:00:00.000Z',
    'is_reversed' => false,
    'note' => 'إيداع رأس مال',
], $defaultOwners, $defaultReceipts);
teAssert($r['response']['status'] === 201, 'capital_deposit status 201');
teAssert(count($r['treasury_rows']) === 1 && $r['treasury_rows'][0]['amount'] === 100000 && $r['treasury_rows'][0]['is_reversed'] === 0, 'capital_deposit treasury row');
teAssert(count($r['ledger_rows']) === 0, 'capital_deposit no ledger row');
teAssert($r['bumped_versions'] === ['treasury'], 'capital_deposit bumps treasury only');
echo "PASS (valid): capital_deposit\n";

// 1b. Salfa with unmatched typed name and no ledger operation
$r = runEntryCase([
    'username' => 'admin',
    'type' => 'withdraw',
    'effect' => 'salfa',
    'amount' => 5000,
    'account_type' => 'cash',
    'reference_type' => 'salfa',
    'reference_id' => '22222222-2222-4222-8222-222222222222',
    'client_id' => null,
    'client_type' => null,
    'client_name' => 'شخص خارجي',
    'date' => '2026-12-19',
    'applied_at' => '2026-12-19T10:01:00.000Z',
    'is_reversed' => false,
    'note' => 'دفعة من المستحق',
    'ledger_op' => null,
], $defaultOwners, $defaultReceipts);
teAssert($r['response']['status'] === 201, 'salfa unmatched status 201');
teAssert(count($r['treasury_rows']) === 1 && $r['treasury_rows'][0]['client_id'] === null && $r['treasury_rows'][0]['client_name'] === 'شخص خارجي', 'salfa unmatched treasury row');
teAssert(count($r['ledger_rows']) === 0, 'salfa unmatched no ledger row');
teAssert($r['bumped_versions'] === ['treasury'], 'salfa unmatched bumps treasury only');
teAssert($r['receipts'] === $defaultReceipts, 'salfa unmatched leaves receipts unchanged');
echo "PASS (valid): salfa unmatched typed name\n";

// 1c. Salfa with registered owner and current frontend ledger_op (omitted effect, distinct note, null vehicle fields)
$salfaRef = '33333333-3333-4333-8333-333333333333';
$r = runEntryCase([
    'username' => 'admin',
    'type' => 'withdraw',
    'effect' => 'salfa',
    'amount' => 8000,
    'account_type' => 'cash',
    'reference_type' => 'salfa',
    'reference_id' => $salfaRef,
    'client_id' => '7',
    'client_type' => 'owner',
    'client_name' => 'أحمد علي',
    'date' => '2026-12-19',
    'applied_at' => '2026-12-19T10:02:00.000Z',
    'is_reversed' => false,
    'note' => 'دفعة نقدية',
    'ledger_op' => [
        'username' => 'admin',
        'client_id' => '7',
        'client_type' => 'owner',
        'client_name' => 'أحمد علي',
        'vehicle_id' => null,
        'vehicle_plate' => null,
        'type' => 'withdraw',
        'amount' => 8000,
        'reference_type' => 'salfa',
        'reference_id' => $salfaRef,
        'date' => '2026-12-19',
        'applied_at' => '2026-12-19T10:02:00.000Z',
        'is_reversed' => false,
        'note' => 'دفعة من المستحق — دفعة نقدية',
    ],
], $defaultOwners, $defaultReceipts);
teAssert($r['response']['status'] === 201, 'salfa registered owner status 201');
teAssert(count($r['treasury_rows']) === 1 && $r['treasury_rows'][0]['receipt_number'] === '102', 'salfa links latest unpaid receipt #102');
teAssert(count($r['ledger_rows']) === 1, 'salfa creates ledger row');
teAssert($r['ledger_rows'][0]['effect'] === null, 'salfa ledger_op keeps omitted effect as null');
teAssert($r['ledger_rows'][0]['note'] === 'دفعة من المستحق — دفعة نقدية', 'salfa distinct ledger note preserved');
teAssert($r['ledger_rows'][0]['vehicle_id'] === null && $r['ledger_rows'][0]['vehicle_plate'] === null, 'salfa ledger has no vehicle link');
teAssert($r['response']['data']['advance_receipt'] === ['id' => 102, 'old_paid' => 15000, 'new_paid' => 7000], 'salfa advance allocation preserved');
teAssert($r['receipts'][1]['paid'] === 7000 && $r['receipts'][0]['paid'] === 20000, 'salfa only reduces latest unpaid receipt paid');
teAssert($r['bumped_versions'] === ['treasury', 'vehicle_ledger', 'receipts'], 'salfa bumps treasury, vehicle_ledger, receipts');
$ownerLockQueries = array_filter($r['queries'], static fn($q) => stripos($q['sql'], 'FROM vehicle_owners') !== false && stripos($q['sql'], 'FOR UPDATE') !== false);
teAssert(count($ownerLockQueries) === 1, 'salfa locks vehicle_owners row FOR UPDATE');
echo "PASS (valid): salfa registered owner with advance allocation\n";

// 1d. Expense
$r = runEntryCase([
    'type' => 'withdraw',
    'effect' => 'expense',
    'amount' => 1250,
    'account_type' => 'cash',
    'reference_type' => 'expense',
    'reference_id' => '44444444-4444-4444-8444-444444444444',
    'client_name' => null,
    'description' => 'بنزين',
    'date' => '2026-12-19',
    'applied_at' => '2026-12-19T10:03:00.000Z',
    'is_reversed' => false,
    'note' => 'بنزين',
], $defaultOwners, $defaultReceipts);
teAssert($r['response']['status'] === 201 && count($r['treasury_rows']) === 1 && count($r['ledger_rows']) === 0, 'expense valid');
teAssert($r['bumped_versions'] === ['treasury'], 'expense bumps treasury only');
echo "PASS (valid): expense\n";

// 1e. Salary
$r = runEntryCase([
    'type' => 'withdraw',
    'effect' => 'salary',
    'amount' => 300000,
    'account_type' => 'cash',
    'reference_type' => 'salary',
    'reference_id' => '55555555-5555-4555-8555-555555555555',
    'client_name' => 'محمد موظف',
    'description' => 'مرتب: محمد موظف',
    'date' => '2026-12-19',
    'applied_at' => '2026-12-19T10:04:00.000Z',
    'is_reversed' => false,
    'note' => 'شهر ديسمبر',
], $defaultOwners, $defaultReceipts);
teAssert($r['response']['status'] === 201 && $r['treasury_rows'][0]['client_name'] === 'محمد موظف', 'salary valid');
teAssert($r['bumped_versions'] === ['treasury'], 'salary bumps treasury only');
echo "PASS (valid): salary\n";

// 1f. Positive receipt adjustment with unmatched typed name (no ledger_op)
$r = runEntryCase([
    'username' => 'admin',
    'type' => 'deposit',
    'effect' => 'receipt_adjustment',
    'amount' => 4500,
    'account_type' => 'cash',
    'reference_type' => 'receipt_adjustment',
    'reference_id' => '66666666-6666-4666-8666-666666666666',
    'client_id' => null,
    'client_type' => null,
    'client_name' => 'عميل غير مسجل',
    'receipt_number' => '55',
    'date' => '2026-12-19',
    'applied_at' => '2026-12-19T10:05:00.000Z',
    'is_reversed' => false,
    'note' => 'فرق تعديل نموذج - إذن صرف رقم 55',
    'ledger_op' => null,
], $defaultOwners, $defaultReceipts);
teAssert($r['response']['status'] === 201 && $r['treasury_rows'][0]['type'] === 'deposit' && count($r['ledger_rows']) === 0, 'positive receipt_adjustment unmatched valid');
teAssert($r['bumped_versions'] === ['treasury'], 'positive receipt_adjustment unmatched bumps treasury');
echo "PASS (valid): positive receipt_adjustment (unmatched name)\n";

// 1g. Negative receipt adjustment represented as withdraw + positive amount (unmatched)
$r = runEntryCase([
    'username' => 'admin',
    'type' => 'withdraw',
    'effect' => 'receipt_adjustment',
    'amount' => 4500,
    'account_type' => 'cash',
    'reference_type' => 'receipt_adjustment',
    'reference_id' => '77777777-7777-4777-8777-777777777777',
    'client_id' => null,
    'client_type' => null,
    'client_name' => 'عميل غير مسجل',
    'receipt_number' => '',
    'date' => '2026-12-19',
    'applied_at' => '2026-12-19T10:06:00.000Z',
    'is_reversed' => false,
    'note' => 'فرق تعديل نموذج',
    'ledger_op' => null,
], $defaultOwners, $defaultReceipts);
teAssert($r['response']['status'] === 201 && $r['treasury_rows'][0]['type'] === 'withdraw' && $r['treasury_rows'][0]['amount'] === 4500, 'negative receipt_adjustment as withdraw valid');
echo "PASS (valid): negative receipt_adjustment as positive withdraw\n";

// 1h. Receipt adjustment with registered owner and matching ledger_op (effect = receipt_adjustment)
$adjRef = '88888888-8888-4888-8888-888888888888';
$r = runEntryCase([
    'username' => 'admin',
    'type' => 'deposit',
    'effect' => 'receipt_adjustment',
    'amount' => '2500',
    'account_type' => 'cash',
    'reference_type' => 'receipt_adjustment',
    'reference_id' => $adjRef,
    'client_id' => '7',
    'client_type' => 'owner',
    'client_name' => 'أحمد علي',
    'receipt_number' => '102',
    'date' => '2026-12-19',
    'applied_at' => '2026-12-19T10:07:00.000Z',
    'is_reversed' => false,
    'note' => 'فرق تعديل نموذج - إذن صرف رقم 102',
    'ledger_op' => [
        'username' => 'admin',
        'client_id' => '7',
        'client_type' => 'owner',
        'client_name' => 'أحمد علي',
        'type' => 'deposit',
        'effect' => 'receipt_adjustment',
        'amount' => 2500,
        'reference_type' => 'receipt_adjustment',
        'reference_id' => $adjRef,
        'date' => '2026-12-19',
        'applied_at' => '2026-12-19T10:07:00.000Z',
        'is_reversed' => false,
        'note' => 'فرق تعديل نموذج - إذن صرف رقم 102',
    ],
], $defaultOwners, $defaultReceipts);
teAssert($r['response']['status'] === 201 && count($r['ledger_rows']) === 1 && $r['ledger_rows'][0]['effect'] === 'receipt_adjustment', 'receipt_adjustment registered owner valid');
teAssert($r['treasury_rows'][0]['amount'] === 2500 && $r['ledger_rows'][0]['amount'] === 2500, 'decimal-digit string amount accepted as int');
teAssert($r['bumped_versions'] === ['treasury', 'vehicle_ledger'], 'receipt_adjustment with owner bumps treasury + vehicle_ledger');
echo "PASS (valid): receipt_adjustment registered owner (digit-string amount)\n";

// ── 2. Invalid Requests ───────────────────────────────────────────────────────

$baseCapital = [
    'type' => 'deposit',
    'effect' => 'capital_deposit',
    'amount' => 1000,
    'account_type' => 'cash',
    'reference_type' => 'capital',
    'reference_id' => 'cap-001',
    'date' => '2026-12-19',
    'applied_at' => '2026-12-19T11:00:00.000Z',
    'is_reversed' => false,
    'note' => 'test',
];

$baseSalfaOwner = [
    'username' => 'admin',
    'type' => 'withdraw',
    'effect' => 'salfa',
    'amount' => 1000,
    'account_type' => 'cash',
    'reference_type' => 'salfa',
    'reference_id' => 'sal-001',
    'client_id' => '7',
    'client_type' => 'owner',
    'client_name' => 'أحمد علي',
    'date' => '2026-12-19',
    'applied_at' => '2026-12-19T11:00:00.000Z',
    'is_reversed' => false,
    'note' => 'salfa note',
    'ledger_op' => [
        'username' => 'admin',
        'client_id' => '7',
        'client_type' => 'owner',
        'client_name' => 'أحمد علي',
        'type' => 'withdraw',
        'amount' => 1000,
        'reference_type' => 'salfa',
        'reference_id' => 'sal-001',
        'date' => '2026-12-19',
        'applied_at' => '2026-12-19T11:00:00.000Z',
        'is_reversed' => false,
        'note' => 'دفعة من المستحق — salfa note',
    ],
];

// Operation/effect/type/reference_type mismatches
$assertRejected('unknown effect', array_merge($baseCapital, ['effect' => 'mystery']));
$assertRejected('capital_deposit with withdraw', array_merge($baseCapital, ['type' => 'withdraw']));
$assertRejected('capital_deposit wrong ref_type', array_merge($baseCapital, ['reference_type' => 'salfa']));
$assertRejected('salfa with deposit', array_merge($baseSalfaOwner, ['type' => 'deposit']));
$assertRejected('expense with wrong ref_type', array_merge($baseCapital, ['type' => 'withdraw', 'effect' => 'expense', 'reference_type' => 'salary']));
$assertRejected('salary with deposit', array_merge($baseCapital, ['type' => 'deposit', 'effect' => 'salary', 'reference_type' => 'salary']));
$assertRejected('receipt_adjustment wrong ref_type', array_merge($baseCapital, ['effect' => 'receipt_adjustment', 'reference_type' => 'capital']));

// Amount validation
$assertRejected('amount zero', array_merge($baseCapital, ['amount' => 0]));
$assertRejected('amount negative int', array_merge($baseCapital, ['amount' => -500]));
$assertRejected('amount negative string', array_merge($baseCapital, ['amount' => '-500']));
$assertRejected('amount float', array_merge($baseCapital, ['amount' => 12.5]));
$assertRejected('amount boolean true', array_merge($baseCapital, ['amount' => true]));
$assertRejected('amount boolean false', array_merge($baseCapital, ['amount' => false]));
$assertRejected('amount nonnumeric string', array_merge($baseCapital, ['amount' => 'abc']));
$assertRejected('amount overflow string', array_merge($baseCapital, ['amount' => '999999999999999999999999999999']));
$assertRejected('amount leading zero string', array_merge($baseCapital, ['amount' => '0100']));
$assertRejected('amount missing', array_diff_key($baseCapital, ['amount' => true]));

// Account type, date, reference_id, reversal state
$assertRejected('account_type bank', array_merge($baseCapital, ['account_type' => 'bank']));
$assertRejected('account_type missing', array_diff_key($baseCapital, ['account_type' => true]));
$assertRejected('invalid calendar date 2026-02-30', array_merge($baseCapital, ['date' => '2026-02-30']));
$assertRejected('invalid date format', array_merge($baseCapital, ['date' => '19/12/2026']));
$assertRejected('empty reference_id', array_merge($baseCapital, ['reference_id' => '   ']));
$assertRejected('oversized reference_id > 50', array_merge($baseCapital, ['reference_id' => str_repeat('a', 51)]));
$assertRejected('is_reversed true', array_merge($baseCapital, ['is_reversed' => true]));
$assertRejected('is_reversed 1', array_merge($baseCapital, ['is_reversed' => 1]));

// Forbidden ledger_op on non-ledger operations
$assertRejected('ledger_op on capital_deposit', array_merge($baseCapital, ['ledger_op' => ['amount' => 1000]]));
$assertRejected('ledger_op on expense', array_merge($baseCapital, ['type' => 'withdraw', 'effect' => 'expense', 'reference_type' => 'expense', 'ledger_op' => ['amount' => 1000]]));
$assertRejected('ledger_op on salary', array_merge($baseCapital, ['type' => 'withdraw', 'effect' => 'salary', 'reference_type' => 'salary', 'ledger_op' => ['amount' => 1000]]));

// Owner & ledger_op consistency
$assertRejected('registered owner missing ledger_op', array_merge($baseSalfaOwner, ['ledger_op' => null]));
$assertRejected('malformed ledger_op scalar', array_merge($baseSalfaOwner, ['ledger_op' => 'bad']));
$assertRejected('malformed ledger_op list', array_merge($baseSalfaOwner, ['ledger_op' => [1, 2, 3]]));
$assertRejected('unmatched name with ledger_op', array_merge($baseSalfaOwner, ['client_id' => null, 'client_type' => null]));
$assertRejected('client_type without client_id', array_merge($baseSalfaOwner, ['client_id' => null, 'client_type' => 'owner', 'ledger_op' => null]));
$assertRejected('invalid client_id zero', array_merge($baseSalfaOwner, ['client_id' => '0']));
$assertRejected('wrong client_type office', array_merge($baseSalfaOwner, ['client_type' => 'office']));
$assertRejected('deleted owner id', array_replace_recursive($baseSalfaOwner, ['client_id' => '8', 'ledger_op' => ['client_id' => '8']]));
$assertRejected('foreign owner id', array_replace_recursive($baseSalfaOwner, ['client_id' => '9', 'ledger_op' => ['client_id' => '9']]));
$assertRejected('mismatched ledger owner id', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['client_id' => '8']]));
$assertRejected('mismatched ledger direction', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['type' => 'deposit']]));
$assertRejected('mismatched ledger amount', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['amount' => 999]]));
$assertRejected('mismatched ledger reference_type', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['reference_type' => 'receipt_adjustment']]));
$assertRejected('mismatched ledger reference_id', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['reference_id' => 'sal-999']]));
$assertRejected('mismatched ledger date', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['date' => '2026-12-18']]));
$assertRejected('mismatched ledger applied_at', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['applied_at' => '2026-12-19T12:00:00.000Z']]));
$assertRejected('nested reserved effect owner_deduction', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['effect' => 'owner_deduction']]));
$assertRejected('nested reserved effect receipt_payout', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['effect' => 'receipt_payout']]));
$assertRejected('nested reserved effect row_disbursement', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['effect' => 'row_disbursement']]));
$assertRejected('nested reserved type OFFICE_DEPOSIT', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['type' => 'OFFICE_DEPOSIT']]));
$assertRejected('nested vehicle_id association', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['vehicle_id' => '5']]));
$assertRejected('nested vehicle_plate association', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['vehicle_plate' => 'ABC-123']]));
$assertRejected('nested vehicle_owner_id association', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['vehicle_owner_id' => '7']]));
$assertRejected('nested is_reversed 1', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['is_reversed' => 1]]));
$assertRejected('nested unknown field', array_replace_recursive($baseSalfaOwner, ['ledger_op' => ['reversed_by' => 'admin']]));

$baseAdjOwner = [
    'username' => 'admin',
    'type' => 'deposit',
    'effect' => 'receipt_adjustment',
    'amount' => 2500,
    'account_type' => 'cash',
    'reference_type' => 'receipt_adjustment',
    'reference_id' => 'adj-bad-001',
    'client_id' => '7',
    'client_type' => 'owner',
    'client_name' => 'أحمد علي',
    'date' => '2026-12-19',
    'applied_at' => '2026-12-19T11:00:00.000Z',
    'is_reversed' => false,
    'note' => 'adj note',
    'ledger_op' => [
        'username' => 'admin',
        'client_id' => '7',
        'client_type' => 'owner',
        'client_name' => 'أحمد علي',
        'type' => 'deposit',
        'effect' => 'receipt_adjustment',
        'amount' => 2500,
        'reference_type' => 'receipt_adjustment',
        'reference_id' => 'adj-bad-001',
        'date' => '2026-12-19',
        'applied_at' => '2026-12-19T11:00:00.000Z',
        'is_reversed' => false,
        'note' => 'adj note',
    ],
];
$adjMissingEffect = $baseAdjOwner;
unset($adjMissingEffect['ledger_op']['effect']);
$assertRejected('receipt_adjustment ledger_op missing effect', $adjMissingEffect);

echo "ALL ARCH-07-FIX-06 TREASURY-ENTRY TESTS PASSED\n";
