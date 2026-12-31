<?php
/**
 * Hamola-row deletion regression test — DB integration test.
 *
 * Run under XAMPP (PHP CLI + MariaDB, configured via karta/config/database.php):
 *   php karta/tests_v2/test_hamola_delete_v2.php
 *
 * Regression covered:
 *   HamolaRepository::softDelete() previously bound the named placeholder
 *   :u twice in one statement (deleted_by = :u, updated_by = :u) while
 *   binding it once. With PDO::ATTR_EMULATE_PREPARES => false (native
 *   prepares, karta/config/database.php) prepare/execute throws a
 *   PDOException, which api/entities/hamola/delete.php catches and returns
 *   as the generic 500 'خطأ في الخادم' — so trash-icon deletion always failed.
 *   The fix binds two distinct placeholders (:deleted_by, :updated_by) to
 *   the same username. This test exercises softDelete() through the real
 *   application PDO configuration, so it fails on the old code and passes
 *   on the fixed code. A mocked/emulated-prepares test would not catch it.
 *
 * Also covers: logical deletion only (row remains with deleted_at set),
 * repeat delete is a no-op, and deleting user A's row leaves user B's row
 * in another office untouched. Cross-user authorization itself is enforced
 * by the endpoint (api/entities/hamola/delete.php checks the row username
 * against the session user) and is unchanged by this fix.
 *
 * Everything runs inside a single transaction that is ALWAYS rolled back,
 * so no fixture rows are persisted.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../repositories/HamolaRepository.php';
require_once __DIR__ . '/../repositories/OfficeRepository.php';

$passed = 0;
function hamolaDeleteAssert(bool $condition, string $message): void {
    global $passed;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $passed++;
    echo "PASS: {$message}\n";
}

$A = 'hamoladelete_a';
$B = 'hamoladelete_b';

$db = getDB();
$hamolaRepo = new HamolaRepository($db);
$officeRepo = new OfficeRepository($db);

$db->beginTransaction();
try {
    // ── Fixtures ──────────────────────────────────────────────────────────
    $officeA = $officeRepo->create(['username' => $A, 'name' => 'Hamola Delete Office A']);
    $officeB = $officeRepo->create(['username' => $B, 'name' => 'Hamola Delete Office B']);
    hamolaDeleteAssert((int)($officeA['id'] ?? 0) > 0 && (int)($officeB['id'] ?? 0) > 0, 'fixture: offices created for user A and user B');

    $hamolaA = $hamolaRepo->create([
        'uuid' => null,
        'office_id' => (int)$officeA['id'],
        'username' => $A,
        'loading_place' => 'HamolaDelLoadA',
        'destination_place' => 'HamolaDelDestA',
        'nolon' => 0,
        'office_amount' => 0,
        'item_type' => 'regression',
        'price' => 0,
    ]);
    $hamolaB = $hamolaRepo->create([
        'uuid' => null,
        'office_id' => (int)$officeB['id'],
        'username' => $B,
        'loading_place' => 'HamolaDelLoadB',
        'destination_place' => 'HamolaDelDestB',
        'nolon' => 0,
        'office_amount' => 0,
        'item_type' => 'regression',
        'price' => 0,
    ]);
    hamolaDeleteAssert(
        (int)($hamolaA['id'] ?? 0) > 0 && $hamolaA['username'] === $A,
        'fixture: user A hamola row created'
    );
    hamolaDeleteAssert(
        (int)($hamolaB['id'] ?? 0) > 0 && $hamolaB['username'] === $B,
        'fixture: user B hamola row in another office created'
    );

    // ── (1) Own-row soft delete succeeds under native prepares ────────────
    // Regression: on the pre-fix code this throws PDOException (HY093,
    // duplicate named placeholder :u) instead of returning true.
    $deleted = $hamolaRepo->softDelete((int)$hamolaA['id'], $A);
    hamolaDeleteAssert($deleted === true, '(1) own hamola softDelete returns true');
    hamolaDeleteAssert($hamolaRepo->getById((int)$hamolaA['id']) === null, '(1) soft-deleted row excluded from getById');
    hamolaDeleteAssert(count($hamolaRepo->getByOfficeId((int)$officeA['id'])) === 0, '(1) soft-deleted row excluded from its office list');

    // Logical deletion only: the row remains, with both audit fields set.
    $stmt = $db->prepare('SELECT deleted_at, deleted_by, updated_by FROM hamola_details WHERE id = ?');
    $stmt->execute([(int)$hamolaA['id']]);
    $row = $stmt->fetch();
    hamolaDeleteAssert($row !== false, '(1) row still exists in DB (logical deletion)');
    hamolaDeleteAssert(!empty($row['deleted_at']), '(1) deleted_at is set');
    hamolaDeleteAssert($row['deleted_by'] === $A, '(1) deleted_by = deleting username');
    hamolaDeleteAssert($row['updated_by'] === $A, '(1) updated_by = deleting username');

    // ── (2) Repeat delete is a safe no-op ─────────────────────────────────
    hamolaDeleteAssert(
        $hamolaRepo->softDelete((int)$hamolaA['id'], $A) === false,
        '(2) repeat softDelete affects 0 rows and returns false'
    );

    // ── (3) Other user/office row untouched by A delete ───────────────────
    $bStill = $hamolaRepo->getById((int)$hamolaB['id']);
    hamolaDeleteAssert(
        $bStill !== null && $bStill['username'] === $B && (int)$bStill['office_id'] === (int)$officeB['id'],
        '(3) user B hamola row in other office remains active after A delete'
    );
    $bOfficeRows = $hamolaRepo->getByOfficeId((int)$officeB['id']);
    hamolaDeleteAssert(
        count($bOfficeRows) === 1 && (int)$bOfficeRows[0]['id'] === (int)$hamolaB['id'],
        '(3) user B office list still contains its hamola row'
    );

    echo "\nALL {$passed} ASSERTIONS PASSED\n";
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
        echo "Transaction rolled back — no test data persisted.\n";
    }
}
