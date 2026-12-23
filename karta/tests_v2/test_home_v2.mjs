import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import test from 'node:test';
import { setImmediate as drain } from 'node:timers/promises';
import { AuthModule } from '../auth.js';
import { ClientRepository } from '../services/clientRepository.js';
import { OfficeRepository } from '../services/officeRepository.js';
import { ReceiptRepository } from '../services/receiptRepository.js';
import { SyncService } from '../services/syncService.js';

const welcome = 'مرحباً بك في نظام Karta';

for (const username of [null, 'fixture']) {
  test(`Home ${username ? 'with' : 'without'} a cached username renders and navigates without cards or data reads`, async t => {
    const home = { innerHTML: '' }, clicks = [];
    globalThis.document = { getElementById: id => id === 'homePage' ? home : null,
      addEventListener(type, listener) { if (type === 'click') clicks.push(listener); } };
    globalThis.window = { showPage: t.mock.fn() };
    const fetch = t.mock.method(globalThis, 'fetch', async () => Response.json({
      success: true, data: { logged_in: !!username, username },
    }));
    assert.equal((await AuthModule.checkSession())?.username ?? null, username);
    fetch.mock.mockImplementation(async () => Response.json({ success: false }, { status: 503 }));
    fetch.mock.resetCalls(); // only count activity attributable to Home
    const offline = async () => { throw new Error('Data service unavailable'); };
    const reads = [fetch,
      t.mock.method(ClientRepository, 'getAllOwners', offline),
      t.mock.method(OfficeRepository, 'getAll', offline),
      t.mock.method(ReceiptRepository, 'getAll', offline),
    ];
    // A separate Home instance for this document (the integration test boots its own).
    const { initHomePage } = await import(`../home.js?standalone=${username ?? 'anonymous'}`);
    initHomePage();
    initHomePage();
    const html = home.innerHTML;
    for (const text of [welcome, 'نظام شامل لإدارة الكارتات وأصحاب المركبات والمكاتب', 'مميزات النظام',
      'إدارة شاملة لأصحاب المركبات والمكاتب', 'نموذج صرف احترافي مع حسابات تلقائية', 'تتبع المديونيات والمدفوعات',
      'طباعة احترافية لجميع التقارير', 'حفظ تلقائي للبيانات', 'متوافق مع جميع الأجهزة', 'البدء السريع',
      'أضف أصحاب المركبات', 'أضف المكاتب', 'أنشئ نماذج الصرف']) {
      assert.ok(html.includes(text), text);
    }
    // Owner/office words still belong in the intro and links; check standalone card labels.
    assert.doesNotMatch(html, />\s*(أصحاب المركبات|المكاتب|إجمالي الكارتات|قيد الانتظار)\s*</);
    assert.doesNotMatch(html, /grid-template-columns:\s*repeat\(4,/);
    const pages = [...html.matchAll(/<div\b[^>]*\bdata-action="home-navigate"[^>]*>/g)]
      .map(([tag]) => tag.match(/\bdata-page="([^"]+)"/)?.[1]);
    assert.deepEqual(pages, ['ownersPage', 'officesPage', 'receipt']);
    assert.equal(clicks.length, 1, 're-entry must not double-bind navigation');
    for (const page of pages) {
      clicks[0]({ target: { closest: s => s === '[data-action="home-navigate"]' ? { dataset: { page } } : null } });
    }
    assert.deepEqual(window.showPage.mock.calls.map(c => c.arguments), pages.map(page => [page]));
    await drain();
    for (const read of reads) assert.equal(read.mock.callCount(), 0);
  });
}

test('Home boot leaves All Forms cold until entry; hidden changes refresh once on return', async t => {
  const { bootApp, change, listPath, receipt } = await import('./fixtures/all_forms_boot.mjs');
  const { nodes, storage, reads, requests } = await bootApp(t);
  const forms = nodes.allReceiptsPage;
  const changeTypes = ['receipts:changed', 'offices:changed', 'treasury:changed'];
  const editorLists = requests().filter(path => /\/entities\/(vehicleOwners|offices|drivers|receipts)\//.test(path));
  assert.deepEqual(editorLists, ['/api/entities/vehicleOwners/list.php', '/api/entities/offices/list.php?username=fixture',
    '/api/entities/drivers/list.php?by_username=fixture']);
  assert.equal(requests().filter(path => path.startsWith('/api/entities/treasury/search.php')).length, 0,
    'Home boot must send ZERO Treasury search requests');
  assert.equal(nodes.treasuryPage.innerHTML, '',
    'Treasury shell must not render before Treasury is activated');
  assert.equal(SyncService.isRunning(), true, 'boot completed without releasing any receipt response');
  assert.equal(storage.get('karta_v2_last_page'), 'homePage');
  assert.equal(nodes.homePage.classList.contains('hidden'), false);
  assert.ok(nodes.homePage.innerHTML.includes(welcome));
  assert.equal(forms.classList.contains('hidden'), true);
  assert.equal(forms.dataset.initialized, undefined);
  assert.equal(reads.length, 0);

  for (const type of changeTypes) change(type, true);
  t.mock.timers.tick(4000); // the editor's delayed number lookup and a normal sync tick still run
  await drain();
  assert.ok(requests().includes('/api/financial/receipt-peek.php'));
  assert.equal(forms.dataset.initialized, undefined, 'events must not mount a cold page');
  assert.equal(forms.innerHTML, '');
  assert.equal(nodes.treasuryPage.innerHTML, '', 'events must not mount cold Treasury page');
  assert.equal(requests().filter(path => path.startsWith('/api/entities/treasury/search.php')).length, 0,
    'hidden events must not trigger Treasury search before Treasury is opened');
  assert.equal(reads.length, 0);

  const binds = t.mock.method(forms, 'addEventListener');
  const windowBinds = t.mock.method(window, 'addEventListener');
  const entry = window.showPage('allReceipts');
  let repeatDone = false;
  const repeat = window.showPage('allReceiptsPage').then(() => { repeatDone = true; });
  await drain();
  assert.equal(repeatDone, false, 'both entries await the first read');
  assert.equal(forms.classList.contains('hidden'), false);
  assert.equal(forms.dataset.initialized, '1');
  assert.deepEqual(reads.map(r => r.path), [listPath], 'one unbounded first read, not one per event or click');
  assert.equal(reads[0].passive, false);
  reads[0].reply([receipt(17)]);
  await Promise.all([entry, repeat]);
  assert.match(nodes.receiptsList.innerHTML, /data-kind="receipt" data-id="17"/);

  const before = requests().length;
  await window.showPage('homePage');
  assert.equal(nodes.homePage.classList.contains('hidden'), false);
  await window.showPage('allReceipts');
  await drain();
  assert.deepEqual(requests().slice(before), [], 'clean re-entry is read-free');
  await window.showPage('treasuryPage');
  await drain();
  assert.equal(nodes.treasuryPage.classList.contains('hidden'), false);
  assert.equal(nodes.homePage.classList.contains('hidden'), true);
  assert.ok(nodes.treasuryPage.innerHTML.includes('treasuryTableBody'), 'Treasury shell renders upon activation');
  assert.equal(requests().slice(before).length, 1,
    'Treasury loads once via search.php on first activation');
  assert.ok(requests().slice(before)[0].startsWith('/api/entities/treasury/search.php?'),
    'Treasury page must use the dedicated search endpoint');

  // Repeated navigation to Treasury without intervening changes must NOT send duplicate requests
  await window.showPage('treasuryPage');
  await drain();
  assert.equal(requests().slice(before).length, 1, 'repeated Treasury navigation sends no duplicate initial request');
  await window.showPage('homePage');
  await window.showPage('treasuryPage');
  await drain();
  assert.equal(requests().slice(before).length, 1, 'clean re-entry to Treasury sends no duplicate request');

  // A hidden treasury:changed event marks Treasury dirty so the next visit refreshes once
  await window.showPage('homePage');
  change('treasury:changed', true);
  await drain();
  assert.equal(requests().slice(before).length, 1, 'hidden Treasury does not refresh immediately');
  await window.showPage('treasuryPage');
  await drain();
  assert.equal(requests().slice(before).length, 2, 'returning to Treasury after a hidden change refreshes once');

  // Distinct turns, not just a synchronous event burst. Other pages are free to refresh.
  for (const type of changeTypes) {
    change(type, type !== 'offices:changed');
    await drain();
    assert.equal(reads.length, 1, type);
  }
  const reopen = window.showPage('allReceipts');
  await drain();
  assert.deepEqual(reads.map(r => r.path), [listPath, listPath]);
  assert.equal(reads[1].passive, false, 'active change in a hidden batch takes priority');
  reads[1].reply([receipt(18)]);
  await reopen;
  assert.match(nodes.receiptsList.innerHTML, /data-kind="receipt" data-id="18"/);

  for (const [i, type] of changeTypes.entries()) {
    change(type, true);
    await drain();
    assert.equal(reads.length, 3 + i, type);
    assert.equal(reads.at(-1).passive, true);
    reads.at(-1).reply([receipt(20 + i)]);
    await drain();
    assert.ok(nodes.receiptsList.innerHTML.includes(`data-kind="receipt" data-id="${20 + i}"`));
  }
  const types = spy => spy.mock.calls.map(call => call.arguments[0]);
  assert.deepEqual(types(binds), ['click', 'input', 'change'], 'one set of page handlers across all visits');
  assert.deepEqual(
    types(windowBinds).filter(type => changeTypes.includes(type)),
    ['receipts:changed', 'offices:changed', 'treasury:changed', 'treasury:changed', 'receipts:changed'],
    'one listener set per domain on first mount (All Forms then lazily-initialized Treasury; no re-binds on repeat visits)'
  );
});

test('Booting with treasuryPage saved as last page initializes Treasury and fetches once', () => {
  const fixtureUrl = new URL('./fixtures/all_forms_boot.mjs', import.meta.url).href;
  const script = `
    import assert from 'node:assert/strict';
    import test from 'node:test';
    import { setImmediate as drain } from 'node:timers/promises';
    import { bootApp } from ${JSON.stringify(fixtureUrl)};

    test('treasury boot restore', async (t) => {
      const { nodes, storage, requests } = await bootApp(t, 'treasuryPage');
      await drain();
      assert.equal(storage.get('karta_v2_last_page'), 'treasuryPage');
      assert.equal(nodes.treasuryPage.classList.contains('hidden'), false);
      assert.ok(nodes.treasuryPage.innerHTML.includes('treasuryTableBody'));
      const treasurySearches = requests().filter(path => path.startsWith('/api/entities/treasury/search.php?'));
      assert.equal(treasurySearches.length, 1, 'restoring treasuryPage must send exactly ONE initial search request');
      // Repeated navigation right after boot restore sends no duplicate request
      await window.showPage('treasuryPage');
      await drain();
      const afterRepeat = requests().filter(path => path.startsWith('/api/entities/treasury/search.php?'));
      assert.equal(afterRepeat.length, 1, 'repeated Treasury navigation after restore must send no duplicate request');
    });
  `;
  const out = execFileSync(process.execPath, ['--input-type=module', '-e', script], {
    encoding: 'utf8',
    timeout: 30000,
  });
  assert.match(out, /pass 1/);
  assert.match(out, /fail 0/);
});

// Shared isolated harness for deterministic Treasury lifecycle race tests.
// Runs each scenario in a fresh Node module graph with explicit deferred fetch control
// and real router/app.js wiring (no arbitrary timeouts, zero leaked module state).
function runTreasuryLifecycleScenario(params, scenarioBody) {
  const appUrl = new URL('../app.js', import.meta.url).href;
  const syncUrl = new URL('../services/syncService.js', import.meta.url).href;
  const script = `
    import assert from 'node:assert/strict';
    import { setImmediate as drain } from 'node:timers/promises';

    const elementsById = new Map();
    function makeClassList() {
      const set = new Set();
      return {
        add: (...cs) => cs.forEach((c) => set.add(c)),
        remove: (...cs) => cs.forEach((c) => set.delete(c)),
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
    function makeEl(id, tagName = 'DIV') {
      const el = Object.assign(new EventTarget(), {
        id,
        tagName,
        value: '',
        disabled: false,
        textContent: '',
        style: {},
        dataset: {},
        children: [],
        classList: makeClassList(),
        _html: '',
        insertAdjacentHTML(pos, html) {
          if (pos === 'beforeend') this._html += String(html ?? '');
          else if (pos === 'afterbegin') this._html = String(html ?? '') + this._html;
        },
        appendChild(child) {
          this.children.push(child);
          if (child?.id) elementsById.set(child.id, child);
          return child;
        },
        contains(child) { return this === child || this.children.some((n) => n.contains(child)); },
        insertBefore() {},
        querySelector(sel) {
          if (sel === '#treasuryTableBody') return elementsById.get('treasuryTableBody') ?? null;
          return null;
        },
        querySelectorAll() { return []; },
        closest(sel) { return sel === '#' + this.id ? this : null; },
      });
      Object.defineProperty(el, 'innerHTML', {
        get() { return this._html; },
        set(v) {
          this._html = String(v ?? '');
          this.children.length = 0;
          for (const m of this._html.matchAll(/\\bid="([^"]+)"/g)) {
            if (!elementsById.has(m[1])) elementsById.set(m[1], makeEl(m[1], 'DIV'));
          }
        },
      });
      if (id) elementsById.set(id, el);
      return el;
    }

    const ids = ['app', 'sidebar', 'homePage', 'allReceiptsPage', 'receiptPage', 'treasuryPage',
      'receiptTableBody', 'receiptNumber', 'receiptsList', 'receiptsFirstLoadError'];
    const nodes = Object.fromEntries(ids.map((id) => [id, makeEl(id)]));
    const pages = ids.filter((id) => id.endsWith('Page')).map((id) => nodes[id]);
    const body = makeEl('body', 'BODY');
    body.appendChild(nodes.sidebar);
    body.appendChild(nodes.app);
    for (const page of pages) {
      nodes.app.appendChild(page);
      page.classList.add('hidden');
    }

    globalThis.document = Object.assign(new EventTarget(), {
      body,
      head: makeEl('head', 'HEAD'),
      readyState: 'loading',
      getElementById: (id) => elementsById.get(id) ?? null,
      createElement: (tag) => makeEl('', String(tag).toUpperCase()),
      querySelector: (sel) => (typeof sel === 'string' && sel.startsWith('#') ? elementsById.get(sel.slice(1)) ?? null : null),
      querySelectorAll: (sel) => (sel === '.page' ? pages.filter((p) => body.contains(p)) : []),
    });
    globalThis.window = Object.assign(new EventTarget(), {
      location: {
        protocol: 'https:',
        host: 'fixture.invalid',
        pathname: '/index.html',
        href: 'https://fixture.invalid/index.html',
      },
    });
    const storage = new Map([['karta_v2_last_page', 'homePage']]);
    globalThis.sessionStorage = {
      getItem: (k) => storage.get(k) ?? null,
      setItem: (k, v) => storage.set(k, v),
    };
    globalThis.setInterval = () => 1;
    globalThis.clearInterval = () => {};

    const makeEntry = (id, description) => ({
      id,
      date: '2026-12-01',
      applied_at: '2026-12-01T10:00:00',
      type: 'deposit',
      effect: 'capital_deposit',
      amount: 10000,
      description,
      client_name: '',
      username: 'fixture',
      is_reversed: 0,
    });
    const emptySummary = {
      total_deposits: 0,
      total_withdrawals: 0,
      total_salfa: 0,
      total_expenses: 0,
      total_owner_deductions: 0,
      total_capital_deposits: 0,
      total_receipt_adjustments: 0,
      total_receipt_adjustments_in: 0,
      total_receipt_adjustments_out: 0,
      net_balance: 0,
      total_count: 0,
    };

    const treasuryReads = [];
    let activeReads = 0;
    let peakConcurrentReads = 0;
    globalThis.fetch = async (href, fetchOptions) => {
      const url = new URL(href, 'https://fixture.invalid');
      if (url.pathname === '/api/entities/treasury/search.php') {
        activeReads++;
        if (activeReads > peakConcurrentReads) peakConcurrentReads = activeReads;
        const headers = fetchOptions?.headers || {};
        const passive = headers['X-Background-Poll'] === '1';
        return new Promise((resolve, reject) => {
          treasuryReads.push({
            path: url.pathname + url.search,
            passive,
            resolve(entries) {
              activeReads--;
              resolve(Response.json({
                success: true,
                data: entries,
                meta: {
                  offset: 0,
                  limit: 100,
                  returned: entries.length,
                  total: entries.length,
                  has_more: false,
                  summary: { ...emptySummary, total_count: entries.length },
                },
              }));
            },
            fail(message = 'server failure') {
              activeReads--;
              resolve(Response.json({ success: false, message }, { status: 500 }));
            },
            reject(err = new Error('network down')) {
              activeReads--;
              reject(err);
            },
          });
        });
      }
      if (url.pathname.endsWith('/health/ping.php')) {
        return Response.json({ success: true, data: { mysql: 'connected' } });
      }
      if (url.pathname.endsWith('/auth/session.php')) {
        return Response.json({ success: true, data: { logged_in: true, username: 'fixture', role: 'user' } });
      }
      return Response.json({ success: true, data: [] });
    };

    function dispatchChange(type, passive = false) {
      window.dispatchEvent(new CustomEvent(type, { detail: { passive } }));
    }
    const getBodyHtml = () => elementsById.get('treasuryTableBody')?.innerHTML || '';
    const getStatusText = () => elementsById.get('treasurySearchStatus')?.textContent || '';
    const flush = async () => {
      await drain();
      await drain();
      await drain();
    };
    const getStats = () => ({ count: treasuryReads.length, active: activeReads, peak: peakConcurrentReads });
    const trackDirectRead = () => {
      activeReads++;
      if (activeReads > peakConcurrentReads) peakConcurrentReads = activeReads;
      let done = false;
      return () => {
        if (done) return;
        done = true;
        activeReads--;
      };
    };

    await import(${JSON.stringify(appUrl)});
    const { SyncService } = await import(${JSON.stringify(syncUrl)});
    const { TreasuryRepository } = await import(${JSON.stringify(new URL('../services/treasuryRepository.js', import.meta.url).href)});
    await flush();
    try {
      await (${scenarioBody.toString()})({
        assert, nodes, treasuryReads, makeEntry, dispatchChange, getBodyHtml, getStatusText, flush, getStats,
        trackDirectRead,
        TreasuryRepository,
        params: ${JSON.stringify(params)},
      });
    } finally {
      SyncService.stop();
    }
  `;
  execFileSync(process.execPath, ['--input-type=module', '-e', script], {
    encoding: 'utf8',
    timeout: 30000,
    stdio: ['ignore', 'pipe', 'pipe'],
  });
}

test('Scenario 3: Repeated Treasury activation while initial request is in flight sends no duplicate', () => {
  runTreasuryLifecycleScenario({}, async ({ assert, treasuryReads, makeEntry, getBodyHtml, flush, getStats }) => {
    assert.equal(treasuryReads.length, 0, 'Home boot must send 0 Treasury requests');
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 1, 'First activation sends exactly 1 request');

    // Repeated direct activation and Home -> Treasury round-trip while req #1 is still pending
    await window.showPage('treasuryPage');
    await window.showPage('homePage');
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 1, 'No duplicate request while initial request is still in flight');
    assert.equal(getStats().peak, 1);

    treasuryReads[0].resolve([makeEntry(1, 'INITIAL-OK')]);
    await flush();
    assert.ok(getBodyHtml().includes('INITIAL-OK'));
    assert.equal(getStats().active, 0);
  });
});

