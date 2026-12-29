/**
 * node --test karta/tests_v2/test_reference_scoping_v2.mjs
 *
 * Phase 2 hardening: user-scoped reference lookup/reversal for Treasury & Ledger.
 *
 * Two layers:
 *  1. Static wiring checks — no unscoped getByReference / getActiveByReference /
 *     reverseByReference definitions or calls remain under karta/api or
 *     karta/repositories; migrated callers pass the session username.
 *  2. Behavioral checks — the exact SQL strings are extracted from the PHP
 *     repositories and executed against an in-memory SQLite mirror of the
 *     treasury / vehicle_ledger tables (NOW(3) -> CURRENT_TIMESTAMP only),
 *     proving cross-user lookup/reversal isolation and safe row counts.
 *
 * The PHP counterpart (karta/tests_v2/test_reference_scoping_v2.php) exercises
 * the real repositories against MariaDB and must be run under XAMPP.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { DatabaseSync } from 'node:sqlite';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const KARTA_DIR = path.resolve(__dirname, '..');

const read = (rel) => fs.readFileSync(path.join(KARTA_DIR, rel), 'utf8');

const ledgerRepoSrc = read('repositories/VehicleLedgerRepository.php');
const treasuryRepoSrc = read('repositories/TreasuryRepository2.php');

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** Extract the first quoted SQL string after an anchor in PHP source. */
function extractSqlAfter(src, anchorRe, quote) {
  const anchor = anchorRe.exec(src);
  assert.ok(anchor, `anchor not found: ${anchorRe}`);
  let rest = src.slice(anchor.index);
  // Skip anything before the following prepare( call (e.g. ->format('Y-m-d…')).
  const prepIdx = rest.indexOf('prepare(');
  assert.ok(prepIdx >= 0, `prepare( not found after: ${anchorRe}`);
  rest = rest.slice(prepIdx);
  const quoted = new RegExp(`\\${quote}([\\s\\S]*?)\\${quote}`).exec(rest);
  assert.ok(quoted, `SQL string not found after: ${anchorRe}`);
  return quoted[1].replace(/NOW\(3\)/g, 'CURRENT_TIMESTAMP').trim();
}

/** Slice one method's source: from its anchor to the next method definition. */
function methodSlice(src, anchorRe) {
  const anchor = anchorRe.exec(src);
  assert.ok(anchor, `method anchor not found: ${anchorRe}`);
  const rest = src.slice(anchor.index);
  const next = rest.slice(1).search(/\n    (?:public|private|protected)(?: static)? function /);
  return next > 0 ? rest.slice(0, next + 1) : rest;
}

/** Extract a `$sql = '...';` string literal inside one method (FOR UPDATE suffix excluded). */
function extractSqlVariableAfter(src, anchorRe) {
  const slice = methodSlice(src, anchorRe);
  const m = /\$sql = '([\s\S]*?)';/.exec(slice);
  assert.ok(m, `\$sql assignment not found near: ${anchorRe}`);
  return m[1].replace(/NOW\(3\)/g, 'CURRENT_TIMESTAMP').trim();
}

function makeDb() {
  const db = new DatabaseSync(':memory:');
  db.exec(`
    CREATE TABLE vehicle_ledger (
      id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, username TEXT,
      client_id TEXT, client_type TEXT, client_name TEXT,
      vehicle_id TEXT, vehicle_plate TEXT, vehicle_owner_id TEXT, vehicle_owner_name TEXT,
      type TEXT, effect TEXT, amount INTEGER, reference_type TEXT, reference_id TEXT,
      receipt_number TEXT, date TEXT, applied_at TEXT, note TEXT,
      is_reversed INTEGER, reversed_at TEXT, reversed_by TEXT, deleted_at TEXT,
      created_at TEXT, updated_at TEXT
    );
    CREATE TABLE treasury (
      id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, username TEXT,
      type TEXT, effect TEXT, account_type TEXT, amount INTEGER,
      reference_type TEXT, reference_id TEXT,
      client_id TEXT, client_type TEXT, client_name TEXT, receipt_number TEXT,
      date TEXT, applied_at TEXT, description TEXT, note TEXT,
      is_reversed INTEGER, reversed_at TEXT, reversed_by TEXT, deleted_at TEXT,
      created_at TEXT, updated_at TEXT
    );
  `);
  return db;
}

