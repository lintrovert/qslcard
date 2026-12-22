<script setup lang="ts">
// QSO map: the QSOs of the site's log that have a grid square, grouped by 4-character square — as a flat map (Leaflet,
// Maidenhead overlay) or a 3D globe. Layers on both: circles sized by QSO count, the same with routes from the station
// (great circles on the globe), or the QSO heat (lib/heat) with small dots; the choice is remembered.
// Filters: call sign, station, band, mode, UTC range. Tiles follow the QSO map's own setting or the shared default.
// The squares are also listed in a table, and the QSOs themselves in the LogBook's QSO log right under the map (same filters).
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { CircleDot, Flame, Globe2, Grid3x3, LocateFixed, Map as MapIcon, Minus, Plus, RotateCcw, Search, Spline } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { language, t } from '@/lib/i18n'
import { createBaseMap, labelStation, loadMapLibraries, w, type Leaflet, type MapSettings } from '@/lib/maps'
import { createHeatLayer, heatGradient, heatReference, heatWeight } from '@/lib/heat'
import { theme } from '@/lib/site'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import DateTimeParts from '@/components/DateTimeParts.vue'
import { control } from '@/components/ui/control'
import type { GlobeLayer, GlobePoint } from '@/components/maps/GlobeView.vue'
import LogbookPage from '@/pages/LogbookPage.vue'
import { stationLabel } from '@/lib/stations'

const GlobeView = defineAsyncComponent(() => import('@/components/maps/GlobeView.vue'))   // d3 + land outlines load only for the globe

interface Square { grid: string; qsos: number; calls: number; confirmed: number; last: string; bands: string[]; call_list: string[] }
interface Payload { configured: boolean; map: MapSettings; origin_grid: string; squares?: Square[]; truncated?: boolean; total?: number; located?: number; bands?: string[]; modes?: string[]; stations?: { id: number; callsign: string; name: string }[] }

const remembered = (key: string) => { try { return localStorage.getItem(key) } catch { return null } }
const remember = (key: string, value: string) => { try { localStorage.setItem(key, value) } catch { /* not remembered */ } }
const view = ref<'map' | 'globe'>(remembered('qsl_qso_map_view') === 'globe' ? 'globe' : 'map')
const layers: { value: GlobeLayer; id: string; label: string; icon: typeof Spline }[] = [
  { value: 'dots', id: 'qsoMapDots', label: '圆点', icon: CircleDot }, { value: 'lines', id: 'qsoMapLines', label: '连线', icon: Spline }, { value: 'heat', id: 'qsoMapHeat', label: '热力图', icon: Flame }]
const layer = ref<GlobeLayer>(layers.find(l => l.value === remembered('qsl_qso_map_layer'))?.value || 'lines')
const filters = reactive({ keyword: '', station: '', band: '', mode: '', since: '', until: '' })
const applied = ref({ ...filters })   // the query the map shows: the log under it follows this, not half-typed fields
const data = ref<Payload | null>(null), loading = ref(true), error = ref(''), mapError = ref('')
const showGrid = ref(false)
const form = ref<HTMLFormElement>(), mapEl = ref<HTMLElement>(), globe = ref<{ reset(): void; zoomIn(): void; zoomOut(): void }>()

// bands in wavelength order (longest first), whatever order the log has them in
const metres = (band: string) => { const m = /^([\d.]+)(mm|cm|m)$/i.exec(band); return m ? Number(m[1]) / ({ mm: 1000, cm: 100, m: 1 } as Record<string, number>)[m[2].toLowerCase()] : 0 }
const bands = computed(() => [...(data.value?.bands || [])].sort((a, b) => metres(b) - metres(a)))
const squares = computed(() => data.value?.squares || [])
const located = (grid: string) => (w.QslGrid ? w.QslGrid.center(grid) : null)
const label = (square: Square) => `${square.grid} · ${t('{0} 条 QSO', [square.qsos])} · ${square.call_list.slice(0, 3).join(' ')}${square.calls > 3 ? ' …' : ''}`
const points = computed<GlobePoint[]>(() => squares.value.flatMap(square => { const p = located(square.grid); return p ? [{ grid: square.grid, lat: p[0], lng: p[1], qsos: square.qsos, label: label(square) }] : [] }))
const origin = computed<[number, number] | null>(() => (data.value ? located(data.value.origin_grid) : null))
const heatSpots = computed(() => points.value.map(p => ({ lat: p.lat, lng: p.lng, weight: heatWeight(p.qsos) })))
const heatFull = computed(() => heatReference(Math.max(1, ...squares.value.map(s => s.qsos))))
const legend = computed(() => heatGradient(view.value === 'globe' ? theme.value : 'light'))   // the flat map's tiles are light in both themes
const statusLine = computed(() => {
  if (loading.value) return t('正在读取')
  if (error.value) return t(error.value)
  const d = data.value
  if (!d) return ''
  if (!squares.value.length) return t('没有符合条件且带网格的 QSO。')
  return t('{0} 个网格，{1} 条 QSO（共 {2} 条，其余没有网格）', [squares.value.length, d.located ?? 0, d.total ?? 0]) + (d.truncated ? ' · ' + t('只显示 QSO 最多的 {0} 个网格', [squares.value.length]) : '')
})

