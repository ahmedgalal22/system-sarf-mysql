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

// ─── Isolated branch: Independent Owner Deduction (سلفة) ───────────────────────
// Never enters generic creation or salfa allocation logic.
if ($submittedEffect === 'owner_deduction' || $submittedRefType === 'owner_deduction') {
    if ($submittedEffect !== 'owner_deduction' || $submittedRefType !== 'owner_deduction') {
        jsonError('بيانات نوع السلفة أو المرجع غير متسقة', 400);
    }
    if (($body['type'] ?? '') !== 'withdraw') {
        jsonError('عملية السلفة يجب أن تكون سحبًا من الخزنة', 400);
    }
    if (($body['account_type'] ?? 'cash') !== 'cash') {
        jsonError('عملية السلفة يجب أن تكون من الخزنة النقدية', 400);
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
        jsonError('معرف المرجع مطلوب لعملية السلفة', 400);
    }

    $rawNote = trim((string)($body['note'] ?? ''));
    $treasuryNote = $rawNote !== '' ? $rawNote : 'سلفة';
    $ledgerNote = ($rawNote === '' || $rawNote === 'خصم' || $rawNote === 'سلفة')
        ? 'سلفة'
        : (strpos($rawNote, 'سلفة — ') === 0 ? $rawNote : (strpos($rawNote, 'خصم — ') === 0 ? 'سلفة — ' . substr($rawNote, strlen('خصم — ')) : 'سلفة — ' . $rawNote));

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
            jsonError('نوع العميل لعملية السلفة المرتبط بحساب يجب أن يكون مالكًا', 400);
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
                jsonError('تم تسجيل عملية السلفة هذه بالفعل', 409);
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
                'description'    => 'سلفة',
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

$parseStrictPositiveInt = static function ($value): ?int {
    if (is_int($value)) {
        return $value > 0 ? $value : null;
    }
    if (is_string($value) && preg_match('/^[1-9]\d*$/', $value) === 1) {
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $parsed === false ? null : $parsed;
    }
    return null;
};

$isValidIsoDate = static function ($value): bool {
    if (!is_string($value)) return false;
    $trimmed = trim($value);
    if ($trimmed === '' || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $dm) !== 1) {
        return false;
    }
    return checkdate(intval($dm[2]), intval($dm[3]), intval($dm[1]));
};

$allowedOps = [
    'capital_deposit'    => ['types' => ['deposit'],             'ref_type' => 'capital',            'allows_ledger' => false],
    'salfa'              => ['types' => ['withdraw'],            'ref_type' => 'salfa',              'allows_ledger' => true],
    'expense'            => ['types' => ['withdraw'],            'ref_type' => 'expense',            'allows_ledger' => false],
    'salary'             => ['types' => ['withdraw'],            'ref_type' => 'salary',             'allows_ledger' => false],
    'receipt_adjustment' => ['types' => ['deposit', 'withdraw'], 'ref_type' => 'receipt_adjustment', 'allows_ledger' => true],
];

if (!is_string($submittedEffect) || !array_key_exists($submittedEffect, $allowedOps)) {
    jsonError('نوع العملية المالية غير صالح', 400);
}
$opRule = $allowedOps[$submittedEffect];

$entryType = $body['type'] ?? null;
if (!is_string($entryType) || !in_array($entryType, $opRule['types'], true)) {
    jsonError('اتجاه الحركة غير متسق مع نوع العملية', 400);
}

if (!is_string($submittedRefType) || $submittedRefType !== $opRule['ref_type']) {
    jsonError('نوع المرجع غير متسق مع نوع العملية', 400);
}

if (($body['account_type'] ?? null) !== 'cash') {
    jsonError('نوع الحساب يجب أن يكون الخزنة النقدية', 400);
}

$amountCents = $parseStrictPositiveInt($body['amount'] ?? null);
if ($amountCents === null) {
    jsonError('المبلغ يجب أن يكون عددًا صحيحًا أكبر من صفر بالقروش', 400);
}

