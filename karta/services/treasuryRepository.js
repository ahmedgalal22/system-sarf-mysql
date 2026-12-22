import { DBProvider } from './dbProvider.js';
import { ApiClient } from './apiClient.js';

export const TreasuryRepository = {
  async getById(id, options = {}) {
    return DBProvider.get('treasury', id, options);
  },
  async getAll(username, options = {}) {
    return DBProvider.getAll('treasury', { username }, options);
  },
  async search(params = {}, options = {}) {
    const qs = new URLSearchParams();
    for (const [key, value] of Object.entries(params || {})) {
      if (value === undefined || value === null || value === '') continue;
      qs.set(key, String(value));
    }
    const query = qs.toString();
    return ApiClient.get(`/entities/treasury/search.php${query ? `?${query}` : ''}`, options);
  },
  async save(payload, meta) {
    return DBProvider.save('treasury', payload, meta);
  },
  async update(id, patch, meta) {
    return DBProvider.update('treasury', id, patch, meta);
  },
  async delete(id, meta) {
    return DBProvider.delete('treasury', id, meta);
  },
  async getByIndex(indexName, value) {
    return DBProvider.getByIndex('treasury', indexName, value);
  },
  async findByFields(filters, options = {}) {
    return DBProvider.findByFields('treasury', filters, options);
  }
};
