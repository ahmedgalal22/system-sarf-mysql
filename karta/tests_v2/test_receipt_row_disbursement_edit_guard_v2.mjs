/**
 * test_receipt_row_disbursement_edit_guard_v2.mjs
 *
 * Node.js regression tests for the frontend pre-save disbursed-row edit guard
 * in karta/receipts.js (findDisbursedRowEditViolation, loadReceiptForEdit, saveReceipt).
 */

import test from 'node:test';
import assert from 'node:assert/strict';

// ─── Minimal DOM & Browser Environment ───────────────────────────────────────

const elementsById = new Map();
const alerts = [];
let tbodyChildren = [];
let receiptUpdateRequests = [];
let vehicleListRequests = [];
let vehicleCreateRequests = [];
let vehicleUpdateRequests = [];
let currentSavedReceiptForGet = null;
const defaultOwners = [{ id: '7', name: 'Test Owner', deleted_at: null }];
const defaultOffices = [{ id: 10, name: 'مكتب السلام', deleted_at: null }, { id: 20, name: 'مكتب النور', deleted_at: null }];
const defaultVehicles = [
  { id: 'v-101', plate: 'ABC-101', owner_id: '7', owner_name: 'Test Owner', driver_name: 'سائق 101', deleted_at: null },
  { id: 'v-102', plate: 'ABC-102', owner_id: '7', owner_name: 'Test Owner', driver_name: 'سائق 102', deleted_at: null },
  { id: 'v-103', plate: 'ABC-103', owner_id: '7', owner_name: 'Test Owner', driver_name: 'سائق 103', deleted_at: null },
  { id: 'v-104', plate: 'ABC-104', owner_id: '7', owner_name: 'Test Owner', driver_name: 'سائق 104', deleted_at: null },
];
let mockOwners = defaultOwners.map((o) => ({ ...o }));
let mockOffices = defaultOffices.map((o) => ({ ...o }));
let mockVehicles = defaultVehicles.map((v) => ({ ...v }));
const docListeners = new Map();
let receiptUpdateResponse = {
  status: 200,
  body: { success: true, data: { receipt: { id: 50, rows: [] }, synced_hamola: [] } },
};

function createMockClassList(initial = '') {
  const set = new Set(String(initial).split(/\s+/).filter(Boolean));
  return {
    add: (...tokens) => tokens.forEach((t) => t && set.add(t)),
    remove: (...tokens) => tokens.forEach((t) => set.delete(t)),
    contains: (t) => set.has(t),
    toggle: (t, force) => {
      if (force === undefined) {
        if (set.has(t)) { set.delete(t); return false; }
        set.add(t); return true;
      }
      if (force) set.add(t); else set.delete(t);
      return Boolean(force);
    },
  };
}

function createMockInput(cls = '', value = '') {
  return {
    tagName: 'INPUT',
    className: cls,
    classList: createMockClassList(cls),
    value,
    dataset: {},
    style: {},
    attributes: {},
    setAttribute(k, v) { this.attributes[k] = String(v); },
    getAttribute(k) { return this.attributes[k] ?? null; },
    addEventListener() {},
    removeEventListener() {},
    dispatchEvent() {},
    closest() { return null; },
  };
}

function createMockTr() {
  const inputsByClass = new Map();
  const rowClasses = [
    'receipt-kartano', 'receipt-date', 'receipt-data', 'receipt-car',
    'receipt-weight', 'receipt-deficit', 'receipt-office', 'receipt-loading',
    'receipt-taktik', 'receipt-type', 'receipt-noloon', 'receipt-ohda',
    'receipt-office-amount', 'receipt-add', 'receipt-sarf', 'receipt-net',
    'separator-vehicle-name', 'separator-subtotal', 'separator-notes',
  ];
  return {
    tagName: 'TR',
    id: '',
    dataset: {},
    className: '',
    classList: createMockClassList(),
    style: {},
    set innerHTML(_v) {
      for (const cls of rowClasses) {
        if (!inputsByClass.has(cls)) inputsByClass.set(cls, createMockInput(cls, ''));
      }
    },
    get innerHTML() { return ''; },
    querySelector(sel) {
      const m = sel.match(/^\.([\w-]+)$/);
      return m ? (inputsByClass.get(m[1]) || null) : null;
    },
    querySelectorAll() { return []; },
    addEventListener() {},
    appendChild() {},
    remove() { tbodyChildren = tbodyChildren.filter((c) => c !== this); },
  };
}

function registerEl(id, value = '') {
  let _innerHTML = '';
  const el = {
    id,
    value,
    textContent: value,
    get innerHTML() { return _innerHTML; },
    set innerHTML(v) {
      _innerHTML = String(v ?? '');
      if (id === 'receiptTableBody' && _innerHTML === '') {
        tbodyChildren = [];
      }
    },
    dataset: {},
    style: {},
    classList: createMockClassList(),
    appendChild(child) {
      if (id === 'receiptTableBody') tbodyChildren.push(child);
      return child;
    },
    insertBefore(child, ref) {
      if (id === 'receiptTableBody') {
        const idx = tbodyChildren.indexOf(ref);
        if (idx === -1) tbodyChildren.unshift(child);
        else tbodyChildren.splice(idx, 0, child);
      }
      return child;
    },
    querySelector(sel) {
      if (id === 'receiptTableBody' && sel === '#receiptFillArrowRow') {
        return tbodyChildren.find((r) => r.id === 'receiptFillArrowRow') || null;
      }
      return null;
    },
    querySelectorAll() {
      return id === 'receiptTableBody' ? [...tbodyChildren] : [];
    },
    addEventListener() {},
  };
  elementsById.set(id, el);
  return el;
}

function makeFourRows(allUnpaid = false) {
  const row = (id, kartano, office, officeId, weight, noloon, sarf = 0, status = 'unpaid') => ({
    _type: 'data',
    row_id: id,
    _rowId: id,
    kartano,
    date: '2026-05-15',
    data: `سائق ${kartano}`,
    car: `ABC-${kartano}`,
    vehicle_plate: `ABC-${kartano}`,
    vehicle_id: `v-${kartano}`,
    owner_id: '7',
    owner_name: 'Test Owner',
    office,
    office_id: officeId,
    loading: 'القاهرة',
    taktik: 'طنطا',
    type: 'اسمنت',
    weight,
    deficit: 0,
    noloon,
    ohda: 100,
    officeAmount: 50,
    add: 25,
    sarf,
    disbursement_status: allUnpaid ? 'unpaid' : status,
    payout_status: allUnpaid ? 'unpaid' : status,
    rowPayment: allUnpaid ? 'unpaid' : status,
  });
  return [
    row('r1', '101', 'مكتب السلام', 10, 10, 50, 0, 'unpaid'),
    row('r2', '102', 'مكتب السلام', 10, 20, 40, 10, 'unpaid'),
    row('r3', '103', 'مكتب السلام', 10, 30, 50, 20, 'paid'),
    row('r4', '104', 'مكتب النور', 20, 15, 60, 0, 'unpaid'),
  ];
}

