import api from './client'

export const getSalesOrders = (page = 1, filters = {}) =>
  api.get('/api/v1/sales-orders', { params: { page, ...filters } }).then((r) => r.data)

export const getSalesOrder = (id) =>
  api.get(`/api/v1/sales-orders/${id}`).then((r) => r.data)

/** Where this user sells from most — { location_id, store_id } or null when they have no orders yet. */
export const getMyDefaultStore = () =>
  api.get('/api/v1/sales-orders/my-default-store').then((r) => r.data.data ?? null)

/** Backend always assigns the SO number; the app only ever sends status "draft". */
export const createSalesOrder = (data) =>
  api.post('/api/v1/sales-orders', data).then((r) => r.data)

/** Draft SOs only — the backend re-syncs items and re-allocates/releases pieces. */
export const updateSalesOrder = (id, data) =>
  api.put(`/api/v1/sales-orders/${id}`, data).then((r) => r.data)

/**
 * Resolve a scanned piece QR — { piece, product, grn_unit_price, selling_price, available, unavailable_reason }.
 * { storeId, locationId }: the order's store — a roll held elsewhere comes back unavailable.
 */
export const scanSalesPiece = (pieceCode, { storeId = null, locationId = null } = {}) =>
  api.get(`/api/v1/sales-orders/scan-piece/${encodeURIComponent(pieceCode)}`, {
    params: {
      ...(storeId ? { store_id: storeId } : {}),
      ...(locationId ? { location_id: locationId } : {}),
    },
  }).then((r) => r.data.data)
