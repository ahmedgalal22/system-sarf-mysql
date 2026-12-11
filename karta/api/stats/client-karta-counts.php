<?php
/**
 * GET /api/stats/client-karta-counts.php
 *
 * Returns unpaid receipt counts grouped by client_type:client_id.
 * Uses payment_status and counts each non-deleted receipt once, independent of payout state or detail rows.
 * Replaces N × receipts/list.php calls with 1 lightweight query.
 *
 * Response: { success: true, data: { "owner:1": 5, "office:2": 12, ... } }
 */

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../api/middleware/auth.php';
require_once __DIR__ . '/../../repositories/ReceiptRepository.php';

if (!isMethod('GET')) jsonMethodNotAllowed('GET');

try {
    $db = getDB();
    // Preserve compatibility with existing databases where the repository's nullable
    // payment_status column has not yet been added.
    new ReceiptRepository($db);

    // Count receipts, independent of payout state and receipt detail rows.
    // Binary grouping preserves the exact client_type:client_id key semantics used below.
    $stmt = $db->prepare(
        "SELECT CAST(COALESCE(client_type, 'owner') AS BINARY) AS client_type,
                CAST(client_id AS BINARY) AS client_id,
                COUNT(*) AS receipt_count
         FROM receipts
         WHERE username = :u
           AND deleted_at IS NULL
           AND payment_status = 'unpaid'
           AND client_id IS NOT NULL
         GROUP BY CAST(COALESCE(client_type, 'owner') AS BINARY),
                  CAST(client_id AS BINARY)"
    );
    $stmt->execute([':u' => $authUser['username']]);

    // Keep the internal tuple identity unambiguous. The public API still uses the
    // legacy "client_type:client_id" key; its colon delimiter cannot encode every tuple.
    // Reject colliding tuples instead of silently overwriting one client's count.
    $countsByIdentity = [];
    $responseKeyOwners = [];
    foreach ($stmt->fetchAll() as $r) {
        $clientType = (string) $r['client_type'];
        $clientId = (string) $r['client_id'];
        $identity = serialize([$clientType, $clientId]);
        $responseKey = $clientType . ':' . $clientId;

        if (array_key_exists($responseKey, $responseKeyOwners)
            && $responseKeyOwners[$responseKey] !== $identity) {
            jsonError('تعذر تمثيل هويات العملاء بشكل فريد في الاستجابة الحالية', 500);
        }
        $responseKeyOwners[$responseKey] = $identity;

        $countsByIdentity[$identity] ??= [
            'response_key' => $responseKey,
            'receipt_count' => 0,
        ];
        $countsByIdentity[$identity]['receipt_count'] += (int) $r['receipt_count'];
    }

    $counts = [];
    foreach ($countsByIdentity as $group) {
        $counts[$group['response_key']] = $group['receipt_count'];
    }

    jsonSuccess($counts);

} catch (PDOException $e) {
    error_log('[STATS CLIENT KARTA] ' . $e->getMessage());
    jsonError('خطأ في الخادم', 500);
}
