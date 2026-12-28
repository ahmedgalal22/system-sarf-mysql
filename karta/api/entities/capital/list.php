<?php
require_once __DIR__ . '/../../../core/bootstrap.php';
require_once __DIR__ . '/../../../api/middleware/auth.php';
require_once __DIR__ . '/../../../repositories/MainCapitalRepository.php';
if (!isMethod('GET')) jsonMethodNotAllowed('GET');

$mode = isset($_GET['mode']) ? trim((string)$_GET['mode']) : '';
$search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
if (function_exists('mb_check_encoding') && !mb_check_encoding($search, 'UTF-8')) {
    jsonError('ترميز نص البحث غير صالح', 400);
}
if (@preg_match('//u', $search) !== 1) {
    jsonError('ترميز نص البحث غير صالح', 400);
}
$searchLength = function_exists('mb_strlen')
    ? mb_strlen($search, 'UTF-8')
    : @preg_match_all('/./us', $search);
if ($searchLength === false || $searchLength > 200) {
    jsonError('نص البحث طويل جداً', 400);
}

$isPaginated = (
    $mode === 'page'
    || array_key_exists('limit', $_GET)
    || array_key_exists('before_created_at', $_GET)
    || array_key_exists('before_id', $_GET)
    || array_key_exists('include_balance', $_GET)
    || array_key_exists('search', $_GET)
);

try {
    $repo = new MainCapitalRepository(getDB());

    if ($mode === 'print') {
        $rows = $repo->getAllMatchingForPrint($authUser['username'], $search);
        jsonSuccess($rows, 'OK', 200, [
            'mode'        => 'print',
            'search'      => $search,
            'total_count' => count($rows),
        ]);
    }

    if ($isPaginated) {
        $limit = 100;
        if (array_key_exists('limit', $_GET) && $_GET['limit'] !== '') {
            $rawLimit = filter_var($_GET['limit'], FILTER_VALIDATE_INT);
            if ($rawLimit === false || $rawLimit <= 0) {
                jsonError('قيمة limit غير صالحة', 400);
            }
            $limit = min(100, $rawLimit);
        }

        $hasBeforeDt = array_key_exists('before_created_at', $_GET) && trim((string)$_GET['before_created_at']) !== '';
        $hasBeforeId = array_key_exists('before_id', $_GET) && trim((string)$_GET['before_id']) !== '';
        if ($hasBeforeDt !== $hasBeforeId) {
            jsonError('معلمات التصفح غير مكتملة', 400);
        }

        $beforeCreatedAt = null;
        $beforeId = null;
        if ($hasBeforeDt && $hasBeforeId) {
            $dtCandidate = trim((string)$_GET['before_created_at']);
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})(\.\d{1,6})?$/', $dtCandidate, $dtParts)) {
                jsonError('قيمة before_created_at غير صالحة', 400);
            }
            $yr = (int)$dtParts[1];
            $mo = (int)$dtParts[2];
            $dy = (int)$dtParts[3];
            $hr = (int)$dtParts[4];
            $mi = (int)$dtParts[5];
            $sc = (int)$dtParts[6];
            if (!checkdate($mo, $dy, $yr) || $hr > 23 || $mi > 59 || $sc > 59) {
                jsonError('قيمة before_created_at غير صالحة', 400);
            }
            $idCandidate = filter_var($_GET['before_id'], FILTER_VALIDATE_INT);
            if ($idCandidate === false || $idCandidate <= 0) {
                jsonError('قيمة before_id غير صالحة', 400);
            }
            $beforeCreatedAt = $dtCandidate;
            $beforeId = $idCandidate;
        }

        $includeBalance = isset($_GET['include_balance'])
            && in_array(strtolower(trim((string)$_GET['include_balance'])), ['1', 'true'], true);

        $page = $repo->getPage(
            $authUser['username'],
            $limit,
            $beforeCreatedAt,
            $beforeId,
            $search,
            $includeBalance
        );

        $meta = [
            'limit'       => $page['limit'],
            'has_more'    => $page['has_more'],
            'next_cursor' => $page['next_cursor'],
            'search'      => $search,
        ];
        if ($includeBalance) {
            $meta['balance_cents'] = $page['balance_cents'];
            if (($page['invalid_row_count'] ?? 0) > 0) {
                $meta['invalid_row_count'] = (int)$page['invalid_row_count'];
            }
            if (($page['balance_overflow'] ?? false) === true) {
                $meta['balance_overflow'] = true;
            }
        }

        jsonSuccess($page['items'], 'OK', 200, $meta);
    }

    // Legacy compatibility: return full active ledger ordered deterministically
    jsonSuccess($repo->getAllByUsername($authUser['username']));
} catch (Throwable $e) {
    error_log('[CAPITAL LIST] ' . $e->getMessage());
    jsonError('خطأ في الخادم', 500);
}
