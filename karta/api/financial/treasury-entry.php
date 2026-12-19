<?php
/**
 * POST /api/financial/treasury-entry.php
 *
 * Atomic: BEGIN → create treasury entry + optional ledger entry
 *         + advance allocation (salfa only) → COMMIT
 */

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../api/middleware/auth.php';
require_once __DIR__ . '/../../repositories/TreasuryRepository2.php';
require_once __DIR__ . '/../../repositories/VehicleLedgerRepository.php';
require_once __DIR__ . '/../../repositories/ReceiptRepository.php';
require_once __DIR__ . '/../../core/versionTracker.php';

if (!isMethod('POST')) jsonMethodNotAllowed('POST');

$body = requireJsonBody();
$username = $authUser['username'];

$submittedRefType = $body['reference_type'] ?? '';
$submittedEffect  = $body['effect'] ?? '';
if (in_array($submittedRefType, [ReceiptRepository::REF_TYPE_ROW_DISBURSEMENT, ReceiptRepository::REF_TYPE_RECEIPT_PAYMENT], true)
    || in_array($submittedEffect, ['row_disbursement', 'receipt_payout'], true)
) {
    jsonError('لا يمكن إنشاء حركة خزنة مرتبطة بحالة صرف أو دفع إيصال من شاشة الخزنة مباشرة', 400);
}

