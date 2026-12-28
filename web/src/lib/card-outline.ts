// Finds a photographed card in its photo without being told where it is: long straight changes of colour in both
// directions, and of all four-sided shapes they make the one that looks most like a card lying on something else. It
// answers only when it is sure; a photo left whole does less harm than a card cut wrongly.
export type Point = [number, number]                    // of the photo's width and height, 0–1
export interface Maps { w: number; h: number; soft: Float32Array; x: Float32Array; y: Float32Array }
export const STRONG = 90    // colour difference (three channels together) that counts as a full edge
const FAINT = 16            // … and the least that counts
export const clamp = (v: number, low: number, high: number) => Math.min(high, Math.max(low, v))

/** The photo without its noise, and how much the colour changes across each pixel: left to right (x), top to bottom (y). */
export function prepare({ width: w, height: h, data }: ImageData): Maps {
  const soft = new Float32Array(w * h * 3), x = new Float32Array(w * h), y = new Float32Array(w * h)
  for (let row = 0; row < h; row++) {
    const rows = [Math.max(0, row - 1) * w, row * w, Math.min(h - 1, row + 1) * w]
    for (let col = 0; col < w; col++) {
      const before = Math.max(0, col - 1), after = Math.min(w - 1, col + 1)
      for (let c = 0; c < 3; c++) {
        let sum = 0
        for (const r of rows) sum += data[(r + before) * 4 + c] + data[(r + col) * 4 + c] + data[(r + after) * 4 + c]
        soft[(row * w + col) * 3 + c] = sum / 9
      }
    }
  }
  for (let row = 0; row < h; row++) for (let col = 0; col < w; col++) for (let c = 0, i = row * w + col; c < 3; c++) {
    if (col > 1 && col < w - 2) x[i] += Math.abs(soft[(i + 2) * 3 + c] - soft[(i - 2) * 3 + c])
    if (row > 1 && row < h - 2) y[i] += Math.abs(soft[(i + 2 * w) * 3 + c] - soft[(i - 2 * w) * 3 + c])
  }
  return { w, h, soft, x, y }
}

interface Long { at: number; slope: number; seen: Float32Array }   // position in the middle of the photo; seen: running count of the points where the edge shows
const LEAN = 0.34           // about 19°

interface Ways { xx: Float32Array; yy: Float32Array; xy: Float32Array }

/** Which way the colour changes around each pixel, averaged over seven by seven. */
function ways({ w, h, soft }: Maps): Ways {
  const mean = (at: (i: number) => number) => {
    const raw = new Float32Array(w * h), rows = new Float32Array(w * h), out = new Float32Array(w * h)
    for (let y = 1; y < h - 1; y++) for (let x = 1; x < w - 1; x++) raw[y * w + x] = at((y * w + x) * 3)
    for (let y = 0; y < h; y++) { let sum = 0; for (let x = 0; x < w; x++) { sum += raw[y * w + x] - (x > 6 ? raw[y * w + x - 7] : 0); if (x > 2) rows[y * w + x - 3] = sum } }
    for (let x = 0; x < w; x++) { let sum = 0; for (let y = 0; y < h; y++) { sum += rows[y * w + x] - (y > 6 ? rows[(y - 7) * w + x] : 0); if (y > 2) out[(y - 3) * w + x] = sum } }
    return out
  }
  const each = (i: number, a: number, b: number) => { let sum = 0; for (let c = 0; c < 3; c++) sum += (soft[i + a + c] - soft[i - a + c]) * (soft[i + b + c] - soft[i - b + c]); return sum }
  return { xx: mean(i => each(i, 3, 3)), yy: mean(i => each(i, 3 * w, 3 * w)), xy: mean(i => each(i, 3, 3 * w)) }
}