test('Scenarios 4 & 5: Older completion never releases newer ownership; overlap navigation sends no 3rd request', () => {
  runTreasuryLifecycleScenario({}, async ({ assert, treasuryReads, makeEntry, dispatchChange, getBodyHtml, flush, getStats }) => {
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 1);

    // Visible change supersedes req #1 with req #2
    dispatchChange('treasury:changed', false);
    await flush();
    assert.equal(treasuryReads.length, 2);

    // Older req #1 finishes while req #2 is still in flight
    treasuryReads[0].resolve([makeEntry(1, 'OBSOLETE-REQ-1')]);
    await flush();
    assert.ok(!getBodyHtml().includes('OBSOLETE-REQ-1'), 'Obsolete response must not render');
    assert.equal(getStats().active, 1, 'Req #2 must remain active');

    // Navigate away and back while req #2 is still running — must NOT spawn req #3
    await window.showPage('homePage');
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 2, 'No unnecessary 3rd request while req #2 owns in-flight state');

    // Now req #2 succeeds
    treasuryReads[1].resolve([makeEntry(2, 'CURRENT-REQ-2')]);
    await flush();
    assert.ok(getBodyHtml().includes('CURRENT-REQ-2'));
    assert.ok(!getBodyHtml().includes('OBSOLETE-REQ-1'));
    assert.equal(getStats().active, 0);

    // Clean re-entry after req #2 succeeded sends 0 additional requests
    await window.showPage('homePage');
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 2);
  });
});

