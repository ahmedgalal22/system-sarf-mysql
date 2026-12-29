/**
 * test_dashboard_phase3_capital_v2.mjs — Phase 3 Capital Treasury Optimization Suite
 *
 * Exercises real production `initDashboardPage()` + DOM event handlers +
 * `DashboardRepository` + `ApiClient` + `Money` + `MainCapitalRepository.php` contracts
 * covering all 21 Phase 3 requirements.
 */

import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';

// ─── Minimal DOM + Browser Mock Harness ───────────────────────────────────────

const elementsById = new Map();
const docListeners = new Map();
const winListeners = new Map();
const alerts = [];
const printCalls = [];

function makeClassList(initial = []) {
  const set = new Set(initial);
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
      if (selector === '#btnDashModalClose' && this.id === 'btnDashModalClose') return this;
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
  'capitalHeader',
  'capitalContent',
  'svgCollapseArrow',
  'capitalTableBody',
  'capitalBalanceVal',
  'capitalIntegrityMsg',
  'capitalSearchInput',
  'btnCapitalSearch',
  'btnCapitalClearSearch',
  'btnPrintCapital',
  'capitalPaginationBar',
  'capitalPaginationInfo',
  'btnLoadMoreCapital',
  'capitalLoadMoreMsg',
  'dashFromDate',
  'dashToDate',
  'dashFilterMsg',
  'btnRangeDay',
  'btnRangeWeek',
  'btnRangeMonth',
  'btnRangeAll',
  'btnApplyManualDate',
  'dashCapitalModal',
  'dashModalTitle',
  'dashModalAmount',
  'dashModalDate',
  'dashModalNote',
  'dashModalMsg',
  'btnDashModalSave',
].forEach(registerId);

// Track real rendered HTML from _renderShell() for #capitalContent class inspection
const dashRoot = elementsById.get('dashboardPage');
const shellContainer = makeElement('', 'DIV');
dashRoot.querySelector = (sel) => (sel === '.dashboard-page' ? shellContainer : (sel === '#dashCapitalModal' ? elementsById.get('dashCapitalModal') : null));

function syncCollapsedFromShell() {
  const match = shellContainer.innerHTML.match(/id="capitalContent"\s+class="([^"]+)"/);
  if (match) {
    const classes = match[1].split(/\s+/);
    const el = elementsById.get('capitalContent');
    el.classList.toggle('hidden', classes.includes('hidden'));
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
  for (const fn of (docListeners.get('click') || [])) {
    await fn({ target });
  }
}

async function dispatchDocInput(targetId, value) {
  const target = elementsById.get(targetId) || makeElement(targetId);
  target.id = targetId;
  target.value = value;
  target._insideDashboard = true;
  for (const fn of (docListeners.get('input') || [])) {
    await fn({ target });
  }
}

async function dispatchWinEvent(type, detail = undefined) {
  for (const fn of (winListeners.get(type) || [])) {
    await fn({ type, detail });
  }
}

const iframeDoc = {
  open() {},
  write(html) { printCalls.push(html); },
  close() {},
};

const fakeIframe = {
  id: 'capital-print-iframe',
  style: {},
  contentDocument: iframeDoc,
  contentWindow: {
    document: iframeDoc,
    focus() {},
    print() {},
  },
  remove() {},
};

globalThis.window = {
  SERVER_MODE_READY: true,
  location: { protocol: 'http:', host: 'localhost', pathname: '/karta/index.html', origin: 'http://localhost' },
  addEventListener(type, fn) { addMapListener(winListeners, type, fn); },
  removeEventListener() {},
  dispatchEvent(ev) {
    for (const fn of (winListeners.get(ev.type) || [])) fn(ev);
  },
};

globalThis.document = {
  head: { appendChild() {} },
  body: { appendChild() {} },
  getElementById(id) {
    if (id === 'capital-print-iframe') return fakeIframe;
    return elementsById.get(id) || null;
  },
  createElement(tag) {
    if (String(tag).toLowerCase() === 'iframe') return fakeIframe;
    return makeElement('', tag);
  },
  addEventListener(type, fn) { addMapListener(docListeners, type, fn); },
  removeEventListener() {},
};

globalThis.alert = (msg) => { alerts.push(String(msg)); };
globalThis.confirm = () => true;

const storageMap = new Map();
globalThis.sessionStorage = {
  getItem: (k) => (storageMap.has(k) ? storageMap.get(k) : null),
  setItem: (k, v) => { storageMap.set(k, String(v)); },
  removeItem: (k) => { storageMap.delete(k); },
  clear: () => { storageMap.clear(); },
};

const { activateServerMode } = await import('../services/apiConfig.js');
activateServerMode();

const { AuthModule } = await import('../auth.js');
const { initDashboardPage } = await import('../dashboard.js');

// ─── Helpers ──────────────────────────────────────────────────────────────────

function jsonResp(payload, status = 200) {
  return { status, ok: status >= 200 && status < 300, text: async () => JSON.stringify(payload) };
}

function defaultSummary(overrides = {}) {
  return {
    success: true,
    message: 'OK',
    data: {
      total_card_payouts_cents: 100000,
      office_collections_cents: 250000,
      expenses_and_salaries_cents: 50000,
      pending_amounts_cents: 0,
      ...overrides,
    },
    meta: { from_date: null, to_date: null, unit: 'cents' },
  };
}

function deferred() {
  let resolve;
  const promise = new Promise((r) => { resolve = r; });
  return { promise, resolve };
}

function createCapitalDataset(count = 235) {
  const rows = [];
  for (let i = count; i >= 1; i--) {
    // Deliberately create tied created_at timestamps every 5 rows to test tie-breaking by id DESC
    const group = Math.floor((i - 1) / 5);
    const sec = String(group % 60).padStart(2, '0');
    const min = String(Math.floor(group / 60) % 60).padStart(2, '0');
    const isDeposit = i % 3 !== 0;
    rows.push({
      id: i,
      uuid: `uuid-${i}`,
      type: isDeposit ? 'deposit' : 'withdraw',
      amount: isDeposit ? 10000 : 2500, // +100.00 or -25.00
      note: i % 2 === 0 ? `حركة خاصة ${i}` : `قيد عام ${i}`,
      date: '2026-12-19',
      created_by: 'alice',
      created_at: `2026-12-19 10:${min}:${sec}.000`,
      deleted_at: null,
    });
  }
  return rows;
}

function computeBalanceCents(rows) {
  return rows.reduce((sum, r) => sum + (r.type === 'deposit' ? r.amount : -r.amount), 0);
}

function filterRowsServerStyle(rows, search) {
  const q = String(search || '').trim().toLowerCase();
  if (!q) return rows;
  return rows.filter((r) => {
    const typeAr = r.type === 'deposit' ? 'إيداع' : 'سحب';
    const amt = (r.amount / 100).toFixed(2);
    return [typeAr, r.type, r.date, r.note, r.created_by, amt].join(' ').toLowerCase().includes(q);
  });
}

function makeCapitalServer(rows, options = {}) {
  const calls = [];
  const handler = async (url, init = {}) => {
    const u = String(url);
    calls.push({ url: u, method: init.method || 'GET', headers: init.headers || {}, body: init.body || null });

    if (u.includes('/auth/login.php')) {
      return jsonResp({ success: true, data: { username: options.loginUser || 'alice' } });
    }
    if (u.includes('/stats/dashboard-summary.php')) {
      if (options.summaryHandler) return options.summaryHandler(u, init);
      return jsonResp(defaultSummary());
    }
    if (u.includes('vehicleOwners') || u.includes('owners')) {
      return jsonResp({ success: true, data: [] });
    }
    if (u.includes('entities/capital/create.php')) {
      const body = init.body ? JSON.parse(init.body) : {};
      const nextId = rows.reduce((m, r) => Math.max(m, Number(r.id) || 0), 0) + 1;
      const created = {
        id: nextId,
        type: body.type || 'deposit',
        amount: Number(body.amount) || 0,
        note: body.note || '',
        date: body.date || '2026-12-19',
        created_by: options.loginUser || 'alice',
        created_at: '2026-12-19 23:59:59.000',
        deleted_at: null,
      };
      rows.unshift(created);
      return jsonResp({ success: true, data: created }, 201);
    }
    if (u.includes('entities/capital/update.php')) {
      if (options.updateGate) await options.updateGate;
      if (options.failUpdate) {
        return jsonResp({ success: false, message: 'فشل تعديل الحركة من الخادم' }, 500);
      }
      const body = init.body ? JSON.parse(init.body) : {};
      const idx = rows.findIndex((r) => String(r.id) === String(body.id));
      if (idx < 0) return jsonResp({ success: false, message: 'السجل غير موجود' }, 404);
      const row = rows[idx];
      if (Object.prototype.hasOwnProperty.call(body, 'amount')) row.amount = Number(body.amount);
      if (Object.prototype.hasOwnProperty.call(body, 'date')) row.date = body.date;
      if (Object.prototype.hasOwnProperty.call(body, 'description')) row.note = body.description;
      else if (Object.prototype.hasOwnProperty.call(body, 'note')) row.note = body.note;
      return jsonResp({ success: true, message: 'تم التعديل بنجاح', data: { ...row } });
    }
    if (u.includes('entities/capital/delete.php')) {
      if (options.failDelete) {
        return jsonResp({ success: false, message: 'فشل حذف الحركة من الخادم' }, 500);
      }
      const body = init.body ? JSON.parse(init.body) : {};
      const idx = rows.findIndex((r) => String(r.id) === String(body.id));
      if (idx >= 0) rows.splice(idx, 1);
      return jsonResp({ success: true, data: { id: body.id } });
    }
    if (u.includes('entities/capital/list.php')) {
      if (options.listInterceptor) {
        const custom = await options.listInterceptor(u, init);
        if (custom) return custom;
      }
      const parsed = new URL(u, 'http://localhost');
      const mode = parsed.searchParams.get('mode') || '';
      const search = parsed.searchParams.get('search') || '';
      const matching = filterRowsServerStyle(rows, search).slice().sort((a, b) => {
        if (a.created_at !== b.created_at) return b.created_at.localeCompare(a.created_at);
        return b.id - a.id;
      });

      if (mode === 'print') {
        return jsonResp({
          success: true,
          message: 'OK',
          data: matching,
          meta: { mode: 'print', search, total_count: matching.length },
        });
      }

      const limit = Math.min(100, Math.max(1, Number(parsed.searchParams.get('limit') || 100)));
      const beforeDt = parsed.searchParams.get('before_created_at');
      const beforeId = parsed.searchParams.get('before_id');
      const includeBalance = parsed.searchParams.get('include_balance') === '1';

      let filtered = matching;
      if (beforeDt && beforeId) {
        const bId = Number(beforeId);
        filtered = matching.filter((r) => r.created_at < beforeDt || (r.created_at === beforeDt && r.id < bId));
      }

      const page = filtered.slice(0, limit);
      const hasMore = filtered.length > limit;
      const last = page[page.length - 1];
      const meta = {
        limit,
        has_more: hasMore,
        next_cursor: hasMore && last ? { created_at: last.created_at, id: last.id } : null,
        search,
      };
      if (includeBalance) meta.balance_cents = computeBalanceCents(rows);

      return jsonResp({ success: true, message: 'OK', data: page, meta });
    }
    return jsonResp({ success: true, data: [] });
  };

  globalThis.fetch = handler;
  return {
    calls,
    summaryCalls: () => calls.filter((c) => c.url.includes('/stats/dashboard-summary.php')),
    ownerCalls: () => calls.filter((c) => c.url.includes('vehicleOwners') || c.url.includes('owners')),
    capitalListCalls: () => calls.filter((c) => c.url.includes('entities/capital/list.php')),
    capitalWriteCalls: () => calls.filter((c) => c.url.includes('entities/capital/create.php') || c.url.includes('entities/capital/delete.php') || c.url.includes('entities/capital/update.php')),
    capitalUpdateCalls: () => calls.filter((c) => c.url.includes('entities/capital/update.php')),
    reset: () => { calls.length = 0; },
  };
}

