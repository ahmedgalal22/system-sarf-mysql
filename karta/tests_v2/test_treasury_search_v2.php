<?php
/**
 * Standalone synthetic-PDO regression tests for GET /api/entities/treasury/search.php
 * and TreasuryRepo::searchForUser() / buildSearchConditions() / escapeLikePattern().
 *
 * Run with: php karta/tests_v2/test_treasury_search_v2.php
 * No real MySQL database connection or customer data is used.
 */

function tsAssert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if (isset($argv[1]) && $argv[1] === '--worker') {
    require_once __DIR__ . '/../core/allFormsSearchDates.php';
    require_once __DIR__ . '/../repositories/TreasuryRepository2.php';

    $spec = json_decode((string) file_get_contents('php://stdin'), true);
    if (!is_array($spec)) {
        fwrite(STDERR, "Invalid worker spec\n");
        exit(2);
    }

    final class SyntheticSearchStmt extends PDOStatement {
        private SyntheticSearchPDO $db;
        private string $sql;
        private array $bound = [];
        private array $rows = [];
        private int $cursor = 0;

        public function __construct(SyntheticSearchPDO $db, string $sql) {
            $this->db = $db;
            $this->sql = $sql;
        }

        public function bindValue($param, $value, $type = PDO::PARAM_STR): bool {
            $this->bound[$param] = [$value, $type];
            return true;
        }

        public function execute(?array $params = null): bool {
            if ($params !== null) {
                foreach ($params as $k => $v) {
                    $this->bound[$k] = [$v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR];
                }
            }
            $this->rows = $this->db->runQuery($this->sql, $this->bound);
            $this->cursor = 0;
            return true;
        }

        public function fetch($mode = PDO::FETCH_DEFAULT, $cursorOrientation = PDO::FETCH_ORI_NEXT, $cursorOffset = 0) {
            if ($this->cursor >= count($this->rows)) return false;
            return $this->rows[$this->cursor++];
        }

        public function fetchAll($mode = PDO::FETCH_DEFAULT, ...$args): array {
            return $this->rows;
        }
    }

    final class SyntheticSearchPDO extends PDO {
        public array $rows = [];
        public array $executedSql = [];
        public array $executedBinds = [];

        public function __construct(array $rows) {
            $this->rows = $rows;
        }

        public function prepare($query, $options = null): PDOStatement {
            return new SyntheticSearchStmt($this, (string) $query);
        }

        private function likeMatch(?string $haystack, string $pattern): bool {
            if ($haystack === null) return false;
            // Convert SQL LIKE pattern with ESCAPE '\' to case-insensitive regex
            $len = strlen($pattern);
            $regex = '/\A';
            for ($i = 0; $i < $len; $i++) {
                $ch = $pattern[$i];
                if ($ch === '\\' && $i + 1 < $len) {
                    $regex .= preg_quote($pattern[++$i], '/');
                } elseif ($ch === '%') {
                    $regex .= '.*';
                } elseif ($ch === '_') {
                    $regex .= '.';
                } else {
                    $regex .= preg_quote($ch, '/');
                }
            }
            $regex .= '\z/isu';
            return preg_match($regex, $haystack) === 1;
        }

        private function extractWhereClause(string $sql): string {
            // Isolate only the FROM treasury WHERE ... clause so SELECT aggregates
            // (e.g., total_expense's effect IN ('expense', 'salary')) and ORDER BY/LIMIT
            // cannot be mistaken for active WHERE filters.
            if (!preg_match('/\bFROM\s+treasury\s+WHERE\s+(.*?)(?=\s+ORDER\s+BY\b|\s+LIMIT\b|\s*\z)/is', $sql, $matches)) {
                throw new RuntimeException('Unable to extract WHERE clause from query');
            }
            return $matches[1];
        }

        public function runQuery(string $sql, array $bound): array {
            $this->executedSql[] = $sql;
            $this->executedBinds[] = $bound;

            $whereSql = $this->extractWhereClause($sql);
            $u = $bound[':u'][0] ?? '';
            $mandoub = ['bolsa_deduction', 'mandoub_cash_out', 'mandoub_cash_in', 'custody_deposit', 'custody_return'];

            $filtered = array_values(array_filter($this->rows, function ($r) use ($whereSql, $bound, $u, $mandoub) {
                if (($r['username'] ?? '') !== $u) return false;
                if (($r['deleted_at'] ?? null) !== null) return false;
                if ((int)($r['is_reversed'] ?? 0) !== 0) return false;

                $eff = $r['effect'] ?? null;
                if (str_contains($whereSql, "effect IN ('receipt_payout', 'salfa')")) {
                    if (!in_array($eff, ['receipt_payout', 'salfa'], true)) return false;
                } elseif (str_contains($whereSql, "effect IN ('expense', 'salary')")) {
                    if (!in_array($eff, ['expense', 'salary'], true)) return false;
                } else {
                    if (in_array($eff ?? '', $mandoub, true)) return false;
                }

                if (isset($bound[':from_date'])) {
                    $d = $r['date'] ?? null;
                    if ($d === null || $d < $bound[':from_date'][0]) return false;
                }
                if (isset($bound[':to_date'])) {
                    $d = $r['date'] ?? null;
                    $allowsNull = str_contains($whereSql, '(`date` IS NULL OR `date` <= :to_date)');
                    if ($d === null) {
                        if (!$allowsNull) return false;
                    } elseif ($d > $bound[':to_date'][0]) {
                        return false;
                    }
                }
                if (isset($bound[':effect'])) {
                    if ($eff !== $bound[':effect'][0]) return false;
                }
                if (isset($bound[':q_client']) && isset($bound[':q_desc'])) {
                    $mClient = $this->likeMatch($r['client_name'] ?? null, (string) $bound[':q_client'][0]);
                    $mDesc = $this->likeMatch($r['description'] ?? null, (string) $bound[':q_desc'][0]);
                    if (!$mClient && !$mDesc) return false;
                }
                return true;
            }));

            if (str_contains($sql, 'COUNT(*) AS total_count')) {
                $total_in = 0; $balance_in = 0; $balance_out = 0;
                $total_payout = 0; $total_salfa = 0; $total_expense = 0;
                foreach ($filtered as $r) {
                    $eff = $r['effect'] ?? '';
                    if (in_array($eff, $mandoub, true)) continue;
                    $amt = (int)($r['amount'] ?? 0);
                    $type = $r['type'] ?? '';
                    if ($type === 'deposit') {
                        if ($eff !== 'custody_return_in') $total_in += $amt;
                        $balance_in += $amt;
                    }
                    if ($type === 'withdraw') $balance_out += $amt;
                    if ($eff === 'receipt_payout') $total_payout += $amt;
                    if ($eff === 'salfa') $total_salfa += $amt;
                    if ($eff === 'expense' || $eff === 'salary') $total_expense += $amt;
                }
                return [[
                    'total_count'   => count($filtered),
                    'total_in'      => $total_in,
                    'balance_in'    => $balance_in,
                    'balance_out'   => $balance_out,
                    'total_payout'  => $total_payout,
                    'total_salfa'   => $total_salfa,
                    'total_expense' => $total_expense,
                ]];
            }

            usort($filtered, function ($a, $b) {
                $ka = trim((string)($a['applied_at'] ?? ''));
                $ka = str_replace(['T', 'Z'], [' ', ''], $ka);
                if ($ka === '') $ka = !empty($a['date']) ? $a['date'] . ' 00:00:00' : '1970-01-01 00:00:00';
                $kb = trim((string)($b['applied_at'] ?? ''));
                $kb = str_replace(['T', 'Z'], [' ', ''], $kb);
                if ($kb === '') $kb = !empty($b['date']) ? $b['date'] . ' 00:00:00' : '1970-01-01 00:00:00';
                $cmp = strcmp($kb, $ka);
                return $cmp !== 0 ? $cmp : ((int)$b['id'] <=> (int)$a['id']);
            });

            $limit = (int)($bound[':limit'][0] ?? 100);
            $offset = (int)($bound[':offset'][0] ?? 0);
            return array_slice($filtered, $offset, $limit);
        }
    }

    $_SERVER['REQUEST_METHOD'] = $spec['method'] ?? 'GET';
    $_GET = $spec['query'] ?? [];
    $GLOBALS['__TEST_AUTH_USER'] = $spec['auth_user'] ?? null;
    $GLOBALS['__TEST_DB'] = new SyntheticSearchPDO($spec['rows'] ?? []);
    $GLOBALS['__TEST_STATUS'] = 200;
    $GLOBALS['__TEST_JSON'] = null;

    function isMethod(string $method): bool { return strtoupper($_SERVER['REQUEST_METHOD'] ?? '') === strtoupper($method); }
    function sanitizeString(?string $value): string { return $value === null ? '' : trim(str_replace("\0", '', $value)); }
    function getDB(): PDO { return $GLOBALS['__TEST_DB']; }
    function jsonSuccess($data = null, string $message = 'OK', int $status = 200, ?array $meta = null): void {
        $GLOBALS['__TEST_STATUS'] = $status;
        $payload = ['success' => true, 'message' => $message, 'data' => $data];
        if ($meta !== null) $payload['meta'] = $meta;
        $GLOBALS['__TEST_JSON'] = $payload;
        exit;
    }
    function jsonError(string $message, int $status = 400, array $errors = []): void {
        $GLOBALS['__TEST_STATUS'] = $status;
        $payload = ['success' => false, 'message' => $message];
        if (!empty($errors)) $payload['errors'] = $errors;
        $GLOBALS['__TEST_JSON'] = $payload;
        exit;
    }
    function jsonMethodNotAllowed(string $allowed = 'GET'): void { jsonError('Method not allowed', 405); }

    register_shutdown_function(function () {
        echo json_encode([
            'status' => $GLOBALS['__TEST_STATUS'],
            'body'   => $GLOBALS['__TEST_JSON'],
            'sql'    => $GLOBALS['__TEST_DB']->executedSql,
            'binds'  => $GLOBALS['__TEST_DB']->executedBinds,
        ], JSON_UNESCAPED_UNICODE);
    });

    $endpointPath = __DIR__ . '/../api/entities/treasury/search.php';
    $src = (string) file_get_contents($endpointPath);
    $src = str_replace(
        "require_once __DIR__ . '/../../../core/bootstrap.php';",
        "// stubbed bootstrap",
        $src
    );
    $src = str_replace(
        "require_once __DIR__ . '/../../../api/middleware/auth.php';",
        '$authUser = $GLOBALS[\'__TEST_AUTH_USER\']; if ($authUser === null) jsonError(\'غير مصرح\', 401);',
        $src
    );
    $src = str_replace(
        "require_once __DIR__ . '/../../../core/allFormsSearchDates.php';",
        "// already loaded",
        $src
    );
    $src = str_replace(
        "require_once __DIR__ . '/../../../repositories/TreasuryRepository2.php';",
        "// already loaded",
        $src
    );

    eval('?>' . $src);
    exit;
}

