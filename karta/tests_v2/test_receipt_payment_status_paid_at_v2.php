<?php
/**
 * Standalone synthetic-PDO coverage for receipt payment transition timestamps.
 * Run with: php karta/tests_v2/test_receipt_payment_status_paid_at_v2.php
 * No database connection is used.
 */

require_once __DIR__ . '/../repositories/ReceiptRepository.php';
require_once __DIR__ . '/../repositories/TreasuryRepository2.php';
require_once __DIR__ . '/../repositories/VehicleLedgerRepository.php';
require_once __DIR__ . '/../repositories/VehicleOwnerRepository.php';
require_once __DIR__ . '/../repositories/OfficeRepository.php';

function paymentPaidAtAssert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

function paymentPaidAtReceipt(string $status, ?string $paidAt, array $rows = []): array {
    return [
        'id'                       => 41,
        'username'                 => 'test-user',
        'deleted_at'               => null,
        'receipt_number'           => '41',
        'receipt_date'             => '2026-05-15',
        'client_id'                => '7',
        'client_name'              => 'Test Owner',
        'payment_status'           => $status,
        'payment_status_paid_at'   => $paidAt,
        'paid'                     => 0,
        'rows'                     => json_encode($rows, JSON_UNESCAPED_UNICODE),
    ];
}

final class ReceiptPaidAtStatement extends PDOStatement {
    private ReceiptPaidAtPDO $db;
    private string $query;

    public function __construct(ReceiptPaidAtPDO $db, string $query) {
        $this->db = $db;
        $this->query = $query;
    }

    public function execute(?array $params = null): bool {
        $this->db->executeStatement($this->query, $params ?? []);
        return true;
    }

    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0
    ): mixed {
        return $this->db->fetchOne($this->query);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        return $this->db->fetchAllRows($this->query);
    }
}

final class ReceiptPaidAtPDO extends PDO {
    public array $receipt;
    public array $schemaChanges = [];
    public array $preparedSql = [];
    public array $executedSql = [];
    public array $operations = [];
    public array $transactionEvents = [];
    public int $lastId = 41;
    private bool $inTx = false;

    public function __construct(array $receipt) {
        $this->receipt = $receipt;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $this->operations[] = ['query', $query];
        throw new RuntimeException('Unexpected non-prepared query / schema inspection: ' . $query);
    }

    public function exec(string $statement): int|false {
        $this->operations[] = ['exec', $statement];
        $this->schemaChanges[] = $statement;
        throw new RuntimeException('Unexpected schema/DDL exec: ' . $statement);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false {
        if (preg_match('/\bFOR\s+UPDATE\b/i', $query) === 1 && !$this->inTx) {
            throw new RuntimeException('SELECT ... FOR UPDATE requires an active transaction: ' . $query);
        }
        $this->operations[] = ['prepare', $query];
        $this->preparedSql[] = $query;
        return new ReceiptPaidAtStatement($this, $query);
    }

    public function lastInsertId(?string $name = null): string|false {
        return (string) $this->lastId;
    }

    public function beginTransaction(): bool {
        if ($this->inTx) {
            throw new PDOException('There is already an active transaction');
        }
        $this->inTx = true;
        $this->transactionEvents[] = 'begin';
        return true;
    }

    public function commit(): bool {
        if (!$this->inTx) {
            throw new PDOException('There is no active transaction');
        }
        $this->inTx = false;
        $this->transactionEvents[] = 'commit';
        return true;
    }

    public function rollBack(): bool {
        if (!$this->inTx) {
            throw new PDOException('There is no active transaction');
        }
        $this->inTx = false;
        $this->transactionEvents[] = 'rollBack';
        return true;
    }

    public function inTransaction(): bool { return $this->inTx; }

    public function executeStatement(string $query, array $params): void {
        $this->executedSql[] = ['query' => $query, 'params' => $params];
        $upper = strtoupper(ltrim($query));
        if (str_starts_with($upper, 'INSERT INTO RECEIPTS')) {
            $this->lastId = 42;
            $this->receipt = [
                'id'                     => 42,
                'uuid'                   => $params[':uuid'] ?? 'uuid-42',
                'username'               => $params[':username'] ?? 'test-user',
                'receipt_number'         => $params[':receipt_number'] ?? '42',
                'receipt_date'           => $params[':receipt_date'] ?? null,
                'client_id'              => $params[':client_id'] ?? null,
                'client_type'            => $params[':client_type'] ?? null,
                'client_name'            => $params[':client_name'] ?? null,
                'payment_status'         => $params[':payment_status'] ?? null,
                'payment_status_paid_at' => null,
                'paid_at'                => $params[':paid_at'] ?? null,
                'paid'                   => $params[':paid'] ?? 0,
                'rows'                   => $params[':rows'] ?? '[]',
                'deleted_at'             => null,
            ];
            return;
        }
        if (!str_starts_with($upper, 'UPDATE RECEIPTS SET')) return;

        if (array_key_exists(':payment_status', $params)) {
            $this->receipt['payment_status'] = $params[':payment_status'];
        }
        if (array_key_exists(':payment_status_paid_at', $params)) {
            $this->receipt['payment_status_paid_at'] = $params[':payment_status_paid_at'];
        }
        if (array_key_exists(':rows', $params)) {
            $this->receipt['rows'] = $params[':rows'];
        }
        if (array_key_exists(':updated_by', $params)) {
            $this->receipt['updated_by'] = $params[':updated_by'];
        }
    }

    public function fetchOne(string $query): array|false {
        return stripos($query, 'SELECT * FROM receipts') !== false ? $this->receipt : false;
    }

    public function fetchAllRows(string $query): array {
        return stripos($query, 'SELECT * FROM receipts') !== false ? [$this->receipt] : [];
    }
}

final class ReceiptPaidAtTreasuryRepo extends TreasuryRepo {
    public function __construct() {}

