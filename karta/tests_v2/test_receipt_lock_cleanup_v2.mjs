import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

// Execute the actual _rowStatusLocks and _withReceiptLock source from
// karta/services/receiptRepository.js in isolation (no production exports added).
const source = readFileSync(new URL('../services/receiptRepository.js', import.meta.url), 'utf8');
const startMarker = 'const _rowStatusLocks = new Map();';
const endMarker = '\nexport const ReceiptRepository = {';
const from = source.indexOf(startMarker);
const to = source.indexOf(endMarker, from);
assert.ok(from !== -1 && to !== -1, 'Could not locate _withReceiptLock section in receiptRepository.js');
const lockSource = source.slice(from, to);

function loadLockHarness() {
  const context = vm.createContext({ Map, Promise, String });
  vm.runInContext(
    `${lockSource}\nthis.__locks = _rowStatusLocks;\nthis.__withLock = _withReceiptLock;`,
    context,
    { filename: 'receiptRepository.js' }
  );
  return {
    locks: context.__locks,
    withReceiptLock: context.__withLock,
  };
}

function deferred() {
  let resolve;
  let reject;
  const promise = new Promise((res, rej) => {
    resolve = res;
    reject = rej;
  });
  return { promise, resolve, reject };
}

test('1. Successful operation removes its lock entry after completion', async () => {
  const { locks, withReceiptLock } = loadLockHarness();
  const gate = deferred();

  const task = withReceiptLock(101, async () => {
    assert.equal(locks.size, 1);
    assert.equal(locks.has('101'), true);
    await gate.promise;
    return 'ok-result';
  });

  // Still held while fn() is pending
  assert.equal(locks.size, 1);
  gate.resolve();

  const result = await task;
  assert.equal(result, 'ok-result');
  assert.equal(locks.size, 0);
  assert.equal(locks.has('101'), false);
});

test('2. Rejected operation removes its lock entry and preserves rejection', async () => {
  const { locks, withReceiptLock } = loadLockHarness();
  const boom = new Error('row status update failed');

  await assert.rejects(
    () =>
      withReceiptLock(202, async () => {
        assert.equal(locks.has('202'), true);
        throw boom;
      }),
    (err) => err === boom
  );

  assert.equal(locks.size, 0);
  assert.equal(locks.has('202'), false);
});

test('3. Sequential operations on the same receipt leave no stale lock entry', async () => {
  const { locks, withReceiptLock } = loadLockHarness();

  const first = await withReceiptLock('303', async () => 'first');
  assert.equal(first, 'first');
  assert.equal(locks.size, 0);

  const second = await withReceiptLock(303, async () => 'second');
  assert.equal(second, 'second');
  assert.equal(locks.size, 0);
});

test('4. Concurrent operations on the same receipt remain serialized in FIFO order', async () => {
  const { locks, withReceiptLock } = loadLockHarness();
  const events = [];
  const s1 = deferred();
  const g1 = deferred();
  const s2 = deferred();
  const g2 = deferred();

  const p1 = withReceiptLock(404, async () => {
    events.push('start-1');
    s1.resolve();
    await g1.promise;
    events.push('end-1');
    return 1;
  });

  const p2 = withReceiptLock(404, async () => {
    events.push('start-2');
    s2.resolve();
    await g2.promise;
    events.push('end-2');
    return 2;
  });

  const p3 = withReceiptLock('404', async () => {
    events.push('start-3');
    events.push('end-3');
    return 3;
  });

  await s1.promise;
  assert.deepEqual(events, ['start-1']);

  g1.resolve();
  assert.equal(await p1, 1);
  await s2.promise;
  assert.deepEqual(events, ['start-1', 'end-1', 'start-2']);
  // p1's cleanup must NOT have cleared p3's queued lock entry
  assert.equal(locks.size, 1);
  assert.equal(locks.has('404'), true);

  g2.resolve();
  const [r2, r3] = await Promise.all([p2, p3]);
  assert.equal(r2, 2);
  assert.equal(r3, 3);
  assert.deepEqual(events, ['start-1', 'end-1', 'start-2', 'end-2', 'start-3', 'end-3']);
  assert.equal(locks.size, 0);
});

test('5. Operations on different receipt IDs execute concurrently without blocking each other', async () => {
  const { locks, withReceiptLock } = loadLockHarness();
  const startedA = deferred();
  const startedB = deferred();
  const gateA = deferred();
  const gateB = deferred();
  const started = [];

  const pA = withReceiptLock(1, async () => {
    started.push('A');
    startedA.resolve();
    await gateA.promise;
    return 'A-done';
  });
  const pB = withReceiptLock(2, async () => {
    started.push('B');
    startedB.resolve();
    await gateB.promise;
    return 'B-done';
  });

  await Promise.all([startedA.promise, startedB.promise]);
  assert.deepEqual(started.sort(), ['A', 'B']);
  assert.equal(locks.size, 2);

  gateB.resolve();
  assert.equal(await pB, 'B-done');
  assert.equal(locks.has('2'), false);
  assert.equal(locks.has('1'), true);
  assert.equal(locks.size, 1);

  gateA.resolve();
  assert.equal(await pA, 'A-done');
  assert.equal(locks.size, 0);
});

test('6. Earlier rejected or fulfilled operation never deletes a newer queued lock entry', async () => {
  const { locks, withReceiptLock } = loadLockHarness();
  const g1 = deferred();
  const g2 = deferred();
  const boom = new Error('first op failed');

  const p1 = withReceiptLock(606, async () => {
    await g1.promise;
    throw boom;
  });

  const p2 = withReceiptLock(606, async () => {
    await g2.promise;
    return 'recovered';
  });

  const tailAfterQueue = locks.get('606');
  assert.ok(tailAfterQueue instanceof Object);

  g1.reject(boom);
  await assert.rejects(() => p1, (err) => err === boom);

  // p1's finally must NOT have deleted p2's lock entry
  assert.equal(locks.get('606'), tailAfterQueue);
  assert.equal(locks.size, 1);

  g2.resolve();
  assert.equal(await p2, 'recovered');
  assert.equal(locks.size, 0);
  assert.equal(locks.has('606'), false);
});

test('7. Repeated operations across many distinct receipt IDs leave zero completed lock entries', async () => {
  const { locks, withReceiptLock } = loadLockHarness();

  await Promise.all(
    Array.from({ length: 50 }, (_, idx) =>
      withReceiptLock(`rec-${idx}`, async () => {
        if (idx % 5 === 0) {
          throw new Error(`simulated failure ${idx}`);
        }
        return idx;
      }).catch(() => null)
    )
  );

  assert.equal(locks.size, 0);
});
