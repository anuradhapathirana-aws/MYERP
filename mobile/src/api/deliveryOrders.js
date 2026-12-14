import api from './client'

export const getDeliveryOrders = (page = 1, filters = {}) =>
  api.get('/api/v1/delivery-orders', { params: { page, ...filters } }).then((r) => r.data)

export const getDeliveryOrder = (id) =>
  api.get(`/api/v1/delivery-orders/${id}`).then((r) => r.data)

/** Server forces status draft on create — the app never confirms/dispatches. */
export const createDeliveryOrder = (data) =>
  api.post('/api/v1/delivery-orders', data).then((r) => r.data)

/**
 * "Recall SO" — undelivered remainder + still-available allocated rolls of a confirmed SO.
 * With a ship-from store, each typed-quantity line carries that store's stock (store_stock);
 * without one the server uses the SO's own store.
 */
export const getDoSourceSalesOrder = (soId, { storeId = null, locationId = null } = {}) =>
  api.get(`/api/v1/delivery-orders/from-so/${soId}`, {
    params: {
      ...(storeId ? { store_id: storeId } : {}),
      ...(locationId ? { location_id: locationId } : {}),
    },
  }).then((r) => r.data.data)
