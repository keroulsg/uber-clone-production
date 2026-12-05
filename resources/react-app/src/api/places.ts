import apiClient from './client'
import type { ApiResponse, PlaceResult, ReverseGeocode } from '../types'

export type PlaceScope = 'city' | 'egypt'

/** Address autocomplete through the backend (saved places, recent destinations, then Photon). */
export const searchPlaces = (
  q: string,
  opts: { scope?: PlaceScope; lat?: number | null; lng?: number | null; limit?: number } = {}
): Promise<ApiResponse<PlaceResult[]>> =>
  apiClient
    .get('/places/search', {
      params: {
        q,
        scope: opts.scope ?? 'city',
        lat: opts.lat ?? undefined,
        lng: opts.lng ?? undefined,
        limit: opts.limit ?? 8,
      },
    })
    .then((r) => r.data)

/** One readable line plus the exact pin for a map click or the GPS fix. */
export const reverseGeocode = (lat: number, lng: number): Promise<ApiResponse<ReverseGeocode | null>> =>
  apiClient.get('/places/reverse', { params: { lat, lng } }).then((r) => r.data)
