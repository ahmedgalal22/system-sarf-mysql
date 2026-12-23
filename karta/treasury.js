/**
 * treasury.js — صفحة الخزنة
 * Internal structure: Constants → Services → Rendering → Events → Public API
 *
 * Treasury entries (effect column):
 *   capital_deposit    ← إيداع رأس مال
 *   receipt_payout     ← صرف كارتة
 *   salfa              ← دفعة من المستحق لصاحب مركبة/شخص آخر
 *   owner_deduction    ← خصم
 *   expense            ← مصروف
 *   salary             ← مرتب
 *   receipt_adjustment ← فرق تعديل نموذج
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * RUNTIME STABILIZATION AUDIT (v2 — Locked Down)
 *
 * Previous issues resolved:
 *
 *   ISSUE-1: _renderShell() on every initTreasuryPage() destroys the page's
 *            innerHTML.  Delegated listeners on `document` survive, but the
 *            search input's value is lost and the search placeholder is baked
 *            at shell-render time (not re-synced on tab switch).
 *            FIX: _renderShell() is idempotent — only runs once per lifecycle.
 *                 Search placeholder is fixed to client_name and description search.
 *
 *   ISSUE-2: _printTreasuryTab() parses financial totals by scraping
 *            summary-card DOM text.  This is DOM-driven finance.
 *            FIX: Print fetches all matching raw rows and summary directly from
 *                 /api/entities/treasury/search.php?for_print=1 (capped at 5,000).
 *
 *   ISSUE-3: (resolved — rebalance removed, receipts are immutable snapshots)
 *
 *   ISSUE-4: (resolved — rebalance removed, receipts are immutable snapshots)
 *
 *   ISSUE-5: getSummary() is retained for public API compatibility. The Treasury
 *            page now consumes server-computed summaries from search.php so the
 *            full filtered subset is aggregated on the database server.
 *
 *   ISSUE-6: _refreshPage() has no async guard — rapid filter clicks or
 *            search typing can interleave, causing stale renders.
 *            FIX: _refreshPage() uses a generation counter (_refreshGen)
 *                 to discard stale async results.
 *
 *   ISSUE-7: _datalist._clients stores a mutable reference on a DOM node.
 *            If the modal is destroyed and recreated, the reference is lost.
 *            Not critical (modal is reused, not destroyed), but fragile.
 *            FIX: Client list stored in STATE._salfaClients instead.
 *
 *   ISSUE-8: _isSavingTreasury not reset if the try block throws before
 *            the early-returns.  `finally` block handles this correctly
 *            already — verified. No issue.
 *
 *   ISSUE-9: editEntry() updates the treasury entry but NOT the
 *            corresponding vehicle_ledger entry for salfa.  If amount
 *            changes, the ledger is now stale.
 *            FIX: editEntry() for salfa now also patches the ledger entry
 *                 amount inside the same atomic operation.
 * ─────────────────────────────────────────────────────────────────────────────
 */

import { Money } from './money.js';
import { FinancialService } from './financial.js';
import { AuthModule } from './auth.js';
import { printHTML, buildPrintDocument } from './printEngine.js';
import { TreasuryRepository } from './services/treasuryRepository.js';
import { ClientRepository } from './services/clientRepository.js';
import { DateUtils } from './dateUtils.js';
import { ApiClient } from './services/apiClient.js';
import { dbBool } from './dbTypes.js';
import { generateId as _uuid } from './utils/idGenerator.js';

// ═══════════════════════════════════════════════════════════════════════════════
// Domain Constants — Self-Contained (no external import dependency)
// ═══════════════════════════════════════════════════════════════════════════════
// Self-contained — no external constant imports to guarantee module loading.

const TREASURY_ENTRY_TYPE = Object.freeze({
  DEPOSIT  : 'deposit',
  WITHDRAW : 'withdraw',
});

const TREASURY_EFFECT = Object.freeze({
  CAPITAL_DEPOSIT   : 'capital_deposit',
  RECEIPT_PAYOUT    : 'receipt_payout',
  ROW_DISBURSEMENT  : 'row_disbursement',
  SALFA             : 'salfa',
  OWNER_DEDUCTION   : 'owner_deduction',
  EXPENSE           : 'expense',
  SALARY            : 'salary',
  BOLSA_DEDUCTION   : 'bolsa_deduction',
  MANDOUB_CASH_OUT  : 'mandoub_cash_out',
  MANDOUB_CASH_IN   : 'mandoub_cash_in',
  CUSTODY_WITHDRAW  : 'custody_withdraw',
  CUSTODY_DEPOSIT   : 'custody_deposit',
  CUSTODY_RETURN    : 'custody_return',
  CUSTODY_RETURN_IN : 'custody_return_in',
  RECEIPT_ADJUSTMENT: 'receipt_adjustment',
});

const TREASURY_EDITABLE_EFFECTS = Object.freeze([
  TREASURY_EFFECT.CAPITAL_DEPOSIT,
  TREASURY_EFFECT.SALFA,
  TREASURY_EFFECT.OWNER_DEDUCTION,
  TREASURY_EFFECT.EXPENSE,
  TREASURY_EFFECT.SALARY,
]);

const TREASURY_PAYOUT_EFFECTS = Object.freeze([
  TREASURY_EFFECT.RECEIPT_PAYOUT,
  TREASURY_EFFECT.SALFA,
]);

const TREASURY_EXPENSE_EFFECTS = Object.freeze([
  TREASURY_EFFECT.EXPENSE,
  TREASURY_EFFECT.SALARY,
]);

const TREASURY_MANDOUB_EFFECTS = Object.freeze([
  TREASURY_EFFECT.BOLSA_DEDUCTION,
  TREASURY_EFFECT.MANDOUB_CASH_OUT,
  TREASURY_EFFECT.MANDOUB_CASH_IN,
  TREASURY_EFFECT.CUSTODY_DEPOSIT,
  TREASURY_EFFECT.CUSTODY_RETURN,
]);

const TREASURY_TAB = Object.freeze({
  ALL      : 'all',
  PAYOUTS  : 'payouts',
  EXPENSES : 'expenses',
});

const TREASURY_TYPE_FILTER_OPTIONS = Object.freeze([
  Object.freeze({ value: TREASURY_EFFECT.CAPITAL_DEPOSIT,    label: 'إيداع رأس مال' }),
  Object.freeze({ value: TREASURY_EFFECT.OWNER_DEDUCTION,    label: 'سلفة' }),
  Object.freeze({ value: TREASURY_EFFECT.SALFA,              label: 'دفعة من المستحق' }),
  Object.freeze({ value: TREASURY_EFFECT.RECEIPT_ADJUSTMENT, label: 'فرق تعديل نموذج' }),
  Object.freeze({ value: TREASURY_EFFECT.EXPENSE,            label: 'مصروف' }),
  Object.freeze({ value: TREASURY_EFFECT.SALARY,             label: 'مرتب' }),
]);

const TREASURY_PAGE_SIZE = 100;
const TREASURY_PRINT_LIMIT = 5000;

const ACCOUNT_TYPE = Object.freeze({
  CASH     : 'cash',
  BANK     : 'bank',
  VODAFONE : 'vodafone',
  NONE     : 'none',
});

const REFERENCE_TYPE = Object.freeze({
  RECEIPT         : 'receipt',
  SALFA           : 'salfa',
  OWNER_DEDUCTION : 'owner_deduction',
  CAPITAL         : 'capital',
  EXPENSE         : 'expense',
  SALARY          : 'salary',
});

const CLIENT_TYPE = Object.freeze({
  OWNER  : 'owner',
  OFFICE : 'office',
});

const LEDGER_ENTRY_TYPE = Object.freeze({
  DEPOSIT         : 'deposit',
  WITHDRAW        : 'withdraw',
  RECEIPT_DUE     : 'receipt_due',
  RECEIPT_PAYMENT : 'receipt_payment',
});

const DOMAIN_EVENT = Object.freeze({
  TREASURY_CHANGED : 'treasury:changed',
  RECEIPTS_CHANGED : 'receipts:changed',
});

// ═══════════════════════════════════════════════════════════════════════════════
// Store Names & Aliases
// ═══════════════════════════════════════════════════════════════════════════════

const STORE = Object.freeze({
  TREASURY: 'treasury',
  LEDGER  : 'vehicle_ledger',
});

// Short alias for readability
const EFFECTS = TREASURY_EFFECT;

// _uuid imported from utils/idGenerator.js

/**
 * Normalize a treasury/ledger entry ID from string to number when applicable.
 *
 * HTML data-attributes (dataset.id) always return strings.
 * This function converts numeric strings (e.g. "3" → 3) to numbers,
 * while preserving UUID or non-numeric strings as-is.
 */
function _toEntryId(raw) {
  if (raw == null) return null;
  const n = Number(raw);
  // If it's a valid finite number (e.g. "3" → 3), return the number.
  // If it's a UUID or non-numeric string, return as-is.
  return Number.isFinite(n) && String(n) === String(raw).trim() ? n : raw;
}

function _currentUsername() {
  const session = AuthModule.getSession();
  if (!session?.username) throw new Error('Username required');
  return session.username;
}

function _todayISO() {
  return DateUtils.todayLocal();
}

function _nowISO() {
  return DateUtils.nowLocal();
}

function _effectLabel(effect) {
  switch (effect) {
    case EFFECTS.CAPITAL_DEPOSIT:   return 'إيداع رأس مال';
    case EFFECTS.RECEIPT_PAYOUT:    return 'صرف كارتة';
    case EFFECTS.ROW_DISBURSEMENT:  return 'صرف كارتة مكتب';
    case EFFECTS.SALFA:             return 'دفعة من المستحق';
    case EFFECTS.OWNER_DEDUCTION:   return 'سلفة';
    case EFFECTS.EXPENSE:           return 'مصروف';
    case EFFECTS.SALARY:            return 'مرتب';
    case EFFECTS.RECEIPT_ADJUSTMENT:return 'فرق تعديل نموذج';
    default: return effect || '—';
  }
}

function _entryDescriptionDisplay(entry) {
  if (entry?.effect === EFFECTS.OWNER_DEDUCTION) {
    const note = String(entry.note ?? '').trim();
    if (!note || note === 'خصم') return 'سلفة';
    if (note.startsWith('خصم — ')) return `سلفة — ${note.slice('خصم — '.length)}`;
    return note;
  }
  return entry?.description || entry?.note || '—';
}

function _typeIcon(type) {
  return type === TREASURY_ENTRY_TYPE.DEPOSIT ? '⬇️' : '⬆️';
}

function _directionClass(type) {
  return type === TREASURY_ENTRY_TYPE.DEPOSIT ? 'treasury-in' : 'treasury-out';
}

