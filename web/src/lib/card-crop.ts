// Cuts a photographed card out of its photo. In 拍照录卡 the recognition service says roughly where the card is; its edges
// are then looked for in the photo itself, so a tilted card is straightened and nothing is cut on the service's word
// alone. Elsewhere the card is found without help (card-outline.ts), and corners can be moved by hand
// (components/records/ImageEditor.vue). Everything happens in the browser. Without clear edges the photo stays as it is.
import { clamp, outline, prepare, STRONG, type Maps, type Point } from './card-outline'
import { canvasJpeg, prepareImage } from './records'

export type Box = [number, number, number, number]      // left, top, right, bottom, 0–1

const WORK = 960            // long side of the copy the edges are looked for in
const SAMPLES = 64          // points looked at along an edge
const EDGE = 24             // colour difference (three channels together) that counts at all
const TILT = 0.2            // about 11°
const OUT = 2400            // long side of the result, like every stored image

interface Line { at: number; slope: number; score: number }   // at: position at the middle of the span
interface Edge { upright: boolean; outward: -1 | 1; span: [number, number]; expect: { at: number; length: number; band: number } }

/** Lines that may be this side of the card, best first: a nearly straight change of colour, the table outside it and something else inside. */
function lines(maps: Maps, { upright, outward, span, expect }: Edge): Line[] {
  const { w, h, soft } = maps, map = upright ? maps.x : maps.y, limit = upright ? w : h, middle = (span[0] + span[1]) / 2
  const along = Array.from({ length: SAMPLES }, (_, i) => Math.round(span[0] + (span[1] - span[0]) * i / (SAMPLES - 1)))
  const mean = (t: number, p: number, away: number[]): [number, number, number] => {
    const sum: [number, number, number] = [0, 0, 0]
    for (const d of away) { const q = clamp(p + d, 1, limit - 2), i = (upright ? t * w + q : q * w + t) * 3; for (let c = 0; c < 3; c++) sum[c] += soft[i + c] / away.length }
    return sum
  }
  const far = (a: number[], b: number[]) => Math.abs(a[0] - b[0]) + Math.abs(a[1] - b[1]) + Math.abs(a[2] - b[2])
  const outside = [8, 12, 16].map(d => d * outward), inside = [5, 8, 11].map(d => -d * outward), found: Line[] = []
  for (let slope = -TILT; slope <= TILT + 1e-9; slope += TILT / 16) {
    // the middle of a tilted edge lies inside the box around the card
    const target = expect.at - outward * Math.abs(slope) * expect.length / 2
    const from = target - expect.band, to = target + expect.band
    // the table: beyond where the edge may be
    const table = along.map(t => mean(t, Math.round(clamp(target + outward * expect.band * 1.3 + slope * (t - middle), 4, limit - 5)), [-3, 0, 3]))
    for (let at = Math.max(0, Math.round(from)); at <= Math.min(limit - 1, to); at++) {
      let sum = 0, clear = 0
      for (const t of along) {
        const p = Math.round(at + slope * (t - middle))
        let value = 0
        for (let q = p - 1; q <= p + 1; q++) if (q >= 0 && q < limit) value = Math.max(value, map[upright ? t * w + q : q * w + t])
        sum += Math.sqrt(Math.min(value, STRONG) / STRONG); if (value > EDGE) clear++
      }
      if (clear < SAMPLES * 0.6) continue
      let out = 0, into = 0
      along.forEach((t, i) => { const p = Math.round(at + slope * (t - middle)); out += far(mean(t, p, outside), table[i]) / SAMPLES; into += far(mean(t, p, inside), table[i]) / SAMPLES })
      const score = sum / SAMPLES * (1 - 0.7 * clamp((out - 20) / 50, 0, 1)) * (0.25 + 0.75 * clamp((into - 20) / 40, 0, 1))
      found.push({ at, slope, score: score * (1 - 0.15 * Math.abs(at - target) / expect.band) })
    }
  }
  const best: Line[] = []
  for (const line of found.sort((a, b) => b.score - a.score)) {
    if (best.length === 12) break
    if (best.every(o => Math.abs(o.at - line.at) > 4 || Math.abs(o.slope - line.slope) > 0.03)) best.push(line)
  }
  return best
}

