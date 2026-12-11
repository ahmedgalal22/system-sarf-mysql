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

final class ReceiptPaidAtColumnStatement extends PDOStatement {
    private bool $exists;

    public function __construct(bool $exists) { $this->exists = $exists; }

    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0
    ): mixed {
        return $this->exists ? ['Field' => 'payment_status'] : false;
    }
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
    public array $columns;
    public array $schemaChanges = [];
    public array $preparedSql = [];
    public array $executedSql = [];
    public array $operations = [];
    public bool $failSchemaChanges = false;

    public function __construct(array $receipt, array $columns = ['payment_status', 'payment_status_paid_at']) {
        $this->receipt = $receipt;
        $this->columns = $columns;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $this->operations[] = ['query', $query];
        if (preg_match("/SHOW COLUMNS FROM receipts LIKE '([^']+)'/", $query, $matches)) {
            return new ReceiptPaidAtColumnStatement(in_array($matches[1], $this->columns, true));
        }
        throw new RuntimeException('Unexpected synthetic PDO query: ' . $query);
    }

    public function exec(string $statement): int|false {
        $this->operations[] = ['exec', $statement];
        $this->schemaChanges[] = $statement;
        if ($this->failSchemaChanges) {
            throw new PDOException('Simulated schema migration failure');
        }
        if (preg_match('/ADD COLUMN\s+([a-z_]+)/i', $statement, $matches)) {
            $column = $matches[1];
            $this->columns[] = $column;
            if ($column === 'payment_status_paid_at') {
                $this->receipt['payment_status_paid_at'] ??= null;
            }
        }
        return 0;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false {
        $this->operations[] = ['prepare', $query];
        $this->preparedSql[] = $query;
        if (stripos($query, 'SELECT * FROM receipts') !== false
            && !in_array('payment_status_paid_at', $this->columns, true)) {
            throw new RuntimeException('Receipt SELECT attempted before payment_status_paid_at existed');
        }
        return new ReceiptPaidAtStatement($this, $query);
    }

    public function inTransaction(): bool { return false; }

    public function executeStatement(string $query, array $params): void {
        $this->executedSql[] = ['query' => $query, 'params' => $params];
        if (!str_starts_with(strtoupper(ltrim($query)), 'UPDATE RECEIPTS SET')) return;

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

// Existing installations acquire only the new nullable column, without a backfill.
$migrationDb = new ReceiptPaidAtPDO(paymentPaidAtReceipt('unpaid', null), ['payment_status']);
new ReceiptRepository($migrationDb);
paymentPaidAtAssert(
    $migrationDb->schemaChanges === [
        'ALTER TABLE receipts ADD COLUMN payment_status_paid_at DATETIME(3) DEFAULT NULL AFTER payment_status',
    ],
    'The non-destructive migration should add only the nullable payment transition timestamp'
);
$ddl = file_get_contents(__DIR__ . '/../database_receipts.sql');
paymentPaidAtAssert(
    is_string($ddl) && preg_match('/payment_status_paid_at\s+DATETIME\(3\)\s+DEFAULT NULL/i', $ddl) === 1,
    'Fresh-install schema must define payment_status_paid_at as nullable DATETIME(3)'
);
echo "PASS: schema migration and fresh-install DDL\n";

// Schema observations must not leak from one PDO connection to another.
$cacheWarmDb = new ReceiptPaidAtPDO(paymentPaidAtReceipt('unpaid', null));
new ReceiptRepository($cacheWarmDb);
$otherLegacyDb = new ReceiptPaidAtPDO(paymentPaidAtReceipt('unpaid', null), []);
new ReceiptRepository($otherLegacyDb);
paymentPaidAtAssert(
    $otherLegacyDb->schemaChanges === [
        'ALTER TABLE receipts ADD COLUMN payment_status VARCHAR(20) DEFAULT NULL AFTER payout_status',
        'ALTER TABLE receipts ADD COLUMN payment_status_paid_at DATETIME(3) DEFAULT NULL AFTER payment_status',
    ],
    'A schema check on one PDO must not suppress either migration on another PDO'
);
echo "PASS: schema assurance is isolated per PDO\n";

// The direct GET lookup must add a missing timestamp column before its SELECT.
$legacyGetReceipt = paymentPaidAtReceipt('paid', null);
unset($legacyGetReceipt['payment_status_paid_at']);
$legacyGetDb = new ReceiptPaidAtPDO($legacyGetReceipt, ['payment_status']);
$legacyGetRecord = ReceiptRepository::findByIdReadOnly($legacyGetDb, 41);
$paidAtAlter = 'ALTER TABLE receipts ADD COLUMN payment_status_paid_at DATETIME(3) DEFAULT NULL AFTER payment_status';
$paidAtAlterIndex = array_search(['exec', $paidAtAlter], $legacyGetDb->operations, true);
$getSelectIndex = array_search(
    ['prepare', 'SELECT * FROM receipts WHERE id = :id AND deleted_at IS NULL LIMIT 1'],
    $legacyGetDb->operations,
    true
);
paymentPaidAtAssert(
    $legacyGetDb->schemaChanges === [$paidAtAlter]
        && $paidAtAlterIndex !== false
        && $getSelectIndex !== false
        && $paidAtAlterIndex < $getSelectIndex,
    'Direct GET must run the nullable-column migration before preparing its SELECT'
);
paymentPaidAtAssert(
    is_array($legacyGetRecord)
        && array_key_exists('payment_status_paid_at', $legacyGetRecord)
        && $legacyGetRecord['payment_status_paid_at'] === null,
    'Direct GET must return the new nullable timestamp field for a legacy receipt'
);
$legacyGetWrites = array_filter($legacyGetDb->executedSql, function ($entry) {
    $sql = strtoupper(ltrim($entry['query']));
    return str_starts_with($sql, 'INSERT')
        || str_starts_with($sql, 'UPDATE')
        || str_starts_with($sql, 'DELETE');
});
paymentPaidAtAssert(
    $legacyGetWrites === [],
    'Direct GET schema assurance must not write receipt or financial records'
);
echo "PASS: direct GET migrates a legacy schema before reading\n";

// A failed migration must abort before preparing a receipt read or returning a record.
$failedGetReceipt = paymentPaidAtReceipt('paid', null);
unset($failedGetReceipt['payment_status_paid_at']);
$failedGetDb = new ReceiptPaidAtPDO($failedGetReceipt, ['payment_status']);
$failedGetDb->failSchemaChanges = true;
$failedGetError = null;
try {
    ReceiptRepository::findByIdReadOnly($failedGetDb, 41);
} catch (RuntimeException $e) {
    $failedGetError = $e;
}
paymentPaidAtAssert($failedGetError instanceof RuntimeException, 'Direct GET must fail when the required schema migration fails');
paymentPaidAtAssert(
    $failedGetDb->preparedSql === [] && $failedGetDb->executedSql === []
        && $failedGetDb->receipt === $failedGetReceipt,
    'Migration failure must not issue a SELECT, mutate receipt data, or report a successful record'
);
echo "PASS: direct GET safely aborts after migration failure\n";

// List and search must use the same schema guard and stop before their data queries on failure.
$collectionReadRoutes = [
    'list' => ['../api/entities/receipts/list.php', '$repo->findAll('],
    'search' => ['../api/entities/receipts/search.php', '$repo->search('],
];
foreach ($collectionReadRoutes as $routeName => [$routePath, $readCall]) {
    $routeSource = file_get_contents(__DIR__ . '/' . $routePath);
    $guardPosition = is_string($routeSource)
        ? strpos($routeSource, '$repo->requirePaymentStatusPaidAtColumn();')
        : false;
    $readPosition = is_string($routeSource) ? strpos($routeSource, $readCall) : false;
    paymentPaidAtAssert(
        is_string($routeSource)
            && $guardPosition !== false
            && $readPosition !== false
            && $guardPosition < $readPosition
            && str_contains($routeSource, 'catch (Throwable $e)')
            && str_contains($routeSource, "jsonError('خطأ في الخادم', 500)"),
        "$routeName endpoint must guard before reading and map schema failure to generic HTTP 500"
    );

    $routeDb = new ReceiptPaidAtPDO(paymentPaidAtReceipt('unpaid', null), ['payment_status']);
    $routeDb->failSchemaChanges = true;
    $routeRepo = new ReceiptRepository($routeDb);
    $routeError = null;
    try {
        $routeRepo->requirePaymentStatusPaidAtColumn();
    } catch (RuntimeException $e) {
        $routeError = $e;
    }
    paymentPaidAtAssert(
        $routeError instanceof RuntimeException
            && $routeDb->preparedSql === []
            && $routeDb->executedSql === [],
        "$routeName must abort without preparing or executing its receipt query after schema failure"
    );
    echo "PASS: $routeName rejects a failed payment timestamp schema assurance\n";
}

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
foreach ($transitionCases as [$label, $previousStatus, $previousPaidAt, $targetStatus, $changed]) {
    $db = new ReceiptPaidAtPDO(paymentPaidAtReceipt($previousStatus, $previousPaidAt));
    $repo = new ReceiptRepository($db);
    $before = new DateTimeImmutable('now', new DateTimeZone('Africa/Cairo'));
    $result = $repo->transitionReceiptPaymentStatus(41, $targetStatus, 'test-user', $treasury, $ledger, $owner);
    $after = new DateTimeImmutable('now', new DateTimeZone('Africa/Cairo'));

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
            ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $rawPaidAt, new DateTimeZone('Africa/Cairo'))
            : false;
        paymentPaidAtAssert($paidAt instanceof DateTimeImmutable, 'A real transition to paid should store millisecond precision');
        paymentPaidAtAssert($paidAt >= $before && $paidAt <= $after, 'The paid timestamp should be the current Cairo time');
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
    $rowResult = $rowRepo->updateRowDisbursementStatus(41, 'stable-row-1', $rowStatus, 'test-user');
    paymentPaidAtAssert(($rowResult['code'] ?? null) === ReceiptRepository::RESULT_OK, 'Row-level status update should succeed');
    paymentPaidAtAssert(
        $rowDb->receipt['payment_status_paid_at'] === $rowPaidAt,
        'Row-level status changes must preserve the receipt payment timestamp'
    );
    paymentPaidAtAssert(
        ($rowResult['row']['disbursement_status'] ?? null) === $rowStatus,
        'Row-level disbursement status should still transition normally'
    );
}
echo "PASS: row-level disbursement status independence\n";
