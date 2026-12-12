// Heat view of the QSO map, drawn by the site's own code (no heatmap library): every worked grid square adds a smooth
// bump weighted by √QSOs, so busy squares and clusters of neighbouring squares glow. The sum is coloured on one blue
// ramp — light → dark over a light surface, dark → light over a dark one — and fades to transparent where there is
// almost nothing. Used by the flat map (a Leaflet layer in its own pane) and drawn straight into the 3D globe's canvas.
/* eslint-disable @typescript-eslint/no-explicit-any */

export interface HeatPoint { x: number; y: number; weight: number }

type Stop = [at: number, hex: string, alpha: number]
// steps of the site's sequential blue (same hue as --primary)
const STOPS: Record<'light' | 'dark', Stop[]> = {
  light: [[0, '#9dc8f7', 0], [0.15, '#84b9f3', 0.3], [0.45, '#338ced', 0.52], [0.75, '#1b64be', 0.72], [1, '#0e3d7e', 0.88]],
  dark: [[0, '#1757ac', 0], [0.15, '#1b64be', 0.35], [0.45, '#338ced', 0.58], [0.75, '#84b9f3', 0.8], [1, '#cce3fd', 0.94]],
}
const rgb = (hex: string) => [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16))

/** Weight of one square, and the value that counts as "full" (a lone square with the most QSOs reaches ~0.9 of it). */
export const heatWeight = (qsos: number) => Math.sqrt(Math.max(0, qsos))
export const heatReference = (maxQsos: number) => 1.15 * Math.sqrt(Math.max(1, maxQsos))

const ramps = new Map<string, Uint8ClampedArray>()
function ramp(surface: 'light' | 'dark') {
  let table = ramps.get(surface)
  if (table) return table
  table = new Uint8ClampedArray(256 * 4)
  const stops = STOPS[surface]
  for (let i = 0; i < 256; i++) {
    const u = i / 255, k = Math.max(1, stops.findIndex(s => s[0] >= u)), [a0, c0, o0] = stops[k - 1], [a1, c1, o1] = stops[k], f = (u - a0) / (a1 - a0 || 1)
    const from = rgb(c0), to = rgb(c1)
    for (let c = 0; c < 3; c++) table[i * 4 + c] = from[c] + (to[c] - from[c]) * f
    table[i * 4 + 3] = 255 * (o0 + (o1 - o0) * f)
  }
  ramps.set(surface, table)
  return table
}
/** CSS gradient of the ramp, for the legend. */
export const heatGradient = (surface: 'light' | 'dark') =>
  `linear-gradient(to right, ${STOPS[surface].map(([at, hex, alpha]) => `rgb(${rgb(hex).join(' ')} / ${alpha}) ${at * 100}%`).join(', ')})`

// biweight kernel (1 − d²/r²)²: peak 1, smooth down to exactly 0 at the radius, so no rim shows
const kernels = new Map<number, Float32Array>()
function kernel(r: number) {
  let table = kernels.get(r)
  if (table) return table
  const size = 2 * r + 1
  table = new Float32Array(size * size)
  for (let dy = -r; dy <= r; dy++) for (let dx = -r; dx <= r; dx++) { const q = 1 - (dx * dx + dy * dy) / (r * r); table[(dy + r) * size + dx + r] = q > 0 ? q * q : 0 }
  if (kernels.size > 32) kernels.clear()
  kernels.set(r, table)
  return table
}

let scratch: HTMLCanvasElement | null = null
/**
 * Draw the heat of `points` (positions in the context's CSS pixels) over a width × height area. The field is built at
 * half resolution (it is soft anyway) and scaled up, so redrawing while the globe turns stays cheap.
 */
export function drawHeat(ctx: CanvasRenderingContext2D, width: number, height: number, points: HeatPoint[], options: { radius: number; reference: number; surface: 'light' | 'dark' }) {
  const scale = 0.5, bw = Math.max(1, Math.ceil(width * scale)), bh = Math.max(1, Math.ceil(height * scale))
  const r = Math.max(3, Math.round(options.radius * scale)), size = 2 * r + 1, bump = kernel(r)
  const field = new Float32Array(bw * bh)
  for (const point of points) {
    const cx = Math.round(point.x * scale), cy = Math.round(point.y * scale)
    if (!(point.weight > 0) || cx < -r || cy < -r || cx >= bw + r || cy >= bh + r) continue
    const x0 = Math.max(0, cx - r), x1 = Math.min(bw - 1, cx + r), y0 = Math.max(0, cy - r), y1 = Math.min(bh - 1, cy + r)
    for (let y = y0; y <= y1; y++) {
      const row = y * bw, offset = (y - cy + r) * size + r - cx
      for (let x = x0; x <= x1; x++) field[row + x] += point.weight * bump[offset + x]
    }
  }
  const table = ramp(options.surface), image = new ImageData(bw, bh), out = image.data, k = 1 / (options.reference || 1)
  for (let i = 0; i < field.length; i++) {
    const t = field[i] * k
    if (t < 0.002) continue
    const j = Math.round(Math.pow(Math.min(1, t), 0.6) * 255) * 4, o = i * 4   // gamma lifts the faint squares
    out[o] = table[j]; out[o + 1] = table[j + 1]; out[o + 2] = table[j + 2]; out[o + 3] = table[j + 3]
  }
  scratch ||= document.createElement('canvas')
  if (scratch.width !== bw || scratch.height !== bh) { scratch.width = bw; scratch.height = bh }
  scratch.getContext('2d')!.putImageData(image, 0, 0)
  ctx.save(); ctx.imageSmoothingEnabled = true; ctx.imageSmoothingQuality = 'high'
  ctx.drawImage(scratch, 0, 0, bw / scale, bh / scale)
  ctx.restore()
}

/**
 * Leaflet layer for the flat map: one canvas the size of the map in a pane between the tiles and the routes, redrawn
 * after each move, zoom or resize. The blob radius follows the size of a grid square on screen, within limits.
 */
export function createHeatLayer(L: any, source: () => { lat: number; lng: number; weight: number }[], reference: () => number) {
  const events = 'moveend zoomend resize viewreset'
  const Layer = L.Layer.extend({
    onAdd(this: any, map: any) {
      const pane = map.getPane('qsoHeat') || map.createPane('qsoHeat')
      pane.style.zIndex = '350'; pane.style.pointerEvents = 'none'
      this._canvas = L.DomUtil.create('canvas', 'qso-heat', pane)
      map.on(events, this.redraw, this)
      this.redraw()
    },
    onRemove(this: any, map: any) { map.off(events, this.redraw, this); this._canvas?.remove(); this._canvas = null },
    redraw(this: any) {
      const map = this._map, canvas: HTMLCanvasElement | null = this._canvas
      if (!map || !canvas) return this
      const { x: width, y: height } = map.getSize()
      canvas.width = width; canvas.height = height; canvas.style.width = width + 'px'; canvas.style.height = height + 'px'
      L.DomUtil.setPosition(canvas, map.containerPointToLayerPoint([0, 0]))
      const a = map.latLngToContainerPoint([0, 0]), b = map.latLngToContainerPoint([0, 2]), square = Math.abs(b.x - a.x)   // a square is 2° wide
      const points = source().map(p => { const c = map.latLngToContainerPoint([p.lat, p.lng]); return { x: c.x, y: c.y, weight: p.weight } })
      drawHeat(canvas.getContext('2d')!, width, height, points, { radius: Math.max(22, Math.min(72, square * 1.8)), reference: reference(), surface: 'light' })   // tiles are light in both themes
      return this
    },
  })
  return new Layer()
}