    public function getActiveByReferenceForUser(
        string $username,
        string $referenceId,
        string $referenceType,
        bool $forUpdate = false
    ): array { return []; }

    public function create(array $data): array {
        throw new RuntimeException('Unexpected treasury write in zero-amount transition test');
    }

    public function reverseByReferenceForUser(string $username, string $referenceId, string $referenceType): int {
        throw new RuntimeException('Unexpected treasury reversal in zero-amount transition test');
    }
}

final class ReceiptPaidAtLedgerRepo extends VehicleLedgerRepository {
    public function __construct() {}

    public function getActiveByReferenceForUser(
        string $username,
        string $referenceId,
        string $referenceType,
        bool $forUpdate = false
    ): array { return []; }

    public function create(array $data): array {
        throw new RuntimeException('Unexpected ledger write in zero-amount transition test');
    }

    public function reverseByReferenceForUser(string $username, string $referenceId, string $referenceType): int {
        throw new RuntimeException('Unexpected ledger reversal in zero-amount transition test');
    }
}

final class ReceiptPaidAtOwnerRepo extends VehicleOwnerRepository {
    public function __construct() {}

    public function getById(int $id): ?array {
        return $id === 7 ? ['id' => 7, 'username' => 'test-user', 'name' => 'Test Owner'] : null;
    }

    public function getByUuid(string $uuid): ?array { return null; }
    public function getAllByUsername(string $username): array { return []; }
}

final class ReceiptPaidAtOfficeRepo extends OfficeRepository {
    public function __construct() {}