function runSearchWorker(array $spec): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --worker';
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Failed to start worker');
    fwrite($pipes[0], json_encode($spec));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        throw new RuntimeException("Worker exited {$code}: {$err}");
    }
    $decoded = json_decode((string)$out, true);
    if (!is_array($decoded)) throw new RuntimeException("Invalid worker output: {$out}");
    return $decoded;
}

$fixtureRows = [
    ['id' => 1, 'username' => 'u1', 'type' => 'deposit',  'effect' => 'capital_deposit',    'amount' => 100000, 'date' => '2026-10-01', 'applied_at' => '2026-10-01 09:00:00', 'client_name' => 'أحمد علي', 'description' => 'إيداع افتتاحي', 'note' => 'ملاحظة سرية', 'receipt_number' => 'R-999', 'reference_id' => 'REF-777', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 2, 'username' => 'u1', 'type' => 'withdraw', 'effect' => 'owner_deduction',    'amount' => 15000,  'date' => '2026-10-02', 'applied_at' => '2026-10-02 10:00:00', 'client_name' => 'أحمد علي', 'description' => 'سلفة سريعة', 'note' => 'خصم', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 3, 'username' => 'u1', 'type' => 'withdraw', 'effect' => 'salfa',              'amount' => 20000,  'date' => '2026-10-03', 'applied_at' => '2026-10-03 10:00:00', 'client_name' => 'محمد', 'description' => 'خصم 50% فقط', 'note' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 4, 'username' => 'u1', 'type' => 'withdraw', 'effect' => 'receipt_payout',     'amount' => 30000,  'date' => '2026-10-04', 'applied_at' => '2026-10-04 10:00:00', 'client_name' => 'سمير', 'description' => 'test_underscore', 'note' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 5, 'username' => 'u1', 'type' => 'withdraw', 'effect' => 'expense',            'amount' => 5000,   'date' => '2026-10-05', 'applied_at' => '2026-10-05 10:00:00', 'client_name' => 'Office', 'description' => 'Paper Supplies', 'note' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 6, 'username' => 'u1', 'type' => 'withdraw', 'effect' => 'salary',             'amount' => 12000,  'date' => '2026-10-06', 'applied_at' => '2026-10-06 10:00:00', 'client_name' => 'خالد', 'description' => 'مرتب شهر', 'note' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 7, 'username' => 'u1', 'type' => 'deposit',  'effect' => 'receipt_adjustment', 'amount' => 4000,   'date' => '2026-10-07', 'applied_at' => '2026-10-07 10:00:00', 'client_name' => 'مصطفى', 'description' => 'فرق تعديل', 'note' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 8, 'username' => 'u1', 'type' => 'deposit',  'effect' => null,                 'amount' => 7000,   'date' => '2026-10-08', 'applied_at' => '2026-10-08 10:00:00', 'client_name' => 'NULL_EFFECT', 'description' => 'حركة بلا نوع', 'note' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 9, 'username' => 'u1', 'type' => 'deposit',  'effect' => 'mandoub_cash_in',    'amount' => 99999,  'date' => '2026-10-09', 'applied_at' => '2026-10-09 10:00:00', 'client_name' => 'مندوب', 'description' => 'حركة مندوب', 'note' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 10,'username' => 'u1', 'type' => 'deposit',  'effect' => 'custody_return_in',  'amount' => 3000,   'date' => '2026-10-10', 'applied_at' => '2026-10-10 10:00:00', 'client_name' => 'عهدة', 'description' => 'رد عهدة', 'note' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 11,'username' => 'u1', 'type' => 'deposit',  'effect' => 'capital_deposit',    'amount' => 50000,  'date' => '2026-10-11', 'applied_at' => '2026-10-11 10:00:00', 'client_name' => 'معكوس', 'description' => 'reversed', 'note' => '', 'is_reversed' => 1, 'deleted_at' => null],
    ['id' => 12,'username' => 'u1', 'type' => 'deposit',  'effect' => 'capital_deposit',    'amount' => 60000,  'date' => '2026-10-12', 'applied_at' => '2026-10-12 10:00:00', 'client_name' => 'محذوف', 'description' => 'deleted', 'note' => '', 'is_reversed' => 0, 'deleted_at' => '2026-10-12 12:00:00'],
    ['id' => 13,'username' => 'u2', 'type' => 'deposit',  'effect' => 'capital_deposit',    'amount' => 70000,  'date' => '2026-10-13', 'applied_at' => '2026-10-13 10:00:00', 'client_name' => 'مستخدم آخر', 'description' => 'other user', 'note' => '', 'is_reversed' => 0, 'deleted_at' => null],
];