// ---- flat map ----
let map: Leaflet, gridLayer: Leaflet, station: Leaflet, circles: Leaflet, lines: Leaflet, heat: Leaflet, renderer: Leaflet
const expose = () => Object.assign(window, { qsoMap: map || null, qsoCircles: map ? circles : null, qsoLines: map ? lines : null, qsoHeat: map ? heat : null })   // for tests; cleared with the map
const primary = () => getComputedStyle(document.documentElement).getPropertyValue('--primary').trim() || '#2563eb'
function popup(square: Square) {
  const box = document.createElement('div'); box.className = 'qsl-map-popup qso-map-popup'
  const line = (tag: string, value: string) => { const n = document.createElement(tag); n.textContent = value; box.append(n) }
  line('strong', square.grid)
  line('p', t('{0} 条 QSO，{1} 个呼号，{2} 条已确认', [square.qsos, square.calls, square.confirmed]))
  if (square.bands.length) line('p', [...square.bands].sort((a, b) => metres(b) - metres(a)).join(' · '))
  line('p', t('最近通联 {0} UTC', [square.last.slice(0, 16)]))
  line('p', square.call_list.join(' ') + (square.calls > square.call_list.length ? ' …' : ''))
  return box
}
function setupMap() {
  if (!mapEl.value || !data.value) return
  if (map) map.remove()
  ;({ map, gridLayer, origin: station } = createBaseMap(mapEl.value, data.value.map, located(data.value.origin_grid) ? data.value.origin_grid : 'OM89XP',
    { grid: showGrid.value, stationLabel: t('台站位置'), onTileError: () => { mapError.value = '地图底图加载失败，请检查地图服务地址、密钥及域名授权。' } }))
  renderer = w.L.canvas({ padding: 0.5 })   // thousands of squares: one canvas instead of SVG nodes
  lines = w.L.layerGroup(); circles = w.L.layerGroup().addTo(map)
  heat = createHeatLayer(w.L, () => heatSpots.value, () => heatFull.value)
  showLayer()
}
// routes and heat follow the layer choice (the circles are always there, small over the heat)
function showLayer() {
  for (const [group, on] of [[lines, layer.value === 'lines'], [heat, layer.value === 'heat']] as const) {
    if (on && !map.hasLayer(group)) group.addTo(map)
    else if (!on && map.hasLayer(group)) map.removeLayer(group)
  }
}
function renderMap() {
  if (!map) return
  const L = w.L, colour = primary(), from = origin.value, max = Math.max(1, ...squares.value.map(s => s.qsos)), small = layer.value === 'heat'
  circles.clearLayers(); lines.clearLayers()
  renderer.options.tolerance = small ? 6 : 0   // the small dots get a larger hit area
  for (const square of squares.value) {
    const point = located(square.grid)
    if (!point) continue
    if (from) L.polyline([from, point], { renderer, interactive: false, color: colour, weight: 1, opacity: 0.3 }).addTo(lines)
    L.circleMarker(point, small ? { renderer, radius: 2, color: '#0e3d7e', weight: 0.75, opacity: 0.7, fillColor: '#fff', fillOpacity: 1 } : { renderer, radius: 4 + 10 * Math.sqrt(square.qsos / max), color: '#fff', weight: 1.5, fillColor: colour, fillOpacity: 0.85 })
      .bindPopup(() => popup(square), { maxWidth: 280 }).bindTooltip(label(square), { direction: 'top' }).addTo(circles)
  }
  if (map.hasLayer(heat)) heat.redraw()
  expose()
}
function fitAll() {
  if (!map) return
  const all = [origin.value, ...squares.value.map(s => located(s.grid))].filter(Boolean)
  if (all.length > 1) map.fitBounds(w.L.latLngBounds(all), { padding: [24, 40], maxZoom: 6, animate: false })
}
const goHome = () => { if (map && origin.value) map.setView(origin.value, 6) }
watch(showGrid, on => { if (!map) return; if (on) gridLayer.addTo(map); else map.removeLayer(gridLayer) })
watch(layer, value => { remember('qsl_qso_map_layer', value); if (map) { showLayer(); renderMap() } })
watch(language, () => labelStation(station, t('台站位置')))
watch(view, async value => {
  remember('qsl_qso_map_view', value)
  if (value === 'map' && data.value) { await nextTick(); setupMap(); renderMap(); fitAll() }
  else if (value === 'globe' && map) { map.remove(); map = null; expose() }
})