function resetDom() {
  elementsById.clear();
  alerts.length = 0;
  tbodyChildren = [];
  receiptUpdateRequests = [];
  vehicleListRequests = [];
  vehicleCreateRequests = [];
  vehicleUpdateRequests = [];
  currentSavedReceiptForGet = null;
  mockOwners = defaultOwners.map((o) => ({ ...o }));
  mockOffices = defaultOffices.map((o) => ({ ...o }));
  mockVehicles = defaultVehicles.map((v) => ({ ...v }));
  receiptUpdateResponse = {
    status: 200,
    body: { success: true, data: { receipt: { id: 50, rows: [] }, synced_hamola: [] } },
  };

  registerEl('receiptDate', '2026-05-15');
  registerEl('clientInput', 'Test Owner');
  registerEl('receiptNumber', '50');
  registerEl('receiptBalance', '0');
  elementsById.get('receiptBalance').dataset.previous = '0';
  registerEl('paidAmount', '0');
  registerEl('generalAdd', '0');
  registerEl('henaAmount', '');
  registerEl('totalAmount', '0');
  registerEl('netDueAmount', '0');
  registerEl('netTotalAmount', '0');
  registerEl('rowCount', '0');
  registerEl('cancelEditBtn', '');
  registerEl('saveReceiptBtn', '');
  registerEl('receiptTableBody', '');
}

const storage = new Map();
globalThis.localStorage = {
  getItem: (k) => (storage.has(k) ? storage.get(k) : null),
  setItem: (k, v) => storage.set(k, String(v)),
  removeItem: (k) => storage.delete(k),
  clear: () => storage.clear(),
};
globalThis.window = {
  SERVER_MODE_READY: true,
  location: { href: 'http://localhost/karta/' },
  localStorage: globalThis.localStorage,
  addEventListener() {},
  removeEventListener() {},
  dispatchEvent() {},
  showPage() {},
  applyAllReceiptsFilter() {},
  alert: (msg) => { alerts.push(String(msg)); },
};
globalThis.alert = (msg) => { alerts.push(String(msg)); };
globalThis.confirm = () => true;
globalThis.CustomEvent = class CustomEvent { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } };
globalThis.document = {
  getElementById: (id) => elementsById.get(id) || null,
  querySelector: (sel) => {
    if (sel === '#receiptTableBody') return elementsById.get('receiptTableBody') || null;
    if (sel === '#receiptPage button[data-action="save-receipt"]') return elementsById.get('saveReceiptBtn') || null;
    return null;
  },
  querySelectorAll: (sel) => {
    if (sel === '#receiptTableBody tr') return [...tbodyChildren];
    if (sel === '#receiptTableBody tr:not(.vehicle-separator-row):not(#receiptFillArrowRow)') {
      return tbodyChildren.filter((r) => !r.classList.contains('vehicle-separator-row') && r.id !== 'receiptFillArrowRow');
    }
    if (sel === '#receiptTableBody .receipt-car') {
      return tbodyChildren.map((r) => r.querySelector('.receipt-car')).filter(Boolean);
    }
    if (sel === '#receiptTableBody .receipt-data') {
      return tbodyChildren.map((r) => r.querySelector('.receipt-data')).filter(Boolean);
    }
    return [];
  },
  createElement: (tag) => (String(tag).toLowerCase() === 'tr' ? createMockTr() : createMockInput()),
  addEventListener(type, fn) {
    if (!docListeners.has(type)) docListeners.set(type, []);
    docListeners.get(type).push(fn);
  },
  body: { appendChild() {}, removeChild() {} },
};

globalThis.fetch = async (url, init = {}) => {
  const u = String(url);
  let status = 200;
  let payload = { ok: true, success: true, data: [] };

  if (u.includes('/auth/login.php')) {
    payload = { ok: true, success: true, data: { username: 'u1', role: 'admin' } };
  } else if (u.includes('/financial/receipt-update.php')) {
    receiptUpdateRequests.push(init.body ? JSON.parse(String(init.body)) : {});
    status = receiptUpdateResponse.status;
    payload = receiptUpdateResponse.body;
  } else if (u.includes('/vehicleOwners/list.php')) {
    payload = { ok: true, success: true, data: mockOwners };
  } else if (u.includes('/vehicleOwners/get.php')) {
    const idMatch = u.match(/[?&]id=([^&]+)/);
    const wantedId = idMatch ? decodeURIComponent(idMatch[1]) : null;
    const owner = wantedId ? (mockOwners.find((o) => String(o.id) === String(wantedId)) || null) : mockOwners[0];
    payload = { ok: true, success: true, data: owner };
  } else if (u.includes('/offices/list.php')) {
    payload = { ok: true, success: true, data: mockOffices };
  } else if (u.includes('/vehicles/list.php')) {
    vehicleListRequests.push(u);
    const plateMatch = u.match(/[?&]plate=([^&]+)/);
    const ownerMatch = u.match(/[?&]owner_id=([^&]+)/);
    const wantedPlate = plateMatch ? decodeURIComponent(plateMatch[1]) : null;
    const wantedOwner = ownerMatch ? decodeURIComponent(ownerMatch[1]) : null;
    let filtered = mockVehicles;
    if (wantedPlate) filtered = filtered.filter((v) => v.plate === wantedPlate);
    if (wantedOwner) filtered = filtered.filter((v) => String(v.owner_id) === String(wantedOwner));
    payload = { ok: true, success: true, data: filtered };
  } else if (u.includes('/vehicles/create.php')) {
    const body = init.body ? JSON.parse(String(init.body)) : {};
    vehicleCreateRequests.push({ url: u, body });
    const created = { id: `v-new-${vehicleCreateRequests.length}`, ...body };
    mockVehicles.push(created);
    payload = { ok: true, success: true, data: created };
  } else if (u.includes('/vehicles/update.php')) {
    const body = init.body ? JSON.parse(String(init.body)) : {};
    vehicleUpdateRequests.push({ url: u, body });
    const existing = mockVehicles.find((v) => String(v.id) === String(body.id));
    if (existing) Object.assign(existing, body);
    payload = { ok: true, success: true, data: existing || body };
  } else if (u.includes('/receipts/get.php')) {
    payload = {
      ok: true,
      success: true,
      data: currentSavedReceiptForGet || { id: 50, updated_at: '2026-05-15 09:00:00.000', rows: [] },
    };
  } else if (u.includes('/receipts/list.php')) {
    payload = { ok: true, success: true, data: [] };
  } else if (u.includes('/clients/list.php')) {
    payload = { ok: true, success: true, data: [] };
  }

  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => payload,
    text: async () => JSON.stringify(payload),
  };
};

