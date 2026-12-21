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
    public int $lastId = 41;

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
        $this->operations[] = ['prepare', $query];
        $this->preparedSql[] = $query;
        return new ReceiptPaidAtStatement($this, $query);
    }

    public function lastInsertId(?string $name = null): string|false {
        return (string) $this->lastId;
    }

    public function inTransaction(): bool { return false; }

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
