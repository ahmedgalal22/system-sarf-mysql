/**
 * Frontend unit & integration tests for Treasury server-side search,
 * fixed 6-option type filter, draft vs submitted query, incremental 100-row
 * loading with confirmation modal, stale-response protection, mutation resets,
 * and server-driven print with 5,000-row limit.
 *
 * Run with: node --test karta/tests_v2/test_treasury_search_v2.mjs
 */

import assert from 'node:assert/strict';
import test from 'node:test';
import { setImmediate as drain } from 'node:timers/promises';

function makeClassList(initial = []) {
  const set = new Set(initial);
  return {
    add: (...c) => c.forEach((x) => set.add(x)),
    remove: (...c) => c.forEach((x) => set.delete(x)),
    toggle(c, force) {
      if (force === undefined) {
        if (set.has(c)) { set.delete(c); return false; }
        set.add(c); return true;
      }
      if (force) { set.add(c); return true; }
      set.delete(c); return false;
    },
    contains: (c) => set.has(c),
  };
}

const elementsById = new Map();
const docListeners = { click: [], input: [], change: [], keydown: [] };
const winListeners = new Map();
const alerts = [];
const printedDocuments = [];

function makeEl(id, tagName = 'DIV') {
  const el = {
    id,
    tagName,
    value: '',
    disabled: false,
    textContent: '',
    style: {},
    dataset: {},
    classList: makeClassList(),
    _html: '',
    get innerHTML() { return this._html; },
    set innerHTML(v) {
      this._html = String(v ?? '');
      // Register nested IDs found in template markup
      for (const m of this._html.matchAll(/\bid="([^"]+)"/g)) {
        if (!elementsById.has(m[1])) {
          elementsById.set(m[1], makeEl(m[1], 'DIV'));
        }
      }
    },
    insertAdjacentHTML(pos, html) {
      if (pos === 'beforeend') this._html += String(html ?? '');
      else if (pos === 'afterbegin') this._html = String(html ?? '') + this._html;
    },
    appendChild(child) {
      if (child?.id) elementsById.set(child.id, child);
      if (child?.tagName === 'IFRAME') {
        child.contentWindow = {
          document: {
            open() {},
            write(html) { printedDocuments.push(String(html ?? '')); },
            close() {},
          },
          focus() {},
          print() {},
        };
      }
      return child;
    },
    querySelector(sel) {
      if (sel === '#treasuryTableBody') return elementsById.get('treasuryTableBody') ?? null;
      if (sel === '[data-action="treasury-load-more-confirm"]') {
        return elementsById.get('treasuryModal')?.innerHTML?.includes('data-action="treasury-load-more-confirm"')
          ? makeEl('', 'BUTTON')
          : null;
      }
      if (sel === '[data-action="treasury-print-tab"]') return makeEl('', 'BUTTON');
      return null;
    },
    querySelectorAll() { return []; },
    closest(sel) {
      if (sel === `#${this.id}`) return this;
      return null;
    },
  };
  if (id) elementsById.set(id, el);
  return el;
}

const treasuryPageEl = makeEl('treasuryPage', 'SECTION');

globalThis.document = {
  head: makeEl('head', 'HEAD'),
  body: {
    dataset: {},
    appendChild(child) {
      if (child?.id) elementsById.set(child.id, child);
      if (child?.tagName === 'IFRAME') {
        child.contentWindow = {
          document: {
            open() {},
            write(html) { printedDocuments.push(String(html ?? '')); },
            close() {},
          },
          focus() {},
          print() {},
        };
      }
      return child;
    },
  },
  getElementById: (id) => elementsById.get(id) ?? null,
  createElement(tag) {
    const t = String(tag).toUpperCase();
    const el = makeEl('', t);
    if (t === 'DIV') {
      Object.defineProperty(el, 'firstElementChild', {
        get() {
          const modalEl = makeEl('treasuryModal', 'DIV');
          makeEl('treasuryModalTitle', 'H3');
          makeEl('treasuryModalBody', 'DIV');
          makeEl('treasuryModalMsg', 'DIV');
          return modalEl;
        },
      });
    }
    return el;
  },
  querySelector(sel) {
    if (sel === '#treasuryModal [data-action="treasury-load-more-confirm"]') {
      const modal = elementsById.get('treasuryModal');
      const body = elementsById.get('treasuryModalBody');
      if (modal && !modal.classList.contains('hidden') && body?.innerHTML?.includes('data-action="treasury-load-more-confirm"')) {
        return { dataset: { action: 'treasury-load-more-confirm' } };
      }
      return null;
    }
    if (sel === '#treasuryPage [data-action="treasury-print-tab"]') {
      return { disabled: false, dataset: { action: 'treasury-print-tab' } };
    }
    if (typeof sel === 'string' && sel.startsWith('#')) return elementsById.get(sel.slice(1)) ?? null;
    return null;
  },
  querySelectorAll: () => [],
  addEventListener(type, fn) {
    if (docListeners[type]) docListeners[type].push(fn);
  },
};

globalThis.window = {
  SERVER_MODE_READY: true,
  __APP_CONTEXT__: { username: 'admin' },
  location: { href: 'http://localhost/karta/index.html', origin: 'http://localhost' },
  addEventListener(type, fn) {
    if (!winListeners.has(type)) winListeners.set(type, []);
    winListeners.get(type).push(fn);
  },
  removeEventListener() {},
  dispatchEvent(ev) {
    const fns = winListeners.get(ev.type) || [];
    for (const fn of fns) fn(ev);
  },
};
globalThis.sessionStorage = { getItem: () => null, setItem() {}, removeItem() {} };
globalThis.localStorage = { getItem: () => null, setItem() {}, removeItem() {} };
globalThis.CustomEvent = class CustomEvent {
  constructor(type, opts = {}) { this.type = type; this.detail = opts.detail; }
};
globalThis.alert = (msg) => alerts.push(String(msg));
globalThis.confirm = () => true;

