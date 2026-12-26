/**
 * test_dashboard_phase2_v2.mjs
 *
 * Automated execution tests for Phase 2 Dashboard frontend integration
 * (`karta/dashboard.js` connected to `GET /api/stats/dashboard-summary.php`).
 *
 * Covers:
 *   1. Day, week (7 days inclusive), month (30 days inclusive), and all quick filters
 *   2. Valid manual custom date range (inclusive, applied only on Apply)
 *   3. Incomplete and reversed manual custom ranges (rejected before state change or API call)
 *   4. Integer-cents Net Profit arithmetic (positive, zero, negative, non-round cents)
 *   5. API failure (HTTP 500 / success: false) — honest error state, no fabricated 0.00
 *   6. Missing, null, string, and non-integer metric values — rejected atomically
 *   7. Pending Amounts and Capital Treasury NOT reloaded on date-filter changes
 *   8. Duplicate request avoidance (active ready quick filter + concurrent in-flight dedup)
 *   9. Stale response protection (slow earlier request dropped after newer filter resolves)
 *  10. Passive sync event propagation (X-Background-Poll: 1) and per-domain event isolation
 *  11. Independent error isolation across Period cards, Pending Amounts, and Capital Treasury
 *  12. Correct URL path (no /api/api/ double prefix) and legacy Net Profit formula no longer shown
 */

import test from 'node:test';
import assert from 'node:assert/strict';

// ── Minimal DOM & browser event harness ──────────────────────────────────────

const elementsById = new Map();
const docListeners = new Map();
const winListeners = new Map();

function makeClassList() {
  const set = new Set();
  return {
    add(...cls) { cls.forEach((c) => set.add(c)); },
    remove(...cls) { cls.forEach((c) => set.delete(c)); },
    toggle(c, force) {
      if (force === undefined) {
        if (set.has(c)) { set.delete(c); return false; }
        set.add(c); return true;
      }
      if (force) set.add(c); else set.delete(c);
      return !!force;
    },
    contains(c) { return set.has(c); },
  };
}

function makeElement(id = '', tagName = 'DIV') {
  return {
    id,
    tagName,
    innerHTML: '',
    textContent: '',
    value: '',
    disabled: false,
    dataset: {},
    style: {},
    classList: makeClassList(),
    addEventListener() {},
    removeEventListener() {},
    appendChild() {},
    closest(selector) {
      if (selector === '#dashboardPage' && (this.id === 'dashboardPage' || this._insideDashboard)) return elementsById.get('dashboardPage');
      if (selector === '#dashCapitalModal' && this.id === 'dashCapitalModal') return this;
      if (selector === '#btnDashModalSave' && this.id === 'btnDashModalSave') return this;
      if (selector === '#capitalHeader' && this.id === 'capitalHeader') return this;
      return null;
    },
    querySelector() { return makeElement(); },
    querySelectorAll() { return []; },
  };
}

function registerId(id) {
  const el = makeElement(id);
  elementsById.set(id, el);
  return el;
}

[
  'dashboardPage',
  'dashboardStatsGrid',
  'capitalTableBody',
  'capitalBalanceVal',
  'dashFromDate',
  'dashToDate',
  'dashFilterMsg',
  'btnRangeDay',
  'btnRangeWeek',
  'btnRangeMonth',
  'btnRangeAll',
  'btnApplyManualDate',
  'capitalSearchInput',
  'capitalHeader',
  'capitalContent',
  'svgCollapseArrow',
  'btnCapitalSearch',
  'btnCapitalClearSearch',
  'btnLoadMoreCapital',
  'capitalPaginationInfo',
  'capitalLoadMoreMsg',
  'btnPrintCapital',
  'dashCapitalModal',
  'dashModalAmount',
  'dashModalDate',
  'dashModalNote',
  'dashModalMsg',
  'btnDashModalSave',
].forEach(registerId);

const dashShellContainer = makeElement('', 'DIV');
elementsById.get('dashboardPage').querySelector = (sel) => (
  sel === '.dashboard-page'
    ? dashShellContainer
    : (sel === '#dashCapitalModal' ? elementsById.get('dashCapitalModal') : null)
);

function syncCapitalCollapsedFromShell() {
  const match = dashShellContainer.innerHTML.match(/id="capitalContent"\s+class="([^"]+)"/);
  if (match) {
    elementsById.get('capitalContent').classList.toggle('hidden', match[1].split(/\s+/).includes('hidden'));
  }
}

function addMapListener(map, type, fn) {
  if (!map.has(type)) map.set(type, []);
  map.get(type).push(fn);
}

async function dispatchDocClick(targetId, dataset = {}) {
  const target = elementsById.get(targetId) || makeElement(targetId);
  target.id = targetId;
  target.dataset = dataset;
  target._insideDashboard = true;
  const listeners = docListeners.get('click') || [];
  for (const fn of listeners) {
    await fn({ target });
  }
}

async function dispatchDocInput(targetId, value) {
  const target = elementsById.get(targetId) || makeElement(targetId);
  target.id = targetId;
  target.value = value;
  target._insideDashboard = true;
  const listeners = docListeners.get('input') || [];
  for (const fn of listeners) {
    await fn({ target });
  }
}

async function dispatchWinEvent(type, detail = undefined) {
  const listeners = winListeners.get(type) || [];
  for (const fn of listeners) {
    await fn({ type, detail });
  }
}

