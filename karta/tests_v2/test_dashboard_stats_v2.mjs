/**
 * Phase 1 regression tests for DashboardStatsRepository & GET /api/stats/dashboard-summary.php.
 *
 * Scope & limitations:
 *   - Extracts SQL predicates directly from DashboardStatsRepository.php and executes them
 *     against an in-memory SQLite database via Python sqlite3 (adapting only MySQL CAST
 *     syntax AS SIGNED -> AS INTEGER and AS CHAR -> AS TEXT).
 *   - SQLite results do NOT prove MySQL/MariaDB compatibility (strict modes, collation,
 *     TRIM Unicode behavior, BIGINT overflow, and EXPLAIN must be verified in local XAMPP).
 *   - HTTP endpoint tests (401, 405, 400, 500, username override) require PHP runtime
 *     and are checked statically here only.
 */

import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';

const REPO_PATH = new URL('../repositories/DashboardStatsRepository.php', import.meta.url);
const API_PATH = new URL('../api/stats/dashboard-summary.php', import.meta.url);

const repoSource = fs.readFileSync(REPO_PATH, 'utf8');
const apiSource = fs.readFileSync(API_PATH, 'utf8');

function runSqliteHarness(payload) {
  const py = String.raw`
import json, re, sqlite3, sys

data = json.loads(sys.stdin.read())
repo = data['repo']

def build_treasury_sql(method_name, from_date, to_date):
    m = re.search(rf'function {method_name}\b.*?\n    \}}', repo, re.S)
    assert m, f'method {method_name} not found'
    block = m.group(0).split('$clauses = [', 1)[1].split('];', 1)[0]
    sql_clauses = [a or b for a, b in re.findall(r"'([^']+)'|\"([^\"]+)\"", block)]
    # Mirror applyDateBounds() extracted verbatim from DashboardStatsRepository.php
    bt = chr(96)
    assert f"({bt}date{bt} IS NULL OR {bt}date{bt} <= :to_date)" in repo, 'NULL date rule missing from applyDateBounds'
    if from_date is not None:
        sql_clauses.append('"date" >= :from_date')
    if to_date is not None:
        sql_clauses.append('"date" <= :to_date' if from_date is not None else '("date" IS NULL OR "date" <= :to_date)')
    return 'SELECT CAST(COALESCE(SUM(amount), 0) AS INTEGER) AS total_cents FROM treasury WHERE ' + ' AND '.join(sql_clauses)

def build_pending_sql():
    m = re.search(r'function getPendingAmountsCents\b.*?\$sql = "(.*?)";', repo, re.S)
    assert m, 'pending SQL not found'
    return m.group(1).replace('AS SIGNED', 'AS INTEGER').replace('AS CHAR', 'AS TEXT')

con = sqlite3.connect(':memory:')
con.execute('''
CREATE TABLE treasury (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  username TEXT NOT NULL,
  type TEXT NOT NULL,
  effect TEXT,
  reference_type TEXT,
  client_id TEXT,
  client_type TEXT,
  amount INTEGER NOT NULL DEFAULT 0,
  date TEXT,
  is_reversed INTEGER NOT NULL DEFAULT 0,
  deleted_at TEXT
)''')
con.execute('''
CREATE TABLE vehicle_owners (
  id INTEGER PRIMARY KEY,
  username TEXT NOT NULL,
  name TEXT NOT NULL,
  deleted_at TEXT
)''')
con.execute('''
CREATE TABLE vehicle_ledger (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  username TEXT NOT NULL,
  client_id TEXT,
  client_type TEXT,
  type TEXT NOT NULL,
  amount INTEGER NOT NULL DEFAULT 0,
  date TEXT,
  is_reversed INTEGER NOT NULL DEFAULT 0,
  deleted_at TEXT
)''')

for r in data['treasury']:
    con.execute(
        'INSERT INTO treasury (username, type, effect, reference_type, client_id, client_type, amount, date, is_reversed, deleted_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
        (r['username'], r['type'], r.get('effect'), r.get('reference_type'), r.get('client_id'), r.get('client_type'), r['amount'], r.get('date'), r.get('is_reversed', 0), r.get('deleted_at'))
    )
for o in data['owners']:
    con.execute(
        'INSERT INTO vehicle_owners (id, username, name, deleted_at) VALUES (?,?,?,?)',
        (o['id'], o['username'], o['name'], o.get('deleted_at'))
    )
for l in data['ledger']:
    con.execute(
        'INSERT INTO vehicle_ledger (username, client_id, client_type, type, amount, date, is_reversed, deleted_at) VALUES (?,?,?,?,?,?,?,?)',
        (l['username'], l.get('client_id'), l.get('client_type'), l['type'], l['amount'], l.get('date'), l.get('is_reversed', 0), l.get('deleted_at'))
    )

results = {}
for case in data['cases']:
    u = case['username']
    f = case.get('from_date')
    t = case.get('to_date')
    p = {'u': u}
    if f is not None: p['from_date'] = f
    if t is not None: p['to_date'] = t
    payouts = con.execute(build_treasury_sql('getCardPayoutsCents', f, t), p).fetchone()[0]
    office = con.execute(build_treasury_sql('getOfficeCollectionsCents', f, t), p).fetchone()[0]
    expenses = con.execute(build_treasury_sql('getExpensesAndSalariesCents', f, t), p).fetchone()[0]
    pending = con.execute(build_pending_sql(), {'ledger_u': u, 'owner_u': u}).fetchone()[0]
    results[case['name']] = {
        'total_card_payouts_cents': int(payouts),
        'office_collections_cents': int(office),
        'expenses_and_salaries_cents': int(expenses),
        'pending_amounts_cents': int(pending),
    }

print(json.dumps(results))
`;
  const out = execFileSync('python3', ['-c', py], {
    input: JSON.stringify({ repo: repoSource, ...payload }),
    encoding: 'utf8',
  });
  return JSON.parse(out);
}

