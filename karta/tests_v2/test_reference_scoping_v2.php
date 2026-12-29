<?php
/**
 * User-scoped Treasury/Ledger reference lookup & reversal — DB integration tests.
 *
 * Run under XAMPP (PHP CLI + MariaDB, configured via karta/config/database.php):
 *   php karta/tests_v2/test_reference_scoping_v2.php
 *
 * Covers:
 *   1. A user can look up their own reference.
 *   2. A user cannot retrieve another user's row through the scoped method.
 *   3. A forged/cross-user reference cannot reverse another user's row.
 *   4. Reversal affects only the authenticated user's matching rows.
 *   5. Unexpected affected-row counts (0 / repeat) are handled safely.
 *   6. Legitimate same-user reversal behavior is unchanged.
 * Plus: syncOfficeDeductionsForReceipt internal reverse is user-scoped.
 * Regression additions: (A) multi-row reversal n>1 incl. multi-group office
 * sync reverse, (B) soft-deleted rows excluded/untouched, (C) already-
 * reversed + active mixed fixture, (D) cross-user getActiveByReferenceForUser,
 * (E) strong-form treasury cross-user lookup with a real user-A fixture.
 *
 * Everything runs inside a single transaction that is ALWAYS rolled back,
 * so no fixture rows are persisted.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../repositories/TreasuryRepository2.php';
require_once __DIR__ . '/../repositories/VehicleLedgerRepository.php';
require_once __DIR__ . '/../repositories/OfficeRepository.php';

$passed = 0;
function refScopeAssert(bool $condition, string $message): void {
    global $passed;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $passed++;
    echo "PASS: {$message}\n";
}

/** Count rows in a result set whose is_reversed flag equals $flag. */
function refScopeCountWithFlag(array $rows, int $flag): int {
    $count = 0;
    foreach ($rows as $row) {
        if ((int)($row['is_reversed'] ?? 0) === $flag) {
            $count++;
        }
    }
    return $count;
}

/** Find a row by integer id inside a result set, or null. */
function refScopeFindById(array $rows, int $id): ?array {
    foreach ($rows as $row) {
        if ((int)($row['id'] ?? 0) === $id) {
            return $row;
        }
    }
    return null;
}

$A = 'refscopecase_a';
$B = 'refscopecase_b';
$REF = 'refscopecase-ref-1';
$REF_ONLY_A = 'refscopecase-ref-a';
$RCPT = '990001';

$db = getDB();
$treasuryRepo = new TreasuryRepo($db);
$ledgerRepo = new VehicleLedgerRepository($db);
$officeRepo = new OfficeRepository($db);