test('Scenarios 6 & 7: Hidden change during in-flight request + early reopen auto-refreshes and never shows stale data', () => {
  for (const eventType of ['treasury:changed', 'receipts:changed']) {
    runTreasuryLifecycleScenario({ eventType }, async ({ assert, treasuryReads, makeEntry, dispatchChange, getBodyHtml, flush, getStats, params }) => {
      await window.showPage('treasuryPage');
      await flush();
      assert.equal(treasuryReads.length, 1);

      // Hide Treasury, fire hidden domain change, reopen BEFORE req #1 settles
      await window.showPage('homePage');
      dispatchChange(params.eventType, true);
      await flush();
      assert.equal(treasuryReads.length, 1, 'Hidden change must not fetch while hidden');

      await window.showPage('treasuryPage');
      await flush();
      assert.equal(treasuryReads.length, 1, 'Reopening waits for obsolete req #1 instead of firing parallel fetch');

      // Obsolete req #1 settles while Treasury is visible
      treasuryReads[0].resolve([makeEntry(1, 'STALE-BEFORE-CHANGE')]);
      await flush();
      assert.ok(!getBodyHtml().includes('STALE-BEFORE-CHANGE'), 'Obsolete response must never be committed');
      assert.equal(treasuryReads.length, 2, 'Fresh follow-up request must start automatically');
      assert.equal(getStats().peak, 1, 'Follow-up must not overlap obsolete request');

      // Fresh req #2 settles
      treasuryReads[1].resolve([makeEntry(2, 'FRESH-AFTER-CHANGE')]);
      await flush();
      assert.ok(getBodyHtml().includes('FRESH-AFTER-CHANGE'));
      assert.ok(!getBodyHtml().includes('STALE-BEFORE-CHANGE'));
      assert.equal(getStats().active, 0);

      // Clean re-entry afterwards sends no extra request
      await window.showPage('homePage');
      await window.showPage('treasuryPage');
      await flush();
      assert.equal(treasuryReads.length, 2);
    });
  }
});

