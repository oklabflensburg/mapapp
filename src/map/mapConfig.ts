import type * as L from 'leaflet'

export const DEFAULT_CENTER: L.LatLngExpression = [54.791, 9.437] // Flensburg
export const DEFAULT_ZOOM = 14
// The view is locked to the Flensburg area: the map cannot be panned or
// zoomed out beyond these bounds, and geolocation outside them never moves
// the view away from the city.
export const MAP_BOUNDS: [L.LatLngTuple, L.LatLngTuple] = [
  [54.72, 9.28], // south-west
  [54.86, 9.62], // north-east
]
export const LOCATION_ZOOM = 16
// Zoom used when the URL pins the start position (?lat=&lon=&zoom=), e.g. the
// admin node preview: close enough to recognize a building.
export const FOCUS_ZOOM = 18

export const OSM_DATA_URL = '/data/flensburg.geojson'
// Above this many visible features, buildings and points are dropped until
// zooming in; streets, parks and landuse stay visible at every zoom.
export const MAX_VISIBLE_FEATURES = 20_000
export const MOVE_RENDER_DEBOUNCE_MS = 150

export const OSM_TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'
// openstreetmap.org only serves tiles up to zoom 19; above that Leaflet
// upscales the native tiles so the map can still zoom in deeper.
export const OSM_TILE_MAX_ZOOM = 19
export const MAP_MAX_ZOOM = 22
export const OSM_TILE_ATTRIBUTION =
  '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
