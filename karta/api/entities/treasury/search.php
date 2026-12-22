<?php
/**
 * GET /api/entities/treasury/search.php
 *
 * Additive read-only server-side search endpoint for the Treasury page.
 * Existing list.php is NOT modified.
 *
 * Always scoped strictly to the authenticated session user ($authUser['username']).
 * Any client-supplied username query parameter is ignored.
 *
 * Parameters (all optional, via GET):
 *   tab        all | payouts | expenses      Default: all
 *   from_date  YYYY-MM-DD                    Inclusive lower bound on `date`
 *   to_date    YYYY-MM-DD                    Inclusive upper bound on `date`
 *   q          string (<= 200 chars)         Case-insensitive substring match on
 *                                            client_name and description ONLY
 *                                            (% and _ treated literally)
 *   effect     capital_deposit |             Exact match; empty = no restriction
 *              owner_deduction | salfa |
 *              receipt_adjustment |
 *              expense | salary
 *   limit      int (1..100)                  Default: 100 (ignored when for_print=1)
 *   offset     int (>= 0)                    Default: 0 (must be 0 when for_print=1)
 *   for_print  0 | 1                         Default: 0. If 1, returns all matching
 *                                            rows up to 5000; if total > 5000, returns
 *                                            data=[] and meta.exceeds_print_limit=true
 *
 * Response:
 *   {
 *     success: true,
 *     message: string,
 *     data: array,
 *     meta: {
 *       total, returned, offset, limit, has_more,
 *       summary: { balance, total_in, total_payout, total_salfa, total_expense },
 *       print_limit?, exceeds_print_limit?
 *     }
 *   }
 * All amounts and summary values are BIGINT integer cents.
 */

require_once __DIR__ . '/../../../core/bootstrap.php';
require_once __DIR__ . '/../../../api/middleware/auth.php';
require_once __DIR__ . '/../../../core/allFormsSearchDates.php';
require_once __DIR__ . '/../../../repositories/TreasuryRepository2.php';

if (!isMethod('GET')) jsonMethodNotAllowed('GET');

// ── Date validation (reuses existing strict YYYY-MM-DD validator) ────────────
try {
    $dates = parseAllFormsSearchDates($_GET);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 400);
}

// ── Parameter validation ─────────────────────────────────────────────────────
$rawTab = $_GET['tab'] ?? 'all';
if (!is_string($rawTab)) {
    jsonError('قيمة التبويب غير صالحة', 400);
}
$tab = sanitizeString($rawTab);
if ($tab === '') $tab = 'all';
if (!in_array($tab, TreasuryRepo::ALLOWED_TABS, true)) {
    jsonError('قيمة التبويب غير صالحة', 400);
}

$rawEffect = $_GET['effect'] ?? '';
if (!is_string($rawEffect)) {
    jsonError('نوع الحركة غير صالح', 400);
}
$effect = sanitizeString($rawEffect);
if ($effect !== '' && !in_array($effect, TreasuryRepo::ALLOWED_EFFECT_FILTERS, true)) {
    jsonError('نوع الحركة غير صالح', 400);
}

$rawQ = $_GET['q'] ?? '';
if (!is_string($rawQ)) {
    jsonError('نص البحث غير صالح', 400);
}
$q = sanitizeString($rawQ);
$qLen = function_exists('mb_strlen') ? mb_strlen($q, 'UTF-8') : strlen($q);
if ($qLen > 200) {
    jsonError('نص البحث طويل جدًا (الحد الأقصى 200 حرف)', 400);
}

$rawForPrint = $_GET['for_print'] ?? '0';
if (!is_string($rawForPrint)) {
    jsonError('قيمة for_print غير صالحة', 400);
}
$forPrintStr = sanitizeString($rawForPrint);
if (!in_array($forPrintStr, ['', '0', '1'], true)) {
    jsonError('قيمة for_print غير صالحة', 400);
}
$forPrint = ($forPrintStr === '1');

$limit = TreasuryRepo::DEFAULT_LIMIT;
$offset = 0;

if ($forPrint) {
    if (array_key_exists('offset', $_GET) && $_GET['offset'] !== '') {
        $parsedOffset = _parseStrictIntParam($_GET['offset']);
        if ($parsedOffset === null || $parsedOffset !== 0) {
            jsonError('قيمة offset غير صالحة للطباعة', 400);
        }
    }
    $limit = TreasuryRepo::MAX_PRINT_LIMIT;
    $offset = 0;
} else {
    if (array_key_exists('limit', $_GET) && $_GET['limit'] !== '') {
        $parsedLimit = _parseStrictIntParam($_GET['limit']);
        if ($parsedLimit === null || $parsedLimit < 1 || $parsedLimit > TreasuryRepo::MAX_LIMIT) {
            jsonError('قيمة limit يجب أن تكون رقمًا صحيحًا بين 1 و ' . TreasuryRepo::MAX_LIMIT, 400);
        }
        $limit = $parsedLimit;
    }
    if (array_key_exists('offset', $_GET) && $_GET['offset'] !== '') {
        $parsedOffset = _parseStrictIntParam($_GET['offset']);
        if ($parsedOffset === null || $parsedOffset < 0) {
            jsonError('قيمة offset يجب أن تكون رقمًا صحيحًا غير سالب', 400);
        }
        $offset = $parsedOffset;
    }
}

try {
    $repo = new TreasuryRepo(getDB());
    $result = $repo->searchForUser($authUser['username'], [
        'tab'       => $tab,
        'from_date' => $dates['from_date'],
        'to_date'   => $dates['to_date'],
        'q'         => $q,
        'effect'    => $effect,
        'limit'     => $limit,
        'offset'    => $offset,
        'for_print' => $forPrint,
    ]);

    $records = $result['records'];
    $total = $result['total'];
    $returned = count($records);
    $exceedsPrintLimit = !empty($result['exceeds_print_limit']);

    $meta = [
        'total'    => $total,
        'returned' => $returned,
        'offset'   => $offset,
        'limit'    => $limit,
        'has_more' => !$forPrint && (($offset + $returned) < $total),
        'summary'  => $result['summary'],
    ];

    if ($forPrint) {
        $meta['print_limit'] = TreasuryRepo::MAX_PRINT_LIMIT;
        $meta['exceeds_print_limit'] = $exceedsPrintLimit;
    }

    $message = $exceedsPrintLimit
        ? 'عدد الحركات المطابقة يتجاوز الحد الأقصى للطباعة (' . TreasuryRepo::MAX_PRINT_LIMIT . ' حركة). يرجى تضييق نطاق البحث أو الفترة الزمنية.'
        : 'OK';

    jsonSuccess($records, $message, 200, $meta);

} catch (Throwable $e) {
    error_log('[TREASURY SEARCH] ' . $e->getMessage());
    jsonError('خطأ في الخادم', 500);
}

/**
 * Strictly parse a query parameter as a base-10 integer string (no floats, arrays, or junk).
 */
function _parseStrictIntParam($raw): ?int {
    if (!is_string($raw)) return null;
    $clean = trim($raw);
    if ($clean === '' || !preg_match('/\A-?[0-9]+\z/', $clean)) return null;
    $val = filter_var($clean, FILTER_VALIDATE_INT);
    return $val === false ? null : $val;
}