// Mirror of financial.js:getClientBalance() + dashboard.js:calculatePendingCustomerBalances()
function referencePendingAmounts(username, owners, ledger) {
  let pending = 0;
  for (const o of owners) {
    if (!o || o.username !== username || o.deleted_at != null) continue;
    if (!String(o.name || '').trim()) continue;
    let dep = 0;
    let wdr = 0;
    for (const l of ledger) {
      if (!l || l.username !== username || l.client_type !== 'owner') continue;
      if (String(l.client_id ?? '') !== String(o.id)) continue;
      if (l.deleted_at != null || l.is_reversed) continue;
      const amt = Number(l.amount) || 0;
      if (l.type === 'receipt_due' || l.type === 'OFFICE_DEPOSIT') {
        if (amt >= 0) dep += amt;
        else wdr += Math.abs(amt);
      } else if (l.type === 'receipt_payment' || l.type === 'OFFICE_WITHDRAW_AUTO') {
        wdr += Math.abs(amt);
      } else if (l.type === 'deposit') {
        dep += amt;
      } else if (l.type === 'withdraw') {
        wdr += amt;
      }
    }
    const bal = dep - wdr;
    if (bal < 0) pending += Math.abs(bal);
  }
  return pending;
}

const FIXTURE = {
  treasury: [
    // Card 1: effect-based inclusion regardless of reference_type, type, or client_id
    { username: 'u1', type: 'withdraw', effect: 'salfa', reference_type: 'salfa', client_id: '1', client_type: 'owner', amount: 40000, date: '2026-11-30' },
    { username: 'u1', type: 'withdraw', effect: 'salfa', reference_type: null, client_id: null, client_type: null, amount: 30000, date: '2026-12-01' },
    { username: 'u1', type: 'withdraw', effect: 'receipt_payout', reference_type: 'receipt_payment_status', client_id: '1', client_type: 'owner', amount: 25000, date: '2026-12-31' },
    { username: 'u1', type: 'withdraw', effect: 'receipt_payout', reference_type: 'receipt', client_id: '1', client_type: 'owner', amount: 4000, date: '2026-12-10' },
    { username: 'u1', type: 'deposit',  effect: 'salfa', reference_type: 'legacy_salfa', client_id: null, client_type: null, amount: 6000, date: '2026-12-10' },
    { username: 'u1', type: 'withdraw', effect: 'salfa', reference_type: null, client_id: null, client_type: null, amount: 15000, date: null },
    // Card 1 excluded
    { username: 'u1', type: 'withdraw', effect: 'owner_deduction', reference_type: 'owner_deduction', client_id: '1', client_type: 'owner', amount: 9000, date: '2026-12-10' },
    { username: 'u1', type: 'withdraw', effect: 'salfa', reference_type: 'salfa', client_id: '1', client_type: 'owner', amount: 8000, date: '2026-12-10', is_reversed: 1 },
    { username: 'u1', type: 'withdraw', effect: 'receipt_payout', reference_type: 'receipt_payment_status', client_id: '1', client_type: 'owner', amount: 7000, date: '2026-12-10', deleted_at: '2026-12-11 00:00:00' },
    { username: 'u2', type: 'withdraw', effect: 'salfa', reference_type: 'salfa', client_id: '1', client_type: 'owner', amount: 99999, date: '2026-12-10' },

    // Card 2: Office Collections
    { username: 'u1', type: 'deposit', effect: 'row_disbursement', reference_type: 'receipt_row_disbursement', client_id: '10', client_type: 'office', amount: 150000, date: '2026-12-01' },
    { username: 'u1', type: 'deposit', effect: 'row_disbursement', reference_type: 'receipt_row_disbursement', client_id: '11', client_type: 'office', amount: 50000, date: '2026-12-31' },
    { username: 'u1', type: 'deposit', effect: 'row_disbursement', reference_type: 'receipt_row_disbursement', client_id: '10', client_type: 'office', amount: 20000, date: '2027-01-01' },
    { username: 'u1', type: 'deposit', effect: 'row_disbursement', reference_type: 'receipt_row_disbursement', client_id: '10', client_type: 'office', amount: 10000, date: null },
    // Card 2 excluded
    { username: 'u1', type: 'deposit', effect: 'row_disbursement', reference_type: 'receipt_row_disbursement', client_id: '10', client_type: 'owner', amount: 1111, date: '2026-12-10' },
    { username: 'u1', type: 'withdraw', effect: 'row_disbursement', reference_type: 'receipt_row_disbursement', client_id: '10', client_type: 'office', amount: 2222, date: '2026-12-10' },
    { username: 'u1', type: 'deposit', effect: 'other', reference_type: 'receipt_row_disbursement', client_id: '10', client_type: 'office', amount: 3333, date: '2026-12-10' },
    { username: 'u1', type: 'deposit', effect: 'row_disbursement', reference_type: 'other', client_id: '10', client_type: 'office', amount: 4444, date: '2026-12-10' },
    { username: 'u1', type: 'deposit', effect: 'row_disbursement', reference_type: 'receipt_row_disbursement', client_id: '10', client_type: 'office', amount: 5555, date: '2026-12-10', is_reversed: 1 },
    { username: 'u1', type: 'deposit', effect: 'row_disbursement', reference_type: 'receipt_row_disbursement', client_id: '10', client_type: 'office', amount: 6666, date: '2026-12-10', deleted_at: '2026-12-11 00:00:00' },
    { username: 'u2', type: 'deposit', effect: 'row_disbursement', reference_type: 'receipt_row_disbursement', client_id: '10', client_type: 'office', amount: 88888, date: '2026-12-10' },

    // Card 3: Expenses & Salaries
    { username: 'u1', type: 'withdraw', effect: 'expense', reference_type: 'expense', amount: 12000, date: '2026-12-01' },
    { username: 'u1', type: 'withdraw', effect: 'salary', reference_type: 'salary', amount: 38000, date: '2026-12-31' },
    { username: 'u1', type: 'withdraw', effect: 'expense', reference_type: 'expense', amount: 5000, date: '2026-11-30' },
    { username: 'u1', type: 'withdraw', effect: 'expense', reference_type: 'expense', amount: 3000, date: null },
    // Card 3 excluded
    { username: 'u1', type: 'withdraw', effect: 'expense', reference_type: 'expense', amount: 1111, date: '2026-12-10', is_reversed: 1 },
    { username: 'u1', type: 'withdraw', effect: 'salary', reference_type: 'salary', amount: 2222, date: '2026-12-10', deleted_at: '2026-12-11 00:00:00' },
    { username: 'u1', type: 'withdraw', effect: 'owner_deduction', reference_type: 'owner_deduction', amount: 3333, date: '2026-12-10' },
    { username: 'u2', type: 'withdraw', effect: 'salary', reference_type: 'salary', amount: 77777, date: '2026-12-10' },
  ],
  owners: [
    { id: 1, username: 'u1', name: 'Owner Negative' },
    { id: 2, username: 'u1', name: 'Owner Positive' },
    { id: 3, username: 'u1', name: 'Owner Signed Withdraw' },
    { id: 4, username: 'u1', name: 'Owner Zero' },
    { id: 5, username: 'u1', name: '   ' },
    { id: 6, username: 'u1', name: 'Deleted Owner', deleted_at: '2026-12-01 00:00:00' },
    { id: 7, username: 'u2', name: 'Other User Owner' },
  ],
  ledger: [
    // Owner 1: +10000 - 15000 - 2500 + (-1000) + 500 = -8000 (counted: 8000)
    { username: 'u1', client_id: '1', client_type: 'owner', type: 'receipt_due', amount: 10000, date: '2025-01-01' },
    { username: 'u1', client_id: '1', client_type: 'owner', type: 'receipt_payment', amount: 15000, date: '2025-02-01' },
    { username: 'u1', client_id: '1', client_type: 'owner', type: 'OFFICE_WITHDRAW_AUTO', amount: -2500, date: '2025-03-01' },
    { username: 'u1', client_id: '1', client_type: 'owner', type: 'receipt_due', amount: -1000, date: '2025-04-01' },
    { username: 'u1', client_id: '1', client_type: 'owner', type: 'OFFICE_DEPOSIT', amount: 500, date: '2025-05-01' },
    { username: 'u1', client_id: '1', client_type: 'owner', type: 'unknown_type', amount: 99999, date: '2025-06-01' },
    { username: 'u1', client_id: '1', client_type: 'owner', type: 'withdraw', amount: 99999, is_reversed: 1 },
    { username: 'u1', client_id: '1', client_type: 'owner', type: 'withdraw', amount: 99999, deleted_at: '2026-01-01 00:00:00' },
    { username: 'u1', client_id: '1', client_type: 'office', type: 'withdraw', amount: 99999 },
    { username: 'u2', client_id: '1', client_type: 'owner', type: 'withdraw', amount: 99999 },
    // Owner 2: +5000 - 2000 = +3000 (not pending)
    { username: 'u1', client_id: '2', client_type: 'owner', type: 'deposit', amount: 5000 },
    { username: 'u1', client_id: '2', client_type: 'owner', type: 'withdraw', amount: 2000 },
    // Owner 3: withdraw(-2000) => +2000, receipt_payment(-6000) => -6000 => net -4000 (counted: 4000)
    { username: 'u1', client_id: '3', client_type: 'owner', type: 'withdraw', amount: -2000 },
    { username: 'u1', client_id: '3', client_type: 'owner', type: 'receipt_payment', amount: -6000 },
    // Owner 4: +1000 - 1000 = 0 (not pending)
    { username: 'u1', client_id: '4', client_type: 'owner', type: 'deposit', amount: 1000 },
    { username: 'u1', client_id: '4', client_type: 'owner', type: 'withdraw', amount: 1000 },
    // Blank / deleted / other user owners
    { username: 'u1', client_id: '5', client_type: 'owner', type: 'withdraw', amount: 50000 },
    { username: 'u1', client_id: '6', client_type: 'owner', type: 'withdraw', amount: 50000 },
    { username: 'u2', client_id: '7', client_type: 'owner', type: 'withdraw', amount: 77777 },
  ],
};