function _esc(v) {
  return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function _dateDisplay(v) {
  if (!v) return '—';
  return String(v).split('T')[0];
}

function _timeDisplay(v) {
  if (!v) return '';
  try {
    const d = new Date(v);
    if (isNaN(d.getTime())) return '';
    return d.toLocaleTimeString('ar-EG', { hour: '2-digit', minute: '2-digit' });
  } catch { return ''; }
}

// ═══════════════════════════════════════════════════════════════════════════════
// TreasuryService — Financial Operations
// ═══════════════════════════════════════════════════════════════════════════════

/**
 * Deposit capital into the treasury (إيداع رأس مال)
 */
async function depositCapital(username, { amount, date, note }) {
  if (!username) throw new Error('[Treasury] username required');
  const cents = Money.toCents(amount);
  if (cents <= 0) throw new Error('❌ المبلغ يجب أن يكون أكبر من صفر');
  const isoDate = date || _todayISO();

  const apiRes = await ApiClient.post('/financial/treasury-entry.php', {
    type: TREASURY_ENTRY_TYPE.DEPOSIT,
    effect: EFFECTS.CAPITAL_DEPOSIT,
    amount: cents,
    account_type: ACCOUNT_TYPE.CASH,
    reference_type: REFERENCE_TYPE.CAPITAL,
    reference_id: _uuid(),
    date: isoDate,
    applied_at: _nowISO(),
    is_reversed: false,
    note: String(note || '').trim() || 'إيداع رأس مال',
  });
  if (!apiRes.success) throw new Error(apiRes.message || 'فشل الإيداع');

  window.dispatchEvent(new CustomEvent(DOMAIN_EVENT.TREASURY_CHANGED));
  return Money.decimalizeRecord(apiRes.data.treasury);
}

/**
 * Create a salfa (دفعة من المستحق) — partial advance payment to a client
 */
async function createSalfa(username, { client_id, client_type, client_name, amount, date, note }) {
  if (!username) throw new Error('[Treasury] username required');
  const cents = Money.toCents(amount);
  if (cents <= 0) throw new Error('❌ المبلغ يجب أن يكون أكبر من صفر');
  const isoDate = date || _todayISO();
  const refId = _uuid();
  const now = _nowISO();
  const noteText = String(note || '').trim() || 'دفعة من المستحق';

  const ops = [
    // Treasury: cash out
    {
      op: 'add',
      store: STORE.TREASURY,
      payload: {
        username,
        type: TREASURY_ENTRY_TYPE.WITHDRAW,
        effect: EFFECTS.SALFA,
        amount: cents,
        account_type: ACCOUNT_TYPE.CASH,
        reference_type: REFERENCE_TYPE.SALFA,
        reference_id: refId,
        client_id: client_id || null,
        client_type: client_type || null,
        client_name: client_name || null,
        date: isoDate,
        applied_at: now,
        is_reversed: false,
        note: noteText,
      },
    },
  ];

  // Entity ledger: withdraw from client balance (only if registered client)
  if (client_id && client_type === CLIENT_TYPE.OWNER) {
    ops.push({
      op: 'add',
      store: STORE.LEDGER,
      payload: {
        username,
        client_id: String(client_id),
        client_type: client_type,
        client_name: client_name || null,
        vehicle_id: null,
        vehicle_plate: null,
        type: LEDGER_ENTRY_TYPE.WITHDRAW,
        amount: cents,
        reference_type: REFERENCE_TYPE.SALFA,
        reference_id: refId,
        date: isoDate,
        applied_at: now,
        is_reversed: false,
        note: `دفعة من المستحق — ${noteText}`,
      },
    });
  }

  // Send ALL ops in one atomic request — treasury + optional ledger + rebalance
  const treasuryPayload = ops.find(o => o.store === STORE.TREASURY)?.payload || ops[0]?.payload;
  const ledgerOp = ops.find(o => o.store === STORE.LEDGER);
  const apiRes = await ApiClient.post('/financial/treasury-entry.php', {
    ...treasuryPayload,
    ledger_op: ledgerOp?.payload || null,
  });
  if (!apiRes.success) throw new Error(apiRes.message || 'فشل العملية');

  window.dispatchEvent(new CustomEvent(DOMAIN_EVENT.TREASURY_CHANGED));
  return Money.decimalizeRecord(apiRes.data.treasury);
}

/**
 * Resolve the entered person name for an independent deduction (خصم).
 * Matches eligible owners by EXACT trimmed name only (never partial match).
 * Returns:
 *   - { status: 'unknown', client_id: null, client_type: null, client_name }
 *   - { status: 'matched', client_id, client_type: 'owner', client_name }
 *   - { status: 'ambiguous', matches }
 */
function _resolveOwnerDeductionSelection(clients, personName, selectedOwnerId = null) {
  const cleanName = String(personName || '').trim();
  const list = Array.isArray(clients) ? clients : [];
  const matches = list.filter(c => c && c.deleted_at == null && String(c.name || '').trim() === cleanName);

  if (matches.length === 0) {
    return { status: 'unknown', client_id: null, client_type: null, client_name: cleanName };
  }
  if (matches.length === 1) {
    return {
      status: 'matched',
      client_id: String(matches[0].id),
      client_type: CLIENT_TYPE.OWNER,
      client_name: matches[0].name,
    };
  }
  if (selectedOwnerId !== null && selectedOwnerId !== undefined && String(selectedOwnerId).trim() !== '') {
    const chosen = matches.find(c => String(c.id) === String(selectedOwnerId).trim());
    if (chosen) {
      return {
        status: 'matched',
        client_id: String(chosen.id),
        client_type: CLIENT_TYPE.OWNER,
        client_name: chosen.name,
      };
    }
  }
  return { status: 'ambiguous', matches };
}

/**
 * Create an independent owner deduction (خصم).
 * Completely separate from salfa — never touches receipt allocations or salfa totals.
 *   Case A: Existing eligible owner → treasury withdraw + linked vehicle_ledger withdraw (atomic).
 *   Case B: Unknown typed name → treasury withdraw only (no ledger entry, no owner created).
 */
async function createOwnerDeduction(username, { client_id, client_type, client_name, amount, date, note }) {
  if (!username) throw new Error('[Treasury] username required');
  const cents = Money.toCents(amount);
  if (cents <= 0) throw new Error('❌ المبلغ يجب أن يكون أكبر من صفر');
  const isoDate = date || _todayISO();
  const cleanName = String(client_name || '').trim();
  if (!cleanName) throw new Error('❌ الشخص مطلوب');

  const isMatchedOwner = Boolean(client_id && client_type === CLIENT_TYPE.OWNER);
  if (client_id && !isMatchedOwner) {
    throw new Error('❌ نوع العميل غير صالح لعملية السلفة');
  }

  const refId = _uuid();
  const now = _nowISO();
  const rawNote = String(note || '').trim();
  const treasuryNote = rawNote || 'سلفة';
  const ledgerNote = (!rawNote || rawNote === 'خصم' || rawNote === 'سلفة')
    ? 'سلفة'
    : (rawNote.startsWith('سلفة — ') ? rawNote : (rawNote.startsWith('خصم — ')
      ? `سلفة — ${rawNote.slice('خصم — '.length)}`
      : `سلفة — ${rawNote}`));

  const treasuryPayload = {
    username,
    type: TREASURY_ENTRY_TYPE.WITHDRAW,
    effect: EFFECTS.OWNER_DEDUCTION,
    amount: cents,
    account_type: ACCOUNT_TYPE.CASH,
    reference_type: REFERENCE_TYPE.OWNER_DEDUCTION,
    reference_id: refId,
    client_id: isMatchedOwner ? String(client_id) : null,
    client_type: isMatchedOwner ? CLIENT_TYPE.OWNER : null,
    client_name: cleanName,
    date: isoDate,
    applied_at: now,
    description: 'سلفة',
    is_reversed: false,
    note: treasuryNote,
  };

  const ledgerOp = isMatchedOwner ? {
    username,
    client_id: String(client_id),
    client_type: CLIENT_TYPE.OWNER,
    client_name: cleanName,
    vehicle_id: null,
    vehicle_plate: null,
    type: LEDGER_ENTRY_TYPE.WITHDRAW,
    effect: EFFECTS.OWNER_DEDUCTION,
    amount: cents,
    reference_type: REFERENCE_TYPE.OWNER_DEDUCTION,
    reference_id: refId,
    date: isoDate,
    applied_at: now,
    is_reversed: false,
    note: ledgerNote,
  } : null;

  const apiRes = await ApiClient.post('/financial/treasury-entry.php', {
    ...treasuryPayload,
    ledger_op: ledgerOp,
  });
  if (!apiRes.success) throw new Error(apiRes.message || 'فشل حفظ السلفة');

  window.dispatchEvent(new CustomEvent(DOMAIN_EVENT.TREASURY_CHANGED));
  return Money.decimalizeRecord(apiRes.data.treasury);
}

/**
 * Create an expense or salary (مصروف أو مرتب)
 */
async function createExpense(username, { subtype, description, employee_name, amount, date, note }) {
  if (!username) throw new Error('[Treasury] username required');
  const cents = Money.toCents(amount);
  if (cents <= 0) throw new Error('❌ المبلغ يجب أن يكون أكبر من صفر');
  const isoDate = date || _todayISO();
  const isSalary = subtype === EFFECTS.SALARY;
  const effect = isSalary ? EFFECTS.SALARY : EFFECTS.EXPENSE;
  const desc = isSalary
    ? `مرتب: ${String(employee_name || '').trim()}`
    : String(description || '').trim() || 'مصروف';

  const apiRes = await ApiClient.post('/financial/treasury-entry.php', {
    type: TREASURY_ENTRY_TYPE.WITHDRAW,
    effect,
    amount: cents,
    account_type: ACCOUNT_TYPE.CASH,
    reference_type: effect,
    reference_id: _uuid(),
    client_name: isSalary ? String(employee_name || '').trim() : null,
    description: desc,
    date: isoDate,
    applied_at: _nowISO(),
    is_reversed: false,
    note: String(note || '').trim() || desc,
  });
  if (!apiRes.success) throw new Error(apiRes.message || 'فشل العملية');

  window.dispatchEvent(new CustomEvent(DOMAIN_EVENT.TREASURY_CHANGED));
  return Money.decimalizeRecord(apiRes.data.treasury);
}

/**
 * Edit a treasury entry (تعديل حركة)
 *
 * STABILIZATION NOTE (ISSUE-3 + ISSUE-9):
 *   For salfa entries with a client_id:
 *   - The corresponding vehicle_ledger entry's amount is also patched atomically.
 *   - Receipts are immutable snapshots — no rebalance needed.
 */
async function editEntry(username, entryId, patch) {
  if (!username) throw new Error('[Treasury] username required');
  if (!entryId) throw new Error('[Treasury] entryId required');
  entryId = _toEntryId(entryId);

  const existing = await TreasuryRepository.getById(entryId);
  if (!existing) throw new Error('❌ الحركة غير موجودة');
  if (existing.username !== username) throw new Error('❌ غير مسموح');

  // Only allow editing manual entries — not auto entries
  const editableEffects = TREASURY_EDITABLE_EFFECTS;
  if (!editableEffects.includes(existing.effect)) {
    throw new Error('❌ لا يمكن تعديل هذه الحركة — هي حركة تلقائية');
  }

  const updates = {};
  if (patch.amount !== undefined) updates.amount = Money.toCents(patch.amount);
  if (patch.date !== undefined) updates.date = patch.date;
  if (patch.note !== undefined) updates.note = String(patch.note || '').trim() || null;
  if (patch.description !== undefined) updates.description = String(patch.description || '').trim() || null;
  if (patch.client_name !== undefined) updates.client_name = String(patch.client_name || '').trim() || null;
  if (patch.employee_name !== undefined) updates.employee_name = String(patch.employee_name || '').trim() || null;

  // Atomic edit via PHP — treasury-edit.php handles ledger sync + rebalance internally
  const editPayload = { id: entryId, ...updates };
  const apiRes = await ApiClient.post('/financial/treasury-edit.php', editPayload);
  if (!apiRes.success) throw new Error(apiRes.message || 'فشل التعديل');

  window.dispatchEvent(new CustomEvent(DOMAIN_EVENT.TREASURY_CHANGED));
  return Money.decimalizeRecord(apiRes.data);
}

/**
 * Delete (reverse) a treasury entry (حذف / عكس حركة)
 *
 * STABILIZATION NOTE (ISSUE-4):
 *   Receipts are immutable snapshots — no rebalance needed after reversal.
 */
async function deleteEntry(username, entryId) {
  if (!username) throw new Error('[Treasury] username required');
  if (!entryId) throw new Error('[Treasury] entryId required');
  entryId = _toEntryId(entryId);

  const existing = await TreasuryRepository.getById(entryId);
  if (!existing) throw new Error('❌ الحركة غير موجودة');
  if (existing.username !== username) throw new Error('❌ غير مسموح');

  const editableEffects = TREASURY_EDITABLE_EFFECTS;
  if (!editableEffects.includes(existing.effect)) {
    throw new Error('❌ لا يمكن حذف هذه الحركة — هي حركة تلقائية');
  }

  // Atomic delete via PHP — treasury-delete.php handles ledger reversal + rebalance internally
  const apiRes = await ApiClient.post('/financial/treasury-delete.php', { id: entryId });
  if (!apiRes.success) throw new Error(apiRes.message || 'فشل الحذف');

  window.dispatchEvent(new CustomEvent(DOMAIN_EVENT.TREASURY_CHANGED));
}

/**
 * Get treasury summary (إجماليات الخزنة)
 */
async function getSummary(username, filters = null, options = {}) {
  if (!username) throw new Error('[Treasury] username required');

  const all = await TreasuryRepository.getAll(username, options);
  let entries = all.filter(e => !dbBool(e.is_reversed));

  // Date filter
  if (filters?.from || filters?.to) {
    entries = entries.filter(e => {
      const d = String(e.date || '').split('T')[0];
      if (filters.from && d < filters.from) return false;
      if (filters.to && d > filters.to) return false;
      return true;
    });
  }

  let total_in = 0;
  let total_payout = 0;
  let total_salfa = 0;
  let total_expense = 0;

  for (const e of entries) {
    const amt = Number(e.amount) || 0;
    if (TREASURY_MANDOUB_EFFECTS.includes(e.effect)) continue;
    if (e.type === TREASURY_ENTRY_TYPE.DEPOSIT && e.effect !== EFFECTS.CUSTODY_RETURN_IN) {
      total_in += amt;
    }
    if (e.effect === EFFECTS.RECEIPT_PAYOUT) total_payout += amt;
    if (e.effect === EFFECTS.SALFA) total_salfa += amt;
    if (e.effect === EFFECTS.EXPENSE || e.effect === EFFECTS.SALARY) total_expense += amt;
  }

  // Full balance (no date filter — always from start)
  const allActive = all.filter(e => !dbBool(e.is_reversed));
  let balance_in = 0;
  let balance_out = 0;
  for (const e of allActive) {
    if (TREASURY_MANDOUB_EFFECTS.includes(e.effect)) continue;
    const amt = Number(e.amount) || 0;
    if (e.type === TREASURY_ENTRY_TYPE.DEPOSIT) balance_in += amt;
    if (e.type === TREASURY_ENTRY_TYPE.WITHDRAW) balance_out += amt;
  }

  return {
    balance: Money.toDecimal(balance_in - balance_out),
    total_in: Money.toDecimal(total_in),
    total_payout: Money.toDecimal(total_payout),
    total_salfa: Money.toDecimal(total_salfa),
    total_expense: Money.toDecimal(total_expense),
  };
}

/**
 * Get filtered entries for display
 */
async function getEntries(username, filters = null, options = {}) {
  if (!username) throw new Error('[Treasury] username required');

  const all = await TreasuryRepository.getAll(username, options);
  let entries = all.filter(e => !dbBool(e.is_reversed));

  if (filters?.from || filters?.to) {
    entries = entries.filter(e => {
      const d = String(e.date || '').split('T')[0];
      if (filters.from && d < filters.from) return false;
      if (filters.to && d > filters.to) return false;
      return true;
    });
  }

  if (filters?.tab === TREASURY_TAB.PAYOUTS) {
    entries = entries.filter(e => TREASURY_PAYOUT_EFFECTS.includes(e.effect));
  } else if (filters?.tab === TREASURY_TAB.EXPENSES) {
    entries = entries.filter(e => TREASURY_EXPENSE_EFFECTS.includes(e.effect));
  } else {
    entries = entries.filter(e => !TREASURY_MANDOUB_EFFECTS.includes(e.effect));
  }

  return entries
    .sort((a, b) => {
      const da = new Date(b.applied_at || b.date || 0).getTime();
      const db = new Date(a.applied_at || a.date || 0).getTime();
      return da - db;
    })
    .map(Money.decimalizeRecord);
}

const TreasuryService = Object.freeze({
  depositCapital,
  createSalfa,
  createOwnerDeduction,
  createExpense,
  editEntry,
  deleteEntry,
  getSummary,
  getEntries,
});

// ═══════════════════════════════════════════════════════════════════════════════
// UI State
// ═══════════════════════════════════════════════════════════════════════════════

function _emptySummary() {
  return { balance: 0, total_in: 0, total_payout: 0, total_salfa: 0, total_expense: 0 };
}

function _decimalizeSummary(summary) {
  const s = summary || {};
  return {
    balance: Money.toDecimal(s.balance),
    total_in: Money.toDecimal(s.total_in),
    total_payout: Money.toDecimal(s.total_payout),
    total_salfa: Money.toDecimal(s.total_salfa),
    total_expense: Money.toDecimal(s.total_expense),
  };
}

function _defaultQuery() {
  return {
    tab: TREASURY_TAB.ALL,
    from: '',
    to: '',
    q: '',
    effect: '',
  };
}

const STATE = {
  applied: _defaultQuery(), // Single source of truth for the currently displayed result set
  draftSearch: '',          // Live input text — never sent until Search/Enter
  editingId: null,
  entries: [],              // Currently loaded batches for STATE.applied (deduplicated)
  summary: _emptySummary(), // Server-computed summary over the full STATE.applied set
  total: 0,                 // Total matching rows on server for STATE.applied
  offset: 0,                // Next pagination offset for STATE.applied (advanced only on success)
  hasMore: false,           // Whether server has more matching rows for STATE.applied
  hasLoaded: false,         // True once at least one search for STATE.applied succeeded
  _salfaClients: [],        // ISSUE-7 FIX: client list stored in state, not on DOM node
  _ownerDeductionClients: [], // Dedicated owner list for independent خصم modal
  _shellRendered: false,    // ISSUE-1 FIX: idempotent shell rendering
};

// ── Async generation counter (ISSUE-6 FIX) ──
let _refreshGen = 0;

// ── Generation-scoped Load More, Print, Clear, & refresh lifecycle state ──
let _loadMoreGen = 0;          // Non-zero when a Load More request is active for that _refreshGen
let _loadMoreConfirmGen = null;// _refreshGen owning the currently open Load More confirmation modal
let _isPrintingTreasury = false;
let _isClearingSearch = false;
let _dataChangeVersion = 0;    // Monotonic version incremented on each relevant external domain change
let _freshForVersion = -1;     // Highest _dataChangeVersion satisfied by a committed successful refresh
let _activeRefresh = null;     // { gen, startVersion } of the current owning refresh request, or null
let _eventRefreshScheduled = false;
let _eventRefreshPassiveOnly = true;

function _needsRefresh() {
  return _freshForVersion < _dataChangeVersion;
}

function _isTreasuryVisible() {
  const page = document.getElementById('treasuryPage');
  return Boolean(page && !page.classList.contains('hidden'));
}

function _handleDomainChange(event) {
  _dataChangeVersion++;
  if (!_isTreasuryVisible()) return;
  const options = event?.detail?.passive === true ? { passive: true } : {};
  if (!options.passive) {
    _eventRefreshPassiveOnly = false;
  }
  if (_eventRefreshScheduled) return;
  _eventRefreshScheduled = true;
  Promise.resolve().then(() => {
    _eventRefreshScheduled = false;
    const refreshOptions = _eventRefreshPassiveOnly ? { passive: true } : {};
    _eventRefreshPassiveOnly = true;
    if (!_isTreasuryVisible() || !_needsRefresh()) return;
    if (_activeRefresh && _activeRefresh.startVersion >= _dataChangeVersion) return;
    _refreshPage(refreshOptions);
  });
}

function _isLoadMoreActive() {
  return _loadMoreGen !== 0 && _loadMoreGen === _refreshGen;
}

// ── Suppress event-driven refresh when a UI handler will refresh explicitly ──
// Set to true before calling a TreasuryService method that dispatches
// DOMAIN_EVENT.TREASURY_CHANGED. The event listener skips its _refreshPage() call.
// The UI handler then calls _refreshPage() itself — single execution path.
let _suppressEventRefresh = false;

function _computeQuickRange(days) {
  const to = new Date();
  const from = new Date(to);
  from.setDate(from.getDate() - (days - 1));
  return {
    from: DateUtils.toLocalDate(from),
    to: DateUtils.toLocalDate(to),
  };
}

// ═══════════════════════════════════════════════════════════════════════════════
// Rendering
// ═══════════════════════════════════════════════════════════════════════════════

/**
 * Renders the treasury page shell.
 *
 * ISSUE-1 FIX: This is now idempotent. It only runs if the shell has not
 * been rendered yet (or if the page element is empty, indicating a page
 * lifecycle reset from app.js).  This prevents destroying delegated listeners
 * or losing input state on re-entry.
 */
function _renderShell() {
  const page = document.getElementById('treasuryPage');
  if (!page) return;

  // Idempotent guard: skip if shell is already present
  if (STATE._shellRendered && page.querySelector('#treasuryTableBody')) return;

  page.innerHTML = `
    <div class="p-6 card">
      <div class="card-header mb-4">
        <h2 class="card-title mb-0">الخزنة</h2>
      </div>

      <!-- Summary Cards -->
      <div id="treasurySummaryCards" class="flex flex-nowrap gap-2 pb-2 mb-6 overflow-x-auto"></div>

      <!-- Action Buttons -->
      <div class="flex flex-wrap gap-2 mb-6">
        <button type="button" data-action="treasury-deposit" class="btn btn-success btn-sm">➕ إيداع رأس مال</button>
        <button type="button" data-action="treasury-salfa" class="btn btn-primary btn-sm">💰 دفعة من المستحق</button>
        <button type="button" data-action="treasury-owner-deduction" class="btn btn-sm" style="background:linear-gradient(135deg,#b45309,#d97706);color:#fff;border:none;font-weight:700;">➖ سلفة</button>
        <button type="button" data-action="treasury-expense" class="btn btn-secondary btn-sm">📦 مصروف / مرتب</button>
        <button type="button" data-action="treasury-receipt-adj" class="btn btn-sm" style="background:linear-gradient(135deg,#7c3aed,#a855f7);color:#fff;border:none;font-weight:700;">📋 فرق تعديل نموذج</button>
      </div>

      <!-- Filters -->
      <div class="flex flex-wrap gap-3 items-end mb-4">
        <button type="button" data-action="treasury-range" data-days="1" class="btn btn-secondary btn-sm">اليوم</button>
        <button type="button" data-action="treasury-range" data-days="7" class="btn btn-secondary btn-sm">أسبوع</button>
        <button type="button" data-action="treasury-range" data-days="30" class="btn btn-secondary btn-sm">شهر</button>
        <div class="form-group mb-0">
          <label class="label mb-1 text-xs" for="treasuryFrom">من</label>
          <input id="treasuryFrom" type="date" class="input input-sm">
        </div>
        <div class="form-group mb-0">
          <label class="label mb-1 text-xs" for="treasuryTo">إلى</label>
          <input id="treasuryTo" type="date" class="input input-sm">
        </div>
        <button type="button" data-action="treasury-apply-filter" class="btn btn-primary btn-sm">تطبيق</button>
        <button type="button" data-action="treasury-clear-filter" class="btn btn-secondary btn-sm">مسح</button>
      </div>

      <!-- Tabs -->
      <div class="tabs mb-4" role="tablist">
        <button type="button" data-action="treasury-tab" data-tab="all" class="tab-btn active-purple">📊 الكل</button>
        <button type="button" data-action="treasury-tab" data-tab="payouts" class="tab-btn">📋 صرف كارتات وسلفيات</button>
        <button type="button" data-action="treasury-tab" data-tab="expenses" class="tab-btn">📦 مصروفات ومرتبات</button>
      </div>

      <!-- Search + Print -->
      <div style="display:flex;gap:10px;align-items:center;margin-bottom:12px;flex-wrap:wrap;">
        <input id="treasurySearch" type="text" class="ent-search-input" style="flex:1;min-width:200px;padding:10px 16px;border:1.5px solid #d1d5db;border-radius:12px;font-family:inherit;font-size:0.875rem;outline:none;"
          placeholder="🔍 ابحث باسم العميل أو الوصف..."
          aria-label="ابحث باسم العميل أو الوصف"
          value="">
        <button type="button" data-action="treasury-search-submit" class="btn btn-primary btn-sm" style="padding:10px 18px;border-radius:12px;font-weight:700;white-space:nowrap;">🔍 بحث</button>
        <button type="button" data-action="treasury-search-clear" class="btn btn-secondary btn-sm" style="padding:10px 16px;border-radius:12px;font-weight:700;white-space:nowrap;">مسح البحث</button>
        <select id="treasuryTypeFilter" data-filter="treasury-type-filter" class="ent-search-input" style="flex:0 1 220px;min-width:180px;padding:10px 14px;border:1.5px solid #d1d5db;border-radius:12px;font-family:inherit;font-size:0.875rem;outline:none;background:#fff;"
          aria-label="تصفية حسب نوع الحركة">
          <option value="">كل الأنواع</option>
          ${TREASURY_TYPE_FILTER_OPTIONS.map(opt => `<option value="${_esc(opt.value)}">${_esc(opt.label)}</option>`).join('\n          ')}
        </select>
        <button type="button" data-action="treasury-print-tab" style="background:linear-gradient(135deg,#7c3aed,#6d28d9);color:#fff;border:none;border-radius:12px;padding:8px 18px;font-weight:700;font-size:0.8125rem;cursor:pointer;font-family:inherit;white-space:nowrap;box-shadow:0 2px 8px rgba(124,58,237,0.3);">🖨️ طباعة</button>
      </div>

      <!-- Search Status / Feedback -->
      <div id="treasurySearchStatus" class="text-xs mb-2" role="status" aria-live="polite" style="min-height:18px;"></div>

      <!-- Entries Table -->
      <div class="table-wrapper overflow-x-auto">
        <table class="table">
          <thead>
            <tr>
              <th>التاريخ</th>
              <th>الوقت</th>
              <th>النوع</th>
              <th>الوصف</th>
              <th>الشخص</th>
              <th>المبلغ</th>
              <th>إجراءات</th>
            </tr>
          </thead>
          <tbody id="treasuryTableBody"></tbody>
        </table>
      </div>

      <!-- Incremental Loading -->
      <div id="treasuryLoadMoreWrap" class="hidden" style="display:none;justify-content:center;margin-top:14px;">
        <button type="button" id="treasuryLoadMoreBtn" data-action="treasury-load-more" class="btn btn-secondary btn-sm" style="padding:10px 24px;border-radius:12px;font-weight:700;">تحميل المزيد</button>
      </div>
    </div>
  `;

  STATE._shellRendered = true;
}

function _renderSummary(summary) {
  const container = document.getElementById('treasurySummaryCards');
  if (!container) return;

  const card = (label, value, bg, extraClass = '', extraAttrs = '') => `
    <div class="flex-1 min-w-[120px] p-3 rounded-lg text-white${extraClass ? ' ' + extraClass : ''}" style="background:${bg}"${extraAttrs ? ' ' + extraAttrs : ''}>
      <p class="text-xs opacity-90 mb-1" style="color:#fff">${_esc(label)}</p>
      <p class="text-xl font-bold" style="color:#fff">${Money.fmt(value)}</p>
    </div>`;

  container.innerHTML = `
    ${card('رصيد الخزنة', summary.balance, 'linear-gradient(135deg,#1e40af,#3b82f6)', 'no-print treasury-balance-col treasury-balance-card', 'data-summary-card="treasury-balance" data-col="treasury-balance"')}
    ${card('إجمالي الداخل', summary.total_in, 'linear-gradient(135deg,#059669,#10b981)')}
    ${card('صرف الكارتات', summary.total_payout, 'linear-gradient(135deg,#7c3aed,#8b5cf6)')}
    ${card('السلفيات', summary.total_salfa, 'linear-gradient(135deg,#0891b2,#06b6d4)')}
    ${card('المصروفات والمرتبات', summary.total_expense, 'linear-gradient(135deg,#dc2626,#ef4444)')}
  `;
}

function _renderEntryRow(e) {
  const isEditable = TREASURY_EDITABLE_EFFECTS.includes(e.effect);
  const dirClass = _directionClass(e.type);
  return `
      <tr data-entry-id="${_esc(e.id)}">
        <td>${_dateDisplay(e.date)}</td>
        <td>${_timeDisplay(e.applied_at)}</td>
        <td>
          <span class="${dirClass}">${_typeIcon(e.type)} ${_effectLabel(e.effect)}</span>
        </td>
        <td>${_esc(_entryDescriptionDisplay(e))}</td>
        <td>${_esc(e.client_name || e.employee_name || '—')}</td>
        <td class="font-semibold ${dirClass}">${e.type === TREASURY_ENTRY_TYPE.DEPOSIT ? '+' : '-'}${Money.fmt(e.amount)}</td>
        <td>
          ${isEditable ? `
            <button type="button" data-action="treasury-edit" data-id="${e.id}" class="btn btn-secondary btn-sm">✏️</button>
            <button type="button" data-action="treasury-delete" data-id="${e.id}" class="btn btn-secondary btn-sm">🗑️</button>
          ` : `<span class="text-muted text-xs">تلقائي</span>`}
        </td>
      </tr>
    `;
}

function _renderEntries(entries) {
  const tbody = document.getElementById('treasuryTableBody');
  if (!tbody) return;

  if (!entries.length) {
    tbody.innerHTML = `<tr><td colspan="7" class="text-center text-muted p-6">لا توجد حركات مطابقة</td></tr>`;
    return;
  }

  tbody.innerHTML = entries.map(_renderEntryRow).join('');
}

function _appendEntries(entries) {
  if (!entries.length) return;
  const tbody = document.getElementById('treasuryTableBody');
  if (!tbody) return;
  tbody.insertAdjacentHTML('beforeend', entries.map(_renderEntryRow).join(''));
}

function _setSearchStatus(message, kind = 'info') {
  const el = document.getElementById('treasurySearchStatus');
  if (!el) return;
  el.textContent = message || '';
  if (kind === 'error') {
    el.style.color = '#dc2626';
    el.style.fontWeight = '600';
  } else {
    el.style.color = '#4b5563';
    el.style.fontWeight = '400';
  }
}

function _updateLoadMoreUI() {
  const wrap = document.getElementById('treasuryLoadMoreWrap');
  const btn = document.getElementById('treasuryLoadMoreBtn');
  const activeLoading = _isLoadMoreActive();
  if (wrap) {
    const show = Boolean(STATE.hasLoaded && STATE.hasMore);
    wrap.classList.toggle('hidden', !show);
    wrap.style.display = show ? 'flex' : 'none';
  }
  if (btn) {
    btn.disabled = activeLoading;
    btn.textContent = activeLoading ? 'جاري التحميل...' : 'تحميل المزيد';
  }
}

function _renderTabs() {
  const page = document.getElementById('treasuryPage');
  if (!page) return;
  page.querySelectorAll('[data-action="treasury-tab"]').forEach(btn => {
    btn.classList.toggle('active-purple', btn.dataset.tab === STATE.applied.tab);
  });
}

function _syncSearchControls() {
  const fromEl = document.getElementById('treasuryFrom');
  const toEl = document.getElementById('treasuryTo');
  if (fromEl) fromEl.value = STATE.applied.from || '';
  if (toEl) toEl.value = STATE.applied.to || '';

  // Keep user's unsubmitted draft in the text input
  const searchEl = document.getElementById('treasurySearch');
  if (searchEl) searchEl.value = STATE.draftSearch || '';

  const typeFilterEl = document.getElementById('treasuryTypeFilter');
  if (typeFilterEl) typeFilterEl.value = STATE.applied.effect || '';
}

// ═══════════════════════════════════════════════════════════════════════════════
// Modals
// ═══════════════════════════════════════════════════════════════════════════════

function _ensureModals() {
  if (document.getElementById('treasuryModal')) return;

  const div = document.createElement('div');
  div.innerHTML = `
    <div id="treasuryModal" class="hidden fixed inset-0 bg-black bg-opacity-60 flex items-center justify-center z-50 p-4">
      <div class="bg-white rounded-2xl shadow-2xl p-6 w-full max-w-md">
        <div class="flex items-center justify-between mb-4">
          <h3 id="treasuryModalTitle" class="text-lg font-bold">عملية</h3>
          <button type="button" data-action="treasury-modal-close" class="btn btn-secondary btn-sm">إغلاق</button>
        </div>
        <div id="treasuryModalBody" class="grid gap-3"></div>
        <div id="treasuryModalMsg" class="field-msg-inline field-msg-inline--error mt-3" role="alert"></div>
      </div>
    </div>
  `;
  document.body.appendChild(div.firstElementChild);
}

function _openModal(title, bodyHTML) {
  _ensureModals();
  const modal = document.getElementById('treasuryModal');
  const titleEl = document.getElementById('treasuryModalTitle');
  const body = document.getElementById('treasuryModalBody');
  const msg = document.getElementById('treasuryModalMsg');
  if (titleEl) titleEl.textContent = title;
  if (body) body.innerHTML = bodyHTML;
  if (msg) { msg.textContent = ''; msg.classList.remove('is-visible'); }
  modal?.classList.remove('hidden');
}

function _closeModal() {
  document.getElementById('treasuryModal')?.classList.add('hidden');
  STATE.editingId = null;
}

function _showModalError(text) {
  const msg = document.getElementById('treasuryModalMsg');
  if (msg) { msg.textContent = text; msg.classList.add('is-visible'); }
}

function _modalVal(id) {
  return document.getElementById(id)?.value?.trim() || '';
}

// ═══════════════════════════════════════════════════════════════════════════════
// Modal Forms
// ═══════════════════════════════════════════════════════════════════════════════

function _openDepositModal() {
  _openModal('إيداع رأس مال', `
    <div class="form-group mb-0">
      <label class="label mb-1" for="tDepositAmount">المبلغ</label>
      <input id="tDepositAmount" type="number" min="0" step="0.01" class="input input-sm" placeholder="0.00">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tDepositDate">التاريخ</label>
      <input id="tDepositDate" type="date" class="input input-sm" value="${_todayISO()}">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tDepositNote">ملاحظة</label>
      <input id="tDepositNote" type="text" class="input input-sm" placeholder="اختياري">
    </div>
    <button type="button" data-action="treasury-save-deposit" class="btn btn-primary btn-full mt-2">حفظ</button>
  `);
}

async function _openSalfaModal() {
  // Load vehicle owners list via repository
  const owners = await ClientRepository.getAllOwners();
  const clients = owners
    .filter(o => o.deleted_at === null && o.name)
    .map(o => ({ id: o.id, type: CLIENT_TYPE.OWNER, name: o.name || '' }));

  // ISSUE-7 FIX: Store client list in STATE, not on a DOM node
  STATE._salfaClients = clients;

  const options = clients.map(c => `<option value="${_esc(c.name)}" data-id="${c.id}" data-type="${c.type}"></option>`).join('');

  _openModal('دفعة من المستحق', `
    <div class="form-group mb-0">
      <label class="label mb-1" for="tSalfaPerson">الشخص</label>
      <input id="tSalfaPerson" type="text" list="tSalfaClientsList" class="input input-sm" placeholder="اختر من القائمة أو اكتب اسم">
      <datalist id="tSalfaClientsList">${options}</datalist>
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tSalfaAmount">المبلغ</label>
      <input id="tSalfaAmount" type="number" min="0" step="0.01" class="input input-sm" placeholder="0.00">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tSalfaDate">التاريخ</label>
      <input id="tSalfaDate" type="date" class="input input-sm" value="${_todayISO()}">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tSalfaNote">ملاحظة</label>
      <input id="tSalfaNote" type="text" class="input input-sm" placeholder="اختياري">
    </div>
    <button type="button" data-action="treasury-save-salfa" class="btn btn-primary btn-full mt-2">حفظ</button>
  `);
}

async function _openOwnerDeductionModal() {
  // Load eligible vehicle owners list via repository (exclude deleted owners and empty names)
  const owners = await ClientRepository.getAllOwners();
  const clients = owners
    .filter(o => o.deleted_at === null && String(o.name || '').trim() !== '')
    .map(o => ({ id: o.id, type: CLIENT_TYPE.OWNER, name: o.name || '', phone: o.phone || '' }));

  STATE._ownerDeductionClients = clients;

  const options = clients.map(c => `<option value="${_esc(c.name)}">${_esc(c.phone ? `${c.name} — #${c.id} (${c.phone})` : `${c.name} — #${c.id}`)}</option>`).join('');

  _openModal('سلفة', `
    <div class="form-group mb-0">
      <label class="label mb-1" for="tOwnerDeductionPerson">الشخص</label>
      <input id="tOwnerDeductionPerson" type="text" list="tOwnerDeductionClientsList" class="input input-sm" placeholder="اختر من القائمة أو اكتب اسم">
      <datalist id="tOwnerDeductionClientsList">${options}</datalist>
    </div>
    <div id="tOwnerDeductionDisambigWrap" class="form-group mb-0 hidden">
      <label class="label mb-1" for="tOwnerDeductionOwnerChoice">يوجد أكثر من مالك بنفس الاسم — اختر المالك المطلوب</label>
      <select id="tOwnerDeductionOwnerChoice" class="input input-sm"></select>
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tOwnerDeductionAmount">المبلغ</label>
      <input id="tOwnerDeductionAmount" type="number" min="0" step="0.01" class="input input-sm" placeholder="0.00">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tOwnerDeductionDate">التاريخ</label>
      <input id="tOwnerDeductionDate" type="date" class="input input-sm" value="${_todayISO()}">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tOwnerDeductionNote">الملاحظة</label>
      <input id="tOwnerDeductionNote" type="text" class="input input-sm" placeholder="اختياري">
    </div>
    <button type="button" data-action="treasury-save-owner-deduction" class="btn btn-primary btn-full mt-2">حفظ</button>
  `);
}

async function _openReceiptAdjModal() {
  const owners = await ClientRepository.getAllOwners();
  const clients = owners
    .filter(o => o.deleted_at === null && o.name)
    .map(o => ({ id: o.id, type: CLIENT_TYPE.OWNER, name: o.name || '' }));
  STATE._adjClients = clients;
  const options = clients.map(c => `<option value="${_esc(c.name)}" data-id="${c.id}" data-type="${c.type}"></option>`).join('');

  _openModal('فرق تعديل نموذج', `
    <div class="form-group mb-0">
      <label class="label mb-1" for="tAdjPerson">الشخص</label>
      <input id="tAdjPerson" type="text" list="tAdjClientsList" class="input input-sm" placeholder="اختر من القائمة أو اكتب اسم" required>
      <datalist id="tAdjClientsList">${options}</datalist>
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tAdjReceiptNo">رقم إذن الصرف (اختياري)</label>
      <input id="tAdjReceiptNo" type="text" class="input input-sm" placeholder="مرجع فقط">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tAdjAmount">المبلغ (موجب = إيداع، سالب = سحب)</label>
      <input id="tAdjAmount" type="number" step="0.01" class="input input-sm" placeholder="100 أو -100">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tAdjDate">التاريخ</label>
      <input id="tAdjDate" type="date" class="input input-sm" value="${_todayISO()}">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tAdjNote">الوصف</label>
      <input id="tAdjNote" type="text" class="input input-sm" value="فرق تعديل نموذج" placeholder="فرق تعديل نموذج">
    </div>
    <button type="button" data-action="treasury-save-adj" class="btn btn-primary btn-full mt-2">حفظ</button>
  `);
}

function _openExpenseModal() {
  _openModal('مصروف / مرتب', `
    <div class="form-group mb-0">
      <label class="label mb-1">النوع</label>
      <div class="flex gap-3">
        <label class="flex items-center gap-1">
          <input type="radio" name="tExpenseType" value="expense" checked> مصروف
        </label>
        <label class="flex items-center gap-1">
          <input type="radio" name="tExpenseType" value="salary"> مرتب
        </label>
      </div>
    </div>
    <div id="tExpenseDescWrap" class="form-group mb-0">
      <label class="label mb-1" for="tExpenseDesc">الوصف</label>
      <input id="tExpenseDesc" type="text" class="input input-sm" placeholder="إيجار / بنزين / صيانة...">
    </div>
    <div id="tExpenseEmpWrap" class="form-group mb-0 hidden">
      <label class="label mb-1" for="tExpenseEmp">اسم الموظف</label>
      <input id="tExpenseEmp" type="text" class="input input-sm" placeholder="اسم الموظف">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tExpenseAmount">المبلغ</label>
      <input id="tExpenseAmount" type="number" min="0" step="0.01" class="input input-sm" placeholder="0.00">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tExpenseDate">التاريخ</label>
      <input id="tExpenseDate" type="date" class="input input-sm" value="${_todayISO()}">
    </div>
    <div class="form-group mb-0">
      <label class="label mb-1" for="tExpenseNote">ملاحظة</label>
      <input id="tExpenseNote" type="text" class="input input-sm" placeholder="اختياري">
    </div>
    <button type="button" data-action="treasury-save-expense" class="btn btn-primary btn-full mt-2">حفظ</button>
  `);
}

// ═══════════════════════════════════════════════════════════════════════════════
// Save Handlers
// ═══════════════════════════════════════════════════════════════════════════════

let _isSavingTreasury = false;

async function _saveDeposit() {
  if (_isSavingTreasury) return;
  _isSavingTreasury = true;
  const btn = document.querySelector('[data-action="treasury-save-deposit"]');
  if (btn) btn.disabled = true;
  try {
    const amount = parseFloat(_modalVal('tDepositAmount')) || 0;
    const date = _modalVal('tDepositDate');
    const note = _modalVal('tDepositNote');
    if (amount <= 0) { _showModalError('❌ المبلغ مطلوب'); _isSavingTreasury = false; if (btn) btn.disabled = false; return; }
    if (!date) { _showModalError('❌ التاريخ مطلوب'); _isSavingTreasury = false; if (btn) btn.disabled = false; return; }
    _suppressEventRefresh = true;
    await TreasuryService.depositCapital(_currentUsername(), { amount, date, note });
    _suppressEventRefresh = false;
    _closeModal();
    await _refreshPage();
  } catch (err) {
    _showModalError(err.message || '❌ حدث خطأ');
  } finally {
    _suppressEventRefresh = false;
    _isSavingTreasury = false;
    if (btn) btn.disabled = false;
  }
}

async function _saveSalfa() {
  if (_isSavingTreasury) return;
  _isSavingTreasury = true;
  const btn = document.querySelector('[data-action="treasury-save-salfa"]');
  if (btn) btn.disabled = true;
  try {
    const personName = _modalVal('tSalfaPerson');
    const amount = parseFloat(_modalVal('tSalfaAmount')) || 0;
    const date = _modalVal('tSalfaDate');
    const note = _modalVal('tSalfaNote');
    if (amount <= 0) { _showModalError('❌ المبلغ مطلوب'); _isSavingTreasury = false; if (btn) btn.disabled = false; return; }
    if (!date) { _showModalError('❌ التاريخ مطلوب'); _isSavingTreasury = false; if (btn) btn.disabled = false; return; }

    // ISSUE-7 FIX: Read client list from STATE, not from DOM node property
    let client_id = null, client_type = null, client_name = personName || null;
    const clients = STATE._salfaClients || [];
    const match = clients.find(c => c.name === personName);
    if (match) {
      client_id = String(match.id);
      client_type = match.type;
      client_name = match.name;
    }

    _suppressEventRefresh = true;
    await TreasuryService.createSalfa(_currentUsername(), {
      client_id, client_type, client_name, amount, date, note,
    });
    _suppressEventRefresh = false;
    _closeModal();
    await _refreshPage();
  } catch (err) {
    _showModalError(err.message || '❌ حدث خطأ');
  } finally {
    _suppressEventRefresh = false;
    _isSavingTreasury = false;
    if (btn) btn.disabled = false;
  }
}

async function _saveOwnerDeduction() {
  if (_isSavingTreasury) return;
  _isSavingTreasury = true;
  const btn = document.querySelector('[data-action="treasury-save-owner-deduction"]');
  if (btn) btn.disabled = true;
  try {
    const personName = _modalVal('tOwnerDeductionPerson');
    const rawAmount = parseFloat(_modalVal('tOwnerDeductionAmount'));
    const cents = Money.toCents(rawAmount);
    const date = _modalVal('tOwnerDeductionDate');
    const note = _modalVal('tOwnerDeductionNote');

    if (!personName) { _showModalError('❌ الشخص مطلوب'); return; }
    if (!Number.isFinite(rawAmount) || cents <= 0) { _showModalError('❌ المبلغ يجب أن يكون أكبر من صفر'); return; }
    if (!date) { _showModalError('❌ التاريخ مطلوب'); return; }

    const disambigWrap = document.getElementById('tOwnerDeductionDisambigWrap');
    const disambigSelect = document.getElementById('tOwnerDeductionOwnerChoice');
    const selectedOwnerId = (disambigWrap && !disambigWrap.classList.contains('hidden'))
      ? (disambigSelect?.value || null)
      : null;

    const resolution = _resolveOwnerDeductionSelection(
      STATE._ownerDeductionClients || [],
      personName,
      selectedOwnerId
    );

    if (resolution.status === 'ambiguous') {
      if (disambigSelect && disambigWrap) {
        const opts = resolution.matches.map(m => {
          const desc = m.phone ? `${m.name} — رقم #${m.id} (${m.phone})` : `${m.name} — رقم #${m.id}`;
          return `<option value="${_esc(m.id)}">${_esc(desc)}</option>`;
        }).join('');
        disambigSelect.innerHTML = `<option value="">— اختر المالك بدقة —</option>${opts}`;
        disambigWrap.classList.remove('hidden');
      }
      _showModalError('❌ يوجد أكثر من مالك بنفس الاسم؛ يرجى تحديد المالك المطلوب بدقة');
      return;
    }

    _suppressEventRefresh = true;
    await TreasuryService.createOwnerDeduction(_currentUsername(), {
      client_id: resolution.client_id,
      client_type: resolution.client_type,
      client_name: resolution.client_name,
      amount: rawAmount,
      date,
      note,
    });
    _suppressEventRefresh = false;
    _closeModal();
    await _refreshPage();
  } catch (err) {
    _showModalError(err.message || '❌ حدث خطأ');
  } finally {
    _suppressEventRefresh = false;
    _isSavingTreasury = false;
    if (btn) btn.disabled = false;
  }
}

async function _saveReceiptAdj() {
  if (_isSavingTreasury) return;
  _isSavingTreasury = true;
  const btn = document.querySelector('[data-action="treasury-save-adj"]');
  if (btn) btn.disabled = true;
  try {
    const personName = _modalVal('tAdjPerson');
    const receiptNo = (_modalVal('tAdjReceiptNo') || '').trim();
    const rawAmount = parseFloat(_modalVal('tAdjAmount'));
    const date = _modalVal('tAdjDate');
    const userNote = (_modalVal('tAdjNote') || '').trim();

    // Build note: append receipt number if provided
    let note = userNote || 'فرق تعديل نموذج';
    if (receiptNo) {
      note = `${note} - إذن صرف رقم ${receiptNo}`;
    }

    if (!personName) { _showModalError('❌ الشخص مطلوب'); _isSavingTreasury = false; if (btn) btn.disabled = false; return; }
    if (isNaN(rawAmount) || rawAmount === 0) { _showModalError('❌ المبلغ مطلوب (موجب أو سالب)'); _isSavingTreasury = false; if (btn) btn.disabled = false; return; }
    if (!date) { _showModalError('❌ التاريخ مطلوب'); _isSavingTreasury = false; if (btn) btn.disabled = false; return; }

    let client_id = null, client_type = null, client_name = personName;
    const clients = STATE._adjClients || [];
    const match = clients.find(c => c.name === personName);
    if (match) {
      client_id = String(match.id);
      client_type = match.type;
      client_name = match.name;
    }

    const isPositive = rawAmount > 0;
    // amount is ALWAYS positive — direction is determined by type
    const cents = Money.toCents(Math.abs(rawAmount));
    const treasuryType = isPositive ? TREASURY_ENTRY_TYPE.DEPOSIT : TREASURY_ENTRY_TYPE.WITHDRAW;
    const ledgerType = isPositive ? 'deposit' : 'withdraw';

    const refId = _uuid();
    const now = _nowISO();

    // Build treasury payload
    const treasuryPayload = {
      username: _currentUsername(),
      type: treasuryType,
      effect: EFFECTS.RECEIPT_ADJUSTMENT,
      amount: cents,
      account_type: ACCOUNT_TYPE.CASH,
      reference_type: 'receipt_adjustment',
      reference_id: refId,
      client_id: client_id || null,
      client_type: client_type || null,
      client_name: client_name || null,
      receipt_number: receiptNo,
      date: date,
      applied_at: now,
      is_reversed: false,
      note: note,
    };

    // Build ledger payload (only if registered client)
    let ledgerOp = null;
    if (client_id && client_type === CLIENT_TYPE.OWNER) {
      ledgerOp = {
        username: _currentUsername(),
        client_id: String(client_id),
        client_type: client_type,
        client_name: client_name || null,
        type: ledgerType,
        effect: 'receipt_adjustment',
        amount: cents,
        reference_type: 'receipt_adjustment',
        reference_id: refId,
        date: date,
        applied_at: now,
        is_reversed: false,
        note: note,
      };
    }

    _suppressEventRefresh = true;
    const apiRes = await ApiClient.post('/financial/treasury-entry.php', {
      ...treasuryPayload,
      ledger_op: ledgerOp,
    });
    if (!apiRes.success) throw new Error(apiRes.message || 'فشل حفظ فرق التعديل');
    _suppressEventRefresh = false;
    _closeModal();
    await _refreshPage();
  } catch (err) {
    _showModalError(err.message || '❌ حدث خطأ');
  } finally {
    _suppressEventRefresh = false;
    _isSavingTreasury = false;
    if (btn) btn.disabled = false;
  }
}

async function _saveExpense() {
  if (_isSavingTreasury) return;
  _isSavingTreasury = true;
  const btn = document.querySelector('[data-action="treasury-save-expense"]');
  if (btn) btn.disabled = true;
  try {
    const subtype = document.querySelector('input[name="tExpenseType"]:checked')?.value || EFFECTS.EXPENSE;
    const description = _modalVal('tExpenseDesc');
    const employee_name = _modalVal('tExpenseEmp');
    const amount = parseFloat(_modalVal('tExpenseAmount')) || 0;
    const date = _modalVal('tExpenseDate');
    const note = _modalVal('tExpenseNote');
    if (amount <= 0) { _showModalError('❌ المبلغ مطلوب'); _isSavingTreasury = false; if (btn) btn.disabled = false; return; }
    if (!date) { _showModalError('❌ التاريخ مطلوب'); _isSavingTreasury = false; if (btn) btn.disabled = false; return; }
    if (subtype === EFFECTS.SALARY && !employee_name) { _showModalError('❌ اسم الموظف مطلوب'); _isSavingTreasury = false; if (btn) btn.disabled = false; return; }
    if (subtype === EFFECTS.EXPENSE && !description) { _showModalError('❌ وصف المصروف مطلوب'); _isSavingTreasury = false; if (btn) btn.disabled = false; return; }

    _suppressEventRefresh = true;
    await TreasuryService.createExpense(_currentUsername(), {
      subtype, description, employee_name, amount, date, note,
    });
    _suppressEventRefresh = false;
    _closeModal();
    await _refreshPage();
  } catch (err) {
    _showModalError(err.message || '❌ حدث خطأ');
  } finally {
    _suppressEventRefresh = false;
    _isSavingTreasury = false;
    if (btn) btn.disabled = false;
  }
}

// ═══════════════════════════════════════════════════════════════════════════════
// Print — Data-Driven (ISSUE-2 FIX)
// ═══════════════════════════════════════════════════════════════════════════════

function _closeLoadMoreModalIfOpen() {
  const hadConfirm = Boolean(document.querySelector('#treasuryModal [data-action="treasury-load-more-confirm"]'));
  if (hadConfirm) {
    _closeModal();
  }
  _loadMoreConfirmGen = null;
}

function _buildSearchQuery(querySpec = STATE.applied, offset = 0, extra = {}) {
  const q = querySpec || STATE.applied;
  const query = {
    tab: q.tab,
    from_date: q.from,
    to_date: q.to,
    q: q.q,
    effect: q.effect,
    ...extra,
  };
  if (extra.for_print) {
    query.offset = 0;
  } else {
    query.limit = TREASURY_PAGE_SIZE;
    query.offset = offset;
  }
  return query;
}

/**
 * Print all matching treasury movements for the currently applied filters.
 * Fetches from the server independently of the currently loaded on-screen batches.
 * Refuses to print partial reports if total matching movements exceed 5,000.
 */
async function _printTreasuryTab() {
  if (_isPrintingTreasury) return;
  _isPrintingTreasury = true;

  const printQuery = { ...STATE.applied };
  const printBtn = document.querySelector('#treasuryPage [data-action="treasury-print-tab"]');
  if (printBtn) printBtn.disabled = true;
  _setSearchStatus('جاري تجهيز بيانات الطباعة...');

  try {
    const res = await TreasuryRepository.search(_buildSearchQuery(printQuery, 0, { for_print: 1 }));
    if (!res?.success) {
      const msg = res?.message || 'تعذر تحميل بيانات الطباعة من الخادم';
      _setSearchStatus(msg, 'error');
      alert(msg);
      return;
    }

    const meta = res.meta || {};
    if (meta.exceeds_print_limit) {
      const limit = Number(meta.print_limit) || TREASURY_PRINT_LIMIT;
      const total = Number(meta.total) || 0;
      const msg = `عدد الحركات المطابقة (${total}) يتجاوز الحد الأقصى للطباعة (${limit} حركة). يرجى تضييق نطاق البحث أو الفترة الزمنية.`;
      _setSearchStatus(msg, 'error');
      alert(msg);
      return;
    }

    const entries = (Array.isArray(res.data) ? res.data : []).map(Money.decimalizeRecord);
    if (!entries.length) {
      _setSearchStatus('');
      alert('لا توجد حركات للطباعة');
      return;
    }

    const summary = _decimalizeSummary(meta.summary);
    const tabLabels = { all: 'جميع الحركات', payouts: 'صرف كارتات وسلفيات', expenses: 'مصروفات ومرتبات' };
    const tabTitle = tabLabels[printQuery.tab] || 'الخزنة';

    let tableRows = '';
    for (const e of entries) {
      const dirSign = e.type === TREASURY_ENTRY_TYPE.DEPOSIT ? '+' : '-';
      const amountDisplay = `${dirSign}${Money.fmt(e.amount)}`;
      tableRows += `<tr>
        <td style="padding:6px 8px;border:1px solid #d1d5db;text-align:center;">${_esc(_dateDisplay(e.date))}</td>
        <td style="padding:6px 8px;border:1px solid #d1d5db;text-align:center;">${_esc(_timeDisplay(e.applied_at))}</td>
        <td style="padding:6px 8px;border:1px solid #d1d5db;text-align:right;">${_esc(_typeIcon(e.type))} ${_esc(_effectLabel(e.effect))}</td>
        <td style="padding:6px 8px;border:1px solid #d1d5db;text-align:right;">${_esc(_entryDescriptionDisplay(e))}</td>
        <td style="padding:6px 8px;border:1px solid #d1d5db;text-align:right;">${_esc(e.client_name || e.employee_name || '—')}</td>
        <td style="padding:6px 8px;border:1px solid #d1d5db;text-align:center;font-weight:700;">${amountDisplay}</td>
      </tr>`;
    }

    // Build summary cards from server data (رصيد الخزنة is intentionally excluded in print)
    const summaryItems = [
      { label: 'إجمالي الداخل', value: Money.fmt(summary.total_in) },
      { label: 'صرف الكارتات', value: Money.fmt(summary.total_payout) },
      { label: 'السلفيات', value: Money.fmt(summary.total_salfa) },
      { label: 'المصروفات والمرتبات', value: Money.fmt(summary.total_expense) },
    ];

    const summaryHTML = '<div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap;">'
      + summaryItems.map(item =>
        `<div style="flex:1;min-width:100px;border:1px solid #cbd5e1;border-radius:6px;padding:8px 12px;text-align:center;"><div style="font-size:8pt;color:#6b7280;">${_esc(item.label)}</div><div style="font-size:14pt;font-weight:800;color:#1e3a8a;">${item.value}</div></div>`
      ).join('')
      + '</div>';

    const now = new Date();
    const dateStr = now.toLocaleDateString('ar-EG', { dateStyle: 'full' });
    const timeStr = now.toLocaleTimeString('ar-EG', { timeStyle: 'short' });

    const body = `
      <div style="text-align:center;margin-bottom:16px;border-bottom:2px solid #1e3a8a;padding-bottom:10px;">
        <h2 style="margin:0;color:#1e3a8a;font-size:16pt;">الخزنة — ${_esc(tabTitle)}</h2>
        <p style="margin:4px 0 0;color:#6b7280;font-size:9pt;">${dateStr} — ${timeStr}</p>
      </div>
      <table style="width:100%;border-collapse:collapse;">
        <thead>
          <tr>
            <th style="background:#1e3a8a;color:#fff;padding:8px;border:1px solid #1e3a8a;font-size:9pt;text-align:center;-webkit-print-color-adjust:exact;print-color-adjust:exact;">التاريخ</th>
            <th style="background:#1e3a8a;color:#fff;padding:8px;border:1px solid #1e3a8a;font-size:9pt;text-align:center;-webkit-print-color-adjust:exact;print-color-adjust:exact;">الوقت</th>
            <th style="background:#1e3a8a;color:#fff;padding:8px;border:1px solid #1e3a8a;font-size:9pt;text-align:center;-webkit-print-color-adjust:exact;print-color-adjust:exact;">النوع</th>
            <th style="background:#1e3a8a;color:#fff;padding:8px;border:1px solid #1e3a8a;font-size:9pt;text-align:center;-webkit-print-color-adjust:exact;print-color-adjust:exact;">الوصف</th>
            <th style="background:#1e3a8a;color:#fff;padding:8px;border:1px solid #1e3a8a;font-size:9pt;text-align:center;-webkit-print-color-adjust:exact;print-color-adjust:exact;">الشخص</th>
            <th style="background:#1e3a8a;color:#fff;padding:8px;border:1px solid #1e3a8a;font-size:9pt;text-align:center;-webkit-print-color-adjust:exact;print-color-adjust:exact;">المبلغ</th>
          </tr>
        </thead>
        <tbody>${tableRows}</tbody>
      </table>
      ${summaryHTML}`;

    printHTML(buildPrintDocument({
      title: 'طباعة الخزنة — ' + tabTitle,
      body,
      orientation: 'landscape',
      extraCSS: `
        .treasury-balance-col,
        .treasury-balance-card,
        [data-col="treasury-balance"],
        [data-summary-card="treasury-balance"] {
          display: none !important;
        }
      `,
    }), { id: 'treasury-print-iframe' });

    _setSearchStatus(STATE.total > 0 ? `عرض ${STATE.entries.length} من ${STATE.total} حركة` : '');
  } catch (err) {
    const msg = err?.message || 'تعذر تجهيز الطباعة';
    _setSearchStatus(msg, 'error');
    alert(msg);
  } finally {
    _isPrintingTreasury = false;
    if (printBtn) printBtn.disabled = false;
  }
}

// ═══════════════════════════════════════════════════════════════════════════════
// Refresh & Incremental Loading
// ═══════════════════════════════════════════════════════════════════════════════

function _formatLoadedStatus() {
  if (STATE.total <= 0) return '';
  return `عرض ${STATE.entries.length} من ${STATE.total} حركة`;
}

/**
 * _refreshPage — execute a fresh server-side search from offset 0.
 *
 * Uses a generation counter (_refreshGen) to discard stale async results.
 * STATE.applied (along with entries/summary/total/offset/hasMore) is committed
 * atomically ONLY on success so visible filters and loaded rows never conflict.
 * Any open Load More confirmation dialog belonging to an earlier generation is
 * immediately closed/invalidated.
 */
async function _refreshPage(options = {}, nextQuery = null) {
  const gen = ++_refreshGen;
  const startVersion = _dataChangeVersion;
  _activeRefresh = { gen, startVersion };
  _loadMoreGen = 0; // Supersede any prior generation's Load More loading state
  _closeLoadMoreModalIfOpen();

  try {
    const targetQuery = {
      ...STATE.applied,
      ...(nextQuery || {}),
    };

    _setSearchStatus('جاري تحميل الحركات...');

    const loadMoreBtn = document.getElementById('treasuryLoadMoreBtn');
    if (loadMoreBtn) loadMoreBtn.disabled = true;

    let res;
    try {
      res = await TreasuryRepository.search(_buildSearchQuery(targetQuery, 0), options);
    } catch (err) {
      if (gen !== _refreshGen) return;
      if (startVersion < _dataChangeVersion) return;
      _renderTabs();
      _syncSearchControls();
      _updateLoadMoreUI();
      _setSearchStatus(err?.message || 'تعذر تحميل حركات الخزنة', 'error');
      return;
    }

    // Stale check: discard if a newer search started or a domain change invalidated this request
    if (gen !== _refreshGen) return;
    if (startVersion < _dataChangeVersion) return;

    if (!res?.success) {
      _renderTabs();
      _syncSearchControls();
      _updateLoadMoreUI();
      _setSearchStatus(res?.message || 'تعذر تحميل حركات الخزنة', 'error');
      return;
    }

    const meta = res.meta || {};
    const rows = (Array.isArray(res.data) ? res.data : []).map(Money.decimalizeRecord);

    // Deduplicate defensively even within the first batch
    const seen = new Set();
    const uniqueRows = [];
    for (const row of rows) {
      const key = String(row.id);
      if (seen.has(key)) continue;
      seen.add(key);
      uniqueRows.push(row);
    }

    // Commit applied query + results atomically on success only
    STATE.applied = targetQuery;
    STATE.entries = uniqueRows;
    STATE.summary = _decimalizeSummary(meta.summary);
    STATE.total = Number(meta.total) || 0;
    STATE.offset = (Number(meta.offset) || 0) + (meta.returned !== undefined ? Number(meta.returned) : rows.length);
    STATE.hasMore = Boolean(meta.has_more);
    STATE.hasLoaded = true;
    _freshForVersion = startVersion;

    _renderSummary(STATE.summary);
    _renderEntries(STATE.entries);
    _renderTabs();
    _syncSearchControls();
    _updateLoadMoreUI();
    _setSearchStatus(_formatLoadedStatus());
  } finally {
    if (_activeRefresh?.gen === gen) {
      _activeRefresh = null;
      if (startVersion < _dataChangeVersion && _needsRefresh() && _isTreasuryVisible()) {
        _refreshPage();
      }
    }
  }
}

/**
 * Shared submission handler for the Search button and Enter key.
 */
async function _submitGeneralSearch() {
  const searchEl = document.getElementById('treasurySearch');
  if (searchEl) {
    STATE.draftSearch = searchEl.value;
  }
  const nextQ = String(STATE.draftSearch || '').trim();
  await _refreshPage({}, { ...STATE.applied, q: nextQ });
}

/**
 * Clear only the general text search field and reload the first page,
 * preserving tab, movement type (effect), and date range filters.
 */
async function _clearGeneralSearch(clearBtn = null) {
  if (_isClearingSearch) return;

  const searchEl = document.getElementById('treasurySearch');
  const hasAppliedQuery = String(STATE.applied.q || '').trim() !== '';

  if (searchEl && searchEl.value !== '') searchEl.value = '';
  STATE.draftSearch = '';

  if (!hasAppliedQuery) {
    return;
  }

  _isClearingSearch = true;
  if (clearBtn) clearBtn.disabled = true;
  try {
    await _refreshPage({}, { ...STATE.applied, q: '' });
  } finally {
    _isClearingSearch = false;
    if (clearBtn) clearBtn.disabled = false;
  }
}

function _openLoadMoreConfirm() {
  if (!STATE.hasLoaded || !STATE.hasMore || _isLoadMoreActive()) return;
  _loadMoreConfirmGen = _refreshGen;
  _openModal('تأكيد التحميل', `
    <p class="text-sm" style="margin:0 0 8px;">هل تريد تحميل 100 حركة إضافية؟</p>
    <div class="flex gap-2 justify-end mt-2">
      <button type="button" data-action="treasury-load-more-cancel" class="btn btn-secondary btn-sm">إلغاء</button>
      <button type="button" data-action="treasury-load-more-confirm" class="btn btn-primary btn-sm">تأكيد</button>
    </div>
  `);
}

async function _loadMoreEntries(confirmBtn = null) {
  // Reject obsolete confirmations that no longer match the active search generation
  if (_loadMoreConfirmGen !== _refreshGen) {
    _closeLoadMoreModalIfOpen();
    return;
  }
  if (_isLoadMoreActive() || !STATE.hasLoaded || !STATE.hasMore) return;

  const gen = _refreshGen;
  _loadMoreGen = gen;
  const reqQuery = { ...STATE.applied };
  const reqOffset = STATE.offset;
  if (confirmBtn) {
    confirmBtn.disabled = true;
    confirmBtn.textContent = 'جاري التحميل...';
  }
  _updateLoadMoreUI();
  _setSearchStatus('جاري تحميل 100 حركة إضافية...');

  try {
    const res = await TreasuryRepository.search(_buildSearchQuery(reqQuery, reqOffset));
    if (gen !== _refreshGen) return;

    if (!res?.success) {
      _setSearchStatus(res?.message || 'تعذر تحميل الحركات الإضافية — يمكنك المحاولة مرة أخرى', 'error');
      return;
    }

    const meta = res.meta || {};
    const rows = (Array.isArray(res.data) ? res.data : []).map(Money.decimalizeRecord);
    const seen = new Set(STATE.entries.map(r => String(r.id)));
    const newUniqueRows = [];
    for (const row of rows) {
      const key = String(row.id);
      if (seen.has(key)) continue;
      seen.add(key);
      newUniqueRows.push(row);
    }

    STATE.entries.push(...newUniqueRows);
    const returnedCount = meta.returned !== undefined ? Number(meta.returned) : rows.length;
    STATE.offset = (meta.offset !== undefined ? Number(meta.offset) : reqOffset) + returnedCount;
    STATE.total = meta.total !== undefined ? Number(meta.total) : STATE.total;
    STATE.hasMore = Boolean(meta.has_more);

    // Do NOT alter STATE.summary: it already represents the full filtered dataset.
    _appendEntries(newUniqueRows);
    _setSearchStatus(_formatLoadedStatus());
  } catch (err) {
    if (gen !== _refreshGen) return;
    _setSearchStatus(err?.message || 'تعذر تحميل الحركات الإضافية — يمكنك المحاولة مرة أخرى', 'error');
  } finally {
    // Only the active generation may clear _loadMoreGen or touch UI/modal state.
    if (_loadMoreGen === gen) {
      _loadMoreGen = 0;
    }
    if (gen === _refreshGen) {
      if (confirmBtn) {
        confirmBtn.disabled = false;
        confirmBtn.textContent = 'تأكيد';
      }
      _closeLoadMoreModalIfOpen();
      _updateLoadMoreUI();
    }
  }
}

// ═══════════════════════════════════════════════════════════════════════════════
// Events
// ═══════════════════════════════════════════════════════════════════════════════

function _injectStyles() {
  if (document.getElementById('treasury-module-styles')) return;
  const style = document.createElement('style');
  style.id = 'treasury-module-styles';
  style.textContent = `
    .treasury-in { color: #059669; }
    .treasury-out { color: #dc2626; }
    @media print {
      .treasury-balance-col,
      .treasury-balance-card,
      [data-col="treasury-balance"],
      [data-summary-card="treasury-balance"] {
        display: none !important;
      }
    }
  `;
  document.head.appendChild(style);
}

let _bound = false;

function attachTreasuryListeners() {
  if (_bound) return;
  _bound = true;


  document.addEventListener('click', async (e) => {
    // Scope all delegated click listeners strictly inside #treasuryPage or treasuryModal
    const treasuryRoot = e.target.closest('#treasuryPage') || e.target.closest('#treasuryModal');
    if (!treasuryRoot) return;

    // ── Runtime diagnostic (safe to keep in production — fires only inside treasury) ──
    const actionEl = e.target.closest('[data-action]');
    if (actionEl) {

    }

    // Deposit
    if (e.target.closest('[data-action="treasury-deposit"]')) {
      _openDepositModal();
      return;
    }
    if (e.target.closest('[data-action="treasury-save-deposit"]')) {
      await _saveDeposit();
      return;
    }

    // Salfa
    if (e.target.closest('[data-action="treasury-salfa"]')) {
      await _openSalfaModal();
      return;
    }
    if (e.target.closest('[data-action="treasury-save-salfa"]')) {
      await _saveSalfa();
      return;
    }

    // Independent Owner Deduction (خصم)
    if (e.target.closest('[data-action="treasury-owner-deduction"]')) {
      await _openOwnerDeductionModal();
      return;
    }
    if (e.target.closest('[data-action="treasury-save-owner-deduction"]')) {
      await _saveOwnerDeduction();
      return;
    }

    // Receipt Adjustment
    if (e.target.closest('[data-action="treasury-receipt-adj"]')) {
      await _openReceiptAdjModal();
      return;
    }
    if (e.target.closest('[data-action="treasury-save-adj"]')) {
      await _saveReceiptAdj();
      return;
    }

    // Expense
    if (e.target.closest('[data-action="treasury-expense"]')) {
      _openExpenseModal();
      return;
    }
    if (e.target.closest('[data-action="treasury-save-expense"]')) {
      await _saveExpense();
      return;
    }

    // Modal close
    if (e.target.closest('[data-action="treasury-modal-close"]')) {
      _loadMoreConfirmGen = null;
      _closeModal();
      return;
    }

    // Tabs
    const tabBtn = e.target.closest('[data-action="treasury-tab"]');
    if (tabBtn) {
      const nextTab = tabBtn.dataset.tab || TREASURY_TAB.ALL;
      await _refreshPage({}, { ...STATE.applied, tab: nextTab });
      return;
    }

    // Date range
    const rangeBtn = e.target.closest('[data-action="treasury-range"]');
    if (rangeBtn) {
      const range = _computeQuickRange(Number(rangeBtn.dataset.days) || 30);
      await _refreshPage({}, { ...STATE.applied, from: range.from, to: range.to });
      return;
    }

    // Apply filter
    if (e.target.closest('[data-action="treasury-apply-filter"]')) {
      const nextFrom = document.getElementById('treasuryFrom')?.value || '';
      const nextTo = document.getElementById('treasuryTo')?.value || '';
      await _refreshPage({}, { ...STATE.applied, from: nextFrom, to: nextTo });
      return;
    }

    // Clear filter
    if (e.target.closest('[data-action="treasury-clear-filter"]')) {
      await _refreshPage({}, { ...STATE.applied, from: '', to: '' });
      return;
    }

    // Delete entry
    const delBtn = e.target.closest('[data-action="treasury-delete"]');
    if (delBtn) {
      if (!confirm('هل تريد حذف هذه الحركة؟')) return;
      try {
        _suppressEventRefresh = true;
        await TreasuryService.deleteEntry(_currentUsername(), _toEntryId(delBtn.dataset.id));
        _suppressEventRefresh = false;
        await _refreshPage();
      } catch (err) {
        alert(err.message || '❌ حدث خطأ');
      } finally {
        _suppressEventRefresh = false;
      }
      return;
    }

    // Edit entry
    const editBtn = e.target.closest('[data-action="treasury-edit"]');
    if (editBtn) {
      const entryId = _toEntryId(editBtn.dataset.id);

      const entry = await TreasuryRepository.getById(entryId);
      if (!entry) {
        console.error('[Treasury] ❌ Entry not found for id:', entryId, '(type:', typeof entryId + ')');
        return;
      }
      const dec = Money.decimalizeRecord(entry);

      STATE.editingId = entryId;
      _openModal('تعديل الحركة', `
        <div class="form-group mb-0">
          <label class="label mb-1">النوع</label>
          <input type="text" class="input input-sm" value="${_esc(_effectLabel(entry.effect))}" disabled>
        </div>
        <div class="form-group mb-0">
          <label class="label mb-1" for="tEditAmount">المبلغ</label>
          <input id="tEditAmount" type="number" min="0" step="0.01" class="input input-sm" value="${dec.amount}">
        </div>
        <div class="form-group mb-0">
          <label class="label mb-1" for="tEditDate">التاريخ</label>
          <input id="tEditDate" type="date" class="input input-sm" value="${_dateDisplay(entry.date)}">
        </div>
        <div class="form-group mb-0">
          <label class="label mb-1" for="tEditNote">ملاحظة</label>
          <input id="tEditNote" type="text" class="input input-sm" value="${_esc(entry.note || '')}">
        </div>
        <button type="button" data-action="treasury-save-edit" class="btn btn-primary btn-full mt-2">حفظ التعديل</button>
      `);
      return;
    }

    // Save edit
    if (e.target.closest('[data-action="treasury-save-edit"]')) {
      if (!STATE.editingId) return;
      if (_isSavingTreasury) return;
      _isSavingTreasury = true;
      const editSaveBtn = e.target.closest('[data-action="treasury-save-edit"]');
      if (editSaveBtn) editSaveBtn.disabled = true;
      try {
        const amount = parseFloat(_modalVal('tEditAmount')) || 0;
        const date = _modalVal('tEditDate');
        const note = _modalVal('tEditNote');
        if (amount <= 0) { _showModalError('❌ المبلغ مطلوب'); _isSavingTreasury = false; if (editSaveBtn) editSaveBtn.disabled = false; return; }
        _suppressEventRefresh = true;
        await TreasuryService.editEntry(_currentUsername(), STATE.editingId, { amount, date, note });
        _suppressEventRefresh = false;
        _closeModal();
        await _refreshPage();
      } catch (err) {
        _showModalError(err.message || '❌ حدث خطأ');
      } finally {
        _suppressEventRefresh = false;
        _isSavingTreasury = false;
        if (editSaveBtn) editSaveBtn.disabled = false;
      }
      return;
    }

    // Search button (explicit general text submission)
    if (e.target.closest('[data-action="treasury-search-submit"]')) {
      await _submitGeneralSearch();
      return;
    }

    // Clear text search button (clears q only, preserves tab/effect/date range)
    const searchClearBtn = e.target.closest('[data-action="treasury-search-clear"]');
    if (searchClearBtn) {
      await _clearGeneralSearch(searchClearBtn);
      return;
    }

    // Load More button -> confirmation modal
    if (e.target.closest('[data-action="treasury-load-more"]')) {
      _openLoadMoreConfirm();
      return;
    }

    // Load More confirmation actions
    if (e.target.closest('[data-action="treasury-load-more-cancel"]')) {
      if (!_isLoadMoreActive()) _closeLoadMoreModalIfOpen();
      return;
    }
    const loadMoreConfirmBtn = e.target.closest('[data-action="treasury-load-more-confirm"]');
    if (loadMoreConfirmBtn) {
      await _loadMoreEntries(loadMoreConfirmBtn);
      return;
    }

    // Print tab
    if (e.target.closest('[data-action="treasury-print-tab"]')) {
      await _printTreasuryTab();
      return;
    }
  });

  // Expense type radio toggle + fixed movement-type filter dropdown
  document.addEventListener('change', async (e) => {
    // Only process if change is inside treasuryPage or treasuryModal
    const treasuryRoot = e.target.closest('#treasuryPage') || e.target.closest('#treasuryModal');
    if (!treasuryRoot) return;

    if (e.target.name === 'tExpenseType') {
      const isSalary = e.target.value === EFFECTS.SALARY;
      document.getElementById('tExpenseDescWrap')?.classList.toggle('hidden', isSalary);
      document.getElementById('tExpenseEmpWrap')?.classList.toggle('hidden', !isSalary);
      return;
    }

    if (e.target.id === 'treasuryTypeFilter' || e.target.dataset?.filter === 'treasury-type-filter') {
      const nextEffect = e.target.value || '';
      await _refreshPage({}, { ...STATE.applied, effect: nextEffect });
      return;
    }
  });

  // General search input — draft only (NO HTTP request on typing)
  document.addEventListener('input', (e) => {
    const treasuryRoot = e.target.closest('#treasuryPage') || e.target.closest('#treasuryModal');
    if (!treasuryRoot) return;

    if (e.target.id === 'treasurySearch') {
      STATE.draftSearch = e.target.value;
      return;
    }

    if (e.target.id === 'tOwnerDeductionPerson') {
      const disambigWrap = document.getElementById('tOwnerDeductionDisambigWrap');
      const disambigSelect = document.getElementById('tOwnerDeductionOwnerChoice');
      if (disambigWrap) disambigWrap.classList.add('hidden');
      if (disambigSelect) disambigSelect.innerHTML = '';
    }
  });

  // Enter key in general search input performs the exact same action as clicking Search
  document.addEventListener('keydown', async (e) => {
    if (e.key !== 'Enter') return;
    if (e.target?.id !== 'treasurySearch') return;
    const treasuryRoot = e.target.closest('#treasuryPage');
    if (!treasuryRoot) return;
    e.preventDefault();
    await _submitGeneralSearch();
  });

  // Listen for external changes
  // External change listener — skipped when a UI handler will refresh explicitly.
  // This prevents double DB queries when the treasury page itself triggers the event.
  window.addEventListener(DOMAIN_EVENT.TREASURY_CHANGED, (event) => {
    if (_suppressEventRefresh) return;
    _handleDomainChange(event);
  });
  window.addEventListener(DOMAIN_EVENT.RECEIPTS_CHANGED, (event) => {
    _handleDomainChange(event);
  });
}

// ═══════════════════════════════════════════════════════════════════════════════
// Init
// ═══════════════════════════════════════════════════════════════════════════════

function initTreasuryPage() {
  _injectStyles();
  _renderShell();
  attachTreasuryListeners();
  if (_needsRefresh() && !_activeRefresh) {
    _refreshPage();
  }
}

// ═══════════════════════════════════════════════════════════════════════════════
// Export
// ═══════════════════════════════════════════════════════════════════════════════

export { TreasuryService, initTreasuryPage, attachTreasuryListeners, _resolveOwnerDeductionSelection as resolveOwnerDeductionSelection, _entryDescriptionDisplay as entryDescriptionDisplay };
