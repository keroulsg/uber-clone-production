export interface LatLng {
  lat: number
  lng: number
}

export interface MapMarker {
  lat: number
  lng: number
  label?: string
  color?: string
}

export interface MapBounds {
  north: number
  south: number
  east: number
  west: number
}

export interface GeoLocation {
  lat: number
  lng: number
  address: string
}

export interface RoutePoint {
  lat: number
  lng: number
}

export interface MapOptions {
  center: LatLng
  zoom: number
  interactive?: boolean
}

export interface MapState {
  loaded: boolean
  error: string | null
}

export const MAP_COLORS: Record<string, string> = {
  green: '#22c55e',
  red: '#ef4444',
  blue: '#3b82f6',
  yellow: '#eab308',
  purple: '#a855f7',
}

// OpenStreetMap standard tiles: free, no key, no watermark. Swap for your own tile server
// (or a keyed provider) with VITE_MAP_TILES when traffic grows.
export const OSM_TILE_URL_PRIMARY =
  (import.meta.env.VITE_MAP_TILES as string | undefined) || 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'
// Fallback to the same public server; kept for callers that pass an override
export const OSM_TILE_URL_FALLBACK = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'
// Legacy URL for compatibility
export const OSM_TILE_URL = OSM_TILE_URL_PRIMARY
export const OSM_TILE_MAX_ZOOM = 19

export function createOSMStyle(tileUrl?: string) {
  // Use primary URL, but allow override
  const url = tileUrl ?? OSM_TILE_URL_PRIMARY
  const attribution =
    '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
  
  return {
    version: 8,
    sources: {
      osm: {
        type: 'raster' as const,
        tiles: [url],
        tileSize: 256,
        attribution,
      },
    },
    layers: [
      {
        id: 'osm',
        type: 'raster' as const,
        source: 'osm',
        // Darken the standard tiles so the map belongs to the dark theme
        paint: {
          'raster-brightness-max': 0.42,
          'raster-saturation': -0.35,
          'raster-contrast': 0.15,
        },
      },
    ],
  }
}

export const OSM_RASTER_STYLE = createOSMStyle()

export const NOMINATIM_BASE = 'https://nominatim.openstreetmap.org'
export const OSRM_BASE = 'https://router.project-osrm.org'