globalThis.window = {
  SERVER_MODE_READY: true,
  location: { protocol: 'http:', host: 'localhost', pathname: '/karta/index.html', origin: 'http://localhost' },
  addEventListener(type, fn) { addMapListener(winListeners, type, fn); },
  removeEventListener() {},
  dispatchEvent(ev) {
    // Invoke synchronously like browser CustomEvent dispatch
    const listeners = winListeners.get(ev.type) || [];
    for (const fn of listeners) fn(ev);
  },
};
globalThis.CustomEvent = class CustomEvent {
  constructor(type, init = {}) {
    this.type = type;
    this.detail = init.detail;
  }
};
globalThis.document = {
  head: { appendChild() {} },
  body: { appendChild() {} },
  getElementById(id) { return elementsById.get(id) || null; },
  createElement(tag) { return makeElement('', String(tag || 'div').toUpperCase()); },
  addEventListener(type, fn) { addMapListener(docListeners, type, fn); },
  removeEventListener() {},
  querySelectorAll() { return []; },
};

const { activateServerMode } = await import('../services/apiConfig.js');
activateServerMode();

const { DateUtils } = await import('../dateUtils.js');
const { AuthModule } = await import('../auth.js');
const { initDashboardPage } = await import('../dashboard.js');

// ── Fetch mock controller ────────────────────────────────────────────────────

function shiftIso(iso, deltaDays) {
  const [y, m, d] = iso.split('-').map(Number);
  const dt = new Date(Date.UTC(y, m - 1, d + deltaDays));
  return `${String(dt.getUTCFullYear()).padStart(4, '0')}-${String(dt.getUTCMonth() + 1).padStart(2, '0')}-${String(dt.getUTCDate()).padStart(2, '0')}`;
}

function jsonResp(payload, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => payload,
    text: async () => JSON.stringify(payload),
  };
}

function createFetchTracker(handler) {
  const calls = [];
  globalThis.fetch = async (url, init = {}) => {
    const u = String(url);
    calls.push({ url: u, headers: init.headers || {} });
    return handler(u, init, calls.length);
  };
  return {
    calls,
    summaryCalls: () => calls.filter((c) => c.url.includes('/stats/dashboard-summary.php')),
    ownerCalls: () => calls.filter((c) => c.url.includes('vehicleOwners') || c.url.includes('owners')),
    capitalCalls: () => calls.filter((c) => c.url.includes('mainCapital') || c.url.includes('capital')),
    reset: () => { calls.length = 0; },
  };
}

function defaultSummary(overrides = {}) {
  return {
    success: true,
    message: 'OK',
    data: {
      total_card_payouts_cents: 100000,
      office_collections_cents: 250000,
      expenses_and_salaries_cents: 50000,
      pending_amounts_cents: 999999, // Must NOT be used by Phase 2 for Card 5
      ...overrides,
    },
    meta: { from_date: null, to_date: null, unit: 'cents' },
  };
}

function makeDefaultHandler(summaryFn = () => jsonResp(defaultSummary())) {
  return async (u, init) => {
    if (u.includes('/auth/login.php')) {
      return jsonResp({ success: true, data: { username: 'tester' } });
    }
    if (u.includes('/stats/dashboard-summary.php')) {
      return summaryFn(u, init);
    }
    if (u.includes('vehicleOwners') || u.includes('owners')) {
      return jsonResp({ success: true, data: [{ id: 1, username: 'tester', name: 'عميل 1', deleted_at: null }] });
    }
    if (u.includes('vehicle-ledger') || u.includes('ledger')) {
      return jsonResp({
        success: true,
        data: [{ id: 1, username: 'tester', client_id: '1', client_type: 'owner', type: 'withdraw', amount: 12500, is_reversed: 0, deleted_at: null }],
      });
    }
    if (u.includes('mainCapital') || u.includes('capital')) {
      return jsonResp({
        success: true,
        data: [{ id: 1, type: 'deposit', amount: 750000, note: 'رأس مال', date: '2026-12-01', created_by: 'tester', created_at: '2026-12-01 10:00:00.000', deleted_at: null }],
        meta: { limit: 100, has_more: false, next_cursor: null, balance_cents: 750000 },
      });
    }
    return jsonResp({ success: true, data: [] });
  };
}

function getCardValues(html) {
  return [...html.matchAll(/<p class="dashboard-stat-value">([\s\S]*?)<\/p>/g)].map((m) => m[1].trim());
}

function getCardDescs(html) {
  return [...html.matchAll(/<p class="dashboard-stat-desc">([\s\S]*?)<\/p>/g)].map((m) => m[1].trim());
}

function getCardClasses(html) {
  return [...html.matchAll(/<div class="dashboard-stat-card ([^"]+)">/g)].map((m) => m[1]);
}

function deferred() {
  let resolve;
  const promise = new Promise((r) => { resolve = r; });
  return { promise, resolve };
}