/** Long straight changes of colour, best first. upright: from top to bottom, otherwise from left to right. */
function longLines(maps: Maps, way: Ways, upright: boolean, count: number): Long[] {
  const { w, h } = maps, across = upright ? way.xx : way.yy, map = upright ? maps.x : maps.y, limit = upright ? w : h, span = upright ? h : w, middle = span / 2
  const index = (t: number, p: number) => upright ? t * w + p : p * w + t
  const step = upright ? 1 : w
  const slopes = 69, unit = 2 * LEAN / (slopes - 1), pad = Math.ceil(LEAN * middle), size = limit + 2 * pad
  const lean = new Float32Array(w * h).fill(9), votes = new Float32Array(slopes * size)
  const used = new Uint8Array(w * h)
  const vote = (i: number, t: number, p: number, sign: number) => {
    const m = lean[i], weight = sign * (0.5 + 0.5 * Math.min(1, map[i] / STRONG)), from = Math.max(0, Math.ceil((m - 0.08 + LEAN) / unit)), to = Math.min(slopes - 1, Math.floor((m + 0.08 + LEAN) / unit))
    for (let s = from; s <= to; s++) votes[s * size + Math.round(p - (s * unit - LEAN) * (t - middle)) + pad] += weight
  }
  // where the colour changes most across the line, and which way the edge runs there
  for (let t = 2; t < span - 2; t++) for (let p = 3; p < limit - 3; p++) {
    const i = index(t, p), v = map[i]
    if (v < FAINT || v < map[i - step] || v < map[i + step] || v < map[i - 2 * step] || v <= map[i + 2 * step]) continue
    const m = -way.xy[i] / Math.max(1, across[i])
    if (Math.abs(m) > LEAN + 0.12) continue
    lean[i] = m; vote(i, t, p, 1)
  }
  const found: Long[] = []
  while (found.length < count) {
    let top = span * 0.16, cell = -1
    for (let o = 1; o < votes.length - 1; o++) if (votes[o] * 2 + votes[o - 1] + votes[o + 1] > top * 2) { top = votes[o] + (votes[o - 1] + votes[o + 1]) / 2; cell = o }
    if (cell < 0) break
    const at = cell % size - pad, slope = Math.floor(cell / size) * unit - LEAN, seen = new Float32Array(span + 1)
    for (let t = 0; t < span; t++) {
      const p = Math.round(at + slope * (t - middle)); let hit = 0
      for (let q = Math.max(0, p - 2); q <= Math.min(limit - 1, p + 2); q++) {
        const i = index(t, q); if (Math.abs(lean[i] - slope) > 0.22) continue
        hit = 1; if (!used[i]) { used[i] = 1; vote(i, t, q, -1) }   // a line is found once
      }
      seen[t + 1] = seen[t] + hit
    }
    found.push({ at, slope, seen })
  }
  return found
}

interface Shape { score: number; corners: Point[]; mean: number; least: number; more: number; area: number; ratio: number; step: number; weak: number; on: number }

/** How clearly the colour differs between the two sides of an edge, 0–1; corners in clockwise order, so the card is on the right. */
function step({ w, h, soft }: Maps, from: Point, to: Point): number {
  const length = Math.hypot(to[0] - from[0], to[1] - from[1]), ux = (to[0] - from[0]) / length, uy = (to[1] - from[1]) / length, parts = 12
  let sum = 0
  for (let part = 0; part < parts; part++) {
    const diff = [0, 0, 0]; let n = 0
    for (let i = 0; i < 5; i++) for (const d of [3, 5, 7, 9]) {
      const along = 4 + (length - 8) * (part + (i + 0.5) / 5) / parts, x = from[0] + ux * along, y = from[1] + uy * along
      const ox = Math.round(x + uy * d), oy = Math.round(y - ux * d), ix = Math.round(x - uy * d), iy = Math.round(y + ux * d)
      if (ox < 0 || oy < 0 || ox >= w || oy >= h || ix < 0 || iy < 0 || ix >= w || iy >= h) continue
      const o = (oy * w + ox) * 3, k = (iy * w + ix) * 3; n++
      for (let c = 0; c < 3; c++) diff[c] += soft[o + c] - soft[k + c]
    }
    if (n) sum += Math.min(1, (Math.abs(diff[0]) + Math.abs(diff[1]) + Math.abs(diff[2])) / n / 45)
  }
  return sum / parts
}

/** Is a inside b, all round and near its edge? */
function within(a: Shape, b: Shape): boolean {
  const size = Math.sqrt(b.area)
  return b.corners.every((p, i) => {
    const q = b.corners[(i + 1) % 4], long = Math.hypot(q[0] - p[0], q[1] - p[1])
    return [a.corners[i], a.corners[(i + 1) % 4]].every(c => { const d = ((q[0] - p[0]) * (c[1] - p[1]) - (q[1] - p[1]) * (c[0] - p[0])) / long; return d > -3 && d < long * 0.2 * Math.max(1, size) })
  })
}

