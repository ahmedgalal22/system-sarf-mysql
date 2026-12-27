/**
 * dashboard.js — لوحة التحكم / Dashboard العميل
 * Completely isolated from core financial operations, read-only to existing data,
 * and manages Primary Capital Treasury records in MySQL via DashboardRepository.
 */

import { Money } from './money.js';
import { calculateRowOfficeDeduction } from './services/financialCalculator.js';
import {
  ROW_DISBURSEMENT_STATUS,
  getRowDisbursementStatus,
  getStableRowId,
} from './constants/payoutStatus.js';
import { AuthModule } from './auth.js';
import { FinancialService } from './financial.js';
import { printHTML, buildPrintDocument } from './printEngine.js';
import { ApiClient } from './services/apiClient.js';
import { ClientRepository } from './services/clientRepository.js';
import { DashboardRepository } from './services/dashboardRepository.js';
import { DateUtils } from './dateUtils.js';
import { dbBool } from './dbTypes.js';
import { generateId as _uuid } from './utils/idGenerator.js';

// ── Domain constants (self-contained — no external import dependency) ──────
const TREASURY_ENTRY_TYPE = Object.freeze({ DEPOSIT: 'deposit', WITHDRAW: 'withdraw' });
const TREASURY_EFFECT = Object.freeze({ EXPENSE: 'expense', SALARY: 'salary' });
const DOMAIN_EVENT = Object.freeze({
  TREASURY_CHANGED : 'treasury:changed',
  RECEIPTS_CHANGED : 'receipts:changed',
  OWNERS_CHANGED   : 'owners:changed',
});

// ─── CONFIGURATION ──────────────────────────────────────────────────────────

const STATE = {
  quickRange: '', // 'day', 'week', 'month', 'manual', or ''
  from: '',
  to: '',
  capitalCollapsed: true, // Collapsed by default — lazy-loads on first expansion
};

const CAPITAL_PAGE_SIZE = 100;

let _isSavingCapital = false; // module-scoped submit lock to prevent double-click submissions
let _isPrintingCapital = false;
let _printCapitalSeq = 0;
let _activeUsername = null;

// Independent request tokens & state for each dashboard section
let _periodStatsSeq = 0;
let _inFlightPeriodReq = null; // { key, passive, includePending, seq, pendingSeq, promise, trailingPeriod, trailingPeriodIncludePending, trailingPending }
const _periodStatsState = {
  status: 'idle', // 'idle' | 'loading' | 'ready' | 'error'
  data: null,     // { cardPayoutsCents, officeCollectionsCents, expensesAndSalariesCents, netProfitCents }
  errorMessage: '',
  loadedKey: null,
};

let _pendingSeq = 0;
let _inFlightPendingReq = null; // { passive, seq, promise, trailingPending }
const _pendingState = {
  status: 'idle',   // 'idle' | 'loading' | 'ready' | 'error'
  valueCents: null, // safe integer cents when ready
  errorMessage: '',
};

let _capitalSeq = 0;
let _capitalInFlightPassive = false;
let _capitalTrailingRefresh = false;
const _capitalState = {
  initialized: false,
  loading: false,
  loadingMore: false,
  items: [],
  hasMore: false,
  nextCursor: null,    // { created_at, id } | null
  balanceCents: null,  // complete-ledger integer cents from server (never summed from loaded page)
  appliedSearch: '',
  draftSearch: '',
  errorMessage: '',
  loadMoreError: '',
  needsRefresh: false,
};

function _currentUsername() {
  const session = AuthModule.getSession();
  if (!session?.username) throw new Error('Username required');
  return session.username;
}

function _todayISO() {
  return DateUtils.todayLocal();
}

// _uuid imported from utils/idGenerator.js