// 1. Missing session -> 401
$r = runSearchWorker(['auth_user' => null, 'rows' => $fixtureRows]);
tsAssert($r['status'] === 401, 'Missing session must return 401');

// 2. Ownership enforcement (ignores client-supplied username=u2) + excludes deleted/reversed/mandoub + includes NULL effect
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['username' => 'u2'], 'rows' => $fixtureRows]);
tsAssert($r['status'] === 200 && $r['body']['meta']['total'] === 9, 'Must return 9 active non-mandoub u1 rows');
$ids = array_column($r['body']['data'], 'id');
tsAssert(in_array(8, $ids, true) && !in_array(9, $ids, true) && !in_array(11, $ids, true) && !in_array(12, $ids, true) && !in_array(13, $ids, true), 'NULL effect included; mandoub/reversed/deleted/other-user excluded');

// 3. Summary exact equivalence (total_in excludes custody_return_in; balance includes it)
$sum = $r['body']['meta']['summary'];
tsAssert($sum['total_in'] === 111000, 'total_in must be 100000+4000+7000 = 111000');
tsAssert($sum['balance'] === 32000, 'balance must be (111000+3000) - (15000+20000+30000+5000+12000) = 32000');
tsAssert($sum['total_payout'] === 30000 && $sum['total_salfa'] === 20000 && $sum['total_expense'] === 17000, 'Category totals must match exactly');