$db->beginTransaction();
try {
    // ── Fixtures ──────────────────────────────────────────────────────────
    foreach ([$A, $B] as $user) {
        $treasuryRepo->create([
            'username' => $user, 'type' => 'deposit', 'effect' => null,
            'account_type' => 'cash', 'amount' => 1000,
            'reference_type' => 'receipt', 'reference_id' => $REF,
            'client_id' => '1', 'client_type' => 'owner', 'client_name' => 'Holder',
            'date' => '2026-01-01',
        ]);
        $ledgerRepo->create([
            'username' => $user, 'client_id' => '1', 'client_type' => 'owner',
            'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
            'amount' => 1000, 'reference_type' => 'receipt',
            'reference_id' => $REF, 'date' => '2026-01-01',
        ]);
    }
    $ledgerRepo->create([
        'username' => $A, 'client_id' => '1', 'client_type' => 'owner',
        'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
        'amount' => 2000, 'reference_type' => 'receipt',
        'reference_id' => $REF_ONLY_A, 'date' => '2026-01-01',
    ]);
    // (E) Strong-form treasury fixture: user A really has a treasury row under
    // REF_ONLY_A, so user-B queries below prove withholding, not emptiness.
    $treasuryRepo->create([
        'username' => $A, 'type' => 'deposit', 'effect' => null,
        'account_type' => 'cash', 'amount' => 2000,
        'reference_type' => 'receipt', 'reference_id' => $REF_ONLY_A,
        'client_id' => '1', 'client_type' => 'owner', 'client_name' => 'Holder',
        'date' => '2026-01-01',
    ]);

    // ── (1) Own-reference lookup ──────────────────────────────────────────
    $own = $ledgerRepo->getByReferenceForUser($A, $REF);
    refScopeAssert(count($own) === 1 && $own[0]['username'] === $A, '(1) ledger: user A retrieves own reference row');
    $ownT = $treasuryRepo->getByReferenceForUser($A, $REF);
    refScopeAssert(count($ownT) === 1 && $ownT[0]['username'] === $A, '(1) treasury: user A retrieves own reference row');

    // ── (2) Cross-user lookup returns nothing ─────────────────────────────
    refScopeAssert(count($ledgerRepo->getByReferenceForUser($B, $REF_ONLY_A)) === 0, '(2) ledger: user B cannot retrieve A-only reference');
    refScopeAssert(count($treasuryRepo->getByReferenceForUser($B, $REF_ONLY_A)) === 0, '(2) treasury: user B cannot retrieve A-only reference');
    refScopeAssert(count($treasuryRepo->getByReferenceForUser($A, $REF_ONLY_A)) === 1, '(2) treasury control: user A retrieves own A-only reference row');

    // ── (3) Forged cross-user reversal is a no-op ─────────────────────────
    $forged = $ledgerRepo->reverseByReferenceForUser($B, $REF_ONLY_A, 'receipt');
    refScopeAssert($forged === 0, '(3) forged cross-user ledger reverse affects 0 rows');
    $stillActive = $ledgerRepo->getByReferenceForUser($A, $REF_ONLY_A);
    refScopeAssert((int)$stillActive[0]['is_reversed'] === 0, '(3) A ledger row remains active after forged reverse');
    $forgedT = $treasuryRepo->reverseByReferenceForUser($B, $REF_ONLY_A, 'receipt');
    refScopeAssert($forgedT === 0, '(3) forged cross-user treasury reverse affects 0 rows');
    $stillActiveT = $treasuryRepo->getByReferenceForUser($A, $REF_ONLY_A);
    refScopeAssert(count($stillActiveT) === 1 && (int)$stillActiveT[0]['is_reversed'] === 0, '(3) A treasury row remains active after forged reverse');

    // ── (4) Same-user reversal affects only that user (shared reference) ──
    $revA = $ledgerRepo->reverseByReferenceForUser($A, $REF, 'receipt');
    refScopeAssert($revA === 1, '(4) same-user ledger reverse affects exactly 1 row');
    $bRow = $ledgerRepo->getByReferenceForUser($B, $REF);
    refScopeAssert((int)$bRow[0]['is_reversed'] === 0, '(4) other user row with same reference untouched');
    $revAT = $treasuryRepo->reverseByReferenceForUser($A, $REF, 'receipt');
    refScopeAssert($revAT === 1, '(4) same-user treasury reverse affects exactly 1 row');
    $bRowT = $treasuryRepo->getByReferenceForUser($B, $REF);
    refScopeAssert((int)$bRowT[0]['is_reversed'] === 0, '(4) other user treasury row untouched');

    // ── (5) Unexpected counts are safe ────────────────────────────────────
    refScopeAssert($ledgerRepo->reverseByReferenceForUser($A, $REF, 'receipt') === 0, '(5) repeat reverse is a safe no-op (0 rows)');
    refScopeAssert($ledgerRepo->reverseByReferenceForUser($A, 'refscopecase-missing', 'receipt') === 0, '(5) unknown reference reverse is a safe no-op (0 rows)');
    refScopeAssert($treasuryRepo->reverseByReferenceForUser($B, $REF_ONLY_A, 'receipt') === 0, '(5) cross-user treasury reverse with no own rows = 0');

    // ── (6) Legitimate same-user behavior preserved ───────────────────────
    $after = $ledgerRepo->getByReferenceForUser($A, $REF);
    refScopeAssert(count($after) === 1 && (int)$after[0]['is_reversed'] === 1 && $after[0]['reversed_by'] === $A, '(6) reversed row still retrievable by owner, flagged reversed_by');
    refScopeAssert(count($ledgerRepo->getActiveByReferenceForUser($A, $REF, 'receipt')) === 0, '(6) no active rows remain for reversed reference');

    // ── (A) Multi-row reversal (n=2) for both repositories ────────────────
    $REF_MULTI = 'refscopecase-ref-multi';
    foreach ([$A, $B] as $user) {
        for ($i = 0; $i < 2; $i++) {
            $treasuryRepo->create([
                'username' => $user, 'type' => 'deposit', 'effect' => null,
                'account_type' => 'cash', 'amount' => 1000,
                'reference_type' => 'receipt', 'reference_id' => $REF_MULTI,
                'client_id' => '1', 'client_type' => 'owner', 'client_name' => 'Holder',
                'date' => '2026-01-01',
            ]);
            $ledgerRepo->create([
                'username' => $user, 'client_id' => '1', 'client_type' => 'owner',
                'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
                'amount' => 1000, 'reference_type' => 'receipt',
                'reference_id' => $REF_MULTI, 'date' => '2026-01-01',
            ]);
        }
    }
    $revMultiL = $ledgerRepo->reverseByReferenceForUser($A, $REF_MULTI, 'receipt');
    refScopeAssert($revMultiL === 2, '(A) ledger multi-row reverse affects exactly 2 rows');
    $multiAL = $ledgerRepo->getByReferenceForUser($A, $REF_MULTI);
    refScopeAssert(count($multiAL) === 2 && refScopeCountWithFlag($multiAL, 1) === 2, '(A) ledger: both user-A rows reversed');
    refScopeAssert(count($ledgerRepo->getActiveByReferenceForUser($A, $REF_MULTI, 'receipt')) === 0, '(A) ledger: no active user-A rows remain for multi ref');
    $multiBL = $ledgerRepo->getByReferenceForUser($B, $REF_MULTI);
    refScopeAssert(count($multiBL) === 2 && refScopeCountWithFlag($multiBL, 0) === 2, '(A) ledger: both user-B rows remain active');
    $revMultiT = $treasuryRepo->reverseByReferenceForUser($A, $REF_MULTI, 'receipt');
    refScopeAssert($revMultiT === 2, '(A) treasury multi-row reverse affects exactly 2 rows');
    $multiAT = $treasuryRepo->getByReferenceForUser($A, $REF_MULTI);
    refScopeAssert(count($multiAT) === 2 && refScopeCountWithFlag($multiAT, 1) === 2, '(A) treasury: both user-A rows reversed');
    refScopeAssert(count($treasuryRepo->getActiveByReferenceForUser($A, $REF_MULTI, 'receipt')) === 0, '(A) treasury: no active user-A rows remain for multi ref');
    $multiBT = $treasuryRepo->getByReferenceForUser($B, $REF_MULTI);
    refScopeAssert(count($multiBT) === 2 && refScopeCountWithFlag($multiBT, 0) === 2, '(A) treasury: both user-B rows remain active');

    // ── (B) Soft-deleted rows excluded from lookup and untouched ───────────
    $REF_DELETED = 'refscopecase-ref-deleted';
    $deletedLedgerRow = $ledgerRepo->create([
        'username' => $A, 'client_id' => '1', 'client_type' => 'owner',
        'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
        'amount' => 1000, 'reference_type' => 'receipt',
        'reference_id' => $REF_DELETED, 'date' => '2026-01-01',
    ]);
    $db->prepare('UPDATE vehicle_ledger SET deleted_at = NOW(3) WHERE id = :id')
        ->execute([':id' => (int)$deletedLedgerRow['id']]);
    $ledgerRepo->create([
        'username' => $A, 'client_id' => '1', 'client_type' => 'owner',
        'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
        'amount' => 1000, 'reference_type' => 'receipt',
        'reference_id' => $REF_DELETED, 'date' => '2026-01-01',
    ]);
    $ledgerRepo->create([
        'username' => $B, 'client_id' => '1', 'client_type' => 'owner',
        'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
        'amount' => 1000, 'reference_type' => 'receipt',
        'reference_id' => $REF_DELETED, 'date' => '2026-01-01',
    ]);
    $onlyActiveL = $ledgerRepo->getByReferenceForUser($A, $REF_DELETED);
    refScopeAssert(count($onlyActiveL) === 1 && (int)$onlyActiveL[0]['id'] !== (int)$deletedLedgerRow['id'], '(B) ledger lookup excludes soft-deleted row');
    $revDeletedL = $ledgerRepo->reverseByReferenceForUser($A, $REF_DELETED, 'receipt');
    refScopeAssert($revDeletedL === 1, '(B) ledger reverse affects only the active row');
    $deletedCheckStmt = $db->prepare('SELECT is_reversed FROM vehicle_ledger WHERE id = :id');
    $deletedCheckStmt->execute([':id' => (int)$deletedLedgerRow['id']]);
    $deletedCheckRow = $deletedCheckStmt->fetch();
    refScopeAssert($deletedCheckRow !== false && (int)$deletedCheckRow['is_reversed'] === 0, '(B) soft-deleted ledger row reversal status unchanged');
    $bDeletedL = $ledgerRepo->getByReferenceForUser($B, $REF_DELETED);
    refScopeAssert(count($bDeletedL) === 1 && (int)$bDeletedL[0]['is_reversed'] === 0, '(B) user-B ledger row unaffected');

    $deletedTreasuryRow = $treasuryRepo->create([
        'username' => $A, 'type' => 'deposit', 'effect' => null,
        'account_type' => 'cash', 'amount' => 1000,
        'reference_type' => 'receipt', 'reference_id' => $REF_DELETED,
        'client_id' => '1', 'client_type' => 'owner', 'client_name' => 'Holder',
        'date' => '2026-01-01',
    ]);
    $db->prepare('UPDATE treasury SET deleted_at = NOW(3) WHERE id = :id')
        ->execute([':id' => (int)$deletedTreasuryRow['id']]);
    $treasuryRepo->create([
        'username' => $A, 'type' => 'deposit', 'effect' => null,
        'account_type' => 'cash', 'amount' => 1000,
        'reference_type' => 'receipt', 'reference_id' => $REF_DELETED,
        'client_id' => '1', 'client_type' => 'owner', 'client_name' => 'Holder',
        'date' => '2026-01-01',
    ]);
    $treasuryRepo->create([
        'username' => $B, 'type' => 'deposit', 'effect' => null,
        'account_type' => 'cash', 'amount' => 1000,
        'reference_type' => 'receipt', 'reference_id' => $REF_DELETED,
        'client_id' => '1', 'client_type' => 'owner', 'client_name' => 'Holder',
        'date' => '2026-01-01',
    ]);
    $onlyActiveT = $treasuryRepo->getByReferenceForUser($A, $REF_DELETED);
    refScopeAssert(count($onlyActiveT) === 1 && (int)$onlyActiveT[0]['id'] !== (int)$deletedTreasuryRow['id'], '(B) treasury lookup excludes soft-deleted row');
    $revDeletedT = $treasuryRepo->reverseByReferenceForUser($A, $REF_DELETED, 'receipt');
    refScopeAssert($revDeletedT === 1, '(B) treasury reverse affects only the active row');
    $deletedCheckTStmt = $db->prepare('SELECT is_reversed FROM treasury WHERE id = :id');
    $deletedCheckTStmt->execute([':id' => (int)$deletedTreasuryRow['id']]);
    $deletedCheckTRow = $deletedCheckTStmt->fetch();
    refScopeAssert($deletedCheckTRow !== false && (int)$deletedCheckTRow['is_reversed'] === 0, '(B) soft-deleted treasury row reversal status unchanged');

    // ── (C) Already-reversed + active mixed fixture ────────────────────────
    $REF_MIXED = 'refscopecase-ref-mixed';
    $prevLedgerRow = $ledgerRepo->create([
        'username' => $A, 'client_id' => '1', 'client_type' => 'owner',
        'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
        'amount' => 1000, 'reference_type' => 'receipt',
        'reference_id' => $REF_MIXED, 'date' => '2026-01-01',
    ]);
    $db->prepare("UPDATE vehicle_ledger SET is_reversed = 1, reversed_at = NOW(3), reversed_by = 'refscopecase_prev' WHERE id = :id")
        ->execute([':id' => (int)$prevLedgerRow['id']]);
    $activeLedgerMixedRow = $ledgerRepo->create([
        'username' => $A, 'client_id' => '1', 'client_type' => 'owner',
        'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
        'amount' => 1000, 'reference_type' => 'receipt',
        'reference_id' => $REF_MIXED, 'date' => '2026-01-01',
    ]);
    $ledgerRepo->create([
        'username' => $B, 'client_id' => '1', 'client_type' => 'owner',
        'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
        'amount' => 1000, 'reference_type' => 'receipt',
        'reference_id' => $REF_MIXED, 'date' => '2026-01-01',
    ]);
    $mixedBeforeL = $ledgerRepo->getByReferenceForUser($A, $REF_MIXED);
    refScopeAssert(count($mixedBeforeL) === 2, '(C) ledger lookup returns both pre-reversed and active rows');
    $prevFoundL = refScopeFindById($mixedBeforeL, (int)$prevLedgerRow['id']);
    refScopeAssert($prevFoundL !== null && (int)$prevFoundL['is_reversed'] === 1 && $prevFoundL['reversed_by'] === 'refscopecase_prev', '(C) ledger pre-reversed row present with sentinel reversed_by');
    $revMixedL = $ledgerRepo->reverseByReferenceForUser($A, $REF_MIXED, 'receipt');
    refScopeAssert($revMixedL === 1, '(C) ledger reverse affects exactly the one active row');
    $mixedAfterL = $ledgerRepo->getByReferenceForUser($A, $REF_MIXED);
    $prevAfterL = refScopeFindById($mixedAfterL, (int)$prevLedgerRow['id']);
    refScopeAssert($prevAfterL !== null && $prevAfterL['reversed_by'] === 'refscopecase_prev', '(C) ledger pre-reversed row unchanged after reverse');
    $activeAfterL = refScopeFindById($mixedAfterL, (int)$activeLedgerMixedRow['id']);
    refScopeAssert($activeAfterL !== null && (int)$activeAfterL['is_reversed'] === 1 && $activeAfterL['reversed_by'] === $A, '(C) ledger active row reversed by user A');
    $mixedBL = $ledgerRepo->getByReferenceForUser($B, $REF_MIXED);
    refScopeAssert(count($mixedBL) === 1 && (int)$mixedBL[0]['is_reversed'] === 0, '(C) user-B ledger row unaffected');

    $prevTreasuryRow = $treasuryRepo->create([
        'username' => $A, 'type' => 'deposit', 'effect' => null,
        'account_type' => 'cash', 'amount' => 1000,
        'reference_type' => 'receipt', 'reference_id' => $REF_MIXED,
        'client_id' => '1', 'client_type' => 'owner', 'client_name' => 'Holder',
        'date' => '2026-01-01',
    ]);
    $db->prepare("UPDATE treasury SET is_reversed = 1, reversed_at = NOW(3), reversed_by = 'refscopecase_prev' WHERE id = :id")
        ->execute([':id' => (int)$prevTreasuryRow['id']]);
    $treasuryRepo->create([
        'username' => $A, 'type' => 'deposit', 'effect' => null,
        'account_type' => 'cash', 'amount' => 1000,
        'reference_type' => 'receipt', 'reference_id' => $REF_MIXED,
        'client_id' => '1', 'client_type' => 'owner', 'client_name' => 'Holder',
        'date' => '2026-01-01',
    ]);
    $treasuryRepo->create([
        'username' => $B, 'type' => 'deposit', 'effect' => null,
        'account_type' => 'cash', 'amount' => 1000,
        'reference_type' => 'receipt', 'reference_id' => $REF_MIXED,
        'client_id' => '1', 'client_type' => 'owner', 'client_name' => 'Holder',
        'date' => '2026-01-01',
    ]);
    $mixedBeforeT = $treasuryRepo->getByReferenceForUser($A, $REF_MIXED);
    refScopeAssert(count($mixedBeforeT) === 2, '(C) treasury lookup returns both pre-reversed and active rows');
    $revMixedT = $treasuryRepo->reverseByReferenceForUser($A, $REF_MIXED, 'receipt');
    refScopeAssert($revMixedT === 1, '(C) treasury reverse affects exactly the one active row');
    $mixedAfterT = $treasuryRepo->getByReferenceForUser($A, $REF_MIXED);
    $prevAfterT = refScopeFindById($mixedAfterT, (int)$prevTreasuryRow['id']);
    refScopeAssert($prevAfterT !== null && $prevAfterT['reversed_by'] === 'refscopecase_prev', '(C) treasury pre-reversed row unchanged after reverse');
    $mixedBT = $treasuryRepo->getByReferenceForUser($B, $REF_MIXED);
    refScopeAssert(count($mixedBT) === 1 && (int)$mixedBT[0]['is_reversed'] === 0, '(C) user-B treasury row unaffected');

    // ── (D) Cross-user getActiveByReferenceForUser ─────────────────────────
    $REF_ACTIVE = 'refscopecase-ref-active';
    $activeALedger = $ledgerRepo->create([
        'username' => $A, 'client_id' => '1', 'client_type' => 'owner',
        'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
        'amount' => 1000, 'reference_type' => 'receipt',
        'reference_id' => $REF_ACTIVE, 'date' => '2026-01-01',
    ]);
    $activeBLedger = $ledgerRepo->create([
        'username' => $B, 'client_id' => '1', 'client_type' => 'owner',
        'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
        'amount' => 1000, 'reference_type' => 'receipt',
        'reference_id' => $REF_ACTIVE, 'date' => '2026-01-01',
    ]);
    $reversedActiveLedger = $ledgerRepo->create([
        'username' => $A, 'client_id' => '1', 'client_type' => 'owner',
        'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
        'amount' => 1000, 'reference_type' => 'receipt',
        'reference_id' => $REF_ACTIVE, 'date' => '2026-01-01',
    ]);
    $db->prepare('UPDATE vehicle_ledger SET is_reversed = 1, reversed_at = NOW(3), reversed_by = :u WHERE id = :id')
        ->execute([':u' => $A, ':id' => (int)$reversedActiveLedger['id']]);
    $activeLookupA = $ledgerRepo->getActiveByReferenceForUser($A, $REF_ACTIVE, 'receipt');
    refScopeAssert(count($activeLookupA) === 1 && (int)$activeLookupA[0]['id'] === (int)$activeALedger['id'] && $activeLookupA[0]['username'] === $A, '(D) ledger active lookup returns only user-A active row');
    $activeLookupB = $ledgerRepo->getActiveByReferenceForUser($B, $REF_ACTIVE, 'receipt');
    refScopeAssert(count($activeLookupB) === 1 && (int)$activeLookupB[0]['id'] === (int)$activeBLedger['id'] && $activeLookupB[0]['username'] === $B, '(D) ledger active lookup returns only user-B active row');

    $activeATreasury = $treasuryRepo->create([
        'username' => $A, 'type' => 'deposit', 'effect' => null,
        'account_type' => 'cash', 'amount' => 1000,
        'reference_type' => 'receipt', 'reference_id' => $REF_ACTIVE,
        'client_id' => '1', 'client_type' => 'owner', 'client_name' => 'Holder',
        'date' => '2026-01-01',
    ]);
    $activeBTreasury = $treasuryRepo->create([
        'username' => $B, 'type' => 'deposit', 'effect' => null,
        'account_type' => 'cash', 'amount' => 1000,
        'reference_type' => 'receipt', 'reference_id' => $REF_ACTIVE,
        'client_id' => '1', 'client_type' => 'owner', 'client_name' => 'Holder',
        'date' => '2026-01-01',
    ]);
    $activeLookupAT = $treasuryRepo->getActiveByReferenceForUser($A, $REF_ACTIVE, 'receipt');
    refScopeAssert(count($activeLookupAT) === 1 && (int)$activeLookupAT[0]['id'] === (int)$activeATreasury['id'] && $activeLookupAT[0]['username'] === $A, '(D) treasury active lookup returns only user-A active row');
    $activeLookupBT = $treasuryRepo->getActiveByReferenceForUser($B, $REF_ACTIVE, 'receipt');
    refScopeAssert(count($activeLookupBT) === 1 && (int)$activeLookupBT[0]['id'] === (int)$activeBTreasury['id'] && $activeLookupBT[0]['username'] === $B, '(D) treasury active lookup returns only user-B active row');

    // ── syncOfficeDeductionsForReceipt internal reverse scoping ───────────
    // Empty $rows triggers only the reverse step (early return afterwards).
    foreach ([$A, $B] as $user) {
        $ledgerRepo->create([
            'username' => $user, 'client_id' => '5', 'client_type' => 'office',
            'client_name' => 'Office', 'type' => 'OFFICE_WITHDRAW_AUTO', 'effect' => null,
            'amount' => 500, 'reference_type' => 'receipt',
            'reference_id' => $RCPT, 'date' => '2026-01-01',
        ]);
    }
    $syncResult = $ledgerRepo->syncOfficeDeductionsForReceipt($A, $RCPT, 'RN-1', '2026-01-01', [], $officeRepo);
    refScopeAssert($syncResult === [], 'syncOfficeDeductionsForReceipt([] rows) returns [] after reverse step');
    $aOffice = $ledgerRepo->getByReferenceForUser($A, $RCPT);
    $bOffice = $ledgerRepo->getByReferenceForUser($B, $RCPT);
    refScopeAssert(count($aOffice) === 1 && (int)$aOffice[0]['is_reversed'] === 1, 'office sync reverse reverses requesting user deduction');
    refScopeAssert(count($bOffice) === 1 && (int)$bOffice[0]['is_reversed'] === 0, 'office sync reverse cannot touch other user deduction with same receipt reference');

    // ── (A) Multi-group office sync reverse (2 office groups per user) ──────
    // Reverse step only: empty $rows triggers the scoped reverse, then returns.
    $RCPT_MULTI = '990002';
    foreach ([$A, $B] as $user) {
        foreach (['5', '6'] as $officeClientId) {
            $ledgerRepo->create([
                'username' => $user, 'client_id' => $officeClientId, 'client_type' => 'office',
                'client_name' => 'Office', 'type' => 'OFFICE_WITHDRAW_AUTO', 'effect' => null,
                'amount' => 500, 'reference_type' => 'receipt',
                'reference_id' => $RCPT_MULTI, 'date' => '2026-01-01',
            ]);
        }
    }
    $ledgerRepo->create([
        'username' => $A, 'client_id' => '1', 'client_type' => 'owner',
        'client_name' => 'Holder', 'type' => 'deposit', 'effect' => null,
        'amount' => 700, 'reference_type' => 'receipt',
        'reference_id' => $RCPT_MULTI, 'date' => '2026-01-01',
    ]);
    $syncMultiResult = $ledgerRepo->syncOfficeDeductionsForReceipt($A, $RCPT_MULTI, 'RN-2', '2026-01-01', [], $officeRepo);
    refScopeAssert($syncMultiResult === [], '(A) multi-group sync reverse step returns [] for empty rows');
    $multiOfficeAllA = $ledgerRepo->getByReferenceForUser($A, $RCPT_MULTI);
    $officeRowsA = array_values(array_filter($multiOfficeAllA, static function ($r) { return ($r['type'] ?? '') === 'OFFICE_WITHDRAW_AUTO'; }));
    refScopeAssert(count($officeRowsA) === 2 && refScopeCountWithFlag($officeRowsA, 1) === 2, '(A) sync reverse reversed both user-A office groups');
    $multiOfficeAllB = $ledgerRepo->getByReferenceForUser($B, $RCPT_MULTI);
    refScopeAssert(count($multiOfficeAllB) === 2 && refScopeCountWithFlag($multiOfficeAllB, 0) === 2, '(A) sync reverse left both user-B office groups active');
    $depositControl = array_values(array_filter($multiOfficeAllA, static function ($r) { return ($r['type'] ?? '') === 'deposit'; }));
    refScopeAssert(count($depositControl) === 1 && (int)$depositControl[0]['is_reversed'] === 0, '(A) sync reverse left non-office control row active');

    echo "\nALL {$passed} ASSERTIONS PASSED\n";
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
        echo "Transaction rolled back — no test data persisted.\n";
    }
}