test('Scenario 8: Multiple hidden changes during one in-flight request trigger a single sequential follow-up', () => {
  runTreasuryLifecycleScenario({}, async ({ assert, treasuryReads, makeEntry, dispatchChange, getBodyHtml, flush, getStats }) => {
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 1);

    await window.showPage('homePage');
    dispatchChange('treasury:changed', true);
    dispatchChange('receipts:changed', true);
    dispatchChange('treasury:changed', true);
    await flush();
    assert.equal(treasuryReads.length, 1, 'Multiple hidden changes send 0 requests while hidden');

    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 1, 'No parallel requests on reopen');

    treasuryReads[0].resolve([makeEntry(1, 'STALE-V0')]);
    await flush();
    assert.ok(!getBodyHtml().includes('STALE-V0'));
    assert.equal(treasuryReads.length, 2, 'Multiple hidden changes coalesce into 1 follow-up request');
    assert.equal(getStats().peak, 1, 'Peak concurrent requests must remain 1');

    treasuryReads[1].resolve([makeEntry(2, 'FRESH-V3')]);
    await flush();
    assert.ok(getBodyHtml().includes('FRESH-V3'));
    assert.equal(treasuryReads.length, 2);
  });
});

test('Scenario 9: Remaining hidden until obsolete request completes triggers exactly one fresh request on reopen', () => {
  runTreasuryLifecycleScenario({}, async ({ assert, treasuryReads, makeEntry, dispatchChange, getBodyHtml, flush, getStats }) => {
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 1);

    await window.showPage('homePage');
    dispatchChange('receipts:changed', true);
    await flush();

    // Resolve req #1 while Treasury is STILL hidden
    treasuryReads[0].resolve([makeEntry(1, 'STALE-WHILE-HIDDEN')]);
    await flush();
    assert.ok(!getBodyHtml().includes('STALE-WHILE-HIDDEN'), 'Stale response must not commit while hidden');
    assert.equal(treasuryReads.length, 1, 'No follow-up fetch while Treasury remains hidden');
    assert.equal(getStats().active, 0);

    // Reopen later -> exactly 1 fresh request
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 2, 'Reopening after stale hidden completion fetches once');
    treasuryReads[1].resolve([makeEntry(2, 'FRESH-ON-REOPEN')]);
    await flush();
    assert.ok(getBodyHtml().includes('FRESH-ON-REOPEN'));
    assert.equal(treasuryReads.length, 2);
  });
});