// 4. Tabs: payouts & expenses
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['tab' => 'payouts'], 'rows' => $fixtureRows]);
tsAssert(array_column($r['body']['data'], 'id') === [4, 3], 'Payouts tab returns receipt_payout & salfa DESC');
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['tab' => 'expenses'], 'rows' => $fixtureRows]);
tsAssert(array_column($r['body']['data'], 'id') === [6, 5], 'Expenses tab returns salary & expense DESC');

// 4b. Regression: explicit tab=all must NOT be misclassified as expenses due to summary SELECT aggregate
$rAll = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['tab' => 'all'], 'rows' => $fixtureRows]);
tsAssert(
    isset($rAll['sql'][0]) && str_contains($rAll['sql'][0], "effect IN ('expense', 'salary')"),
    'Summary SELECT includes total_expense aggregate expression'
);
tsAssert(
    $rAll['status'] === 200
        && $rAll['body']['meta']['total'] === 9
        && array_column($rAll['body']['data'], 'id') === [10, 8, 7, 6, 5, 4, 3, 2, 1],
    'Explicit tab=all must return all 9 active non-mandoub u1 rows DESC'
);
tsAssert(
    $rAll['body']['meta']['summary'] === [
        'balance'       => 32000,
        'total_in'      => 111000,
        'total_payout'  => 30000,
        'total_salfa'   => 20000,
        'total_expense' => 17000,
    ],
    'Explicit tab=all summary aggregates must cover all 9 rows'
);

