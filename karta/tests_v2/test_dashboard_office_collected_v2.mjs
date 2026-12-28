/**
 * test_dashboard_office_collected_v2.mjs
 *
 * End-to-end Dashboard rendering tests for "إجمالي المحصل من المكاتب" and
 * Phase 2 Net Profit (`office collections - (card payouts + expenses and salaries)`)
 * via `initDashboardPage()` in `karta/dashboard.js`.
 *
 * Source of truth:
 *   - Period-scoped summary cards come exclusively from `GET /api/stats/dashboard-summary.php`
 *     (`DashboardStatsRepository::getOfficeCollectionsCents()`, etc.).
 *   - Net Profit is computed in integer cents inside `dashboard.js` from those three
 *     server-returned period values.
 *   - Raw `/receipts` and `/treasury` payloads are NOT used for these cards.
 *
 * Repository SQL & write-time office/disbursement edge cases are tested in
 * `test_dashboard_stats_v2.mjs`, `test_dashboard_stats_v2.php`, and
 * `test_receipt_row_disbursement_edit_guard_v2.php`.
 */

import test from 'node:test';
import assert from 'node:assert/strict';

// Minimal DOM & browser globals before importing Dashboard modules
const elementsById = new Map();
function makeElement(id = '', tagName = 'DIV') {
  const el = {
    id,
    tagName,
    innerHTML: '',
    textContent: '',
    value: '',
    disabled: false,
    dataset: {},
    style: {},
    classList: {
      _set: new Set(),
      add(...cls) { cls.forEach((c) => this._set.add(c)); },
      remove(...cls) { cls.forEach((c) => this._set.delete(c)); },
      toggle(c, force) {
        if (force === undefined) {
          if (this._set.has(c)) { this._set.delete(c); return false; }
          this._set.add(c); return true;
        }
        if (force) this._set.add(c); else this._set.delete(c);
        return !!force;
      },
      contains(c) { return this._set.has(c); },
    },
    addEventListener() {},
    removeEventListener() {},
    appendChild() {},
    closest() { return null; },
    querySelector() { return makeElement(); },
    querySelectorAll() { return []; },
  };
  return el;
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
  'btnRangeDay',
  'btnRangeWeek',
  'btnRangeMonth',
  'btnRangeAll',
  'dashCapitalModal',
].forEach(registerId);

globalThis.window = {
  SERVER_MODE_READY: true,
  location: { pathname: '/karta/index.html', origin: 'http://localhost' },
  addEventListener() {},
  removeEventListener() {},
  dispatchEvent() {},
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
  getElementById(id) {
    return elementsById.get(id) || null;
  },
  createElement(tag) {
    return makeElement('', String(tag || 'div').toUpperCase());
  },
  addEventListener() {},
  removeEventListener() {},
  querySelectorAll() { return []; },
};

const { activateServerMode } = await import('../services/apiConfig.js');
activateServerMode();

const { initDashboardPage } = await import('../dashboard.js');
const { AuthModule } = await import('../auth.js');

function installMockFetch(summaryProvider) {
  const requestedUrls = [];
  globalThis.fetch = async (url) => {
    const u = String(url);
    requestedUrls.push(u);
    let payload = { ok: true, success: true, data: [] };
    if (u.includes('/auth/login.php')) {
      payload = { ok: true, success: true, data: { username: 'admin' } };
    } else if (u.includes('/stats/dashboard-summary.php')) {
      payload = {
        ok: true,
        success: true,
        data: summaryProvider(u),
        meta: { from_date: null, to_date: null, unit: 'cents', scope: 'all' },
      };
    } else if (u.includes('/receipts') || u.includes('/treasury') || u.includes('/offices')) {
      throw new Error(`Dashboard must not fetch raw legacy endpoint: ${u}`);
    }
    return {
      ok: true,
      status: 200,
      json: async () => payload,
      text: async () => JSON.stringify(payload),
    };
  };
  return requestedUrls;
}

function parseStatCards(html) {
  const cards = new Map();
  const cardBlocks = [...html.matchAll(/<div class="dashboard-stat-card ([^"]+)">([\s\S]*?)<\/div>\s*<p class="dashboard-stat-desc">([\s\S]*?)<\/p>\s*<\/div>/g)];
  assert.ok(cardBlocks.length > 0, 'Dashboard stats grid must render stat cards');
  for (const match of cardBlocks) {
    const [, variant, inner, rawDesc] = match;
    const titleMatch = inner.match(/<p class="dashboard-stat-title">([\s\S]*?)<\/p>/);
    const valueMatch = inner.match(/<p class="dashboard-stat-value">([\s\S]*?)<\/p>/);
    assert.ok(titleMatch && valueMatch, 'Each stat card must contain a title and value');
    const title = titleMatch[1].replace(/<[^>]*>/g, '').trim();
    const valueText = valueMatch[1].replace(/<[^>]*>/g, '').replace(/\s+/g, ' ').trim();
    const desc = rawDesc.replace(/<[^>]*>/g, '').replace(/\s+/g, ' ').trim();
    assert.ok(!cards.has(title), `Duplicate dashboard stat card title: ${title}`);
    cards.set(title, { valueText, desc, variant: variant.trim() });
  }
  return cards;
}

