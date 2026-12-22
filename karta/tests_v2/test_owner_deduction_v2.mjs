/**
 * node --test karta/tests_v2/test_owner_deduction_v2.mjs
 *
 * Verifies the independent treasury deduction operation ("سلفة" / owner_deduction):
 *   1. Real TreasuryService.createOwnerDeduction / editEntry / deleteEntry / getSummary / getEntries
 *   2. Real resolveOwnerDeductionSelection (exact match, no partial match, deleted exclusion,
 *      duplicate owner name ambiguity & safe ID disambiguation)
 *   3. Server endpoint contract & SQLite transaction rollback simulation
 *   4. Isolation from existing salfa logic, totals, tabs, and modal state
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { DatabaseSync } from 'node:sqlite';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const KARTA_DIR = path.resolve(__dirname, '..');

// Provide minimal browser globals before importing treasury.js
const dispatchedEvents = [];
globalThis.window = {
  location: { origin: 'http://localhost', pathname: '/' },
  dispatchEvent(ev) { dispatchedEvents.push(ev.type); },
  addEventListener() {},
};
globalThis.CustomEvent = class CustomEvent {
  constructor(type, init = {}) {
    this.type = type;
    this.detail = init.detail;
  }
};
globalThis.localStorage = {
  _m: new Map(),
  getItem(k) { return this._m.has(k) ? this._m.get(k) : null; },
  setItem(k, v) { this._m.set(k, String(v)); },
  removeItem(k) { this._m.delete(k); },
};

const { TreasuryService, resolveOwnerDeductionSelection, entryDescriptionDisplay } = await import('../treasury.js');
const { TreasuryRepository } = await import('../services/treasuryRepository.js');
const { ApiConfig } = await import('../services/apiConfig.js');
if (typeof ApiConfig?.setMode === 'function') ApiConfig.setMode('server');

const treasuryJs = fs.readFileSync(path.join(KARTA_DIR, 'treasury.js'), 'utf8');
const entryPhp = fs.readFileSync(path.join(KARTA_DIR, 'api/financial/treasury-entry.php'), 'utf8');
const editPhp = fs.readFileSync(path.join(KARTA_DIR, 'api/financial/treasury-edit.php'), 'utf8');
const deletePhp = fs.readFileSync(path.join(KARTA_DIR, 'api/financial/treasury-delete.php'), 'utf8');

function withMockedDeps(overrides, fn) {
  const origFetch = globalThis.fetch;
  const origGetAll = TreasuryRepository.getAll;
  const origGetById = TreasuryRepository.getById;
  if (overrides.post) {
    globalThis.fetch = async (url, init = {}) => {
      const endpoint = String(url).replace(/^.*\/api/, '');
      const payload = init.body ? JSON.parse(init.body) : {};
      const resBody = await overrides.post(endpoint, payload);
      return {
        ok: resBody.success !== false,
        status: resBody.status || (resBody.success !== false ? 200 : 400),
        headers: { get: () => 'application/json' },
        text: async () => JSON.stringify(resBody),
        json: async () => resBody,
      };
    };
  }
  if (overrides.getAll) TreasuryRepository.getAll = overrides.getAll;
  if (overrides.getById) TreasuryRepository.getById = overrides.getById;
  return Promise.resolve()
    .then(fn)
    .finally(() => {
      globalThis.fetch = origFetch;
      TreasuryRepository.getAll = origGetAll;
      TreasuryRepository.getById = origGetById;
    });
}

test('1. resolveOwnerDeductionSelection enforces exact matching, excludes deleted owners, and disambiguates duplicates', () => {
  const clients = [
    { id: 1, name: 'أحمد علي', phone: '0101', deleted_at: null },
    { id: 2, name: 'محمد حسن', phone: '0102', deleted_at: null },
    { id: 3, name: 'محمد حسن', phone: '0103', deleted_at: null },
    { id: 5, name: 'مالك محذوف', phone: '0105', deleted_at: '2026-01-01' },
  ];

  // Single exact match → Case A
  assert.deepEqual(resolveOwnerDeductionSelection(clients, '  أحمد علي  '), {
    status: 'matched',
    client_id: '1',
    client_type: 'owner',
    client_name: 'أحمد علي',
  });

  // Partial name must NEVER match an existing owner → Case B
  assert.deepEqual(resolveOwnerDeductionSelection(clients, 'أحمد'), {
    status: 'unknown',
    client_id: null,
    client_type: null,
    client_name: 'أحمد',
  });

  // Deleted owners must NOT match → Case B
  assert.deepEqual(resolveOwnerDeductionSelection(clients, 'مالك محذوف').status, 'unknown');

  // Duplicate exact names without explicit ID → ambiguous (never silently pick first!)
  const amb = resolveOwnerDeductionSelection(clients, 'محمد حسن');
  assert.equal(amb.status, 'ambiguous');
  assert.deepEqual(amb.matches.map(m => m.id), [2, 3]);

  // Duplicate exact names with stale/invalid ID → still ambiguous
  assert.equal(resolveOwnerDeductionSelection(clients, 'محمد حسن', '999').status, 'ambiguous');

  // Duplicate exact names with valid explicit ID → matched to that exact owner
  assert.deepEqual(resolveOwnerDeductionSelection(clients, 'محمد حسن', '3'), {
    status: 'matched',
    client_id: '3',
    client_type: 'owner',
    client_name: 'محمد حسن',
  });
});

test('2. TreasuryService.createOwnerDeduction sends exact atomic payloads for Case A (owner) and Case B (unknown name)', async () => {
  const calls = [];
  dispatchedEvents.length = 0;

  await withMockedDeps({
    post: async (url, payload) => {
      calls.push({ url, payload });
      return {
        success: true,
        data: { treasury: { id: calls.length, ...payload, amount: payload.amount } },
      };
    },
  }, async () => {
    // Case A: registered owner with decimal amount (150.75 → 15075 cents)
    await TreasuryService.createOwnerDeduction('u1', {
      client_id: '7',
      client_type: 'owner',
      client_name: 'أحمد علي',
      amount: 150.75,
      date: '2026-12-19',
      note: 'تأمين سيارة',
    });

    // Case B: unknown typed name with decimal float sum (0.1 + 0.2 → 30 cents)
    await TreasuryService.createOwnerDeduction('u1', {
      client_id: null,
      client_type: null,
      client_name: 'شخص غير مسجل',
      amount: 0.1 + 0.2,
      date: '2026-12-19',
      note: '',
    });

    // Reject zero/negative amount
    await assert.rejects(
      () => TreasuryService.createOwnerDeduction('u1', { client_id: null, client_type: null, client_name: 'س', amount: 0, date: '2026-12-19' }),
      /أكبر من صفر/
    );

    // Reject non-owner client_type with client_id
    await assert.rejects(
      () => TreasuryService.createOwnerDeduction('u1', { client_id: '7', client_type: 'office', client_name: 'مكتب', amount: 50, date: '2026-12-19' }),
      /غير صالح/
    );
  });

  assert.equal(calls.length, 2);

  // Case A assertions
  const caseA = calls[0];
  assert.equal(caseA.url, '/financial/treasury-entry.php');
  assert.equal(caseA.payload.type, 'withdraw');
  assert.equal(caseA.payload.effect, 'owner_deduction');
  assert.equal(caseA.payload.account_type, 'cash');
  assert.equal(caseA.payload.amount, 15075);
  assert.equal(caseA.payload.reference_type, 'owner_deduction');
  assert.equal(caseA.payload.client_id, '7');
  assert.equal(caseA.payload.client_type, 'owner');
  assert.equal(caseA.payload.client_name, 'أحمد علي');
  assert.equal(caseA.payload.note, 'تأمين سيارة');
  assert.ok(caseA.payload.ledger_op, 'Case A must include linked ledger_op');
  assert.equal(caseA.payload.ledger_op.type, 'withdraw');
  assert.equal(caseA.payload.ledger_op.effect, 'owner_deduction');
  assert.equal(caseA.payload.ledger_op.amount, 15075);
  assert.equal(caseA.payload.ledger_op.client_id, '7');
  assert.equal(caseA.payload.ledger_op.client_type, 'owner');
  assert.equal(caseA.payload.ledger_op.reference_type, 'owner_deduction');
  assert.equal(caseA.payload.ledger_op.reference_id, caseA.payload.reference_id);
  assert.equal(caseA.payload.ledger_op.note, 'سلفة — تأمين سيارة');

  // Case B assertions
  const caseB = calls[1];
  assert.equal(caseB.url, '/financial/treasury-entry.php');
  assert.equal(caseB.payload.type, 'withdraw');
  assert.equal(caseB.payload.effect, 'owner_deduction');
  assert.equal(caseB.payload.account_type, 'cash');
  assert.equal(caseB.payload.amount, 30);
  assert.equal(caseB.payload.reference_type, 'owner_deduction');
  assert.equal(caseB.payload.client_id, null);
  assert.equal(caseB.payload.client_type, null);
  assert.equal(caseB.payload.client_name, 'شخص غير مسجل');
  assert.equal(caseB.payload.note, 'سلفة');
  assert.equal(caseB.payload.ledger_op, null);
  assert.notEqual(caseA.payload.reference_id, caseB.payload.reference_id);

  assert.deepEqual(dispatchedEvents, ['treasury:changed', 'treasury:changed']);
});

test('3. getSummary, getEntries, editEntry, and deleteEntry treat owner_deduction as independent editable withdrawal', async () => {
  const sampleEntries = [
    { id: 1, username: 'u1', type: 'deposit', effect: 'capital_deposit', amount: 100000, date: '2026-12-19', applied_at: '2026-12-19T10:00:00', is_reversed: 0 },
    { id: 2, username: 'u1', type: 'withdraw', effect: 'salfa', amount: 20000, date: '2026-12-19', applied_at: '2026-12-19T10:01:00', is_reversed: 0 },
    { id: 3, username: 'u1', type: 'withdraw', effect: 'owner_deduction', amount: 15050, date: '2026-12-19', applied_at: '2026-12-19T10:02:00', is_reversed: 0, client_id: '7', client_type: 'owner', client_name: 'أحمد علي', reference_type: 'owner_deduction', reference_id: 'ref-od-1' },
    { id: 4, username: 'u1', type: 'withdraw', effect: 'expense', amount: 5000, date: '2026-12-19', applied_at: '2026-12-19T10:03:00', is_reversed: 0 },
    { id: 5, username: 'u1', type: 'withdraw', effect: 'owner_deduction', amount: 99999, date: '2026-12-19', applied_at: '2026-12-19T10:04:00', is_reversed: 1 },
  ];

  const posted = [];
  await withMockedDeps({
    getAll: async () => sampleEntries,
    getById: async (id) => sampleEntries.find(e => e.id === id) || null,
    post: async (url, payload) => {
      posted.push({ url, payload });
      return { success: true, data: { ...sampleEntries[2], ...payload } };
    },
  }, async () => {
    const summary = await TreasuryService.getSummary('u1');
    // Balance: 1000.00 - 200.00 (salfa) - 150.50 (owner_deduction) - 50.00 (expense) = 599.50
    // Reversed owner_deduction (999.99) excluded
    assert.equal(summary.balance, 599.5);
    assert.equal(summary.total_in, 1000);
    assert.equal(summary.total_salfa, 200);
    assert.equal(summary.total_expense, 50);
    assert.equal(summary.total_payout, 0);

    const allTab = await TreasuryService.getEntries('u1', { tab: 'all' });
    const payoutsTab = await TreasuryService.getEntries('u1', { tab: 'payouts' });
    const expensesTab = await TreasuryService.getEntries('u1', { tab: 'expenses' });
    assert.equal(allTab.some(e => e.effect === 'owner_deduction'), true);
    assert.equal(payoutsTab.some(e => e.effect === 'owner_deduction'), false);
    assert.equal(expensesTab.some(e => e.effect === 'owner_deduction'), false);

    // Edit sends only editable fields (never effect/type/client_id)
    await TreasuryService.editEntry('u1', '3', { amount: 175.25, date: '2026-12-20', note: 'تحديث' });
    assert.deepEqual(posted[0], {
      url: '/financial/treasury-edit.php',
      payload: { id: 3, amount: 17525, date: '2026-12-20', note: 'تحديث' },
    });

    // Delete reverses via treasury-delete.php
    await TreasuryService.deleteEntry('u1', '3');
    assert.deepEqual(posted[1], {
      url: '/financial/treasury-delete.php',
      payload: { id: 3 },
    });
  });
});

test('4. In-memory SQLite transaction simulation verifies balances, linked edits/reversals, and rollback on failure', () => {
  const db = new DatabaseSync(':memory:');
  db.exec(`
    CREATE TABLE vehicle_owners (id INTEGER PRIMARY KEY, username TEXT, name TEXT, deleted_at TEXT);
    CREATE TABLE treasury (
      id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, type TEXT, effect TEXT, account_type TEXT,
      amount INTEGER, reference_type TEXT, reference_id TEXT, client_id TEXT, client_type TEXT, client_name TEXT,
      date TEXT, note TEXT, is_reversed INTEGER DEFAULT 0, reversed_at TEXT, reversed_by TEXT, deleted_at TEXT
    );
    CREATE TABLE vehicle_ledger (
      id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, client_id TEXT, client_type TEXT, client_name TEXT,
      type TEXT, effect TEXT, amount INTEGER, reference_type TEXT, reference_id TEXT,
      date TEXT, note TEXT, is_reversed INTEGER DEFAULT 0, reversed_at TEXT, reversed_by TEXT, deleted_at TEXT
    );
  `);

  db.prepare(`INSERT INTO vehicle_owners VALUES (10, 'u1', 'أحمد علي', NULL)`).run();
  db.prepare(`INSERT INTO treasury (username, type, effect, account_type, amount, date, note) VALUES ('u1', 'deposit', 'capital_deposit', 'cash', 100000, '2026-12-19', 'init')`).run();
  db.prepare(`INSERT INTO vehicle_ledger (username, client_id, client_type, client_name, type, effect, amount, reference_type, reference_id, date, note) VALUES ('u1', '10', 'owner', 'أحمد علي', 'deposit', 'receipt_total', 50000, 'receipt', 'rec-1', '2026-12-19', 'init')`).run();

  const treasuryBalance = (u) => db.prepare(`SELECT COALESCE(SUM(CASE WHEN type='deposit' THEN amount ELSE -amount END), 0) AS b FROM treasury WHERE username=? AND is_reversed=0 AND deleted_at IS NULL`).get(u).b;
  const ownerBalance = (u, oid) => db.prepare(`SELECT COALESCE(SUM(CASE WHEN type='deposit' THEN amount ELSE -amount END), 0) AS b FROM vehicle_ledger WHERE username=? AND client_id=? AND client_type='owner' AND is_reversed=0 AND deleted_at IS NULL`).get(u, String(oid)).b;

  // Case A: atomic create for owner 10 (-12550 cents)
  db.exec('BEGIN');
  db.prepare(`INSERT INTO treasury (username, type, effect, account_type, amount, reference_type, reference_id, client_id, client_type, client_name, date, note) VALUES ('u1', 'withdraw', 'owner_deduction', 'cash', 12550, 'owner_deduction', 'od-A', '10', 'owner', 'أحمد علي', '2026-12-19', 'خصم أ')`).run();
  db.prepare(`INSERT INTO vehicle_ledger (username, client_id, client_type, client_name, type, effect, amount, reference_type, reference_id, date, note) VALUES ('u1', '10', 'owner', 'أحمد علي', 'withdraw', 'owner_deduction', 12550, 'owner_deduction', 'od-A', '2026-12-19', 'خصم — خصم أ')`).run();
  db.exec('COMMIT');

  assert.equal(treasuryBalance('u1'), 87450);
  assert.equal(ownerBalance('u1', 10), 37450);

  // Case B: unknown name (-3000 cents) — treasury only, zero new owner/ledger rows
  db.exec('BEGIN');
  db.prepare(`INSERT INTO treasury (username, type, effect, account_type, amount, reference_type, reference_id, client_id, client_type, client_name, date, note) VALUES ('u1', 'withdraw', 'owner_deduction', 'cash', 3000, 'owner_deduction', 'od-B', NULL, NULL, 'غير مسجل', '2026-12-19', 'خصم ب')`).run();
  db.exec('COMMIT');

  assert.equal(treasuryBalance('u1'), 84450);
  assert.equal(ownerBalance('u1', 10), 37450);
  assert.equal(db.prepare(`SELECT COUNT(*) AS c FROM vehicle_owners`).get().c, 1);
  assert.equal(db.prepare(`SELECT COUNT(*) AS c FROM vehicle_ledger WHERE reference_id='od-B'`).get().c, 0);

  // Rollback simulation: failure during ledger write rolls back treasury write
  db.exec('BEGIN');
  db.prepare(`INSERT INTO treasury (username, type, effect, account_type, amount, reference_type, reference_id, client_id, client_type, client_name, date, note) VALUES ('u1', 'withdraw', 'owner_deduction', 'cash', 7777, 'owner_deduction', 'od-FAIL', '10', 'owner', 'أحمد علي', '2026-12-19', 'fail')`).run();
  db.exec('ROLLBACK');
  assert.equal(treasuryBalance('u1'), 84450);
  assert.equal(db.prepare(`SELECT COUNT(*) AS c FROM treasury WHERE reference_id='od-FAIL'`).get().c, 0);

  // Edit Case A updates both linked records
  db.exec('BEGIN');
  db.prepare(`UPDATE treasury SET amount=20000, date='2026-12-20', note='معدل' WHERE username='u1' AND reference_id='od-A' AND reference_type='owner_deduction'`).run();
  db.prepare(`UPDATE vehicle_ledger SET amount=20000, date='2026-12-20', note='خصم — معدل' WHERE username='u1' AND reference_id='od-A' AND reference_type='owner_deduction'`).run();
  db.exec('COMMIT');
  assert.equal(treasuryBalance('u1'), 77000);
  assert.equal(ownerBalance('u1', 10), 30000);
  // Unrelated receipt ledger row untouched
  assert.equal(db.prepare(`SELECT amount FROM vehicle_ledger WHERE reference_id='rec-1'`).get().amount, 50000);

  // Delete Case A reverses both linked records
  db.exec('BEGIN');
  db.prepare(`UPDATE treasury SET is_reversed=1, reversed_at='2026-12-20 12:00:00', reversed_by='u1' WHERE username='u1' AND reference_id='od-A' AND reference_type='owner_deduction'`).run();
  db.prepare(`UPDATE vehicle_ledger SET is_reversed=1, reversed_at='2026-12-20 12:00:00', reversed_by='u1' WHERE username='u1' AND reference_id='od-A' AND reference_type='owner_deduction'`).run();
  db.exec('COMMIT');
  assert.equal(treasuryBalance('u1'), 97000);
  assert.equal(ownerBalance('u1', 10), 50000);

  // Delete Case B reverses only treasury entry
  db.prepare(`UPDATE treasury SET is_reversed=1, reversed_at='2026-12-20 12:00:00', reversed_by='u1' WHERE username='u1' AND reference_id='od-B' AND reference_type='owner_deduction'`).run();
  assert.equal(treasuryBalance('u1'), 100000);
  assert.equal(ownerBalance('u1', 10), 50000);
  db.close();
});

test('5. Static isolation checks confirm dedicated UI/API wiring and untouched salfa behavior', () => {
  // Dedicated UI button, modal IDs, state property, and Arabic label
  assert.match(treasuryJs, /data-action="treasury-owner-deduction"[^>]*>➖ سلفة<\/button>/);
  assert.match(treasuryJs, /case EFFECTS\.OWNER_DEDUCTION:\s*return 'سلفة';/);
  assert.match(treasuryJs, /_ownerDeductionClients:\s*\[\]/);
  for (const id of ['tOwnerDeductionPerson', 'tOwnerDeductionClientsList', 'tOwnerDeductionDisambigWrap', 'tOwnerDeductionOwnerChoice', 'tOwnerDeductionAmount', 'tOwnerDeductionDate', 'tOwnerDeductionNote']) {
    assert.ok(treasuryJs.includes(id), `Expected distinct modal element ID: ${id}`);
  }
  assert.match(treasuryJs, /data-action="treasury-save-owner-deduction"/);

  // Must NOT contaminate payout/expense/mandoub arrays
  const payoutBlock = treasuryJs.match(/const TREASURY_PAYOUT_EFFECTS = Object\.freeze\(\[([\s\S]*?)\]\);/);
  const expenseBlock = treasuryJs.match(/const TREASURY_EXPENSE_EFFECTS = Object\.freeze\(\[([\s\S]*?)\]\);/);
  const mandoubBlock = treasuryJs.match(/const TREASURY_MANDOUB_EFFECTS = Object\.freeze\(\[([\s\S]*?)\]\);/);
  assert.ok(!payoutBlock[1].includes('OWNER_DEDUCTION'));
  assert.ok(!expenseBlock[1].includes('OWNER_DEDUCTION'));
  assert.ok(!mandoubBlock[1].includes('OWNER_DEDUCTION'));

  // Existing salfa functions & PHP blocks intact
  assert.match(treasuryJs, /async function createSalfa\(/);
  assert.match(treasuryJs, /async function _openSalfaModal\(/);
  assert.match(treasuryJs, /async function _saveSalfa\(/);
  assert.match(entryPhp, /if \(\$effect === 'salfa' && \$clientId\)/);
  assert.match(entryPhp, /\$submittedEffect === 'owner_deduction' \|\| \$submittedRefType === 'owner_deduction'/);
  assert.doesNotMatch(entryPhp, /owner_type|broker/i);
  assert.match(entryPhp, /SELECT \* FROM vehicle_owners WHERE id = :id AND username = :u AND deleted_at IS NULL LIMIT 1 FOR UPDATE/);
  assert.match(editPhp, /\$isSalfaWithClient = \(\$existing\['effect'\] \?\? ''\) === 'salfa'/);
  assert.match(editPhp, /getActiveByReferenceForUser\(\$username, \$refId, 'owner_deduction', true\)/);
  assert.match(deletePhp, /\$isSalfaWithClient = \(\$existing\['effect'\] \?\? ''\) === 'salfa'/);
  assert.match(deletePhp, /reverseByReferenceForUser\(\$username, \(string\)\$existing\['reference_id'\], 'owner_deduction'\)/);
});

test('6. owner_deduction description displays saved note (fallback "سلفة") in both table and print without altering other entry types', () => {
  // Owner deduction with specific Arabic note overrides fixed description "خصم"
  assert.equal(
    entryDescriptionDisplay({ effect: 'owner_deduction', description: 'خصم', note: 'مراجعة حساب المالك' }),
    'مراجعة حساب المالك'
  );

  // Owner deduction with a different custom note displays that exact note
  assert.equal(
    entryDescriptionDisplay({ effect: 'owner_deduction', description: 'خصم', note: 'تسوية إيجار شهر ديسمبر' }),
    'تسوية إيجار شهر ديسمبر'
  );

  // Legacy default labels are displayed with the new visible name.
  assert.equal(entryDescriptionDisplay({ effect: 'owner_deduction', description: 'خصم', note: 'خصم' }), 'سلفة');
  assert.equal(entryDescriptionDisplay({ effect: 'owner_deduction', description: 'خصم', note: 'خصم — تأمين سيارة' }), 'سلفة — تأمين سيارة');

  // Empty/whitespace/null notes use the new visible fallback.
  assert.equal(entryDescriptionDisplay({ effect: 'owner_deduction', description: 'سلفة', note: '' }), 'سلفة');
  assert.equal(entryDescriptionDisplay({ effect: 'owner_deduction', description: 'سلفة', note: '   ' }), 'سلفة');
  assert.equal(entryDescriptionDisplay({ effect: 'owner_deduction', description: 'سلفة', note: null }), 'سلفة');
  assert.equal(entryDescriptionDisplay({ effect: 'owner_deduction', description: 'سلفة' }), 'سلفة');

  // Other treasury entry types preserve exact previous description || note || '—' behavior
  assert.equal(entryDescriptionDisplay({ effect: 'expense', description: 'بنزين', note: 'ملاحظة' }), 'بنزين');
  assert.equal(entryDescriptionDisplay({ effect: 'salfa', description: '', note: 'دفعة من المستحق نقدية' }), 'دفعة من المستحق نقدية');
  assert.equal(entryDescriptionDisplay({ effect: 'capital_deposit', description: null, note: null }), '—');
  assert.equal(entryDescriptionDisplay({ effect: 'salary', description: 'مرتب: أحمد', note: 'شهر 12' }), 'مرتب: أحمد');

  // Normal table (_renderEntryRow used by _renderEntries/_appendEntries) and print output (_printTreasuryTab) use _entryDescriptionDisplay(e)
  const renderRowBlock = treasuryJs.match(/function _renderEntryRow\(e\)\s*\{[\s\S]*?\n\}/);
  const renderBlock = treasuryJs.match(/function _renderEntries\(entries\)\s*\{[\s\S]*?\n\}/);
  const appendBlock = treasuryJs.match(/function _appendEntries\(entries\)\s*\{[\s\S]*?\n\}/);
  const printBlock = treasuryJs.match(/function _printTreasuryTab\(\)\s*\{[\s\S]*?\n\}/);
  assert.ok(renderRowBlock && renderRowBlock[0].includes('_entryDescriptionDisplay(e)'), '_renderEntryRow must use _entryDescriptionDisplay(e)');
  assert.ok(renderRowBlock && !renderRowBlock[0].includes('e.description || e.note'), '_renderEntryRow must not bypass _entryDescriptionDisplay(e)');
  assert.ok(renderBlock && renderBlock[0].includes('_renderEntryRow'), '_renderEntries must render rows via _renderEntryRow');
  assert.ok(appendBlock && appendBlock[0].includes('_renderEntryRow'), '_appendEntries must append rows via _renderEntryRow');
  assert.ok(printBlock && printBlock[0].includes('_entryDescriptionDisplay(e)'), '_printTreasuryTab must use _entryDescriptionDisplay(e)');
  assert.ok(printBlock && !printBlock[0].includes('e.description || e.note'), '_printTreasuryTab must not bypass _entryDescriptionDisplay(e)');
});