// Flexible fetch router
const searchRequests = [];
let searchHandler = null;
let deleteHandler = null;
let editHandler = null;

function jsonResp(payload, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => payload,
    text: async () => JSON.stringify(payload),
  };
}

globalThis.fetch = async (url, opts = {}) => {
  const u = String(url);
  if (u.includes('/auth/login.php')) {
    return jsonResp({ success: true, data: { id: 1, username: 'admin', display_name: 'Admin' } });
  }
  if (u.includes('/entities/treasury/search.php')) {
    const parsed = new URL(u, 'http://localhost');
    searchRequests.push(parsed);
    if (searchHandler) return searchHandler(parsed, opts);
    return jsonResp({
      success: true,
      message: 'OK',
      data: [],
      meta: {
        total: 0, returned: 0, offset: 0, limit: 100, has_more: false,
        summary: { balance: 0, total_in: 0, total_payout: 0, total_salfa: 0, total_expense: 0 },
      },
    });
  }
  if (u.includes('/entities/treasury/get.php')) {
    return jsonResp({
      success: true,
      data: makeEntry(50, { username: 'admin', effect: 'capital_deposit', is_reversed: 0 }),
    });
  }
  if (u.includes('/financial/treasury-delete.php')) {
    if (deleteHandler) return deleteHandler(u, opts);
    return jsonResp({ success: true, data: { deleted: true } });
  }
  if (u.includes('/financial/treasury-edit.php')) {
    if (editHandler) return editHandler(u, opts);
    return jsonResp({ success: true, data: makeEntry(50, { amount: 25000 }) });
  }
  return jsonResp({ success: true, data: [] });
};

const { activateServerMode } = await import('../services/apiConfig.js');
activateServerMode();
const { AuthModule } = await import('../auth.js');
await AuthModule.login('admin', 'admin');
const { initTreasuryPage } = await import('../treasury.js');

function makeEntry(id, overrides = {}) {
  return {
    id,
    username: 'admin',
    type: 'deposit',
    effect: 'capital_deposit',
    amount: 10000, // 100.00
    date: '2026-10-15',
    applied_at: '2026-10-15T10:00:00',
    description: `حركة رقم ${id}`,
    client_name: `عميل ${id}`,
    is_reversed: 0,
    ...overrides,
  };
}

function makeSummary(overrides = {}) {
  return {
    balance: 100000,
    total_in: 200000,
    total_payout: 50000,
    total_salfa: 30000,
    total_expense: 20000,
    ...overrides,
  };
}

function okSearch(rows, { total = rows.length, offset = 0, limit = 100, has_more = false, summary = makeSummary(), extraMeta = {} } = {}) {
  return jsonResp({
    success: true,
    message: 'OK',
    data: rows,
    meta: { total, returned: rows.length, offset, limit, has_more, summary, ...extraMeta },
  });
}

async function emitClick(action, extra = {}) {
  const control = { dataset: { action, ...extra.dataset }, disabled: false, textContent: '', ...extra };
  for (const fn of docListeners.click) {
    await fn({
      target: {
        closest(sel) {
          if (sel === '#treasuryPage') return extra.inModal ? null : treasuryPageEl;
          if (sel === '#treasuryModal') return extra.inModal ? elementsById.get('treasuryModal') : null;
          if (sel === `[data-action="${action}"]`) return control;
          return null;
        },
      },
    });
  }
  await drain();
  return control;
}

async function emitInput(id, value) {
  const el = elementsById.get(id);
  if (el) el.value = value;
  for (const fn of docListeners.input) {
    await fn({
      target: {
        id,
        value,
        closest: (sel) => (sel === '#treasuryPage' ? treasuryPageEl : null),
      },
    });
  }
  await drain();
}

async function emitKeydown(id, key) {
  let prevented = false;
  for (const fn of docListeners.keydown) {
    await fn({
      key,
      target: {
        id,
        closest: (sel) => (sel === '#treasuryPage' ? treasuryPageEl : null),
      },
      preventDefault() { prevented = true; },
    });
  }
  await drain();
  return prevented;
}

async function emitChange(id, value, filterAttr = '') {
  const el = elementsById.get(id);
  if (el) el.value = value;
  for (const fn of docListeners.change) {
    await fn({
      target: {
        id,
        value,
        dataset: filterAttr ? { filter: filterAttr } : {},
        closest: (sel) => (sel === '#treasuryPage' ? treasuryPageEl : null),
      },
    });
  }
  await drain();
}

function resetState() {
  searchRequests.length = 0;
  alerts.length = 0;
  printedDocuments.length = 0;
  searchHandler = null;
  deleteHandler = null;
  editHandler = null;
}

test('1. Shell renders Search button, exact 6 fixed type options, no obsolete #treasuryTypeSearch, and typing sends zero requests', async () => {
  resetState();
  searchHandler = () => okSearch([makeEntry(1)]);
  initTreasuryPage();
  await drain();
  await drain();

  const html = treasuryPageEl.innerHTML;
  assert.ok(html.includes('id="treasurySearch"'));
  assert.ok(html.includes('data-action="treasury-search-submit"'));
  assert.ok(html.includes('id="treasuryTypeFilter"'));
  assert.ok(!html.includes('id="treasuryTypeSearch"'));

  const selectMatch = html.match(/<select[^>]*id="treasuryTypeFilter"[\s\S]*?<\/select>/);
  assert.ok(selectMatch, 'Must render fixed <select id="treasuryTypeFilter">');
  const options = [...selectMatch[0].matchAll(/<option value="([^"]*)">([^<]+)<\/option>/g)]
    .map((m) => ({ value: m[1], label: m[2] }));
  assert.deepEqual(options, [
    { value: '', label: 'كل الأنواع' },
    { value: 'capital_deposit', label: 'إيداع رأس مال' },
    { value: 'owner_deduction', label: 'سلفة' },
    { value: 'salfa', label: 'دفعة من المستحق' },
    { value: 'receipt_adjustment', label: 'فرق تعديل نموذج' },
    { value: 'expense', label: 'مصروف' },
    { value: 'salary', label: 'مرتب' },
  ]);

  const before = searchRequests.length;
  await emitInput('treasurySearch', 'أ');
  await emitInput('treasurySearch', 'أح');
  await emitInput('treasurySearch', 'أحمد');
  assert.equal(searchRequests.length, before, 'Typing must trigger ZERO HTTP requests');
});