test('Scenario 10: Failed initial request (thrown error, AbortError, and success:false) stays eligible for retry without auto-loop', () => {
  for (const mode of ['abort', 'apiFail', 'throw']) {
    runTreasuryLifecycleScenario({ mode }, async ({ assert, treasuryReads, makeEntry, getBodyHtml, getStatusText, flush, getStats, TreasuryRepository, params }) => {
      let directReject = null;
      if (params.mode === 'throw') {
        const origSearch = TreasuryRepository.search.bind(TreasuryRepository);
        let first = true;
        TreasuryRepository.search = (q, opts) => {
          if (first) {
            first = false;
            return new Promise((_, reject) => {
              directReject = reject;
              treasuryReads.push({ path: 'direct-throw' });
            });
          }
          return origSearch(q, opts);
        };
      }

      await window.showPage('treasuryPage');
      await flush();
      assert.equal(treasuryReads.length, 1);

      if (params.mode === 'abort') {
        const err = new Error('aborted');
        err.name = 'AbortError';
        treasuryReads[0].reject(err);
      } else if (params.mode === 'throw') {
        directReject(new Error('thrown search failure'));
      } else {
        treasuryReads[0].fail('تعذر الاتصال');
      }
      await flush();

      assert.equal(treasuryReads.length, 1, 'Failed initial load must NOT auto-retry in a loop');
      assert.equal(getStats().active, 0, 'In-flight ownership released after failure');
      assert.ok(getStatusText().length > 0 && !getStatusText().includes('جاري تحميل'), 'Error status shown');

      // Reopen retries once
      await window.showPage('homePage');
      await window.showPage('treasuryPage');
      await flush();
      assert.equal(treasuryReads.length, 2, 'Reopening after failed initial request retries once');

      treasuryReads[1].resolve([makeEntry(2, 'RETRY-OK')]);
      await flush();
      assert.ok(getBodyHtml().includes('RETRY-OK'));

      // Clean re-entry after successful retry sends no extra request
      await window.showPage('homePage');
      await window.showPage('treasuryPage');
      await flush();
      assert.equal(treasuryReads.length, 2);
    });
  }
});

