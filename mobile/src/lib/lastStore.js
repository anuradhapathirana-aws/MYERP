import AsyncStorage from '@react-native-async-storage/async-storage'

// The store a salesperson last sold from, so the next new order starts there.
const KEY = 'erp.lastStore'

/** { location_id, store_id } or null. */
export const getLastStore = async () => {
  try {
    const json = await AsyncStorage.getItem(KEY)
    return json ? JSON.parse(json) : null
  } catch {
    return null
  }
}

export const setLastStore = (locationId, storeId) =>
  AsyncStorage.setItem(KEY, JSON.stringify({ location_id: locationId, store_id: storeId })).catch(() => {})