async function load() {
  if (form.value && !form.value.reportValidity()) return   // a half-typed date says so instead of being ignored
  loading.value = true; error.value = ''
  const query = new URLSearchParams()
  if (filters.keyword.trim()) query.set('keyword', filters.keyword.trim())
  if (filters.station) query.set('station_id', filters.station)
  if (filters.band) query.set('band', filters.band)
  if (filters.mode) query.set('mode', filters.mode)
  if (filters.since) query.set('qso_since', filters.since)
  if (filters.until) query.set('qso_until', filters.until)
  applied.value = { ...filters, keyword: filters.keyword.trim() }
  try {
    const [payload] = await Promise.all([api<Payload>('/qso-map.php?' + query, { cache: 'no-store' }), loadMapLibraries()])
    const first = !data.value
    data.value = payload
    loading.value = false
    await nextTick()
    if (view.value === 'map') { if (first || !map) setupMap(); renderMap(); fitAll() }
  } catch (err) { error.value = (err as Error).message }
  finally { loading.value = false }
}
onMounted(load)
onBeforeUnmount(() => { map?.remove(); map = null; expose() })
</script>

<template>
  <div class="mx-auto grid max-w-7xl gap-4">
    <form id="qsoMapFilter" ref="form" class="grid gap-3 rounded-xl border bg-card p-4 shadow-xs sm:grid-cols-2 lg:grid-cols-4" novalidate @submit.prevent="load">
      <Field :label="t('呼号')" for="qsoMapCall">
        <div class="relative">
          <Search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground" />
          <input id="qsoMapCall" v-model="filters.keyword" maxlength="32" autocomplete="off" :class="[control, 'h-10 pr-3.5 pl-10 uppercase placeholder:normal-case']" :placeholder="t('呼号')">
        </div>
      </Field>
      <Field :label="t('波段')" for="qsoMapBand">
        <NativeSelect id="qsoMapBand" v-model="filters.band"><option value="">{{ t('全部波段') }}</option><option v-for="band in bands" :key="band" :value="band">{{ band }}</option></NativeSelect>
      </Field>
      <Field :label="t('模式')" for="qsoMapMode">
        <NativeSelect id="qsoMapMode" v-model="filters.mode"><option value="">{{ t('全部模式') }}</option><option v-for="mode in data?.modes || []" :key="mode" :value="mode">{{ mode }}</option></NativeSelect>
      </Field>
      <Field v-if="(data?.stations?.length || 0) > 1" :label="t('台站')" for="qsoMapStation">
        <NativeSelect id="qsoMapStation" v-model="filters.station"><option value="">{{ t('全部台站') }}</option><option v-for="s in data!.stations" :key="s.id" :value="String(s.id)">{{ stationLabel(s) }}</option></NativeSelect>
      </Field>
      <Field :label="t('起始通联时间（UTC）')" for="qsoMapSinceYear" class="lg:col-span-2">
        <DateTimeParts v-model="filters.since" id-prefix="qsoMapSince" time-optional />
      </Field>
      <Field :label="t('结束通联时间（UTC）')" for="qsoMapUntilYear" class="lg:col-span-2">
        <DateTimeParts v-model="filters.until" id-prefix="qsoMapUntil" time-optional />
      </Field>
      <div class="flex items-end sm:col-span-2 lg:col-span-4 lg:justify-end">
        <Button type="submit" class="w-full lg:w-auto" :disabled="loading"><Search />{{ t('查询') }}</Button>
      </div>
    </form>

    <section class="isolate overflow-hidden rounded-xl border bg-card shadow-xs" :aria-label="t('QSO 地图')">
      <div class="flex flex-wrap items-center gap-2 border-b px-4 py-2.5">
        <div class="mr-auto inline-flex rounded-lg border p-0.5" role="group" :aria-label="t('显示方式')">
          <button id="qsoMapFlat" type="button" :aria-pressed="view === 'map'" class="inline-flex items-center gap-1.5 rounded-md px-3 py-1 text-sm aria-pressed:bg-primary aria-pressed:text-primary-foreground" @click="view = 'map'"><MapIcon class="size-4" />{{ t('平面地图') }}</button>
          <button id="qsoMapGlobe" type="button" :aria-pressed="view === 'globe'" class="inline-flex items-center gap-1.5 rounded-md px-3 py-1 text-sm aria-pressed:bg-primary aria-pressed:text-primary-foreground" @click="view = 'globe'"><Globe2 class="size-4" />{{ t('3D 地球') }}</button>
        </div>
        <div class="inline-flex rounded-lg border p-0.5" role="group" :aria-label="t('图层')">
          <button
            v-for="option in layers" :id="option.id" :key="option.value" type="button" :aria-pressed="layer === option.value"
            class="inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 text-sm text-muted-foreground hover:bg-accent aria-pressed:bg-accent aria-pressed:font-medium aria-pressed:text-foreground"
            @click="layer = option.value"
          ><component :is="option.icon" class="size-4" />{{ t(option.label) }}</button>
        </div>
        <template v-if="view === 'map'">
          <label class="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1 text-sm text-muted-foreground hover:bg-accent">
            <input id="qsoMapGrid" v-model="showGrid" type="checkbox" class="size-4 accent-primary"><Grid3x3 class="size-4" />{{ t('网格') }}
          </label>
          <Button id="qsoMapHome" variant="ghost" size="icon" class="size-8" :title="t('台站位置')" :aria-label="t('台站位置')" @click="goHome"><LocateFixed /></Button>
          <Button id="qsoMapAll" variant="outline" size="sm" @click="fitAll"><Globe2 />{{ t('全局概览') }}</Button>
        </template>
        <template v-else>
          <Button variant="ghost" size="icon" class="size-8" :title="t('放大')" :aria-label="t('放大')" @click="globe?.zoomIn()"><Plus /></Button>
          <Button variant="ghost" size="icon" class="size-8" :title="t('缩小')" :aria-label="t('缩小')" @click="globe?.zoomOut()"><Minus /></Button>
          <Button id="qsoGlobeReset" variant="outline" size="sm" @click="globe?.reset()"><RotateCcw />{{ t('回到台站') }}</Button>
        </template>
      </div>
      <div class="relative">
        <div v-if="view === 'map'" id="qsoMapCanvas" ref="mapEl" class="h-[62vh] max-h-[680px] min-h-[340px] bg-[#e1e9eb]" />
        <div v-else class="grid place-items-center bg-background px-4 py-6">
          <GlobeView ref="globe" class="w-full" :points="points" :origin="origin" :layer="layer" />
        </div>
        <div v-if="layer === 'heat' && points.length" id="qsoMapHeatLegend" class="pointer-events-none absolute bottom-2 left-2 z-[1000] flex items-center gap-1.5 rounded-md border bg-card/90 px-2 py-1 text-xs text-muted-foreground shadow-xs">
          <span class="font-medium text-foreground">{{ t('QSO 密度') }}</span><span>{{ t('少') }}</span><span class="h-2 w-16 rounded-full" :style="{ backgroundImage: legend }" aria-hidden="true" /><span>{{ t('多') }}</span>
        </div>
      </div>
      <p id="qsoMapStatus" role="status" :class="['border-t px-4 py-2 text-sm', error ? 'text-destructive' : 'text-muted-foreground']">{{ statusLine }}<template v-if="mapError && view === 'map'"> · <span class="text-warning">{{ t(mapError) }}</span></template></p>
    </section>

    <LogbookPage embedded :filter="applied" @changed="load" />

    <details v-if="squares.length" id="qsoMapTable" class="rounded-xl border bg-card px-4 py-3 text-sm shadow-xs">
      <summary class="cursor-pointer font-medium">{{ t('以表格查看') }}</summary>
      <div class="mt-3 max-h-[60vh] overflow-auto">
        <table class="w-full tabular-nums">
          <thead class="sticky top-0 bg-card text-left text-xs text-muted-foreground"><tr class="border-b [&>th]:px-2 [&>th]:py-1.5"><th>{{ t('网格') }}</th><th class="text-right">QSO</th><th class="text-right">{{ t('呼号') }}</th><th class="text-right">{{ t('已确认') }}</th><th>{{ t('波段') }}</th><th>{{ t('最近通联') }}</th></tr></thead>
          <tbody>
            <tr v-for="square in squares.slice(0, 500)" :key="square.grid" class="border-b last:border-0 [&>td]:px-2 [&>td]:py-1.5">
              <td class="font-mono">{{ square.grid }}</td><td class="text-right">{{ square.qsos.toLocaleString() }}</td><td class="text-right">{{ square.calls.toLocaleString() }}</td>
              <td class="text-right">{{ square.confirmed.toLocaleString() }}</td><td class="text-xs">{{ [...square.bands].sort((a, b) => metres(b) - metres(a)).join(' · ') }}</td><td class="text-xs">{{ square.last.slice(0, 10) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </details>
  </div>
</template>
