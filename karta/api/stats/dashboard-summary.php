<?php
/**
 * GET /api/stats/dashboard-summary.php
 *
 * Read-only backend aggregation foundation for the Dashboard summary cards (Phase 1).
 * Always scoped strictly to the authenticated session user ($authUser['username']).
 * Any client-supplied username query parameter is ignored.
 *
 * Optional GET parameters:
 *   scope      all|period|pending  Optional response scope (default: "all").
 *                                  - "all"     : all 4 aggregate fields (period cards + pending amounts)
 *                                  - "period"  : the 3 period-scoped card fields only (skips pending SQL)
 *                                  - "pending" : pending_amounts_cents only (skips treasury SQL & dates)
 *   from_date  YYYY-MM-DD  Inclusive lower bound on treasury.date (period-scoped cards only)
 *   to_date    YYYY-MM-DD  Inclusive upper bound on treasury.date (period-scoped cards only)
 *                          When only to_date is supplied, rows with NULL date remain included.
 *
 * Response (all monetary values are BIGINT integer cents):
 *   {
 *     success: true,
 *     message: "OK",
 *     data: {
 *       total_card_payouts_cents: int,      // omitted when scope="pending"
 *       office_collections_cents: int,      // omitted when scope="pending"
 *       expenses_and_salaries_cents: int,   // omitted when scope="pending"
 *       pending_amounts_cents: int          // omitted when scope="period"
 *     },
 *     meta: {
 *       from_date: string|null,
 *       to_date: string|null,
 *       unit: "cents",
 *       scope: "all"|"period"|"pending"
 *     }
 *   }
 */

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../api/middleware/auth.php';
require_once __DIR__ . '/../../repositories/DashboardStatsRepository.php';

if (!isMethod('GET')) jsonMethodNotAllowed('GET');

if (array_key_exists('scope', $_GET) && !is_string($_GET['scope'])) {
    jsonError('قيمة scope غير صالحة', 400);
}
$rawScope = array_key_exists('scope', $_GET) ? strtolower(trim($_GET['scope'])) : 'all';
$scope = $rawScope === '' ? 'all' : $rawScope;
if (!in_array($scope, ['all', 'period', 'pending'], true)) {
    jsonError('قيمة scope غير صالحة', 400);
}

$dates = ['from_date' => null, 'to_date' => null];
if ($scope !== 'pending') {
    try {
        $dates = DashboardStatsRepository::parseDateBounds($_GET);
    } catch (InvalidArgumentException $e) {
        jsonError($e->getMessage(), 400);
    }
}

try {
    $repo = new DashboardStatsRepository(getDB());
    if ($scope === 'pending') {
        $summary = [
            'pending_amounts_cents' => $repo->getPendingAmountsCents($authUser['username']),
        ];
    } elseif ($scope === 'period') {
        $summary = [
            'total_card_payouts_cents'    => $repo->getCardPayoutsCents($authUser['username'], $dates['from_date'], $dates['to_date']),
            'office_collections_cents'    => $repo->getOfficeCollectionsCents($authUser['username'], $dates['from_date'], $dates['to_date']),
            'expenses_and_salaries_cents' => $repo->getExpensesAndSalariesCents($authUser['username'], $dates['from_date'], $dates['to_date']),
        ];
    } else {
        $summary = $repo->getSummary(
            $authUser['username'],
            $dates['from_date'],
            $dates['to_date']
        );
    }

    jsonSuccess($summary, 'OK', 200, [
        'from_date' => $dates['from_date'],
        'to_date'   => $dates['to_date'],
        'unit'      => 'cents',
        'scope'     => $scope,
    ]);

} catch (Throwable $e) {
    error_log('[STATS DASHBOARD SUMMARY] ' . $e->getMessage());
    jsonError('خطأ في الخادم', 500);
}