test('1. Quick filters (day, week, month, all), manual range, and URL path correctness', async () => {
  const today = DateUtils.todayLocal();
  const tracker = createFetchTracker(makeDefaultHandler());

  await AuthModule.login('tester', 'pw');
  await initDashboardPage();

  // Initial load: All (no date params, no /api/api/ double prefix)
  assert.equal(tracker.summaryCalls().length, 1);
  assert.ok(!tracker.summaryCalls()[0].url.includes('/api/api/'), 'Must not double-prefix /api/');
  assert.ok(tracker.summaryCalls()[0].url.endsWith('/api/stats/dashboard-summary.php'));

  // Pending Amounts comes from existing calculation (125.00), NOT API pending_amounts_cents (9999.99)
  let vals = getCardValues(elementsById.get('dashboardStatsGrid').innerHTML);
  assert.ok(vals[4].includes('125.00'), 'Card 5 must preserve existing Pending Amounts source');
  assert.ok(!vals[4].includes('9999.99'), 'Card 5 must NOT switch to API pending_amounts_cents in Phase 2');

  // Phase 3: Capital Treasury starts collapsed and MUST NOT fetch on initial Dashboard load
  assert.equal(tracker.capitalCalls().length, 0, 'Collapsed Capital Treasury must NOT fetch on initial load');
  await dispatchDocClick('capitalHeader'); // Expand to trigger lazy initial load
  assert.equal(tracker.capitalCalls().length, 1);
  assert.ok(elementsById.get('capitalBalanceVal').textContent.includes('7500.00'));

  const ownersAfterInit = tracker.ownerCalls().length;
  const capitalAfterInit = tracker.capitalCalls().length;

  // Day filter
  tracker.reset();
  await dispatchDocClick('btnRangeDay');
  assert.equal(tracker.summaryCalls().length, 1);
  const dayUrl = new URL(tracker.summaryCalls()[0].url, 'http://localhost');
  assert.equal(dayUrl.searchParams.get('from_date'), today);
  assert.equal(dayUrl.searchParams.get('to_date'), today);
  assert.equal(tracker.ownerCalls().length, 0, 'Day filter must NOT reload Pending Amounts');
  assert.equal(tracker.capitalCalls().length, 0, 'Day filter must NOT reload Capital Treasury');

  // Week filter (last 7 days inclusive of today)
  tracker.reset();
  await dispatchDocClick('btnRangeWeek');
  assert.equal(tracker.summaryCalls().length, 1);
  const weekUrl = new URL(tracker.summaryCalls()[0].url, 'http://localhost');
  assert.equal(weekUrl.searchParams.get('from_date'), shiftIso(today, -6));
  assert.equal(weekUrl.searchParams.get('to_date'), today);
  assert.equal(tracker.ownerCalls().length, 0);
  assert.equal(tracker.capitalCalls().length, 0);

  // Month filter (last 30 days inclusive of today)
  tracker.reset();
  await dispatchDocClick('btnRangeMonth');
  assert.equal(tracker.summaryCalls().length, 1);
  const monthUrl = new URL(tracker.summaryCalls()[0].url, 'http://localhost');
  assert.equal(monthUrl.searchParams.get('from_date'), shiftIso(today, -29));
  assert.equal(monthUrl.searchParams.get('to_date'), today);
  assert.equal(tracker.ownerCalls().length, 0);
  assert.equal(tracker.capitalCalls().length, 0);

  // Duplicate click on already-ready active quick filter sends NO extra request
  tracker.reset();
  await dispatchDocClick('btnRangeMonth');
  assert.equal(tracker.summaryCalls().length, 0, 'Clicking active ready quick filter must not resend request');

  // All filter (no date params)
  tracker.reset();
  await dispatchDocClick('btnRangeAll');
  assert.equal(tracker.summaryCalls().length, 1);
  assert.ok(tracker.summaryCalls()[0].url.endsWith('/api/stats/dashboard-summary.php'));
  assert.equal(tracker.ownerCalls().length, 0);
  assert.equal(tracker.capitalCalls().length, 0);

  // Valid manual range (applies only on Apply)
  tracker.reset();
  elementsById.get('dashFromDate').value = '2026-12-01';
  elementsById.get('dashToDate').value = '2026-12-15';
  assert.equal(tracker.summaryCalls().length, 0, 'Typing dates must not trigger request before Apply');
  await dispatchDocClick('btnApplyManualDate');
  assert.equal(tracker.summaryCalls().length, 1);
  const manualUrl = new URL(tracker.summaryCalls()[0].url, 'http://localhost');
  assert.equal(manualUrl.searchParams.get('from_date'), '2026-12-01');
  assert.equal(manualUrl.searchParams.get('to_date'), '2026-12-15');
  assert.equal(tracker.ownerCalls().length, 0);
  assert.equal(tracker.capitalCalls().length, 0);
  assert.ok(elementsById.get('dashFilterMsg').classList.contains('hidden'));
  assert.ok(ownersAfterInit > 0 && capitalAfterInit > 0);
});

test('2. Manual date validation rejects incomplete and reversed ranges without changing state or calling API', async () => {
  const tracker = createFetchTracker(makeDefaultHandler());
  await initDashboardPage();

  // Apply valid baseline range first
  elementsById.get('dashFromDate').value = '2026-12-01';
  elementsById.get('dashToDate').value = '2026-12-10';
  await dispatchDocClick('btnApplyManualDate');
  tracker.reset();

  for (const bad of [
    { from: '', to: '2026-12-10', label: 'missing start date' },
    { from: '2026-12-01', to: '', label: 'missing end date' },
    { from: '', to: '', label: 'both empty' },
    { from: '2026-12-20', to: '2026-12-10', label: 'reversed range' },
    { from: '2026-02-30', to: '2026-03-01', label: 'invalid calendar date' },
  ]) {
    elementsById.get('dashFromDate').value = bad.from;
    elementsById.get('dashToDate').value = bad.to;
    await dispatchDocClick('btnApplyManualDate');
    assert.equal(tracker.summaryCalls().length, 0, `${bad.label} must NOT send API request`);
    assert.equal(elementsById.get('dashFromDate').value, bad.from, `${bad.label} must preserve typed from value`);
    assert.equal(elementsById.get('dashToDate').value, bad.to, `${bad.label} must preserve typed to value`);
    assert.ok(!elementsById.get('dashFilterMsg').classList.contains('hidden'), `${bad.label} must display error message`);
    assert.ok(elementsById.get('dashFilterMsg').textContent.length > 0);
  }
});