    public function getAllByUsername(string $username): array {
        return $username === 'test-user'
            ? [['id' => 9, 'username' => 'test-user', 'name' => 'Test Office']]
            : [];
    }
}

// Canonical fresh-install schema must define both nullable columns; constructor performs zero DDL or SHOW COLUMNS.
$ddl = file_get_contents(__DIR__ . '/../database_receipts.sql');
paymentPaidAtAssert(
    is_string($ddl)
        && preg_match('/payment_status\s+VARCHAR\(20\)\s+DEFAULT NULL/i', $ddl) === 1
        && preg_match('/payment_status_paid_at\s+DATETIME\(3\)\s+DEFAULT NULL/i', $ddl) === 1,
    'Canonical schema must define nullable payment_status and payment_status_paid_at columns'
);
$ctorDb = new ReceiptPaidAtPDO(paymentPaidAtReceipt('unpaid', null));
new ReceiptRepository($ctorDb);
paymentPaidAtAssert(
    $ctorDb->operations === [] && $ctorDb->schemaChanges === [],
    'ReceiptRepository constructor must not execute SHOW COLUMNS or ALTER TABLE'
);
echo "PASS: canonical schema definitions and zero-DDL constructor\n";

// Direct GET lookup executes only SELECT with zero SHOW COLUMNS or ALTER TABLE.
$getTimestamp = '2026-05-15 09:08:07.006';
$directGetDb = new ReceiptPaidAtPDO(paymentPaidAtReceipt('paid', $getTimestamp));
$directGetRecord = ReceiptRepository::findByIdReadOnly($directGetDb, 41);
paymentPaidAtAssert(
    $directGetDb->preparedSql === ['SELECT * FROM receipts WHERE id = :id AND deleted_at IS NULL LIMIT 1']
        && $directGetDb->schemaChanges === []
        && ($directGetRecord['payment_status_paid_at'] ?? null) === $getTimestamp,
    'Direct GET must run only SELECT without schema modifications'
);
echo "PASS: direct GET runs normal SELECT without schema DDL\n";

// List, search, and stats routes must not reference removed schema guards or run runtime DDL.
$routeChecks = [
    'list' => ['../api/entities/receipts/list.php', '$repo->findAll('],
    'search' => ['../api/entities/receipts/search.php', '$repo->search('],
    'client-karta-counts' => ['../api/stats/client-karta-counts.php', '$db->prepare('],
];
foreach ($routeChecks as $routeName => [$routePath, $expectedCall]) {
    $routeSource = file_get_contents(__DIR__ . '/' . $routePath);
    paymentPaidAtAssert(
        is_string($routeSource)
            && str_contains($routeSource, $expectedCall)
            && !str_contains($routeSource, 'requirePaymentStatusPaidAtColumn')
            && !str_contains($routeSource, 'ensurePaymentStatusColumn')
            && !str_contains($routeSource, 'ensurePaymentStatusPaidAtColumn')
            && preg_match('/SHOW\s+COLUMNS|ALTER\s+TABLE/i', $routeSource) !== 1,
        "$routeName endpoint must not use runtime schema assurance or DDL"
    );
    if ($routeName === 'client-karta-counts') {
        paymentPaidAtAssert(
            !str_contains($routeSource, 'ReceiptRepository'),
            'client-karta-counts must not instantiate ReceiptRepository solely for constructor DDL'
        );
    }
    echo "PASS: $routeName has no runtime schema DDL guards\n";
}

// insertReceipt must always use the canonical INSERT including payment_status = 'unpaid'.
$insertDb = new ReceiptPaidAtPDO(paymentPaidAtReceipt('unpaid', null));
$insertRepo = new ReceiptRepository($insertDb);
$created = $insertRepo->insertReceipt([
    'uuid'           => 'uuid-insert-42',
    'username'       => 'test-user',
    'receipt_number' => '42',
    'receipt_date'   => '2026-05-15',
    'client_id'      => '7',
    'client_type'    => 'owner',
    'client_name'    => 'Test Owner',
    'rows'           => [],
    'created_by'     => 'test-user',
]);
$insertExecs = array_values(array_filter(
    $insertDb->executedSql,
    fn($entry) => str_starts_with(strtoupper(ltrim($entry['query'])), 'INSERT INTO RECEIPTS')
));
paymentPaidAtAssert(
    count($insertExecs) === 1
        && str_contains($insertExecs[0]['query'], 'payment_status')
        && str_contains($insertExecs[0]['query'], ':payment_status')
        && ($insertExecs[0]['params'][':payment_status'] ?? null) === 'unpaid'
        && ($created['payment_status'] ?? null) === 'unpaid'
        && $insertDb->schemaChanges === [],
    'insertReceipt must always include and persist payment_status without schema DDL'
);
echo "PASS: insertReceipt persists canonical payment_status without DDL\n";

// The existing SELECT * receipt lookup and normalization must retain the new column.
$readTimestamp = '2026-05-15 09:08:07.006';
$readDb = new ReceiptPaidAtPDO(paymentPaidAtReceipt('paid', $readTimestamp));
$readRecord = ReceiptRepository::findByIdReadOnly($readDb, 41);
paymentPaidAtAssert(
    ($readRecord['payment_status_paid_at'] ?? null) === $readTimestamp,
    'Receipt reads must return payment_status_paid_at unchanged'
);
$readRepo = new ReceiptRepository($readDb);
$listRecord = $readRepo->findAll('test-user')[0] ?? null;
if ($listRecord) ReceiptRepository::normalizeReceiptRecord($listRecord);
paymentPaidAtAssert(
    is_array($listRecord) && ($listRecord['payment_status_paid_at'] ?? null) === $readTimestamp,
    'List reads and normalization must preserve payment_status_paid_at'
);
$repositorySource = file_get_contents(__DIR__ . '/../repositories/ReceiptRepository.php');
paymentPaidAtAssert(
    is_string($repositorySource)
        && str_contains($repositorySource, '$dataSql = "SELECT * FROM receipts WHERE $whereBase ORDER BY $orderBy"')
        && str_contains($repositorySource, '$sql = "SELECT * FROM receipts WHERE $whereBase ORDER BY $orderBy"'),
    'Both receipt search query paths must select and return all receipt columns without an extra timestamp query'
);
echo "PASS: receipt read, list, and search pass-through\n";

// Exercise both real transitions and both idempotent requests against the real repository method.
$transitionCases = [
    ['unpaid to paid', 'unpaid', null, 'paid', true],
    ['paid to unpaid', 'paid', '2025-01-02 03:04:05.678', 'unpaid', true],
    ['idempotent unpaid', 'unpaid', '2025-01-02 03:04:05.678', 'unpaid', false],
    ['idempotent paid', 'paid', '2025-01-02 03:04:05.678', 'paid', false],
];
$treasury = new ReceiptPaidAtTreasuryRepo();
$ledger = new ReceiptPaidAtLedgerRepo();
$owner = new ReceiptPaidAtOwnerRepo();
$paymentCairoTz = new DateTimeZone('Africa/Cairo');
foreach ($transitionCases as [$label, $previousStatus, $previousPaidAt, $targetStatus, $changed]) {
    $db = new ReceiptPaidAtPDO(paymentPaidAtReceipt($previousStatus, $previousPaidAt));
    $repo = new ReceiptRepository($db);
    $before = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s.v',
        (new DateTimeImmutable('now', $paymentCairoTz))->format('Y-m-d H:i:s.v'),
        $paymentCairoTz
    );
    $db->beginTransaction();
    try {
        $result = $repo->transitionReceiptPaymentStatus(41, $targetStatus, 'test-user', $treasury, $ledger, $owner);
        if (($result['code'] ?? null) === ReceiptRepository::RESULT_OK) {
            $db->commit();
        } else {
            $db->rollBack();
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    $after = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s.v',
        (new DateTimeImmutable('now', $paymentCairoTz))->format('Y-m-d H:i:s.v'),
        $paymentCairoTz
    );

    paymentPaidAtAssert(!$db->inTransaction(), "$label must close the transaction after handling the result");
    paymentPaidAtAssert($db->transactionEvents === ['begin', 'commit'], "$label should begin and commit transaction");
    paymentPaidAtAssert(($result['code'] ?? null) === ReceiptRepository::RESULT_OK, "$label should succeed");
    paymentPaidAtAssert(($result['changed'] ?? false) === $changed, "$label should report the expected change state");
    paymentPaidAtAssert(($db->receipt['payment_status'] ?? null) === $targetStatus, "$label should persist the target status");
    paymentPaidAtAssert(
        count(array_filter($db->executedSql, fn($entry) => str_starts_with(strtoupper(ltrim($entry['query'])), 'UPDATE RECEIPTS SET'))) === ($changed ? 1 : 0),
        "$label should write only for a real status transition"
    );

    if ($label === 'unpaid to paid') {
        $rawPaidAt = $db->receipt['payment_status_paid_at'] ?? null;
        $paidAt = is_string($rawPaidAt)
            ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $rawPaidAt, $paymentCairoTz)
            : false;
        paymentPaidAtAssert(
            $paidAt instanceof DateTimeImmutable
                && is_string($rawPaidAt)
                && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/', $rawPaidAt) === 1
                && $paidAt->format('Y-m-d H:i:s.v') === $rawPaidAt
                && $paidAt->getTimezone()->getName() === 'Africa/Cairo',
            'A real transition to paid should store millisecond precision'
        );
        paymentPaidAtAssert(
            $before instanceof DateTimeImmutable && $after instanceof DateTimeImmutable && $paidAt >= $before && $paidAt <= $after,
            'The paid timestamp should be the current Cairo time'
        );
    } elseif ($targetStatus === 'unpaid' && $changed) {
        paymentPaidAtAssert($db->receipt['payment_status_paid_at'] === null, 'A real transition to unpaid should clear the timestamp');
    } else {
        paymentPaidAtAssert(
            $db->receipt['payment_status_paid_at'] === $previousPaidAt,
            "$label should leave the existing timestamp unchanged"
        );
    }
    echo "PASS: $label\n";
}