/** A frame exactly parallel to the rim, as wide on one side as on the other, is part of the picture: no hand holds a camera like that. */
function printed({ corners: [a, b, c, d] }: Shape, w: number, h: number): boolean {
  const even = (...v: number[]) => Math.max(...v) - Math.min(...v) < 2.5
  return even(a[0], d[0]) && even(b[0], c[0]) && even(a[1], b[1]) && even(c[1], d[1]) && Math.abs(a[0] - (w - b[0])) < w * 0.012 && Math.abs(a[1] - (h - d[1])) < h * 0.012
}

/** The corners once each side is moved to where the colour changes most: the lines above are a pixel or so apart. */
function settle({ w, h, x, y }: Maps, corners: Point[]): Point[] {
  const sides = corners.map((from, i): [Point, Point] => {
    const to = corners[(i + 1) % 4], map = i % 2 ? x : y, limit = i % 2 ? w : h   // top and bottom move up and down, left and right sideways
    let best: [number, number] = [0, 0], top = -1
    for (let a = -3; a <= 3; a += 0.5) for (let b = -3; b <= 3; b += 0.5) {
      let sum = 0
      for (let n = 0; n < 80; n++) {
        const f = 0.04 + 0.92 * n / 79, off = a + (b - a) * f, px = from[0] + (to[0] - from[0]) * f + (i % 2 ? off : 0), py = from[1] + (to[1] - from[1]) * f + (i % 2 ? 0 : off)
        const p = i % 2 ? px : py, low = Math.floor(p), part = p - low, t = Math.round(i % 2 ? py : px)
        if (low < 0 || low > limit - 2 || t < 0 || t >= (i % 2 ? h : w)) continue
        const one = i % 2 ? t * w + low : low * w + t, two = one + (i % 2 ? 1 : w)
        sum += Math.sqrt(map[one] * (1 - part) + map[two] * part)
      }
      if (sum > top) { top = sum; best = [a, b] }
    }
    const [a, b] = best
    return i % 2 ? [[from[0] + a, from[1]], [to[0] + b, to[1]]] : [[from[0], from[1] + a], [to[0], to[1] + b]]
  })
  return sides.map(([c, d], i): Point => {   // where this side meets the one before
    const [a, b] = sides[(i + 3) % 4], n = (b[0] - a[0]) * (d[1] - c[1]) - (b[1] - a[1]) * (d[0] - c[0]), f = ((c[0] - a[0]) * (d[1] - c[1]) - (c[1] - a[1]) * (d[0] - c[0])) / n
    return [a[0] + (b[0] - a[0]) * f, a[1] + (b[1] - a[1]) * f]
  })
}