const { activateServerMode } = await import('../services/apiConfig.js');
activateServerMode();

const { AuthModule } = await import('../auth.js');
await AuthModule.login('u1', 'u1');

const {
  ReceiptState,
  initReceiptPage,
  loadReceiptForEdit,
  saveReceipt,
  findDisbursedRowEditViolation,
} = await import('../receipts.js');
const { FinancialService } = await import('../financial.js');

// ─── TESTS ───────────────────────────────────────────────────────────────────

test('1. Editing row 2 while row 3 is disbursed returns no violation and shows no warning', () => {
  const orig = makeFourRows();
  const submitted = makeFourRows();
  submitted[1].weight = 25;
  delete submitted[2].office_id; // UI does not send office_id
  assert.equal(findDisbursedRowEditViolation(orig, submitted, 50), null);
});

test('2. Editing any business/financial field or office name/office_id of disbursed row 3 is blocked', () => {
  const orig = makeFourRows();

  const modWeight = makeFourRows();
  modWeight[2].weight = 31;
  assert.equal(findDisbursedRowEditViolation(orig, modWeight, 50)?.reason, 'modified');

  const modOffice = makeFourRows();
  modOffice[2].office = 'مكتب النور';
  assert.equal(findDisbursedRowEditViolation(orig, modOffice, 50)?.reason, 'modified');

  const modOfficeId = makeFourRows();
  modOfficeId[2].office_id = 20;
  assert.equal(findDisbursedRowEditViolation(orig, modOfficeId, 50)?.reason, 'modified');
});

test('3. Deleting disbursed row 3 is blocked', () => {
  const orig = makeFourRows();
  const deleted = makeFourRows().filter((r) => r.row_id !== 'r3');
  const v = findDisbursedRowEditViolation(orig, deleted, 50);
  assert.equal(v?.reason, 'deleted');
  assert.match(v?.message || '', /لم يتم صرفه/);
});

test('4. Reordering rows, adding unpaid row, forged unpaid status, and harmless formatting pass', () => {
  const orig = makeFourRows();
  const next = makeFourRows();
  next[2].weight = '30.00';
  next[2].deficit = '';
  next[2].office = '  مكتب   السلام  ';
  next[2].driver_name = 'سائق مختلف';
  next[2].owner_name = 'مالك مختلف';
  next[2].bolsa = null;
  next[2].disbursement_status = 'unpaid';
  delete next[2].office_id;
  next.push({ ...makeFourRows()[0], row_id: 'r5', _rowId: 'r5', kartano: '105' });
  next.reverse();
  assert.equal(findDisbursedRowEditViolation(orig, next, 50), null);
});

test('5. saveReceipt() blocks modified disbursed row pre-save with zero server writes and preserves form state', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();
  const receipt = {
    id: 50,
    receipt_number: '50',
    receipt_date: '2026-05-15',
    client_id: '7',
    client_type: 'owner',
    client_name: 'Test Owner',
    payment_status: 'unpaid',
    previous_balance: 0,
    general_add: 0,
    paid: 0,
    net_total: 0,
    rows: makeFourRows(false),
  };
  await loadReceiptForEdit(receipt);
  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row3 = dataRows.find((r) => r.dataset.rowId === 'r3');
  row3.querySelector('.receipt-noloon').value = '99';

  await saveReceipt();

  assert.equal(receiptUpdateRequests.length, 0, 'Must NOT submit to /financial/receipt-update.php');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /لم يتم صرفه/);
  assert.equal(ReceiptState.isEditing, true, 'Edit mode must stay active');
  assert.equal(ReceiptState.editingReceiptId, 50);
  assert.equal(row3.querySelector('.receipt-noloon').value, '99', 'Unsaved input must be preserved');
});

test('6. Server 409 conflict (concurrent disbursement) displays backend Arabic message and preserves unsaved form data', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();
  const receipt = {
    id: 50,
    receipt_number: '50',
    receipt_date: '2026-05-15',
    client_id: '7',
    client_type: 'owner',
    client_name: 'Test Owner',
    payment_status: 'unpaid',
    previous_balance: 0,
    general_add: 0,
    paid: 0,
    net_total: 0,
    rows: makeFourRows(true),
  };
  await loadReceiptForEdit(receipt);
  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
  row2.querySelector('.receipt-weight').value = '25';

  receiptUpdateResponse = {
    status: 409,
    body: {
      success: false,
      type: 'conflict',
      conflict: true,
      message: 'لا يمكن تعديل الصف رقم الكارتة (102) لأنه تم صرفه بالفعل؛ يجب إعادته أولاً إلى حالة لم يتم صرفه',
    },
  };

  await saveReceipt();

  assert.equal(receiptUpdateRequests.length, 1, 'Valid pre-save edit must reach backend once');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /تم صرفه بالفعل/);
  assert.equal(ReceiptState.isEditing, true, 'Edit mode must remain active after 409');
  assert.equal(ReceiptState.editingReceiptId, 50);
  assert.equal(row2.querySelector('.receipt-weight').value, '25', 'Unsaved user input must be preserved');
});

test('7. saveReceipt() allows editing row 2 while row 3 is disbursed with zero warning alerts', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();
  const receipt = {
    id: 50,
    receipt_number: '50',
    receipt_date: '2026-05-15',
    client_id: '7',
    client_type: 'owner',
    client_name: 'Test Owner',
    payment_status: 'unpaid',
    previous_balance: 0,
    general_add: 0,
    paid: 0,
    net_total: 0,
    rows: makeFourRows(false),
  };
  await loadReceiptForEdit(receipt);
  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
  row2.querySelector('.receipt-weight').value = '25';

  receiptUpdateResponse = {
    status: 200,
    body: {
      success: true,
      data: {
        receipt: { ...receipt, rows: makeFourRows(false) },
        treasury: [],
        ledger: [],
        office_ledger: [],
        synced_hamola: [],
      },
    },
  };

  await saveReceipt();

  assert.equal(receiptUpdateRequests.length, 1, 'Valid edit of row 2 must submit once');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /تم تحديث النموذج بنجاح/, 'No warning alert should be shown merely because row 3 is disbursed');
});