test('3. Integer-cents Net Profit arithmetic: positive, zero, negative, and exact formula wording', async () => {
  let current = defaultSummary({
    total_card_payouts_cents: 33333,
    office_collections_cents: 100001,
    expenses_and_salaries_cents: 16667,
  });
  createFetchTracker(makeDefaultHandler(() => jsonResp(current)));

  await initDashboardPage();
  await dispatchDocClick('btnRangeDay');

  // Positive: 100001 - (33333 + 16667) = 50001 -> 500.01
  let html = elementsById.get('dashboardStatsGrid').innerHTML;
  let vals = getCardValues(html);
  let descs = getCardDescs(html);
  let classes = getCardClasses(html);
  assert.ok(vals[0].includes('333.33'));
  assert.ok(vals[1].includes('166.67'));
  assert.ok(vals[2].includes('1000.01'));
  assert.ok(vals[3].includes('500.01'));
  assert.equal(classes[3], 'dashboard-stat-emerald');
  assert.ok(descs[3].includes('المحصل من المكاتب') && descs[3].includes('صرف الكارتات') && descs[3].includes('المصروفات والمرتبات'));
  assert.ok(!descs[3].includes('خانة الصرف'), 'Old receipt-based formula wording must be replaced');

  // Zero: 100000 - (60000 + 40000) = 0 -> 0.00 (emerald)
  current = defaultSummary({
    total_card_payouts_cents: 60000,
    office_collections_cents: 100000,
    expenses_and_salaries_cents: 40000,
  });
  await dispatchDocClick('btnRangeWeek');
  html = elementsById.get('dashboardStatsGrid').innerHTML;
  assert.ok(getCardValues(html)[3].includes('0.00'));
  assert.equal(getCardClasses(html)[3], 'dashboard-stat-emerald');

  // Negative: 50000 - (40000 + 25000) = -15000 -> -150.00 (rose)
  current = defaultSummary({
    total_card_payouts_cents: 40000,
    office_collections_cents: 50000,
    expenses_and_salaries_cents: 25000,
  });
  await dispatchDocClick('btnRangeMonth');
  html = elementsById.get('dashboardStatsGrid').innerHTML;
  assert.ok(getCardValues(html)[3].includes('-150.00'));
  assert.equal(getCardClasses(html)[3], 'dashboard-stat-rose');
});

test('4. API failure and malformed/missing/non-integer metrics show honest error without 0.00', async () => {
  const badResponses = [
    { label: 'HTTP 500', resp: () => jsonResp({ success: false, message: 'خطأ في الخادم' }, 500) },
    { label: 'success false', resp: () => jsonResp({ success: false, message: 'فشل الطلب' }, 200) },
    { label: 'missing card payouts', resp: () => jsonResp({ success: true, data: { office_collections_cents: 100, expenses_and_salaries_cents: 50 } }) },
    { label: 'null office collections', resp: () => jsonResp(defaultSummary({ office_collections_cents: null })) },
    { label: 'string expenses', resp: () => jsonResp(defaultSummary({ expenses_and_salaries_cents: '5000' })) },
    { label: 'float payouts', resp: () => jsonResp(defaultSummary({ total_card_payouts_cents: 100.5 })) },
  ];

  for (const bad of badResponses) {
    createFetchTracker(makeDefaultHandler(bad.resp));
    await initDashboardPage();
    const html = elementsById.get('dashboardStatsGrid').innerHTML;
    const vals = getCardValues(html);
    for (let i = 0; i < 4; i++) {
      assert.equal(vals[i], '—', `${bad.label}: card ${i + 1} must show '—'`);
      assert.ok(!vals[i].includes('0.00'), `${bad.label}: card ${i + 1} must NOT fabricate 0.00`);
    }
    // Pending Amounts & Capital Treasury remain completely intact
    assert.ok(vals[4].includes('125.00'), `${bad.label}: Pending Amounts must remain unaffected`);
    assert.ok(elementsById.get('capitalBalanceVal').textContent.includes('7500.00'), `${bad.label}: Capital Treasury must remain unaffected`);
  }
});

test('5. Stale response protection and concurrent duplicate request avoidance', async () => {
  const slowDay = deferred();
  const fastMonth = deferred();
  let armed = false;
  let calls = 0;

  createFetchTracker(makeDefaultHandler(async (u) => {
    if (!armed) {
      return jsonResp(defaultSummary({ office_collections_cents: 10000, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 }));
    }
    calls++;
    if (u.includes('from_date=')) {
      const sp = new URL(u, 'http://localhost').searchParams;
      if (sp.get('from_date') === sp.get('to_date')) return slowDay.promise;
      return fastMonth.promise;
    }
    return jsonResp(defaultSummary({ office_collections_cents: 10000, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 }));
  }));

  await initDashboardPage();
  await dispatchDocClick('btnRangeAll');
  armed = true;
  calls = 0;

  // Trigger day twice concurrently -> single in-flight request
  const pDay1 = dispatchDocClick('btnRangeDay');
  const pDay2 = dispatchDocClick('btnRangeDay');
  assert.equal(calls, 1, 'Concurrent requests for the same active filter must be deduplicated');

  // Switch to month before day finishes
  const pMonth = dispatchDocClick('btnRangeMonth');
  assert.equal(calls, 2);

  // Month resolves first with 900.00
  fastMonth.resolve(jsonResp(defaultSummary({ office_collections_cents: 90000, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 })));
  await pMonth;
  assert.ok(getCardValues(elementsById.get('dashboardStatsGrid').innerHTML)[2].includes('900.00'));

  // Slow day resolves LAST with 111.00 -> must be dropped!
  slowDay.resolve(jsonResp(defaultSummary({ office_collections_cents: 11100, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 })));
  await Promise.all([pDay1, pDay2]);
  assert.ok(getCardValues(elementsById.get('dashboardStatsGrid').innerHTML)[2].includes('900.00'), 'Stale day response must NOT overwrite newer month result');
});