test('2. Search button and Enter share submission logic; type dropdown uses last SUBMITTED query, not unsubmitted draft', async () => {
  resetState();
  searchHandler = () => okSearch([makeEntry(1)]);

  // Submit "أحمد" via Search button
  await emitInput('treasurySearch', 'أحمد');
  await emitClick('treasury-search-submit');
  assert.equal(searchRequests.length, 1);
  assert.equal(searchRequests[0].searchParams.get('q'), 'أحمد');

  // Type draft "مسودة غير مرسلة" WITHOUT clicking Search
  await emitInput('treasurySearch', 'مسودة غير مرسلة');
  assert.equal(searchRequests.length, 1, 'Draft typing sends no request');

  // Change type dropdown -> MUST send last submitted query "أحمد", NOT "مسودة غير مرسلة"
  await emitChange('treasuryTypeFilter', 'owner_deduction', 'treasury-type-filter');
  assert.equal(searchRequests.length, 2);
  assert.equal(searchRequests[1].searchParams.get('effect'), 'owner_deduction');
  assert.equal(searchRequests[1].searchParams.get('q'), 'أحمد');
  assert.equal(elementsById.get('treasurySearch').value, 'مسودة غير مرسلة', 'Unsubmitted draft stays in input');

  // Pressing Enter submits the draft combined with currently active type filter
  const prevented = await emitKeydown('treasurySearch', 'Enter');
  assert.equal(prevented, true);
  assert.equal(searchRequests.length, 3);
  assert.equal(searchRequests[2].searchParams.get('q'), 'مسودة غير مرسلة');
  assert.equal(searchRequests[2].searchParams.get('effect'), 'owner_deduction');
});

test('3. Tab switches preserve selected effect, submitted query, and date range, resetting pagination to offset=0', async () => {
  resetState();
  searchHandler = () => okSearch([makeEntry(10)]);

  elementsById.get('treasuryFrom').value = '2026-10-01';
  elementsById.get('treasuryTo').value = '2026-10-31';
  await emitClick('treasury-apply-filter');
  assert.equal(searchRequests.at(-1).searchParams.get('from_date'), '2026-10-01');
  assert.equal(searchRequests.at(-1).searchParams.get('to_date'), '2026-10-31');

  await emitClick('treasury-tab', { dataset: { tab: 'payouts' } });
  const req = searchRequests.at(-1);
  assert.equal(req.searchParams.get('tab'), 'payouts');
  assert.equal(req.searchParams.get('effect'), 'owner_deduction');
  assert.equal(req.searchParams.get('q'), 'مسودة غير مرسلة');
  assert.equal(req.searchParams.get('from_date'), '2026-10-01');
  assert.equal(req.searchParams.get('to_date'), '2026-10-31');
  assert.equal(req.searchParams.get('offset'), '0');
  assert.equal(req.searchParams.get('limit'), '100');

  // Also verify expenses tab retains all 6 fixed effect options
  await emitClick('treasury-tab', { dataset: { tab: 'expenses' } });
  assert.equal(searchRequests.at(-1).searchParams.get('tab'), 'expenses');
  const selectMatch = treasuryPageEl.innerHTML.match(/<select[^>]*id="treasuryTypeFilter"[\s\S]*?<\/select>/);
  const expOptions = [...selectMatch[0].matchAll(/<option value="([^"]*)">/g)].map((m) => m[1]);
  assert.deepEqual(expOptions, ['', 'capital_deposit', 'owner_deduction', 'salfa', 'receipt_adjustment', 'expense', 'salary']);

  // Clear filters resets dates and pagination
  await emitClick('treasury-clear-filter');
  const cleared = searchRequests.at(-1);
  assert.equal(cleared.searchParams.get('from_date'), null);
  assert.equal(cleared.searchParams.get('to_date'), null);
  assert.equal(cleared.searchParams.get('offset'), '0');

  // Reset tab/effect/search cleanly for next test
  await emitInput('treasurySearch', '');
  await emitClick('treasury-search-submit');
  await emitChange('treasuryTypeFilter', '', 'treasury-type-filter');
  await emitClick('treasury-tab', { dataset: { tab: 'all' } });
});

