<?php
require_once __DIR__ . '/../../../core/bootstrap.php';
require_once __DIR__ . '/../../../api/middleware/auth.php';
require_once __DIR__ . '/../../../repositories/VehicleLedgerRepository.php';
require_once __DIR__ . '/../../../core/versionTracker.php';

if (!isMethod('POST')) jsonMethodNotAllowed('POST');

$body = requireJsonBody();

$allowedKeys = [
    'username',           // Ignored — always replaced by authenticated session username
    'client_name',        // Ignored — always replaced by authoritative DB client name
    'client_type',
    'client_id',
    'type',
    'amount',
    'date',
    'reference_type',
    'uuid',
    'reference_id',
    'applied_at',
    'note',
    'is_reversed',
    'effect',             // Allowed only when null
    'vehicle_id',         // Allowed only when null
    'vehicle_plate',      // Allowed only when null
    'vehicle_owner_id',   // Allowed only when null
    'vehicle_owner_name', // Allowed only when null
    'receipt_number',     // Allowed only when null
];

foreach (array_keys($body) as $key) {
    if (!in_array($key, $allowedKeys, true)) {
        jsonError('حقل غير مدعوم في الطلب', 400);
    }
}

$forgedMetadataFields = [
    'effect',
    'vehicle_id',
    'vehicle_plate',
    'vehicle_owner_id',
    'vehicle_owner_name',
    'receipt_number',
];
foreach ($forgedMetadataFields as $field) {
    if (array_key_exists($field, $body) && $body[$field] !== null) {
        jsonError('لا يمكن تمرير بيانات مالية أو مرجعية محجوزة في هذا المسار', 400);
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

$clientType = $body['client_type'] ?? null;
if (!is_string($clientType) || !in_array($clientType, ['owner', 'office'], true)) {
    jsonError('نوع العميل غير صالح (owner أو office فقط)', 400);
}

$clientId = $parseStrictPositiveInt($body['client_id'] ?? null);
if ($clientId === null) {
    jsonError('معرف العميل يجب أن يكون رقمًا صحيحًا موجبًا', 400);
}

$type = $body['type'] ?? null;
if (!is_string($type) || !in_array($type, ['deposit', 'withdraw'], true)) {
    jsonError('نوع الحركة غير صالح (deposit أو withdraw فقط)', 400);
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

$referenceType = $body['reference_type'] ?? null;
if (!is_string($referenceType) || $referenceType !== 'client_balance') {
    jsonError('نوع المرجع يجب أن يكون client_balance فقط', 400);
}

$uuid = null;
if (array_key_exists('uuid', $body) && $body['uuid'] !== null) {
    if (
        !is_string($body['uuid'])
        || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $body['uuid']) !== 1
    ) {
        jsonError('معرف UUID غير صالح', 400);
    }
    $uuid = $body['uuid'];
}

$referenceId = null;
if (array_key_exists('reference_id', $body) && $body['reference_id'] !== null) {
    if (!is_string($body['reference_id'])) {
        jsonError('معرف المرجع غير صالح', 400);
    }
    $trimmedRefId = trim($body['reference_id']);
    if (mb_strlen($trimmedRefId, 'UTF-8') > 50) {
        jsonError('معرف المرجع يجب ألا يتجاوز 50 حرفًا', 400);
    }
    $referenceId = $trimmedRefId === '' ? null : $trimmedRefId;
}

$appliedAt = null;
if (array_key_exists('applied_at', $body) && $body['applied_at'] !== null) {
    if (!is_string($body['applied_at'])) {
        jsonError('وقت التنفيذ غير صالح', 400);
    }
    $trimmedAppliedAt = trim($body['applied_at']);
    if (mb_strlen($trimmedAppliedAt, 'UTF-8') > 30) {
        jsonError('وقت التنفيذ يجب ألا يتجاوز 30 حرفًا', 400);
    }
    $appliedAt = $trimmedAppliedAt === '' ? null : $trimmedAppliedAt;
}

$note = null;
if (array_key_exists('note', $body) && $body['note'] !== null) {
    if (!is_string($body['note'])) {
        jsonError('الملاحظة غير صالحة', 400);
    }
    $trimmedNote = trim($body['note']);
    $note = $trimmedNote === '' ? null : $trimmedNote;
}

if (array_key_exists('is_reversed', $body) && !in_array($body['is_reversed'], [null, false, 0, '0'], true)) {
    jsonError('لا يمكن إنشاء حركة رصيد بحالة معكوسة', 400);
}

$username = $authUser['username'];
$table = $clientType === 'owner' ? 'vehicle_owners' : 'offices';

try {
    $db = getDB();
    $repo = new VehicleLedgerRepository($db);

    $db->beginTransaction();
    try {
        $clientStmt = $db->prepare(
            "SELECT id, username, name FROM {$table} WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE"
        );
        $clientStmt->execute([':id' => $clientId]);
        $clientRow = $clientStmt->fetch();

        if (!$clientRow) {
            $db->rollBack();
            jsonError($clientType === 'owner' ? 'صاحب المركبة غير موجود' : 'المكتب غير موجود', 404);
        }

        if (($clientRow['username'] ?? '') !== $username) {
            $db->rollBack();
            jsonError('غير مسموح', 403);
        }

        $recordData = [
            'username'           => $username,
            'vehicle_id'         => null,
            'vehicle_plate'      => null,
            'vehicle_owner_id'   => null,
            'vehicle_owner_name' => null,
            'client_id'          => strval($clientId),
            'client_type'        => $clientType,
            'client_name'        => $clientRow['name'] ?? null,
            'type'               => $type,
            'effect'             => null,
            'amount'             => $amountCents,
            'reference_type'     => 'client_balance',
            'reference_id'       => $referenceId,
            'receipt_number'     => null,
            'date'               => $date,
            'applied_at'         => $appliedAt,
            'note'               => $note,
            'is_reversed'        => 0,
        ];
        if ($uuid !== null) {
            $recordData['uuid'] = $uuid;
        }

        $record = $repo->create($recordData);
        bumpVersion($db, 'vehicle_ledger');
        $db->commit();
        jsonSuccess($record, 'تم الإنشاء بنجاح', 201);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
} catch (Throwable $e) {
    error_log('[LEDGER CREATE] ' . $e->getMessage());
    jsonError('خطأ في الخادم', 500);
}