test('6. Passive sync event propagation, per-domain event isolation, and independent section errors', async () => {
  const tracker = createFetchTracker(makeDefaultHandler());
  await initDashboardPage();

  // Passive treasury:changed propagates X-Background-Poll: 1 and does NOT reload Capital Treasury
  tracker.reset();
  await dispatchWinEvent('treasury:changed', { passive: true });
  assert.equal(tracker.summaryCalls().length, 1);
  assert.equal(tracker.summaryCalls()[0].headers['X-Background-Poll'], '1');
  assert.equal(tracker.ownerCalls().length, 1);
  assert.equal(tracker.capitalCalls().length, 0, 'treasury:changed must NOT reload Capital Treasury');

  // capital:changed reloads Capital Treasury ONLY
  tracker.reset();
  await dispatchWinEvent('capital:changed');
  assert.equal(tracker.capitalCalls().length, 1);
  assert.equal(tracker.summaryCalls().length, 0);
  assert.equal(tracker.ownerCalls().length, 0);

  // owners:changed reloads Pending Amounts ONLY
  tracker.reset();
  await dispatchWinEvent('owners:changed', { passive: true });
  assert.equal(tracker.ownerCalls().length, 1);
  assert.equal(tracker.summaryCalls().length, 0);
  assert.equal(tracker.capitalCalls().length, 0);

  // Pending Amounts failure affects Card 5 ONLY
  createFetchTracker(async (u) => {
    if (u.includes('vehicleOwners') || u.includes('owners')) {
      return jsonResp({ success: false, message: 'فشل العملاء' }, 500);
    }
    return makeDefaultHandler()(u);
  });
  await dispatchWinEvent('owners:changed');
  let vals = getCardValues(elementsById.get('dashboardStatsGrid').innerHTML);
  assert.equal(vals[4], '—');
  assert.ok(vals[2].includes('2500.00'), 'Period cards must remain intact when Pending Amounts fails');
  assert.ok(elementsById.get('capitalBalanceVal').textContent.includes('7500.00'));

  // Capital Treasury failure affects Capital section ONLY
  createFetchTracker(async (u) => {
    if (u.includes('mainCapital') || u.includes('capital')) {
      return jsonResp({ success: false, message: 'فشل الخزنة' }, 500);
    }
    return makeDefaultHandler()(u);
  });
  await dispatchWinEvent('capital:changed');
  assert.equal(elementsById.get('capitalBalanceVal').textContent, '—');
  assert.ok(elementsById.get('capitalTableBody').innerHTML.includes('فشل الخزنة'));
  vals = getCardValues(elementsById.get('dashboardStatsGrid').innerHTML);
  assert.ok(vals[2].includes('2500.00'), 'Period cards must remain intact when Capital Treasury fails');
});

test('7. Cairo midnight rollover forces active day/week/month quick filters to recalculate', async () => {
  const RealDate = globalThis.Date;
  let fakeNowMs = RealDate.parse('2026-12-19T21:55:00Z'); // 2026-12-19 23:55 Africa/Cairo (UTC+2)
  class MockDate extends RealDate {
    constructor(...args) {
      if (args.length === 0) super(fakeNowMs);
      else super(...args);
    }
    static now() { return fakeNowMs; }
  }
  globalThis.Date = MockDate;

  try {
    const tracker = createFetchTracker(makeDefaultHandler());
    await AuthModule.login('tester', 'pw');
    await initDashboardPage();

    // Test each quick filter across Cairo midnight (2026-12-19 -> 2026-12-20)
    for (const [btnId, oldFrom, newFrom] of [
      ['btnRangeDay', '2026-12-19', '2026-12-20'],
      ['btnRangeWeek', '2026-12-13', '2026-12-14'],
      ['btnRangeMonth', '2026-11-20', '2026-11-21'],
    ]) {
      fakeNowMs = RealDate.parse('2026-12-19T21:55:00Z');
      tracker.reset();
      await dispatchDocClick(btnId);
      assert.equal(tracker.summaryCalls().length, 1, `${btnId} before midnight must fetch`);
      const beforeUrl = new URL(tracker.summaryCalls()[0].url, 'http://localhost');
      assert.equal(beforeUrl.searchParams.get('from_date'), oldFrom);
      assert.equal(beforeUrl.searchParams.get('to_date'), '2026-12-19');

      // Advance clock past Africa/Cairo midnight (still 2026-12-19 in UTC!)
      fakeNowMs = RealDate.parse('2026-12-19T22:05:00Z'); // 2026-12-20 00:05 Africa/Cairo
      tracker.reset();
      await dispatchDocClick(btnId);
      assert.equal(tracker.summaryCalls().length, 1, `${btnId} after Cairo midnight must refetch`);
      const afterUrl = new URL(tracker.summaryCalls()[0].url, 'http://localhost');
      assert.equal(afterUrl.searchParams.get('from_date'), newFrom);
      assert.equal(afterUrl.searchParams.get('to_date'), '2026-12-20');
      assert.equal(elementsById.get('dashFromDate').value, newFrom);
      assert.equal(elementsById.get('dashToDate').value, '2026-12-20');
    }
  } finally {
    globalThis.Date = RealDate;
  }
});

