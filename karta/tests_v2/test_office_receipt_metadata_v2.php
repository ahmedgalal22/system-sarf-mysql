<?php
// Standalone: php karta/tests_v2/test_office_receipt_metadata_v2.php (no DB/bootstrap).
require_once __DIR__ . '/../repositories/ReceiptRepository.php';

$note = new ReflectionMethod(ReceiptRepository::class, 'officeRowCreditNote');
if (PHP_VERSION_ID < 80100) $note->setAccessible(true);
$label = 'إضافة رصيد - قيمة كارتة';
foreach ([
    'Arabic name' => ['منى علي', $label . ' منى علي'],
    'empty string' => ['', $label],
    'ordinary spaces' => ['   ', $label],
    'nonbreaking spaces' => ["\u{00A0}\u{00A0}", $label],
    'mixed outer whitespace' => [" \u{00A0}\tمنى  علي\u{00A0} ", $label . ' منى  علي'],
] as $case => [$name, $expected]) {
    if ($note->invoke(null, ['client_name' => $name]) !== $expected) {
        throw new RuntimeException("Incorrect office credit note: $case");
    }
    echo "PASS: $case\n";
}

// Guard the GET's choice of read path, then verify it performs only a SELECT with no schema DDL.
$get = file_get_contents(__DIR__ . '/../api/entities/receipts/get.php');
if (!str_contains($get, 'ReceiptRepository::findByIdReadOnly(getDB(), $id)') || str_contains($get, 'new ReceiptRepository')) {
    throw new RuntimeException('Receipt GET must use the tested read-only repository lookup');
}
$db = new class extends PDO {
    public array $sql = [];
    public function __construct() {}
    public function query(string $query, ?int $fetchMode = null, ...$args): PDOStatement|false {
        $this->sql[] = $query;
        throw new RuntimeException('Unexpected non-prepared query / schema inspection: ' . $query);
    }
    public function exec(string $statement): int|false {
        $this->sql[] = $statement;
        throw new RuntimeException('Unexpected schema/DDL exec: ' . $statement);
    }
    public function inTransaction(): bool { return false; }
    public function prepare(string $query, array $options = []): PDOStatement {
        $this->sql[] = $query;
        return new class extends PDOStatement {
            public function execute(?array $params = null): bool {
                if ($params !== [':id' => 41]) throw new RuntimeException('Wrong receipt ID binding');
                return true;
            }
            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
                return ['id' => 41, 'client_name' => 'منى علي', 'rows' => '[]', 'payment_status_paid_at' => null];
            }
        };
    }
};
$record = ReceiptRepository::findByIdReadOnly($db, 41);
$expectedSql = [
    'SELECT * FROM receipts WHERE id = :id AND deleted_at IS NULL LIMIT 1',
];
$recordWrites = array_filter($db->sql, function (string $query): bool {
    $sql = strtoupper(ltrim($query));
    return str_starts_with($sql, 'INSERT')
        || str_starts_with($sql, 'UPDATE')
        || str_starts_with($sql, 'DELETE')
        || str_starts_with($sql, 'ALTER')
        || str_starts_with($sql, 'SHOW');
});
if ($db->sql !== $expectedSql
    || $record !== ['id' => 41, 'client_name' => 'منى علي', 'rows' => [], 'payment_status_paid_at' => null, 'payment_status' => 'unpaid']
    || $recordWrites !== []) {
    throw new RuntimeException('Receipt GET must only SELECT and normalize receipt data without schema DDL');
}
echo "PASS: read-only receipt GET lookup\n";