test('Scenario 11: Failed obsolete request does not corrupt a newer request lifecycle', () => {
  runTreasuryLifecycleScenario({}, async ({ assert, treasuryReads, makeEntry, dispatchChange, getBodyHtml, getStatusText, flush, getStats }) => {
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 1);

    dispatchChange('treasury:changed', false);
    await flush();
    assert.equal(treasuryReads.length, 2);

    // Fail obsolete req #1 immediately via AbortError while req #2 is still running
    const err = new Error('stale network failure');
    err.name = 'AbortError';
    treasuryReads[0].reject(err);
    await flush();
    assert.equal(getStats().active, 1, 'Obsolete failure must not release newer request ownership');
    assert.ok(getStatusText().includes('جاري تحميل'), 'Obsolete failure must not overwrite active loading status');

    // Navigating away and back while req #2 is active sends no 3rd request
    await window.showPage('homePage');
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 2);

    treasuryReads[1].resolve([makeEntry(2, 'NEWER-OK')]);
    await flush();
    assert.ok(getBodyHtml().includes('NEWER-OK'));
    assert.equal(getStats().active, 0);

    // Clean re-entry sends no extra request
    await window.showPage('homePage');
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 2);
  });
});

test('Scenario 12: Failed follow-up request does not loop and stays eligible for later retry', () => {
  runTreasuryLifecycleScenario({}, async ({ assert, treasuryReads, makeEntry, dispatchChange, getBodyHtml, getStatusText, flush, getStats }) => {
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 1);

    await window.showPage('homePage');
    dispatchChange('treasury:changed', true);
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 1);

    // Obsolete req #1 settles -> auto follow-up req #2 starts
    treasuryReads[0].resolve([makeEntry(1, 'STALE-REQ-1')]);
    await flush();
    assert.equal(treasuryReads.length, 2);

    // Follow-up req #2 fails -> must NOT loop endlessly
    treasuryReads[1].fail('follow-up failure');
    await flush();
    assert.equal(treasuryReads.length, 2, 'Failed follow-up must NOT auto-retry endlessly');
    assert.equal(getStats().active, 0);
    assert.ok(getStatusText().includes('follow-up failure'));

    // Later legitimate reopen retries once
    await window.showPage('homePage');
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 3, 'Reopen after failed follow-up performs legitimate retry');

    treasuryReads[2].resolve([makeEntry(3, 'RETRY-AFTER-FOLLOWUP-OK')]);
    await flush();
    assert.ok(getBodyHtml().includes('RETRY-AFTER-FOLLOWUP-OK'));

    await window.showPage('homePage');
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 3);
  });
});