$rawDate = $body['date'] ?? null;
if (!$isValidIsoDate($rawDate)) {
    jsonError('التاريخ غير صالح أو مطلوب', 400);
}
$date = trim($rawDate);

$rawRefId = $body['reference_id'] ?? null;
if (!is_string($rawRefId)) {
    jsonError('معرف المرجع مطلوب', 400);
}
$refId = trim($rawRefId);
if ($refId === '' || mb_strlen($refId, 'UTF-8') > 50) {
    jsonError('معرف المرجع مطلوب ويجب ألا يتجاوز 50 حرفًا', 400);
}

if (array_key_exists('is_reversed', $body) && !in_array($body['is_reversed'], [null, false, 0, '0'], true)) {
    jsonError('لا يمكن إنشاء حركة خزنة بحالة معكوسة', 400);
}

$appliedAt = null;
if (array_key_exists('applied_at', $body) && $body['applied_at'] !== null) {
    if (!is_string($body['applied_at'])) {
        jsonError('وقت التنفيذ غير صالح', 400);
    }
    $trimmedAppliedAt = trim($body['applied_at']);
    if ($trimmedAppliedAt !== '') {
        $appliedAt = $trimmedAppliedAt;
    }
}

$description = null;
if (array_key_exists('description', $body) && $body['description'] !== null) {
    if (!is_string($body['description'])) {
        jsonError('الوصف غير صالح', 400);
    }
    $description = $body['description'];
}

$note = null;
if (array_key_exists('note', $body) && $body['note'] !== null) {
    if (!is_string($body['note'])) {
        jsonError('الملاحظة غير صالحة', 400);
    }
    $note = $body['note'];
}

$receiptNumber = null;
if (array_key_exists('receipt_number', $body) && $body['receipt_number'] !== null) {
    if (!is_string($body['receipt_number']) && !is_int($body['receipt_number'])) {
        jsonError('رقم الإيصال غير صالح', 400);
    }
    $receiptNumber = strval($body['receipt_number']);
}

$rawClientName = null;
if (array_key_exists('client_name', $body) && $body['client_name'] !== null) {
    if (!is_string($body['client_name'])) {
        jsonError('اسم الشخص غير صالح', 400);
    }
    $rawClientName = trim($body['client_name']);
}

$hasLedgerOp = array_key_exists('ledger_op', $body) && $body['ledger_op'] !== null;
$ownerId = null;
$finalClientId = null;
$finalClientType = null;
$finalClientName = $rawClientName;
$ledgerPayload = null;