test('1. End-to-end Dashboard rendering displays server-backed Office Collections and Phase 2 Net Profit', async () => {
  const requestedUrls = installMockFetch(() => ({
    total_card_payouts_cents: 150000,    // 1500.00 EGP
    office_collections_cents: 260000,    // 2600.00 EGP
    expenses_and_salaries_cents: 4000,   // 40.00 EGP
    pending_amounts_cents: 0,
  }));

  await AuthModule.login('admin', 'admin');
  await initDashboardPage();

  assert.ok(
    requestedUrls.some((u) => u.includes('/stats/dashboard-summary.php')),
    'Dashboard must load metrics from /stats/dashboard-summary.php'
  );

  const cards = parseStatCards(elementsById.get('dashboardStatsGrid').innerHTML);
  assert.equal(cards.get('إجمالي المحصل من المكاتب')?.valueText, '2600.00 ج.م');
  assert.equal(cards.get('إجمالي صرف الكارتات')?.valueText, '1500.00 ج.م');
  assert.equal(cards.get('المصروفات والمرتبات')?.valueText, '40.00 ج.م');

  // Phase 2 Net Profit formula: 2600.00 - (1500.00 + 40.00) = 1060.00 EGP
  const profitCard = cards.get('صافي الربح');
  assert.equal(profitCard?.valueText, '1060.00 ج.م');
  assert.equal(profitCard?.variant, 'dashboard-stat-emerald');
  assert.ok(
    profitCard?.desc.includes('المحصل من المكاتب')
      && profitCard?.desc.includes('صرف الكارتات')
      && profitCard?.desc.includes('المصروفات والمرتبات'),
    'Net Profit card must describe the current formula'
  );
});

test('2. Reversal and re-disbursement updates from dashboard-summary.php recalculate Office Collections and Net Profit cleanly', async () => {
  let stage = 'reversed';
  installMockFetch(() => {
    if (stage === 'reversed') {
      return {
        total_card_payouts_cents: 50000,     // 500.00 EGP
        office_collections_cents: 0,         // reversed movement excluded by backend
        expenses_and_salaries_cents: 10000,  // 100.00 EGP
        pending_amounts_cents: 0,
      };
    }
    return {
      total_card_payouts_cents: 50000,       // 500.00 EGP
      office_collections_cents: 250000,      // re-disbursed once (2500.00 EGP)
      expenses_and_salaries_cents: 10000,    // 100.00 EGP
      pending_amounts_cents: 0,
    };
  });

  await AuthModule.login('admin', 'admin');
  await initDashboardPage();

  let cards = parseStatCards(elementsById.get('dashboardStatsGrid').innerHTML);
  assert.equal(cards.get('إجمالي صرف الكارتات')?.valueText, '500.00 ج.م');
  assert.equal(cards.get('المصروفات والمرتبات')?.valueText, '100.00 ج.م');
  assert.equal(cards.get('إجمالي المحصل من المكاتب')?.valueText, '0.00 ج.م');
  // 0.00 - (500.00 + 100.00) = -600.00
  assert.equal(cards.get('صافي الربح')?.valueText, '-600.00 ج.م');
  assert.equal(cards.get('صافي الربح')?.variant, 'dashboard-stat-rose');

  stage = 'redisbursed';
  await initDashboardPage();

  cards = parseStatCards(elementsById.get('dashboardStatsGrid').innerHTML);
  assert.equal(cards.get('إجمالي صرف الكارتات')?.valueText, '500.00 ج.م');
  assert.equal(cards.get('المصروفات والمرتبات')?.valueText, '100.00 ج.م');
  assert.equal(cards.get('إجمالي المحصل من المكاتب')?.valueText, '2500.00 ج.م');
  // 2500.00 - (500.00 + 100.00) = 1900.00
  assert.equal(cards.get('صافي الربح')?.valueText, '1900.00 ج.م');
  assert.equal(cards.get('صافي الربح')?.variant, 'dashboard-stat-emerald');
});
