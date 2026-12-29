// Draws the Home Screen icons (public/assets/app-icon-*.png) from the shapes of public/assets/qsl-logo.svg: a full square
// without rounded corners, because the phone cuts the corners itself. Run by hand after the logo changes:
//   node web/scripts/app-icons.mjs
import { writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { crc32, deflateSync } from 'node:zlib'

const blue = [0x14, 0x9f, 0xe6], white = [255, 255, 255], line = [0x08, 0x73, 0xb1]
// distances in logo units (48 × 48) from a point to a shape; negative inside
const segment = (x, y, ax, ay, bx, by) => {
  const t = Math.max(0, Math.min(1, ((x - ax) * (bx - ax) + (y - ay) * (by - ay)) / ((bx - ax) ** 2 + (by - ay) ** 2)))
  return Math.hypot(x - ax - t * (bx - ax), y - ay - t * (by - ay))
}
const polyline = (width, ...points) => (x, y) => Math.min(...points.slice(1).map((b, i) => segment(x, y, ...points[i], ...b))) - width / 2
const box = (left, top, width, height, r) => (x, y) => {
  const dx = Math.abs(x - left - width / 2) - width / 2 + r, dy = Math.abs(y - top - height / 2) - height / 2 + r
  return Math.hypot(Math.max(dx, 0), Math.max(dy, 0)) + Math.min(Math.max(dx, dy), 0) - r
}
// the upper arc between two points at the same height (x from–to, y), as in the logo's radio waves
const arc = (width, from, to, y0, r) => {
  const cx = (from + to) / 2, cy = y0 + Math.sqrt(r * r - ((to - from) / 2) ** 2)
  return polyline(width, ...Array.from({ length: 65 }, (_, i) => {
    const a = Math.atan2(y0 - cy, from - cx) + (Math.atan2(y0 - cy, to - cx) - Math.atan2(y0 - cy, from - cx)) * i / 64
    return [cx + r * Math.cos(a), cy + r * Math.sin(a)]
  }))
}
const shapes = [
  [box(8.5, 21, 31, 19, 3), white],
  [polyline(2.2, [10, 23], [24, 33], [38, 23]), line], [polyline(2.2, [10, 38], [19, 30]), line], [polyline(2.2, [38, 38], [29, 30]), line],
  [arc(2.5, 14, 34, 12, 14), white], [arc(2.5, 18, 30, 16, 8.4), white],
  [(x, y) => Math.hypot(x - 24, y - 19) - 1.6, white],
]

const chunk = (type, body) => {
  const size = Buffer.alloc(4), sum = Buffer.alloc(4), data = Buffer.concat([Buffer.from(type), body])
  size.writeUInt32BE(body.length); sum.writeUInt32BE(crc32(data)); return Buffer.concat([size, data, sum])
}
function png(size, scale) {
  const unit = size / 48 * scale, offset = (size - 48 * unit) / 2, row = size * 3 + 1, raw = Buffer.alloc(row * size)
  for (let py = 0; py < size; py++) for (let px = 0; px < size; px++) {
    const x = (px + 0.5 - offset) / unit, y = (py + 0.5 - offset) / unit
    let colour = blue
    for (const [distance, ink] of shapes) {
      const cover = Math.min(1, Math.max(0, 0.5 - distance(x, y) * unit))
      if (cover) colour = colour.map((c, i) => c + (ink[i] - c) * cover)
    }
    for (let i = 0; i < 3; i++) raw[py * row + 1 + px * 3 + i] = Math.round(colour[i])
  }
  const head = Buffer.alloc(13); head.writeUInt32BE(size, 0); head.writeUInt32BE(size, 4); head[8] = 8; head[9] = 2
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', head), chunk('IDAT', deflateSync(raw, { level: 9 })), chunk('IEND', Buffer.alloc(0))])
}
// 180: iPhone and iPad. 192 / 512: the web app manifest; Android may cut a circle out of them, so the drawing is smaller.
for (const [size, scale] of [[180, 1], [192, 0.84], [512, 0.84]]) {
  const file = fileURLToPath(new URL(`../../public/assets/app-icon-${size}.png`, import.meta.url)), data = png(size, scale)
  writeFileSync(file, data); console.log(`app-icon-${size}.png ${data.length} bytes`)
}