test('8. Comparator rejects all protected vehicle_id mutations and office_id NULL -> value mutations', () => {
  // Existing UUID -> different UUID, null, ''
  const origWithVid = makeFourRows();
  for (const badVid of ['v-999', null, '']) {
    const next = makeFourRows();
    next[2].vehicle_id = badVid;
    const v = findDisbursedRowEditViolation(origWithVid, next, 50);
    assert.equal(v?.reason, 'modified');
    assert.ok(v?.fields.includes('vehicle_id'), `Expected vehicle_id violation for v-103 -> ${String(badVid)}`);
  }

  // Legacy NULL / '' vehicle_id -> UUID (same plate)
  for (const origVid of [null, '']) {
    const origLegacy = makeFourRows();
    origLegacy[2].vehicle_id = origVid;
    const next = makeFourRows();
    next[2].vehicle_id = 'v-103';
    const v = findDisbursedRowEditViolation(origLegacy, next, 50);
    assert.equal(v?.reason, 'modified');
    assert.ok(v?.fields.includes('vehicle_id'), `Expected vehicle_id violation for ${String(origVid)} -> v-103`);

    // Unchanged NULL / '' passes
    const same = makeFourRows();
    same[2].vehicle_id = origVid;
    assert.equal(findDisbursedRowEditViolation(origLegacy, same, 50), null);
  }

  // Legacy NULL office_id -> non-NULL value
  const origNullOffice = makeFourRows();
  origNullOffice[2].office_id = null;
  for (const badOfficeId of [20, 10, 'invalid']) {
    const next = makeFourRows();
    next[2].office_id = badOfficeId;
    const v = findDisbursedRowEditViolation(origNullOffice, next, 50);
    assert.equal(v?.reason, 'modified');
    assert.ok(v?.fields.includes('office_id'), `Expected office_id violation for null -> ${String(badOfficeId)}`);
  }
});

test('9. Editing row 2 preserves legacy disbursed row 3 empty vehicle_id with zero vehicle resolution/mutation', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();

  const legacyRows = makeFourRows(false);
  legacyRows[2].vehicle_id = null;
  legacyRows[2].office_id = null;

  const receipt = {
    id: 50,
    receipt_number: '50',
    receipt_date: '2026-05-15',
    client_id: '7',
    client_type: 'owner',
    client_name: 'Test Owner',
    payment_status: 'unpaid',
    updated_at: '2026-05-15 09:00:00.000',
    previous_balance: 0,
    general_add: 0,
    paid: 0,
    net_total: 0,
    rows: legacyRows,
  };
  currentSavedReceiptForGet = receipt;
  await loadReceiptForEdit(receipt);

  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
  row2.querySelector('.receipt-weight').value = '25';

  receiptUpdateResponse = {
    status: 200,
    body: {
      success: true,
      data: {
        receipt: { ...receipt, rows: legacyRows },
        treasury: [],
        ledger: [],
        office_ledger: [],
        synced_hamola: [],
      },
    },
  };

  await saveReceipt();

  assert.equal(receiptUpdateRequests.length, 1, 'Valid edit of row 2 must reach backend once');
  const submittedRow3 = receiptUpdateRequests[0].rows.find((r) => r.row_id === 'r3');
  assert.equal(submittedRow3.vehicle_id, null, 'Legacy disbursed row 3 must retain vehicle_id: null');
  assert.equal(submittedRow3.vehicle_plate, 'ABC-103');
  assert.equal(
    vehicleListRequests.filter((u) => u.includes('ABC-103')).length,
    0,
    'Must NOT call resolveVehicle / vehicles/list.php for untouched legacy disbursed row 3'
  );
  assert.equal(vehicleUpdateRequests.length, 0, 'Must NOT mutate any vehicle record for row 3');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /تم تحديث النموذج بنجاح/);
});

test('10. Changing plate or driver on legacy disbursed row is rejected pre-save with zero vehicle/server calls', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();

  const legacyRows = makeFourRows(false);
  legacyRows[2].vehicle_id = '';
  legacyRows[2].office_id = null;

  const receipt = {
    id: 50,
    receipt_number: '50',
    receipt_date: '2026-05-15',
    client_id: '7',
    client_type: 'owner',
    client_name: 'Test Owner',
    payment_status: 'unpaid',
    updated_at: '2026-05-15 09:00:00.000',
    previous_balance: 0,
    general_add: 0,
    paid: 0,
    net_total: 0,
    rows: legacyRows,
  };
  currentSavedReceiptForGet = receipt;
  await loadReceiptForEdit(receipt);

  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row3 = dataRows.find((r) => r.dataset.rowId === 'r3');
  row3.querySelector('.receipt-car').value = 'XYZ-999';
  row3.querySelector('.receipt-data').value = 'سائق مختلف';

  await saveReceipt();

  assert.equal(receiptUpdateRequests.length, 0, 'Must NOT submit plate/driver change on disbursed row');
  assert.equal(
    vehicleListRequests.filter((u) => u.includes('XYZ-999') || u.includes('ABC-103')).length,
    0,
    'Must NOT resolve vehicle for legacy disbursed row'
  );
  assert.equal(vehicleUpdateRequests.length, 0, 'Must NOT mutate driver_name or owner_id on vehicle record');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /لم يتم صرفه/);
  assert.equal(row3.querySelector('.receipt-car').value, 'XYZ-999', 'Preserve unsaved form input');
});

test('11. New and unpaid rows retain strict vehicle_id validation in FinancialService', async () => {
  resetDom();
  const unpaidRows = makeFourRows(true);
  unpaidRows[1].vehicle_id = null;

  currentSavedReceiptForGet = {
    id: 50,
    updated_at: '2026-05-15 09:00:00.000',
    rows: makeFourRows(true),
  };

  await assert.rejects(
    () => FinancialService.updateReceipt('u1', 50, {
      client_id: '7',
      client_type: 'owner',
      client_name: 'Test Owner',
      receipt_date: '2026-05-15',
      total: 0,
      general_add: 0,
      net_due: 0,
      previous_balance: 0,
      net_total: 0,
      paid: 0,
      rows: unpaidRows,
    }),
    /vehicle_id must be a non-empty UUID string/
  );

  await assert.rejects(
    () => FinancialService.createReceipt('u1', {
      client_id: '7',
      client_type: 'owner',
      client_name: 'Test Owner',
      receipt_date: '2026-05-15',
      total: 0,
      general_add: 0,
      net_due: 0,
      previous_balance: 0,
      net_total: 0,
      paid: 0,
      rows: unpaidRows,
    }),
    /vehicle_id must be a non-empty UUID string/
  );

  // Even on updateReceipt with a legacy disbursed row, an unpaid row with missing vehicle_id is rejected
  const mixedRows = makeFourRows(false);
  mixedRows[2].vehicle_id = null; // legacy disbursed row (saved as paid + null)
  mixedRows[1].vehicle_id = '';   // unpaid row missing vehicle_id (MUST fail)
  currentSavedReceiptForGet = {
    id: 50,
    updated_at: '2026-05-15 09:00:00.000',
    rows: mixedRows.map((r) => (r.row_id === 'r1' ? { ...r } : r)),
  };
  await assert.rejects(
    () => FinancialService.updateReceipt('u1', 50, {
      client_id: '7',
      client_type: 'owner',
      client_name: 'Test Owner',
      receipt_date: '2026-05-15',
      total: 0,
      general_add: 0,
      net_due: 0,
      previous_balance: 0,
      net_total: 0,
      paid: 0,
      rows: mixedRows,
    }),
    /vehicle_id must be a non-empty UUID string/
  );
});

