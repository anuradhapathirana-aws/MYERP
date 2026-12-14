import api from './client'

/** Active stores — { id, location_id, parent_store_id, store_code, store_name }. */
export const getAllStores = () =>
  api.get('/api/v1/stores/all').then((r) => r.data.data)

/** All locations — { id, location_code, location_name, parent_location_id }. */
export const getAllLocations = () =>
  api.get('/api/v1/locations/all').then((r) => r.data.data)

/** Stores that serve a location. A store with no location of its own serves any. */
export const storesForLocation = (stores, locationId) =>
  stores.filter((s) => s.location_id == null || !locationId || String(s.location_id) === String(locationId))