// Row-level disbursement changes may update their own row timestamp, never this receipt-level field.
$rowPaidAt = '2025-07-08 09:10:11.012';
$row = [
    'row_id' => 'stable-row-1',
    '_rowId' => 'stable-row-1',
    'office' => 'Test Office',
    'disbursement_status' => 'unpaid',
    'payout_status' => 'unpaid',
    'rowPayment' => 'unpaid',
];
$rowDb = new ReceiptPaidAtPDO(paymentPaidAtReceipt('paid', $rowPaidAt, [$row]));
$rowRepo = new ReceiptRepository($rowDb);
foreach (['paid', 'unpaid'] as $rowStatus) {
    $rowDb->beginTransaction();
    try {
        $rowResult = $rowRepo->updateRowDisbursementStatus(41, 'stable-row-1', $rowStatus, 'test-user');
        if (($rowResult['code'] ?? null) === ReceiptRepository::RESULT_OK) {
            $rowDb->commit();
        } else {
            $rowDb->rollBack();
        }
    } catch (Throwable $e) {
        if ($rowDb->inTransaction()) {
            $rowDb->rollBack();
        }
        throw $e;
    }
    paymentPaidAtAssert(!$rowDb->inTransaction(), 'Transaction must be closed after row-level status update');
    paymentPaidAtAssert(($rowResult['code'] ?? null) === ReceiptRepository::RESULT_OK, 'Row-level status update should succeed');
    paymentPaidAtAssert(
        $rowDb->receipt['payment_status'] === 'paid',
        'Row-level status changes must preserve receipt-level payment_status'
    );
    paymentPaidAtAssert(
        $rowDb->receipt['payment_status_paid_at'] === $rowPaidAt,
        'Row-level status changes must preserve the receipt payment timestamp'
    );
    paymentPaidAtAssert(
        ($rowResult['row']['disbursement_status'] ?? null) === $rowStatus,
        'Row-level disbursement status should still transition normally'
    );
}
$rowUpdates = array_values(array_filter(
    $rowDb->executedSql,
    fn($entry) => str_starts_with(strtoupper(ltrim($entry['query'])), 'UPDATE RECEIPTS SET')
));
paymentPaidAtAssert(
    count($rowUpdates) === 2
        && array_reduce(
            $rowUpdates,
            fn($ok, $entry) => $ok
                && str_contains($entry['query'], 'payment_status = :payment_status')
                && ($entry['params'][':payment_status'] ?? null) === 'paid',
            true
        )
        && $rowDb->schemaChanges === [],
    'Row-level updates must always execute the canonical UPDATE preserving payment_status without schema DDL'
);
echo "PASS: row-level disbursement status independence\n";

