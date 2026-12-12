<script setup lang="ts">
// 3D globe of the QSO map: orthographic projection on a canvas (d3-geo), land outlines from Natural Earth
// (world-atlas, bundled), dots sized by QSO count with great-circle paths from the station (layer "lines"), the dots
// alone ("dots"), or the QSO heat with small dots ("heat", drawn by lib/heat). Drag or arrow keys turn it, the wheel
// or +/- zoom; hovering a dot names the square. Colours follow the theme.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { geoDistance, geoGraticule10, geoOrthographic, geoPath, type GeoPermissibleObjects } from 'd3-geo'
import { feature } from 'topojson-client'
import type { GeometryCollection, Topology } from 'topojson-specification'
import land110 from 'world-atlas/land-110m.json'
import { t } from '@/lib/i18n'
import { drawHeat, heatReference, heatWeight } from '@/lib/heat'

export interface GlobePoint { grid: string; lat: number; lng: number; qsos: number; label: string }
export type GlobeLayer = 'dots' | 'lines' | 'heat'
const props = withDefaults(defineProps<{ points: GlobePoint[]; origin: [number, number] | null; layer?: GlobeLayer }>(), { layer: 'lines' })

const canvas = ref<HTMLCanvasElement>(), box = ref<HTMLElement>()
const tip = ref<{ x: number; y: number; text: string } | null>(null)
const topology = land110 as unknown as Topology<{ land: GeometryCollection }>
const land = feature(topology, topology.objects.land) as GeoPermissibleObjects
const graticule = geoGraticule10()
const sphere = { type: 'Sphere' } as GeoPermissibleObjects
let rotation: [number, number] = [0, 0], zoom = 1, size = 0, frame = 0

const startRotation = (): [number, number] => (props.origin ? [-props.origin[1], -props.origin[0] * 0.6] : [-110, -25])
const maxCount = computed(() => Math.max(1, ...props.points.map(p => p.qsos)))
const radius = (qsos: number) => (props.layer === 'heat' ? 2 : 2 + 6 * Math.sqrt(qsos / maxCount.value))   // small dots over the heat

