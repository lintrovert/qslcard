// Map support for the QSO and card maps. Leaflet, marker clustering and the Maidenhead grid overlay are the site's
// own self-hosted scripts (same files the old pages used), loaded on demand so they stay out of the main bundle.
/* eslint-disable @typescript-eslint/no-explicit-any */
export type Leaflet = any

const styles = ['/vendor/leaflet/leaflet.css', '/vendor/markercluster/MarkerCluster.css', '/vendor/markercluster/MarkerCluster.Default.css']
const scripts = ['/vendor/leaflet/leaflet.js', '/vendor/markercluster/leaflet.markercluster.js', '/grid.js', '/map-source.js', '/map-grid.js']

function addScript(src: string) {
  return new Promise<void>((resolve, reject) => {
    const existing = document.querySelector<HTMLScriptElement>(`script[src="${src}"]`)
    if (existing?.dataset.loaded) return resolve()
    const el = existing || Object.assign(document.createElement('script'), { src, async: false })
    el.addEventListener('load', () => { el.dataset.loaded = '1'; resolve() }, { once: true })
    el.addEventListener('error', () => reject(new Error('map script failed: ' + src)), { once: true })
    if (!existing) document.head.append(el)
  })
}
let task: Promise<void> | null = null
export function loadMapLibraries(): Promise<void> {
  task ||= (async () => {
    for (const href of styles) if (!document.querySelector(`link[href="${href}"]`)) document.head.append(Object.assign(document.createElement('link'), { rel: 'stylesheet', href }))
    for (const src of scripts) await addScript(src) // in order: each depends on the previous ones
  })().catch(error => { task = null; throw error })
  return task
}

export const w = window as unknown as { L: Leaflet; QslGrid: { center(grid?: string | null): [number, number] | null }; QslMapSource: { describe(settings: unknown): { url: string; geographic: boolean; zoomOffset: number; maxZoom: number; labels: string | null } }; QslMaidenheadLayer: new () => Leaflet }

export interface MapSettings { map_type: string; tile_url: string; attribution?: string; show_labels?: number | string }
const escapeHtml = (value: string) => Object.assign(document.createElement('span'), { textContent: value }).innerHTML
/**
 * Leaflet map with the configured tiles (Tianditu in its own coordinate system, attribution as required), the
 * Maidenhead overlay (shown when `grid`) and the station marker with its tooltip. Shared by the QSO and card maps.
 */
export function createBaseMap(el: HTMLElement, settings: MapSettings, homeGrid: string, options: { grid: boolean; stationLabel: string; onTileError: () => void }) {
  const L = w.L
  const source = w.QslMapSource.describe(settings)
  const crs = source.geographic ? L.extend({}, L.CRS.EPSG4326, { code: 'EPSG:4490' }) : L.CRS.EPSG3857
  const map = L.map(el, { crs, minZoom: 0, maxZoom: source.maxZoom, worldCopyJump: true, zoomAnimation: false, fadeAnimation: false }).setView(w.QslGrid.center(homeGrid), 4)
  let attribution = escapeHtml(String(settings.attribution || ''))
  if (settings.map_type.startsWith('tianditu')) attribution = '<a href="https://www.tianditu.gov.cn/" target="_blank" rel="noopener">天地图</a> ' + attribution
  else if (settings.tile_url.includes('tile.openstreetmap.org/')) attribution = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
  const layer = L.tileLayer(source.url, { zoomOffset: source.zoomOffset, maxZoom: source.maxZoom, attribution }).addTo(map)
  layer.on('tileerror', options.onTileError)
  if (source.labels) L.tileLayer(source.labels, { zoomOffset: source.zoomOffset, maxZoom: source.maxZoom }).addTo(map)
  const gridLayer = new w.QslMaidenheadLayer()
  if (options.grid) gridLayer.addTo(map)
  const stationIcon = L.divIcon({ className: 'station-marker', html: '<img src="/vendor/lucide/radio-tower.svg" width="16" height="16" alt="">', iconSize: [26, 26], iconAnchor: [13, 13] })
  const origin = L.marker(w.QslGrid.center(homeGrid), { icon: stationIcon, zIndexOffset: 1000 }).addTo(map)
  origin.bindTooltip(options.stationLabel, { direction: 'top', offset: [0, -13] })
  origin.on('click', () => origin.openTooltip())
  const station = origin.getElement(); station.setAttribute('aria-label', options.stationLabel)
  station.addEventListener('focus', () => origin.openTooltip()); station.addEventListener('blur', () => origin.closeTooltip())
  return { map, gridLayer, origin }
}
/** Rename the station marker (language switch). */
export function labelStation(origin: Leaflet, label: string) { origin?.setTooltipContent(label); origin?.getElement()?.setAttribute('aria-label', label) }
