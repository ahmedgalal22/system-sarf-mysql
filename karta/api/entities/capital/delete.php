<?php
require_once __DIR__. '/../../../core/bootstrap.php';
require_once __DIR__ . '/../../../api/middleware/auth.php';
require_once __DIR__ . '/../../../repositories/MainCapitalRepository.php';
require_once __DIR__ . '/../../../core/versionTracker.php';
if (!isMethod('DELETE')) jsonMethodNotAllowed('DELETE');
$body = requireJsonBody();
if ($body === [] || array_keys($body) === range(0, count($body) - 1)) {
    jsonError('جسم الطلب يجب أن يكون كائن JSON صالحاً', 400);
}
if (!array_key_exists('id', $body)) {
    jsonError('المعرف مطلوب', 400);
}
$rawId = $body['id'];
$id = null;
if (is_int($rawId) && $rawId > 0) {
    $id = $rawId;
} elseif (is_string($rawId) && preg_match('/\A[1-9][0-9]*\z/', $rawId) === 1) {
    $parsedId = filter_var($rawId, FILTER_VALIDATE_INT);
    if ($parsedId !== false && $parsedId > 0) {
        $id = $parsedId;
    }
}
if ($id === null || (PHP_INT_SIZE >= 8 && $id > 4294967295)) {
    jsonError('معرف الحركة غير صالح', 400);
}
try {
    $repo = new MainCapitalRepository(getDB());
    $existing = $repo->getById($id);
    if (!$existing) jsonError('السجل غير موجود', 404);
    if ($existing['username'] !== $authUser['username']) jsonError('غير مسموح', 403);
    $repo->softDelete($id, $authUser['username']);
    bumpVersion(getDB(), 'main_capital');
    jsonSuccess(['id' => $id], 'تم الحذف بنجاح');
} catch (Throwable $e) {
    error_log('[CAPITAL DELETE] ' . $e->getMessage());
    jsonError('خطأ في الخادم', 500);
}
