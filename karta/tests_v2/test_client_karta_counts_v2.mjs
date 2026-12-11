/**
 * node --test karta/tests_v2/test_client_karta_counts_v2.mjs
 * Executes the endpoint's extracted receipt-count SQL against an in-memory SQLite fixture.
 * CAST AS BINARY is changed to SQLite's equivalent CAST AS BLOB for the test only.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { DatabaseSync } from 'node:sqlite';

const endpoint = readFileSync(new URL('../api/stats/client-karta-counts.php', import.meta.url), 'utf8');
const queryMatch = endpoint.match(/\$stmt\s*=\s*\$db->prepare\(\s*"([\s\S]*?)"\s*\);/);
assert.ok(queryMatch, 'the endpoint should prepare its receipt-count SQL as a string literal');
const productionQuery = queryMatch[1];

test('unpaid receipt counts honor status, deletion, user scope, and exact client grouping', () => {
  assert.match(productionQuery, /COUNT\s*\(\s*\*\s*\)/i);
  assert.match(productionQuery, /username\s*=\s*:u/i);
  assert.match(productionQuery, /deleted_at\s+IS\s+NULL/i);
  assert.match(productionQuery, /payment_status\s*=\s*'unpaid'/i);
  assert.match(productionQuery, /client_id\s+IS\s+NOT\s+NULL/i);
  assert.match(productionQuery, /COALESCE\(client_type,\s*'owner'\)/i);
  assert.match(productionQuery, /CAST\(client_id\s+AS\s+BINARY\)/i);
  assert.doesNotMatch(productionQuery, /payout_status|(?:`rows`|\brows\b)/i);
  assert.match(endpoint, /\$stmt->execute\(\[':u'\s*=>\s*\$authUser\['username'\]\]\)/);
  assert.match(endpoint, /require_once __DIR__ \. '\/\.\.\/\.\.\/repositories\/ReceiptRepository\.php'/);
  const schemaGuardPosition = endpoint.indexOf('new ReceiptRepository($db)');
  const countQueryPosition = endpoint.indexOf('$stmt = $db->prepare(');
  assert.ok(schemaGuardPosition >= 0 && countQueryPosition > schemaGuardPosition,
    'legacy schemas must be assured before the endpoint queries payment_status');

  const db = new DatabaseSync(':memory:');
  try {
    db.exec(`CREATE TABLE receipts (
      id INTEGER PRIMARY KEY,
      username TEXT NOT NULL,
      client_id TEXT,
      client_type TEXT,
      payment_status TEXT,
      payout_status TEXT,
      deleted_at TEXT,
      rows TEXT
    )`);
    const insert = db.prepare(`INSERT INTO receipts
      (username, client_id, client_type, payment_status, payout_status, deleted_at, rows)
      VALUES (?, ?, ?, ?, ?, ?, ?)`);
    const receipt = ({ username = 'alpha', clientId = '7', clientType = 'owner',
      paymentStatus = 'unpaid', payoutStatus = 'unpaid', deletedAt = null, details = [] } = {}) =>
      insert.run(username, clientId, clientType, paymentStatus, payoutStatus, deletedAt, JSON.stringify(details));

    // Different detail counts (including separators) and payout states still mean one
    // eligible receipt apiece; only payment_status controls this counter.
    receipt({ payoutStatus: 'paid', details: [{}, {}, { _type: 'separator' }, {}, {}] });
    receipt({ payoutStatus: 'unpaid', details: [{}, { _type: 'separator' }, {}] });
    receipt({ payoutStatus: 'partial', details: [] });
    receipt({ payoutStatus: 'cancelled', details: [{}, {}] });

    receipt({ paymentStatus: 'paid', payoutStatus: 'unpaid', details: [{}, {}, {}] });
    receipt({ paymentStatus: null, payoutStatus: 'unpaid', details: [{}, {}] });
    receipt({ deletedAt: '2026-12-01 10:00:00', details: [{}, {}, {}] });
    receipt({ username: 'beta', details: [{}, {}, {}] });
    receipt({ clientId: null });

    receipt({ clientId: '8', clientType: null }); // NULL type retains the owner fallback.
    receipt({ clientId: '7', clientType: 'office' }); // Same ID, distinct client type.
    receipt({ clientId: '7', clientType: 'OWNER' }); // Preserve byte-exact PHP key grouping.
    receipt({ clientId: '7 ', clientType: 'owner' }); // Preserve the exact client ID.
    receipt({ clientId: '7', clientType: '' }); // Only NULL, not empty, falls back to owner.

    // SQLite's BLOB cast gives the byte-exact grouping used by MySQL's BINARY cast.
    const sqliteQuery = productionQuery.replaceAll('AS BINARY', 'AS BLOB');
    const result = db.prepare(sqliteQuery).all({ u: 'alpha' });
    const asText = value => value instanceof Uint8Array ? Buffer.from(value).toString('utf8') : String(value);
    const actual = Object.fromEntries(result
      .map(row => [`${asText(row.client_type)}:${asText(row.client_id)}`, Number(row.receipt_count)])
      .sort(([a], [b]) => a.localeCompare(b)));

    assert.deepEqual(actual, {
      ':7': 1,
      'OWNER:7': 1,
      'office:7': 1,
      'owner:7': 4,
      'owner:7 ': 1,
      'owner:8': 1,
    });
  } finally {
    db.close();
  }
});
