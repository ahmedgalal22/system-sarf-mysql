<?php
/**
 * GET /api/stats/dashboard-summary.php
 *
 * Read-only backend aggregation foundation for the Dashboard summary cards (Phase 1).
 * Always scoped strictly to the authenticated session user ($authUser['username']).
 * Any client-supplied username query parameter is ignored.
 *
 * Optional GET parameters:
 *   from_date  YYYY-MM-DD  Inclusive lower bound on treasury.date (period-scoped cards only)
 *   to_date    YYYY-MM-DD  Inclusive upper bound on treasury.date (period-scoped cards only)
 *                          When only to_date is supplied, rows with NULL date remain included.
 *
 * Response (all monetary values are BIGINT integer cents):
 *   {
 *     success: true,
 *     message: "OK",
 *     data: {
 *       total_card_payouts_cents: int,
 *       office_collections_cents: int,
 *       expenses_and_salaries_cents: int,
 *       pending_amounts_cents: int
 *     },
 *     meta: {
 *       from_date: string|null,
 *       to_date: string|null,
 *       unit: "cents"
 *     }
 *   }
 */

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../api/middleware/auth.php';
require_once __DIR__ . '/../../repositories/DashboardStatsRepository.php';

if (!isMethod('GET')) jsonMethodNotAllowed('GET');

try {
    $dates = DashboardStatsRepository::parseDateBounds($_GET);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 400);
}

try {
    $repo = new DashboardStatsRepository(getDB());
    $summary = $repo->getSummary(
        $authUser['username'],
        $dates['from_date'],
        $dates['to_date']
    );

    jsonSuccess($summary, 'OK', 200, [
        'from_date' => $dates['from_date'],
        'to_date'   => $dates['to_date'],
        'unit'      => 'cents',
    ]);

} catch (Throwable $e) {
    error_log('[STATS DASHBOARD SUMMARY] ' . $e->getMessage());
    jsonError('خطأ في الخادم', 500);
}
