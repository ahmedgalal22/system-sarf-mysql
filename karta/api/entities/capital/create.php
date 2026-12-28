<?php
require_once __DIR__ . '/../../../core/bootstrap.php';
require_once __DIR__ . '/../../../api/middleware/auth.php';
require_once __DIR__ . '/../../../repositories/MainCapitalRepository.php';
require_once __DIR__ . '/../../../core/versionTracker.php';
if (!isMethod('POST')) jsonMethodNotAllowed('POST');
$body = requireJsonBody();
if ($body === [] || array_keys($body) === range(0, count($body) - 1)) {
    jsonError('جسم الطلب يجب أن يكون كائن JSON صالحاً', 400);
}
try {
    $repo = new MainCapitalRepository(getDB());
    $body['username'] = $authUser['username'];
    $record = $repo->create($body);
    bumpVersion(getDB(), 'main_capital');
    jsonSuccess($record, 'تم الإنشاء بنجاح', 201);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 400);
} catch (PDOException $e) {
    $codeSqlState = (string)$e->getCode();
    $errorInfoSqlState = isset($e->errorInfo[0]) ? (string)$e->errorInfo[0] : '';
    $isIntegrityViolation = (
        $errorInfoSqlState === '23000'
        && ($codeSqlState === '23000' || $codeSqlState === '' || $codeSqlState === '0')
    ) || (
        $errorInfoSqlState === ''
        && $codeSqlState === '23000'
    );
    $driverCode = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
    if ($isIntegrityViolation && $driverCode === 1062) {
        $detail = (isset($e->errorInfo[2]) && (string)$e->errorInfo[2] !== '')
            ? (string)$e->errorInfo[2]
            : $e->getMessage();
        if (stripos($detail, 'uq_uuid') !== false || stripos($detail, 'uuid') !== false) {
            jsonError('هذه الحركة مسجلة مسبقاً', 409);
        }
    }
    error_log('[CAPITAL CREATE] ' . $e->getMessage());
    jsonError('خطأ في الخادم', 500);
} catch (Throwable $e) {
    error_log('[CAPITAL CREATE] ' . $e->getMessage());
    jsonError('خطأ في الخادم', 500);
}