/** The line moved to where the colour changes most. */
function settle(maps: Maps, { upright, span }: Edge, line: Line): Line {
  const { w, h } = maps, map = upright ? maps.x : maps.y, limit = upright ? w : h, middle = (span[0] + span[1]) / 2
  let best = line, top = -1
  for (let at = line.at - 4; at <= line.at + 4; at += 0.5) for (let slope = line.slope - TILT / 16; slope <= line.slope + TILT / 16 + 1e-9; slope += TILT / 128) {
    let sum = 0
    for (let i = 0; i < SAMPLES; i++) {
      const along = span[0] + (span[1] - span[0]) * i / (SAMPLES - 1), t = Math.round(along), p = Math.round(at + slope * (along - middle))
      if (p >= 0 && p < limit) sum += Math.sqrt(map[upright ? t * w + p : p * w + t])
    }
    if (sum > top) { top = sum; best = { ...line, at, slope } }
  }
  return best
}

/** One line per side (left, right, top, bottom; null: none) that together look most like a card: opposite sides about parallel, corners about square. */
function together(sides: (Line | null)[][]): (Line | null)[] {
  const apart = (a: Line | null, b: Line | null, sign: 1 | -1) => a && b ? 5 * Math.max(0, Math.abs(a.slope - sign * b.slope) - 0.03) : 0
  let best: (Line | null)[] = [null, null, null, null], top = -Infinity
  const none = 0.12   // what leaving a side open is worth
  const list = sides.map(s => s.length ? s : [null])
  for (const l of list[0]) for (const r of list[1]) {
    const first = (l?.score ?? none) + (r?.score ?? none) - apart(l, r, 1)
    for (const u of list[2]) for (const d of list[3]) {
      const score = first + (u?.score ?? none) + (d?.score ?? none) - apart(u, d, 1) - apart(l, u, -1) - apart(r, d, -1)
      if (score > top) { top = score; best = [l, r, u, d] }
    }
  }
  return best
}