let seq = 0;
function insertLedger(db, { username, referenceId, referenceType = 'receipt', type = 'deposit', clientType = 'owner', clientId = '1', isReversed = 0, reversedBy = null, deletedAt = null }) {
  seq += 1;
  db.prepare(
    `INSERT INTO vehicle_ledger (uuid, username, client_id, client_type, client_name, type, amount,
       reference_type, reference_id, date, is_reversed, reversed_by, deleted_at, created_at, updated_at)
     VALUES (?, ?, ?, ?, 'Holder', ?, 1000, ?, ?, '2026-01-01', ?, ?, ?, '2026-01-01 00:00:00', '2026-01-01 00:00:00')`
  ).run(`uuid-${seq}`, username, clientId, clientType, type, referenceType, referenceId, isReversed, reversedBy, deletedAt);
}

function insertTreasury(db, { username, referenceId, referenceType = 'receipt', type = 'deposit', isReversed = 0, reversedBy = null, deletedAt = null }) {
  seq += 1;
  db.prepare(
    `INSERT INTO treasury (uuid, username, type, account_type, amount, reference_type, reference_id,
       client_id, client_type, client_name, date, is_reversed, reversed_by, deleted_at, created_at, updated_at)
     VALUES (?, ?, ?, 'cash', 1000, ?, ?, '1', 'owner', 'Holder', '2026-01-01', ?, ?, ?, '2026-01-01 00:00:00', '2026-01-01 00:00:00')`
  ).run(`uuid-${seq}`, username, type, referenceType, referenceId, isReversed, reversedBy, deletedAt);
}

function* walkPhp(dir) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) yield* walkPhp(full);
    else if (entry.name.endsWith('.php')) yield full;
  }
}

// ---------------------------------------------------------------------------
// 1. Static wiring
// ---------------------------------------------------------------------------

