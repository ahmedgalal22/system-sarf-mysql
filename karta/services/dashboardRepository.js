import { DBProvider } from './dbProvider.js';
import { ApiClient } from './apiClient.js';

export const DashboardRepository = {
  async getCapitalTransactions(username, options = {}) {
    const all = await DBProvider.getAll('mainCapitalTreasury', { username }, options);
    return all.filter(t => t && t.deleted_at === null);
  },
  async getCapitalPage({ limit = 100, cursor = null, search = '', includeBalance = false } = {}, options = {}) {
    const params = new URLSearchParams();
    params.set('limit', String(limit));
    if (includeBalance) {
      params.set('include_balance', '1');
    }
    if (typeof search === 'string' && search.trim() !== '') {
      params.set('search', search.trim());
    }
    if (cursor && cursor.created_at && cursor.id !== undefined && cursor.id !== null) {
      params.set('before_created_at', String(cursor.created_at));
      params.set('before_id', String(cursor.id));
    }
    const res = await ApiClient.get(`/entities/capital/list.php?${params.toString()}`, options);
    if (!res || !res.success) {
      throw new Error(res?.message || 'تعذر تحميل حركات الخزنة الرئيسية');
    }
    if (!Array.isArray(res.data)) {
      throw new Error('استجابة حركات الخزنة الرئيسية غير صالحة');
    }
    const items = res.data.filter(t => t && (t.deleted_at === null || t.deleted_at === undefined));
    const meta = (res.meta && typeof res.meta === 'object') ? res.meta : {};
    return { items, meta };
  },
  async getCapitalPrintTransactions({ search = '' } = {}, options = {}) {
    const params = new URLSearchParams();
    params.set('mode', 'print');
    if (typeof search === 'string' && search.trim() !== '') {
      params.set('search', search.trim());
    }
    const res = await ApiClient.get(`/entities/capital/list.php?${params.toString()}`, options);
    if (!res || !res.success) {
      throw new Error(res?.message || 'تعذر تحميل حركات الخزنة الرئيسية للطباعة');
    }
    if (!Array.isArray(res.data)) {
      throw new Error('استجابة الطباعة غير صالحة');
    }
    return res.data.filter(t => t && (t.deleted_at === null || t.deleted_at === undefined));
  },
  async saveTransaction(payload, meta) {
    return DBProvider.save('mainCapitalTreasury', payload, meta);
  },
  async deleteTransaction(id, meta) {
    return DBProvider.delete('mainCapitalTreasury', id, meta);
  }
};