test('4. Load More confirmation (Cancel = 0 requests, Confirm = 1 request), append without replacing or duplicating, summary unchanged, hide when exhausted', async () => {
  resetState();
  const batch1 = Array.from({ length: 100 }, (_, i) => makeEntry(i + 1));
  const batch2 = [makeEntry(100), ...Array.from({ length: 50 }, (_, i) => makeEntry(i + 101))]; // id 100 duplicated intentionally
  const initialSummary = makeSummary({ balance: 999900, total_in: 1200000 });

  searchHandler = (url) => {
    const off = Number(url.searchParams.get('offset') || 0);
    if (off === 0) return okSearch(batch1, { total: 150, offset: 0, has_more: true, summary: initialSummary });
    // Even if server sends a different summary on page 2, UI must keep page 1 summary unchanged
    return okSearch(batch2, { total: 150, offset: 100, has_more: false, summary: makeSummary({ balance: 111 }) });
  };

  await emitClick('treasury-search-submit');
  assert.equal(searchRequests.length, 1);
  assert.equal(elementsById.get('treasuryLoadMoreWrap').classList.contains('hidden'), false);
  const summaryAfterPage1 = elementsById.get('treasurySummaryCards').innerHTML;
  assert.ok(summaryAfterPage1.includes('9999.00'));

  // Open confirmation modal -> verify exact prompt text
  await emitClick('treasury-load-more');
  const modalHtml = elementsById.get('treasuryModalBody').innerHTML;
  assert.ok(modalHtml.includes('هل تريد تحميل 100 حركة إضافية؟'));

  // Cancel sends ZERO requests
  await emitClick('treasury-load-more-cancel', { inModal: true });
  assert.equal(searchRequests.length, 1, 'Cancel must send no request');

  // Open again and verify Confirm button disables + double-click sends exactly 1 request
  const pendingConfirm = [];
  const origHandler = searchHandler;
  searchHandler = (url) => {
    const off = Number(url.searchParams.get('offset') || 0);
    if (off === 100) return new Promise((resolve) => pendingConfirm.push(() => resolve(origHandler(url))));
    return origHandler(url);
  };
  await emitClick('treasury-load-more');
  const confirmBtn = { dataset: { action: 'treasury-load-more-confirm' }, disabled: false, textContent: 'تأكيد' };
  const fireConfirm = () => {
    for (const fn of docListeners.click) {
      fn({
        target: {
          closest(sel) {
            if (sel === '#treasuryModal') return elementsById.get('treasuryModal');
            if (sel === '[data-action="treasury-load-more-confirm"]') return confirmBtn;
            return null;
          },
        },
      });
    }
  };
  fireConfirm();
  assert.equal(confirmBtn.disabled, true, 'Confirm button must disable while loading');
  fireConfirm(); // double-click while in flight
  assert.equal(searchRequests.length, 2, 'Double-click Confirm must send exactly 1 request');
  pendingConfirm[0]();
  await drain();
  await drain();
  await drain();
  assert.equal(searchRequests[1].searchParams.get('offset'), '100');
  assert.equal(searchRequests[1].searchParams.get('limit'), '100');

  const tbodyHtml = elementsById.get('treasuryTableBody').innerHTML;
  const row100Matches = tbodyHtml.match(/data-entry-id="100"/g) || [];
  assert.equal(row100Matches.length, 1, 'Duplicate ID 100 must NOT appear twice');
  assert.ok(tbodyHtml.includes('data-entry-id="1"'), 'Earlier rows must NOT be replaced');
  assert.ok(tbodyHtml.includes('data-entry-id="150"'), 'New rows must be appended');
  assert.equal(elementsById.get('treasurySummaryCards').innerHTML, summaryAfterPage1, 'Summary must NOT change on Load More');
  assert.equal(elementsById.get('treasuryLoadMoreWrap').classList.contains('hidden'), true, 'Load More hides when has_more is false');
});

test('5. Failed Load More preserves existing rows and does not advance offset; failed new search preserves existing UI state', async () => {
  resetState();
  const batch1 = [makeEntry(1), makeEntry(2)];
  let failNext = false;

  searchHandler = (url) => {
    if (failNext) return jsonResp({ success: false, message: 'فشل مؤقت' }, 500);
    const off = Number(url.searchParams.get('offset') || 0);
    if (off === 0) return okSearch(batch1, { total: 200, offset: 0, has_more: true });
    return okSearch([makeEntry(3)], { total: 200, offset: 2, has_more: true });
  };

  await emitClick('treasury-search-submit');
  assert.ok(elementsById.get('treasuryTableBody').innerHTML.includes('data-entry-id="1"'));

  // Fail Load More
  failNext = true;
  await emitClick('treasury-load-more');
  await emitClick('treasury-load-more-confirm', { inModal: true });
  assert.ok(elementsById.get('treasuryTableBody').innerHTML.includes('data-entry-id="1"'));
  assert.ok(elementsById.get('treasuryTableBody').innerHTML.includes('data-entry-id="2"'));
  assert.ok(elementsById.get('treasurySearchStatus').textContent.includes('فشل مؤقت'));

  // Retry succeeds with SAME offset=2 (was NOT advanced on failure)
  failNext = false;
  await emitClick('treasury-load-more');
  await emitClick('treasury-load-more-confirm', { inModal: true });
  assert.equal(searchRequests.at(-1).searchParams.get('offset'), '2');
  assert.ok(elementsById.get('treasuryTableBody').innerHTML.includes('data-entry-id="3"'));

  // Fail new search -> existing displayed rows remain intact and error shown
  failNext = true;
  await emitClick('treasury-search-submit');
  assert.ok(elementsById.get('treasuryTableBody').innerHTML.includes('data-entry-id="3"'));
  assert.ok(elementsById.get('treasurySearchStatus').textContent.includes('فشل مؤقت'));
});

test('6. Stale response from earlier search cannot overwrite newer search', async () => {
  resetState();
  const pending = [];
  searchHandler = () => new Promise((resolve) => pending.push(resolve));

  await emitInput('treasurySearch', 'قديم');
  const firstPromise = emitClick('treasury-search-submit');
  await emitInput('treasurySearch', 'جديد');
  const secondPromise = emitClick('treasury-search-submit');

  assert.equal(pending.length, 2);
  // Resolve NEWER request first
  pending[1](okSearch([makeEntry(999, { client_name: 'نتيجة جديدة' })]));
  await secondPromise;
  // Resolve OLDER request later
  pending[0](okSearch([makeEntry(111, { client_name: 'نتيجة قديمة' })]));
  await firstPromise;

  const tbodyHtml = elementsById.get('treasuryTableBody').innerHTML;
  assert.ok(tbodyHtml.includes('نتيجة جديدة'));
  assert.ok(!tbodyHtml.includes('نتيجة قديمة'));
});