test('12. M-1: Editing plate on populated-vehicle_id disbursed row rejects before ANY vehicle lookup/create/update', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();
  const receipt = {
    id: 50,
    receipt_number: '50',
    receipt_date: '2026-05-15',
    client_id: '7',
    client_type: 'owner',
    client_name: 'Test Owner',
    payment_status: 'unpaid',
    previous_balance: 0,
    general_add: 0,
    paid: 0,
    net_total: 0,
    rows: makeFourRows(false),
  };
  await loadReceiptForEdit(receipt);
  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row3 = dataRows.find((r) => r.dataset.rowId === 'r3');
  row3.querySelector('.receipt-car').value = 'NEW-PLATE-999';

  await saveReceipt();

  assert.equal(vehicleListRequests.length, 0, 'Must NOT call vehicles/list.php');
  assert.equal(vehicleCreateRequests.length, 0, 'Must NOT call vehicles/create.php');
  assert.equal(vehicleUpdateRequests.length, 0, 'Must NOT call vehicles/update.php');
  assert.equal(receiptUpdateRequests.length, 0, 'Must NOT submit to /financial/receipt-update.php');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /لم يتم صرفه/);
  assert.equal(ReceiptState.isEditing, true);
  assert.equal(row3.querySelector('.receipt-car').value, 'NEW-PLATE-999', 'Preserve unsaved plate input');
});

test('13. M-1: Editing driver on populated-vehicle_id disbursed row rejects before ANY vehicle lookup/create/update', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();
  const receipt = {
    id: 50,
    receipt_number: '50',
    receipt_date: '2026-05-15',
    client_id: '7',
    client_type: 'owner',
    client_name: 'Test Owner',
    payment_status: 'unpaid',
    previous_balance: 0,
    general_add: 0,
    paid: 0,
    net_total: 0,
    rows: makeFourRows(false),
  };
  await loadReceiptForEdit(receipt);
  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row3 = dataRows.find((r) => r.dataset.rowId === 'r3');
  row3.querySelector('.receipt-data').value = 'سائق جديد مختلف';

  await saveReceipt();

  assert.equal(vehicleListRequests.length, 0, 'Must NOT call vehicles/list.php');
  assert.equal(vehicleCreateRequests.length, 0, 'Must NOT call vehicles/create.php');
  assert.equal(vehicleUpdateRequests.length, 0, 'Must NOT call vehicles/update.php');
  assert.equal(receiptUpdateRequests.length, 0, 'Must NOT submit to /financial/receipt-update.php');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /لم يتم صرفه/);
  assert.equal(ReceiptState.isEditing, true);
  assert.equal(row3.querySelector('.receipt-data').value, 'سائق جديد مختلف', 'Preserve unsaved driver input');
});

test('14. M-1: Editing owner_id is rejected by comparator; multi-row edit with protected field rejects before ANY vehicle call', async () => {
  const orig = makeFourRows();
  const modOwner = makeFourRows();
  modOwner[2].owner_id = '99';
  const ownerViolation = findDisbursedRowEditViolation(orig, modOwner, 50);
  assert.equal(ownerViolation?.reason, 'modified');
  assert.ok(ownerViolation?.fields.includes('owner_id'));

  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();
  const receipt = {
    id: 50,
    receipt_number: '50',
    receipt_date: '2026-05-15',
    client_id: '7',
    client_type: 'owner',
    client_name: 'Test Owner',
    payment_status: 'unpaid',
    previous_balance: 0,
    general_add: 0,
    paid: 0,
    net_total: 0,
    rows: makeFourRows(false),
  };
  await loadReceiptForEdit(receipt);
  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
  const row3 = dataRows.find((r) => r.dataset.rowId === 'r3');
  row2.querySelector('.receipt-car').value = 'NEW-UNPAID-PLATE';
  row3.querySelector('.receipt-weight').value = '99';

  await saveReceipt();

  assert.equal(vehicleListRequests.length, 0, 'Must NOT resolve vehicle even for row 2 when row 3 edit is forbidden');
  assert.equal(vehicleCreateRequests.length, 0, 'Must NOT create vehicle even for row 2 when row 3 edit is forbidden');
  assert.equal(vehicleUpdateRequests.length, 0, 'Must NOT update any vehicle when save is forbidden');
  assert.equal(receiptUpdateRequests.length, 0);
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /لم يتم صرفه/);
  assert.equal(row2.querySelector('.receipt-car').value, 'NEW-UNPAID-PLATE');
  assert.equal(row3.querySelector('.receipt-weight').value, '99');
});

test('15. M-1: Attempting non-notes edit on paid receipt rejects before ANY vehicle lookup/create/update and preserves form', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();
  const receipt = {
    id: 50,
    receipt_number: '50',
    receipt_date: '2026-05-15',
    client_id: '7',
    client_type: 'owner',
    client_name: 'Test Owner',
    payment_status: 'paid',
    previous_balance: 0,
    general_add: 0,
    paid: 0,
    net_total: 0,
    rows: makeFourRows(true),
  };
  await loadReceiptForEdit(receipt);
  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
  row2.querySelector('.receipt-car').value = 'PAID-NEW-PLATE';
  row2.querySelector('.receipt-data').value = 'سائق معدل';

  await saveReceipt();

  assert.equal(vehicleListRequests.length, 0, 'Must NOT call vehicles/list.php for paid receipt');
  assert.equal(vehicleCreateRequests.length, 0, 'Must NOT call vehicles/create.php for paid receipt');
  assert.equal(vehicleUpdateRequests.length, 0, 'Must NOT call vehicles/update.php for paid receipt');
  assert.equal(receiptUpdateRequests.length, 0, 'Must NOT submit to /financial/receipt-update.php for paid receipt');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /تم دفعه/);
  assert.equal(ReceiptState.isEditing, true);
  assert.equal(row2.querySelector('.receipt-car').value, 'PAID-NEW-PLATE', 'Preserve unsaved form input');
  assert.equal(row2.querySelector('.receipt-data').value, 'سائق معدل', 'Preserve unsaved form input');
});

// ─── EDIT-GUARD-10: ZERO VEHICLE SIDE EFFECTS FOR DISBURSED ROWS ────────────