test('repositories define only user-scoped reference methods (username first)', () => {
  for (const [name, src] of [['VehicleLedgerRepository', ledgerRepoSrc], ['TreasuryRepository2', treasuryRepoSrc]]) {
    assert.doesNotMatch(src, /function getByReference\(/, `${name}: unscoped getByReference remains`);
    assert.doesNotMatch(src, /function getActiveByReference\(/, `${name}: unscoped getActiveByReference remains`);
    assert.doesNotMatch(src, /function reverseByReference\(/, `${name}: unscoped reverseByReference remains`);
    assert.match(src, /function getByReferenceForUser\(/, `${name}: getByReferenceForUser missing`);
    assert.match(src, /function getActiveByReferenceForUser\(\s*string \$username,/, `${name}: getActiveByReferenceForUser signature`);
    assert.match(src, /function reverseByReferenceForUser\(\s*string \$username,/, `${name}: reverseByReferenceForUser signature`);
    // SQL-level scoping in every reference lookup/reversal.
    assert.match(src, /WHERE username = :u/, `${name}: lookup SQL must scope by username`);
    assert.match(src, /WHERE username = :u\s+AND reference_id = :rid/, `${name}: reverse SQL must scope by username`);
  }
});

test('office-deduction sync reverse is user-scoped in SQL', () => {
  assert.match(ledgerRepoSrc, /WHERE username = :owner_u\s+AND reference_id = :rid/);
  assert.match(ledgerRepoSrc, /':owner_u' => \$username/);
});

test('no unscoped reference calls remain under karta/api or karta/repositories', () => {
  const offenders = [];
  for (const dir of ['api', 'repositories']) {
    for (const file of walkPhp(path.join(KARTA_DIR, dir))) {
      const src = fs.readFileSync(file, 'utf8');
      if (/->getByReference\(/.test(src) || /->getActiveByReference\(/.test(src) || /->reverseByReference\(/.test(src)) {
        offenders.push(path.relative(KARTA_DIR, file));
      }
    }
  }
  assert.deepEqual(offenders, []);
});

test('migrated callers pass the session-derived username', () => {
  const listPhp = read('api/entities/treasury/list.php');
  assert.match(listPhp, /\$username = \$authUser\['username'\]/);
  assert.match(listPhp, /getByReferenceForUser\(\$username, \$refId\)/);

  const editPhp = read('api/financial/treasury-edit.php');
  assert.match(editPhp, /\$username = \$authUser\['username'\]/);
  assert.match(editPhp, /getByReferenceForUser\(\$username, \(string\)\$existing\['reference_id'\]\)/);

  const deletePhp = read('api/financial/treasury-delete.php');
  assert.match(deletePhp, /\$username = \$authUser\['username'\]/);
  assert.match(deletePhp, /reverseByReferenceForUser\(\$username, \(string\)\$existing\['reference_id'\], \$existing\['reference_type'\] \?\? 'salfa'\)/);

  const updatePhp = read('api/financial/receipt-update.php');
  assert.match(updatePhp, /\$username = \$authUser\['username'\]/);
  assert.match(updatePhp, /treasuryRepo->reverseByReferenceForUser\(\$username, strval\(\$receiptId\), 'receipt'\)/);
  assert.match(updatePhp, /ledgerRepo->reverseByReferenceForUser\(\$username, strval\(\$receiptId\), 'receipt'\)/);
});

// ---------------------------------------------------------------------------
// 2. Behavioral — extracted PHP SQL against SQLite mirror
// ---------------------------------------------------------------------------

const ledgerGetSql = extractSqlAfter(ledgerRepoSrc, /function getByReferenceForUser/, "'");
const ledgerReverseSql = extractSqlAfter(ledgerRepoSrc, /function reverseByReferenceForUser/, "'");
const ledgerSyncReverseSql = extractSqlAfter(ledgerRepoSrc, /\$revStmt = \$this->db->prepare\(/, '"');
const treasuryGetSql = extractSqlAfter(treasuryRepoSrc, /function getByReferenceForUser/, "'");
const treasuryReverseSql = extractSqlAfter(treasuryRepoSrc, /function reverseByReferenceForUser/, "'");
const ledgerActiveSql = extractSqlVariableAfter(ledgerRepoSrc, /function getActiveByReferenceForUser/);
const treasuryActiveSql = extractSqlVariableAfter(treasuryRepoSrc, /function getActiveByReferenceForUser/);

const NOW = '2026-01-02 00:00:00';

test('(1)(2) ledger lookup returns only the requesting user\'s rows for a shared reference', () => {
  const db = makeDb();
  insertLedger(db, { username: 'user-a', referenceId: 'REF-SHARED' });
  insertLedger(db, { username: 'user-b', referenceId: 'REF-SHARED' });
  const stmt = db.prepare(ledgerGetSql);
  const aRows = stmt.all({ u: 'user-a', rid: 'REF-SHARED' });
  const bRows = stmt.all({ u: 'user-b', rid: 'REF-SHARED' });
  assert.equal(aRows.length, 1);
  assert.equal(aRows[0].username, 'user-a');
  assert.equal(bRows.length, 1);
  assert.equal(bRows[0].username, 'user-b');
  assert.equal(stmt.all({ u: 'user-a', rid: 'REF-OTHER' }).length, 0);
});

test('(3)(5) forged cross-user ledger reverse affects 0 rows and leaves owner row active', () => {
  const db = makeDb();
  insertLedger(db, { username: 'user-a', referenceId: 'REF-ONLY-A' });
  const rev = db.prepare(ledgerReverseSql);
  const res = rev.run({ u: 'user-b', rev_by: 'user-b', rid: 'REF-ONLY-A', rt: 'receipt', now: NOW });
  assert.equal(res.changes, 0);
  const rows = db.prepare(ledgerGetSql).all({ u: 'user-a', rid: 'REF-ONLY-A' });
  assert.equal(rows.length, 1);
  assert.equal(rows[0].is_reversed, 0);
});

test('(4)(6) same-user ledger reverse affects only that user; row preserved as reversed', () => {
  const db = makeDb();
  insertLedger(db, { username: 'user-a', referenceId: 'REF-SHARED' });
  insertLedger(db, { username: 'user-b', referenceId: 'REF-SHARED' });
  const rev = db.prepare(ledgerReverseSql);
  const res = rev.run({ u: 'user-a', rev_by: 'user-a', rid: 'REF-SHARED', rt: 'receipt', now: NOW });
  assert.equal(res.changes, 1);
  const aRows = db.prepare(ledgerGetSql).all({ u: 'user-a', rid: 'REF-SHARED' });
  assert.equal(aRows.length, 1);
  assert.equal(aRows[0].is_reversed, 1);
  assert.equal(aRows[0].reversed_by, 'user-a');
  const bRows = db.prepare(ledgerGetSql).all({ u: 'user-b', rid: 'REF-SHARED' });
  assert.equal(bRows[0].is_reversed, 0);
  // Repeat reverse is a safe no-op (already reversed).
  assert.equal(rev.run({ u: 'user-a', rev_by: 'user-a', rid: 'REF-SHARED', rt: 'receipt', now: NOW }).changes, 0);
  // Unknown reference is a safe no-op, not an error.
  assert.equal(rev.run({ u: 'user-a', rev_by: 'user-a', rid: 'REF-MISSING', rt: 'receipt', now: NOW }).changes, 0);
});

test('treasury lookup/reversal are user-scoped the same way', () => {
  const db = makeDb();
  insertTreasury(db, { username: 'user-a', referenceId: 'REF-SHARED' });
  insertTreasury(db, { username: 'user-b', referenceId: 'REF-SHARED' });
  const get = db.prepare(treasuryGetSql);
  assert.equal(get.all({ u: 'user-a', rid: 'REF-SHARED' }).length, 1);
  assert.equal(get.all({ u: 'user-a', rid: 'REF-SHARED' })[0].username, 'user-a');
  const rev = db.prepare(treasuryReverseSql);
  assert.equal(rev.run({ u: 'user-a', rev_by: 'user-a', rid: 'REF-SHARED', rt: 'receipt', now: NOW }).changes, 1);
  const bRows = get.all({ u: 'user-b', rid: 'REF-SHARED' });
  assert.equal(bRows[0].is_reversed, 0);
  assert.equal(rev.run({ u: 'user-b', rev_by: 'user-b', rid: 'REF-SHARED', rt: 'wrong-type', now: NOW }).changes, 0);
});

test('office-deduction sync reverse (extracted SQL) cannot touch another user\'s deductions', () => {
  const db = makeDb();
  insertLedger(db, { username: 'user-a', referenceId: 'RCPT-9', referenceType: 'receipt', type: 'OFFICE_WITHDRAW_AUTO', clientType: 'office' });
  insertLedger(db, { username: 'user-b', referenceId: 'RCPT-9', referenceType: 'receipt', type: 'OFFICE_WITHDRAW_AUTO', clientType: 'office' });
  insertLedger(db, { username: 'user-a', referenceId: 'RCPT-9', referenceType: 'receipt', type: 'deposit', clientType: 'owner' });
  const stmt = db.prepare(ledgerSyncReverseSql);
  const res = stmt.run({ owner_u: 'user-a', rid: 'RCPT-9', u: 'user-a', now: NOW });
  assert.equal(res.changes, 1);
  const active = db.prepare(
    `SELECT username, client_type, type, is_reversed FROM vehicle_ledger WHERE reference_id = 'RCPT-9' ORDER BY username, client_type`
  ).all();
  const byKey = Object.fromEntries(active.map((r) => [`${r.username}:${r.type}`, r.is_reversed]));
  assert.equal(byKey['user-a:OFFICE_WITHDRAW_AUTO'], 1);
  assert.equal(byKey['user-b:OFFICE_WITHDRAW_AUTO'], 0);
  assert.equal(byKey['user-a:deposit'], 0);
});

// ---------------------------------------------------------------------------
// 3. Regression additions: bindings, multi-row, soft-deleted, mixed, active
// ---------------------------------------------------------------------------

test('production execute() bindings map each placeholder to the right variable (per-method slices)', () => {
  for (const [name, src] of [['VehicleLedgerRepository', ledgerRepoSrc], ['TreasuryRepository2', treasuryRepoSrc]]) {
    const getSlice = methodSlice(src, /function getByReferenceForUser/);
    assert.match(getSlice, /function getByReferenceForUser\(string \$username, string \$referenceId\)/, `${name}: getByReferenceForUser signature order`);
    assert.match(getSlice, /':u'\s*=>\s*\$username/, `${name}: get binds :u to $username`);
    assert.match(getSlice, /':rid'\s*=>\s*\$referenceId/, `${name}: get binds :rid to $referenceId`);

    const activeSlice = methodSlice(src, /function getActiveByReferenceForUser/);
    assert.match(activeSlice, /':u'\s*=>\s*\$username/, `${name}: getActive binds :u to $username`);
    assert.match(activeSlice, /':rid'\s*=>\s*\$referenceId/, `${name}: getActive binds :rid to $referenceId`);
    assert.match(activeSlice, /':rt'\s*=>\s*\$referenceType/, `${name}: getActive binds :rt to $referenceType`);

    const revSlice = methodSlice(src, /function reverseByReferenceForUser/);
    assert.match(revSlice, /':u'\s*=>\s*\$username/, `${name}: reverse binds :u to $username`);
    assert.match(revSlice, /':rev_by'\s*=>\s*\$username/, `${name}: reverse binds :rev_by to $username`);
    assert.match(revSlice, /':rid'\s*=>\s*\$referenceId/, `${name}: reverse binds :rid to $referenceId`);
    assert.match(revSlice, /':rt'\s*=>\s*\$referenceType/, `${name}: reverse binds :rt to $referenceType`);
  }
  const syncSlice = methodSlice(ledgerRepoSrc, /function syncOfficeDeductionsForReceipt/);
  assert.match(syncSlice, /WHERE username = :owner_u/, 'sync reverse SQL scopes by :owner_u');
  assert.match(syncSlice, /':owner_u'\s*=>\s*\$username/, 'sync binds :owner_u to $username');
  assert.match(syncSlice, /':rid'\s*=>\s*\$receiptId/, 'sync binds :rid to $receiptId');
});

test('(A) multi-row ledger reverse affects every own active row (n=2) and no others', () => {
  const db = makeDb();
  insertLedger(db, { username: 'user-a', referenceId: 'REF-MULTI' });
  insertLedger(db, { username: 'user-a', referenceId: 'REF-MULTI' });
  insertLedger(db, { username: 'user-b', referenceId: 'REF-MULTI' });
  insertLedger(db, { username: 'user-b', referenceId: 'REF-MULTI' });
  const rev = db.prepare(ledgerReverseSql);
  assert.equal(rev.run({ u: 'user-a', rev_by: 'user-a', rid: 'REF-MULTI', rt: 'receipt', now: NOW }).changes, 2);
  const get = db.prepare(ledgerGetSql);
  const aRows = get.all({ u: 'user-a', rid: 'REF-MULTI' });
  assert.equal(aRows.length, 2);
  assert.ok(aRows.every((r) => r.is_reversed === 1));
  const bRows = get.all({ u: 'user-b', rid: 'REF-MULTI' });
  assert.equal(bRows.length, 2);
  assert.ok(bRows.every((r) => r.is_reversed === 0));
  const activeLeft = db.prepare(
    `SELECT COUNT(*) AS c FROM vehicle_ledger WHERE username = 'user-a' AND reference_id = 'REF-MULTI' AND is_reversed = 0 AND deleted_at IS NULL`
  ).get();
  assert.equal(activeLeft.c, 0);
});

test('(A) multi-row treasury reverse affects every own active row (n=2) and no others', () => {
  const db = makeDb();
  insertTreasury(db, { username: 'user-a', referenceId: 'REF-MULTI' });
  insertTreasury(db, { username: 'user-a', referenceId: 'REF-MULTI' });
  insertTreasury(db, { username: 'user-b', referenceId: 'REF-MULTI' });
  insertTreasury(db, { username: 'user-b', referenceId: 'REF-MULTI' });
  const rev = db.prepare(treasuryReverseSql);
  assert.equal(rev.run({ u: 'user-a', rev_by: 'user-a', rid: 'REF-MULTI', rt: 'receipt', now: NOW }).changes, 2);
  const get = db.prepare(treasuryGetSql);
  const aRows = get.all({ u: 'user-a', rid: 'REF-MULTI' });
  assert.equal(aRows.length, 2);
  assert.ok(aRows.every((r) => r.is_reversed === 1));
  const bRows = get.all({ u: 'user-b', rid: 'REF-MULTI' });
  assert.equal(bRows.length, 2);
  assert.ok(bRows.every((r) => r.is_reversed === 0));
});

test('(A) multi-row office sync reverse reverses both own office groups, nothing else', () => {
  const db = makeDb();
  insertLedger(db, { username: 'user-a', referenceId: 'RCPT-MULTI', type: 'OFFICE_WITHDRAW_AUTO', clientType: 'office', clientId: '5' });
  insertLedger(db, { username: 'user-a', referenceId: 'RCPT-MULTI', type: 'OFFICE_WITHDRAW_AUTO', clientType: 'office', clientId: '6' });
  insertLedger(db, { username: 'user-b', referenceId: 'RCPT-MULTI', type: 'OFFICE_WITHDRAW_AUTO', clientType: 'office', clientId: '5' });
  insertLedger(db, { username: 'user-b', referenceId: 'RCPT-MULTI', type: 'OFFICE_WITHDRAW_AUTO', clientType: 'office', clientId: '6' });
  insertLedger(db, { username: 'user-a', referenceId: 'RCPT-MULTI', type: 'deposit', clientType: 'owner' });
  const stmt = db.prepare(ledgerSyncReverseSql);
  assert.equal(stmt.run({ owner_u: 'user-a', rid: 'RCPT-MULTI', u: 'user-a', now: NOW }).changes, 2);
  const rows = db.prepare(`SELECT username, client_id, type, is_reversed FROM vehicle_ledger WHERE reference_id = 'RCPT-MULTI'`).all();
  const officeA = rows.filter((r) => r.username === 'user-a' && r.type === 'OFFICE_WITHDRAW_AUTO');
  assert.equal(officeA.length, 2);
  assert.deepEqual(officeA.map((r) => r.client_id).sort(), ['5', '6']);
  assert.ok(officeA.every((r) => r.is_reversed === 1));
  const officeB = rows.filter((r) => r.username === 'user-b' && r.type === 'OFFICE_WITHDRAW_AUTO');
  assert.equal(officeB.length, 2);
  assert.ok(officeB.every((r) => r.is_reversed === 0));
  const depositA = rows.filter((r) => r.username === 'user-a' && r.type === 'deposit');
  assert.equal(depositA.length, 1);
  assert.equal(depositA[0].is_reversed, 0);
});

test('(B) soft-deleted ledger rows are excluded from lookup and untouched by reversal', () => {
  const db = makeDb();
  insertLedger(db, { username: 'user-a', referenceId: 'REF-DELETED' });
  insertLedger(db, { username: 'user-a', referenceId: 'REF-DELETED', deletedAt: '2026-01-01 12:00:00' });
  insertLedger(db, { username: 'user-b', referenceId: 'REF-DELETED' });
  const get = db.prepare(ledgerGetSql);
  const aRows = get.all({ u: 'user-a', rid: 'REF-DELETED' });
  assert.equal(aRows.length, 1);
  assert.equal(aRows[0].deleted_at, null);
  const rev = db.prepare(ledgerReverseSql);
  assert.equal(rev.run({ u: 'user-a', rev_by: 'user-a', rid: 'REF-DELETED', rt: 'receipt', now: NOW }).changes, 1);
  const deletedRows = db.prepare(
    `SELECT is_reversed, deleted_at FROM vehicle_ledger WHERE username = 'user-a' AND reference_id = 'REF-DELETED' AND deleted_at IS NOT NULL`
  ).all();
  assert.equal(deletedRows.length, 1);
  assert.equal(deletedRows[0].is_reversed, 0);
  const bRows = get.all({ u: 'user-b', rid: 'REF-DELETED' });
  assert.equal(bRows.length, 1);
  assert.equal(bRows[0].is_reversed, 0);
});

test('(B) soft-deleted treasury rows are excluded from lookup and untouched by reversal', () => {
  const db = makeDb();
  insertTreasury(db, { username: 'user-a', referenceId: 'REF-DELETED' });
  insertTreasury(db, { username: 'user-a', referenceId: 'REF-DELETED', deletedAt: '2026-01-01 12:00:00' });
  insertTreasury(db, { username: 'user-b', referenceId: 'REF-DELETED' });
  const get = db.prepare(treasuryGetSql);
  const aRows = get.all({ u: 'user-a', rid: 'REF-DELETED' });
  assert.equal(aRows.length, 1);
  assert.equal(aRows[0].deleted_at, null);
  const rev = db.prepare(treasuryReverseSql);
  assert.equal(rev.run({ u: 'user-a', rev_by: 'user-a', rid: 'REF-DELETED', rt: 'receipt', now: NOW }).changes, 1);
  const deletedRows = db.prepare(
    `SELECT is_reversed FROM treasury WHERE username = 'user-a' AND reference_id = 'REF-DELETED' AND deleted_at IS NOT NULL`
  ).all();
  assert.equal(deletedRows.length, 1);
  assert.equal(deletedRows[0].is_reversed, 0);
});

test('(C) mixed already-reversed + active ledger: lookup returns both, reversal counts only the active one', () => {
  const db = makeDb();
  insertLedger(db, { username: 'user-a', referenceId: 'REF-MIXED', isReversed: 1, reversedBy: 'previous-reverser' });
  insertLedger(db, { username: 'user-a', referenceId: 'REF-MIXED' });
  insertLedger(db, { username: 'user-b', referenceId: 'REF-MIXED' });
  const get = db.prepare(ledgerGetSql);
  const before = get.all({ u: 'user-a', rid: 'REF-MIXED' });
  assert.equal(before.length, 2);
  assert.ok(before.some((r) => r.is_reversed === 1 && r.reversed_by === 'previous-reverser'));
  const rev = db.prepare(ledgerReverseSql);
  assert.equal(rev.run({ u: 'user-a', rev_by: 'user-a', rid: 'REF-MIXED', rt: 'receipt', now: NOW }).changes, 1);
  const after = get.all({ u: 'user-a', rid: 'REF-MIXED' });
  assert.equal(after.length, 2);
  const prev = after.find((r) => r.reversed_by === 'previous-reverser');
  assert.ok(prev, 'pre-reversed row must remain unchanged');
  assert.equal(prev.is_reversed, 1);
  const newly = after.find((r) => r.reversed_by === 'user-a');
  assert.ok(newly, 'active row must be reversed by user-a');
  assert.equal(newly.is_reversed, 1);
  const bRows = get.all({ u: 'user-b', rid: 'REF-MIXED' });
  assert.equal(bRows.length, 1);
  assert.equal(bRows[0].is_reversed, 0);
});

test('(C) mixed already-reversed + active treasury: reversal counts only the active one', () => {
  const db = makeDb();
  insertTreasury(db, { username: 'user-a', referenceId: 'REF-MIXED', isReversed: 1, reversedBy: 'previous-reverser' });
  insertTreasury(db, { username: 'user-a', referenceId: 'REF-MIXED' });
  insertTreasury(db, { username: 'user-b', referenceId: 'REF-MIXED' });
  const get = db.prepare(treasuryGetSql);
  assert.equal(get.all({ u: 'user-a', rid: 'REF-MIXED' }).length, 2);
  const rev = db.prepare(treasuryReverseSql);
  assert.equal(rev.run({ u: 'user-a', rev_by: 'user-a', rid: 'REF-MIXED', rt: 'receipt', now: NOW }).changes, 1);
  const after = get.all({ u: 'user-a', rid: 'REF-MIXED' });
  assert.equal(after.length, 2);
  assert.ok(after.some((r) => r.is_reversed === 1 && r.reversed_by === 'previous-reverser'));
  assert.ok(after.some((r) => r.is_reversed === 1 && r.reversed_by === 'user-a'));
  const bRows = get.all({ u: 'user-b', rid: 'REF-MIXED' });
  assert.equal(bRows.length, 1);
  assert.equal(bRows[0].is_reversed, 0);
});

test('(D) getActiveByReferenceForUser ledger SQL returns only own active rows', () => {
  const db = makeDb();
  insertLedger(db, { username: 'user-a', referenceId: 'REF-ACTIVE' });
  insertLedger(db, { username: 'user-b', referenceId: 'REF-ACTIVE' });
  insertLedger(db, { username: 'user-a', referenceId: 'REF-ACTIVE', isReversed: 1, reversedBy: 'previous-reverser' });
  insertLedger(db, { username: 'user-a', referenceId: 'REF-ACTIVE', deletedAt: '2026-01-01 12:00:00' });
  const stmt = db.prepare(ledgerActiveSql);
  const aRows = stmt.all({ u: 'user-a', rid: 'REF-ACTIVE', rt: 'receipt' });
  assert.equal(aRows.length, 1);
  assert.equal(aRows[0].username, 'user-a');
  assert.equal(aRows[0].is_reversed, 0);
  const bRows = stmt.all({ u: 'user-b', rid: 'REF-ACTIVE', rt: 'receipt' });
  assert.equal(bRows.length, 1);
  assert.equal(bRows[0].username, 'user-b');
  assert.equal(stmt.all({ u: 'user-a', rid: 'REF-ACTIVE', rt: 'other-type' }).length, 0);
});

test('(D) getActiveByReferenceForUser treasury SQL returns only own active rows', () => {
  const db = makeDb();
  insertTreasury(db, { username: 'user-a', referenceId: 'REF-ACTIVE' });
  insertTreasury(db, { username: 'user-b', referenceId: 'REF-ACTIVE' });
  insertTreasury(db, { username: 'user-a', referenceId: 'REF-ACTIVE', isReversed: 1, reversedBy: 'previous-reverser' });
  const stmt = db.prepare(treasuryActiveSql);
  const aRows = stmt.all({ u: 'user-a', rid: 'REF-ACTIVE', rt: 'receipt' });
  assert.equal(aRows.length, 1);
  assert.equal(aRows[0].username, 'user-a');
  const bRows = stmt.all({ u: 'user-b', rid: 'REF-ACTIVE', rt: 'receipt' });
  assert.equal(bRows.length, 1);
  assert.equal(bRows[0].username, 'user-b');
});
