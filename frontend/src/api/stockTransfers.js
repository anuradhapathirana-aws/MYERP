import api from './axios'

const BASE = '/api/v1/stock-transfers'

export const getStockTransfers = (page = 1, filters = {}) =>
  api.get(BASE, { params: { page, ...filters } }).then((r) => r.data)

export const getStockTransfer = (id) =>
  api.get(`${BASE}/${id}`).then((r) => r.data)

export const createStockTransfer = (data) =>
  api.post(BASE, data).then((r) => r.data)

export const updateStockTransfer = (id, data) =>
  api.put(`${BASE}/${id}`, data).then((r) => r.data)

export const deleteStockTransfer = (id) =>
  api.delete(`${BASE}/${id}`)

export const cancelStockTransfer = (id) =>
  api.post(`${BASE}/${id}/cancel`).then((r) => r.data)

export const dispatchStockTransfer = (id) =>
  api.post(`${BASE}/${id}/dispatch`).then((r) => r.data)

/** items: [{ id, received_quantity }] — lines left out are received in full. */
export const receiveStockTransfer = (id, { items = [], short_reason = null } = {}) =>
  api.post(`${BASE}/${id}/receive`, { items, short_reason }).then((r) => r.data)

/** Single step, same location only. */
export const dispatchAndReceiveStockTransfer = (id) =>
  api.post(`${BASE}/${id}/dispatch-and-receive`).then((r) => r.data)

export const getNextStockTransferNo = () =>
  api.get(`${BASE}/next-transfer-no`).then((r) => r.data.data)

/** In-stock rolls of a product at the source store/location. */
export const getTransferableRolls = ({ productId, storeId, locationId }) =>
  api.get(`${BASE}/available-rolls`, {
    params: { product_id: productId, store_id: storeId, location_id: locationId },
  }).then((r) => r.data.data)