// Atomic row-level disbursement transition (transitionRowDisbursementStatus) using a zero-amount row
// so no treasury or vehicle-ledger writes/reversals are expected or fabricated.
$cairoTz = new DateTimeZone('Africa/Cairo');
$officeRepo = new ReceiptPaidAtOfficeRepo();
$emptyOfficeRepo = new class extends OfficeRepository {
    public function __construct() {}
    public function getAllByUsername(string $username): array { return []; }
};
$rowTransitionPaidAt = '2025-07-08 09:10:11.012';
$initialRowUpdatedAt = '2025-07-09 10:11:12.013';
$expectedLockSql = 'SELECT * FROM receipts WHERE id = :id AND deleted_at IS NULL FOR UPDATE';
$expectedSelectSql = 'SELECT * FROM receipts WHERE id = :id AND deleted_at IS NULL LIMIT 1';
$expectedRowUpdateSql = 'UPDATE receipts SET `rows` = :rows, payment_status = :payment_status, updated_by = :updated_by, updated_at = NOW(3) WHERE id = :id';

$rowTransitionCases = [
    ['row transition unpaid to paid', 'unpaid', 'paid', 'paid', true],
    ['row transition paid to unpaid', 'paid', 'unpaid', 'unpaid', true],
    ['row transition Arabic paid alias', 'unpaid', 'تم صرفه', 'paid', true],
    ['row transition Arabic unpaid alias', 'paid', 'لم يتم صرفه', 'unpaid', true],
    ['row transition idempotent unpaid', 'unpaid', 'unpaid', 'unpaid', false],
    ['row transition idempotent paid', 'paid', 'paid', 'paid', false],
];
foreach ($rowTransitionCases as [$label, $previousRowStatus, $targetInput, $expectedRowStatus, $changed]) {
    $transitionRow = [
        'row_id'              => 'stable-row-1',
        '_rowId'              => 'stable-row-1',
        'office'              => 'Test Office',
        'disbursement_status' => $previousRowStatus,
        'payout_status'       => $previousRowStatus,
        'rowPayment'          => $previousRowStatus,
        'status_updated_at'   => $initialRowUpdatedAt,
    ];
    $db = new ReceiptPaidAtPDO(paymentPaidAtReceipt('paid', $rowTransitionPaidAt, [$transitionRow]));
    $repo = new ReceiptRepository($db);
    $before = new DateTimeImmutable('now', $cairoTz);
    $beforeMs = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $before->format('Y-m-d H:i:s.v'), $cairoTz);
    $db->beginTransaction();
    try {
        $result = $repo->transitionRowDisbursementStatus(
            41,
            'stable-row-1',
            $targetInput,
            'test-user',
            $treasury,
            $ledger,
            $officeRepo
        );
        if (($result['code'] ?? null) === ReceiptRepository::RESULT_OK) {
            $db->commit();
        } else {
            $db->rollBack();
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    $after = new DateTimeImmutable('now', $cairoTz);

    paymentPaidAtAssert(!$db->inTransaction(), "$label must close the transaction after handling the result");
    paymentPaidAtAssert($db->transactionEvents === ['begin', 'commit'], "$label must begin and commit transaction for RESULT_OK");
    paymentPaidAtAssert(($result['code'] ?? null) === ReceiptRepository::RESULT_OK, "$label should return RESULT_OK");
    paymentPaidAtAssert(($result['changed'] ?? null) === $changed, "$label should report expected changed flag");
    paymentPaidAtAssert(($result['treasury'] ?? null) === null && ($result['ledger'] ?? null) === null, "$label zero-amount row must not return fabricated treasury or ledger entries");
    paymentPaidAtAssert($db->schemaChanges === [], "$label must not perform schema DDL");
    paymentPaidAtAssert(
        array_filter($db->operations, fn($op) => $op[0] !== 'prepare' || preg_match('/SHOW\s+COLUMNS|ALTER\s+TABLE/i', $op[1]) === 1) === [],
        "$label must not run SHOW COLUMNS or ALTER TABLE"
    );

    paymentPaidAtAssert(($db->receipt['payment_status'] ?? null) === 'paid', "$label must preserve receipt-level payment_status");
    paymentPaidAtAssert(($db->receipt['payment_status_paid_at'] ?? null) === $rowTransitionPaidAt, "$label must preserve receipt-level payment_status_paid_at");
    paymentPaidAtAssert(($result['data']['payment_status'] ?? null) === 'paid', "$label returned receipt must preserve payment_status");
    paymentPaidAtAssert(($result['data']['payment_status_paid_at'] ?? null) === $rowTransitionPaidAt, "$label returned receipt must preserve payment_status_paid_at");

    $updates = array_values(array_filter(
        $db->executedSql,
        fn($entry) => str_starts_with(strtoupper(ltrim($entry['query'])), 'UPDATE RECEIPTS SET')
    ));
    if ($changed) {
        paymentPaidAtAssert(
            $db->preparedSql === [$expectedLockSql, $expectedRowUpdateSql, $expectedSelectSql],
            "$label must acquire FOR UPDATE, run canonical UPDATE, then re-read receipt"
        );
        paymentPaidAtAssert(count($updates) === 1, "$label must execute exactly one UPDATE");
        paymentPaidAtAssert(
            $updates[0]['query'] === $expectedRowUpdateSql
                && ($updates[0]['params'][':payment_status'] ?? null) === 'paid'
                && ($updates[0]['params'][':updated_by'] ?? null) === 'test-user'
                && ($updates[0]['params'][':id'] ?? null) === 41
                && !array_key_exists(':payment_status_paid_at', $updates[0]['params'])
                && !str_contains($updates[0]['query'], 'payment_status_paid_at'),
            "$label must preserve payment_status and leave payment_status_paid_at untouched in UPDATE"
        );
    } else {
        paymentPaidAtAssert(
            $db->preparedSql === [$expectedLockSql, $expectedSelectSql],
            "$label idempotent call must acquire FOR UPDATE and re-read without UPDATE"
        );
        paymentPaidAtAssert($updates === [], "$label idempotent call must not write UPDATE");
    }

    $persistedRows = json_decode($db->receipt['rows'] ?? '[]', true);
    paymentPaidAtAssert(is_array($persistedRows) && count($persistedRows) === 1, "$label must retain single receipt row JSON");
    $persistedRow = $persistedRows[0];
    $returnedRow = $result['row'] ?? [];
    foreach (['returned' => $returnedRow, 'persisted' => $persistedRow] as $source => $actualRow) {
        paymentPaidAtAssert(($actualRow['row_id'] ?? null) === 'stable-row-1', "$label $source row must retain row_id");
        paymentPaidAtAssert(($actualRow['_rowId'] ?? null) === 'stable-row-1', "$label $source row must retain _rowId");
        paymentPaidAtAssert(($actualRow['disbursement_status'] ?? null) === $expectedRowStatus, "$label $source row disbursement_status mismatch");
        paymentPaidAtAssert(($actualRow['payout_status'] ?? null) === $expectedRowStatus, "$label $source row payout_status mismatch");
        paymentPaidAtAssert(($actualRow['rowPayment'] ?? null) === $expectedRowStatus, "$label $source row rowPayment mismatch");
        if ($changed) {
            paymentPaidAtAssert(($actualRow['office_id'] ?? null) === 9, "$label $source row must persist resolved office_id");
            $rawUpdatedAt = $actualRow['status_updated_at'] ?? null;
            $parsedUpdatedAt = is_string($rawUpdatedAt)
                ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $rawUpdatedAt, $cairoTz)
                : false;
            paymentPaidAtAssert($parsedUpdatedAt instanceof DateTimeImmutable, "$label $source row status_updated_at must use millisecond precision");
            paymentPaidAtAssert(
                $beforeMs instanceof DateTimeImmutable && $parsedUpdatedAt >= $beforeMs && $parsedUpdatedAt <= $after,
                "$label $source row status_updated_at must be the current Cairo time"
            );
        } else {
            paymentPaidAtAssert(($actualRow['status_updated_at'] ?? null) === $initialRowUpdatedAt, "$label $source idempotent row must preserve status_updated_at");
        }
    }
    echo "PASS: $label\n";
}