// 5. Inclusive dates
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['from_date' => '2026-10-03', 'to_date' => '2026-10-05'], 'rows' => $fixtureRows]);
tsAssert(array_column($r['body']['data'], 'id') === [5, 4, 3], 'Inclusive date range');

// 6. Strict text search ONLY client_name & description (no note, amount, receipt_number, reference_id, effect label)
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['q' => 'paper'], 'rows' => $fixtureRows]);
tsAssert(array_column($r['body']['data'], 'id') === [5], 'Case-insensitive description match');
foreach (['ملاحظة سرية', '1000', 'R-999', 'REF-777', 'إيداع رأس مال'] as $excluded) {
    $r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['q' => $excluded], 'rows' => $fixtureRows]);
    tsAssert($r['body']['meta']['total'] === 0, "Excluded field term '{$excluded}' must not match");
}

// 7. Literal % and _ handling
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['q' => '50%'], 'rows' => $fixtureRows]);
tsAssert(array_column($r['body']['data'], 'id') === [3], 'Literal % must match only 50%');
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['q' => 'test_u'], 'rows' => $fixtureRows]);
tsAssert(array_column($r['body']['data'], 'id') === [4], 'Literal _ must match only test_underscore');

// 8. Fixed 6 effects + AND combination
foreach (['capital_deposit' => [1], 'owner_deduction' => [2], 'salfa' => [3], 'receipt_adjustment' => [7], 'expense' => [5], 'salary' => [6]] as $eff => $expected) {
    $r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['effect' => $eff], 'rows' => $fixtureRows]);
    tsAssert(array_column($r['body']['data'], 'id') === $expected, "Effect {$eff}");
}
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['q' => 'أحمد', 'effect' => 'owner_deduction'], 'rows' => $fixtureRows]);
tsAssert(array_column($r['body']['data'], 'id') === [2], 'AND combination q + effect');

// 9. Validation errors -> 400
foreach ([
    ['tab' => 'invalid'],
    ['effect' => 'receipt_payout'],
    ['from_date' => '2026-02-31'],
    ['limit' => '0'],
    ['limit' => '101'],
    ['limit' => 'abc'],
    ['offset' => '-1'],
    ['for_print' => '2'],
    ['for_print' => '1', 'offset' => '10'],
] as $badQuery) {
    $r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => $badQuery, 'rows' => $fixtureRows]);
    tsAssert($r['status'] === 400, 'Invalid query must return 400: ' . json_encode($badQuery));
}