// ─── Isolated branch: Independent Owner Deduction (تنزيل) ───────────────────────
// Never enters generic creation or salfa allocation logic.
if ($submittedEffect === 'owner_deduction' || $submittedRefType === 'owner_deduction') {
    if ($submittedEffect !== 'owner_deduction' || $submittedRefType !== 'owner_deduction') {
        jsonError('بيانات نوع التنزيل أو المرجع غير متسقة', 400);
    }
    if (($body['type'] ?? '') !== 'withdraw') {
        jsonError('عملية التنزيل يجب أن تكون سحبًا من الخزنة', 400);
    }
    if (($body['account_type'] ?? 'cash') !== 'cash') {
        jsonError('عملية التنزيل يجب أن تكون من الخزنة النقدية', 400);
    }

    $rawAmount = $body['amount'] ?? null;
    $isStrictInt = is_int($rawAmount) || (is_string($rawAmount) && preg_match('/^\d+$/', $rawAmount) === 1);
    $amountCents = $isStrictInt ? intval($rawAmount) : 0;
    if (!$isStrictInt || $amountCents <= 0) {
        jsonError('المبلغ يجب أن يكون عددًا صحيحًا أكبر من صفر بالقروش', 400);
    }

    $date = trim((string)($body['date'] ?? ''));
    if ($date === '' || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $dm) !== 1
        || !checkdate(intval($dm[2]), intval($dm[3]), intval($dm[1]))
    ) {
        jsonError('التاريخ غير صالح أو مطلوب', 400);
    }

    $refId = trim((string)($body['reference_id'] ?? ''));
    if ($refId === '' || strlen($refId) > 100) {
        jsonError('معرف المرجع مطلوب لعملية التنزيل', 400);
    }

    $rawNote = trim((string)($body['note'] ?? ''));
    $treasuryNote = $rawNote !== '' ? $rawNote : 'تنزيل';
    $ledgerNote = ($rawNote === '' || $rawNote === 'خصم' || $rawNote === 'تنزيل')
        ? 'تنزيل'
        : (strpos($rawNote, 'تنزيل — ') === 0 ? $rawNote : (strpos($rawNote, 'خصم — ') === 0 ? 'تنزيل — ' . substr($rawNote, strlen('خصم — ')) : 'تنزيل — ' . $rawNote));

    $appliedAt = trim((string)($body['applied_at'] ?? ''));
    if ($appliedAt === '') {
        $appliedAt = nowEgypt();
    }

    $rawClientId = $body['client_id'] ?? null;
    if ($rawClientId === '') $rawClientId = null;
    $rawClientType = $body['client_type'] ?? null;
    if ($rawClientType === '') $rawClientType = null;
    $rawClientName = trim((string)($body['client_name'] ?? ''));
    $hasLedgerOp = array_key_exists('ledger_op', $body) && $body['ledger_op'] !== null;

    if ($rawClientId === null) {
        // Case B: Unknown typed name — treasury entry only
        if ($rawClientType !== null) {
            jsonError('لا يمكن تحديد نوع العميل بدون معرف المالك', 400);
        }
        if ($hasLedgerOp) {
            jsonError('لا يمكن إنشاء قيد دفتر بدون مالك مسجل ومعتمد', 400);
        }
        if ($rawClientName === '') {
            jsonError('الشخص مطلوب', 400);
        }
    } else {
        // Case A: Registered owner — validate identity & ledger consistency
        if (!is_int($rawClientId) && !(is_string($rawClientId) && preg_match('/^[1-9]\d*$/', $rawClientId) === 1)) {
            jsonError('معرف المالك غير صالح', 400);
        }
        if ($rawClientType !== 'owner') {
            jsonError('نوع العميل لعملية التنزيل المرتبط بحساب يجب أن يكون مالكًا', 400);
        }
        if ($hasLedgerOp) {
            if (!is_array($body['ledger_op'])) {
                jsonError('بيانات قيد الدفتر غير صالحة', 400);
            }
            $lo = $body['ledger_op'];
            if (array_key_exists('client_id', $lo) && strval($lo['client_id']) !== strval($rawClientId)) {
                jsonError('تعارض في معرف المالك بين الخزنة والدفتر', 400);
            }
            if (array_key_exists('client_type', $lo) && $lo['client_type'] !== 'owner') {
                jsonError('تعارض في نوع العميل بين الخزنة والدفتر', 400);
            }
            if (array_key_exists('type', $lo) && $lo['type'] !== 'withdraw') {
                jsonError('تعارض في اتجاه الحركة بين الخزنة والدفتر', 400);
            }
            if (array_key_exists('effect', $lo) && $lo['effect'] !== 'owner_deduction') {
                jsonError('تعارض في نوع العملية بين الخزنة والدفتر', 400);
            }
            if (array_key_exists('reference_type', $lo) && $lo['reference_type'] !== 'owner_deduction') {
                jsonError('تعارض في نوع المرجع بين الخزنة والدفتر', 400);
            }
            if (array_key_exists('reference_id', $lo) && trim((string)$lo['reference_id']) !== $refId) {
                jsonError('تعارض في معرف المرجع بين الخزنة والدفتر', 400);
            }
            if (array_key_exists('amount', $lo)) {
                $loRawAmt = $lo['amount'];
                $loStrictInt = is_int($loRawAmt) || (is_string($loRawAmt) && preg_match('/^\d+$/', $loRawAmt) === 1);
                if (!$loStrictInt || intval($loRawAmt) !== $amountCents) {
                    jsonError('تعارض في المبلغ بين الخزنة والدفتر', 400);
                }
            }
        }
    }

    try {
        $db = getDB();
        $treasuryRepo = new TreasuryRepo($db);
        $ledgerRepo = new VehicleLedgerRepository($db);

        $db->beginTransaction();
        try {
            // Prevent duplicate active deduction with same reference_id
            $dupTStmt = $db->prepare(
                'SELECT id FROM treasury WHERE username = :u AND reference_type = :rt AND reference_id = :rid AND deleted_at IS NULL LIMIT 1 FOR UPDATE'
            );
            $dupTStmt->execute([':u' => $username, ':rt' => 'owner_deduction', ':rid' => $refId]);
            if ($dupTStmt->fetch()) {
                $db->rollBack();
                jsonError('تم تسجيل عملية التنزيل هذه بالفعل', 409);
            }

            $ownerRow = null;
            if ($rawClientId !== null) {
                $ownerStmt = $db->prepare(
                    'SELECT * FROM vehicle_owners WHERE id = :id AND username = :u AND deleted_at IS NULL LIMIT 1 FOR UPDATE'
                );
                $ownerStmt->execute([':id' => intval($rawClientId), ':u' => $username]);
                $ownerRow = $ownerStmt->fetch();
                if (!$ownerRow) {
                    $db->rollBack();
                    jsonError('المالك غير موجود أو غير مسموح به', 400);
                }
                if (($ownerRow['owner_type'] ?? 'owner') === 'broker') {
                    $db->rollBack();
                    jsonError('لا يمكن ربط عملية التنزيل بسِمسار', 400);
                }
                if (trim((string)($ownerRow['name'] ?? '')) === '') {
                    $db->rollBack();
                    jsonError('بيانات المالك غير صالحة', 400);
                }
            }

            $finalClientId = $ownerRow ? strval($ownerRow['id']) : null;
            $finalClientType = $ownerRow ? 'owner' : null;
            $finalClientName = $ownerRow ? (string)$ownerRow['name'] : $rawClientName;

            $treasuryEntry = $treasuryRepo->create([
                'username'       => $username,
                'type'           => 'withdraw',
                'effect'         => 'owner_deduction',
                'account_type'   => 'cash',
                'amount'         => $amountCents,
                'reference_type' => 'owner_deduction',
                'reference_id'   => $refId,
                'client_id'      => $finalClientId,
                'client_type'    => $finalClientType,
                'client_name'    => $finalClientName,
                'date'           => $date,
                'applied_at'     => $appliedAt,
                'description'    => 'تنزيل',
                'note'           => $treasuryNote,
                'is_reversed'    => 0,
            ]);

            $ledgerEntry = null;
            if ($ownerRow) {
                $ledgerEntry = $ledgerRepo->create([
                    'username'       => $username,
                    'client_id'      => $finalClientId,
                    'client_type'    => 'owner',
                    'client_name'    => $finalClientName,
                    'vehicle_id'     => null,
                    'vehicle_plate'  => null,
                    'type'           => 'withdraw',
                    'effect'         => 'owner_deduction',
                    'amount'         => $amountCents,
                    'reference_type' => 'owner_deduction',
                    'reference_id'   => $refId,
                    'date'           => $date,
                    'applied_at'     => $appliedAt,
                    'note'           => $ledgerNote,
                    'is_reversed'    => 0,
                ]);
            }

            $bumps = ['treasury'];
            if ($ledgerEntry) $bumps[] = 'vehicle_ledger';
            bumpVersions($db, $bumps);
            $db->commit();
            jsonSuccess([
                'treasury'        => $treasuryEntry,
                'ledger'          => $ledgerEntry,
                'advance_receipt' => null,
            ], 'تم الإنشاء بنجاح', 201);

        } catch (Exception $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    } catch (Exception $e) {
        error_log('[FINANCIAL TREASURY-ENTRY OWNER_DEDUCTION] ' . $e->getMessage());
        jsonError($e->getMessage(), 500);
    }
}