// Validation and guard behavior for transitionRowDisbursementStatus (no writes, no DDL).
$baseValidationRow = [
    'row_id'              => 'stable-row-1',
    '_rowId'              => 'stable-row-1',
    'office'              => 'Test Office',
    'disbursement_status' => 'unpaid',
    'payout_status'       => 'unpaid',
    'rowPayment'          => 'unpaid',
];
$rowValidationCases = [
    ['row transition invalid status', 'stable-row-1', 'pending', 'test-user', [$baseValidationRow], $officeRepo, ReceiptRepository::RESULT_INVALID, false],
    ['row transition empty row id', '   ', 'paid', 'test-user', [$baseValidationRow], $officeRepo, ReceiptRepository::RESULT_INVALID, false],
    ['row transition forbidden user', 'stable-row-1', 'paid', 'other-user', [$baseValidationRow], $officeRepo, ReceiptRepository::RESULT_FORBIDDEN, true],
    ['row transition duplicate row id', 'dup-row', 'paid', 'test-user', [
        ['row_id' => 'dup-row', 'office' => 'Test Office', 'disbursement_status' => 'unpaid'],
        ['row_id' => 'dup-row', 'office' => 'Test Office', 'disbursement_status' => 'unpaid'],
    ], $officeRepo, ReceiptRepository::RESULT_DUPLICATE_ROW_ID, true],
    ['row transition row not found', 'missing-row', 'paid', 'test-user', [$baseValidationRow], $officeRepo, ReceiptRepository::RESULT_ROW_NOT_FOUND, true],
    ['row transition negative amount', 'stable-row-1', 'paid', 'test-user', [
        array_merge($baseValidationRow, ['net' => -10, 'sarf' => 0]),
    ], $officeRepo, ReceiptRepository::RESULT_NEGATIVE_AMOUNT, true],
    ['row transition missing office', 'stable-row-1', 'paid', 'test-user', [$baseValidationRow], $emptyOfficeRepo, ReceiptRepository::RESULT_INVALID, true],
];
foreach ($rowValidationCases as [$label, $rowIdArg, $statusArg, $userArg, $rowsArg, $officeArg, $expectedCode, $expectsLock]) {
    $db = new ReceiptPaidAtPDO(paymentPaidAtReceipt('paid', $rowTransitionPaidAt, $rowsArg));
    $repo = new ReceiptRepository($db);
    if ($expectsLock) {
        $db->beginTransaction();
        try {
            $result = $repo->transitionRowDisbursementStatus(41, $rowIdArg, $statusArg, $userArg, $treasury, $ledger, $officeArg);
            if (($result['code'] ?? null) === ReceiptRepository::RESULT_OK) {
                $db->commit();
            } else {
                $db->rollBack();
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        paymentPaidAtAssert(!$db->inTransaction(), "$label must close the transaction after handling the result");
        paymentPaidAtAssert($db->transactionEvents === ['begin', 'rollBack'], "$label must roll back transaction on error result");
    } else {
        $result = $repo->transitionRowDisbursementStatus(41, $rowIdArg, $statusArg, $userArg, $treasury, $ledger, $officeArg);
        paymentPaidAtAssert(!$db->inTransaction(), "$label must not leave a transaction active");
        paymentPaidAtAssert($db->transactionEvents === [], "$label must validate early without starting a transaction");
        paymentPaidAtAssert($db->executedSql === [], "$label must not execute any SQL");
    }
    paymentPaidAtAssert(($result['code'] ?? null) === $expectedCode, "$label should return $expectedCode");
    paymentPaidAtAssert(($result['data'] ?? null) === null && ($result['row'] ?? null) === null, "$label must return null data and row");
    paymentPaidAtAssert(
        $db->preparedSql === ($expectsLock ? [$expectedLockSql] : []),
        "$label unexpected prepared SQL sequence"
    );
    paymentPaidAtAssert(
        array_filter($db->executedSql, fn($entry) => str_starts_with(strtoupper(ltrim($entry['query'])), 'UPDATE RECEIPTS SET')) === [],
        "$label must not execute UPDATE"
    );
    paymentPaidAtAssert($db->schemaChanges === [], "$label must not perform schema DDL");
    paymentPaidAtAssert(($db->receipt['payment_status'] ?? null) === 'paid', "$label must leave payment_status unchanged");
    paymentPaidAtAssert(($db->receipt['payment_status_paid_at'] ?? null) === $rowTransitionPaidAt, "$label must leave payment_status_paid_at unchanged");
    echo "PASS: $label\n";
}

// Verify the synthetic PDO mock rejects SELECT ... FOR UPDATE when no transaction is active.
$noTxDb = new ReceiptPaidAtPDO(paymentPaidAtReceipt('paid', $rowTransitionPaidAt, [$baseValidationRow]));
$noTxError = null;
try {
    (new ReceiptRepository($noTxDb))->transitionRowDisbursementStatus(
        41, 'stable-row-1', 'paid', 'test-user', $treasury, $ledger, $officeRepo
    );
} catch (RuntimeException $e) {
    $noTxError = $e;
}
paymentPaidAtAssert(
    $noTxError instanceof RuntimeException
        && str_contains($noTxError->getMessage(), 'FOR UPDATE')
        && !$noTxDb->inTransaction()
        && $noTxDb->preparedSql === []
        && $noTxDb->executedSql === [],
    'Mock must reject SELECT ... FOR UPDATE when no transaction is active'
);
echo "PASS: mock rejects FOR UPDATE outside transaction\n";