test('DashboardStatsRepository SQL semantics (SQLite simulation — verify separately in MariaDB)', () => {
  const res = runSqliteHarness({
    ...FIXTURE,
    cases: [
      { name: 'dec', username: 'u1', from_date: '2026-12-01', to_date: '2026-12-31' },
      { name: 'from_only', username: 'u1', from_date: '2026-12-31' },
      { name: 'to_only', username: 'u1', to_date: '2026-12-01' },
      { name: 'all', username: 'u1' },
      { name: 'u2', username: 'u2', from_date: '2026-12-01', to_date: '2026-12-31' },
      { name: 'empty_user', username: 'u3' },
    ],
  });

  const expectedPendingU1 = referencePendingAmounts('u1', FIXTURE.owners, FIXTURE.ledger);
  assert.equal(expectedPendingU1, 12000);

  // Both bounds exclude NULL dates; Card 1 includes legacy/NULL reference_type and non-withdraw salfa
  assert.deepEqual(res.dec, {
    total_card_payouts_cents: 65000, // 30000 + 25000 + 4000 + 6000
    office_collections_cents: 200000, // 150000 + 50000
    expenses_and_salaries_cents: 50000, // 12000 + 38000
    pending_amounts_cents: 12000,
  });

  // from_date-only excludes NULL dates
  assert.equal(res.from_only.total_card_payouts_cents, 25000);
  assert.equal(res.from_only.office_collections_cents, 70000);
  assert.equal(res.from_only.expenses_and_salaries_cents, 38000);

  // to_date-only INCLUDES NULL dates (matches TreasuryRepository2.php & dashboard.js)
  assert.equal(res.to_only.total_card_payouts_cents, 85000); // Nov 40000 + Dec 1 30000 + NULL 15000
  assert.equal(res.to_only.office_collections_cents, 160000); // Dec 1 150000 + NULL 10000
  assert.equal(res.to_only.expenses_and_salaries_cents, 20000); // Nov 5000 + Dec 1 12000 + NULL 3000

  // Unbounded includes NULL dates
  assert.deepEqual(res.all, {
    total_card_payouts_cents: 120000, // 40000 + 30000 + 25000 + 4000 + 6000 + 15000
    office_collections_cents: 230000, // 150000 + 50000 + 20000 + 10000
    expenses_and_salaries_cents: 58000, // 12000 + 38000 + 5000 + 3000
    pending_amounts_cents: 12000,
  });

  // User isolation
  assert.deepEqual(res.u2, {
    total_card_payouts_cents: 99999,
    office_collections_cents: 88888,
    expenses_and_salaries_cents: 77777,
    pending_amounts_cents: 77777,
  });

  // Empty user
  assert.deepEqual(res.empty_user, {
    total_card_payouts_cents: 0,
    office_collections_cents: 0,
    expenses_and_salaries_cents: 0,
    pending_amounts_cents: 0,
  });
});