try {
    $db = getDB();
    $treasuryRepo = new TreasuryRepo($db);
    $ledgerRepo = new VehicleLedgerRepository($db);
    $receiptRepo = new ReceiptRepository($db);

    $db->beginTransaction();
    try {
        // Create treasury entry
        $body['username'] = $username;
        $treasuryEntry = $treasuryRepo->create($body);

        // Optional: create linked ledger entry
        $ledgerEntry = null;
        if (!empty($body['ledger_op']) && is_array($body['ledger_op'])) {
            $body['ledger_op']['username'] = $username;
            $body['ledger_op']['reference_id'] = $body['ledger_op']['reference_id'] ?? $body['reference_id'] ?? null;
            $ledgerEntry = $ledgerRepo->create($body['ledger_op']);
        }

        // Advance allocation: if this is a salfa for a client,
        // reduce 'paid' on the latest unpaid receipt for that client.
        // Store the target receipt ID on the treasury entry so that
        // edit/delete can reverse the EXACT same receipt later.
        $advanceReceipt = null;
        $effect = $body['effect'] ?? '';
        $clientId = $body['client_id'] ?? null;
        if ($effect === 'salfa' && $clientId) {
            $unpaid = $receiptRepo->findAll($username, [
                'client_id' => $clientId,
                'payment_status' => 'unpaid',
            ]);
            // findAll returns ORDER BY created_at DESC → first = latest
            if (!empty($unpaid)) {
                $target = $unpaid[0];
                $targetId = intval($target['id']);
                $advanceAmount = intval($body['amount'] ?? 0);
                $currentPaid = intval($target['paid'] ?? 0);
                $newPaid = max(0, $currentPaid - $advanceAmount);
                $receiptRepo->updateReceipt($targetId, [
                    'paid' => $newPaid,
                ], $username);
                // Store target receipt ID on the treasury entry for future reversal
                $treasuryRepo->update(intval($treasuryEntry['id']), [
                    'receipt_number' => strval($targetId),
                ], $username);
                $advanceReceipt = ['id' => $targetId, 'old_paid' => $currentPaid, 'new_paid' => $newPaid];
            }
        }

        $bumps = ['treasury'];
        if ($ledgerEntry) $bumps[] = 'vehicle_ledger';
        if ($advanceReceipt) $bumps[] = 'receipts';
        bumpVersions($db, $bumps);
        $db->commit();
        jsonSuccess([
            'treasury' => $treasuryEntry,
            'ledger' => $ledgerEntry,
            'advance_receipt' => $advanceReceipt,
        ], 'تم الإنشاء بنجاح', 201);

    } catch (Exception $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
} catch (Exception $e) {
    error_log('[FINANCIAL TREASURY-ENTRY] ' . $e->getMessage());
    jsonError($e->getMessage(), 500);
}