test('7. Edit/delete and sync events at non-zero offset reset to offset=0; failed mutation does not refresh', async () => {
  resetState();
  searchHandler = (url) => {
    const off = Number(url.searchParams.get('offset') || 0);
    if (off === 0) return okSearch([makeEntry(50)], { total: 150, offset: 0, has_more: true });
    return okSearch([makeEntry(51)], { total: 150, offset: off, has_more: false });
  };

  // Load initial batch then advance to non-zero offset via Load More
  await emitClick('treasury-search-submit');
  await emitClick('treasury-load-more');
  await emitClick('treasury-load-more-confirm', { inModal: true });
  assert.equal(searchRequests.at(-1).searchParams.get('offset'), '1');

  // Failed delete must NOT trigger a refresh or pretend data changed
  const beforeFailDelete = searchRequests.length;
  deleteHandler = () => jsonResp({ success: false, message: 'رفض الحذف' }, 500);
  await emitClick('treasury-delete', { dataset: { id: '50' } });
  assert.equal(searchRequests.length, beforeFailDelete, 'Failed delete must not trigger refresh');
  assert.ok(alerts.some((a) => a.includes('رفض الحذف')));

  // Successful delete resets to offset=0
  deleteHandler = null;
  await emitClick('treasury-delete', { dataset: { id: '50' } });
  assert.equal(searchRequests.at(-1).searchParams.get('offset'), '0');

  // Advance offset again, then verify edit save resets to offset=0 (and failed edit does not refresh)
  await emitClick('treasury-load-more');
  await emitClick('treasury-load-more-confirm', { inModal: true });
  assert.equal(searchRequests.at(-1).searchParams.get('offset'), '1');

  await emitClick('treasury-edit', { dataset: { id: '50' } });
  makeEl('tEditAmount', 'INPUT').value = '250';
  makeEl('tEditDate', 'INPUT').value = '2026-10-15';
  makeEl('tEditNote', 'INPUT').value = 'تعديل';
  const beforeFailEdit = searchRequests.length;
  editHandler = () => jsonResp({ success: false, message: 'رفض التعديل' }, 500);
  await emitClick('treasury-save-edit', { inModal: true });
  assert.equal(searchRequests.length, beforeFailEdit, 'Failed edit must not refresh');

  editHandler = null;
  await emitClick('treasury-save-edit', { inModal: true });
  assert.equal(searchRequests.at(-1).searchParams.get('offset'), '0');

  // External sync events (treasury:changed & receipts:changed) reset to offset=0
  treasuryPageEl.classList.remove('hidden');
  for (const evName of ['treasury:changed', 'receipts:changed']) {
    await emitClick('treasury-load-more');
    await emitClick('treasury-load-more-confirm', { inModal: true });
    assert.equal(searchRequests.at(-1).searchParams.get('offset'), '1');
    window.dispatchEvent(new CustomEvent(evName, { detail: { passive: true } }));
    await drain();
    await drain();
    assert.equal(searchRequests.at(-1).searchParams.get('offset'), '0', `${evName} must reset offset to 0`);
  }
});

test('8. Print sends applied query (not unsubmitted draft); handles 0 rows, HTTP 500, and >5,000 rows without partial print', async () => {
  resetState();
  searchHandler = (url) => {
    if (url.searchParams.get('for_print') === '1') {
      return okSearch(
        [makeEntry(1, { client_name: 'صف طباعة 1' }), makeEntry(200, { client_name: 'صف طباعة 200' })],
        { total: 200, offset: 0, limit: 5000, has_more: false, extraMeta: { print_limit: 5000, exceeds_print_limit: false } }
      );
    }
    return okSearch([makeEntry(1, { client_name: 'صف شاشة' })], { total: 200, offset: 0, has_more: true });
  };

  await emitInput('treasurySearch', 'مرسل');
  await emitClick('treasury-search-submit');
  // Type unsubmitted draft AFTER submitting
  await emitInput('treasurySearch', 'مسودة لا تطبع');
  await emitClick('treasury-print-tab');
  const printUrl = searchRequests.at(-1);
  assert.equal(printUrl.searchParams.get('for_print'), '1');
  assert.equal(printUrl.searchParams.get('q'), 'مرسل', 'Print must use submitted query, NOT draft');
  assert.equal(printedDocuments.length, 1);
  assert.ok(printedDocuments[0].includes('صف طباعة 200'), 'Print must include rows beyond first screen batch');
  assert.ok(!printedDocuments[0].includes('رصيد الخزنة'), 'Printed output must exclude رصيد الخزنة');

  // 0 rows -> no print, alert shown
  printedDocuments.length = 0;
  alerts.length = 0;
  searchHandler = () => okSearch([], { total: 0, offset: 0, limit: 5000, has_more: false, extraMeta: { print_limit: 5000, exceeds_print_limit: false } });
  await emitClick('treasury-print-tab');
  assert.equal(printedDocuments.length, 0);
  assert.ok(alerts.some((a) => a.includes('لا توجد حركات للطباعة')));

  // HTTP 500 -> no print, alert shown
  printedDocuments.length = 0;
  alerts.length = 0;
  searchHandler = () => jsonResp({ success: false, message: 'خطأ طباعة' }, 500);
  await emitClick('treasury-print-tab');
  assert.equal(printedDocuments.length, 0);
  assert.ok(alerts.some((a) => a.includes('خطأ طباعة')));

  // >5,000 rows rejected with clear message and NO partial print
  printedDocuments.length = 0;
  alerts.length = 0;
  searchHandler = () => okSearch([], {
    total: 5001,
    offset: 0,
    limit: 5000,
    has_more: false,
    extraMeta: { print_limit: 5000, exceeds_print_limit: true },
  });
  await emitClick('treasury-print-tab');
  assert.equal(printedDocuments.length, 0, 'Must NOT print a partial report over 5,000 rows');
  assert.ok(alerts.some((a) => a.includes('5001') && a.includes('5000')));
});