// 10. Pagination (250 rows) + deterministic id DESC tie-breaker
$many = [];
for ($i = 1; $i <= 250; $i++) {
    $many[] = ['id' => $i, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 100, 'date' => '2026-10-20', 'applied_at' => '2026-10-20 12:00:00', 'client_name' => 'عميل', 'description' => 'دفعة', 'is_reversed' => 0, 'deleted_at' => null];
}
$p1 = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['offset' => '0', 'limit' => '100'], 'rows' => $many]);
$p2 = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['offset' => '100', 'limit' => '100'], 'rows' => $many]);
$p3 = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['offset' => '200', 'limit' => '100'], 'rows' => $many]);
tsAssert(count($p1['body']['data']) === 100 && $p1['body']['meta']['has_more'] === true, 'Page 1');
tsAssert(count($p2['body']['data']) === 100 && $p2['body']['meta']['has_more'] === true, 'Page 2');
tsAssert(count($p3['body']['data']) === 50 && $p3['body']['meta']['has_more'] === false, 'Page 3');
$allIds = array_merge(array_column($p1['body']['data'], 'id'), array_column($p2['body']['data'], 'id'), array_column($p3['body']['data'], 'id'));
tsAssert($allIds === range(250, 1), 'Tie-breaker id DESC with zero duplicates/gaps');
tsAssert($p1['body']['meta']['summary']['total_in'] === 25000 && $p3['body']['meta']['summary']['total_in'] === 25000, 'Summary constant across pages');

// 11. Print cap (5000 exact boundary allowed; 5001 rejected with empty data)
$p5000 = [];
for ($i = 1; $i <= 5000; $i++) {
    $p5000[] = ['id' => $i, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 100, 'date' => '2026-10-20', 'applied_at' => '2026-10-20 12:00:00', 'client_name' => 'A', 'description' => 'B', 'is_reversed' => 0, 'deleted_at' => null];
}
$exact = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['for_print' => '1', 'offset' => ''], 'rows' => $p5000]);
tsAssert($exact['status'] === 200 && $exact['body']['meta']['exceeds_print_limit'] === false && count($exact['body']['data']) === 5000 && $exact['body']['meta']['total'] === 5000, 'Exact 5000 print boundary and empty print offset must succeed');
$p5001 = $p5000;
$p5001[] = ['id' => 5001, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 100, 'date' => '2026-10-20', 'applied_at' => '2026-10-20 12:00:00', 'client_name' => 'A', 'description' => 'B', 'is_reversed' => 0, 'deleted_at' => null];
$over = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['for_print' => '1'], 'rows' => $p5001]);
tsAssert($over['status'] === 200 && $over['body']['meta']['exceeds_print_limit'] === true && $over['body']['data'] === [] && $over['body']['meta']['total'] === 5001, 'Over 5000 must reject without partial data');

// 12. F4 — NULL date included when only to_date supplied; excluded when from_date supplied
$nullDateRows = [
    ['id' => 1, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 1000, 'date' => null,         'applied_at' => '2026-10-02 10:00:00', 'client_name' => 'بدون تاريخ', 'description' => 'A', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 2, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 2000, 'date' => '2026-10-05', 'applied_at' => '2026-10-05 10:00:00', 'client_name' => 'داخل النطاق', 'description' => 'B', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 3, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 3000, 'date' => '2026-10-20', 'applied_at' => '2026-10-20 10:00:00', 'client_name' => 'بعد النطاق', 'description' => 'C', 'is_reversed' => 0, 'deleted_at' => null],
];
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['to_date' => '2026-10-10'], 'rows' => $nullDateRows]);
tsAssert(array_column($r['body']['data'], 'id') === [2, 1], 'to_date only must include NULL date and exclude > to_date');
tsAssert($r['body']['meta']['summary']['total_in'] === 3000, 'to_date summary must include NULL-date row');
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['from_date' => '2026-10-01', 'to_date' => '2026-10-10'], 'rows' => $nullDateRows]);
tsAssert(array_column($r['body']['data'], 'id') === [2], 'from_date + to_date must exclude NULL date');
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['from_date' => '2026-10-01'], 'rows' => $nullDateRows]);
tsAssert(array_column($r['body']['data'], 'id') === [3, 2], 'from_date only must exclude NULL date');