test('8. Non-passive mutation refresh does NOT reuse in-flight passive same-key request', async () => {
  const passiveDef = deferred();
  const activeDef = deferred();
  let armed = false;
  let reqCount = 0;

  createFetchTracker(makeDefaultHandler(async (_u, init) => {
    if (!armed) return jsonResp(defaultSummary({ office_collections_cents: 10000, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 }));
    const isPassive = init?.headers?.['X-Background-Poll'] === '1';
    reqCount++;
    return isPassive ? passiveDef.promise : activeDef.promise;
  }));

  await initDashboardPage();
  await dispatchDocClick('btnRangeAll');
  armed = true;

  const pPassive = dispatchWinEvent('treasury:changed', { passive: true });
  const pActive = dispatchWinEvent('treasury:changed'); // non-passive real mutation refresh
  assert.equal(reqCount, 2, 'Non-passive refresh must fire a fresh request instead of reusing passive in-flight promise');

  // Fresh mutation response resolves first (550.00)
  activeDef.resolve(jsonResp(defaultSummary({ office_collections_cents: 55000, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 })));
  await pActive;
  assert.ok(getCardValues(elementsById.get('dashboardStatsGrid').innerHTML)[2].includes('550.00'));

  // Older passive response resolves last (111.00) -> dropped!
  passiveDef.resolve(jsonResp(defaultSummary({ office_collections_cents: 11100, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 })));
  await pPassive;
  assert.ok(getCardValues(elementsById.get('dashboardStatsGrid').innerHTML)[2].includes('550.00'));
});

test('9. User switch resets filters/search and drops previous-user in-flight responses', async () => {
  const oldSum = deferred();
  const oldPend = deferred();
  const oldCap = deferred();
  let activeFetchUser = 'userA';

  const tracker = createFetchTracker(async (u) => {
    if (u.includes('/auth/login.php')) {
      return jsonResp({ success: true, data: { username: activeFetchUser } });
    }
    if (u.includes('/stats/dashboard-summary.php')) {
      if (activeFetchUser === 'hold-userA') return oldSum.promise;
      return jsonResp(defaultSummary({ office_collections_cents: 30000, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 }));
    }
    if (u.includes('vehicleOwners') || u.includes('owners')) {
      if (activeFetchUser === 'hold-userA') return oldPend.promise;
      return jsonResp({ success: true, data: [{ id: 2, username: 'userB', name: 'عميل ب', deleted_at: null }] });
    }
    if (u.includes('vehicle-ledger') || u.includes('ledger')) {
      return jsonResp({ success: true, data: [{ id: 2, username: 'userB', client_id: '2', client_type: 'owner', type: 'withdraw', amount: 4500, is_reversed: 0, deleted_at: null }] });
    }
    if (u.includes('mainCapital') || u.includes('capital')) {
      if (activeFetchUser === 'hold-userA') return oldCap.promise;
      return jsonResp({
        success: true,
        data: [{ id: 2, type: 'deposit', amount: 88800, note: 'إيداع مختلف', date: '2026-12-01', created_by: 'userB', created_at: '2026-12-01 12:00:00.000', deleted_at: null }],
        meta: { limit: 100, has_more: false, next_cursor: null, balance_cents: 88800 },
      });
    }
    return jsonResp({ success: true, data: [] });
  });

  // Session userA sets month filter, expands capital, and applies search term
  await AuthModule.login('userA', 'pw');
  await initDashboardPage();
  await dispatchDocClick('capitalHeader');
  await dispatchDocClick('btnRangeMonth');
  await dispatchDocInput('capitalSearchInput', 'رأس');
  await dispatchDocClick('btnCapitalSearch');

  // Start slow in-flight requests for userA
  activeFetchUser = 'hold-userA';
  const pOldFin = dispatchWinEvent('treasury:changed');
  const pOldCap = dispatchWinEvent('capital:changed');

  // Switch session to userB before userA's slow requests resolve
  activeFetchUser = 'userB';
  await AuthModule.login('userB', 'pw');
  tracker.reset();
  await initDashboardPage();

  // userB must start collapsed on default All filter without inheriting userA's search
  assert.equal(tracker.summaryCalls().length, 1);
  assert.ok(tracker.summaryCalls()[0].url.endsWith('/api/stats/dashboard-summary.php'), 'New user must start on default All filter');
  assert.equal(elementsById.get('dashFromDate').value, '');
  assert.equal(elementsById.get('dashToDate').value, '');
  assert.equal(tracker.capitalCalls().length, 0, 'New user must start with Capital Treasury collapsed');

  // Expand Capital Treasury as userB -> must load unfiltered rows
  await dispatchDocClick('capitalHeader');
  assert.ok(elementsById.get('capitalTableBody').innerHTML.includes('إيداع مختلف'), 'New user capital table must NOT be filtered by previous user search');
  assert.ok(!tracker.capitalCalls()[0].url.includes('search='), 'New user capital request must NOT carry previous user search');

  // Previous user's slow responses resolve LAST -> must be dropped!
  oldSum.resolve(jsonResp(defaultSummary({ office_collections_cents: 99900, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 })));
  oldPend.resolve(jsonResp({ success: true, data: [{ id: 1, username: 'userA', name: 'عميل أ', deleted_at: null }] }));
  oldCap.resolve(jsonResp({
    success: true,
    data: [{ id: 1, type: 'deposit', amount: 66600, note: 'بيان قديم', date: '2026-12-01', created_by: 'userA', created_at: '2026-12-01 09:00:00.000', deleted_at: null }],
    meta: { limit: 100, has_more: false, next_cursor: null, balance_cents: 66600 },
  }));
  await Promise.all([pOldFin, pOldCap]);

  const vals = getCardValues(elementsById.get('dashboardStatsGrid').innerHTML);
  assert.ok(vals[2].includes('300.00'), 'Previous user summary response must NOT overwrite new user');
  assert.ok(vals[4].includes('45.00'), 'Previous user pending response must NOT overwrite new user');
  assert.ok(elementsById.get('capitalBalanceVal').textContent.includes('888.00'), 'Previous user capital response must NOT overwrite new user');
  assert.ok(!elementsById.get('capitalTableBody').innerHTML.includes('بيان قديم'));
});