/** The card's corners without being told where it is: of all four-sided shapes with a card's proportions the one whose outline shows nearly all the way round. */
export function outline(maps: Maps): Point[] | null {
  const { w, h } = maps, way = ways(maps), us = longLines(maps, way, true, 44), vs = longLines(maps, way, false, 44)
  const cross = (u: Long, v: Long): Point => { const y = (v.at + v.slope * (u.at - u.slope * h / 2 - w / 2)) / (1 - u.slope * v.slope); return [u.at + u.slope * (y - h / 2), y] }
  const at = us.map(u => vs.map(v => cross(u, v)))
  const part = (l: Long, from: number, to: number) => { const a = Math.max(0, Math.min(l.seen.length - 1, Math.round(from))), b = Math.max(0, Math.min(l.seen.length - 1, Math.round(to))); return b - a < 3 ? 0 : (l.seen[b] - l.seen[a]) / (b - a) }
  const shapes: Shape[] = []
  for (let i = 0; i < us.length; i++) for (let j = 0; j < us.length; j++) {
    if (us[j].at - us[i].at < w * 0.2 || Math.abs(us[i].slope - us[j].slope) > 0.16) continue
    for (let k = 0; k < vs.length; k++) {
      const a = at[i][k], b = at[j][k]
      if (a[0] < -3 || a[1] < -3 || b[0] > w + 3 || b[1] < -3 || a[1] > h || b[1] > h) continue
      const top = part(vs[k], a[0] + 4, b[0] - 4); if (top < 0.5) continue
      for (let l = 0; l < vs.length; l++) {
        if (vs[l].at - vs[k].at < h * 0.2 || Math.abs(vs[k].slope - vs[l].slope) > 0.16) continue
        const c = at[j][l], d = at[i][l]
        if (c[0] > w + 3 || c[1] > h + 3 || d[0] < -3 || d[1] > h + 3) continue
        if (Math.abs((us[i].slope + us[j].slope) + (vs[k].slope + vs[l].slope)) > 0.2) continue   // corners about square
        const bottom = part(vs[l], d[0] + 4, c[0] - 4); if (bottom < 0.5) continue
        const left = part(us[i], a[1] + 4, d[1] - 4); if (left < 0.5) continue
        const right = part(us[j], b[1] + 4, c[1] - 4); if (right < 0.5) continue
        const wide = (Math.hypot(b[0] - a[0], b[1] - a[1]) + Math.hypot(c[0] - d[0], c[1] - d[1])) / 2, tall = (Math.hypot(d[0] - a[0], d[1] - a[1]) + Math.hypot(c[0] - b[0], c[1] - b[1])) / 2
        const ratio = Math.max(wide, tall) / Math.min(wide, tall); if (ratio < 1.27 || ratio > 1.76) continue
        // a card's edge ends at its corners; a line that goes on is something else
        const more = (part(us[i], a[1] - tall * 0.08, a[1] - 4) + part(us[i], d[1] + 4, d[1] + tall * 0.08) + part(us[j], b[1] - tall * 0.08, b[1] - 4) + part(us[j], c[1] + 4, c[1] + tall * 0.08)
          + part(vs[k], a[0] - wide * 0.08, a[0] - 4) + part(vs[k], b[0] + 4, b[0] + wide * 0.08) + part(vs[l], d[0] - wide * 0.08, d[0] - 4) + part(vs[l], c[0] + 4, c[0] + wide * 0.08)) / 8
        const mean = (top + bottom + left + right) / 4, least = Math.min(top, bottom, left, right), area = wide * tall / (w * h)
        const score = mean + 0.5 * least - 0.35 * more + 0.3 * Math.sqrt(area) - 0.25 * Math.max(0, Math.abs(ratio - 1.52) - 0.14)
        if (score > 0.9) shapes.push({ score, corners: [a, b, c, d], mean, least, more, area, ratio, step: 0, weak: 0, on: 0 })
      }
    }
  }
  // the best of them looked at again: colours next to the outline, averaged along it, differ between card and table; a pattern's do not
  const first = shapes.sort((a, b) => b.score - a.score).slice(0, 400)
  for (const shape of first) {
    const sides = shape.corners.map((p, i) => step(maps, p, shape.corners[(i + 1) % 4]))
    shape.step = (sides[0] + sides[1] + sides[2] + sides[3]) / 4; shape.weak = Math.min(...sides)
    // … and does the colour go on changing beyond the corners?
    const reach = (a: Point, b: Point): number => { const e: Point = [b[0] + (b[0] - a[0]) * 0.1, b[1] + (b[1] - a[1]) * 0.1]; return e[0] < 0 || e[1] < 0 || e[0] > w || e[1] > h ? 0 : step(maps, b, e) }
    shape.on = shape.corners.reduce((sum, p, i) => { const q = shape.corners[(i + 1) % 4]; return sum + reach(p, q) + reach(q, p) }, 0) / 8
    shape.score += 0.8 * shape.step + 0.5 * shape.weak
  }
  first.sort((a, b) => b.score - a.score)
  let best = first[0]
  if (!best) return null
  // a frame printed on the card lies inside its edge: take the outer outline when it shows as clearly
  const inner = best, clear = (o: Shape, slack: number, more: number) => o.mean > inner.mean - slack && o.least > inner.least - 2 * slack && o.step > inner.step - slack && o.weak > inner.weak - 2 * slack && o.more < inner.more + more
  for (const o of first) if (o.area > best.area * 1.03 && (clear(o, 0.05, 0.05) || clear(o, 0.03, 0.3)) && within(inner, o)) best = o
  // sure enough to cut? A photo left whole does less harm than a card cut wrongly
  if (best.area < 0.11 || best.mean < 0.8 || best.step < 0.88 || best.weak < 0.6 || best.more > (best.mean > 0.95 ? 0.4 : 0.26) || printed(best, w, h)) return null
  return settle(maps, best.corners).map(([x, y]): Point => [clamp(x / w, 0, 1), clamp(y / h, 0, 1)])
}
