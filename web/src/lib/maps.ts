// Map support for the received-cards page. Leaflet, marker clustering and the Maidenhead grid overlay are the site's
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