test('10. Unsafe integer cents, active quick-filter retry, receipts:changed, and invalid manual preserves applied STATE', async () => {
  // Unsafe integer values (outside Number.MAX_SAFE_INTEGER) & outflow overflow must be rejected
  for (const unsafePayload of [
    defaultSummary({ total_card_payouts_cents: Number.MAX_SAFE_INTEGER + 1 }),
    defaultSummary({ office_collections_cents: Number.MAX_SAFE_INTEGER + 1 }),
    defaultSummary({ expenses_and_salaries_cents: Number.MAX_SAFE_INTEGER + 1 }),
    defaultSummary({ total_card_payouts_cents: Number.MAX_SAFE_INTEGER, expenses_and_salaries_cents: 10, office_collections_cents: 0 }),
  ]) {
    createFetchTracker(makeDefaultHandler(() => jsonResp(unsafePayload)));
    await initDashboardPage();
    const vals = getCardValues(elementsById.get('dashboardStatsGrid').innerHTML);
    for (let i = 0; i < 4; i++) {
      assert.equal(vals[i], '—', 'Unsafe integer cents must show error dash, never fabricated number');
    }
  }

  // Active quick-filter retry after failure
  let failOnce = true;
  const tracker = createFetchTracker(makeDefaultHandler(() => {
    if (failOnce) return jsonResp({ success: false, message: 'مؤقت' }, 500);
    return jsonResp(defaultSummary());
  }));
  await dispatchDocClick('btnRangeDay');
  assert.equal(getCardValues(elementsById.get('dashboardStatsGrid').innerHTML)[0], '—');

  failOnce = false;
  tracker.reset();
  await dispatchDocClick('btnRangeDay');
  assert.equal(tracker.summaryCalls().length, 1, 'Clicking active quick filter in error state must retry');
  assert.ok(getCardValues(elementsById.get('dashboardStatsGrid').innerHTML)[2].includes('2500.00'));

  // receipts:changed refreshes period + pending ONLY (not capital)
  tracker.reset();
  await dispatchWinEvent('receipts:changed', { passive: true });
  assert.equal(tracker.summaryCalls().length, 1);
  assert.equal(tracker.summaryCalls()[0].headers['X-Background-Poll'], '1');
  assert.equal(tracker.ownerCalls().length, 1);
  assert.equal(tracker.capitalCalls().length, 0, 'receipts:changed must NOT reload Capital Treasury');

  // Invalid manual date leaves applied STATE unchanged (verified via subsequent sync request)
  elementsById.get('dashFromDate').value = '2026-12-01';
  elementsById.get('dashToDate').value = '2026-12-10';
  await dispatchDocClick('btnApplyManualDate');
  tracker.reset();

  elementsById.get('dashFromDate').value = '2026-12-25';
  elementsById.get('dashToDate').value = '2026-12-10';
  await dispatchDocClick('btnApplyManualDate');
  assert.equal(tracker.summaryCalls().length, 0);

  await dispatchWinEvent('treasury:changed');
  assert.equal(tracker.summaryCalls().length, 1);
  const retainedUrl = new URL(tracker.summaryCalls()[0].url, 'http://localhost');
  assert.equal(retainedUrl.searchParams.get('from_date'), '2026-12-01', 'Applied from_date STATE must remain intact');
  assert.equal(retainedUrl.searchParams.get('to_date'), '2026-12-10', 'Applied to_date STATE must remain intact');
});

test('11. _currentUsername() lookup failure in pending & capital loaders produces no unhandled rejection', async () => {
  createFetchTracker(makeDefaultHandler());
  await initDashboardPage();
  syncCapitalCollapsedFromShell();
  // Capital starts collapsed per Phase 3 — ensure it is expanded for this check
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  // Drop session so _currentUsername() throws
  await AuthModule.logout();
  try {
    // Must not throw unhandled rejections; Card 5 and Capital isolate errors independently
    await dispatchWinEvent('owners:changed');
    await dispatchWinEvent('capital:changed');
    await dispatchDocInput('capitalSearchInput', 'test');
    await dispatchDocClick('btnCapitalSearch');

    const vals = getCardValues(elementsById.get('dashboardStatsGrid').innerHTML);
    assert.equal(vals[4], '—', 'Card 5 must display error dash when session lookup fails');
    assert.ok(vals[2].includes('2500.00'), 'Period cards must remain intact when Pending username lookup fails');
    assert.equal(elementsById.get('capitalBalanceVal').textContent, '—', 'Capital balance must display error dash when session lookup fails');
    assert.ok(elementsById.get('capitalTableBody').innerHTML.includes('Username required'));
  } finally {
    // Always restore session even if an assertion fails
    await AuthModule.login('userB', 'pw');
  }
});