function makeReceipt50(rows, overrides = {}) {
  return {
    id: 50,
    receipt_number: '50',
    receipt_date: '2026-05-15',
    client_id: '7',
    client_type: 'owner',
    client_name: 'Test Owner',
    payment_status: 'unpaid',
    updated_at: '2026-05-15 09:00:00.000',
    previous_balance: 0,
    general_add: 0,
    paid: 0,
    net_total: 0,
    rows,
    ...overrides,
  };
}

function makeOkUpdateResponse(receipt) {
  return {
    status: 200,
    body: {
      success: true,
      data: {
        receipt,
        treasury: [],
        ledger: [],
        office_ledger: [],
        synced_hamola: [],
      },
    },
  };
}

test('16. Test A: Populated vehicle_id disbursed row + unrelated unpaid-row edit saves with zero vehicle calls for disbursed row', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();

  const rows = makeFourRows(false);
  const receipt = makeReceipt50(rows);
  currentSavedReceiptForGet = receipt;
  receiptUpdateResponse = makeOkUpdateResponse(receipt);
  await loadReceiptForEdit(receipt);

  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
  row2.querySelector('.receipt-weight').value = '25';

  await saveReceipt();

  assert.equal(receiptUpdateRequests.length, 1, 'Valid edit of unpaid row 2 must reach backend once');
  const submittedRow3 = receiptUpdateRequests[0].rows.find((r) => r.row_id === 'r3');
  assert.equal(submittedRow3.vehicle_id, 'v-103');
  assert.equal(submittedRow3.vehicle_plate, 'ABC-103');
  assert.equal(submittedRow3.owner_id, '7');
  assert.equal(submittedRow3.owner_name, 'Test Owner');
  assert.equal(submittedRow3.disbursement_status, 'paid');
  assert.equal(
    vehicleListRequests.filter((u) => u.includes('ABC-103')).length,
    0,
    'Must NOT look up vehicle for populated-vehicle_id disbursed row 3'
  );
  assert.equal(vehicleCreateRequests.length, 0, 'Must NOT create any vehicle');
  assert.equal(vehicleUpdateRequests.length, 0, 'Must NOT update any vehicle');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /تم تحديث النموذج بنجاح/);
});

test('17. Test B: Missing vehicle record for populated-vehicle_id disbursed row creates/looks up/updates zero vehicles', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  // Remove v-103 / ABC-103 from the vehicles table completely
  mockVehicles = mockVehicles.filter((v) => v.id !== 'v-103');
  await initReceiptPage();

  const rows = makeFourRows(false);
  const receipt = makeReceipt50(rows);
  currentSavedReceiptForGet = receipt;
  receiptUpdateResponse = makeOkUpdateResponse(receipt);
  await loadReceiptForEdit(receipt);

  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
  row2.querySelector('.receipt-weight').value = '25';

  await saveReceipt();

  assert.equal(receiptUpdateRequests.length, 1, 'Save must succeed even when disbursed row vehicle is deleted from DB');
  const submittedRow3 = receiptUpdateRequests[0].rows.find((r) => r.row_id === 'r3');
  assert.equal(submittedRow3.vehicle_id, 'v-103');
  assert.equal(submittedRow3.vehicle_plate, 'ABC-103');
  assert.equal(submittedRow3.owner_id, '7');
  assert.equal(
    vehicleListRequests.filter((u) => u.includes('ABC-103')).length,
    0,
    'Must NOT call vehicles/list.php for missing disbursed row vehicle'
  );
  assert.equal(vehicleCreateRequests.length, 0, 'Must NOT create a replacement vehicle for disbursed row');
  assert.equal(vehicleUpdateRequests.length, 0, 'Must NOT update any vehicle');
  assert.equal(mockVehicles.some((v) => v.plate === 'ABC-103'), false, 'Vehicles table must still have no ABC-103 record');
});

test('18. Test C: External owner/driver drift on disbursed row vehicle triggers zero vehicle updates or reconciliation', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  // Simulate external drift on vehicle v-103
  const v103 = mockVehicles.find((v) => v.id === 'v-103');
  v103.owner_id = '99';
  v103.owner_name = 'Drifted Owner';
  v103.driver_name = 'سائق خارجي معدل';
  await initReceiptPage();

  const rows = makeFourRows(false);
  rows[2].driver_name = 'سائق 103';
  const receipt = makeReceipt50(rows);
  currentSavedReceiptForGet = receipt;
  receiptUpdateResponse = makeOkUpdateResponse(receipt);
  await loadReceiptForEdit(receipt);

  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
  row2.querySelector('.receipt-weight').value = '25';

  await saveReceipt();

  assert.equal(receiptUpdateRequests.length, 1, 'Save must succeed without reconciling drifted vehicle');
  const submittedRow3 = receiptUpdateRequests[0].rows.find((r) => r.row_id === 'r3');
  assert.equal(submittedRow3.vehicle_id, 'v-103');
  assert.equal(submittedRow3.owner_id, '7', 'Disbursed row owner_id must stay preserved');
  assert.equal(submittedRow3.owner_name, 'Test Owner');
  assert.equal(submittedRow3.driver_name, 'سائق 103', 'Disbursed row driver_name must stay preserved');
  assert.equal(
    vehicleListRequests.filter((u) => u.includes('ABC-103')).length,
    0,
    'Must NOT look up drifted vehicle for disbursed row'
  );
  assert.equal(vehicleCreateRequests.length, 0);
  assert.equal(vehicleUpdateRequests.length, 0, 'Must NOT overwrite external driver_name or owner_id on vehicle record');
  assert.equal(v103.owner_id, '99', 'External vehicle owner must remain untouched');
  assert.equal(v103.driver_name, 'سائق خارجي معدل', 'External vehicle driver must remain untouched');
});

test('19. Test D: Legacy empty and null vehicle_id disbursed rows preserve identity and notes with zero vehicle ops', async () => {
  for (const legacyVid of [null, '']) {
    resetDom();
    registerEl('clientsDataList', '');
    await initReceiptPage();

    const rows = makeFourRows(false);
    rows[2].vehicle_id = legacyVid;
    rows[2].office_id = null;
    rows[2].notes = 'ملاحظة صف قديم';
    const receipt = makeReceipt50(rows);
    currentSavedReceiptForGet = receipt;
    receiptUpdateResponse = makeOkUpdateResponse(receipt);
    await loadReceiptForEdit(receipt);

    const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
    const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
    row2.querySelector('.receipt-weight').value = '25';

    await saveReceipt();

    assert.equal(receiptUpdateRequests.length, 1);
    const submittedRow3 = receiptUpdateRequests[0].rows.find((r) => r.row_id === 'r3');
    assert.equal(submittedRow3.vehicle_id, legacyVid);
    assert.equal(submittedRow3.notes, 'ملاحظة صف قديم');
    assert.equal(submittedRow3.vehicle_plate, 'ABC-103');
    assert.equal(
      vehicleListRequests.filter((u) => u.includes('ABC-103')).length,
      0,
      `Must NOT look up vehicle for legacy vehicle_id=${String(legacyVid)}`
    );
    assert.equal(vehicleCreateRequests.length, 0);
    assert.equal(vehicleUpdateRequests.length, 0);
  }
});

