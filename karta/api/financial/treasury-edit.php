<?php
/**
 * POST /api/financial/treasury-edit.php
 *
 * Atomic: BEGIN → update treasury + update linked ledger
 *         + advance delta allocation (salfa only) → COMMIT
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
$id = intval($body['id'] ?? 0);
if ($id <= 0) jsonError('المعرف مطلوب', 400);

try {
    $db = getDB();
    $treasuryRepo = new TreasuryRepo($db);
    $ledgerRepo = new VehicleLedgerRepository($db);
    $receiptRepo = new ReceiptRepository($db);

    $db->beginTransaction();
    try {
        // Row lock: prevent concurrent edits on the same treasury entry
        $lockStmt = $db->prepare('SELECT id FROM treasury WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
        $lockStmt->execute([':id' => $id]);
        if (!$lockStmt->fetch()) { $db->rollBack(); jsonError('السجل غير موجود', 404); }

        $existing = $treasuryRepo->getById($id);
        if (!$existing) { $db->rollBack(); jsonError('السجل غير موجود', 404); }
        if ($existing['username'] !== $username) { $db->rollBack(); jsonError('غير مسموح', 403); }
        if (in_array($existing['reference_type'] ?? '', [ReceiptRepository::REF_TYPE_ROW_DISBURSEMENT, ReceiptRepository::REF_TYPE_RECEIPT_PAYMENT], true)
            || in_array($existing['effect'] ?? '', ['row_disbursement', 'receipt_payout'], true)
        ) {
            $db->rollBack();
            jsonError('لا يمكن تعديل حركة خزنة مرتبطة بحالة صرف أو دفع إيصال من شاشة الخزنة مباشرة', 409);
        }

        // Update treasury entry
        $patch = [];
        foreach (['type','effect','amount','date','description','note','client_id','client_type','client_name'] as $f) {
            if (array_key_exists($f, $body)) $patch[$f] = $body[$f];
        }
        if (isset($patch['effect']) && in_array($patch['effect'], ['row_disbursement', 'receipt_payout'], true)) {
            $db->rollBack();
            jsonError('لا يمكن تحويل حركة الخزنة إلى حركة مرتبطة بحالة صرف أو دفع إيصال', 400);
        }

        // ─── Isolated branch: Independent Owner Deduction (سلفة) ───────────────
        if (($existing['effect'] ?? '') === 'owner_deduction') {
            if (intval($existing['is_reversed'] ?? 0) === 1) {
                $db->rollBack();
                jsonError('لا يمكن تعديل عملية سلفة محذوفة', 409);
            }
            if (array_key_exists('effect', $body) && $body['effect'] !== 'owner_deduction') {
                $db->rollBack();
                jsonError('لا يمكن تغيير نوع عملية السلفة', 400);
            }
            if (array_key_exists('type', $body) && $body['type'] !== 'withdraw') {
                $db->rollBack();
                jsonError('لا يمكن تغيير اتجاه عملية السلفة', 400);
            }

            $deductionPatch = [];
            if (array_key_exists('amount', $body)) {
                $rawAmount = $body['amount'];
                $isStrictInt = is_int($rawAmount) || (is_string($rawAmount) && preg_match('/^\d+$/', $rawAmount) === 1);
                $amountCents = $isStrictInt ? intval($rawAmount) : 0;
                if (!$isStrictInt || $amountCents <= 0) {
                    $db->rollBack();
                    jsonError('المبلغ يجب أن يكون عددًا صحيحًا أكبر من صفر بالقروش', 400);
                }
                $deductionPatch['amount'] = $amountCents;
            }
            if (array_key_exists('date', $body)) {
                $date = trim((string)($body['date'] ?? ''));
                if ($date === '' || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $dm) !== 1
                    || !checkdate(intval($dm[2]), intval($dm[3]), intval($dm[1]))
                ) {
                    $db->rollBack();
                    jsonError('التاريخ غير صالح أو مطلوب', 400);
                }
                $deductionPatch['date'] = $date;
            }
            if (array_key_exists('note', $body)) {
                $rawNote = trim((string)($body['note'] ?? ''));
                $deductionPatch['note'] = $rawNote !== '' ? $rawNote : 'سلفة';
            }

            $isOwnerDeductionWithOwner = !empty($existing['client_id']) && ($existing['client_type'] ?? '') === 'owner';
            $linkedLedger = null;
            if ($isOwnerDeductionWithOwner) {
                $refId = (string)($existing['reference_id'] ?? '');
                if ($refId === '' || ($existing['reference_type'] ?? '') !== 'owner_deduction') {
                    $db->rollBack();
                    jsonError('بيانات مرجع السلفة غير متسقة', 409);
                }
                $activeLedgers = $ledgerRepo->getActiveByReferenceForUser($username, $refId, 'owner_deduction', true);
                if (count($activeLedgers) !== 1) {
                    $db->rollBack();
                    jsonError('تعذر العثور على قيد الدفتر الوحيد المرتبط بعملية السلفة', 409);
                }
                $linkedLedger = $activeLedgers[0];
            }

            $updated = $treasuryRepo->update($id, $deductionPatch, $username);

            if ($isOwnerDeductionWithOwner && $linkedLedger) {
                $ledgerPatch = [];
                if (array_key_exists('amount', $deductionPatch)) $ledgerPatch['amount'] = $deductionPatch['amount'];
                if (array_key_exists('date', $deductionPatch)) $ledgerPatch['date'] = $deductionPatch['date'];
                if (array_key_exists('note', $deductionPatch)) {
                    $tNote = $deductionPatch['note'];
                    $ledgerPatch['note'] = ($tNote === '' || $tNote === 'سلفة')
                        ? 'سلفة'
                        : (strpos($tNote, 'سلفة — ') === 0 ? $tNote : (strpos($tNote, 'خصم — ') === 0 ? 'سلفة — ' . substr($tNote, strlen('خصم — ')) : 'سلفة — ' . $tNote));
                }
                if (!empty($ledgerPatch)) {
                    $ledgerUpdated = $ledgerRepo->update(intval($linkedLedger['id']), $ledgerPatch, $username);
                    if (!$ledgerUpdated) {
                        $db->rollBack();
                        jsonError('فشل تحديث قيد الدفتر المرتبط بعملية السلفة', 409);
                    }
                }
            }

            $bumps = ['treasury'];
            if ($isOwnerDeductionWithOwner) $bumps[] = 'vehicle_ledger';
            bumpVersions($db, $bumps);
            $db->commit();
            jsonSuccess($updated, 'تم التحديث بنجاح');
        }
        if (array_key_exists('effect', $patch) && $patch['effect'] === 'owner_deduction') {
            $db->rollBack();
            jsonError('لا يمكن تحويل حركة الخزنة إلى عملية سلفة', 400);
        }

        $updated = $treasuryRepo->update($id, $patch, $username);

        // Update linked ledger entries if this is a salfa with client
        $isSalfaWithClient = ($existing['effect'] ?? '') === 'salfa' && !empty($existing['reference_id']) && !empty($existing['client_id']);
        if ($isSalfaWithClient) {
            $ledgerEntries = $ledgerRepo->getByReferenceForUser($username, (string)$existing['reference_id']);
            foreach ($ledgerEntries as $le) {
                if ($le['is_reversed']) continue;
                $ledgerPatch = [];
                if (array_key_exists('amount', $body)) $ledgerPatch['amount'] = $body['amount'];
                if (array_key_exists('date', $body)) $ledgerPatch['date'] = $body['date'];
                if (array_key_exists('note', $body)) $ledgerPatch['note'] = $body['note'];
                if (!empty($ledgerPatch)) {
                    $ledgerRepo->update($le['id'], $ledgerPatch, $username);
                }
            }
        }

        // Advance delta: if salfa amount changed, adjust 'paid' on the ORIGINAL
        // receipt that was affected (stored in receipt_number on the treasury entry).
        $advanceReceipt = null;
        if ($isSalfaWithClient && array_key_exists('amount', $body)) {
            $oldAmount = intval($existing['amount'] ?? 0);
            $newAmount = intval($body['amount'] ?? 0);
            $delta = $newAmount - $oldAmount; // positive = advance increased
            if ($delta !== 0) {
                $targetReceiptId = $existing['receipt_number'] ?? null;
                if ($targetReceiptId) {
                    $target = $receiptRepo->findById(intval($targetReceiptId));
                    if ($target && $target['deleted_at'] === null && ($target['payment_status'] ?? '') !== 'paid') {
                        $currentPaid = intval($target['paid'] ?? 0);
                        $netTotal = intval($target['net_total'] ?? 0);
                        // delta > 0: advance increased → reduce paid more
                        // delta < 0: advance decreased → restore paid
                        $newPaid = $currentPaid - $delta;
                        $newPaid = max(0, min($netTotal, $newPaid));
                        $receiptRepo->updateReceipt(intval($target['id']), [
                            'paid' => $newPaid,
                        ], $username);
                        $advanceReceipt = ['id' => $target['id'], 'old_paid' => $currentPaid, 'new_paid' => $newPaid];
                    }
                }
            }
        }

        $bumps = ['treasury'];
        if ($isSalfaWithClient) $bumps[] = 'vehicle_ledger';
        if ($advanceReceipt) $bumps[] = 'receipts';
        bumpVersions($db, $bumps);
        $db->commit();
        jsonSuccess($updated, 'تم التحديث بنجاح');

    } catch (Exception $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
} catch (Exception $e) {
    error_log('[FINANCIAL TREASURY-EDIT] ' . $e->getMessage());
    jsonError($e->getMessage(), 500);
}