test('LAZY-INIT-03 Test 1: Same-turn paired domain events coalesce into one refresh and aggregate passive/active intent', () => {
  const cases = [
    { name: 'passive + passive => passive', firstPassive: true, secondPassive: true, expectPassive: true },
    { name: 'passive + active => active', firstPassive: true, secondPassive: false, expectPassive: false },
    { name: 'active + passive => active', firstPassive: false, secondPassive: true, expectPassive: false },
  ];
  for (const cfg of cases) {
    runTreasuryLifecycleScenario(cfg, async ({ assert, treasuryReads, makeEntry, dispatchChange, getBodyHtml, flush, getStats, params }) => {
      await window.showPage('treasuryPage');
      await flush();
      assert.equal(treasuryReads.length, 1);
      treasuryReads[0].resolve([makeEntry(1, 'INITIAL')]);
      await flush();
      assert.equal(getStats().active, 0);

      // Same-turn synchronous burst: treasury:changed + receipts:changed
      dispatchChange('treasury:changed', params.firstPassive);
      dispatchChange('receipts:changed', params.secondPassive);
      await flush();
      assert.equal(treasuryReads.length, 2, `${params.name}: paired same-turn events must coalesce into 1 request`);
      assert.equal(treasuryReads[1].passive, params.expectPassive, `${params.name}: passive flag mismatch`);
      assert.equal(getStats().active, 1);

      treasuryReads[1].resolve([makeEntry(2, 'COALESCED-LATEST')]);
      await flush();
      assert.ok(getBodyHtml().includes('COALESCED-LATEST'));
      assert.equal(getStats().active, 0);

      // Clean navigation does not trigger another request
      await window.showPage('homePage');
      await window.showPage('treasuryPage');
      await flush();
      assert.equal(treasuryReads.length, 2);

      // Separate JS turn event is processed independently
      dispatchChange('treasury:changed', true);
      await flush();
      assert.equal(treasuryReads.length, 3, 'Next turn event must trigger its own refresh');
      assert.equal(treasuryReads[2].passive, true, 'Passive aggregation must reset after prior burst');
      treasuryReads[2].resolve([makeEntry(3, 'NEXT-TURN-PASSIVE')]);
      await flush();
      assert.ok(getBodyHtml().includes('NEXT-TURN-PASSIVE'));
      assert.equal(getStats().active, 0);
    });
  }

  // Hiding before queued microtask executes skips the fetch while preserving invalidation for reopen
  runTreasuryLifecycleScenario({}, async ({ assert, treasuryReads, makeEntry, dispatchChange, getBodyHtml, flush, getStats }) => {
    await window.showPage('treasuryPage');
    await flush();
    treasuryReads[0].resolve([makeEntry(1, 'INITIAL')]);
    await flush();

    dispatchChange('treasury:changed', false);
    dispatchChange('receipts:changed', true);
    await window.showPage('homePage');
    await flush();
    assert.equal(treasuryReads.length, 1, 'Hidden before microtask drains must skip fetch');
    assert.equal(getStats().active, 0);

    // Reopening fetches once cleanly (active, not passive) and resets prior active aggregation
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(treasuryReads.length, 2, 'Preserved invalidation must refresh once on reopen');
    assert.equal(treasuryReads[1].passive, false);
    treasuryReads[1].resolve([makeEntry(2, 'REOPEN-AFTER-CANCELLED-MICROTASK')]);
    await flush();
    assert.ok(getBodyHtml().includes('REOPEN-AFTER-CANCELLED-MICROTASK'));

    // Next passive event must still be passive (aggregation state was reset on early return)
    dispatchChange('receipts:changed', true);
    await flush();
    assert.equal(treasuryReads.length, 3);
    assert.equal(treasuryReads[2].passive, true);
    treasuryReads[2].resolve([makeEntry(3, 'PASSIVE-CLEAN-RESET')]);
    await flush();
    assert.equal(getStats().active, 0);
  });
});