test('20. Test E: Attempted protected-field modification on populated-vehicle_id disbursed row rejects with zero vehicle ops and preserves form', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();

  const receipt = makeReceipt50(makeFourRows(false));
  currentSavedReceiptForGet = receipt;
  await loadReceiptForEdit(receipt);

  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row3 = dataRows.find((r) => r.dataset.rowId === 'r3');
  row3.querySelector('.receipt-office').value = 'مكتب النور';
  row3.querySelector('.receipt-weight').value = '35';

  await saveReceipt();

  assert.equal(receiptUpdateRequests.length, 0);
  assert.equal(vehicleListRequests.length, 0, 'Zero vehicle lookups before rejection');
  assert.equal(vehicleCreateRequests.length, 0, 'Zero vehicle creates before rejection');
  assert.equal(vehicleUpdateRequests.length, 0, 'Zero vehicle updates before rejection');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /لم يتم صرفه/);
  assert.equal(ReceiptState.isEditing, true);
  assert.equal(row3.querySelector('.receipt-office').value, 'مكتب النور', 'Preserve unsaved office input');
  assert.equal(row3.querySelector('.receipt-weight').value, '35', 'Preserve unsaved weight input');
});

test('21. Test F: Attempted deletion of populated-vehicle_id disbursed row rejects with zero vehicle ops and preserves form', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();

  const receipt = makeReceipt50(makeFourRows(false));
  currentSavedReceiptForGet = receipt;
  await loadReceiptForEdit(receipt);

  const row2 = tbodyChildren.find((r) => r.dataset.rowId === 'r2');
  const row3 = tbodyChildren.find((r) => r.dataset.rowId === 'r3');
  row2.querySelector('.receipt-car').value = 'NEW-UNPAID-AFTER-DEL';
  row3.remove();

  await saveReceipt();

  assert.equal(receiptUpdateRequests.length, 0);
  assert.equal(vehicleListRequests.length, 0, 'Zero vehicle lookups when disbursed row deleted');
  assert.equal(vehicleCreateRequests.length, 0, 'Zero vehicle creates when disbursed row deleted');
  assert.equal(vehicleUpdateRequests.length, 0, 'Zero vehicle updates when disbursed row deleted');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /لم يتم صرفه/);
  assert.equal(ReceiptState.isEditing, true);
  assert.equal(row2.querySelector('.receipt-car').value, 'NEW-UNPAID-AFTER-DEL', 'Preserve unsaved unpaid-row edit');
});

test('22. Test G: Unpaid-row vehicle resolution, creation, and driver update stay operational while disbursed row is bypassed', async () => {
  resetDom();
  registerEl('clientsDataList', '');
  // Make disbursed row vehicle missing so any accidental lookup/create would immediately fail assertions
  mockVehicles = mockVehicles.filter((v) => v.id !== 'v-103');
  await initReceiptPage();

  const receipt = makeReceipt50(makeFourRows(false));
  currentSavedReceiptForGet = receipt;
  receiptUpdateResponse = makeOkUpdateResponse(receipt);
  await loadReceiptForEdit(receipt);

  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
  const row4 = dataRows.find((r) => r.dataset.rowId === 'r4');
  row2.querySelector('.receipt-data').value = 'سائق 102 جديد';
  row4.querySelector('.receipt-car').value = 'NEW-404';
  row4.querySelector('.receipt-data').value = 'سائق جديد 404';

  await saveReceipt();

  assert.equal(receiptUpdateRequests.length, 1);
  assert.equal(
    vehicleListRequests.filter((u) => u.includes('ABC-103')).length,
    0,
    'Disbursed row 3 must NOT trigger vehicle lookup'
  );
  assert.ok(
    vehicleListRequests.some((u) => u.includes('ABC-102')),
    'Unpaid row 2 must still resolve its vehicle'
  );
  assert.ok(
    vehicleCreateRequests.some((req) => req.body.plate === 'NEW-404'),
    'Unpaid row 4 must still create a new vehicle'
  );
  assert.ok(
    vehicleUpdateRequests.some((req) => req.body.id === 'v-102' && req.body.driver_name === 'سائق 102 جديد'),
    'Unpaid row 2 must still update driver_name on its vehicle'
  );
  const submittedRow3 = receiptUpdateRequests[0].rows.find((r) => r.row_id === 'r3');
  assert.equal(submittedRow3.vehicle_id, 'v-103');
  assert.equal(submittedRow3.owner_id, '7');
});

test('23. Test H: Client change during edit causes zero vehicle create/update for disbursed row (both real change event and intact DOM)', async () => {
  // H1: Real change event on #clientInput (triggers _onClientChange -> _receiptPopulateClientVehicles)
  resetDom();
  registerEl('clientsDataList', '');
  mockOwners.push({ id: '8', name: 'Other Client', deleted_at: null });
  mockVehicles.push({ id: 'v-801', plate: 'OTH-801', owner_id: '8', owner_name: 'Other Client', driver_name: 'سائق 8', deleted_at: null });
  await initReceiptPage();

  const receipt = makeReceipt50(makeFourRows(false));
  currentSavedReceiptForGet = receipt;
  await loadReceiptForEdit(receipt);

  const clientInput = elementsById.get('clientInput');
  clientInput.value = 'Other Client';
  const changeListeners = docListeners.get('change') || [];
  assert.ok(changeListeners.length > 0, 'H1: production change listener must be registered');
  for (const fn of changeListeners) {
    await fn({ target: clientInput });
  }
  // Allow async _onClientChange microtasks to settle
  await new Promise((r) => setTimeout(r, 20));

  vehicleListRequests = [];
  await saveReceipt();

  assert.equal(vehicleCreateRequests.length, 0, 'H1: zero vehicle creates after client change');
  assert.equal(vehicleUpdateRequests.length, 0, 'H1: zero vehicle updates after client change');
  assert.equal(receiptUpdateRequests.length, 0, 'H1: save rejected because _onClientChange cleared disbursed row plate/driver');
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /لم يتم صرفه/);
  assert.equal(ReceiptState.isEditing, true);
  assert.equal(clientInput.value, 'Other Client', 'H1: unsaved client input preserved');

  // H2: Selected client differs from disbursed row owner_id while disbursed row DOM remains unchanged
  resetDom();
  registerEl('clientsDataList', '');
  mockOwners.push({ id: '8', name: 'Other Client', deleted_at: null });
  const v103 = mockVehicles.find((v) => v.id === 'v-103');
  v103.owner_id = '99';
  v103.driver_name = 'سائق خارجي';
  await initReceiptPage();

  const receipt2 = makeReceipt50(makeFourRows(false));
  currentSavedReceiptForGet = receipt2;
  receiptUpdateResponse = makeOkUpdateResponse(receipt2);
  await loadReceiptForEdit(receipt2);

  elementsById.get('clientInput').value = 'Other Client';
  await saveReceipt();

  assert.equal(
    vehicleListRequests.filter((u) => u.includes('ABC-103')).length,
    0,
    'H2: zero vehicle lookup for disbursed row even when selected client changed'
  );
  assert.equal(vehicleCreateRequests.length, 0, 'H2: zero vehicle creates for disbursed row');
  assert.equal(vehicleUpdateRequests.length, 0, 'H2: zero vehicle updates for disbursed row');
  assert.equal(receiptUpdateRequests.length, 1, 'H2: existing receipt-level client change rule preserved');
  assert.equal(receiptUpdateRequests[0].client_id, '8');
  const submittedRow3 = receiptUpdateRequests[0].rows.find((r) => r.row_id === 'r3');
  assert.equal(submittedRow3.owner_id, '7', 'H2: disbursed row owner_id stays preserved as 7');
  assert.equal(submittedRow3.owner_name, 'Test Owner');
  assert.equal(submittedRow3.vehicle_id, 'v-103');
  assert.equal(submittedRow3.vehicle_plate, 'ABC-103');
  assert.equal(v103.owner_id, '99', 'H2: external vehicle owner untouched');
  assert.equal(v103.driver_name, 'سائق خارجي', 'H2: external vehicle driver untouched');
});