function getRenderedRowIds(tbodyHtml) {
  // Exactly one delete button per row; edit buttons must not double-count rows.
  return [...tbodyHtml.matchAll(/data-action="delete-capital" data-id="([^"]+)"/g)].map((m) => m[1]);
}

function getCardValues(html) {
  return [...html.matchAll(/<p class="dashboard-stat-value">([\s\S]*?)<\/p>/g)].map((m) => m[1].trim());
}

// ─── Tests ────────────────────────────────────────────────────────────────────

test('1-6. Collapsed by default, lazy load, deterministic keyset pagination (100/batch, ties, end-of-list)', async () => {
  const dataset = createCapitalDataset(235);
  const expectedBalance = (computeBalanceCents(dataset) / 100).toFixed(2);
  const server = makeCapitalServer(dataset, { loginUser: 'alice' });

  await AuthModule.login('alice', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();

  // 1. Collapsed by default
  assert.ok(elementsById.get('capitalContent').classList.contains('hidden'), 'Capital section must start collapsed');
  // 2. Zero capital list request while collapsed (even on capital:changed)
  assert.equal(server.capitalListCalls().length, 0, 'Must NOT fetch capital list on initial Dashboard load');
  await dispatchWinEvent('capital:changed');
  assert.equal(server.capitalListCalls().length, 0, 'Must NOT fetch capital list on capital:changed while collapsed');

  // 3. First expansion requests balance + first 100 rows
  await dispatchDocClick('capitalHeader');
  assert.ok(!elementsById.get('capitalContent').classList.contains('hidden'));
  assert.equal(server.capitalListCalls().length, 1);
  const p1Url = new URL(server.capitalListCalls()[0].url, 'http://localhost');
  assert.equal(p1Url.searchParams.get('limit'), '100');
  assert.equal(p1Url.searchParams.get('include_balance'), '1');
  assert.equal(p1Url.searchParams.get('before_created_at'), null);
  assert.ok(elementsById.get('capitalBalanceVal').textContent.includes(expectedBalance));

  const page1Ids = getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML);
  assert.equal(page1Ids.length, 100);
  assert.equal(elementsById.get('btnLoadMoreCapital').classList.contains('hidden'), false);

  // Collapsing & reopening already-valid data must NOT reload
  server.reset();
  await dispatchDocClick('capitalHeader'); // collapse
  await dispatchDocClick('capitalHeader'); // reopen
  assert.equal(server.capitalListCalls().length, 0, 'Reopening valid cached Capital section must NOT reload');

  // Collapsed state survives re-render / navigation (re-init same user)
  await dispatchDocClick('capitalHeader'); // collapse
  await initDashboardPage();
  syncCollapsedFromShell();
  assert.ok(elementsById.get('capitalContent').classList.contains('hidden'), 'Collapsed state must persist across Dashboard re-render');
  assert.equal(server.capitalListCalls().length, 0, 'Re-initializing while collapsed must NOT fetch');
  await dispatchDocClick('capitalHeader'); // reopen for pagination

  // 4 & 5. Load page 2 (100 rows) with cursor and NO include_balance
  server.reset();
  await dispatchDocClick('btnLoadMoreCapital');
  assert.equal(server.capitalListCalls().length, 1);
  const p2Url = new URL(server.capitalListCalls()[0].url, 'http://localhost');
  assert.equal(p2Url.searchParams.get('limit'), '100');
  assert.equal(p2Url.searchParams.get('include_balance'), null, 'Pagination must NOT recompute balance');
  assert.ok(p2Url.searchParams.get('before_created_at'));
  assert.ok(p2Url.searchParams.get('before_id'));
  const afterP2Ids = getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML);
  assert.equal(afterP2Ids.length, 200);
  assert.equal(new Set(afterP2Ids).size, 200, 'Zero duplicate IDs across tied created_at boundary');

  // 6. Load page 3 (final 35 rows) -> hides load-more button; extra click does nothing
  server.reset();
  await dispatchDocClick('btnLoadMoreCapital');
  const afterP3Ids = getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML);
  assert.equal(afterP3Ids.length, 235, 'All 235 records must be loaded with zero missing rows');
  assert.equal(new Set(afterP3Ids).size, 235);
  assert.deepEqual(afterP3Ids, dataset.map((r) => String(r.id)), 'Ordering must match deterministic created_at DESC, id DESC');
  assert.ok(elementsById.get('btnLoadMoreCapital').classList.contains('hidden'), 'Load More button must hide at end of list');
  assert.ok(elementsById.get('capitalBalanceVal').textContent.includes(expectedBalance), 'Balance must remain unchanged across pagination');

  // Clicking Load More past end sends 0 requests
  server.reset();
  await dispatchDocClick('btnLoadMoreCapital');
  assert.equal(server.capitalListCalls().length, 0);
});

test('7-11. Typing sends NO request; explicit Search & Clear reset pagination while balance stays complete-ledger', async () => {
  const dataset = createCapitalDataset(235);
  const fullBalance = (computeBalanceCents(dataset) / 100).toFixed(2);
  const server = makeCapitalServer(dataset, { loginUser: 'alice-t2' });

  await AuthModule.login('alice-t2', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }
  // Load page 2 so pagination is active before search
  await dispatchDocClick('btnLoadMoreCapital');
  assert.equal(getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML).length, 200);

  // 7. Typing sends ZERO requests and does NOT alter displayed rows
  server.reset();
  await dispatchDocInput('capitalSearchInput', 'خاصة');
  assert.equal(server.capitalListCalls().length, 0, 'Typing in search input must send ZERO requests');
  assert.equal(getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML).length, 200, 'Displayed rows must remain unchanged while typing');

  // 8 & 10. Search submits term, resets pagination to page 1 (100 of 117 matching rows)
  server.reset();
  await dispatchDocClick('btnCapitalSearch');
  assert.equal(server.capitalListCalls().length, 1);
  const sUrl = new URL(server.capitalListCalls()[0].url, 'http://localhost');
  assert.equal(sUrl.searchParams.get('search'), 'خاصة');
  assert.equal(sUrl.searchParams.get('before_created_at'), null, 'Search must reset pagination cursor');
  assert.equal(getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML).length, 100);
  // 11. Balance remains complete-ledger (not sum of matching/loaded rows!)
  assert.ok(elementsById.get('capitalBalanceVal').textContent.includes(fullBalance), 'Balance must stay independent of search');

  // Duplicate click on Search with unchanged applied term sends ZERO requests
  server.reset();
  await dispatchDocClick('btnCapitalSearch');
  assert.equal(server.capitalListCalls().length, 0, 'Unchanged applied search must NOT fire duplicate request');

  // 9. Clear empties input, clears applied search, loads first 100 unfiltered rows
  server.reset();
  await dispatchDocClick('btnCapitalClearSearch');
  assert.equal(elementsById.get('capitalSearchInput').value, '');
  assert.equal(server.capitalListCalls().length, 1);
  const cUrl = new URL(server.capitalListCalls()[0].url, 'http://localhost');
  assert.equal(cUrl.searchParams.get('search'), null);
  assert.equal(cUrl.searchParams.get('before_created_at'), null);
  assert.equal(getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML).length, 100);
  assert.ok(elementsById.get('capitalBalanceVal').textContent.includes(fullBalance));

  // Duplicate Clear sends ZERO requests
  server.reset();
  await dispatchDocClick('btnCapitalClearSearch');
  assert.equal(server.capitalListCalls().length, 0);
});