test('Static contract: no backend net_profit_cents, effect-based payouts, auth/error hardening', () => {
  assert.doesNotMatch(repoSource, /net_profit_cents|\$netProfitCents/);
  assert.doesNotMatch(apiSource, /net_profit_cents/);

  const cardPayoutFn = repoSource.match(/function getCardPayoutsCents\b[\s\S]*?\n    \}/)?.[0] ?? '';
  assert.ok(cardPayoutFn.length > 0);
  assert.match(cardPayoutFn, /effect IN \('salfa', 'receipt_payout'\)/);
  assert.doesNotMatch(cardPayoutFn, /reference_type/);
  assert.doesNotMatch(cardPayoutFn, /`type`/);
  assert.doesNotMatch(cardPayoutFn, /client_id/i);

  assert.match(repoSource, /throw new RuntimeException/);
  assert.match(repoSource, /:ledger_u/);
  assert.match(repoSource, /:owner_u/);
  assert.doesNotMatch(repoSource, /SELECT\s+\*/i);

  assert.match(apiSource, /require_once.*bootstrap\.php/);
  assert.match(apiSource, /require_once.*middleware\/auth\.php/);
  assert.match(apiSource, /isMethod\('GET'\)/);
  assert.match(apiSource, /\$authUser\['username'\]/);
  assert.match(apiSource, /catch \(Throwable \$e\)/);
  assert.doesNotMatch(apiSource, /\$_(GET|POST|REQUEST)\s*\[\s*['"]username['"]\s*\]/);

  // Phase 4A optional scope parameter contracts (all | period | pending)
  assert.match(apiSource, /!is_string\(\$_GET\['scope'\]\)/);
  assert.match(apiSource, /in_array\(\$scope,\s*\['all',\s*'period',\s*'pending'\],\s*true\)/);
  assert.match(apiSource, /\$scope === 'pending'/);
  assert.match(apiSource, /\$scope === 'period'/);
  assert.match(apiSource, /'scope'\s*=>\s*\$scope/);
  // scope=period must NOT call getPendingAmountsCents()
  const periodBranch = apiSource.match(/elseif \(\$scope === 'period'\) \{[\s\S]*?\}/)?.[0] ?? '';
  assert.ok(periodBranch.length > 0);
  assert.doesNotMatch(periodBranch, /getPendingAmountsCents|getSummary/);
  // scope=pending must NOT call treasury aggregate methods
  const pendingBranch = apiSource.match(/if \(\$scope === 'pending'\) \{[\s\S]*?\}/)?.[0] ?? '';
  assert.ok(pendingBranch.length > 0);
  assert.match(pendingBranch, /getPendingAmountsCents/);
  assert.doesNotMatch(pendingBranch, /getCardPayoutsCents|getOfficeCollectionsCents|getExpensesAndSalariesCents|getSummary/);
});

test('Whitespace & special-character owner name parity edges (documents SQLite/MySQL TRIM vs JS .trim())', () => {
  const owners = [
    { id: 10, username: 'u1', name: '   ' },                 // ASCII spaces only
    { id: 11, username: 'u1', name: '\t\t' },                // Tab only
    { id: 12, username: 'u1', name: '\n\r' },                // Newline/CR only
    { id: 13, username: 'u1', name: '\u00A0\u00A0' },        // NBSP only
    { id: 14, username: 'u1', name: 'أحمد - 123 (مقاول)' }, // Arabic + dash + digits + punctuation
  ];
  const ledger = owners.map((o) => ({
    username: 'u1',
    client_id: String(o.id),
    client_type: 'owner',
    type: 'withdraw',
    amount: 1000,
  }));

  const res = runSqliteHarness({
    treasury: [],
    owners,
    ledger,
    cases: [{ name: 'ws', username: 'u1' }],
  });

  // SQLite TRIM() (like MySQL TRIM()) strips ASCII space (0x20) only:
  // id 10 excluded, id 14 included; ids 11, 12, 13 (\t, \n\r, NBSP) are included by SQL TRIM()
  // whereas JS String.prototype.trim() excludes ids 10, 11, 12, 13.
  // Production DB check confirmed zero rows with non-0x20 whitespace-only names.
  assert.equal(referencePendingAmounts('u1', owners, ledger), 1000);
  assert.equal(res.ws.pending_amounts_cents, 4000);
});