// 13. Non-GET 405, zero matches, offset >= total, inverted date range, q > 200 chars, array params, literal backslash
$r = runSearchWorker(['method' => 'POST', 'auth_user' => ['username' => 'u1'], 'rows' => $fixtureRows]);
tsAssert($r['status'] === 405, 'POST must return 405');
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['q' => 'لا_يوجد_مطلقا'], 'rows' => $fixtureRows]);
tsAssert($r['status'] === 200 && $r['body']['meta']['total'] === 0 && $r['body']['data'] === [] && $r['body']['meta']['has_more'] === false, 'Zero matches');
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['offset' => '50'], 'rows' => $fixtureRows]);
tsAssert($r['status'] === 200 && $r['body']['data'] === [] && $r['body']['meta']['total'] === 9 && $r['body']['meta']['has_more'] === false, 'offset >= total keeps total & summary');
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['from_date' => '2026-10-20', 'to_date' => '2026-10-01'], 'rows' => $fixtureRows]);
tsAssert($r['status'] === 200 && $r['body']['meta']['total'] === 0, 'Inverted date range returns 0');
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['q' => str_repeat('a', 201)], 'rows' => $fixtureRows]);
tsAssert($r['status'] === 400, 'Query > 200 chars must return 400');
foreach ([['tab' => ['all']], ['effect' => ['salfa']], ['q' => ['abc']], ['for_print' => ['1']], ['limit' => ['10']], ['offset' => ['0']], ['from_date' => ['2026-10-01']]] as $arrQuery) {
    $r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => $arrQuery, 'rows' => $fixtureRows]);
    tsAssert($r['status'] === 400, 'Array param must return 400: ' . json_encode($arrQuery));
}
foreach ([['for_print' => '1', 'offset' => '1'], ['for_print' => '1', 'offset' => '-1'], ['for_print' => '1', 'offset' => 'abc']] as $badPrintOff) {
    $r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => $badPrintOff, 'rows' => $fixtureRows]);
    tsAssert($r['status'] === 400, 'Invalid non-empty print offset must return 400');
}
$bsRows = [['id' => 1, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 100, 'date' => '2026-10-01', 'applied_at' => '2026-10-01 09:00:00', 'client_name' => 'A', 'description' => 'path\\sub', 'is_reversed' => 0, 'deleted_at' => null]];
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['q' => '\\sub'], 'rows' => $bsRows]);
tsAssert(array_column($r['body']['data'], 'id') === [1], 'Literal backslash must match');

// 14. Print combined filters & summary equivalence + PDO::PARAM_INT binds for LIMIT/OFFSET
$scr = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['tab' => 'all', 'from_date' => '2026-10-01', 'to_date' => '2026-10-10', 'q' => 'أحمد', 'effect' => 'owner_deduction'], 'rows' => $fixtureRows]);
$prt = runSearchWorker(['auth_user' => ['username' => 'u1'], 'query' => ['tab' => 'all', 'from_date' => '2026-10-01', 'to_date' => '2026-10-10', 'q' => 'أحمد', 'effect' => 'owner_deduction', 'for_print' => '1'], 'rows' => $fixtureRows]);
tsAssert($scr['body']['data'] === $prt['body']['data'] && $scr['body']['meta']['summary'] === $prt['body']['meta']['summary'], 'Print must match screen search filters and summary exactly');
$dataBinds = $scr['binds'][1] ?? [];
tsAssert(($dataBinds[':limit'][1] ?? null) === PDO::PARAM_INT && ($dataBinds[':offset'][1] ?? null) === PDO::PARAM_INT, 'LIMIT and OFFSET must be bound as PDO::PARAM_INT');

// 15. F5 — Ordering across supported Cairo timestamp formats + date-only & NULL fallbacks + id DESC tie-breaker
$orderRows = [
    ['id' => 1, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 100, 'date' => null,         'applied_at' => null,                      'client_name' => 'both null', 'description' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 2, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 100, 'date' => '2026-10-20', 'applied_at' => null,                      'client_name' => 'date only', 'description' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 3, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 100, 'date' => '2026-10-20', 'applied_at' => '2026-10-20T10:00:00',     'client_name' => 'T tie 3',   'description' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 4, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 100, 'date' => '2026-10-20', 'applied_at' => '2026-10-20 10:00:00',     'client_name' => 'space tie', 'description' => '', 'is_reversed' => 0, 'deleted_at' => null],
    ['id' => 5, 'username' => 'u1', 'type' => 'deposit', 'effect' => 'capital_deposit', 'amount' => 100, 'date' => '2026-10-20', 'applied_at' => '2026-10-20 10:00:00.250', 'client_name' => 'ms newer',  'description' => '', 'is_reversed' => 0, 'deleted_at' => null],
];
$r = runSearchWorker(['auth_user' => ['username' => 'u1'], 'rows' => $orderRows]);
tsAssert(array_column($r['body']['data'], 'id') === [5, 4, 3, 2, 1], 'Supported applied_at formats must order chronologically DESC with id DESC tie-breaker');

echo "PASS: All Treasury search backend assertions succeeded.\n";
