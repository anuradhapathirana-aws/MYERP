import api from './client'

/** The list out of a response: stores/all wraps it in { data }, locations/all returns it bare. */
const listOf = (body) => (Array.isArray(body) ? body : Array.isArray(body?.data) ? body.data : [])

/** Active stores — { id, location_id, parent_store_id, store_code, store_name }. */
export const getAllStores = () =>
  api.get('/api/v1/stores/all').then((r) => listOf(r.data))

/** All locations — { id, location_code, location_name, parent_location_id }. */
export const getAllLocations = () =>
  api.get('/api/v1/locations/all').then((r) => listOf(r.data))

/** Stores that serve a location. A store with no location of its own serves any. */
export const storesForLocation = (stores, locationId) =>
  stores.filter((s) => s.location_id == null || !locationId || String(s.location_id) === String(locationId))