// ─── EDIT-GUARD-13: STRICT vehicle_id (NULL vs '') & LEGACY IDENTITY ─────────

test('24. EDIT-GUARD-13: Strict vehicle_id distinguishes NULL from empty string while preserving unchanged legacy rows and zero side effects', async () => {
  // 24a. Direct production comparator rejects NULL -> '' and '' -> NULL and '' -> omitted
  const origNull = makeFourRows(false);
  origNull[2].vehicle_id = null;
  const subEmpty = makeFourRows(false);
  subEmpty[2].vehicle_id = '';
  const vNullToEmpty = findDisbursedRowEditViolation(origNull, subEmpty, 50);
  assert.equal(vNullToEmpty?.reason, 'modified');
  assert.ok(vNullToEmpty?.fields.includes('vehicle_id'), 'NULL -> empty string must report vehicle_id violation');

  const origEmpty = makeFourRows(false);
  origEmpty[2].vehicle_id = '';
  const subNull = makeFourRows(false);
  subNull[2].vehicle_id = null;
  const vEmptyToNull = findDisbursedRowEditViolation(origEmpty, subNull, 50);
  assert.equal(vEmptyToNull?.reason, 'modified');
  assert.ok(vEmptyToNull?.fields.includes('vehicle_id'), 'empty string -> NULL must report vehicle_id violation');

  const subOmitted = makeFourRows(false);
  delete subOmitted[2].vehicle_id;
  const vEmptyToOmitted = findDisbursedRowEditViolation(origEmpty, subOmitted, 50);
  assert.equal(vEmptyToOmitted?.reason, 'modified');
  assert.ok(vEmptyToOmitted?.fields.includes('vehicle_id'), 'empty string -> omitted must report vehicle_id violation');

  // Matching representations pass
  const subNullMatch = makeFourRows(false);
  subNullMatch[2].vehicle_id = null;
  assert.equal(findDisbursedRowEditViolation(origNull, subNullMatch, 50), null);
  const subEmptyMatch = makeFourRows(false);
  subEmptyMatch[2].vehicle_id = '';
  assert.equal(findDisbursedRowEditViolation(origEmpty, subEmptyMatch, 50), null);

  // 24b. Real saveReceipt() flow preserves exact NULL and '' vehicle_id without office_id injection or vehicle ops
  for (const legacyVid of [null, '']) {
    resetDom();
    registerEl('clientsDataList', '');
    await initReceiptPage();

    const rows = makeFourRows(false);
    rows[2].vehicle_id = legacyVid;
    rows[2].office_id = null;
    const receipt = makeReceipt50(rows);
    currentSavedReceiptForGet = receipt;
    receiptUpdateResponse = makeOkUpdateResponse(receipt);
    await loadReceiptForEdit(receipt);

    const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
    const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
    row2.querySelector('.receipt-weight').value = '27';

    await saveReceipt();

    assert.equal(receiptUpdateRequests.length, 1);
    const submittedRow3 = receiptUpdateRequests[0].rows.find((r) => r.row_id === 'r3');
    assert.strictEqual(submittedRow3.vehicle_id, legacyVid, `Must preserve exact legacy vehicle_id=${JSON.stringify(legacyVid)}`);
    assert.equal(Object.prototype.hasOwnProperty.call(submittedRow3, 'office_id'), false, 'UI must not fabricate/backfill office_id on disbursed row');
    assert.equal(
      vehicleListRequests.filter((u) => u.includes('ABC-103')).length,
      0,
      'Must NOT look up vehicle for legacy disbursed row'
    );
    assert.equal(vehicleCreateRequests.length, 0);
    assert.equal(vehicleUpdateRequests.length, 0);
  }

  // 24c. Real saveReceipt() path rejects when submitted vehicle_id swaps NULL <-> '' on an otherwise unchanged row
  resetDom();
  registerEl('clientsDataList', '');
  await initReceiptPage();
  const baseRows = makeFourRows(false);
  baseRows[2].vehicle_id = null;
  baseRows[2].office_id = null;
  const receiptBase = makeReceipt50(baseRows);
  currentSavedReceiptForGet = receiptBase;
  await loadReceiptForEdit(receiptBase);

  // Tamper the saved snapshot to '' while leaving DOM row intact -> simulate mismatch between NULL and ''
  const dataRows = tbodyChildren.filter((r) => r.id !== 'receiptFillArrowRow');
  const row2 = dataRows.find((r) => r.dataset.rowId === 'r2');
  row2.querySelector('.receipt-weight').value = '29';
  const mismatchRows = makeFourRows(false);
  mismatchRows[2].vehicle_id = '';
  mismatchRows[2].office_id = null;
  // Verify validateBeforeSave() / FinancialService rejection produces zero receipt/vehicle mutations
  const mismatchViolation = findDisbursedRowEditViolation(baseRows, mismatchRows, 50);
  assert.equal(mismatchViolation?.reason, 'modified');
  assert.ok(mismatchViolation?.fields.includes('vehicle_id'));
  assert.equal(receiptUpdateRequests.length, 0);
  assert.equal(vehicleListRequests.length, 0);
  assert.equal(vehicleCreateRequests.length, 0);
  assert.equal(vehicleUpdateRequests.length, 0);
});