function _esc(v) {
  return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// ─── DATE HELPERS ────────────────────────────────────────────────────────────

function _shiftIsoDate(isoDate, deltaDays) {
  const [y, m, d] = isoDate.split('-').map(Number);
  const dt = new Date(Date.UTC(y, m - 1, d + deltaDays));
  const yy = String(dt.getUTCFullYear()).padStart(4, '0');
  const mm = String(dt.getUTCMonth() + 1).padStart(2, '0');
  const dd = String(dt.getUTCDate()).padStart(2, '0');
  return `${yy}-${mm}-${dd}`;
}

function _isValidCalendarIsoDate(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
  const [y, m, d] = value.split('-').map(Number);
  const dt = new Date(Date.UTC(y, m - 1, d));
  return dt.getUTCFullYear() === y && dt.getUTCMonth() === m - 1 && dt.getUTCDate() === d;
}

function _validateManualDateRange(from, to) {
  const f = typeof from === 'string' ? from.trim() : '';
  const t = typeof to === 'string' ? to.trim() : '';
  if (!f || !t) {
    return { valid: false, message: 'يرجى تحديد تاريخ البداية وتاريخ النهاية' };
  }
  if (!_isValidCalendarIsoDate(f) || !_isValidCalendarIsoDate(t)) {
    return { valid: false, message: 'صيغة التاريخ غير صالحة (YYYY-MM-DD)' };
  }
  if (f > t) {
    return { valid: false, message: 'تاريخ البداية لا يمكن أن يكون بعد تاريخ النهاية' };
  }
  return { valid: true, from: f, to: t, message: '' };
}

function _setFilterMessage(message = '') {
  const msgEl = document.getElementById('dashFilterMsg');
  if (!msgEl) return;
  if (message) {
    msgEl.textContent = message;
    msgEl.classList.remove('hidden');
  } else {
    msgEl.textContent = '';
    msgEl.classList.add('hidden');
  }
}

function _computeQuickFilterRange(rangeType) {
  const today = _todayISO();
  if (rangeType === 'day') {
    // Today (Africa/Cairo)
    return { from: today, to: today };
  }
  if (rangeType === 'week') {
    // Last 7 days, inclusive of today (Africa/Cairo)
    return { from: _shiftIsoDate(today, -6), to: today };
  }
  if (rangeType === 'month') {
    // Last 30 days, inclusive of today (Africa/Cairo)
    return { from: _shiftIsoDate(today, -29), to: today };
  }
  return { from: '', to: '' };
}

function _isDashboardHidden() {
  const page = document.getElementById('dashboardPage');
  return !page || page.classList.contains('hidden');
}

function _buildPeriodKey(from, to) {
  return from && to ? `${from}|${to}` : 'ALL';
}

function _buildPeriodQueryString(from, to, scope = 'all') {
  const params = new URLSearchParams();
  if (from && to) {
    params.set('from_date', from);
    params.set('to_date', to);
  }
  if (scope && scope !== 'all') {
    params.set('scope', scope);
  }
  const qs = params.toString();
  return qs ? `?${qs}` : '';
}

function _parseFiniteIntegerCents(data, field) {
  if (!Object.prototype.hasOwnProperty.call(data, field)) return null;
  const v = data[field];
  if (typeof v !== 'number' || !Number.isSafeInteger(v)) return null;
  return v;
}

function _parsePendingAmountsResponse(res) {
  if (!res || res.success !== true) {
    return {
      ok: false,
      message: (res && typeof res.message === 'string' && res.message.trim())
        ? res.message.trim()
        : 'تعذر تحميل المبالغ المعلقة',
    };
  }
  const data = res.data;
  if (!data || typeof data !== 'object' || Array.isArray(data)) {
    return { ok: false, message: 'استجابة المبالغ المعلقة غير صالحة' };
  }
  const valueCents = _parseFiniteIntegerCents(data, 'pending_amounts_cents');
  if (valueCents === null || valueCents < 0) {
    return { ok: false, message: 'بيانات المبالغ المعلقة ناقصة أو غير صالحة' };
  }
  return { ok: true, valueCents };
}

function _parsePeriodStatsResponse(res) {
  if (!res || res.success !== true) {
    return {
      ok: false,
      message: (res && typeof res.message === 'string' && res.message.trim())
        ? res.message.trim()
        : 'تعذر تحميل إحصائيات لوحة التحكم',
    };
  }
  const data = res.data;
  if (!data || typeof data !== 'object' || Array.isArray(data)) {
    return { ok: false, message: 'استجابة الإحصائيات غير صالحة' };
  }
  const cardPayoutsCents = _parseFiniteIntegerCents(data, 'total_card_payouts_cents');
  const officeCollectionsCents = _parseFiniteIntegerCents(data, 'office_collections_cents');
  const expensesAndSalariesCents = _parseFiniteIntegerCents(data, 'expenses_and_salaries_cents');
  if (
    cardPayoutsCents === null ||
    officeCollectionsCents === null ||
    expensesAndSalariesCents === null
  ) {
    return { ok: false, message: 'بيانات الإحصائيات ناقصة أو غير صالحة' };
  }
  const totalOutflowCents = cardPayoutsCents + expensesAndSalariesCents;
  const netProfitCents = officeCollectionsCents - totalOutflowCents;
  if (!Number.isSafeInteger(totalOutflowCents) || !Number.isSafeInteger(netProfitCents)) {
    return { ok: false, message: 'بيانات الإحصائيات خارج النطاق الآمن' };
  }
  return {
    ok: true,
    data: {
      cardPayoutsCents,
      officeCollectionsCents,
      expensesAndSalariesCents,
      netProfitCents,
    },
  };
}

function _resetSectionStates() {
  STATE.quickRange = '';
  STATE.from = '';
  STATE.to = '';
  STATE.capitalCollapsed = true;

  _periodStatsSeq += 1;
  _inFlightPeriodReq = null;
  _periodStatsState.status = 'idle';
  _periodStatsState.data = null;
  _periodStatsState.errorMessage = '';
  _periodStatsState.loadedKey = null;

  _pendingSeq += 1;
  _inFlightPendingReq = null;
  _pendingState.status = 'idle';
  _pendingState.valueCents = null;
  _pendingState.errorMessage = '';

  _capitalSeq += 1;
  _printCapitalSeq += 1;
  _isPrintingCapital = false;
  _capitalInFlightPassive = false;
  _capitalTrailingRefresh = false;
  _capitalState.initialized = false;
  _capitalState.loading = false;
  _capitalState.loadingMore = false;
  _capitalState.items = [];
  _capitalState.hasMore = false;
  _capitalState.nextCursor = null;
  _capitalState.balanceCents = null;
  _capitalState.appliedSearch = '';
  _capitalState.draftSearch = '';
  _capitalState.errorMessage = '';
  _capitalState.loadMoreError = '';
  _capitalState.needsRefresh = false;
}

// ─── AGGREGATE CALCULATIONS (DETERMINISTIC & MEMORIZED) ──────────────────────

/**
 * Normalize an office name using the canonical office-matching rules from
 * VehicleLedgerRepository::resolveOfficeForRow (trim, collapse whitespace, lowercase).
 */
function _normalizeOfficeKey(value) {
  return String(value ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
}

/**
 * Build lookup maps for active offices (`deleted_at == null`).
 */
function _buildActiveOfficesLookup(offices) {
  const officeById = new Map();
  const officeByNameKey = new Map();
  if (Array.isArray(offices)) {
    for (const office of offices) {
      if (!office || typeof office !== 'object') continue;
      if (office.deleted_at !== null && office.deleted_at !== undefined) continue;
      if (office.id !== undefined && office.id !== null && String(office.id).trim() !== '') {
        officeById.set(String(office.id).trim(), office);
      }
      const nameKey = _normalizeOfficeKey(office.name);
      if (nameKey && !officeByNameKey.has(nameKey)) {
        officeByNameKey.set(nameKey, office);
      }
    }
  }
  return { officeById, officeByNameKey };
}

/**
 * Resolve the active office associated with a receipt row using the exact
 * matching order of VehicleLedgerRepository::resolveOfficeForRow:
 *   1. Normalized `row.office` name matched against active offices.
 *   2. Fallback to `row.office_id` matched against active offices.
 */
function _resolveOfficeForRow(row, officeById, officeByNameKey) {
  if (!row || typeof row !== 'object') return null;
  const officeKey = _normalizeOfficeKey(row.office);
  if (officeKey && officeByNameKey.has(officeKey)) {
    return officeByNameKey.get(officeKey);
  }
  const officeId = row.office_id !== undefined && row.office_id !== null
    ? String(row.office_id).trim()
    : '';
  if (officeId && officeById.has(officeId)) {
    return officeById.get(officeId);
  }
  return null;
}

/**
 * Check whether a treasury or vehicle_ledger movement represents a row-disbursement
 * credit to an office balance (`reference_type === 'receipt_row_disbursement'` or
 * `effect === 'row_disbursement'` with deposit/OFFICE_DEPOSIT type for an office).
 */
function _isRowDisbursementOfficeMovement(movement) {
  if (!movement || typeof movement !== 'object') return false;
  if (movement.deleted_at !== null && movement.deleted_at !== undefined) return false;

  const refType = String(movement.reference_type ?? '').trim();
  const effect = String(movement.effect ?? '').trim();
  if (refType !== 'receipt_row_disbursement' && effect !== 'row_disbursement') {
    return false;
  }

  const type = String(movement.type ?? '').trim();
  if (type && type !== 'deposit' && type !== 'OFFICE_DEPOSIT') {
    return false;
  }

  const clientType = String(movement.client_type ?? '').trim().toLowerCase();
  if (clientType && clientType !== 'office') {
    return false;
  }

  return true;
}

/**
 * Calculate the canonical office credit in integer cents for a disbursed receipt row:
 *   total_cents = net_cents + sarf_cents = Money.toCents(calculateRowOfficeDeduction(row))
 * Matches VehicleLedgerRepository::calculateRowNetAndSarfCents($row).
 */
function _calculateRowDisbursementCents(row) {
  if (!row || typeof row !== 'object') return 0;
  return Money.toCents(calculateRowOfficeDeduction(row));
}

/**
 * Calculates "إجمالي المحصل من المكاتب":
 * Total amount credited to active office balances when receipt rows are marked
 * as disbursed (`disbursement_status === 'paid'`, `تم صرفه`).
 *
 * Source of truth & accounting rules:
 *   - Uses the canonical row-disbursement formula `net + sarf`
 *     (`calculateRowOfficeDeduction` / `VehicleLedgerRepository::calculateRowNetAndSarfCents`).
 *   - Only counts non-separator rows whose row-level `disbursement_status` is `'paid'`
 *     (`getRowDisbursementStatus(row) === ROW_DISBURSEMENT_STATUS.PAID`), never inferring
 *     row disbursement from receipt-level `payment_status`.
 *   - Resolves each row's office against active offices via normalized `row.office` name
 *     with fallback to `row.office_id` (`VehicleLedgerRepository::resolveOfficeForRow`).
 *   - Reconciles against `receipt_row_disbursement` movements when provided: reversed
 *     disbursements (`is_reversed = 1` without a subsequent active disbursement) are
 *     excluded, and unrelated office/receipt movements are ignored.
 *   - Deduplicates receipts, row IDs, and `receiptId:rowId` reference keys to prevent
 *     double-counting across repeated updates or duplicate records.
 */
export function calculateTotalCollectedFromCompanies(activeReceipts, offices, movements = null) {
  const hasOfficesArg = Array.isArray(offices);
  const { officeById, officeByNameKey } = _buildActiveOfficesLookup(offices);

  const activeMovementByRefId = new Map();
  const reversedRefIds = new Set();
  const seenMovementIds = new Set();

  if (Array.isArray(movements)) {
    for (const m of movements) {
      if (!_isRowDisbursementOfficeMovement(m)) continue;

      if (m.id !== undefined && m.id !== null && String(m.id).trim() !== '') {
        const mid = `${String(m.type ?? '')}:${String(m.id).trim()}`;
        if (seenMovementIds.has(mid)) continue;
        seenMovementIds.add(mid);
      }

      const refId = String(m.reference_id ?? '').trim();
      if (!refId) continue;

      if (dbBool(m.is_reversed)) {
        reversedRefIds.add(refId);
        continue;
      }

      const amountCents = Math.round(Number(m.amount) || 0);
      if (amountCents <= 0) continue;

      if (!activeMovementByRefId.has(refId)) {
        activeMovementByRefId.set(refId, m);
      }
    }
  }

  let totalCents = 0;
  const seenReceiptIds = new Set();
  const seenRefIds = new Set();

  if (Array.isArray(activeReceipts)) {
    for (let rIdx = 0; rIdx < activeReceipts.length; rIdx++) {
      const receipt = activeReceipts[rIdx];
      if (!receipt || typeof receipt !== 'object') continue;
      if (receipt.deleted_at !== null && receipt.deleted_at !== undefined) continue;

      const receiptId =
        receipt.id !== undefined && receipt.id !== null && String(receipt.id).trim() !== ''
          ? String(receipt.id).trim()
          : '';
      if (receiptId) {
        if (seenReceiptIds.has(receiptId)) continue;
        seenReceiptIds.add(receiptId);
      }

      const rows = Array.isArray(receipt.rows)
        ? receipt.rows
        : typeof receipt.rows === 'string'
          ? (() => {
              try {
                return JSON.parse(receipt.rows) || [];
              } catch (_) {
                return [];
              }
            })()
          : [];

      const seenRowIds = new Set();

      for (let idx = 0; idx < rows.length; idx++) {
        const row = rows[idx];
        if (!row || typeof row !== 'object') continue;
        if (row._type === 'separator' || row.type === 'separator' || row.row_type === 'separator') {
          continue;
        }

        const rowId = getStableRowId(row, receiptId || `r${rIdx}`, idx);
        if (seenRowIds.has(rowId)) continue;

        const rowRefId = receiptId ? `${receiptId}:${rowId}` : rowId;
        if (seenRefIds.has(rowRefId)) continue;

        if (getRowDisbursementStatus(row) !== ROW_DISBURSEMENT_STATUS.PAID) {
          continue;
        }

        if (reversedRefIds.has(rowRefId) && !activeMovementByRefId.has(rowRefId)) {
          continue;
        }

        const office = _resolveOfficeForRow(row, officeById, officeByNameKey);
        if (hasOfficesArg && !office) {
          continue;
        }

        const activeMovement = activeMovementByRefId.get(rowRefId);
        if (activeMovement && office && activeMovement.client_id !== undefined && activeMovement.client_id !== null && String(activeMovement.client_id).trim() !== '') {
          if (String(activeMovement.client_id).trim() !== String(office.id).trim()) {
            continue;
          }
        }

        const rowCents = _calculateRowDisbursementCents(row);
        if (rowCents <= 0) continue;

        seenRowIds.add(rowId);
        seenRefIds.add(rowRefId);
        totalCents += rowCents;
      }
    }
  }

  return Money.toDecimal(totalCents);
}

// ─── PRIMARY CAPITAL TREASURY STORAGE LAYER ──────────────────────────────────

async function _addCapitalTransaction(username, type, amount, note, date) {
  const cents = Money.toCents(amount);
  if (cents <= 0) throw new Error('❌ يجب أن يكون المبلغ أكبر من صفر');

  const payload = {
    id: _uuid(),
    username,
    type, // 'deposit' | 'withdraw'
    amount: cents,
    note: String(note || '').trim() || (type === TREASURY_ENTRY_TYPE.DEPOSIT ? 'إيداع رأس مال' : 'سحب رأس مال'),
    date: date || _todayISO(),
  };

  await DashboardRepository.saveTransaction(payload, { username });
  window.dispatchEvent(new CustomEvent('capital:changed'));
}

async function _deleteCapitalTransaction(username, id) {
  await DashboardRepository.deleteTransaction(id, { username });
  window.dispatchEvent(new CustomEvent('capital:changed'));
}

// ─── STYLE INJECTION FOR COMPLETE CSS ISOLATION ──────────────────────────────

function _injectIsolatedStyles() {
  if (document.getElementById('dashboard-isolated-styles')) return;

  const style = document.createElement('style');
  style.id = 'dashboard-isolated-styles';
  style.textContent = `
    /* ==========================================
       DASHBOARD NAMESPACED ISOLATED STYLES
       ========================================== */

    /* Core container */
    .dashboard-page {
      display: flex;
      flex-direction: column;
      gap: 1.5rem;
      direction: rtl !important;
      text-align: right !important;
      font-family: 'Cairo', Arial, sans-serif !important;
      color: #1f2937;
      background-color: #f9fafb;
    }

    /* Isolated Cards */
    .dashboard-card {
      background: #ffffff !important;
      border-radius: 1rem !important;
      box-shadow: 0 4px 6px -1px rgba(0,0,0,0.08), 0 2px 4px -1px rgba(0,0,0,0.04) !important;
      padding: 1.5rem !important;
      border: 1px solid #e5e7eb !important;
      position: relative !important;
      transition: box-shadow 0.25s ease, transform 0.25s ease !important;
    }

    .dashboard-card-hover:hover {
      box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1), 0 4px 6px -2px rgba(0,0,0,0.05) !important;
    }

    /* Header Inner Alignments */
    .dashboard-header-inner {
      display: flex;
      flex-direction: row;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 1.5rem;
    }

    @media (max-width: 1024px) {
      .dashboard-header-inner {
        flex-direction: column;
        align-items: flex-start;
      }
    }

    /* Filters Layout */
    .dashboard-filters-area {
      display: flex;
      flex-direction: column;
      gap: 0.75rem;
      width: auto;
    }

    @media (max-width: 1024px) {
      .dashboard-filters-area {
        width: 100%;
      }
    }

    /* Quick Period Selector */
    .dashboard-quick-filters {
      display: flex;
      gap: 0.5rem;
      flex-wrap: wrap;
    }

    /* Quick Filter Action Button */
    .dashboard-filter-btn {
      background-color: #e5e7eb !important;
      color: #374151 !important;
      font-weight: 700 !important;
      padding: 0.45rem 1rem !important;
      border-radius: 0.5rem !important;
      border: none !important;
      cursor: pointer !important;
      transition: background-color 0.2s, color 0.2s !important;
      font-size: 0.75rem !important;
      font-family: inherit !important;
    }

    .dashboard-filter-btn:hover {
      background-color: #2563eb !important;
      color: #ffffff !important;
    }

    .dashboard-filter-btn.active {
      background-color: #2563eb !important;
      color: #ffffff !important;
      box-shadow: 0 2px 4px rgba(37, 99, 235, 0.2) !important;
    }

    /* Manual Period Form Container */
    .dashboard-manual-filter-bar {
      background-color: #f9fafb !important;
      border: 1px solid #e5e7eb !important;
      border-radius: 0.75rem !important;
      padding: 0.5rem 1rem !important;
      display: flex;
      align-items: center;
      gap: 0.75rem;
      flex-wrap: wrap;
    }

    .dashboard-manual-filter-bar label {
      font-size: 0.75rem !important;
      font-weight: 700 !important;
      color: #4b5563 !important;
      margin: 0 !important;
    }

    .dashboard-manual-filter-bar input[type="date"] {
      border: 1px solid #cbd5e1 !important;
      border-radius: 0.5rem !important;
      padding: 0.35rem 0.65rem !important;
      font-size: 0.8125rem !important;
      font-family: inherit !important;
      color: #1f2937 !important;
      background-color: #ffffff !important;
      outline: none !important;
      transition: border-color 0.15s, box-shadow 0.15s !important;
    }

    .dashboard-manual-filter-bar input[type="date"]:focus {
      border-color: #7c3aed !important;
      box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.15) !important;
    }

    .dashboard-apply-btn {
      background-color: #4f46e5 !important;
      color: #ffffff !important;
      font-weight: 700 !important;
      padding: 0.45rem 1.25rem !important;
      border-radius: 0.5rem !important;
      border: none !important;
      cursor: pointer !important;
      transition: background-color 0.15s, box-shadow 0.15s !important;
      font-size: 0.75rem !important;
      font-family: inherit !important;
    }

    .dashboard-apply-btn:hover {
      background-color: #3730a3 !important;
      box-shadow: 0 4px 6px rgba(79, 70, 229, 0.15) !important;
    }

    .dashboard-filter-msg {
      margin: 0 !important;
      font-size: 0.75rem !important;
      font-weight: 700 !important;
      color: #b91c1c !important;
      text-align: right !important;
    }

    /* Statistics Responsive Grid */
    .dashboard-grid {
      display: grid !important;
      grid-template-columns: repeat(5, 1fr) !important;
      gap: 1rem !important;
      width: 100% !important;
    }

    @media (max-width: 1280px) {
      .dashboard-grid {
        grid-template-columns: repeat(3, 1fr) !important;
      }
    }

    @media (max-width: 768px) {
      .dashboard-grid {
        grid-template-columns: repeat(2, 1fr) !important;
      }
    }

    @media (max-width: 480px) {
      .dashboard-grid {
        grid-template-columns: 1fr !important;
      }
    }

    /* Single Statistics Card with animated hover */
    .dashboard-stat-card {
      position: relative !important;
      border-radius: 1rem !important;
      padding: 1.25rem !important;
      color: #ffffff !important;
      box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1) !important;
      border: 1px solid rgba(255, 255, 255, 0.15) !important;
      transform: translateY(0) !important;
      transition: transform 0.25s ease, box-shadow 0.25s ease !important;
      display: flex !important;
      flex-direction: column !important;
      justify-content: space-between !important;
      min-height: 125px !important;
    }

    .dashboard-stat-card:hover {
      transform: translateY(-4px) !important;
      box-shadow: 0 10px 15px -3px rgba(0,0,0,0.15) !important;
    }

    .dashboard-stat-title {
      font-size: 0.75rem !important;
      font-weight: 700 !important;
      color: rgba(255, 255, 255, 0.88) !important;
      margin: 0 0 0.5rem 0 !important;
    }

    .dashboard-stat-value {
      font-size: 1.625rem !important;
      font-weight: 800 !important;
      color: #ffffff !important;
      margin: 0 !important;
      line-height: 1.25 !important;
      font-variant-numeric: tabular-nums !important;
      direction: ltr !important;
      unicode-bidi: embed !important;
      text-align: right !important;
    }

    .dashboard-stat-value span {
      font-size: 0.75rem !important;
      font-weight: 600 !important;
      margin-right: 3px !important;
    }

    .dashboard-stat-desc {
      font-size: 0.6875rem !important;
      color: rgba(255, 255, 255, 0.7) !important;
      margin: 0.5rem 0 0 0 !important;
    }

    /* Gradient colors for summary cards */
    .dashboard-stat-indigo  { background: linear-gradient(135deg, #4f46e5, #7c3aed) !important; }
    .dashboard-stat-rose    { background: linear-gradient(135deg, #f43f5e, #be123c) !important; }
    .dashboard-stat-teal    { background: linear-gradient(135deg, #0d9488, #115e59) !important; }
    .dashboard-stat-sky     { background: linear-gradient(135deg, #0ea5e9, #0369a1) !important; }
    .dashboard-stat-emerald { background: linear-gradient(135deg, #10b981, #047857) !important; }

    /* Capital treasury independent section container */
    .dashboard-capital-box {
      background: #ffffff !important;
      border-radius: 1rem !important;
      box-shadow: 0 4px 6px -1px rgba(0,0,0,0.08) !important;
      border: 1px solid #e5e7eb !important;
      overflow: hidden !important;
    }

    .dashboard-capital-header {
      background: linear-gradient(135deg, #1f2937, #374151) !important;
      padding: 1rem 1.5rem !important;
      display: flex !important;
      justify-content: space-between !important;
      align-items: center !important;
      cursor: pointer !important;
      user-select: none !important;
      color: #ffffff !important;
    }

    .dashboard-capital-header-title {
      display: flex !important;
      align-items: center !important;
      gap: 0.75rem !important;
      margin: 0 !important;
      color: #ffffff !important;
      font-size: 1.0625rem !important;
      font-weight: 800 !important;
    }

    .dashboard-capital-arrow {
      color: #ffffff !important;
      background: none !important;
      border: none !important;
      cursor: pointer !important;
      padding: 0.25rem !important;
      display: flex !important;
      align-items: center !important;
      justify-content: center !important;
      transition: transform 0.25s ease !important;
    }

    .dashboard-capital-arrow svg {
      width: 1.25rem !important;
      height: 1.25rem !important;
    }

    .dashboard-capital-content {
      padding: 1.5rem !important;
      display: flex !important;
      flex-direction: column !important;
      gap: 1.5rem !important;
    }

    .dashboard-capital-content.hidden {
      display: none !important;
    }

    .dashboard-capital-layout {
      display: grid !important;
      grid-template-columns: 1fr 2fr !important;
      gap: 1.5rem !important;
    }

    @media (max-width: 1024px) {
      .dashboard-capital-layout {
        grid-template-columns: 1fr !important;
      }
    }

    /* Balance presentation box inside capital */
    .dashboard-capital-balance-card {
      background: linear-gradient(135deg, #f9fafb, #f3f4f6) !important;
      border: 1px solid #e5e7eb !important;
      border-radius: 0.75rem !important;
      padding: 1.5rem !important;
      display: flex !important;
      flex-direction: column !important;
      justify-content: space-between !important;
      box-shadow: inset 0 2px 4px rgba(0,0,0,0.01) !important;
      height: 100% !important;
    }

    .dashboard-capital-balance-label {
      font-size: 0.8125rem !important;
      font-weight: 700 !important;
      color: #4b5563 !important;
      margin: 0 0 0.5rem 0 !important;
    }

    .dashboard-capital-balance-value {
      font-size: 2.125rem !important;
      font-weight: 800 !important;
      color: #1f2937 !important;
      margin: 0 !important;
      font-variant-numeric: tabular-nums !important;
      direction: ltr !important;
      unicode-bidi: embed !important;
      text-align: right !important;
    }

    /* Action buttons in balance card */
    .dashboard-capital-actions {
      display: flex !important;
      gap: 0.75rem !important;
      margin-top: 1.5rem !important;
    }

    .dashboard-btn {
      flex: 1 !important;
      font-weight: 700 !important;
      padding: 0.625rem 1rem !important;
      border-radius: 0.5rem !important;
      border: none !important;
      cursor: pointer !important;
      transition: background-color 0.15s, box-shadow 0.15s !important;
      font-size: 0.75rem !important;
      text-align: center !important;
      font-family: inherit !important;
    }

    .dashboard-btn-success {
      background-color: #16a34a !important;
      color: #ffffff !important;
    }

    .dashboard-btn-success:hover {
      background-color: #15803d !important;
      box-shadow: 0 4px 6px rgba(22, 163, 74, 0.15) !important;
    }

    .dashboard-btn-danger {
      background-color: #dc2626 !important;
      color: #ffffff !important;
    }

    .dashboard-btn-danger:hover {
      background-color: #b91c1c !important;
      box-shadow: 0 4px 6px rgba(220, 38, 38, 0.15) !important;
    }

    /* Transaction history controls */
    .dashboard-capital-controls {
      display: flex !important;
      flex-direction: column !important;
      gap: 1rem !important;
    }

    .dashboard-search-bar {
      display: flex !important;
      gap: 0.75rem !important;
      align-items: center !important;
      flex-wrap: wrap !important;
    }

    .dashboard-pagination-bar {
      display: flex !important;
      align-items: center !important;
      justify-content: space-between !important;
      gap: 0.75rem !important;
      flex-wrap: wrap !important;
      font-size: 0.75rem !important;
      color: #4b5563 !important;
      font-weight: 700 !important;
    }

    .dashboard-load-more-btn {
      background-color: #1f2937 !important;
      color: #ffffff !important;
      font-weight: 700 !important;
      font-size: 0.75rem !important;
      padding: 0.45rem 1.1rem !important;
      border-radius: 0.5rem !important;
      border: none !important;
      cursor: pointer !important;
      font-family: inherit !important;
      transition: background-color 0.15s !important;
    }

    .dashboard-load-more-btn:hover:not(:disabled) {
      background-color: #111827 !important;
    }

    .dashboard-load-more-btn:disabled {
      opacity: 0.6 !important;
      cursor: not-allowed !important;
    }

    .dashboard-search-input {
      flex: 1 !important;
      padding: 0.5rem 1rem !important;
      border: 1px solid #cbd5e1 !important;
      border-radius: 0.5rem !important;
      font-size: 0.75rem !important;
      outline: none !important;
      font-family: inherit !important;
      transition: border-color 0.15s, box-shadow 0.15s !important;
    }

    .dashboard-search-input:focus {
      border-color: #4f46e5 !important;
      box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.15) !important;
    }

    .dashboard-print-btn {
      background: linear-gradient(135deg, #7c3aed, #6d28d9) !important;
      color: #ffffff !important;
      font-weight: 700 !important;
      font-size: 0.75rem !important;
      padding: 0.5rem 1.25rem !important;
      border-radius: 0.5rem !important;
      border: none !important;
      cursor: pointer !important;
      font-family: inherit !important;
      white-space: nowrap !important;
      transition: filter 0.15s, box-shadow 0.15s !important;
    }

    .dashboard-print-btn:hover {
      filter: brightness(0.95) !important;
      box-shadow: 0 4px 6px rgba(124, 58, 237, 0.15) !important;
    }

    /* Scrolling Table Wrapper for Transactions */
    .dashboard-table-wrapper {
      border-radius: 0.75rem !important;
      border: 1px solid #e5e7eb !important;
      overflow-x: auto !important;
      overflow-y: auto !important;
      max-height: 250px !important;
    }

    /* Namespaced Table */
    .dashboard-table {
      width: 100% !important;
      border-collapse: collapse !important;
      font-size: 0.75rem !important;
      background: #ffffff !important;
    }

    .dashboard-table th {
      background-color: #1f2937 !important;
      color: #ffffff !important;
      font-weight: 700 !important;
      padding: 0.75rem 1rem !important;
      text-align: right !important;
      white-space: nowrap !important;
    }

    .dashboard-table td {
      padding: 0.625rem 1rem !important;
      border-bottom: 1px solid #f3f4f6 !important;
      color: #374151 !important;
      vertical-align: middle !important;
      white-space: nowrap !important;
    }

    .dashboard-table tbody tr:nth-child(even) {
      background-color: #f9fafb !important;
    }

    .dashboard-table tbody tr:hover {
      background-color: #f1f5f9 !important;
    }

    /* Labels inside table */
    .dashboard-deposit-label {
      color: #15803d !important;
      font-weight: 700 !important;
      background-color: #dcfce7 !important;
      padding: 0.125rem 0.5rem !important;
      border-radius: 0.25rem !important;
      font-size: 0.6875rem !important;
      display: inline-block !important;
    }

    .dashboard-withdraw-label {
      color: #b91c1c !important;
      font-weight: 700 !important;
      background-color: #fee2e2 !important;
      padding: 0.125rem 0.5rem !important;
      border-radius: 0.25rem !important;
      font-size: 0.6875rem !important;
      display: inline-block !important;
    }

    /* Dialog Modals */
    .dashboard-modal-overlay {
      position: fixed !important;
      inset: 0 !important;
      background-color: rgba(0, 0, 0, 0.5) !important;
      display: flex !important;
      align-items: center !important;
      justify-content: center !important;
      z-index: 9999 !important;
      padding: 1rem !important;
    }

    .dashboard-modal-overlay.hidden {
      display: none !important;
    }

    .dashboard-modal {
      background-color: #ffffff !important;
      border-radius: 1rem !important;
      box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04) !important;
      width: 100% !important;
      max-width: 24rem !important;
      padding: 1.5rem !important;
      direction: rtl !important;
      text-align: right !important;
      font-family: inherit !important;
    }

    .dashboard-modal-header {
      display: flex !important;
      align-items: center !important;
      justify-content: space-between !important;
      margin-bottom: 1rem !important;
      padding-bottom: 0.5rem !important;
      border-b: 1px solid #f3f4f6 !important;
    }

    .dashboard-modal-title {
      font-size: 0.9375rem !important;
      font-weight: 800 !important;
      color: #1f2937 !important;
      margin: 0 !important;
    }

    .dashboard-modal-close {
      background: none !important;
      border: none !important;
      color: #9ca3af !important;
      cursor: pointer !important;
      padding: 0.25rem !important;
      display: flex !important;
      align-items: center !important;
      justify-content: center !important;
      transition: color 0.15s !important;
    }

    .dashboard-modal-close:hover {
      color: #4b5563 !important;
    }

    .dashboard-modal-body {
      display: flex !important;
      flex-direction: column !important;
      gap: 1rem !important;
    }

    .dashboard-modal-field {
      display: flex !important;
      flex-direction: column !important;
      gap: 0.25rem !important;
    }

    .dashboard-modal-label {
      font-size: 0.75rem !important;
      font-weight: 700 !important;
      color: #4b5563 !important;
    }

    .dashboard-modal-input {
      width: 100% !important;
      padding: 0.5rem 0.75rem !important;
      border: 1px solid #cbd5e1 !important;
      border-radius: 0.5rem !important;
      font-size: 0.8125rem !important;
      outline: none !important;
      background-color: #ffffff !important;
      font-family: inherit !important;
      transition: border-color 0.15s, box-shadow 0.15s !important;
    }

    .dashboard-modal-input:focus {
      border-color: #2563eb !important;
      box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.15) !important;
    }

    .dashboard-modal-button {
      width: 100% !important;
      background-color: #2563eb !important;
      color: #ffffff !important;
      font-weight: 700 !important;
      padding: 0.625rem 1rem !important;
      border-radius: 0.5rem !important;
      border: none !important;
      cursor: pointer !important;
      font-size: 0.75rem !important;
      font-family: inherit !important;
      transition: background-color 0.15s !important;
    }

    .dashboard-modal-button:hover {
      background-color: #1d4ed8 !important;
    }

    .dashboard-modal-msg {
      font-size: 0.75rem !important;
      color: #b91c1c !important;
      font-weight: 700 !important;
      background-color: #fee2e2 !important;
      border: 1px solid rgba(220, 38, 38, 0.2) !important;
      border-radius: 0.5rem !important;
      padding: 0.5rem !important;
    }
  `;
  document.head.appendChild(style);
}

// ─── RENDERING ───────────────────────────────────────────────────────────────

function _renderShell() {
  const page = document.getElementById('dashboardPage');
  if (!page) return;

  // Render the main dashboard content container if it doesn't exist
  let mainContent = page.querySelector('.dashboard-page');
  if (!mainContent) {
    mainContent = document.createElement('div');
    mainContent.className = 'dashboard-page';
    page.appendChild(mainContent);
  }

  mainContent.innerHTML = `
      <!-- Section 1: Header + Filters -->
      <div class="dashboard-card dashboard-card-hover">
        <div class="dashboard-header-inner">
          <div>
            <h1 class="text-2xl font-bold text-gray-800" style="margin:0 0 4px 0;">Dashboard العميل</h1>
            <p class="text-muted text-xs" style="margin:0;">ملخص شامل للحركة المالية والربحية للمركبات والمكاتب</p>
          </div>
          
          <!-- Filters area -->
          <div class="dashboard-filters-area">
            <!-- Row 1: Quick Filters -->
            <div class="dashboard-quick-filters">
              <button id="btnRangeDay" type="button" class="dashboard-filter-btn">يوم</button>
              <button id="btnRangeWeek" type="button" class="dashboard-filter-btn">أسبوع</button>
              <button id="btnRangeMonth" type="button" class="dashboard-filter-btn">شهر</button>
              <button id="btnRangeAll" type="button" class="dashboard-filter-btn">الكل</button>
            </div>
            
            <!-- Row 2: Manual Date Filter -->
            <div class="dashboard-manual-filter-bar">
              <label>من</label>
              <input id="dashFromDate" type="date">
              <label>إلى</label>
              <input id="dashToDate" type="date">
              <button id="btnApplyManualDate" type="button" class="dashboard-apply-btn">تطبيق</button>
            </div>
            <p id="dashFilterMsg" class="dashboard-filter-msg hidden" role="alert"></p>
          </div>
        </div>
      </div>

      <!-- Section 2: Statistics Cards Grid -->
      <div id="dashboardStatsGrid" class="dashboard-grid">
        <!-- Dynamic Cards Inserted Here -->
      </div>

      <!-- Section 3: Capital Treasury Section -->
      <div class="dashboard-capital-box">
        <!-- Collapsible Header -->
        <div id="capitalHeader" class="dashboard-capital-header">
          <div class="dashboard-capital-header-title">
            <span>💼</span>
            <span>الخزنة الرئيسية (رأس المال الخاص)</span>
          </div>
          <button id="btnCollapseCapital" class="dashboard-capital-arrow" aria-label="عرض أو إخفاء الخزنة الرئيسية">
            <svg id="svgCollapseArrow" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width:20px;height:20px; transition: transform 0.2s ease; transform: ${STATE.capitalCollapsed ? 'rotate(180deg)' : 'rotate(0deg)'};">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7"/>
            </svg>
          </button>
        </div>

        <!-- Collapsible Content -->
        <div id="capitalContent" class="dashboard-capital-content${STATE.capitalCollapsed ? ' hidden' : ''}">
          <div class="dashboard-capital-layout">
            <!-- Balance and Quick Actions Card -->
            <div class="dashboard-capital-balance-card">
              <div>
                <p class="dashboard-capital-balance-label">رصيد الخزنة الرئيسية الحالي</p>
                <h3 id="capitalBalanceVal" class="dashboard-capital-balance-value">—</h3>
              </div>
              <div class="dashboard-capital-actions">
                <button id="btnCapitalDeposit" type="button" class="dashboard-btn dashboard-btn-success">➕ إيداع رأس مال</button>
                <button id="btnCapitalWithdraw" type="button" class="dashboard-btn dashboard-btn-danger">➖ سحب رأس مال</button>
              </div>
            </div>

            <!-- Transaction Table and Search Area -->
            <div class="dashboard-capital-controls">
              <div class="dashboard-search-bar">
                <input id="capitalSearchInput" type="text" placeholder="🔍 ابحث في حركات الخزنة الرئيسية..." class="dashboard-search-input">
                <button id="btnCapitalSearch" type="button" class="dashboard-apply-btn">بحث</button>
                <button id="btnCapitalClearSearch" type="button" class="dashboard-filter-btn">مسح</button>
                <button id="btnPrintCapital" type="button" class="dashboard-print-btn">🖨️ طباعة كشف الخزنة</button>
              </div>

              <div class="dashboard-table-wrapper">
                <table class="dashboard-table">
                  <thead>
                    <tr>
                      <th>التاريخ</th>
                      <th style="text-align:center;">النوع</th>
                      <th>المبلغ</th>
                      <th>البيان / الملاحظات</th>
                      <th style="text-align:center;">المسؤول</th>
                      <th style="text-align:center;" class="no-print">إجراءات</th>
                    </tr>
                  </thead>
                  <tbody id="capitalTableBody">
                    <!-- Dynamic rows inserted here -->
                  </tbody>
                </table>
              </div>

              <div id="capitalPaginationBar" class="dashboard-pagination-bar">
                <span id="capitalPaginationInfo"></span>
                <button id="btnLoadMoreCapital" type="button" class="dashboard-load-more-btn hidden">تحميل المزيد (100)</button>
              </div>
              <p id="capitalLoadMoreMsg" class="dashboard-filter-msg hidden" role="alert"></p>
            </div>
          </div>
        </div>
      </div>

      <!-- Section 4: Spacing Area / Footer -->
      <div style="padding: 1rem 0; text-align: center; font-size: 0.75rem; color: var(--color-gray-400); font-weight: 700; border-top: 1px solid var(--color-gray-200);">
        نظام Karta المالي — لوحة التحكم الذكية &copy; 2026
      </div>
  `;

  // Render the modal overlay container ONLY once
  let modal = page.querySelector('#dashCapitalModal');
  if (!modal) {
    modal = document.createElement('div');
    modal.id = 'dashCapitalModal';
    modal.className = 'dashboard-modal-overlay hidden';
    modal.innerHTML = `
      <div class="dashboard-modal">
        <div class="dashboard-modal-header">
          <h3 id="dashModalTitle" class="dashboard-modal-title">إيداع رأس مال</h3>
          <button id="btnDashModalClose" type="button" class="dashboard-modal-close" aria-label="إغلاق النافذة">
            <svg style="width:20px;height:20px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
          </button>
        </div>
        <div class="dashboard-modal-body">
          <div class="dashboard-modal-field">
            <label class="dashboard-modal-label" for="dashModalAmount">المبلغ (جنيه)</label>
            <input id="dashModalAmount" type="number" min="0.01" step="0.01" placeholder="0.00" class="dashboard-modal-input">
          </div>
          <div class="dashboard-modal-field">
            <label class="dashboard-modal-label" for="dashModalDate">التاريخ</label>
            <input id="dashModalDate" type="date" class="dashboard-modal-input">
          </div>
          <div class="dashboard-modal-field">
            <label class="dashboard-modal-label" for="dashModalNote">ملاحظة / بيان الحركة</label>
            <input id="dashModalNote" type="text" placeholder="اكتب بياناً موجزاً للحركة" class="dashboard-modal-input">
          </div>
          <div id="dashModalMsg" class="dashboard-modal-msg hidden"></div>
          <button id="btnDashModalSave" type="button" class="dashboard-modal-button">حفظ الحركة</button>
        </div>
      </div>
    `;
    page.appendChild(modal);
  }
}

/**
 * Refresh the 3 period-dependent summary cards and frontend Net Profit
 * from GET /api/stats/dashboard-summary.php.
 *
 * When `options.includePending === true` (initial load, `receipts:changed`,
 * `treasury:changed`), uses `scope=all` (default) to also refresh Card 5
 * (Pending Amounts) from `pending_amounts_cents` in the SAME single request.
 * When `options.includePending` is false/omitted (date filter changes), uses
 * `scope=period` so Pending Amounts is neither recalculated nor overwritten.
 * Never reloads Capital Treasury.
 */
async function _refreshPeriodCards(options = {}) {
  const from = STATE.from && STATE.to ? STATE.from : '';
  const to = STATE.from && STATE.to ? STATE.to : '';
  const key = _buildPeriodKey(from, to);
  const isPassive = options.passive === true;
  const includePending = options.includePending === true;
  const scope = includePending ? 'all' : 'period';

  // Deduplicate concurrent same-key requests, except never let a non-passive
  // refresh (user action or real mutation) reuse an older passive poll, and
  // never let an `includePending` request reuse a `period`-only request.
  const activePeriodReq = _inFlightPeriodReq;
  if (
    !options.force &&
    activePeriodReq &&
    activePeriodReq.key === key &&
    (
      (isPassive && (!activePeriodReq.passive || !includePending || activePeriodReq.includePending)) ||
      (!isPassive && !activePeriodReq.passive && (!includePending || activePeriodReq.includePending))
    )
  ) {
    // If a passive sync poll arrives while a non-passive same-key request is in
    // flight, attach ONE trailing passive refresh to that specific request so a
    // concurrent server commit cannot be missed or clobbered by another request.
    if (isPassive && !activePeriodReq.passive) {
      activePeriodReq.trailingPeriod = true;
      if (includePending) {
        activePeriodReq.trailingPeriodIncludePending = true;
      }
    }
    return activePeriodReq.promise;
  }

  const seq = ++_periodStatsSeq;
  const pendingSeq = includePending ? ++_pendingSeq : null;
  const qs = _buildPeriodQueryString(from, to, scope);
  const req = {
    key,
    passive: isPassive,
    includePending,
    seq,
    pendingSeq,
    promise: null,
    trailingPeriod: false,
    trailingPeriodIncludePending: false,
    trailingPending: false,
  };

  if (!isPassive && _periodStatsState.loadedKey !== key) {
    _periodStatsState.status = 'loading';
    _periodStatsState.data = null;
    _periodStatsState.errorMessage = '';
  }
  if (includePending && !isPassive && _pendingState.status !== 'ready') {
    _pendingState.status = 'loading';
    _pendingState.errorMessage = '';
  }
  if (!isPassive && !_isDashboardHidden() && (_periodStatsState.status === 'loading' || (includePending && _pendingState.status === 'loading'))) {
    _renderSummaryCards();
  }

  const requestPromise = (async () => {
    let parsedPeriod;
    let parsedPending = null;
    try {
      const res = await ApiClient.get(`/stats/dashboard-summary.php${qs}`, options);
      parsedPeriod = _parsePeriodStatsResponse(res);
      if (includePending) {
        parsedPending = _parsePendingAmountsResponse(res);
      }
    } catch (err) {
      const errMsg = err?.message || 'تعذر تحميل إحصائيات لوحة التحكم';
      parsedPeriod = { ok: false, message: errMsg };
      if (includePending) {
        parsedPending = { ok: false, message: err?.message || 'تعذر تحميل المبالغ المعلقة' };
      }
    }

    // Apply Period Cards update if not superseded by a newer filter change / refresh / user switch.
    if (seq === _periodStatsSeq) {
      if (parsedPeriod.ok) {
        _periodStatsState.status = 'ready';
        _periodStatsState.data = parsedPeriod.data;
        _periodStatsState.errorMessage = '';
        _periodStatsState.loadedKey = key;
      } else {
        _periodStatsState.status = 'error';
        _periodStatsState.data = null;
        _periodStatsState.errorMessage = parsedPeriod.message;
        _periodStatsState.loadedKey = null;
      }
    }

    // Apply Pending Amounts update independently if this request carried scope=all.
    if (includePending && pendingSeq === _pendingSeq && parsedPending) {
      if (parsedPending.ok) {
        _pendingState.status = 'ready';
        _pendingState.valueCents = parsedPending.valueCents;
        _pendingState.errorMessage = '';
      } else {
        _pendingState.status = 'error';
        _pendingState.valueCents = null;
        _pendingState.errorMessage = parsedPending.message;
      }
    }

    if ((seq === _periodStatsSeq || (includePending && pendingSeq === _pendingSeq)) && !_isDashboardHidden()) {
      _renderSummaryCards();
    }
  })();

  const wrapped = requestPromise.finally(() => {
    const isCurrentPeriodReq = _inFlightPeriodReq === req;
    const currentKey = _buildPeriodKey(STATE.from && STATE.to ? STATE.from : '', STATE.from && STATE.to ? STATE.to : '');
    const hidden = _isDashboardHidden();
    const shouldFollowUpPeriod = isCurrentPeriodReq
      && req.trailingPeriod
      && req.seq === _periodStatsSeq
      && !hidden
      && currentKey === req.key;
    const wantsTrailingPending = req.trailingPending
      || (req.trailingPeriod && req.trailingPeriodIncludePending);
    const followUpIncludePending = req.trailingPeriodIncludePending
      || (wantsTrailingPending && req.includePending);
    const shouldFollowUpPendingOnly = !shouldFollowUpPeriod
      && wantsTrailingPending
      && req.includePending
      && req.pendingSeq === _pendingSeq
      && !hidden;

    if (isCurrentPeriodReq) {
      _inFlightPeriodReq = null;
    }

    if (shouldFollowUpPeriod) {
      void _refreshPeriodCards({ passive: true, includePending: followUpIncludePending });
    } else if (shouldFollowUpPendingOnly) {
      void _refreshPendingCard({ passive: true });
    }
  });
  req.promise = wrapped;
  _inFlightPeriodReq = req;

  return wrapped;
}

/**
 * Refresh ONLY Card 5 (Pending Amounts) from GET /api/stats/dashboard-summary.php?scope=pending.
 * Coordinates with any in-flight `scope=all` request to prevent duplicate bursts
 * (e.g. when `treasury:changed` and `owners:changed` fire back-to-back).
 * Never reloads Cards 1–4 or Capital Treasury.
 */
async function _refreshPendingCard(options = {}) {
  const isPassive = options.passive === true;

  // Reuse an in-flight `scope=all` request covering pending amounts when priority permits.
  const activePeriodReq = _inFlightPeriodReq;
  if (
    !options.force &&
    activePeriodReq &&
    activePeriodReq.includePending &&
    (isPassive || !activePeriodReq.passive)
  ) {
    if (isPassive && !activePeriodReq.passive) {
      activePeriodReq.trailingPending = true;
    }
    return activePeriodReq.promise;
  }

  // Deduplicate concurrent `scope=pending` requests with the same priority rule.
  const activePendingReq = _inFlightPendingReq;
  if (
    !options.force &&
    activePendingReq &&
    (isPassive || !activePendingReq.passive)
  ) {
    if (isPassive && !activePendingReq.passive) {
      activePendingReq.trailingPending = true;
    }
    return activePendingReq.promise;
  }

  const seq = ++_pendingSeq;
  const req = {
    passive: isPassive,
    seq,
    promise: null,
    trailingPending: false,
  };

  if (!isPassive && _pendingState.status !== 'ready') {
    _pendingState.status = 'loading';
    _pendingState.errorMessage = '';
    if (!_isDashboardHidden()) {
      _renderSummaryCards();
    }
  }

  const requestPromise = (async () => {
    try {
      _currentUsername();
    } catch (err) {
      if (seq !== _pendingSeq) return;
      _pendingState.status = 'error';
      _pendingState.valueCents = null;
      _pendingState.errorMessage = err?.message || 'تعذر التحقق من الجلسة';
      if (!_isDashboardHidden()) {
        _renderSummaryCards();
      }
      return;
    }

    let parsed;
    try {
      const res = await ApiClient.get('/stats/dashboard-summary.php?scope=pending', options);
      parsed = _parsePendingAmountsResponse(res);
    } catch (err) {
      parsed = {
        ok: false,
        message: err?.message || 'تعذر تحميل المبالغ المعلقة',
      };
    }

    if (seq !== _pendingSeq) return;

    if (parsed.ok) {
      _pendingState.status = 'ready';
      _pendingState.valueCents = parsed.valueCents;
      _pendingState.errorMessage = '';
    } else {
      _pendingState.status = 'error';
      _pendingState.valueCents = null;
      _pendingState.errorMessage = parsed.message;
    }

    if (!_isDashboardHidden()) {
      _renderSummaryCards();
    }
  })();

  const wrapped = requestPromise.finally(() => {
    const isCurrentPendingReq = _inFlightPendingReq === req;
    const shouldFollowUp = req.trailingPending && req.seq === _pendingSeq && !_isDashboardHidden();
    if (isCurrentPendingReq) {
      _inFlightPendingReq = null;
    }

    if (shouldFollowUp) {
      void _refreshPendingCard({ passive: true });
    }
  });
  req.promise = wrapped;
  _inFlightPendingReq = req;

  return wrapped;
}

/**
 * Compute period-scoped net profit components:
 *   صافي الربح = مجموع قيمة خانة الصرف في النماذج المدخلة - المصروفات - المرتبات
 */
export function calculateDashboardNetProfit(activeReceipts, activeTreasury) {
  let totalSarfCents = 0;
  const seenReceipts = new Set();

  for (const r of (activeReceipts || [])) {
    if (!r || (r.deleted_at !== null && r.deleted_at !== undefined)) continue;
    if (r.id !== undefined && r.id !== null) {
      const rid = String(r.id);
      if (seenReceipts.has(rid)) continue;
      seenReceipts.add(rid);
    }
    const rows = Array.isArray(r.rows)
      ? r.rows
      : typeof r.rows === 'string'
        ? (() => { try { return JSON.parse(r.rows || '[]'); } catch { return []; } })()
        : [];
    for (const row of rows) {
      if (!row || row._type === 'separator' || row.type === 'separator' || row.row_type === 'separator') continue;
      totalSarfCents += Money.toCents(row.sarf || 0);
    }
  }

  let expensesCents = 0;
  let salariesCents = 0;
  const seenTreasury = new Set();

  for (const t of (activeTreasury || [])) {
    if (!t || dbBool(t.is_reversed) || (t.deleted_at !== null && t.deleted_at !== undefined)) continue;
    if (t.id !== undefined && t.id !== null) {
      const tid = String(t.id);
      if (seenTreasury.has(tid)) continue;
      seenTreasury.add(tid);
    }
    if (t.effect === TREASURY_EFFECT.EXPENSE) {
      expensesCents += Number(t.amount) || 0;
    } else if (t.effect === TREASURY_EFFECT.SALARY) {
      salariesCents += Number(t.amount) || 0;
    }
  }

  const totalExpenseCents = expensesCents + salariesCents;
  const netProfitCents = totalSarfCents - expensesCents - salariesCents;

  return {
    totalSarfCents,
    expensesCents,
    salariesCents,
    totalExpenseCents,
    netProfitCents,
    totalSarf: Money.toDecimal(totalSarfCents),
    expenses: Money.toDecimal(expensesCents),
    salaries: Money.toDecimal(salariesCents),
    totalExpensesAndSalaries: Money.toDecimal(totalExpenseCents),
    netProfit: Money.toDecimal(netProfitCents),
  };
}

/**
 * Calculate "المبالغ المعلقة":
 *   SUM(ABS(balance)) for all active customers (vehicle owners) where final current balance < 0.
 *   Independent of the dashboard's selected date filter.
 */
export async function calculatePendingCustomerBalances(_username, options = {}) {
  const allOwners = await ClientRepository.getAllOwners(options);
  const seenCustomerIds = new Set();
  const uniqueCustomers = [];

  for (const owner of (allOwners || [])) {
    if (!owner || (owner.deleted_at !== null && owner.deleted_at !== undefined)) continue;
    if (owner.client_type === 'office') continue;
    if (!String(owner.name || '').trim()) continue;
    const ownerId = String(owner.id ?? '').trim();
    if (!ownerId || seenCustomerIds.has(ownerId)) continue;
    seenCustomerIds.add(ownerId);
    uniqueCustomers.push({ id: ownerId, rawBalance: owner.balance });
  }

  const balances = await Promise.all(
    uniqueCustomers.map(async (cust) => {
      const snap = await FinancialService.getClientBalance(cust.id, 'owner', null, options);
      const finalBalance = (snap && (snap.entry_count > 0 || snap.balance !== 0))
        ? Number(snap.balance) || 0
        : (cust.rawBalance !== undefined && cust.rawBalance !== null
            ? Number(cust.rawBalance) || 0
            : Number(snap?.balance) || 0);
      return finalBalance;
    })
  );

  let totalPendingCents = 0;
  for (const balance of balances) {
    const balanceCents = Money.toCents(balance);
    if (balanceCents < 0) {
      totalPendingCents += Math.abs(balanceCents);
    }
  }

  return Money.toDecimal(totalPendingCents);
}

function _renderSummaryCards() {
  const container = document.getElementById('dashboardStatsGrid');
  if (!container) return;

  const cardHtml = (title, valueHtml, description, gradientClass) => `
    <div class="dashboard-stat-card ${gradientClass}">
      <div>
        <p class="dashboard-stat-title">${_esc(title)}</p>
        <p class="dashboard-stat-value">${valueHtml}</p>
      </div>
      <p class="dashboard-stat-desc">${_esc(description)}</p>
    </div>`;

  const amountHtml = (formatted) => `${formatted} <span>ج.م</span>`;

  const pStatus = _periodStatsState.status;
  const pData = _periodStatsState.data;
  const pReady = pStatus === 'ready' && pData !== null;
  const pError = pStatus === 'error';
  const pErrDesc = _periodStatsState.errorMessage || 'تعذر تحميل البيانات';

  const card1Value = pReady ? amountHtml(Money.fmtCents(pData.cardPayoutsCents)) : (pError ? '—' : '...');
  const card1Desc = pReady ? 'صافي الصرف في الفترة المحددة' : (pError ? pErrDesc : 'جاري تحميل البيانات...');

  const card2Value = pReady ? amountHtml(Money.fmtCents(pData.expensesAndSalariesCents)) : (pError ? '—' : '...');
  const card2Desc = pReady ? 'المصاريف التشغيلية والمرتبات المباشرة' : (pError ? pErrDesc : 'جاري تحميل البيانات...');

  const card3Value = pReady ? amountHtml(Money.fmtCents(pData.officeCollectionsCents)) : (pError ? '—' : '...');
  const card3Desc = pReady ? 'مجموع مستحقات الحمولة من المكاتب ماليًا' : (pError ? pErrDesc : 'جاري تحميل البيانات...');

  const card4Value = pReady ? amountHtml(Money.fmtCents(pData.netProfitCents)) : (pError ? '—' : '...');
  const card4Desc = pReady
    ? 'المعادلة: المحصل من المكاتب - (صرف الكارتات + المصروفات والمرتبات)'
    : (pError ? pErrDesc : 'جاري تحميل البيانات...');
  const card4Class = pReady
    ? (pData.netProfitCents >= 0 ? 'dashboard-stat-emerald' : 'dashboard-stat-rose')
    : (pError ? 'dashboard-stat-rose' : 'dashboard-stat-emerald');

  const pendReady = _pendingState.status === 'ready'
    && _pendingState.valueCents !== null
    && Number.isSafeInteger(_pendingState.valueCents);
  const pendError = _pendingState.status === 'error';
  const card5Value = pendReady ? amountHtml(Money.fmtCents(_pendingState.valueCents)) : (pendError ? '—' : '...');
  const card5Desc = pendReady
    ? 'إجمالي الأرصدة السالبة المستحقة على العملاء'
    : (pendError ? (_pendingState.errorMessage || 'تعذر تحميل المبالغ المعلقة') : 'جاري تحميل البيانات...');

  container.innerHTML = `
    ${cardHtml('إجمالي صرف الكارتات', card1Value, card1Desc, 'dashboard-stat-indigo')}
    ${cardHtml('المصروفات والمرتبات', card2Value, card2Desc, 'dashboard-stat-rose')}
    ${cardHtml('إجمالي المحصل من المكاتب', card3Value, card3Desc, 'dashboard-stat-sky')}
    ${cardHtml('صافي الربح', card4Value, card4Desc, card4Class)}
    ${cardHtml('المبالغ المعلقة', card5Value, card5Desc, 'dashboard-stat-teal')}
  `;
}

function _parseCapitalBalanceCents(meta) {
  if (!meta || typeof meta !== 'object' || !Object.prototype.hasOwnProperty.call(meta, 'balance_cents')) {
    return { present: false, valid: false, value: null };
  }
  const raw = meta.balance_cents;
  if (typeof raw !== 'number' || !Number.isSafeInteger(raw)) {
    return { present: true, valid: false, value: null };
  }
  return { present: true, valid: true, value: raw };
}

function _renderCapitalSectionDOM() {
  const tableBody = document.getElementById('capitalTableBody');
  const balanceValEl = document.getElementById('capitalBalanceVal');
  const searchInput = document.getElementById('capitalSearchInput');
  const infoEl = document.getElementById('capitalPaginationInfo');
  const loadMoreBtn = document.getElementById('btnLoadMoreCapital');
  const loadMoreMsgEl = document.getElementById('capitalLoadMoreMsg');

  if (searchInput && searchInput.value !== _capitalState.draftSearch) {
    searchInput.value = _capitalState.draftSearch;
  }

  if (balanceValEl) {
    if (_capitalState.balanceCents !== null && Number.isSafeInteger(_capitalState.balanceCents)) {
      balanceValEl.textContent = `${Money.fmtCents(_capitalState.balanceCents)} جنيه`;
    } else if (_capitalState.loading && !_capitalState.initialized) {
      balanceValEl.textContent = '...';
    } else {
      balanceValEl.textContent = '—';
    }
  }

  if (loadMoreMsgEl) {
    if (_capitalState.loadMoreError) {
      loadMoreMsgEl.textContent = _capitalState.loadMoreError;
      loadMoreMsgEl.classList.remove('hidden');
    } else {
      loadMoreMsgEl.textContent = '';
      loadMoreMsgEl.classList.add('hidden');
    }
  }

  if (loadMoreBtn) {
    if (_capitalState.initialized && _capitalState.hasMore && !_capitalState.errorMessage) {
      loadMoreBtn.classList.remove('hidden');
      loadMoreBtn.disabled = _capitalState.loadingMore || _capitalState.loading;
      loadMoreBtn.textContent = _capitalState.loadingMore
        ? 'جاري التحميل...'
        : `تحميل المزيد (${CAPITAL_PAGE_SIZE})`;
    } else {
      loadMoreBtn.classList.add('hidden');
      loadMoreBtn.disabled = false;
      loadMoreBtn.textContent = `تحميل المزيد (${CAPITAL_PAGE_SIZE})`;
    }
  }

  if (infoEl) {
    if (!_capitalState.initialized && _capitalState.loading) {
      infoEl.textContent = 'جاري تحميل حركات الخزنة الرئيسية...';
    } else if (_capitalState.errorMessage) {
      infoEl.textContent = '';
    } else if (_capitalState.initialized) {
      const count = _capitalState.items.length;
      const suffix = _capitalState.hasMore
        ? ' — توجد حركات أخرى'
        : (count > 0 ? ' — لا توجد حركات أخرى' : '');
      const searchNote = _capitalState.appliedSearch
        ? ` (بحث: ${_capitalState.appliedSearch})`
        : '';
      infoEl.textContent = `تم عرض ${count} حركة${suffix}${searchNote}`;
    } else {
      infoEl.textContent = '';
    }
  }

  if (!tableBody) return;

  if (_capitalState.loading && _capitalState.items.length === 0) {
    tableBody.innerHTML = `<tr><td colspan="6" class="text-center text-gray-400 p-6 font-bold" style="background:#f9fafb;">جاري تحميل البيانات...</td></tr>`;
    return;
  }

  if (_capitalState.errorMessage) {
    const msg = _esc(_capitalState.errorMessage);
    tableBody.innerHTML = `<tr><td colspan="6" class="text-center text-danger p-6 font-bold" style="background:#fef2f2;">${msg}</td></tr>`;
    return;
  }

  if (!_capitalState.initialized) {
    tableBody.innerHTML = '';
    return;
  }

  if (_capitalState.items.length === 0) {
    tableBody.innerHTML = `<tr><td colspan="6" class="text-center text-gray-400 p-6 font-bold" style="background:#f9fafb;">لا توجد حركات مطابقة في سجل الخزنة الرئيسية</td></tr>`;
    return;
  }

  // Render strictly in deterministic server order (created_at DESC, id DESC)
  tableBody.innerHTML = _capitalState.items.map(t => {
    if (!t) return '';
    const isDeposit = t.type === TREASURY_ENTRY_TYPE.DEPOSIT;
    const amountFormatted = Money.fmt(Money.toDecimal(t.amount));
    const typeLabel = isDeposit ? 'إيداع' : 'سحب';
    const labelClass = isDeposit ? 'dashboard-deposit-label' : 'dashboard-withdraw-label';

    return `
      <tr>
        <td>${_esc(t.date)}</td>
        <td style="text-align:center;"><span class="${labelClass}">${_esc(typeLabel)}</span></td>
        <td class="font-bold ${isDeposit ? 'text-success' : 'text-danger'}" style="direction:ltr;unicode-bidi:embed;text-align:right;">${isDeposit ? '+' : '-'}${_esc(amountFormatted)}</td>
        <td style="color:#4b5563; max-width:250px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="${_esc(t.note)}">${_esc(t.note)}</td>
        <td style="text-align:center; color:#6b7280;">${_esc(t.created_by)}</td>
        <td style="text-align:center;" class="no-print">
          <button type="button" data-action="delete-capital" data-id="${_esc(t.id)}" style="background:none;border:none;cursor:pointer;font-size:0.875rem;" title="حذف الحركة">
            🗑️
          </button>
        </td>
      </tr>
    `;
  }).join('');
}

async function _loadCapitalPage({ reset = true, includeBalance = true, passive = false } = {}) {
  if (!reset) {
    if (
      _capitalState.loading ||
      _capitalState.loadingMore ||
      !_capitalState.hasMore ||
      !_capitalState.nextCursor
    ) {
      return;
    }
  } else if (passive && _capitalState.loading && !_capitalInFlightPassive) {
    // Passive sync poll arrived while a non-passive capital reset is already in flight:
    // queue ONE trailing passive refresh instead of cancelling or missing a concurrent commit.
    _capitalTrailingRefresh = true;
    return;
  }

  const seq = ++_capitalSeq;
  const search = _capitalState.appliedSearch;
  const reqIncludeBalance = reset ? (includeBalance || _capitalState.balanceCents === null) : (_capitalState.balanceCents === null);
  const cursor = reset ? null : _capitalState.nextCursor;
  const requestOptions = passive ? { passive: true } : {};

  if (reset) {
    _capitalState.loading = true;
    _capitalState.loadingMore = false;
    _capitalState.errorMessage = '';
    _capitalState.loadMoreError = '';
    _capitalInFlightPassive = passive;
  } else {
    _capitalState.loadingMore = true;
    _capitalState.loadMoreError = '';
  }

  if (!passive && !_isDashboardHidden() && !STATE.capitalCollapsed) {
    _renderCapitalSectionDOM();
  }

  // Validate session before issuing API request
  try {
    _currentUsername();
  } catch (err) {
    if (seq !== _capitalSeq) return;
    _capitalState.loading = false;
    _capitalState.loadingMore = false;
    _capitalInFlightPassive = false;
    _capitalTrailingRefresh = false;
    if (reset) {
      _capitalState.balanceCents = null;
      _capitalState.errorMessage = err?.message || 'تعذر التحقق من الجلسة';
    } else {
      _capitalState.loadMoreError = err?.message || 'تعذر التحقق من الجلسة';
    }
    if (!_isDashboardHidden() && !STATE.capitalCollapsed) {
      _renderCapitalSectionDOM();
    }
    return;
  }

  let result;
  try {
    result = await DashboardRepository.getCapitalPage(
      {
        limit: CAPITAL_PAGE_SIZE,
        cursor,
        search,
        includeBalance: reqIncludeBalance,
      },
      requestOptions
    );
  } catch (err) {
    if (seq !== _capitalSeq) return;
    const shouldFollowUp = reset && _capitalTrailingRefresh && !_isDashboardHidden() && !STATE.capitalCollapsed;
    _capitalState.loading = false;
    _capitalState.loadingMore = false;
    _capitalInFlightPassive = false;
    _capitalTrailingRefresh = false;
    if (reset) {
      if (reqIncludeBalance) {
        _capitalState.balanceCents = null;
      }
      _capitalState.errorMessage = err?.message || 'تعذر تحميل حركات الخزنة الرئيسية';
    } else {
      _capitalState.loadMoreError = err?.message || 'تعذر تحميل المزيد من الحركات';
    }
    if (!_isDashboardHidden() && !STATE.capitalCollapsed) {
      _renderCapitalSectionDOM();
    }
    if (shouldFollowUp) {
      void _loadCapitalPage({ reset: true, includeBalance: true, passive: true });
    }
    return;
  }

  // Drop stale responses superseded by search, clear, refresh, or user switch
  if (seq !== _capitalSeq) return;

  const { items, meta } = result;
  const bal = _parseCapitalBalanceCents(meta);
  if (bal.present) {
    if (bal.valid) {
      _capitalState.balanceCents = bal.value;
    } else if (reset) {
      _capitalState.balanceCents = null;
    }
  } else if (reset && reqIncludeBalance) {
    _capitalState.balanceCents = null;
  }

  if (reset) {
    _capitalState.items = items;
    _capitalState.initialized = true;
    _capitalState.errorMessage = '';
    _capitalState.loadMoreError = '';
    _capitalState.needsRefresh = false;
  } else {
    const existingIds = new Set(
      _capitalState.items
        .filter(row => row && row.id !== undefined && row.id !== null)
        .map(row => String(row.id))
    );
    const deduped = items.filter(row => {
      if (!row) return false;
      if (row.id === undefined || row.id === null) return true;
      const key = String(row.id);
      if (existingIds.has(key)) return false;
      existingIds.add(key);
      return true;
    });
    _capitalState.items = _capitalState.items.concat(deduped);
    _capitalState.loadMoreError = '';
  }

  const nextCursor = (meta.next_cursor && typeof meta.next_cursor === 'object' && meta.next_cursor.created_at && meta.next_cursor.id !== undefined && meta.next_cursor.id !== null)
    ? { created_at: String(meta.next_cursor.created_at), id: meta.next_cursor.id }
    : null;
  _capitalState.hasMore = meta.has_more === true && nextCursor !== null;
  _capitalState.nextCursor = _capitalState.hasMore ? nextCursor : null;

  const shouldFollowUp = reset && _capitalTrailingRefresh && !_isDashboardHidden() && !STATE.capitalCollapsed;
  _capitalState.loading = false;
  _capitalState.loadingMore = false;
  _capitalInFlightPassive = false;
  _capitalTrailingRefresh = false;

  if (!_isDashboardHidden() && !STATE.capitalCollapsed) {
    _renderCapitalSectionDOM();
  }
  if (shouldFollowUp) {
    void _loadCapitalPage({ reset: true, includeBalance: true, passive: true });
  }
}

// ─── PRINT HANDLER ───────────────────────────────────────────────────────────

async function _printCapitalTreasury() {
  if (_isPrintingCapital) return;
  _isPrintingCapital = true;
  const printSeq = ++_printCapitalSeq;
  let printUsername = null;

  const printBtn = document.getElementById('btnPrintCapital');
  const origText = printBtn ? printBtn.textContent : '';
  if (printBtn) {
    printBtn.disabled = true;
    printBtn.textContent = 'جاري تجهيز الطباعة...';
  }

  const _isStalePrint = () => {
    if (printSeq !== _printCapitalSeq) return true;
    if (printUsername === null) return false;
    if (_activeUsername !== printUsername) return true;
    try {
      return _currentUsername() !== printUsername;
    } catch {
      return true;
    }
  };

  try {
    printUsername = _currentUsername();
    const appliedSearch = _capitalState.appliedSearch || '';
    const rows = await DashboardRepository.getCapitalPrintTransactions({ search: appliedSearch });

    if (_isStalePrint()) return;

    if (!rows || rows.length === 0) {
      alert('لا توجد حركات للطباعة في سجل الخزنة الرئيسية');
      return;
    }

    let tableRows = '';
    let totalInCents = 0;
    let totalOutCents = 0;

    for (const t of rows) {
      if (!t) continue;
      const isDeposit = t.type === TREASURY_ENTRY_TYPE.DEPOSIT;
      const rawAmount = t.amount;
      let rawCents;
      if (typeof rawAmount === 'number') {
        if (!Number.isSafeInteger(rawAmount)) {
          throw new Error('❌ بيانات الطباعة غير صالحة: مبلغ غير صحيح أو غير آمن');
        }
        rawCents = rawAmount;
      } else if (typeof rawAmount === 'string') {
        const trimmedAmount = rawAmount.trim();
        if (!/^-?\d+$/.test(trimmedAmount)) {
          throw new Error('❌ بيانات الطباعة غير صالحة: مبلغ غير صحيح');
        }
        rawCents = Number(trimmedAmount);
        if (!Number.isSafeInteger(rawCents)) {
          throw new Error('❌ بيانات الطباعة غير صالحة: مبلغ غير آمن');
        }
      } else {
        throw new Error('❌ بيانات الطباعة غير صالحة: مبلغ مفقود أو غير صحيح');
      }

      if (isDeposit) {
        totalInCents += rawCents;
        if (!Number.isSafeInteger(totalInCents)) {
          throw new Error('❌ إجمالي الإيداعات يتجاوز النطاق الرقمي الآمن');
        }
      } else {
        totalOutCents += rawCents;
        if (!Number.isSafeInteger(totalOutCents)) {
          throw new Error('❌ إجمالي السحوبات يتجاوز النطاق الرقمي الآمن');
        }
      }

      const amountStr = `${isDeposit ? '+' : '-'}${Money.fmtCents(rawCents)}`;
      const typeLabel = isDeposit ? 'إيداع' : 'سحب';

      tableRows += `
        <tr>
          <td style="padding:6px;border:1px solid #000;text-align:center;">${_esc(t.date)}</td>
          <td style="padding:6px;border:1px solid #000;text-align:center;">${_esc(typeLabel)}</td>
          <td style="padding:6px;border:1px solid #000;text-align:center;font-weight:700;">${_esc(amountStr)}</td>
          <td style="padding:6px;border:1px solid #000;text-align:right;">${_esc(t.note)}</td>
          <td style="padding:6px;border:1px solid #000;text-align:center;">${_esc(t.created_by)}</td>
        </tr>`;
    }

    const netCents = totalInCents - totalOutCents;
    if (!Number.isSafeInteger(netCents)) {
      throw new Error('❌ صافي الرصيد يتجاوز النطاق الرقمي الآمن');
    }

    if (_isStalePrint()) return;

    const now = new Date();
    const dateStr = now.toLocaleDateString('ar-EG', { dateStyle: 'full' });
    const timeStr = now.toLocaleTimeString('ar-EG', { timeStyle: 'short' });
    const searchBanner = appliedSearch
      ? `<p style="margin:4px 0 0;color:#374151;font-size:9pt;">تصفية البحث المطبقة: ${_esc(appliedSearch)}</p>`
      : '';

    const body = `
      <div style="text-align:center;margin-bottom:16px;border-bottom:2px solid #1e3a8a;padding-bottom:10px;">
        <h2 style="margin:0;color:#1e3a8a;font-size:16pt;">كشف حساب الخزنة الرئيسية (رأس المال الخاص)</h2>
        <p style="margin:4px 0 0;color:#6b7280;font-size:9pt;">تاريخ الطباعة: ${_esc(dateStr)} — ${_esc(timeStr)}</p>
        ${searchBanner}
      </div>
      <div style="display:flex;gap:12px;margin-bottom:14px;direction:rtl;">
        <div style="flex:1;border:1px solid #cbd5e1;border-radius:6px;padding:8px;text-align:center;">
          <div style="font-size:8pt;color:#6b7280;">إجمالي الإيداعات</div>
          <div style="font-size:13pt;font-weight:800;color:#059669;">+${_esc(Money.fmtCents(totalInCents))} ج.م</div>
        </div>
        <div style="flex:1;border:1px solid #cbd5e1;border-radius:6px;padding:8px;text-align:center;">
          <div style="font-size:8pt;color:#6b7280;">إجمالي السحوبات</div>
          <div style="font-size:13pt;font-weight:800;color:#dc2626;">-${_esc(Money.fmtCents(totalOutCents))} ج.م</div>
        </div>
        <div style="flex:1;border:1px solid #cbd5e1;border-radius:6px;padding:8px;text-align:center;background-color:#f1f5f9;">
          <div style="font-size:8pt;color:#6b7280;">صافي الرصيد الحالي</div>
          <div style="font-size:13pt;font-weight:800;color:#1e3a8a;">${_esc(Money.fmtCents(netCents))} ج.م</div>
        </div>
      </div>
      <table style="width:100%;border-collapse:collapse;direction:rtl;text-align:right;">
        <thead>
          <tr>
            <th style="background:#1e3a8a;color:#fff;padding:8px;border:1px solid #000;font-size:9pt;text-align:center;">التاريخ</th>
            <th style="background:#1e3a8a;color:#fff;padding:8px;border:1px solid #000;font-size:9pt;text-align:center;">النوع</th>
            <th style="background:#1e3a8a;color:#fff;padding:8px;border:1px solid #000;font-size:9pt;text-align:center;">المبلغ</th>
            <th style="background:#1e3a8a;color:#fff;padding:8px;border:1px solid #000;font-size:9pt;text-align:right;">الملاحظات / البيان</th>
            <th style="background:#1e3a8a;color:#fff;padding:8px;border:1px solid #000;font-size:9pt;text-align:center;">المسؤول</th>
          </tr>
        </thead>
        <tbody>${tableRows}</tbody>
      </table>`;

    printHTML(buildPrintDocument({
      title: 'طباعة كشف الخزنة الرئيسية',
      body,
      orientation: 'portrait',
    }), { id: 'capital-print-iframe' });
  } catch (err) {
    if (_isStalePrint()) return;
    alert(err?.message || '❌ تعذر تحميل حركات الخزنة الرئيسية للطباعة');
  } finally {
    if (printSeq === _printCapitalSeq) {
      _isPrintingCapital = false;
      if (printBtn) {
        printBtn.disabled = false;
        printBtn.textContent = origText;
      }
    }
  }
}

// ─── CAPITAL TREASURY MODAL OPERATIONS ────────────────────────────────────────

let _modalTransactionType = TREASURY_ENTRY_TYPE.DEPOSIT; // 'deposit' or 'withdraw'

function _openCapitalModal(type) {
  _modalTransactionType = type;
  const modal = document.getElementById('dashCapitalModal');
  const title = document.getElementById('dashModalTitle');
  const amount = document.getElementById('dashModalAmount');
  const date = document.getElementById('dashModalDate');
  const note = document.getElementById('dashModalNote');
  const msg = document.getElementById('dashModalMsg');

  if (title) title.textContent = type === TREASURY_ENTRY_TYPE.DEPOSIT ? '➕ إيداع رأس مال في الخزنة الرئيسية' : '➖ سحب رأس مال من الخزنة الرئيسية';
  if (amount) amount.value = '';
  if (date) date.value = _todayISO();
  if (note) note.value = '';
  if (msg) { msg.textContent = ''; msg.classList.add('hidden'); }

  modal?.classList.remove('hidden');
}

function _closeCapitalModal() {
  document.getElementById('dashCapitalModal')?.classList.add('hidden');
}

async function _saveCapitalTransactionFromModal() {
  if (_isSavingCapital) return;

  const btn = document.getElementById('btnDashModalSave');
  const amountEl = document.getElementById('dashModalAmount');
  const dateEl = document.getElementById('dashModalDate');
  const noteEl = document.getElementById('dashModalNote');
  const msgEl = document.getElementById('dashModalMsg');

  const amount = parseFloat(amountEl?.value) || 0;
  const date = dateEl?.value || '';
  const note = noteEl?.value || '';

  if (msgEl) { msgEl.textContent = ''; msgEl.classList.add('hidden'); }

  if (amount <= 0) {
    if (msgEl) { msgEl.textContent = '❌ الرجاء إدخال مبلغ صحيح أكبر من صفر'; msgEl.classList.remove('hidden'); }
    return;
  }
  if (!date) {
    if (msgEl) { msgEl.textContent = '❌ الرجاء اختيار التاريخ'; msgEl.classList.remove('hidden'); }
    return;
  }

  _isSavingCapital = true;
  let originalBtnText = '';
  if (btn) {
    btn.disabled = true;
    originalBtnText = btn.textContent;
    btn.textContent = 'جاري الحفظ...';
  }

  try {
    const username = _currentUsername();
    await _addCapitalTransaction(username, _modalTransactionType, amount, note, date);
    _closeCapitalModal();
  } catch (err) {
    if (msgEl) { msgEl.textContent = err.message || '❌ حدث خطأ غير متوقع'; msgEl.classList.remove('hidden'); }
  } finally {
    _isSavingCapital = false;
    if (btn) {
      btn.disabled = false;
      btn.textContent = originalBtnText;
    }
  }
}

// ─── SYNC NAVIGATION ACTIVE TABS ─────────────────────────────────────────────

function _syncQuickRangeButtons() {
  const btnDay = document.getElementById('btnRangeDay');
  const btnWeek = document.getElementById('btnRangeWeek');
  const btnMonth = document.getElementById('btnRangeMonth');
  const btnAll = document.getElementById('btnRangeAll');

  const removeAllActive = () => {
    [btnDay, btnWeek, btnMonth, btnAll].forEach(btn => {
      if (btn) btn.classList.remove('active');
    });
  };

  removeAllActive();

  if (STATE.quickRange === 'day' && btnDay) btnDay.classList.add('active');
  else if (STATE.quickRange === 'week' && btnWeek) btnWeek.classList.add('active');
  else if (STATE.quickRange === 'month' && btnMonth) btnMonth.classList.add('active');
  else if (STATE.quickRange === '' && btnAll) btnAll.classList.add('active');

  const dashFrom = document.getElementById('dashFromDate');
  const dashTo = document.getElementById('dashToDate');
  if (dashFrom) dashFrom.value = STATE.from || '';
  if (dashTo) dashTo.value = STATE.to || '';
}

// ─── DOM EVENT BINDING ───────────────────────────────────────────────────────

let _bound = false;

function _attachListeners() {
  if (_bound) return;
  _bound = true;

  document.addEventListener('click', async (e) => {
    // Scope all delegated click listeners strictly inside #dashboardPage or modal overlay
    const insideDashboard = e.target.closest('#dashboardPage') || e.target.closest('#dashCapitalModal');
    if (!insideDashboard) return;

    const id = e.target.id;
    const action = e.target.dataset.action;

    // Quick range filters (affect only the 3 API cards + Net Profit)
    const quickMap = {
      btnRangeDay: 'day',
      btnRangeWeek: 'week',
      btnRangeMonth: 'month',
      btnRangeAll: '',
    };
    if (Object.prototype.hasOwnProperty.call(quickMap, id)) {
      const nextRange = quickMap[id];
      const { from: nextFrom, to: nextTo } = _computeQuickFilterRange(nextRange);
      _setFilterMessage('');
      if (
        STATE.quickRange === nextRange &&
        STATE.from === nextFrom &&
        STATE.to === nextTo &&
        _periodStatsState.status === 'ready' &&
        _periodStatsState.loadedKey === _buildPeriodKey(nextFrom, nextTo)
      ) {
        _syncQuickRangeButtons();
        return;
      }
      STATE.quickRange = nextRange;
      STATE.from = nextFrom;
      STATE.to = nextTo;
      _syncQuickRangeButtons();
      await _refreshPeriodCards();
      return;
    }

    // Apply manual range filter (strict validation before mutating STATE or fetching)
    if (id === 'btnApplyManualDate') {
      const rawFrom = document.getElementById('dashFromDate')?.value || '';
      const rawTo = document.getElementById('dashToDate')?.value || '';
      const check = _validateManualDateRange(rawFrom, rawTo);
      if (!check.valid) {
        _setFilterMessage(check.message);
        return;
      }
      _setFilterMessage('');
      STATE.from = check.from;
      STATE.to = check.to;
      STATE.quickRange = 'manual';
      _syncQuickRangeButtons();
      await _refreshPeriodCards();
      return;
    }

    // Collapsible capital header (lazy-loads on first expansion or when refresh is pending)
    const capitalHeader = e.target.closest('#capitalHeader');
    if (capitalHeader) {
      STATE.capitalCollapsed = !STATE.capitalCollapsed;
      const content = document.getElementById('capitalContent');
      const arrow = document.getElementById('svgCollapseArrow');
      if (content) content.classList.toggle('hidden', STATE.capitalCollapsed);
      if (arrow) {
        arrow.style.transform = STATE.capitalCollapsed ? 'rotate(180deg)' : 'rotate(0deg)';
      }
      if (!STATE.capitalCollapsed) {
        if (!_capitalState.initialized || _capitalState.needsRefresh) {
          await _loadCapitalPage({ reset: true, includeBalance: true });
        } else {
          _renderCapitalSectionDOM();
        }
      }
      return;
    }

    // Capital explicit search button
    if (id === 'btnCapitalSearch') {
      const searchInput = document.getElementById('capitalSearchInput');
      if (searchInput) {
        _capitalState.draftSearch = searchInput.value || '';
      }
      const nextSearch = (_capitalState.draftSearch || '').trim();
      if (
        _capitalState.initialized &&
        !_capitalState.needsRefresh &&
        !_capitalState.errorMessage &&
        nextSearch === _capitalState.appliedSearch
      ) {
        return;
      }
      _capitalState.appliedSearch = nextSearch;
      await _loadCapitalPage({ reset: true, includeBalance: _capitalState.balanceCents === null });
      return;
    }

    // Capital clear search button
    if (id === 'btnCapitalClearSearch') {
      const searchInput = document.getElementById('capitalSearchInput');
      if (searchInput) searchInput.value = '';
      _capitalState.draftSearch = '';
      if (
        _capitalState.initialized &&
        !_capitalState.needsRefresh &&
        !_capitalState.errorMessage &&
        _capitalState.appliedSearch === ''
      ) {
        return;
      }
      _capitalState.appliedSearch = '';
      await _loadCapitalPage({ reset: true, includeBalance: _capitalState.balanceCents === null });
      return;
    }

    // Capital progressive load more button
    if (id === 'btnLoadMoreCapital') {
      await _loadCapitalPage({ reset: false, includeBalance: false });
      return;
    }

    // Capital deposits / withdrawals
    if (id === 'btnCapitalDeposit') {
      _openCapitalModal(TREASURY_ENTRY_TYPE.DEPOSIT);
      return;
    }
    if (id === 'btnCapitalWithdraw') {
      _openCapitalModal(TREASURY_ENTRY_TYPE.WITHDRAW);
      return;
    }
    if (e.target.closest('#btnDashModalClose')) {
      _closeCapitalModal();
      return;
    }
    if (e.target.closest('#btnDashModalSave')) {
      await _saveCapitalTransactionFromModal();
      return;
    }

    // Delete capital entry (with explicit error handling and double-click guard)
    if (action === 'delete-capital') {
      if (!confirm('هل تريد حذف هذه الحركة من سجل الخزنة الرئيسية؟')) return;
      const entryId = e.target.dataset.id;
      if (!entryId) return;
      const btn = e.target;
      if (btn.disabled) return;
      btn.disabled = true;
      try {
        await _deleteCapitalTransaction(_currentUsername(), entryId);
      } catch (err) {
        alert(err?.message || '❌ تعذر حذف الحركة من سجل الخزنة الرئيسية');
      } finally {
        btn.disabled = false;
      }
      return;
    }

    // Print capital treasury (fetches all matching records from server)
    if (id === 'btnPrintCapital') {
      await _printCapitalTreasury();
      return;
    }
  });

  // Search input typing — updates draft state ONLY, sends NO network request
  document.addEventListener('input', (e) => {
    const dashboardRoot = e.target.closest('#dashboardPage') || e.target.closest('#dashCapitalModal');
    if (!dashboardRoot) return;

    if (e.target.id === 'capitalSearchInput') {
      _capitalState.draftSearch = e.target.value || '';
    }
  });

  // External sync events - independent refresh per domain, guarded by visibility
  const _syncOptions = (event) => (event?.detail?.passive === true ? { passive: true } : {});

  const refreshCapitalIfVisible = async (event = null) => {
    if (_isDashboardHidden() || STATE.capitalCollapsed) {
      if (_capitalState.initialized) {
        _capitalState.needsRefresh = true;
      }
      return;
    }
    const passive = event?.detail?.passive === true;
    await _loadCapitalPage({ reset: true, includeBalance: true, passive });
  };

  const refreshPendingIfVisible = async (event = null) => {
    if (!_isDashboardHidden()) {
      await _refreshPendingCard(_syncOptions(event));
    }
  };

  const refreshFinancialIfVisible = async (event = null) => {
    if (!_isDashboardHidden()) {
      const options = _syncOptions(event);
      await _refreshPeriodCards({ ...options, includePending: true });
    }
  };

  window.addEventListener('capital:changed', refreshCapitalIfVisible);
  window.addEventListener(DOMAIN_EVENT.OWNERS_CHANGED, refreshPendingIfVisible);
  window.addEventListener(DOMAIN_EVENT.RECEIPTS_CHANGED, refreshFinancialIfVisible);
  window.addEventListener(DOMAIN_EVENT.TREASURY_CHANGED, refreshFinancialIfVisible);
}

// ─── INITIALIZATION ───────────────────────────────────────────────────────────

export async function initDashboardPage() {
  const session = AuthModule.getSession();
  if (!session?.username) {
    return;
  }

  if (_activeUsername !== session.username) {
    _resetSectionStates();
    _activeUsername = session.username;
  }

  _injectIsolatedStyles();
  _renderShell();
  _attachListeners();
  _syncQuickRangeButtons();
  _renderSummaryCards();

  const tasks = [
    _refreshPeriodCards({ includePending: true }),
  ];

  // Lazy-load Capital Treasury: never request the transaction list while collapsed.
  if (!STATE.capitalCollapsed) {
    if (!_capitalState.initialized || _capitalState.needsRefresh) {
      tasks.push(_loadCapitalPage({ reset: true, includeBalance: true }));
    } else {
      _renderCapitalSectionDOM();
    }
  } else {
    _renderCapitalSectionDOM();
  }

  await Promise.all(tasks);
}