/** The four corners (top left, top right, bottom right, bottom left) of the card, or null when they are not clear. */
export function findCorners(image: ImageData, box: Box | null): Point[] | null {
  const maps = prepare(image), { w, h } = maps
  const around = (hint: Box): { corners: Point[]; sure: number } => {
    const [l, t, r, b] = [hint[0] * w, hint[1] * h, hint[2] * w, hint[3] * h], width = r - l, height = b - t
    const tall: [number, number] = [t + height * 0.12, b - height * 0.12], wide: [number, number] = [l + width * 0.12, r - width * 0.12]
    const edges = ([[true, l, -1], [true, r, 1], [false, t, -1], [false, b, 1]] as const).map(([upright, at, outward]): Edge =>
      ({ upright, outward, span: upright ? tall : wide, expect: { at, length: upright ? height : width, band: (upright ? w : h) * 0.05 } }))
    // a card that goes on beyond the photo has no edge there
    const beyond = edges.map(e => e.outward < 0 ? e.expect.at <= (e.upright ? w : h) * 0.012 : e.expect.at >= (e.upright ? w : h) * 0.988)
    const chosen = together(edges.map((e, i) => beyond[i] ? [] : lines(maps, e))).map((line, i) => line && settle(maps, edges[i], line))
    const sides = chosen.map((line, i): Line => {
      if (line) return line
      if (beyond[i]) return { at: edges[i].expect.at, slope: 0, score: 0 }
      // not seen: where the service said, parallel to the opposite side
      const slope = chosen[i ^ 1]?.slope ?? 0
      return { at: edges[i].expect.at - edges[i].outward * Math.abs(slope) * edges[i].expect.length / 2, slope, score: 0 }
    })
    const [left, right, upper, lower] = sides, ym = (tall[0] + tall[1]) / 2, xm = (wide[0] + wide[1]) / 2
    const cross = (v: Line, u: Line): Point => {
      const x = (v.at + v.slope * (u.at - u.slope * xm - ym)) / (1 - v.slope * u.slope)
      return [clamp(x / w, 0, 1), clamp((u.at + u.slope * (x - xm)) / h, 0, 1)]
    }
    return { corners: [cross(left, upper), cross(right, upper), cross(right, lower), cross(left, lower)], sure: chosen.filter((line, i) => line || beyond[i]).length }
  }
  const sound = (c: Point[], least: number) => {   // turns the same way at every corner, large enough
    const turn = c.map((p, i) => { const q = c[(i + 1) % 4], r = c[(i + 2) % 4]; return (q[0] - p[0]) * (r[1] - q[1]) - (q[1] - p[1]) * (r[0] - q[0]) })
    const area = Math.abs(c.reduce((sum, p, i) => { const q = c[(i + 1) % 4]; return sum + p[0] * q[1] - q[0] * p[1] }, 0)) / 2
    return turn.every(v => v > 0) && area >= least
  }
  const told = box && around(box), own = outline(maps)
  if (!told || told.sure < 3 || !sound(told.corners, 0.04)) return own
  if (!own) return told.sure === 4 ? told.corners : null
  // Both found something: what was told counts, unless it is the card found here in another scale (a service may answer
  // in pixels of its own copy of the photo).
  const scaled = [0, 1].map(i => {
    const low = Math.min(...own.map(p => p[i])), high = Math.max(...own.map(p => p[i])), scale = box![i + 2] / high
    return { scale, fits: Math.abs(box![i] - scale * low) < 0.05 }
  })
  return scaled.every(s => s.fits) && scaled.some(s => Math.abs(s.scale - 1) > 0.05) ? own : told.corners
}

function draw(source: ImageBitmap, long: number): ImageData {
  const ratio = Math.min(1, long / Math.max(source.width, source.height)), canvas = document.createElement('canvas')
  canvas.width = Math.max(1, Math.round(source.width * ratio)); canvas.height = Math.max(1, Math.round(source.height * ratio))
  const ctx = canvas.getContext('2d', { willReadFrequently: true })!
  ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height); ctx.imageSmoothingQuality = 'high'; ctx.drawImage(source, 0, 0, canvas.width, canvas.height)
  return ctx.getImageData(0, 0, canvas.width, canvas.height)
}

/** The quadrilateral as an upright rectangle. */
function straighten(image: ImageData, corners: Point[]): HTMLCanvasElement {
  const { width: w, height: h, data } = image, c = corners.map(([x, y]): Point => [x * w, y * h])
  const long = (a: Point, b: Point) => Math.hypot(a[0] - b[0], a[1] - b[1])
  let width = Math.max(long(c[0], c[1]), long(c[3], c[2])), height = Math.max(long(c[0], c[3]), long(c[1], c[2]))
  const shrink = Math.min(1, OUT / Math.max(width, height)); width = Math.max(1, Math.round(width * shrink)); height = Math.max(1, Math.round(height * shrink))
  // projective map of the unit square onto the corners
  const [[x0, y0], [x1, y1], [x2, y2], [x3, y3]] = c, dx1 = x1 - x2, dx2 = x3 - x2, dx3 = x0 - x1 + x2 - x3, dy1 = y1 - y2, dy2 = y3 - y2, dy3 = y0 - y1 + y2 - y3
  const det = dx1 * dy2 - dx2 * dy1, g = (dx3 * dy2 - dx2 * dy3) / det, k = (dx1 * dy3 - dx3 * dy1) / det
  const [a, b, d, e] = [x1 - x0 + g * x1, x3 - x0 + k * x3, y1 - y0 + g * y1, y3 - y0 + k * y3]
  const canvas = document.createElement('canvas'); canvas.width = width; canvas.height = height
  const ctx = canvas.getContext('2d')!, out = ctx.createImageData(width, height)
  for (let y = 0, o = 0; y < height; y++) {
    const v = (y + 0.5) / height
    for (let x = 0; x < width; x++, o += 4) {
      const u = (x + 0.5) / width, z = g * u + k * v + 1
      const sx = Math.min(w - 1.001, Math.max(0, (a * u + b * v + x0) / z - 0.5)), sy = Math.min(h - 1.001, Math.max(0, (d * u + e * v + y0) / z - 0.5))
      const ix = sx | 0, iy = sy | 0, fx = sx - ix, fy = sy - iy, i = (iy * w + ix) * 4, j = i + w * 4
      for (let q = 0; q < 3; q++) out.data[o + q] = (data[i + q] * (1 - fx) + data[i + 4 + q] * fx) * (1 - fy) + (data[j + q] * (1 - fx) + data[j + 4 + q] * fx) * fy
      out.data[o + 3] = 255
    }
  }
  ctx.putImageData(out, 0, 0)
  return canvas
}