test('LAZY-INIT-03 Test 2: Hidden change + early reopen + obsolete failure triggers one fresh follow-up without stale status', () => {
  for (const mode of ['apiFail', 'abort']) {
    runTreasuryLifecycleScenario({ mode }, async ({ assert, treasuryReads, makeEntry, dispatchChange, getBodyHtml, getStatusText, flush, getStats, params }) => {
      await window.showPage('treasuryPage');
      await flush();
      assert.equal(treasuryReads.length, 1);

      // Hide while req #1 is still pending, dispatch hidden change, reopen before settlement
      await window.showPage('homePage');
      dispatchChange('treasury:changed', true);
      await flush();
      assert.equal(treasuryReads.length, 1);

      await window.showPage('treasuryPage');
      await flush();
      assert.equal(treasuryReads.length, 1, 'Reopening while obsolete req #1 is pending must not start parallel fetch');

      // Fail obsolete req #1
      if (params.mode === 'apiFail') {
        treasuryReads[0].fail('obsolete api failure');
      } else {
        const err = new Error('obsolete abort');
        err.name = 'AbortError';
        treasuryReads[0].reject(err);
      }
      await flush();

      assert.ok(!getStatusText().includes('obsolete api failure'), 'Obsolete failure must not overwrite page status');
      assert.ok(!getStatusText().includes('انتهت مهلة'), 'Obsolete abort must not overwrite page status');
      assert.equal(treasuryReads.length, 2, 'Exactly one automatic follow-up must start');
      assert.equal(getStats().peak, 1, 'Follow-up must run sequentially after obsolete owner exits');
      assert.equal(getStats().active, 1);

      // Resolve fresh follow-up successfully
      treasuryReads[1].resolve([makeEntry(2, 'FRESH-AFTER-OBSOLETE-FAILURE')]);
      await flush();
      assert.ok(getBodyHtml().includes('FRESH-AFTER-OBSOLETE-FAILURE'));
      assert.equal(getStats().active, 0);

      // Clean navigation sends no duplicate request
      await window.showPage('homePage');
      await window.showPage('treasuryPage');
      await flush();
      assert.equal(treasuryReads.length, 2);
    });
  }
});

test('LAZY-INIT-03 Test 3: Direct thrown repository exception on obsolete request does not corrupt newer owner', () => {
  runTreasuryLifecycleScenario({}, async ({ assert, treasuryReads, makeEntry, dispatchChange, getBodyHtml, getStatusText, flush, getStats, trackDirectRead, TreasuryRepository }) => {
    const origSearch = TreasuryRepository.search.bind(TreasuryRepository);
    let first = true;
    let totalStarted = 0;
    let rejectFirst = null;
    TreasuryRepository.search = (q, opts) => {
      if (first) {
        first = false;
        totalStarted++;
        const release = trackDirectRead();
        return new Promise((_, reject) => {
          rejectFirst = (err) => {
            release();
            reject(err);
          };
        });
      }
      totalStarted++;
      return origSearch(q, opts);
    };

    // Start older refresh (direct repository promise, not reaching fetch)
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(totalStarted, 1);
    assert.equal(getStats().active, 1, 'Direct repository promise must be counted as active');

    // Start newer refresh that becomes the active owner
    dispatchChange('treasury:changed', false);
    await flush();
    assert.equal(totalStarted, 2);
    assert.equal(treasuryReads.length, 1);
    assert.equal(getStats().active, 2);

    // Reject obsolete direct repository promise with a normal exception
    rejectFirst(new Error('obsolete direct throw'));
    await flush();
    assert.equal(getStats().active, 1, 'Newer request must remain active and owned');
    assert.ok(getStatusText().includes('جاري تحميل'), 'Obsolete throw must not overwrite loading status');
    assert.ok(!getStatusText().includes('obsolete direct throw'));

    // Navigate away and back while newer request is still pending -> no 3rd request
    await window.showPage('homePage');
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(totalStarted, 2, 'Obsolete throw must not allow an unnecessary 3rd request');
    assert.equal(treasuryReads.length, 1);

    // Resolve newer request -> commits cleanly and releases ownership
    treasuryReads[0].resolve([makeEntry(2, 'NEWER-AFTER-DIRECT-THROW')]);
    await flush();
    assert.ok(getBodyHtml().includes('NEWER-AFTER-DIRECT-THROW'));
    assert.equal(getStats().active, 0);

    // Clean re-entry sends no unnecessary request
    await window.showPage('homePage');
    await window.showPage('treasuryPage');
    await flush();
    assert.equal(totalStarted, 2);
    assert.equal(treasuryReads.length, 1);
  });
});