test('9. F1 & F3 — Superseded Load More confirmation closes immediately, cannot fire for new query, and stale Load More does not disable new pagination', async () => {
  resetState();
  searchHandler = () => okSearch([makeEntry(1, { client_name: 'قديم' })], { total: 200, offset: 0, has_more: true });
  await emitClick('treasury-search-submit');

  // F1: open confirmation modal, then supersede with a new search -> modal closes immediately & stale confirm sends 0 requests
  await emitClick('treasury-load-more');
  assert.equal(elementsById.get('treasuryModal').classList.contains('hidden'), false);
  const beforeSupersede = searchRequests.length;
  await emitInput('treasurySearch', 'بحث جديد');
  await emitClick('treasury-search-submit');
  assert.equal(elementsById.get('treasuryModal').classList.contains('hidden'), true, 'Stale Load More modal must close on new search');
  assert.equal(searchRequests.length, beforeSupersede + 1);
  await emitClick('treasury-load-more-confirm', { inModal: true });
  assert.equal(searchRequests.length, beforeSupersede + 1, 'Obsolete confirmation must send ZERO requests');

  // F3: start Load More (slow), start new search (fast, completes first) -> new search Load More button stays ENABLED
  const pending = [];
  searchHandler = (url) => {
    const off = Number(url.searchParams.get('offset') || 0);
    if (off === 1) return new Promise((resolve) => pending.push(resolve));
    return okSearch([makeEntry(200, { client_name: 'جديد' })], { total: 300, offset: 0, has_more: true });
  };
  await emitClick('treasury-load-more');
  const loadMorePromise = emitClick('treasury-load-more-confirm', { inModal: true });
  assert.equal(pending.length, 1);

  await emitClick('treasury-tab', { dataset: { tab: 'payouts' } });
  assert.equal(elementsById.get('treasuryModal').classList.contains('hidden'), true, 'Modal closes when tab supersedes in-flight Load More');
  assert.equal(elementsById.get('treasuryLoadMoreBtn').disabled, false, 'Stale Load More must NOT disable new search Load More button');

  // Resolve stale Load More later -> must NOT mutate new search rows or UI
  pending[0](okSearch([makeEntry(999, { client_name: 'صف قديم متأخر' })], { total: 200, offset: 1, has_more: false }));
  await loadMorePromise;
  const tbodyHtml = elementsById.get('treasuryTableBody').innerHTML;
  assert.ok(tbodyHtml.includes('جديد'));
  assert.ok(!tbodyHtml.includes('صف قديم متأخر'));
  assert.equal(elementsById.get('treasuryLoadMoreWrap').classList.contains('hidden'), false, 'Stale Load More must NOT hide new search Load More');
});

test('10. F2 — Failed tab, effect, or date refresh reverts controls and Load More stays bound to the previous applied query', async () => {
  resetState();
  searchHandler = () => okSearch([makeEntry(1, { client_name: 'صف الكل' })], { total: 200, offset: 0, has_more: true });

  await emitInput('treasurySearch', '');
  await emitClick('treasury-search-submit');
  await emitChange('treasuryTypeFilter', '', 'treasury-type-filter');
  await emitClick('treasury-tab', { dataset: { tab: 'all' } });
  await emitClick('treasury-clear-filter');
  assert.equal(searchRequests.at(-1).searchParams.get('tab'), 'all');

  // Fail tab switch -> payouts, effect change -> expense, and date apply -> 2026-11-01..2026-11-30
  searchHandler = () => jsonResp({ success: false, message: 'فشل التحديث' }, 500);

  await emitClick('treasury-tab', { dataset: { tab: 'payouts' } });
  assert.ok(elementsById.get('treasurySearchStatus').textContent.includes('فشل التحديث'));
  assert.ok(elementsById.get('treasuryTableBody').innerHTML.includes('صف الكل'));

  await emitChange('treasuryTypeFilter', 'expense', 'treasury-type-filter');
  assert.equal(elementsById.get('treasuryTypeFilter').value, '', 'Failed effect filter must revert dropdown to applied query');

  elementsById.get('treasuryFrom').value = '2026-11-01';
  elementsById.get('treasuryTo').value = '2026-11-30';
  await emitClick('treasury-apply-filter');
  assert.equal(elementsById.get('treasuryFrom').value, '', 'Failed date filter must revert inputs to applied query');
  assert.equal(elementsById.get('treasuryTo').value, '');

  // Load More now MUST request the previously applied query (tab=all, no effect, no dates), NOT the failed ones!
  searchHandler = (url) => okSearch([makeEntry(2, { client_name: 'تكملة الكل' })], { total: 200, offset: Number(url.searchParams.get('offset') || 0), has_more: false });
  await emitClick('treasury-load-more');
  await emitClick('treasury-load-more-confirm', { inModal: true });
  const lmReq = searchRequests.at(-1);
  assert.equal(lmReq.searchParams.get('tab'), 'all', 'Load More must stay on applied tab=all');
  assert.equal(lmReq.searchParams.get('effect'), null, 'Load More must NOT send failed effect=expense');
  assert.equal(lmReq.searchParams.get('from_date'), null, 'Load More must NOT send failed from_date');
  assert.equal(lmReq.searchParams.get('offset'), '1');
});