// ---- what is done to a photo: cut to four corners, then turned ----
export interface Edit { corners: Point[]; turns: number }   // corners in the photo as taken; turns: quarter turns to the right
export const WHOLE: Point[] = [[0, 0], [1, 0], [1, 1], [0, 1]]
export const untouched = (): Edit => ({ corners: WHOLE, turns: 0 })
const rim = (corners: Point[], width: number) => corners.every(([x, y]) => (x < width || x > 1 - width) && (y < width || y > 1 - width))
export const isWhole = (edit: Edit) => rim(edit.corners, 0.001)

/** Where the card is; 'full': it fills the photo, nothing to cut; null: its edges are not clear. */
export async function findCard(file: Blob, box: Box | null = null): Promise<Point[] | 'full' | null> {
  const bitmap = await createImageBitmap(file)
  try { const corners = findCorners(draw(bitmap, WORK), box); return corners && rim(corners, 0.015) ? 'full' : corners }
  finally { bitmap.close() }
}

/** The photo cut and turned, as a JPEG ready to be stored. */
export async function applyEdit(file: Blob, edit: Edit): Promise<Blob> {
  const bitmap = await createImageBitmap(file)
  try {
    const xs = edit.corners.map(p => p[0]), ys = edit.corners.map(p => p[1]), span = (v: number[]) => Math.max(...v) - Math.min(...v)
    // large enough for a result of full size, small enough for a phone's memory
    const needed = OUT / Math.max(span(xs) * bitmap.width, span(ys) * bitmap.height) * Math.max(bitmap.width, bitmap.height)
    return await canvasJpeg(turn(straighten(draw(bitmap, Math.min(4096, needed)), edit.corners), edit.turns))
  } finally { bitmap.close() }
}
function turn(source: HTMLCanvasElement, turns: number): HTMLCanvasElement {
  if (!(turns % 4)) return source
  const canvas = document.createElement('canvas'), upright = turns % 2 === 0
  canvas.width = upright ? source.width : source.height; canvas.height = upright ? source.height : source.width
  const ctx = canvas.getContext('2d')!
  ctx.translate(canvas.width / 2, canvas.height / 2); ctx.rotate(turns * Math.PI / 2); ctx.drawImage(source, -source.width / 2, -source.height / 2)
  return canvas
}

/** A photo chosen for upload: as taken, what is done to it, and the result. */
export interface Picked { file: File; edit: Edit; blob: Blob; url: string }
/** Checks a chosen photo; auto: a card found in it is cut out and straightened. */
export async function pickPhoto(file: File, auto: boolean): Promise<Picked> {
  let blob = await prepareImage(file), edit = untouched()
  const corners = auto ? await findCard(file).catch(() => null) : null
  if (Array.isArray(corners)) { edit = { corners, turns: 0 }; blob = await applyEdit(file, edit) }
  return { file, edit, blob, url: URL.createObjectURL(blob) }
}