test('12-14. Complete printing (with & without search) and strict HTML escaping', async () => {
  const dataset = createCapitalDataset(150);
  dataset[0].note = '<img src=x onerror="alert(1)"> خاصة';
  dataset[0].created_by = '<b>mallory</b>';
  const server = makeCapitalServer(dataset, { loginUser: 'alice-t3' });

  await AuthModule.login('alice-t3', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  // Only 100 rows loaded in DOM; print WITHOUT search must retrieve ALL 150 rows
  printCalls.length = 0;
  server.reset();
  await dispatchDocClick('btnPrintCapital');
  assert.equal(server.capitalListCalls().length, 1);
  const printAllUrl = new URL(server.capitalListCalls()[0].url, 'http://localhost');
  assert.equal(printAllUrl.searchParams.get('mode'), 'print');
  assert.equal(printAllUrl.searchParams.get('search'), null);
  assert.equal(printCalls.length, 1);
  assert.ok(!printCalls[0].includes('<img src=x'), 'Print HTML must escape raw tags in notes');
  assert.ok(printCalls[0].includes('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;'));
  assert.ok(!printCalls[0].includes('<b>mallory</b>'), 'Print HTML must escape creator names');
  assert.ok(printCalls[0].includes('&lt;b&gt;mallory&lt;/b&gt;'));
  // Count printed data rows (150 <tr> inside <tbody>)
  const allRowsCount = (printCalls[0].match(/<tr>\s*<td style="padding:6px/g) || []).length;
  assert.equal(allRowsCount, 150, 'Print without search must include ALL 150 ledger rows');

  // Apply search with <script> tag -> print must pass search to mode=print and escape banner
  await dispatchDocInput('capitalSearchInput', 'خاصة');
  await dispatchDocClick('btnCapitalSearch');
  printCalls.length = 0;
  server.reset();
  await dispatchDocClick('btnPrintCapital');
  const printSearchUrl = new URL(server.capitalListCalls()[0].url, 'http://localhost');
  assert.equal(printSearchUrl.searchParams.get('mode'), 'print');
  assert.equal(printSearchUrl.searchParams.get('search'), 'خاصة');
  const expectedMatching = filterRowsServerStyle(dataset, 'خاصة').length;
  const searchRowsCount = (printCalls[0].match(/<tr>\s*<td style="padding:6px/g) || []).length;
  assert.equal(searchRowsCount, expectedMatching, 'Print with search must include ALL matching rows');
});

test('15-17. Capital create/delete refresh only capital once; delete failure shows alert without unhandled rejection', async () => {
  const dataset = createCapitalDataset(120);
  const server = makeCapitalServer(dataset, { loginUser: 'alice-t4' });

  await AuthModule.login('alice-t4', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }
  await dispatchDocInput('capitalSearchInput', 'خاصة');
  await dispatchDocClick('btnCapitalSearch');

  // 15. Create -> 1 POST + 1 capital refresh (resets to page 1 with appliedSearch + include_balance=1)
  server.reset();
  elementsById.get('dashModalAmount').value = '500';
  elementsById.get('dashModalDate').value = '2026-12-19';
  elementsById.get('dashModalNote').value = 'إيداع خاصة جديد';
  await dispatchDocClick('btnDashModalSave');
  await new Promise((r) => setImmediate(r));
  assert.equal(server.capitalWriteCalls().length, 1);
  assert.equal(server.capitalListCalls().length, 1);
  assert.equal(server.summaryCalls().length, 0);
  assert.equal(server.ownerCalls().length, 0);
  const createRefreshUrl = new URL(server.capitalListCalls()[0].url, 'http://localhost');
  assert.equal(createRefreshUrl.searchParams.get('include_balance'), '1');
  assert.equal(createRefreshUrl.searchParams.get('search'), 'خاصة');

  // 16. Delete -> 1 DELETE + 1 capital refresh
  server.reset();
  await dispatchDocClick('', { action: 'delete-capital', id: String(dataset[0].id) });
  await new Promise((r) => setImmediate(r));
  assert.equal(server.capitalWriteCalls().length, 1);
  assert.equal(server.capitalListCalls().length, 1);
  assert.equal(server.summaryCalls().length, 0);
  assert.equal(server.ownerCalls().length, 0);

  // 17. Delete failure -> alert shown, NO unhandled rejection, NO capital refresh
  const failServer = makeCapitalServer(dataset, { loginUser: 'alice', failDelete: true });
  alerts.length = 0;
  await dispatchDocClick('', { action: 'delete-capital', id: String(dataset[0].id) });
  await new Promise((r) => setImmediate(r));
  assert.equal(alerts.length, 1, 'Delete failure must surface user-facing alert');
  assert.ok(alerts[0].includes('فشل حذف الحركة'));
  assert.equal(failServer.capitalListCalls().length, 0, 'Failed delete must NOT trigger capital refresh');
});

test('18. User switching resets collapsed state & search and drops old user in-flight capital response', async () => {
  const slowAlice = deferred();
  const aliceRows = createCapitalDataset(5);
  const bobRows = [{ id: 900, type: 'deposit', amount: 33300, note: 'بيان بوب فقط', date: '2026-12-19', created_by: 'bob', created_at: '2026-12-19 12:00:00.000', deleted_at: null }];

  let currentUser = 'alice';
  makeCapitalServer(aliceRows, {
    loginUser: 'alice',
    listInterceptor: async () => {
      if (currentUser === 'hold-alice') return slowAlice.promise;
      if (currentUser === 'bob') {
        return jsonResp({
          success: true,
          data: bobRows,
          meta: { limit: 100, has_more: false, next_cursor: null, balance_cents: 33300 },
        });
      }
      return null;
    },
  });

  await AuthModule.login('alice', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }
  await dispatchDocInput('capitalSearchInput', 'خاصة');
  await dispatchDocClick('btnCapitalSearch');

  // Fire slow request for alice
  currentUser = 'hold-alice';
  const pOldAlice = dispatchWinEvent('capital:changed');

  // Switch to bob before alice resolves
  currentUser = 'bob';
  globalThis.fetch = async (url, init = {}) => {
    const u = String(url);
    if (u.includes('/auth/login.php')) return jsonResp({ success: true, data: { username: 'bob' } });
    if (u.includes('entities/capital/list.php')) {
      return jsonResp({
        success: true,
        data: bobRows,
        meta: { limit: 100, has_more: false, next_cursor: null, balance_cents: 33300 },
      });
    }
    if (u.includes('/stats/dashboard-summary.php')) return jsonResp(defaultSummary());
    return jsonResp({ success: true, data: [] });
  };
  await AuthModule.login('bob', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();

  assert.ok(elementsById.get('capitalContent').classList.contains('hidden'), 'Switching user must reset Capital section to collapsed');

  // Expand as bob -> must see bob's data (no alice search term)
  await dispatchDocClick('capitalHeader');
  assert.ok(elementsById.get('capitalBalanceVal').textContent.includes('333.00'));
  assert.ok(elementsById.get('capitalTableBody').innerHTML.includes('بيان بوب فقط'));

  // Old alice response arrives late -> dropped
  slowAlice.resolve(jsonResp({
    success: true,
    data: aliceRows,
    meta: { limit: 100, has_more: false, next_cursor: null, balance_cents: 99999900 },
  }));
  await pOldAlice;
  assert.ok(elementsById.get('capitalBalanceVal').textContent.includes('333.00'), 'Stale previous-user capital response must NOT overwrite bob');
  assert.ok(!elementsById.get('capitalTableBody').innerHTML.includes('حركة خاصة'));
});

test('20. Passive sync arriving during non-passive in-flight period request triggers ONE trailing passive refresh', async () => {
  const firstActive = deferred();
  const trailingPassive = deferred();
  let reqNum = 0;

  makeCapitalServer([], {
    loginUser: 'bob',
    summaryHandler: async (_u, init) => {
      reqNum += 1;
      if (reqNum === 1) return firstActive.promise;
      if (reqNum === 2) {
        assert.equal(init?.headers?.['X-Background-Poll'], '1', 'Trailing refresh must be passive');
        return trailingPassive.promise;
      }
      return jsonResp(defaultSummary());
    },
  });

  // Trigger non-passive period refresh (new filter key)
  const pActive = dispatchDocClick('btnRangeWeek');
  assert.equal(reqNum, 1);

  // Passive sync event arrives while non-passive same-key request is in flight
  const pPassive = dispatchWinEvent('treasury:changed', { passive: true });
  assert.equal(reqNum, 1, 'Passive poll must NOT cancel or duplicate the in-flight non-passive request');

  // First response resolves (stale 100.00 before concurrent server commit)
  firstActive.resolve(jsonResp(defaultSummary({ office_collections_cents: 10000, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 })));
  await Promise.all([pActive, pPassive]);
  await new Promise((r) => setImmediate(r));

  assert.equal(reqNum, 2, 'Exactly ONE trailing passive refresh must fire after non-passive request settles');

  // Trailing response delivers committed update (777.00) and does NOT loop
  trailingPassive.resolve(jsonResp(defaultSummary({ office_collections_cents: 77700, total_card_payouts_cents: 0, expenses_and_salaries_cents: 0 })));
  await new Promise((r) => setImmediate(r));
  await new Promise((r) => setImmediate(r));

  assert.equal(reqNum, 2, 'Trailing passive refresh must NOT trigger an infinite loop');
  const vals = getCardValues(elementsById.get('dashboardStatsGrid').innerHTML);
  assert.ok(vals[2].includes('777.00'), 'DOM must reflect the committed update from the trailing refresh');
});

test('21. Concurrent Load More deduplication + MainCapitalRepository SQL contract verification', async () => {
  const page2Def = deferred();
  const dataset = createCapitalDataset(150);
  let page2Hits = 0;

  makeCapitalServer(dataset, {
    loginUser: 'bob-t7',
    listInterceptor: async (u) => {
      if (u.includes('before_id=')) {
        page2Hits += 1;
        return page2Def.promise;
      }
      return null;
    },
  });

  await AuthModule.login('bob-t7', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  // Click Load More twice concurrently -> only 1 page request fires
  const p1 = dispatchDocClick('btnLoadMoreCapital');
  const p2 = dispatchDocClick('btnLoadMoreCapital');
  assert.equal(page2Hits, 1, 'Concurrent Load More clicks must issue only ONE request');
  page2Def.resolve(jsonResp({
    success: true,
    data: dataset.slice(100),
    meta: { limit: 100, has_more: false, next_cursor: null },
  }));
  await Promise.all([p1, p2]);
  assert.equal(getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML).length, 150);

  // Verify MainCapitalRepository.php & list.php source contracts
  const repoSrc = fs.readFileSync('karta/repositories/MainCapitalRepository.php', 'utf8');
  assert.ok(repoSrc.includes('ORDER BY created_at DESC, id DESC'), 'Repository must sort deterministically');
  assert.ok(repoSrc.includes('PDO::PARAM_INT'), 'LIMIT and cursor_id must bind as PDO::PARAM_INT');
  assert.ok(repoSrc.includes(':cursor_dt_eq'), 'Must use distinct PDO placeholders for ATTR_EMULATE_PREPARES => false');
  assert.ok(repoSrc.includes('getBalanceCents'), 'Must provide complete-ledger SQL balance aggregate');
  assert.ok(repoSrc.includes('getAllMatchingForPrint'), 'Must provide unpaginated print query');

  const apiSrc = fs.readFileSync('karta/api/entities/capital/list.php', 'utf8');
  assert.ok(apiSrc.includes("$mode === 'print'"));
  assert.ok(apiSrc.includes("$authUser['username']"), 'API must always scope to authenticated session user');

  // Verify keyset pagination & full-ledger balance semantics in SQLite
  const py = `
import sqlite3, json
con = sqlite3.connect(':memory:')
con.execute('CREATE TABLE main_capital_treasury (id INTEGER PRIMARY KEY, username TEXT, type TEXT, amount INTEGER, description TEXT, date TEXT, created_by TEXT, created_at TEXT, deleted_at TEXT)')
rows = []
for i in range(1, 21):
    ts = '2026-12-19 10:00:00.000' if i <= 10 else '2026-12-19 11:00:00.000'
    rows.append((i, 'u1', 'deposit' if i % 2 == 0 else 'withdraw', 1000 * i, f'note {i}', '2026-12-19', 'u1', ts, None))
rows.append((21, 'u2', 'deposit', 999999, 'other user', '2026-12-19', 'u2', '2026-12-19 12:00:00.000', None))
rows.append((22, 'u1', 'deposit', 888888, 'deleted', '2026-12-19', 'u1', '2026-12-19 12:00:00.000', '2026-12-19 12:01:00.000'))
con.executemany('INSERT INTO main_capital_treasury VALUES (?,?,?,?,?,?,?,?,?)', rows)
p1 = con.execute('SELECT id, created_at FROM main_capital_treasury WHERE username=? AND deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 8', ('u1',)).fetchall()
last_dt, last_id = p1[-1][1], p1[-1][0]
p2 = con.execute('SELECT id, created_at FROM main_capital_treasury WHERE username=? AND deleted_at IS NULL AND (created_at < ? OR (created_at = ? AND id < ?)) ORDER BY created_at DESC, id DESC LIMIT 8', ('u1', last_dt, last_dt, last_id)).fetchall()
last_dt2, last_id2 = p2[-1][1], p2[-1][0]
p3 = con.execute('SELECT id, created_at FROM main_capital_treasury WHERE username=? AND deleted_at IS NULL AND (created_at < ? OR (created_at = ? AND id < ?)) ORDER BY created_at DESC, id DESC LIMIT 8', ('u1', last_dt2, last_dt2, last_id2)).fetchall()
bal = con.execute("SELECT COALESCE(SUM(CASE WHEN type='deposit' THEN amount ELSE -amount END), 0) FROM main_capital_treasury WHERE username=? AND deleted_at IS NULL", ('u1',)).fetchone()[0]
print(json.dumps({'ids': [r[0] for r in p1 + p2 + p3], 'bal': bal}))
`;
  const sim = JSON.parse(execFileSync('python3', ['-c', py], { encoding: 'utf8' }));
  assert.deepEqual(sim.ids, [20, 19, 18, 17, 16, 15, 14, 13, 12, 11, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1]);
  assert.equal(sim.bal, 10000); // sum(2k - (2k-1)) * 1000 for k=1..10 = 10 * 1000
});

test('22. Print user-switch isolation, superseded print lock, and safe-integer amount/total guards', async () => {
  const slowAlicePrint = deferred();
  const bobPrintRow = [{ id: 501, type: 'deposit', amount: 42000, note: 'طباعة بوب', date: '2026-12-19', created_by: 'bob-p', created_at: '2026-12-19 10:00:00.000', deleted_at: null }];
  let mode = 'alice';

  makeCapitalServer([], {
    loginUser: 'alice-p',
    listInterceptor: async (u) => {
      if (u.includes('mode=print')) {
        if (mode === 'alice-hold') return slowAlicePrint.promise;
        if (mode === 'bob') return jsonResp({ success: true, data: bobPrintRow, meta: { mode: 'print', total_count: 1 } });
        if (mode === 'unsafe-amt') return jsonResp({ success: true, data: [{ id: 1, type: 'deposit', amount: Number.MAX_SAFE_INTEGER + 1, note: 'x', date: '2026-12-19', created_by: 'bob-p' }] });
        if (mode === 'frac-amt') return jsonResp({ success: true, data: [{ id: 2, type: 'deposit', amount: '100.5', note: 'x', date: '2026-12-19', created_by: 'bob-p' }] });
        if (mode === 'overflow-sum') {
          return jsonResp({
            success: true,
            data: [
              { id: 3, type: 'deposit', amount: Number.MAX_SAFE_INTEGER, note: 'max', date: '2026-12-19', created_by: 'bob-p' },
              { id: 4, type: 'deposit', amount: 1, note: 'one', date: '2026-12-19', created_by: 'bob-p' },
            ],
          });
        }
      }
      return null;
    },
  });

  await AuthModule.login('alice-p', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  // Start slow print as alice-p
  printCalls.length = 0;
  alerts.length = 0;
  mode = 'alice-hold';
  const pAlicePrint = dispatchDocClick('btnPrintCapital');

  // Switch user to bob-p while alice-p's print is in flight -> lock released & new print works
  mode = 'bob';
  globalThis.fetch = async (url, init = {}) => {
    const u = String(url);
    if (u.includes('/auth/login.php')) return jsonResp({ success: true, data: { username: 'bob-p' } });
    if (u.includes('mode=print')) {
      if (mode === 'bob') return jsonResp({ success: true, data: bobPrintRow, meta: { mode: 'print', total_count: 1 } });
      if (mode === 'unsafe-amt') return jsonResp({ success: true, data: [{ id: 1, type: 'deposit', amount: Number.MAX_SAFE_INTEGER + 1, note: 'x', date: '2026-12-19', created_by: 'bob-p' }] });
      if (mode === 'frac-amt') return jsonResp({ success: true, data: [{ id: 2, type: 'deposit', amount: '100.5', note: 'x', date: '2026-12-19', created_by: 'bob-p' }] });
      if (mode === 'overflow-sum') {
        return jsonResp({
          success: true,
          data: [
            { id: 3, type: 'deposit', amount: Number.MAX_SAFE_INTEGER, note: 'max', date: '2026-12-19', created_by: 'bob-p' },
            { id: 4, type: 'deposit', amount: 1, note: 'one', date: '2026-12-19', created_by: 'bob-p' },
          ],
        });
      }
    }
    if (u.includes('/stats/dashboard-summary.php')) return jsonResp(defaultSummary());
    return jsonResp({ success: true, data: [], meta: { limit: 100, has_more: false, next_cursor: null, balance_cents: 42000 } });
  };
  await AuthModule.login('bob-p', 'pw');
  await initDashboardPage();
  await dispatchDocClick('btnPrintCapital');
  assert.equal(printCalls.length, 1, 'New user print must NOT be blocked by previous user print lock');
  assert.ok(printCalls[0].includes('طباعة بوب'));

  // Previous user's slow print resolves LATE -> dropped silently (no extra print, no alert)
  slowAlicePrint.resolve(jsonResp({ success: true, data: [{ id: 1, type: 'deposit', amount: 99900, note: 'سر أليس', date: '2026-12-19', created_by: 'alice-p' }] }));
  await pAlicePrint;
  assert.equal(printCalls.length, 1, 'Stale print response after user switch must NOT print');
  assert.equal(alerts.length, 0, 'Stale print response must NOT alert new user');

  // Unsafe integer amount rejected without printing
  mode = 'unsafe-amt';
  alerts.length = 0;
  await dispatchDocClick('btnPrintCapital');
  assert.equal(printCalls.length, 1);
  assert.equal(alerts.length, 1, 'Unsafe amount must abort printing with alert');

  // Fractional string amount rejected without printing
  mode = 'frac-amt';
  alerts.length = 0;
  await dispatchDocClick('btnPrintCapital');
  assert.equal(printCalls.length, 1);
  assert.equal(alerts.length, 1, 'Fractional amount must abort printing with alert');

  // Running total overflow rejected without printing
  mode = 'overflow-sum';
  alerts.length = 0;
  await dispatchDocClick('btnPrintCapital');
  assert.equal(printCalls.length, 1);
  assert.equal(alerts.length, 1, 'Running total overflow must abort printing with alert');
});

test('23. list.php UTF-8 search length & strict calendar cursor validation contracts', async () => {
  const apiSrc = fs.readFileSync('karta/api/entities/capital/list.php', 'utf8');
  assert.ok(apiSrc.includes("mb_check_encoding($search, 'UTF-8')"), 'Must check valid UTF-8 encoding');
  assert.ok(apiSrc.includes("preg_match('//u', $search)"), 'Must include PCRE UTF-8 validity fallback');
  assert.ok(apiSrc.includes("mb_strlen($search, 'UTF-8')"), 'Must measure UTF-8 characters instead of bytes');
  assert.ok(apiSrc.includes("preg_match_all('/./us', $search)"), 'Must include UTF-8 char-count fallback when mbstring unavailable');
  assert.ok(apiSrc.includes('checkdate($mo, $dy, $yr)'), 'Must validate real calendar dates for cursor');
  assert.ok(apiSrc.includes('$hr > 23 || $mi > 59 || $sc > 59'), 'Must validate clock bounds for cursor');

  // Mirror exact UTF-8 and cursor rules in Python to test edge cases
  const py = `
import re, datetime, json
def valid_search(s_bytes):
    try:
        s = s_bytes.decode('utf-8', errors='strict')
    except UnicodeDecodeError:
        return False
    return len(s) <= 200
def valid_cursor(dt):
    m = re.match(r'^(\\d{4})-(\\d{2})-(\\d{2}) (\\d{2}):(\\d{2}):(\\d{2})(\\.\\d{1,6})?$', dt)
    if not m: return False
    yr, mo, dy, hr, mi, sc = map(int, m.groups()[:6])
    try:
        datetime.datetime(yr, mo, dy, hr, mi, sc)
        return True
    except ValueError:
        return False
print(json.dumps({
    'ar200': valid_search(('ع' * 200).encode('utf-8')),
    'ar201': valid_search(('ع' * 201).encode('utf-8')),
    'bad_utf8': valid_search(b'\\xff\\xfe'),
    'bad_month': valid_cursor('2026-99-01 10:00:00.000'),
    'bad_day': valid_cursor('2026-02-29 10:00:00.000'),
    'bad_hour': valid_cursor('2026-12-19 25:00:00.000'),
    'good_leap': valid_cursor('2024-02-29 23:59:59.123456'),
    'good_plain': valid_cursor('2026-12-19 10:00:00'),
}))
`;
  const res = JSON.parse(execFileSync('python3', ['-c', py], { encoding: 'utf8' }));
  assert.deepEqual(res, {
    ar200: true,
    ar201: false,
    bad_utf8: false,
    bad_month: false,
    bad_day: false,
    bad_hour: false,
    good_leap: true,
    good_plain: true,
  });
});

test('24. Capital modal strict raw-string amount parsing, safe range, date & type validation (never calls Money.toCents)', async () => {
  const dashSrc = fs.readFileSync('karta/dashboard.js', 'utf8');
  const dashCodeOnly = dashSrc.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
  assert.ok(!dashCodeOnly.includes('Money.toCents'), 'dashboard.js must NEVER call Money.toCents() for Capital conversion');

  const dataset = createCapitalDataset(3);
  const postedBodies = [];
  makeCapitalServer(dataset, { loginUser: 'alice-cap-val' });
  const prevFetch = globalThis.fetch;
  globalThis.fetch = async (url, init = {}) => {
    if (String(url).includes('entities/capital/create.php') && init.body) {
      postedBodies.push(JSON.parse(init.body));
    }
    return prevFetch(url, init);
  };

  try {
    await AuthModule.login('alice-cap-val', 'pw');
    await initDashboardPage();
    syncCollapsedFromShell();
    if (elementsById.get('capitalContent').classList.contains('hidden')) {
      await dispatchDocClick('capitalHeader');
    }

    const msgEl = elementsById.get('dashModalMsg');
    const amtEl = elementsById.get('dashModalAmount');
    const dateEl = elementsById.get('dashModalDate');
    const noteEl = elementsById.get('dashModalNote');

    const invalidAmounts = [
      '', '   ', ' 100', '100 ', ' 100.50 ', '100\n', '\t100',
      '0', '0.0', '0.00', '01', '0100', '0100.50', '00.50',
      '-10', '-0.01', '12.345', '12.', '.5',
      '1e5', '1E5', '1,000', 'abc', '90071992547409.92', '999999999999999.99',
      '100 EGP', '+50',
    ];
    for (const bad of invalidAmounts) {
      amtEl.value = bad;
      dateEl.value = '2026-12-19';
      noteEl.value = 'اختبار مرفوض';
      await dispatchDocClick('btnDashModalSave');
      assert.equal(postedBodies.length, 0, `Amount "${bad}" must be rejected client-side`);
      assert.ok(msgEl.textContent.length > 0, `Amount "${bad}" must show an Arabic error message`);
    }

    // Invalid calendar dates
    for (const badDate of ['', '2026-02-29', '2026-13-01', '19-12-2026', '2026-12-32']) {
      amtEl.value = '100.00';
      dateEl.value = badDate;
      await dispatchDocClick('btnDashModalSave');
      assert.equal(postedBodies.length, 0, `Date "${badDate}" must be rejected client-side`);
      assert.ok(msgEl.textContent.length > 0, `Date "${badDate}" must show an Arabic error message`);
    }

    // Valid minimum (0.01 -> 1 cent)
    amtEl.value = '0.01';
    dateEl.value = '2026-12-19';
    noteEl.value = 'أقل مبلغ';
    await dispatchDocClick('btnDashModalSave');
    await new Promise((r) => setImmediate(r));
    assert.equal(postedBodies.length, 1);
    assert.equal(postedBodies[0].amount, 1);
    assert.equal(postedBodies[0].type, 'deposit');
    assert.match(postedBodies[0].id, /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i);

    // Valid 2-decimal precision string (no float drift: 19.99 -> 1999) + leap day
    amtEl.value = '19.99';
    dateEl.value = '2024-02-29';
    noteEl.value = 'اختبار دقة';
    await dispatchDocClick('btnDashModalSave');
    await new Promise((r) => setImmediate(r));
    assert.equal(postedBodies.at(-1).amount, 1999);
    assert.equal(postedBodies.at(-1).date, '2024-02-29');

    // Valid 1-decimal string (12.5 -> 1250) and canonical leading zero before decimal (0.50 -> 50)
    amtEl.value = '12.5';
    dateEl.value = '2026-12-19';
    noteEl.value = 'خانة عشرية واحدة';
    await dispatchDocClick('btnDashModalSave');
    await new Promise((r) => setImmediate(r));
    assert.equal(postedBodies.at(-1).amount, 1250);

    amtEl.value = '0.50';
    dateEl.value = '2026-12-19';
    noteEl.value = 'نصف جنيه';
    await dispatchDocClick('btnDashModalSave');
    await new Promise((r) => setImmediate(r));
    assert.equal(postedBodies.at(-1).amount, 50);

    // Valid exact max safe integer boundary: 90071992547409.91 -> 9007199254740991
    amtEl.value = '90071992547409.91';
    dateEl.value = '2026-12-19';
    noteEl.value = 'أقصى مبلغ آمن';
    await dispatchDocClick('btnDashModalSave');
    await new Promise((r) => setImmediate(r));
    assert.equal(postedBodies.at(-1).amount, 9007199254740991);
    assert.equal(Number.isSafeInteger(postedBodies.at(-1).amount), true);
  } finally {
    globalThis.fetch = prevFetch;
  }
});

test('25. Capital balance integrity flags (invalid rows, overflow, BOTH simultaneous) and legacy invalid row rendering', async () => {
  const mixedRows = [
    { id: 10, type: 'deposit', amount: 50123, note: 'سليم', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:10.000', deleted_at: null },
    { id: 9, type: 'Deposit', amount: 25000, note: 'نوع خاطئ بحرف كبير', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:09.000', deleted_at: null },
    { id: 8, type: 'withdraw', amount: -500, note: 'مبلغ سالب قديم', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:08.000', deleted_at: null },
    { id: 7, type: 'deposit', amount: 0, note: 'مبلغ صفري قديم', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:07.000', deleted_at: null },
  ];
  let currentMeta = { limit: 100, has_more: false, next_cursor: null, balance_cents: null, invalid_row_count: 3 };

  makeCapitalServer(mixedRows, {
    loginUser: 'alice-integrity',
    listInterceptor: async () => jsonResp({
      success: true,
      data: mixedRows,
      meta: currentMeta,
    }),
  });

  await AuthModule.login('alice-integrity', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  const balEl = elementsById.get('capitalBalanceVal');
  const integrityEl = elementsById.get('capitalIntegrityMsg');
  const tbodyHtml = elementsById.get('capitalTableBody').innerHTML;

  // Case A: invalid_row_count only
  assert.equal(balEl.textContent, '—');
  assert.ok(integrityEl && !integrityEl.classList.contains('hidden'), 'Integrity warning must be visible');
  assert.ok(integrityEl.textContent.includes('3'), 'Integrity warning must report exact invalid count');
  assert.ok(tbodyHtml.includes('غير صالح'), 'Invalid legacy rows must remain visible with explicit label');
  assert.ok(tbodyHtml.includes('بيانات غير صالحة'), 'Invalid legacy rows must never coerce to 0.00');
  assert.ok(tbodyHtml.includes('data-id="9"') && tbodyHtml.includes('data-id="8"') && tbodyHtml.includes('data-id="7"'), 'Delete buttons must remain available for invalid legacy rows');
  assert.ok(!tbodyHtml.includes('0.00'), 'Invalid zero/negative rows must never display 0.00');
  assert.ok(!tbodyHtml.includes('سحب</span></td>\n        <td class="font-bold text-danger" style="direction:ltr;unicode-bidi:embed;text-align:right;">-250.00'), 'Invalid type "Deposit" must never render as سحب');

  // Case B: balance_overflow only
  currentMeta = { limit: 100, has_more: false, next_cursor: null, balance_cents: null, balance_overflow: true };
  await dispatchWinEvent('capital:changed');
  await new Promise((r) => setImmediate(r));
  assert.equal(balEl.textContent, '—');
  assert.ok(!integrityEl.classList.contains('hidden'));
  assert.ok(integrityEl.textContent.includes('النطاق الرقمي الآمن'));

  // Case C: BOTH invalid_row_count > 0 AND balance_overflow === true simultaneously
  currentMeta = { limit: 100, has_more: false, next_cursor: null, balance_cents: null, invalid_row_count: 2, balance_overflow: true };
  await dispatchWinEvent('capital:changed');
  await new Promise((r) => setImmediate(r));
  assert.equal(balEl.textContent, '—');
  assert.ok(!integrityEl.classList.contains('hidden'));
  assert.ok(integrityEl.textContent.includes('2'), 'Simultaneous warning must preserve invalid_row_count');
  assert.ok(integrityEl.textContent.includes('النطاق الرقمي الآمن'), 'Simultaneous warning must preserve balance_overflow');

  // Case D: Clean response clears warning and displays balance again
  currentMeta = { limit: 100, has_more: false, next_cursor: null, balance_cents: 50123 };
  await dispatchWinEvent('capital:changed');
  await new Promise((r) => setImmediate(r));
  assert.ok(balEl.textContent.includes('501.23'));
  assert.ok(integrityEl.classList.contains('hidden'), 'Integrity warning must hide once server returns clean balance');
});

test('26. Print aborts with Arabic alert when any row is invalid (bad type, non-positive, fractional, unsafe)', async () => {
  const invalidPrintDatasets = [
    { label: 'case-mismatched type Deposit', rows: [{ id: 1, type: 'Deposit', amount: 1000, note: 'bad', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000' }] },
    { label: 'unknown type adjust', rows: [{ id: 2, type: 'adjust', amount: 1000, note: 'bad', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000' }] },
    { label: 'zero amount', rows: [{ id: 3, type: 'deposit', amount: 0, note: 'bad', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000' }] },
    { label: 'negative amount', rows: [{ id: 4, type: 'withdraw', amount: -100, note: 'bad', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000' }] },
    { label: 'fractional string amount', rows: [{ id: 5, type: 'deposit', amount: '12.50', note: 'bad', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000' }] },
    { label: 'unsafe integer string amount', rows: [{ id: 6, type: 'deposit', amount: '9007199254740992', note: 'bad', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000' }] },
    { label: 'whitespace-padded string amount', rows: [{ id: 7, type: 'deposit', amount: ' 1000 ', note: 'bad', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000' }] },
    { label: 'leading-zero string amount', rows: [{ id: 8, type: 'deposit', amount: '0100', note: 'bad', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000' }] },
    { label: 'scientific notation string amount', rows: [{ id: 9, type: 'deposit', amount: '1e3', note: 'bad', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000' }] },
  ];

  for (const tc of invalidPrintDatasets) {
    printCalls.length = 0;
    alerts.length = 0;
    makeCapitalServer(tc.rows, {
      loginUser: 'alice-print-bad',
      listInterceptor: async (u) => {
        if (u.includes('mode=print')) {
          return jsonResp({ success: true, data: tc.rows, meta: { mode: 'print', total: tc.rows.length } });
        }
        return jsonResp({ success: true, data: tc.rows, meta: { limit: 100, has_more: false, next_cursor: null, balance_cents: null, invalid_row_count: 1 } });
      },
    });
    await AuthModule.login('alice-print-bad', 'pw');
    await initDashboardPage();
    syncCollapsedFromShell();
    if (elementsById.get('capitalContent').classList.contains('hidden')) {
      await dispatchDocClick('capitalHeader');
    }
    await dispatchDocClick('btnPrintCapital');
    assert.equal(printCalls.length, 0, `Print must abort for ${tc.label}`);
    assert.equal(alerts.length, 1, `Print must alert for ${tc.label}`);
    assert.ok(alerts[0].includes('تعذر الطباعة') && alerts[0].includes('غير صالحة'), `Unexpected alert for ${tc.label}: ${alerts[0]}`);
  }
});

test('27. Backend Capital hardening static contracts (create, list, delete, MainCapitalRepository)', async () => {
  const repoSrc = fs.readFileSync('karta/repositories/MainCapitalRepository.php', 'utf8');
  const createSrc = fs.readFileSync('karta/api/entities/capital/create.php', 'utf8');
  const listSrc = fs.readFileSync('karta/api/entities/capital/list.php', 'utf8');
  const deleteSrc = fs.readFileSync('karta/api/entities/capital/delete.php', 'utf8');

  // MainCapitalRepository contracts
  assert.ok(repoSrc.includes("MAX_AMOUNT_CENTS_STR = '9007199254740991'"), 'Must use exact string max safe integer');
  assert.ok(repoSrc.includes('function validateCreatePayload'), 'Must centralize strict payload validation');
  assert.ok(repoSrc.includes('function getBalanceSummary'), 'Must provide getBalanceSummary()');
  assert.ok(repoSrc.includes('BINARY type = \'deposit\''), 'Must compare type case-sensitively using BINARY');
  assert.ok(repoSrc.includes('BINARY type = \'withdraw\''), 'Must compare type case-sensitively using BINARY');
  assert.ok(repoSrc.includes("BINARY type NOT IN ('deposit', 'withdraw')"), 'Must flag case/unknown types with BINARY');
  assert.ok(repoSrc.includes('amount <= {$maxAmountSql}'), 'Must exclude oversized rows > MAX_AMOUNT_CENTS_STR from balance sum');
  assert.ok(repoSrc.includes('amount > {$maxAmountSql}'), 'Must count oversized rows > MAX_AMOUNT_CENTS_STR as invalid');
  assert.ok(repoSrc.includes('$rawAmount > PHP_INT_MAX'), 'Must only emit 32-bit overflow message when float actually exceeds PHP_INT_MAX');
  assert.ok(!/CAST\s*\([^)]*AS\s+SIGNED\)/i.test(repoSrc), 'Must NOT use SQL CAST(... AS SIGNED)');
  assert.ok(!repoSrc.includes('intval('), 'MainCapitalRepository must NOT use intval()');
  assert.ok(repoSrc.includes('$this->getBalanceSummary($username)'), 'getBalanceCents & getPage must delegate to getBalanceSummary()');
  assert.ok(repoSrc.includes('PHP_INT_SIZE < 8'), 'Must explicitly guard 32-bit PHP integer limits');
  assert.ok(repoSrc.includes('checkdate('), 'Must validate calendar dates in backend');

  // create.php contracts
  assert.ok(createSrc.includes('array_keys($body) === range(0, count($body) - 1)'), 'create.php must reject non-object JSON arrays');
  assert.ok(createSrc.includes('InvalidArgumentException'), 'create.php must map InvalidArgumentException to 400');
  assert.ok(createSrc.includes('$isIntegrityViolation && $driverCode === 1062'), 'create.php must require SQLSTATE 23000 AND driver code 1062');
  assert.ok(createSrc.includes('uq_uuid') && createSrc.includes('409'), 'create.php must verify uq_uuid/uuid key before mapping to 409');
  assert.ok(createSrc.includes('catch (Throwable'), 'create.php must catch Throwable and return generic 500');

  // dashboard.js strict parser & row validator consistency
  const dashSrc = fs.readFileSync('karta/dashboard.js', 'utf8');
  assert.ok(dashSrc.includes('/^(?:0|[1-9]\\d*)(?:\\.\\d{1,2})?$/'), 'Modal amount parser must reject leading zeros on integer part');
  const parseFnMatch = dashSrc.match(/function _parseCapitalAmountInputToCents[\s\S]*?\n\}/);
  const validateFnMatch = dashSrc.match(/function _validateCapitalRow[\s\S]*?\n\}/);
  assert.ok(parseFnMatch && !parseFnMatch[0].includes('.trim('), '_parseCapitalAmountInputToCents must reject whitespace instead of trimming');
  assert.ok(validateFnMatch && !validateFnMatch[0].includes('.trim('), '_validateCapitalRow must reject whitespace instead of trimming');

  // list.php contracts
  assert.ok(listSrc.includes("$meta['invalid_row_count']"), 'list.php must emit invalid_row_count when > 0');
  assert.ok(listSrc.includes("$meta['balance_overflow'] = true"), 'list.php must emit balance_overflow when true');

  // delete.php contracts
  assert.ok(!deleteSrc.includes('intval('), 'delete.php must NOT use intval()');
  assert.ok(deleteSrc.includes('array_keys($body) === range(0, count($body) - 1)'), 'delete.php must reject non-object JSON arrays');
  assert.ok(deleteSrc.includes('/\\A[1-9][0-9]*\\z/'), 'delete.php must strictly accept canonical positive digit strings');
  assert.ok(deleteSrc.includes('4294967295'), 'delete.php must enforce INT UNSIGNED upper bound');
  assert.ok(deleteSrc.includes('catch (Throwable'), 'delete.php must catch Throwable and return generic 500');

  // update.php contracts
  const updateSrc = fs.readFileSync('karta/api/entities/capital/update.php', 'utf8');
  assert.ok(!updateSrc.includes('intval('), 'update.php must NOT use intval()');
  assert.ok(updateSrc.includes("isMethod('PUT')"), 'update.php must require PUT');
  assert.ok(updateSrc.includes("jsonMethodNotAllowed('PUT')"), 'update.php must reject non-PUT with 405');
  assert.ok(updateSrc.includes('array_keys($body) === range(0, count($body) - 1)'), 'update.php must reject non-object JSON arrays');
  assert.ok(updateSrc.includes('/\\A[1-9][0-9]*\\z/'), 'update.php must strictly accept canonical positive digit strings');
  assert.ok(updateSrc.includes('4294967295'), 'update.php must enforce INT UNSIGNED upper bound');
  assert.ok(updateSrc.includes("$existing['username'] !== $authUser['username']"), 'update.php must enforce strict ownership');
  assert.ok(updateSrc.includes("bumpVersion(getDB(), 'main_capital')"), 'update.php must bump main_capital version');
  assert.ok(updateSrc.includes('[CAPITAL UPDATE]'), 'update.php must log internal failures');
  assert.ok(updateSrc.includes('catch (Throwable'), 'update.php must catch Throwable and return generic 500');

  // MainCapitalRepository update contracts
  assert.ok(repoSrc.includes('function validateUpdatePayload'), 'Must centralize strict update payload validation');
  assert.ok(repoSrc.includes('function update('), 'Must provide update()');
  const repoUpdateFn = repoSrc.match(/function update\(int \$id, string \$username, array \$data\)[\s\S]*?\n    \}\n/);
  assert.ok(repoUpdateFn, 'update() must exist with the expected signature');
  assert.ok(repoUpdateFn && !repoUpdateFn[0].includes('uuid'), 'update() must never write uuid');
  assert.ok(repoUpdateFn && !/SET[^W]*\btype\s*=/.test(repoUpdateFn[0]), 'update() must never write type');
  assert.ok(repoUpdateFn && repoUpdateFn[0].includes('updated_by'), 'update() must set updated_by');
  assert.ok(repoUpdateFn && repoUpdateFn[0].includes('deleted_at IS NULL'), 'update() must only touch active rows');
  assert.ok(repoUpdateFn && repoUpdateFn[0].includes('PARAM_INT'), 'update() must bind amount as integer');

  // dashboard.js + repository service edit contracts
  assert.ok(dashSrc.includes('data-action="edit-capital"'), 'Valid rows must expose the edit action');
  assert.ok(dashSrc.includes('function _openCapitalEditModal'), 'Modal must open in edit mode');
  assert.ok(dashSrc.includes('function _updateCapitalTransaction'), 'Must provide the edit storage helper');
  assert.ok(dashSrc.includes('_formatCapitalCentsForInput'), 'Must format prefilled amounts without floats');
  const dashRepoSrc = fs.readFileSync('karta/services/dashboardRepository.js', 'utf8');
  assert.ok(dashRepoSrc.includes('updateTransaction'), 'DashboardRepository must expose updateTransaction');
  assert.ok(dashRepoSrc.includes("DBProvider.update('mainCapitalTreasury'"), 'updateTransaction must route via DBProvider.update');
});

async function flushCapitalTicks() {
  await new Promise((r) => setImmediate(r));
  await new Promise((r) => setImmediate(r));
}

test('28. Edit button visibility (valid only) and exact modal prefill including MAX_SAFE and dateless rows', async () => {
  const rows = [
    { id: 501, uuid: 'uuid-501', type: 'deposit', amount: 9007199254740991, note: 'أقصى مبلغ آمن', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:03.000', deleted_at: null },
    { id: 502, uuid: 'uuid-502', type: 'withdraw', amount: 1050, note: 'سحب عادي', date: '2026-12-18', created_by: 'alice', created_at: '2026-12-19 10:00:02.000', deleted_at: null },
    { id: 503, uuid: 'uuid-503', type: 'deposit', amount: 1, note: 'أقل مبلغ بلا تاريخ', date: null, created_by: 'alice', created_at: '2026-12-19 10:00:01.000', deleted_at: null },
    { id: 504, uuid: 'uuid-504', type: 'Deposit', amount: 500, note: 'قديم غير صالح', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000', deleted_at: null },
  ];
  makeCapitalServer(rows, { loginUser: 'alice-edit28' });
  await AuthModule.login('alice-edit28', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }
  const tbody = () => elementsById.get('capitalTableBody').innerHTML;
  assert.ok(tbody().includes('data-action="edit-capital" data-id="501"'), 'Valid deposit row must expose Edit');
  assert.ok(tbody().includes('data-action="edit-capital" data-id="502"'), 'Valid withdraw row must expose Edit');
  assert.ok(tbody().includes('data-action="edit-capital" data-id="503"'), 'Dateless but otherwise valid row must expose Edit');
  assert.ok(!tbody().includes('data-action="edit-capital" data-id="504"'), 'Invalid row must NOT expose Edit');
  assert.ok(tbody().includes('data-action="delete-capital" data-id="504"'), 'Invalid row must remain delete-only');

  const amtEl = elementsById.get('dashModalAmount');
  const dateEl = elementsById.get('dashModalDate');
  const noteEl = elementsById.get('dashModalNote');
  const titleEl = document.getElementById('dashModalTitle');
  const modalEl = elementsById.get('dashCapitalModal');

  await dispatchDocClick('', { action: 'edit-capital', id: '501' });
  assert.equal(amtEl.value, '90071992547409.91', 'MAX_SAFE_INTEGER cents must prefill exactly without float conversion');
  assert.equal(dateEl.value, '2026-12-19');
  assert.equal(noteEl.value, 'أقصى مبلغ آمن');
  assert.ok(titleEl.textContent.includes('تعديل'), 'Edit modal title must indicate editing');
  assert.equal(elementsById.get('btnDashModalSave').textContent, 'حفظ التعديل');
  assert.equal(modalEl.classList.contains('hidden'), false, 'Edit must open the modal');

  await dispatchDocClick('', { action: 'edit-capital', id: '502' });
  assert.equal(amtEl.value, '10.50');
  assert.equal(dateEl.value, '2026-12-18');
  assert.equal(noteEl.value, 'سحب عادي');
  assert.ok(titleEl.textContent.includes('سحب'), 'Edit title must reflect the locked withdraw type');

  await dispatchDocClick('', { action: 'edit-capital', id: '503' });
  assert.equal(amtEl.value, '0.01');
  assert.equal(dateEl.value, '', 'Dateless row must prefill an empty date');
  assert.equal(noteEl.value, 'أقل مبلغ بلا تاريخ');
});

test('29. Edit success: single PUT with exact body (no type/uuid/username), modal closes, balance refreshes, cleared description saves empty', async () => {
  const rows = [
    { id: 1, uuid: 'uuid-1', type: 'deposit', amount: 10000, note: 'حركة أولى', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:02.000', deleted_at: null },
    { id: 2, uuid: 'uuid-2', type: 'withdraw', amount: 2500, note: 'حركة ثانية', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:01.000', deleted_at: null },
  ];
  const server = makeCapitalServer(rows, { loginUser: 'alice-edit29' });
  await AuthModule.login('alice-edit29', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  await dispatchDocClick('', { action: 'edit-capital', id: '1' });
  elementsById.get('dashModalAmount').value = '200.00';
  elementsById.get('dashModalDate').value = '2026-12-17';
  elementsById.get('dashModalNote').value = '';
  server.reset();
  await dispatchDocClick('btnDashModalSave');
  await flushCapitalTicks();

  assert.equal(server.capitalUpdateCalls().length, 1, 'Edit must send exactly one PUT update');
  assert.equal(server.capitalUpdateCalls()[0].method, 'PUT');
  const body = JSON.parse(server.capitalUpdateCalls()[0].body);
  assert.equal(body.id, 1);
  assert.equal(body.amount, 20000);
  assert.equal(body.date, '2026-12-17');
  assert.equal(body.description, '', 'Cleared description must be sent as empty string, not a default label');
  assert.ok(!('type' in body), 'Edit patch must never include movement type');
  assert.ok(!('uuid' in body), 'Edit patch must never include uuid');
  assert.ok(!('username' in body), 'Edit patch must never include username');

  const edited = rows.find((r) => r.id === 1);
  assert.equal(edited.amount, 20000);
  assert.equal(edited.note, '');
  assert.equal(edited.date, '2026-12-17');
  assert.equal(edited.type, 'deposit', 'Movement type must remain unchanged');
  assert.equal(edited.uuid, 'uuid-1', 'UUID must remain unchanged');

  assert.equal(elementsById.get('dashCapitalModal').classList.contains('hidden'), true, 'Successful edit must close the modal');
  assert.ok(server.capitalListCalls().length >= 1, 'Successful edit must refresh the capital table');
  const refreshUrl = new URL(server.capitalListCalls().at(-1).url, 'http://localhost');
  assert.equal(refreshUrl.searchParams.get('include_balance'), '1', 'Refresh must recompute the server balance');
  assert.ok(elementsById.get('capitalBalanceVal').textContent.includes('175.00'), 'Displayed balance must reflect the edited amount');
  assert.ok(getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML).includes('1'), 'Edited row must remain in the table');
});

test('30. Edit failure keeps modal open in edit mode with no refresh; retry succeeds on the same row', async () => {
  const rows = [
    { id: 601, uuid: 'uuid-601', type: 'deposit', amount: 5000, note: 'قابلة للتعديل', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000', deleted_at: null },
  ];
  const failServer = makeCapitalServer(rows, { loginUser: 'alice-edit30', failUpdate: true });
  await AuthModule.login('alice-edit30', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  await dispatchDocClick('', { action: 'edit-capital', id: '601' });
  elementsById.get('dashModalAmount').value = '60.00';
  elementsById.get('dashModalNote').value = 'محاولة معدلة';
  failServer.reset();
  await dispatchDocClick('btnDashModalSave');
  await flushCapitalTicks();

  assert.equal(failServer.capitalUpdateCalls().length, 1);
  assert.equal(failServer.capitalListCalls().length, 0, 'Failed edit must NOT trigger a refresh');
  assert.equal(elementsById.get('dashCapitalModal').classList.contains('hidden'), false, 'Failed edit must keep the modal open');
  assert.ok(elementsById.get('dashModalMsg').textContent.includes('فشل تعديل الحركة'), 'Failed edit must display the server error');
  assert.equal(rows[0].amount, 5000, 'Failed edit must not mutate the row');

  const okServer = makeCapitalServer(rows, { loginUser: 'alice-edit30' });
  await dispatchDocClick('btnDashModalSave');
  await flushCapitalTicks();
  assert.equal(okServer.capitalUpdateCalls().length, 1, 'Retry must PUT the same row again');
  assert.equal(JSON.parse(okServer.capitalUpdateCalls()[0].body).id, 601);
  assert.equal(elementsById.get('dashCapitalModal').classList.contains('hidden'), true, 'Successful retry must close the modal');
  assert.ok(okServer.capitalListCalls().length >= 1, 'Successful retry must refresh');
  assert.equal(rows[0].amount, 6000);
  assert.equal(rows[0].note, 'محاولة معدلة');
});

test('31. Required date: dateless row cannot save until a valid date is chosen', async () => {
  const rows = [
    { id: 701, uuid: 'uuid-701', type: 'deposit', amount: 1000, note: 'بلا تاريخ', date: null, created_by: 'alice', created_at: '2026-12-19 10:00:00.000', deleted_at: null },
  ];
  const server = makeCapitalServer(rows, { loginUser: 'alice-edit31' });
  await AuthModule.login('alice-edit31', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  await dispatchDocClick('', { action: 'edit-capital', id: '701' });
  assert.equal(elementsById.get('dashModalDate').value, '');
  elementsById.get('dashModalAmount').value = '20.00';
  elementsById.get('dashModalNote').value = 'تاريخ مطلوب';
  server.reset();
  await dispatchDocClick('btnDashModalSave');
  await flushCapitalTicks();
  assert.equal(server.capitalUpdateCalls().length, 0, 'Save with empty date must send no request');
  assert.ok(elementsById.get('dashModalMsg').textContent.length > 0, 'Empty date must show an error');
  assert.equal(elementsById.get('dashCapitalModal').classList.contains('hidden'), false);

  elementsById.get('dashModalDate').value = '2026-12-19';
  await dispatchDocClick('btnDashModalSave');
  await flushCapitalTicks();
  assert.equal(server.capitalUpdateCalls().length, 1, 'Save with a valid date must PUT');
  assert.equal(rows[0].date, '2026-12-19');
});

test('32. Duplicate-submit protection: double-clicking save sends exactly one PUT', async () => {
  const gate = deferred();
  const rows = [
    { id: 801, uuid: 'uuid-801', type: 'withdraw', amount: 3000, note: 'محمية من التكرار', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000', deleted_at: null },
  ];
  const server = makeCapitalServer(rows, { loginUser: 'alice-edit32', updateGate: gate.promise });
  await AuthModule.login('alice-edit32', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  await dispatchDocClick('', { action: 'edit-capital', id: '801' });
  elementsById.get('dashModalAmount').value = '30.00';
  server.reset();
  const first = dispatchDocClick('btnDashModalSave');
  const second = dispatchDocClick('btnDashModalSave');
  gate.resolve();
  await Promise.all([first, second]);
  await flushCapitalTicks();
  assert.equal(server.capitalUpdateCalls().length, 1, 'Double submit must send exactly one PUT');
  assert.equal(rows[0].amount, 3000);
  assert.equal(rows[0].type, 'withdraw', 'Type must remain withdraw');
});

test('33. Modal state-leak regressions: edit-close-then-deposit creates; create-close-then-edit updates only the edited row', async () => {
  const rows = [
    { id: 901, uuid: 'uuid-901', type: 'deposit', amount: 4000, note: 'أصلية', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000', deleted_at: null },
  ];
  const server = makeCapitalServer(rows, { loginUser: 'alice-edit33' });
  await AuthModule.login('alice-edit33', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }
  const creates = () => server.calls.filter((c) => c.url.includes('entities/capital/create.php'));

  // Open edit, abandon it, then deposit: must CREATE a new movement, never PUT.
  await dispatchDocClick('', { action: 'edit-capital', id: '901' });
  elementsById.get('dashModalAmount').value = '111.11';
  await dispatchDocClick('btnDashModalClose');
  assert.equal(elementsById.get('dashCapitalModal').classList.contains('hidden'), true, 'Close must hide the modal');
  await dispatchDocClick('btnCapitalDeposit');
  assert.equal(elementsById.get('dashModalAmount').value, '', 'Deposit open must clear the abandoned edit amount');
  assert.equal(elementsById.get('btnDashModalSave').textContent, 'حفظ الحركة');
  elementsById.get('dashModalAmount').value = '10.00';
  elementsById.get('dashModalDate').value = '2026-12-19';
  elementsById.get('dashModalNote').value = 'إيداع بعد التعديل';
  server.reset();
  await dispatchDocClick('btnDashModalSave');
  await flushCapitalTicks();
  assert.equal(creates().length, 1, 'Deposit after abandoned edit must POST create');
  assert.equal(server.capitalUpdateCalls().length, 0, 'Deposit after abandoned edit must NOT PUT');
  assert.equal(rows.find((r) => r.id === 901).amount, 4000, 'Original row must be untouched by the create');

  // Open withdraw-create, abandon it, then edit: must PUT only the edited row.
  await dispatchDocClick('btnCapitalWithdraw');
  elementsById.get('dashModalAmount').value = '5.00';
  await dispatchDocClick('btnDashModalClose');
  await dispatchDocClick('', { action: 'edit-capital', id: '901' });
  assert.equal(elementsById.get('dashModalAmount').value, '40.00', 'Edit open must prefill the row, not abandoned create values');
  elementsById.get('dashModalAmount').value = '45.00';
  server.reset();
  await dispatchDocClick('btnDashModalSave');
  await flushCapitalTicks();
  assert.equal(server.capitalUpdateCalls().length, 1, 'Edit after abandoned create must PUT');
  assert.equal(creates().length, 0, 'Edit after abandoned create must NOT POST');
  assert.equal(rows.find((r) => r.id === 901).amount, 4500);
});

test('34. User switch closes/resets edit mode; saving afterwards cannot PUT the previous user row', async () => {
  const aliceRows = [
    { id: 1001, uuid: 'uuid-1001', type: 'deposit', amount: 7000, note: 'تعديل معلق', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000', deleted_at: null },
  ];
  makeCapitalServer(aliceRows, { loginUser: 'alice-edit34' });
  await AuthModule.login('alice-edit34', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }
  await dispatchDocClick('', { action: 'edit-capital', id: '1001' });
  assert.equal(elementsById.get('dashCapitalModal').classList.contains('hidden'), false, 'Edit modal must be open before the switch');

  const bobRows = [
    { id: 2001, uuid: 'uuid-2001', type: 'deposit', amount: 9000, note: 'بيان بوب', date: '2026-12-19', created_by: 'bob', created_at: '2026-12-19 10:00:00.000', deleted_at: null },
  ];
  const bobServer = makeCapitalServer(bobRows, { loginUser: 'bob-edit34' });
  await AuthModule.login('bob-edit34', 'pw');
  await initDashboardPage();
  assert.equal(elementsById.get('dashCapitalModal').classList.contains('hidden'), true, 'User switch must close the edit modal');

  bobServer.reset();
  await dispatchDocClick('btnDashModalSave');
  await flushCapitalTicks();
  assert.equal(bobServer.capitalUpdateCalls().length, 0, 'Save after user switch must NOT PUT the previous user row');
  assert.equal(bobServer.calls.filter((c) => c.url.includes('entities/capital/create.php')).length, 1, 'Save after user switch must behave as create mode');
});

test('35. Stale edit click is a no-op; editing a row out of the applied search refreshes correctly', async () => {
  const rows = [
    { id: 1101, uuid: 'uuid-1101', type: 'deposit', amount: 10000, note: 'مميز للبحث', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:02.000', deleted_at: null },
    { id: 1102, uuid: 'uuid-1102', type: 'withdraw', amount: 1000, note: 'عادي', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:01.000', deleted_at: null },
  ];
  const server = makeCapitalServer(rows, { loginUser: 'alice-edit35' });
  await AuthModule.login('alice-edit35', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  server.reset();
  await dispatchDocClick('', { action: 'edit-capital', id: '999999' });
  assert.equal(elementsById.get('dashCapitalModal').classList.contains('hidden'), true, 'Stale edit click must not open the modal');
  assert.equal(server.capitalUpdateCalls().length, 0);

  await dispatchDocInput('capitalSearchInput', 'مميز');
  await dispatchDocClick('btnCapitalSearch');
  await flushCapitalTicks();
  assert.ok(getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML).includes('1101'));

  await dispatchDocClick('', { action: 'edit-capital', id: '1101' });
  elementsById.get('dashModalNote').value = 'بدون كلمة البحث';
  server.reset();
  await dispatchDocClick('btnDashModalSave');
  await flushCapitalTicks();
  assert.equal(server.capitalUpdateCalls().length, 1);
  assert.ok(!getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML).includes('1101'), 'Row edited out of the search must disappear from the filtered view');
  assert.ok(elementsById.get('capitalBalanceVal').textContent.includes('90.00'), 'Balance must remain search-independent after the edit');
});

test('36. Delete-after-edit regression: edited row remains deletable exactly once', async () => {
  const rows = [
    { id: 1201, uuid: 'uuid-1201', type: 'deposit', amount: 3000, note: 'قابلة للحذف بعد التعديل', date: '2026-12-19', created_by: 'alice', created_at: '2026-12-19 10:00:00.000', deleted_at: null },
  ];
  const server = makeCapitalServer(rows, { loginUser: 'alice-edit36' });
  await AuthModule.login('alice-edit36', 'pw');
  await initDashboardPage();
  syncCollapsedFromShell();
  if (elementsById.get('capitalContent').classList.contains('hidden')) {
    await dispatchDocClick('capitalHeader');
  }

  await dispatchDocClick('', { action: 'edit-capital', id: '1201' });
  elementsById.get('dashModalAmount').value = '35.00';
  await dispatchDocClick('btnDashModalSave');
  await flushCapitalTicks();
  assert.equal(rows.find((r) => r.id === 1201).amount, 3500, 'Edit must apply before delete');
  assert.ok(getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML).includes('1201'), 'Edited row must still be listed');

  server.reset();
  await dispatchDocClick('', { action: 'delete-capital', id: '1201' });
  await flushCapitalTicks();
  assert.equal(server.calls.filter((c) => c.url.includes('entities/capital/delete.php')).length, 1, 'Delete after edit must fire exactly once');
  assert.equal(rows.find((r) => r.id === 1201), undefined, 'Row must be deleted after edit');
  assert.ok(!getRenderedRowIds(elementsById.get('capitalTableBody').innerHTML).includes('1201'));
});