test('11. Clear text search button (مسح البحث) clears q only, preserves filters, skips no-op, handles empty input with applied q, and prevents duplicate requests', async () => {
  resetState();

  // Button renders immediately beside Search button with exact Arabic label
  const html = treasuryPageEl.innerHTML;
  const searchBtnIdx = html.indexOf('data-action="treasury-search-submit"');
  const clearBtnIdx = html.indexOf('data-action="treasury-search-clear"');
  const typeFilterIdx = html.indexOf('id="treasuryTypeFilter"');
  assert.ok(searchBtnIdx !== -1 && clearBtnIdx > searchBtnIdx && clearBtnIdx < typeFilterIdx, 'Clear button must sit beside Search button before type filter');
  assert.ok(html.includes('>مسح البحث</button>'), 'Clear button must show Arabic label مسح البحث');

  // Establish clean baseline (tab=all, no q, no effect, no dates)
  searchHandler = () => okSearch([makeEntry(1, { client_name: 'أساسي' })], { total: 1, offset: 0, has_more: false });
  await emitInput('treasurySearch', '');
  await emitClick('treasury-search-submit');
  searchRequests.length = 0;

  // No-op: input empty AND no applied q -> ZERO requests
  await emitClick('treasury-search-clear');
  assert.equal(searchRequests.length, 0, 'Clicking Clear with no draft and no applied q must send ZERO requests');

  // Whitespace-only draft with no applied q -> clears input, ZERO requests
  await emitInput('treasurySearch', '   ');
  await emitClick('treasury-search-clear');
  assert.equal(elementsById.get('treasurySearch').value, '');
  assert.equal(searchRequests.length, 0, 'Clearing whitespace-only draft with no applied q must send ZERO requests');

  // Unapplied non-empty draft with no applied q -> clears input & draft locally, ZERO requests, existing state untouched
  const rowsBeforeDraftClear = elementsById.get('treasuryTableBody').innerHTML;
  const summaryBeforeDraftClear = elementsById.get('treasurySummaryCards').innerHTML;
  await emitInput('treasurySearch', 'مسودة غير مرسلة');
  await emitClick('treasury-search-clear');
  assert.equal(elementsById.get('treasurySearch').value, '', 'Clear must empty the unapplied draft input');
  assert.equal(searchRequests.length, 0, 'Clearing an unapplied draft with no applied q must send ZERO requests');
  assert.equal(elementsById.get('treasuryTableBody').innerHTML, rowsBeforeDraftClear, 'Displayed rows must stay unchanged');
  assert.equal(elementsById.get('treasurySummaryCards').innerHTML, summaryBeforeDraftClear, 'Summary must stay unchanged');

  // Unapplied draft with no applied q AND non-zero offset + active non-text filters -> preserves offset & filters without request
  searchHandler = (url) => {
    const off = Number(url.searchParams.get('offset') || 0);
    return okSearch([makeEntry(off + 5, { client_name: 'مصفى' })], { total: 150, offset: off, has_more: off < 2, summary: makeSummary({ balance: 77000 }) });
  };
  await emitClick('treasury-tab', { dataset: { tab: 'payouts' } });
  await emitChange('treasuryTypeFilter', 'salfa', 'treasury-type-filter');
  elementsById.get('treasuryFrom').value = '2026-10-01';
  elementsById.get('treasuryTo').value = '2026-10-31';
  await emitClick('treasury-apply-filter');
  await emitClick('treasury-load-more');
  await emitClick('treasury-load-more-confirm', { inModal: true });
  assert.equal(searchRequests.at(-1).searchParams.get('offset'), '1');
  const beforeFilteredDraftClear = searchRequests.length;
  const rowsBeforeFilteredDraftClear = elementsById.get('treasuryTableBody').innerHTML;
  const summaryBeforeFilteredDraftClear = elementsById.get('treasurySummaryCards').innerHTML;
  await emitInput('treasurySearch', 'مسودة لم ترسل');
  await emitClick('treasury-search-clear');
  assert.equal(elementsById.get('treasurySearch').value, '');
  assert.equal(searchRequests.length, beforeFilteredDraftClear, 'Must not send HTTP request when only unapplied draft exists');
  assert.equal(elementsById.get('treasuryTableBody').innerHTML, rowsBeforeFilteredDraftClear);
  assert.equal(elementsById.get('treasurySummaryCards').innerHTML, summaryBeforeFilteredDraftClear);
  // Confirm offset stayed at 2 (not reset to 0) and draft was cleared (subsequent submit sends no q)
  await emitClick('treasury-load-more');
  await emitClick('treasury-load-more-confirm', { inModal: true });
  assert.equal(searchRequests.at(-1).searchParams.get('offset'), '2', 'Clearing unapplied draft must leave pagination offset untouched');
  await emitClick('treasury-search-submit');
  assert.equal(searchRequests.at(-1).searchParams.get('q'), null, 'STATE.draftSearch must be cleared so subsequent submit sends empty q');
  assert.equal(searchRequests.at(-1).searchParams.get('tab'), 'payouts');
  assert.equal(searchRequests.at(-1).searchParams.get('effect'), 'salfa');
  assert.equal(searchRequests.at(-1).searchParams.get('from_date'), '2026-10-01');
  assert.equal(searchRequests.at(-1).searchParams.get('to_date'), '2026-10-31');

  // Apply tab=payouts, effect=salfa, date range, and text query "أحمد", then advance to non-zero offset
  searchHandler = (url) => {
    const q = url.searchParams.get('q') || '';
    const off = Number(url.searchParams.get('offset') || 0);
    if (q === 'أحمد') {
      return okSearch(
        [makeEntry(off === 0 ? 10 : 11, { client_name: 'أحمد' })],
        { total: 150, offset: off, has_more: off === 0, summary: makeSummary({ balance: 50000 }) }
      );
    }
    return okSearch(
      [makeEntry(20, { client_name: 'بدون نص' })],
      { total: 220, offset: 0, has_more: true, summary: makeSummary({ balance: 880000 }) }
    );
  };
  await emitClick('treasury-tab', { dataset: { tab: 'payouts' } });
  await emitChange('treasuryTypeFilter', 'salfa', 'treasury-type-filter');
  elementsById.get('treasuryFrom').value = '2026-10-01';
  elementsById.get('treasuryTo').value = '2026-10-31';
  await emitClick('treasury-apply-filter');
  await emitInput('treasurySearch', 'أحمد');
  await emitClick('treasury-search-submit');
  await emitClick('treasury-load-more');
  await emitClick('treasury-load-more-confirm', { inModal: true });
  assert.equal(searchRequests.at(-1).searchParams.get('offset'), '1');
  assert.equal(searchRequests.at(-1).searchParams.get('q'), 'أحمد');

  // Clear removes q, resets offset=0, preserves tab/effect/dates, updates rows/summary/pagination
  const beforeClear = searchRequests.length;
  await emitClick('treasury-search-clear');
  assert.equal(searchRequests.length, beforeClear + 1);
  const clearReq = searchRequests.at(-1);
  assert.equal(elementsById.get('treasurySearch').value, '');
  assert.equal(clearReq.searchParams.get('q'), null, 'Clear must remove q param');
  assert.equal(clearReq.searchParams.get('offset'), '0', 'Clear must reset offset to 0');
  assert.equal(clearReq.searchParams.get('limit'), '100', 'Clear must request first 100 rows');
  assert.equal(clearReq.searchParams.get('tab'), 'payouts', 'Clear must preserve active tab');
  assert.equal(clearReq.searchParams.get('effect'), 'salfa', 'Clear must preserve selected effect');
  assert.equal(clearReq.searchParams.get('from_date'), '2026-10-01', 'Clear must preserve from_date');
  assert.equal(clearReq.searchParams.get('to_date'), '2026-10-31', 'Clear must preserve to_date');
  assert.ok(elementsById.get('treasuryTableBody').innerHTML.includes('بدون نص'));
  assert.ok(elementsById.get('treasurySummaryCards').innerHTML.includes('8800.00'), 'Summary must update from cleared response');
  assert.equal(elementsById.get('treasuryLoadMoreWrap').classList.contains('hidden'), false, 'Pagination must update from cleared response');

  // Apply q="محمود" then manually empty input (without submitting) -> Clear MUST still remove applied q and refresh!
  await emitInput('treasurySearch', 'محمود');
  await emitClick('treasury-search-submit');
  await emitInput('treasurySearch', '');
  const beforeEmptyClear = searchRequests.length;
  await emitClick('treasury-search-clear');
  assert.equal(searchRequests.length, beforeEmptyClear + 1, 'Clear must refresh when input is empty but applied q is non-empty');
  assert.equal(searchRequests.at(-1).searchParams.get('q'), null);
  assert.equal(searchRequests.at(-1).searchParams.get('offset'), '0');
  assert.equal(searchRequests.at(-1).searchParams.get('tab'), 'payouts');
  assert.equal(searchRequests.at(-1).searchParams.get('effect'), 'salfa');

  // Rapid repeated clicks while clear is in flight -> disable button and send ONLY 1 request
  await emitInput('treasurySearch', 'مكرر');
  await emitClick('treasury-search-submit');
  const pendingClear = [];
  searchHandler = () => new Promise((resolve) => pendingClear.push(resolve));
  const beforeDup = searchRequests.length;
  const clearBtn = { dataset: { action: 'treasury-search-clear' }, disabled: false, textContent: 'مسح البحث' };
  const fireClear = () => {
    for (const fn of docListeners.click) {
      fn({
        target: {
          closest(sel) {
            if (sel === '#treasuryPage') return treasuryPageEl;
            if (sel === '[data-action="treasury-search-clear"]') return clearBtn;
            return null;
          },
        },
      });
    }
  };
  fireClear();
  assert.equal(clearBtn.disabled, true, 'Clear button must disable while clearing');
  fireClear(); // duplicate click while in flight
  assert.equal(searchRequests.length, beforeDup + 1, 'Repeated clicks must send only 1 concurrent clear request');
  pendingClear[0](okSearch([makeEntry(30, { client_name: 'تم المسح' })], { total: 1, offset: 0, has_more: false }));
  await drain();
  await drain();
  assert.equal(clearBtn.disabled, false, 'Clear button must re-enable after completion');
  assert.ok(elementsById.get('treasuryTableBody').innerHTML.includes('تم المسح'));

  // Failed clear keeps previous applied q intact and allows retry
  await emitInput('treasurySearch', 'باق');
  searchHandler = () => okSearch([makeEntry(40, { client_name: 'باق' })], { total: 200, offset: 0, has_more: true });
  await emitClick('treasury-search-submit');
  searchHandler = () => jsonResp({ success: false, message: 'فشل مؤقت' }, 500);
  await emitClick('treasury-search-clear');
  assert.ok(elementsById.get('treasuryTableBody').innerHTML.includes('باق'));
  assert.equal(elementsById.get('treasurySearch').value, '');
  searchHandler = (url) => okSearch([makeEntry(41)], { total: 200, offset: Number(url.searchParams.get('offset') || 0), has_more: false });
  await emitClick('treasury-load-more');
  await emitClick('treasury-load-more-confirm', { inModal: true });
  assert.equal(searchRequests.at(-1).searchParams.get('q'), 'باق', 'After failed clear, Load More must stay on applied q');
});