if (!$opRule['allows_ledger']) {
    if ($hasLedgerOp) {
        jsonError('لا يمكن إنشاء قيد دفتر لهذه العملية', 400);
    }
} else {
    $rawClientId = $body['client_id'] ?? null;
    if ($rawClientId === '') $rawClientId = null;
    $rawClientType = $body['client_type'] ?? null;
    if ($rawClientType === '') $rawClientType = null;

    if ($rawClientId === null) {
        if ($rawClientType !== null) {
            jsonError('لا يمكن تحديد نوع العميل بدون معرف المالك', 400);
        }
        if ($hasLedgerOp) {
            jsonError('لا يمكن إنشاء قيد دفتر بدون مالك مسجل ومعتمد', 400);
        }
    } else {
        $ownerId = $parseStrictPositiveInt($rawClientId);
        if ($ownerId === null) {
            jsonError('معرف المالك غير صالح', 400);
        }
        if ($rawClientType !== 'owner') {
            jsonError('نوع العميل يجب أن يكون مالكًا', 400);
        }
        if (!$hasLedgerOp) {
            jsonError('قيد الدفتر مطلوب عند ربط العملية بمالك مسجل', 400);
        }
        if (!is_array($body['ledger_op'])) {
            jsonError('بيانات قيد الدفتر غير صالحة', 400);
        }

        $lo = $body['ledger_op'];
        $allowedLedgerKeys = [
            'username', 'client_id', 'client_type', 'client_name',
            'vehicle_id', 'vehicle_plate', 'vehicle_owner_id', 'vehicle_owner_name',
            'type', 'effect', 'amount', 'reference_type', 'reference_id',
            'date', 'applied_at', 'is_reversed', 'note',
        ];
        foreach (array_keys($lo) as $loKey) {
            if (!is_string($loKey) || !in_array($loKey, $allowedLedgerKeys, true)) {
                jsonError('حقل غير مسموح في بيانات قيد الدفتر', 400);
            }
        }
        foreach (['vehicle_id', 'vehicle_plate', 'vehicle_owner_id', 'vehicle_owner_name'] as $vehicleKey) {
            if (array_key_exists($vehicleKey, $lo) && $lo[$vehicleKey] !== null) {
                jsonError('لا يمكن ربط قيد الدفتر بمركبة أو مالك مركبة من شاشة الخزنة', 400);
            }
        }
        if (array_key_exists('username', $lo) && $lo['username'] !== null && (!is_string($lo['username']) || $lo['username'] !== $username)) {
            jsonError('تعارض في اسم المستخدم بين الخزنة والدفتر', 400);
        }
        if ($parseStrictPositiveInt($lo['client_id'] ?? null) !== $ownerId) {
            jsonError('تعارض في معرف المالك بين الخزنة والدفتر', 400);
        }
        if (($lo['client_type'] ?? null) !== 'owner') {
            jsonError('تعارض في نوع العميل بين الخزنة والدفتر', 400);
        }
        if (($lo['type'] ?? null) !== $entryType) {
            jsonError('تعارض في اتجاه الحركة بين الخزنة والدفتر', 400);
        }
        if ($parseStrictPositiveInt($lo['amount'] ?? null) !== $amountCents) {
            jsonError('تعارض في المبلغ بين الخزنة والدفتر', 400);
        }
        if (($lo['reference_type'] ?? null) !== $submittedRefType) {
            jsonError('تعارض في نوع المرجع بين الخزنة والدفتر', 400);
        }
        if (!is_string($lo['reference_id'] ?? null) || trim($lo['reference_id']) !== $refId) {
            jsonError('تعارض في معرف المرجع بين الخزنة والدفتر', 400);
        }

        $ledgerEffect = null;
        if ($submittedEffect === 'salfa') {
            if (array_key_exists('effect', $lo) && $lo['effect'] !== null && $lo['effect'] !== 'salfa') {
                jsonError('تعارض في نوع العملية بين الخزنة والدفتر', 400);
            }
            $ledgerEffect = array_key_exists('effect', $lo) && $lo['effect'] === 'salfa' ? 'salfa' : null;
        } else {
            // receipt_adjustment preserves explicit effect = 'receipt_adjustment'
            if (!array_key_exists('effect', $lo) || $lo['effect'] !== 'receipt_adjustment') {
                jsonError('تعارض في نوع العملية بين الخزنة والدفتر', 400);
            }
            $ledgerEffect = 'receipt_adjustment';
        }

        if (array_key_exists('date', $lo) && $lo['date'] !== null) {
            if (!$isValidIsoDate($lo['date']) || trim($lo['date']) !== $date) {
                jsonError('تعارض في التاريخ بين الخزنة والدفتر', 400);
            }
        }
        if (array_key_exists('applied_at', $lo) && $lo['applied_at'] !== null) {
            if (!is_string($lo['applied_at']) || $appliedAt === null || trim($lo['applied_at']) !== $appliedAt) {
                jsonError('تعارض في وقت التنفيذ بين الخزنة والدفتر', 400);
            }
        }
        if (array_key_exists('is_reversed', $lo) && !in_array($lo['is_reversed'], [null, false, 0, '0'], true)) {
            jsonError('لا يمكن إنشاء قيد دفتر بحالة معكوسة', 400);
        }

        $ledgerNote = null;
        if (array_key_exists('note', $lo) && $lo['note'] !== null) {
            if (!is_string($lo['note'])) {
                jsonError('ملاحظة قيد الدفتر غير صالحة', 400);
            }
            $ledgerNote = $lo['note'];
        }

        $ledgerClientName = null;
        if (array_key_exists('client_name', $lo) && $lo['client_name'] !== null) {
            if (!is_string($lo['client_name'])) {
                jsonError('اسم المالك في قيد الدفتر غير صالح', 400);
            }
            $ledgerClientName = trim($lo['client_name']);
        }

        $ledgerPayload = [
            'username'           => $username,
            'vehicle_id'         => null,
            'vehicle_plate'      => null,
            'vehicle_owner_id'   => null,
            'vehicle_owner_name' => null,
            'client_id'          => strval($ownerId),
            'client_type'        => 'owner',
            'client_name'        => $ledgerClientName,
            'type'               => $entryType,
            'effect'             => $ledgerEffect,
            'amount'             => $amountCents,
            'reference_type'     => $submittedRefType,
            'reference_id'       => $refId,
            'date'               => $date,
            'applied_at'         => $appliedAt,
            'note'               => $ledgerNote,
            'is_reversed'        => 0,
        ];
    }
}

