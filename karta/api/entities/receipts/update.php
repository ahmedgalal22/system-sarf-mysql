<?php
/**
 * PUT /api/entities/receipts/update.php
 *
 * Notes-only receipt update endpoint.
 * Production caller: karta/allReceipts.js (_saveReceiptNote) via DBProvider.update().
 * Full financial receipt edits must use POST /api/financial/receipt-update.php.
 *
 * Allowed JSON body keys:
 *   - id         (required, positive integer or canonical positive integer string)
 *   - notes      (required, string or null; trimmed; empty/whitespace -> null; <= 65535 bytes)
 *   - updated_at (optional, nullable; exact string passed for optimistic locking)
 *
 * TRANSACTION MODEL:
 *   BEGIN
 *     SELECT ... FOR UPDATE inside ReceiptRepository::updateReceipt()
 *     UPDATE receipts (`notes`, updated_by, updated_at = NOW(3))
 *     bumpVersion($db, 'receipts')
 *   COMMIT
 *
 * No financial reconciliation, treasury, ledger, office deduction, or hamola sync.
 */

require_once __DIR__ . '/../../../core/bootstrap.php';
require_once __DIR__ . '/../../../core/errorMapper.php';
require_once __DIR__ . '/../../../api/middleware/auth.php';
require_once __DIR__ . '/../../../repositories/ReceiptRepository.php';
require_once __DIR__ . '/../../../core/versionTracker.php';

if (!isMethod('PUT')) jsonMethodNotAllowed('PUT');

$body = requireJsonBody();

$allowedKeys = ['id', 'notes', 'updated_at'];
foreach (array_keys($body) as $key) {
    if (!in_array($key, $allowedKeys, true)) {
        jsonError('حقل غير مدعوم في الطلب؛ هذا المسار مخصص لتحديث الملاحظات فقط', 400);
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

$id = $parseStrictPositiveInt($body['id'] ?? null);
if ($id === null) {
    jsonError('معرف النموذج يجب أن يكون رقمًا صحيحًا موجبًا', 400);
}

if (!array_key_exists('notes', $body)) {
    jsonError('حقل الملاحظة مطلوب', 400);
}
$rawNotes = $body['notes'];
if ($rawNotes !== null && !is_string($rawNotes)) {
    jsonError('الملاحظة يجب أن تكون نصًا أو فارغة', 400);
}
if ($rawNotes === null) {
    $notes = null;
} else {
    $trimmedNotes = trim($rawNotes);
    if (strlen($trimmedNotes) > 65535) {
        jsonError('الملاحظة يجب ألا تتجاوز 65535 بايت', 400);
    }
    $notes = $trimmedNotes === '' ? null : $trimmedNotes;
}

$expectedUpdatedAt = null;
if (array_key_exists('updated_at', $body) && $body['updated_at'] !== null) {
    if (!is_string($body['updated_at']) || trim($body['updated_at']) === '') {
        jsonError('قيمة updated_at غير صالحة', 400);
    }
    $expectedUpdatedAt = $body['updated_at'];
}

try {
    $db = getDB();
    $repo = new ReceiptRepository($db);

    $db->beginTransaction();

    try {
        $result = $repo->updateReceipt($id, ['notes' => $notes], $authUser['username'], $expectedUpdatedAt);

        if ($result['code'] !== ReceiptRepository::RESULT_OK) {
            $db->rollBack();
            $data = $result['data'] ?? null;
            if ($data) decodeRowsField($data);
            mapResult($result['code'], $data);
            return;
        }

        $updated = $result['data'];
        bumpVersion($db, 'receipts');
        $db->commit();
        decodeRowsField($updated);
        mapResult('OK', $updated, 'تم تحديث النموذج بنجاح');

    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

} catch (Throwable $e) {
    error_log('[RECEIPT UPDATE] ' . $e->getMessage());
    $debugMsg = 'خطأ في الخادم';
    $appCfg = require __DIR__ . '/../../../config/app.php';
    if (!empty($appCfg['debug'])) $debugMsg .= ' — ' . $e->getMessage();
    jsonError($debugMsg, 500);
}