function colours() {
  const css = getComputedStyle(document.documentElement), v = (name: string, fallback: string) => css.getPropertyValue(name).trim() || fallback
  return { ocean: v('--muted', '#eef2f5'), land: v('--accent', '#dfe5ea'), line: v('--border', '#d0d7de'), point: v('--primary', '#2563eb'), text: v('--muted-foreground', '#667'), card: v('--card', '#fff') }
}
function projection() {
  return geoOrthographic().scale((size / 2 - 4) * zoom).translate([size / 2, size / 2]).rotate(rotation).clipAngle(90).precision(0.3)
}
function draw() {
  frame = 0
  const el = canvas.value
  if (!el || !size) return
  const ratio = window.devicePixelRatio || 1, ctx = el.getContext('2d')!
  ctx.setTransform(ratio, 0, 0, ratio, 0, 0); ctx.clearRect(0, 0, size, size)
  const p = projection(), path = geoPath(p, ctx), c = colours()
  ctx.beginPath(); path(sphere); ctx.fillStyle = c.ocean; ctx.fill()
  ctx.beginPath(); path(graticule); ctx.strokeStyle = c.line; ctx.lineWidth = 0.5; ctx.stroke()
  ctx.beginPath(); path(land); ctx.fillStyle = c.land; ctx.fill(); ctx.strokeStyle = c.line; ctx.lineWidth = 0.75; ctx.stroke()
  const centre = p.invert!([size / 2, size / 2])!, front = (point: GlobePoint) => geoDistance([point.lng, point.lat], centre) <= Math.PI / 2
  if (props.layer === 'heat') {
    // blob of about 6° of arc, kept on the sphere
    const spots = props.points.filter(front).map(point => { const [x, y] = p([point.lng, point.lat])!; return { x, y, weight: heatWeight(point.qsos) } })
    ctx.save(); ctx.beginPath(); path(sphere); ctx.clip()
    drawHeat(ctx, size, size, spots, { radius: Math.max(14, Math.min(80, 6 * p.scale() * Math.PI / 180)), reference: heatReference(maxCount.value), surface: document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light' })
    ctx.restore()
  }
  if (props.origin && props.layer === 'lines') {
    // great-circle paths, one stroke for all of them
    ctx.beginPath()
    for (const point of props.points) path({ type: 'LineString', coordinates: [[props.origin[1], props.origin[0]], [point.lng, point.lat]] } as GeoPermissibleObjects)
    ctx.globalAlpha = 0.35; ctx.strokeStyle = c.point; ctx.lineWidth = 1; ctx.stroke(); ctx.globalAlpha = 1
  }
  const heat = props.layer === 'heat'
  for (const point of props.points) {
    if (!front(point)) continue   // far side
    const [x, y] = p([point.lng, point.lat])!
    ctx.beginPath(); ctx.arc(x, y, radius(point.qsos), 0, Math.PI * 2)
    // ring keeps overlapping dots apart; over the heat the dots are small, in the card colour, so the heat around them reads
    ctx.fillStyle = heat ? c.card : c.point; ctx.fill(); ctx.strokeStyle = heat ? c.point : c.card; ctx.lineWidth = heat ? 0.75 : 1.5; ctx.stroke()
  }
  if (props.origin && geoDistance([props.origin[1], props.origin[0]], centre) <= Math.PI / 2) {
    const [x, y] = p([props.origin[1], props.origin[0]])!
    ctx.beginPath(); ctx.arc(x, y, 5, 0, Math.PI * 2); ctx.fillStyle = c.card; ctx.fill(); ctx.strokeStyle = c.point; ctx.lineWidth = 2.5; ctx.stroke()
  }
  ctx.beginPath(); path(sphere); ctx.strokeStyle = c.line; ctx.lineWidth = 1; ctx.stroke()
}
const redraw = () => { if (!frame) frame = requestAnimationFrame(draw) }

function resize() {
  const el = canvas.value, holder = box.value
  if (!el || !holder) return
  size = Math.max(240, Math.min(holder.clientWidth, 720))
  const ratio = window.devicePixelRatio || 1
  el.width = Math.round(size * ratio); el.height = Math.round(size * ratio); el.style.width = el.style.height = size + 'px'
  redraw()
}

// ---- interaction: drag / keys turn, wheel / keys zoom, hover names the nearest dot ----
let drag: { x: number; y: number; r: [number, number] } | null = null
function down(event: PointerEvent) { drag = { x: event.clientX, y: event.clientY, r: [...rotation] }; canvas.value?.setPointerCapture(event.pointerId); tip.value = null }
function move(event: PointerEvent) {
  if (drag) {
    const k = 0.35 / zoom
    rotation = [drag.r[0] + (event.clientX - drag.x) * k, Math.max(-90, Math.min(90, drag.r[1] - (event.clientY - drag.y) * k))]
    redraw(); return
  }
  const rect = canvas.value!.getBoundingClientRect(), x = event.clientX - rect.left, y = event.clientY - rect.top
  const p = projection(), centre = p.invert!([size / 2, size / 2])!
  let best: GlobePoint | null = null, bestDistance = 10
  for (const point of props.points) {
    if (geoDistance([point.lng, point.lat], centre) > Math.PI / 2) continue
    const [px, py] = p([point.lng, point.lat])!, d = Math.hypot(px - x, py - y) - radius(point.qsos)
    if (d < bestDistance) { best = point; bestDistance = d }
  }
  const holder = box.value!.getBoundingClientRect()   // the tip is placed in the (wider) wrapper
  tip.value = best ? { x: event.clientX - holder.left, y: event.clientY - holder.top, text: best.label } : null
}
function up() { drag = null }
function wheel(event: WheelEvent) { event.preventDefault(); setZoom(zoom * (event.deltaY < 0 ? 1.15 : 1 / 1.15)) }
function setZoom(value: number) { zoom = Math.max(0.8, Math.min(8, value)); redraw() }
function key(event: KeyboardEvent) {
  const step = 10 / zoom, moves: Record<string, () => void> = {
    ArrowLeft: () => { rotation = [rotation[0] + step, rotation[1]] }, ArrowRight: () => { rotation = [rotation[0] - step, rotation[1]] },
    ArrowUp: () => { rotation = [rotation[0], Math.max(-90, rotation[1] - step)] }, ArrowDown: () => { rotation = [rotation[0], Math.min(90, rotation[1] + step)] },
    '+': () => setZoom(zoom * 1.25), '=': () => setZoom(zoom * 1.25), '-': () => setZoom(zoom / 1.25), Home: () => reset(),
  }
  if (!moves[event.key]) return
  event.preventDefault(); moves[event.key](); redraw()
}
function reset() { rotation = startRotation(); zoom = 1; redraw() }
defineExpose({ reset, zoomIn: () => setZoom(zoom * 1.25), zoomOut: () => setZoom(zoom / 1.25) })

let observer: ResizeObserver | null = null, themeObserver: MutationObserver | null = null
onMounted(() => {
  rotation = startRotation(); resize()
  observer = new ResizeObserver(resize); if (box.value) observer.observe(box.value)
  themeObserver = new MutationObserver(redraw); themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-theme', 'style'] })
})
onBeforeUnmount(() => { observer?.disconnect(); themeObserver?.disconnect(); if (frame) cancelAnimationFrame(frame) })
watch(() => [props.points, props.layer], redraw)
watch(() => props.origin, () => { rotation = startRotation(); redraw() })
</script>

<template>
  <div ref="box" class="relative flex justify-center">
    <canvas
      id="qsoGlobe" ref="canvas" tabindex="0" role="img" class="cursor-grab touch-none rounded-full outline-none focus-visible:ring-2 focus-visible:ring-ring active:cursor-grabbing"
      :aria-label="t('3D 地球：拖动或用方向键转动，滚轮或 + / - 缩放')" :data-points="points.length" :data-layer="layer"
      @pointerdown="down" @pointermove="move" @pointerup="up" @pointercancel="up" @pointerleave="tip = null" @wheel="wheel" @keydown="key"
    />
    <div v-if="tip" class="pointer-events-none absolute z-10 rounded-md border bg-popover px-2 py-1 text-xs whitespace-pre text-popover-foreground shadow-md" :style="{ left: tip.x + 12 + 'px', top: tip.y + 12 + 'px' }">{{ tip.text }}</div>
  </div>
</template>
