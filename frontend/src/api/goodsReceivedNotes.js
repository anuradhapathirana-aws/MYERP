import api from './axios'

export const getGoodsReceivedNotes = (page = 1, filters = {}) =>
  api.get('/api/v1/goods-received-notes', { params: { page, ...filters } }).then((r) => r.data)

export const getAllGrns = () =>
  api.get('/api/v1/goods-received-notes/all').then((r) => r.data.data)

export const getGoodsReceivedNote = (id) =>
  api.get(`/api/v1/goods-received-notes/${id}`).then((r) => r.data)

export const createGoodsReceivedNote = (data) =>
  api.post('/api/v1/goods-received-notes', data).then((r) => r.data)

export const updateGoodsReceivedNote = (id, data) =>
  api.put(`/api/v1/goods-received-notes/${id}`, data).then((r) => r.data)

export const deleteGoodsReceivedNote = (id) =>
  api.delete(`/api/v1/goods-received-notes/${id}`)

export const confirmGoodsReceivedNote = (id) =>
  api.post(`/api/v1/goods-received-notes/${id}/confirm`).then((r) => r.data)

export const getPoOutstandingItems = (poId) =>
  api.get(`/api/v1/goods-received-notes/po-items/${poId}`).then((r) => r.data)

/** Fetch outstanding items for multiple POs in one request */
export const getPoOutstandingItemsMultiple = (poIds = []) =>
  api.get('/api/v1/goods-received-notes/po-items-multi', {
    params: { po_ids: poIds },
    paramsSerializer: { indexes: null },
  }).then((r) => r.data.data ?? [])

export const getNextGrnNo = () =>
  api.get('/api/v1/goods-received-notes/next-grn-no').then((r) => r.data.data.grn_no)

export const getLastGrn = () =>
  api.get('/api/v1/goods-received-notes/last').then((r) => r.data.data)

/** Realtime shipping-code uniqueness check — resolves true when available */
export const checkShippingCode = (shippingCode, excludeId = null) =>
  api.get('/api/v1/goods-received-notes/check-shipping-code', {
    params: { shipping_code: shippingCode, ...(excludeId ? { exclude_id: excludeId } : {}) },
  }).then((r) => r.data.data.available)

/** Download GRN as PDF — returns a Blob */
export const downloadGrnPdf = (id) =>
  api.get(`/api/v1/goods-received-notes/${id}/pdf`, { responseType: 'blob' }).then((r) => r.data)

/** Download GRN piece QR labels as PDF — returns a Blob */
/** Variant lines of a GRN with their default label count (one per unit received). */
export const getGrnVariantLabelLines = (id) =>
  api.get(`/api/v1/goods-received-notes/${id}/variant-labels`).then((r) => r.data.data)

/** Labels per PDF file — must match GrnVariantLabelController::BATCH_SIZE. */
export const VARIANT_LABEL_BATCH = 500

/**
 * counts: { [grn_item_id]: number } — omitted lines print one label per unit.
 * offset: first label of this batch (0, 2000, 4000 …) — big prints come in several files.
 */
export const downloadGrnVariantLabelsPdf = (id, counts = {}, offset = 0) =>
  api.get(`/api/v1/goods-received-notes/${id}/variant-labels/pdf`, { params: { counts, offset }, responseType: 'blob' }).then((r) => r.data)

export const downloadGrnPieceLabelsPdf = (id) =>
  api.get(`/api/v1/goods-received-notes/${id}/piece-labels/pdf`, { responseType: 'blob' }).then((r) => r.data)

/**
 * Finish Good master Cost Price per the STOCKING unit (roll products are not returned):
 * { product_id: { cost_price, variants: { variant_id: cost_price } } } — a variant
 * without its own cost already carries the product's.
 */
export const getMasterCostPrices = (productIds = []) =>
  api.get('/api/v1/goods-received-notes/master-cost-prices', {
    params: { product_ids: productIds },
    // product_ids[]=1&product_ids[]=2 — without the brackets PHP keeps only the last id.
    paramsSerializer: { indexes: false },
  }).then((r) => r.data.data ?? {})

/** Fetch last recorded unit_price per product from GRN history { product_id: "price" } */
export const getLastGrnProductPrices = (productIds = []) =>
  api.get('/api/v1/goods-received-notes/last-product-prices', {
    params: { product_ids: productIds },
    paramsSerializer: { indexes: null },
  }).then((r) => r.data.data ?? {})

/** Supplier bills (freight, duty, clearing...) linked to this GRN in Finance: { available, charges }. */
export const getGrnLandedCharges = (id) =>
  api.get(`/api/v1/goods-received-notes/${id}/landed-charges`).then((r) => r.data?.data ?? { available: false, charges: [] })