try {
    $db = getDB();
    $treasuryRepo = new TreasuryRepo($db);
    $ledgerRepo = new VehicleLedgerRepository($db);
    $receiptRepo = new ReceiptRepository($db);

    $db->beginTransaction();
    try {
        if ($ownerId !== null) {
            $ownerStmt = $db->prepare(
                'SELECT id, name FROM vehicle_owners WHERE id = :id AND username = :u AND deleted_at IS NULL LIMIT 1 FOR UPDATE'
            );
            $ownerStmt->execute([':id' => $ownerId, ':u' => $username]);
            $ownerRow = $ownerStmt->fetch();
            if (!$ownerRow) {
                $db->rollBack();
                jsonError('المالك غير موجود أو غير مسموح به', 400);
            }
            $finalClientId = strval($ownerRow['id']);
            $finalClientType = 'owner';
            if ($finalClientName === null || $finalClientName === '') {
                $finalClientName = (string)($ownerRow['name'] ?? '');
            }
            if ($ledgerPayload !== null && ($ledgerPayload['client_name'] === null || $ledgerPayload['client_name'] === '')) {
                $ledgerPayload['client_name'] = $finalClientName;
            }
        }

        // Create treasury entry from validated authoritative fields
        $treasuryPayload = [
            'username'       => $username,
            'type'           => $entryType,
            'effect'         => $submittedEffect,
            'account_type'   => 'cash',
            'amount'         => $amountCents,
            'reference_type' => $submittedRefType,
            'reference_id'   => $refId,
            'client_id'      => $finalClientId,
            'client_type'    => $finalClientType,
            'client_name'    => $finalClientName,
            'receipt_number' => $receiptNumber,
            'date'           => $date,
            'applied_at'     => $appliedAt,
            'description'    => $description,
            'note'           => $note,
            'is_reversed'    => 0,
        ];
        $treasuryEntry = $treasuryRepo->create($treasuryPayload);

        // Optional: create linked ledger entry from validated authoritative fields
        $ledgerEntry = null;
        if ($ledgerPayload !== null) {
            $ledgerEntry = $ledgerRepo->create($ledgerPayload);
        }

        // Advance allocation: if this is a salfa for a client,
        // reduce 'paid' on the latest unpaid receipt for that client.
        // Store the target receipt ID on the treasury entry so that
        // edit/delete can reverse the EXACT same receipt later.
        $advanceReceipt = null;
        $effect = $treasuryPayload['effect'];
        $clientId = $treasuryPayload['client_id'];
        if ($effect === 'salfa' && $clientId) {
            $unpaid = $receiptRepo->findAll($username, [
                'client_id' => $clientId,
                'payment_status' => 'unpaid',
            ]);
            // findAll returns ORDER BY created_at DESC → first = latest
            if (!empty($unpaid)) {
                $target = $unpaid[0];
                $targetId = intval($target['id']);
                $advanceAmount = $amountCents;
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