test('12. Hidden-page navigation drops DOM updates for in-flight requests and ignores sync events', async () => {
  const sumDef = deferred();
  const capDef = deferred();
  let hold = false;

  const tracker = createFetchTracker(makeDefaultHandler(async (u) => {
    if (!hold) return jsonResp(defaultSummary({ office_collections_cents: 22200, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 }));
    if (u.includes('/stats/dashboard-summary.php')) return sumDef.promise;
    return jsonResp({ success: true, data: [] });
  }));
  const origFetch = globalThis.fetch;
  globalThis.fetch = async (url, init) => {
    const u = String(url);
    if (hold && (u.includes('mainCapital') || u.includes('capital'))) return capDef.promise;
    return origFetch(url, init);
  };

  await initDashboardPage();
  hold = true;
  const pWeek = dispatchDocClick('btnRangeWeek');
  const pCap = dispatchWinEvent('capital:changed');

  // User navigates away (page becomes hidden) while requests are still in flight
  const page = elementsById.get('dashboardPage');
  page.classList.add('hidden');
  const gridBefore = elementsById.get('dashboardStatsGrid').innerHTML;
  const capBefore = elementsById.get('capitalBalanceVal').textContent;

  sumDef.resolve(jsonResp(defaultSummary({ office_collections_cents: 987650, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 })));
  capDef.resolve(jsonResp({
    success: true,
    data: [{ id: 99, type: 'deposit', amount: 543210, note: 'مخفي', date: '2026-12-01', created_by: 'userB', created_at: '2026-12-01 12:00:00.000', deleted_at: null }],
    meta: { limit: 100, has_more: false, next_cursor: null, balance_cents: 543210 },
  }));
  await Promise.all([pWeek, pCap]);

  assert.equal(elementsById.get('dashboardStatsGrid').innerHTML, gridBefore, 'Hidden page DOM must NOT be mutated by resolving summary request');
  assert.equal(elementsById.get('capitalBalanceVal').textContent, capBefore, 'Hidden page DOM must NOT be mutated by resolving capital request');

  tracker.reset();
  await dispatchWinEvent('treasury:changed', { passive: true });
  await dispatchWinEvent('capital:changed');
  assert.equal(tracker.summaryCalls().length, 0, 'Hidden page must ignore sync events');
  assert.equal(tracker.capitalCalls().length, 0, 'Hidden page must ignore capital sync events');

  page.classList.remove('hidden');
});

test('13. Capital create and delete each trigger exactly ONE capital refresh (zero summary/pending reload)', async () => {
  const tracker = createFetchTracker(async (u, init) => {
    if (u.includes('/auth/login.php')) return jsonResp({ success: true, data: { username: 'userB' } });
    if (u.includes('/stats/dashboard-summary.php')) return jsonResp(defaultSummary());
    if (u.includes('mainCapital') || u.includes('capital')) {
      if (init?.method === 'POST' || init?.method === 'DELETE' || u.includes('create.php') || u.includes('delete.php')) {
        return jsonResp({ success: true, data: { id: 'cap-new' } });
      }
      return jsonResp({ success: true, data: [] });
    }
    return jsonResp({ success: true, data: [] });
  });

  await initDashboardPage();
  syncCapitalCollapsedFromShell();

  // Ensure Capital Treasury is expanded so mutations trigger visible capital refresh
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  // Capital create via modal save button
  tracker.reset();
  elementsById.get('dashModalAmount').value = '100';
  elementsById.get('dashModalDate').value = '2026-12-19';
  elementsById.get('dashModalNote').value = 'اختبار إيداع';
  await dispatchDocClick('btnDashModalSave');
  await new Promise((r) => setImmediate(r));

  const createWrites = tracker.capitalCalls().filter((c) => c.url.includes('create.php'));
  const createReads = tracker.capitalCalls().filter((c) => c.url.includes('list.php'));
  assert.equal(createWrites.length, 1, 'Capital save must POST once');
  assert.equal(createReads.length, 1, 'Capital create must trigger exactly ONE capital refresh');
  assert.equal(tracker.summaryCalls().length, 0, 'Capital create must NOT reload summary cards');
  assert.equal(tracker.ownerCalls().length, 0, 'Capital create must NOT reload Pending Amounts');

  // Capital delete via delete button
  const origConfirm = globalThis.confirm;
  globalThis.confirm = () => true;
  try {
    tracker.reset();
    await dispatchDocClick('', { action: 'delete-capital', id: 'cap-new' });
    await new Promise((r) => setImmediate(r));

    const deleteWrites = tracker.capitalCalls().filter((c) => c.url.includes('delete.php'));
    const deleteReads = tracker.capitalCalls().filter((c) => c.url.includes('list.php'));
    assert.equal(deleteWrites.length, 1, 'Capital delete must call delete once');
    assert.equal(deleteReads.length, 1, 'Capital delete must trigger exactly ONE capital refresh');
    assert.equal(tracker.summaryCalls().length, 0, 'Capital delete must NOT reload summary cards');
    assert.equal(tracker.ownerCalls().length, 0, 'Capital delete must NOT reload Pending Amounts');
  } finally {
    globalThis.confirm = origConfirm;
  }
});
