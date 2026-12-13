<script setup lang="ts">
// Public Log (visitor page, /log?station=CALL): an account's log as visitors may see it, when the system administrator
// allows public logs and the owner has opened theirs. Totals, call-sign search (band × mode with confirmations and a
// request link), the latest QSOs page by page with QSL state, breakdowns by band / mode / year / month, an activity
// calendar and a heat map of 4-character grid squares. Nothing private: no names, QTH, comments or full grids.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ChevronLeft, ChevronRight, Globe2, Search, Send } from 'lucide-vue-next'
import { language, t } from '@/lib/i18n'
import { createBaseMap, labelStation, loadMapLibraries, w, type Leaflet, type MapSettings } from '@/lib/maps'
import { createHeatLayer, heatGradient, heatReference, heatWeight } from '@/lib/heat'
import { publicApi, PublicError, stationParam, tenantId } from './publicApi'
import Button from '@/components/ui/Button.vue'

interface Count { key: string; count: number }
type Pair = [boolean, boolean]
interface Row { date: string; time: string; call: string; band: string; mode: string; rst_sent: string; rst_rcvd: string; qsl: { paper: Pair; eqsl: Pair; lotw: Pair } }
interface Recent { rows: Row[]; page: number; pages: number; total: number; size: number }
interface Calendar { year: number; years: number[]; days: { date: string; count: number }[] }
interface Summary {
  totals: { qsos: number; calls: number; confirmed: number; dxcc_worked: number; dxcc_confirmed: number; first: string; last: string }
  bands: Count[]; modes: Count[]; years: Count[]; months: Count[]; dxcc: { name: string; prefix: string; count: number; confirmed: boolean }[]
}
interface Payload { station: string; settings: { show_time: boolean; search: boolean; map: boolean }; summary: Summary; recent: Recent; calendar: Calendar }
interface Cell { band: string; mode: string; qsos: number; paper: boolean; eqsl: boolean; lotw: boolean }
interface Found { call: string; qsos: number; first: string; last: string; cells: Cell[] }
interface Squares { squares: { grid: string; qsos: number }[]; truncated: boolean; origin_grid: string; map: MapSettings }

const data = ref<Payload | null>(null), loading = ref(true), loadError = ref('')
const recent = ref<Recent | null>(null), pageBusy = ref(false), pageError = ref('')
const calendar = ref<Calendar | null>(null)
const call = ref(''), found = ref<Found | null>(null), searching = ref(false), searchError = ref('')
const message = (error: unknown) => t(error instanceof PublicError ? error.source : '通联日志暂时不可用。')
const ask = <T,>(query: Record<string, string> = {}) => publicApi<T>('public-log.php', { tenant: true, query, fallback: '通联日志暂时不可用。' })

async function load() {
  try {
    const payload = await ask<Payload>()
    data.value = payload; recent.value = payload.recent; calendar.value = payload.calendar
  } catch (error) { loadError.value = message(error) }
  finally { loading.value = false }
  if (data.value?.settings.map) void loadMap()
}
async function goPage(page: number) {
  if (pageBusy.value || !recent.value || page < 1 || page > recent.value.pages) return
  pageBusy.value = true; pageError.value = ''
  try { recent.value = (await ask<{ recent: Recent }>({ page: String(page) })).recent }
  catch (error) { pageError.value = message(error) }
  finally { pageBusy.value = false }
}
async function search() {
  const value = call.value.trim().toUpperCase()
  if (!value || searching.value) return
  searching.value = true; searchError.value = ''
  try { found.value = await ask<Found>({ call: value }) }
  catch (error) { found.value = null; searchError.value = message(error) }
  finally { searching.value = false }
}
async function showYear(year: number) {
  try { calendar.value = (await ask<{ calendar: Calendar }>({ year: String(year) })).calendar } catch { /* the shown year stays */ }
}

// ---- figures ----
const percent = (part: number, whole: number) => (whole ? Math.round((part / whole) * 1000) / 10 : 0)
const tiles = computed(() => {
  const s = data.value?.summary.totals
  if (!s) return []
  return [
    { id: 'qsos', label: t('QSO'), value: s.qsos.toLocaleString() },
    { id: 'calls', label: t('不同呼号'), value: s.calls.toLocaleString() },
    { id: 'dxcc', label: t('DXCC 实体（已确认）'), value: `${s.dxcc_worked} (${s.dxcc_confirmed})` },
    { id: 'confirmed', label: t('已确认 QSO'), value: `${s.confirmed.toLocaleString()} · ${percent(s.confirmed, s.qsos)}%` },
  ]
})
const metres = (band: string) => { const m = /^([\d.]+)(mm|cm|m)$/i.exec(band); return m ? Number(m[1]) / ({ mm: 1000, cm: 100, m: 1 } as Record<string, number>)[m[2].toLowerCase()] : 0 }
const lists = computed(() => {
  const s = data.value?.summary
  if (!s) return []
  return [
    { id: 'band', title: t('按波段'), rows: s.bands },
    { id: 'mode', title: t('按模式'), rows: s.modes },
    { id: 'year', title: t('按年份'), rows: [...s.years].reverse() },
  ]
})
const months = computed(() => {
  const rows = data.value?.summary.months || [], last = rows.at(-1)?.key || ''
  if (!last) return []
  const [year, month] = last.split('-').map(Number)
  return Array.from({ length: 24 }, (_, i) => { const d = new Date(Date.UTC(year, month - 1 - (23 - i), 1)), key = d.toISOString().slice(0, 7); return { key, count: rows.find(r => r.key === key)?.count || 0 } })
})
const max = (rows: Count[]) => Math.max(1, ...rows.map(row => row.count))

// search result as a mode × band grid
const grid = computed(() => {
  const cells = found.value?.cells || []
  const bands = [...new Set(cells.map(c => c.band))].sort((a, b) => metres(b) - metres(a)), modes = [...new Set(cells.map(c => c.mode))].sort()
  return { bands, modes, at: (band: string, mode: string) => cells.find(c => c.band === band && c.mode === mode) }
})
const confirmations = (cell: Cell) => [cell.paper && t('纸质 QSL 卡'), cell.eqsl && 'eQSL', cell.lotw && 'LoTW'].filter(Boolean).join(' · ')
const requestHref = computed(() => {
  const query = new URLSearchParams({ callsign: found.value?.call || '' })
  if (tenantId()) query.set('tenant', tenantId()); else query.set('station', data.value?.station || stationParam())
  return '/request?' + query
})
const qslMarks = (row: Row) => ([['paper', 'P', t('纸质 QSL 卡')], ['eqsl', 'E', 'eQSL'], ['lotw', 'L', 'LoTW']] as const).map(([key, letter, name]) => ({
  key, letter, sent: row.qsl[key][0], rcvd: row.qsl[key][1],
  label: `${name}: ${t(row.qsl[key][0] ? '已寄出' : '未寄出')}，${t(row.qsl[key][1] ? '已收到' : '未收到')}`,
}))

// activity calendar: weeks (columns) × weekdays (rows, Monday first), one colour in four strengths
const days = computed(() => {
  const c = calendar.value
  if (!c) return { weeks: [] as ({ date: string; count: number; level: number } | null)[][], active: 0, total: 0 }
  const counts = new Map(c.days.map(d => [d.date, d.count])), top = Math.max(1, ...c.days.map(d => d.count))
  const start = new Date(Date.UTC(c.year, 0, 1)), lead = (start.getUTCDay() + 6) % 7, cells: ({ date: string; count: number; level: number } | null)[] = Array(lead).fill(null)
  for (let d = new Date(start); d.getUTCFullYear() === c.year; d.setUTCDate(d.getUTCDate() + 1)) {
    const date = d.toISOString().slice(0, 10), count = counts.get(date) || 0
    cells.push({ date, count, level: count ? Math.min(4, Math.ceil((count / top) * 4)) : 0 })
  }
  const weeks = []
  for (let i = 0; i < cells.length; i += 7) weeks.push(cells.slice(i, i + 7))
  return { weeks, active: c.days.length, total: c.days.reduce((sum, d) => sum + d.count, 0) }
})
const strength = ['bg-muted', 'bg-primary/25', 'bg-primary/50', 'bg-primary/75', 'bg-primary']
const monthTotals = computed(() => {
  const c = calendar.value
  if (!c) return []
  return Array.from({ length: 12 }, (_, i) => { const key = `${c.year}-${String(i + 1).padStart(2, '0')}`; return { key, count: c.days.filter(d => d.date.startsWith(key)).reduce((s, d) => s + d.count, 0) } })
})

// ---- heat map of grid squares (the same heat as the QSO map: √QSOs per square, small dots on top for the labels) ----
const mapEl = ref<HTMLElement>(), mapState = ref<'loading' | 'ready' | 'error' | 'empty'>('loading'), mapNote = ref('')
let map: Leaflet = null, station: Leaflet = null, gridLayer: Leaflet = null
const legend = heatGradient('light')   // the map tiles are light in both themes
async function loadMap() {
  try {
    const [squares] = await Promise.all([ask<Squares>({ map: '1' }), loadMapLibraries()])
    if (!squares.squares.length) { mapState.value = 'empty'; return }
    mapState.value = 'ready'; await nextTick()
    if (!mapEl.value) return
    const home = w.QslGrid.center(squares.origin_grid) ? squares.origin_grid : 'OM89XP'
    ;({ map, gridLayer, origin: station } = createBaseMap(mapEl.value, squares.map, home, { grid: false, stationLabel: t('台站位置'), onTileError: () => { mapNote.value = '地图底图暂时无法加载。' } }))
    const L = w.L, top = Math.max(1, ...squares.squares.map(s => s.qsos))
    const renderer = L.canvas({ padding: 0.5, tolerance: 6 }), spots: { lat: number; lng: number; weight: number }[] = []
    for (const square of squares.squares) {
      const point = w.QslGrid.center(square.grid)
      if (!point) continue
      spots.push({ lat: point[0], lng: point[1], weight: heatWeight(square.qsos) })
      L.circleMarker(point, { renderer, radius: 2, color: '#0e3d7e', weight: 0.75, opacity: 0.7, fillColor: '#fff', fillOpacity: 1 })
        .bindTooltip(`${square.grid} · ${t('{0} 条 QSO', [square.qsos])}`, { direction: 'top' }).addTo(map)
    }
    createHeatLayer(L, () => spots, () => heatReference(top)).addTo(map)
    // The station in the middle, at the smallest zoom where the map fills the whole frame (no empty bands above, below
    // or beside it); the visitor cannot zoom out past that. The Maidenhead grid shows once they zoom in further.
    const edge = map.options.crs === L.CRS.EPSG3857 ? 85.0511 : 90
    const world = L.latLngBounds([-edge, -180], [edge, 180])
    let fill = 0
    const showGrid = () => { if (map.getZoom() > fill) gridLayer.addTo(map); else gridLayer.remove() }
    const fit = () => {
      fill = map.getBoundsZoom(world, true)
      map.setMinZoom(fill)
      if (map.getZoom() < fill) map.setZoom(fill, { animate: false })
      showGrid()
    }
    map.setMaxBounds(L.latLngBounds([-edge, -540], [edge, 540])); map.options.maxBoundsViscosity = 1
    fill = map.getBoundsZoom(world, true); map.setMinZoom(fill)
    map.setView(w.QslGrid.center(home), fill, { animate: false })
    map.on('zoomend', showGrid); map.on('resize', fit); showGrid()
    Object.assign(window, { publicLogMap: map })   // for tests
  } catch { mapState.value = 'error' }
}
watch(language, () => labelStation(station, t('台站位置')))
onMounted(load)
onBeforeUnmount(() => { map?.remove(); map = null })
</script>

<template>
  <div class="mx-auto grid w-full max-w-6xl gap-6">
    <div class="grid gap-1">
      <h1 id="logTitle" class="text-2xl font-semibold tracking-tight">{{ data ? t('{0} 通联日志', [data.station]) : t('通联日志') }}</h1>
      <p v-if="data?.summary.totals.first" class="text-sm text-muted-foreground">{{ t('时间范围 {0} — {1}（UTC）', [data.summary.totals.first, data.summary.totals.last]) }}</p>
    </div>
    <p v-if="loading" class="text-sm text-muted-foreground">{{ t('正在读取') }}</p>
    <p v-if="loadError" id="logError" role="alert" class="rounded-xl border bg-card px-4 py-6 text-center text-sm text-muted-foreground">{{ loadError }}</p>

    <template v-if="data && recent">
      <div id="logTiles" class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div v-for="tile in tiles" :key="tile.id" :data-stat="tile.id" class="grid gap-1 rounded-xl border bg-card px-4 py-3 shadow-xs">
          <span class="text-xs text-muted-foreground">{{ tile.label }}</span>
          <strong class="text-xl font-semibold tabular-nums">{{ tile.value }}</strong>
        </div>
      </div>

      <section v-if="data.settings.search" class="grid gap-3 rounded-xl border bg-card p-4 shadow-xs" :aria-label="t('查询呼号')">
        <form id="logSearch" role="search" class="flex flex-wrap items-center gap-2" @submit.prevent="search">
          <label class="relative w-full sm:w-72">
            <span class="sr-only">{{ t('呼号') }}</span>
            <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
            <input id="logCall" v-model="call" maxlength="32" autocomplete="off" spellcheck="false" :placeholder="t('查询你的呼号是否在日志中')"
              class="h-10 w-full rounded-lg border border-input bg-card pr-3 pl-9 text-sm uppercase shadow-xs outline-none placeholder:normal-case placeholder:text-muted-foreground/70 focus-visible:border-primary focus-visible:ring-4 focus-visible:ring-primary/15">
          </label>
          <Button type="submit" :disabled="searching || !call.trim()"><Search />{{ t('查询') }}</Button>
        </form>
        <p v-if="searchError" id="logSearchError" role="alert" class="text-sm text-destructive">{{ searchError }}</p>
        <div v-else-if="found" id="logFound" role="status" class="grid gap-3">
          <p v-if="!found.qsos" class="text-sm">{{ t('日志中没有 {0} 的通联记录。', [found.call]) }}</p>
          <template v-else>
            <p class="text-sm"><strong>{{ found.call }}</strong> · {{ t('{0} 条 QSO', [found.qsos]) }} · {{ found.first }}<template v-if="found.last !== found.first"> — {{ found.last }}</template> UTC</p>
            <div class="overflow-x-auto">
              <table id="logFoundGrid" class="text-sm tabular-nums">
                <thead><tr class="border-b text-left text-xs text-muted-foreground"><th class="py-1.5 pr-4 font-medium">{{ t('模式') }}</th><th v-for="band in grid.bands" :key="band" class="px-3 py-1.5 text-center font-medium">{{ band }}</th></tr></thead>
                <tbody>
                  <tr v-for="mode in grid.modes" :key="mode" class="border-b last:border-0">
                    <th scope="row" class="py-1.5 pr-4 text-left font-medium">{{ mode }}</th>
                    <td v-for="band in grid.bands" :key="band" class="px-3 py-1.5 text-center">
                      <template v-if="grid.at(band, mode)">
                        <span v-if="confirmations(grid.at(band, mode)!)" class="font-semibold text-primary" :title="confirmations(grid.at(band, mode)!)">✓<span class="sr-only">{{ t('已确认') }}：{{ confirmations(grid.at(band, mode)!) }}</span></span>
                        <span v-else :title="t('已通联，未确认')">W<span class="sr-only">{{ t('已通联，未确认') }}</span></span>
                      </template>
                      <span v-else class="text-muted-foreground/50" aria-hidden="true">·</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
            <p class="text-xs text-muted-foreground">{{ t('W = 已通联，✓ = 已确认（纸质 QSL 卡、eQSL 或 LoTW）') }}</p>
            <div><a id="logRequest" :href="requestHref" class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-primary px-4 text-sm font-medium text-primary-foreground hover:bg-primary/90"><Send class="size-4" />{{ t('申请 QSL 卡片') }}</a></div>
          </template>
        </div>
      </section>

      <section class="grid gap-3 rounded-xl border bg-card p-4 shadow-xs" :aria-label="t('最近通联')">
        <div class="flex flex-wrap items-center gap-2">
          <h2 class="mr-auto text-base font-semibold">{{ t('最近通联') }}</h2>
          <span id="logPageInfo" class="text-sm text-muted-foreground tabular-nums">{{ t('第 {0} / {1} 页', [recent.page, recent.pages]) }}</span>
          <Button id="logNewer" variant="outline" size="sm" :disabled="pageBusy || recent.page <= 1" @click="goPage(recent.page - 1)"><ChevronLeft />{{ t('较新') }}</Button>
          <Button id="logOlder" variant="outline" size="sm" :disabled="pageBusy || recent.page >= recent.pages" @click="goPage(recent.page + 1)">{{ t('较早') }}<ChevronRight /></Button>
        </div>
        <p v-if="pageError" role="alert" class="text-sm text-destructive">{{ pageError }}</p>
        <div class="overflow-x-auto">
          <table id="logRecent" :aria-busy="pageBusy" class="w-full text-sm tabular-nums">
            <thead>
              <tr class="border-b text-left text-xs text-muted-foreground [&>th]:px-2 [&>th]:py-2 [&>th]:font-medium [&>th]:whitespace-nowrap">
                <th>{{ t('日期（UTC）') }}</th><th v-if="data.settings.show_time">{{ t('时间（UTC）') }}</th><th>{{ t('呼号') }}</th><th>{{ t('波段') }}</th><th>{{ t('模式') }}</th><th>RST {{ t('发 / 收') }}</th><th>QSL</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(row, index) in recent.rows" :key="`${recent.page}-${index}`" class="border-b last:border-0 [&>td]:px-2 [&>td]:py-1.5 [&>td]:whitespace-nowrap">
                <td>{{ row.date }}</td><td v-if="data.settings.show_time">{{ row.time }}</td><td class="font-semibold">{{ row.call }}</td><td>{{ row.band }}</td><td>{{ row.mode }}</td>
                <td>{{ row.rst_sent || '—' }} / {{ row.rst_rcvd || '—' }}</td>
                <td class="text-xs">
                  <span v-for="mark in qslMarks(row)" :key="mark.key" class="mr-2 inline-flex items-center" role="img" :aria-label="mark.label" :title="mark.label">
                    {{ mark.letter }}<span :class="mark.sent ? 'text-success' : 'text-muted-foreground/40'">▲</span><span :class="mark.rcvd ? 'text-success' : 'text-muted-foreground/40'">▼</span>
                  </span>
                </td>
              </tr>
              <tr v-if="!recent.rows.length"><td :colspan="data.settings.show_time ? 7 : 6" class="py-6 text-center text-muted-foreground">{{ t('暂无通联记录') }}</td></tr>
            </tbody>
          </table>
        </div>
        <p class="text-xs text-muted-foreground">{{ t('QSL：P 纸质卡，E eQSL，L LoTW；▲ 已寄出，▼ 已收到。') }}</p>
      </section>

      <section v-if="data.settings.map" class="isolate overflow-hidden rounded-xl border bg-card shadow-xs" :aria-label="t('通联热力图')">
        <div class="flex items-center gap-2 border-b px-4 py-2.5"><Globe2 class="size-4 text-primary" /><h2 class="text-base font-semibold">{{ t('通联热力图') }}</h2></div>
        <div v-if="mapState === 'ready'" class="relative">
          <div id="logMap" ref="mapEl" class="h-[46vh] max-h-[480px] min-h-[280px] bg-[#e1e9eb]" />
          <div id="logMapLegend" class="pointer-events-none absolute bottom-2 left-2 z-[1000] flex items-center gap-1.5 rounded-md border bg-card/90 px-2 py-1 text-xs text-muted-foreground shadow-xs">
            <span class="font-medium text-foreground">{{ t('QSO 密度') }}</span><span>{{ t('少') }}</span><span class="h-2 w-16 rounded-full" :style="{ backgroundImage: legend }" aria-hidden="true" /><span>{{ t('多') }}</span>
          </div>
        </div>
        <p v-else id="logMapStatus" class="px-4 py-6 text-sm text-muted-foreground">{{ t(mapState === 'loading' ? '正在读取' : mapState === 'empty' ? '没有带网格的 QSO。' : '地图暂时无法加载。') }}</p>
        <p v-if="mapNote" class="border-t px-4 py-2 text-sm text-muted-foreground">{{ t(mapNote) }}</p>
      </section>

      <section id="logCalendar" class="grid gap-3 rounded-xl border bg-card p-4 shadow-xs" :aria-label="t('通联日历')">
        <div class="flex flex-wrap items-center gap-2">
          <h2 class="mr-auto text-base font-semibold">{{ t('通联日历') }}</h2>
          <label class="flex items-center gap-2 text-sm text-muted-foreground">{{ t('年份') }}
            <select id="logYear" :value="calendar?.year" class="h-8 rounded-md border border-input bg-card px-2 text-sm" @change="showYear(Number(($event.target as HTMLSelectElement).value))">
              <option v-for="year in calendar?.years || []" :key="year" :value="year">{{ year }}</option>
            </select>
          </label>
        </div>
        <p class="text-sm text-muted-foreground">{{ t('{0} 年有 {1} 天通联，共 {2} 条 QSO', [calendar?.year ?? '', days.active, days.total]) }}</p>
        <div class="overflow-x-auto pb-1">
          <div class="flex gap-[3px]" role="img" :aria-label="t('{0} 年有 {1} 天通联，共 {2} 条 QSO', [calendar?.year ?? '', days.active, days.total])">
            <div v-for="(week, w) in days.weeks" :key="w" class="grid grid-rows-7 gap-[3px]">
              <span v-for="(day, d) in week" :key="d" :class="['size-[11px] rounded-[2px]', day ? strength[day.level] : 'opacity-0']" :title="day ? `${day.date}: ${t('{0} 条 QSO', [day.count])}` : undefined" :data-count="day?.count" />
            </div>
          </div>
        </div>
        <div class="flex items-center gap-1 text-xs text-muted-foreground" aria-hidden="true">{{ t('少') }}<span v-for="level in 5" :key="level" :class="['size-[11px] rounded-[2px]', strength[level - 1]]" />{{ t('多') }}</div>
        <details class="text-xs">
          <summary class="cursor-pointer text-muted-foreground">{{ t('以表格查看') }}</summary>
          <table class="mt-2 w-full max-w-xs tabular-nums"><tbody>
            <tr v-for="row in monthTotals" :key="row.key" class="border-b last:border-0"><td class="py-1 pr-4">{{ row.key }}</td><td class="py-1 text-right">{{ row.count.toLocaleString() }}</td></tr>
          </tbody></table>
        </details>
      </section>

      <div class="grid gap-6 rounded-xl border bg-card p-4 shadow-xs md:grid-cols-3">
        <section v-for="chart in lists" :key="chart.id" :data-chart="chart.id" class="grid content-start gap-1.5">
          <h2 class="text-sm font-semibold">{{ chart.title }}</h2>
          <p v-if="!chart.rows.length" class="text-xs text-muted-foreground">{{ t('没有数据') }}</p>
          <div v-for="row in chart.rows.slice(0, 10)" :key="row.key" class="grid grid-cols-[4.5rem_minmax(0,1fr)_3.5rem] items-center gap-2 text-xs" :title="`${row.key || '-'}: ${row.count}`">
            <span class="truncate">{{ row.key || '-' }}</span>
            <span class="flex h-3 items-center"><span class="h-3 rounded-r-[4px] bg-primary" :style="{ width: Math.max(1, (row.count / max(chart.rows)) * 100) + '%' }" /></span>
            <span class="text-right tabular-nums text-muted-foreground">{{ row.count.toLocaleString() }}</span>
          </div>
        </section>
      </div>

      <section v-if="months.length" data-chart="month" class="grid gap-2 rounded-xl border bg-card p-4 shadow-xs">
        <h2 class="text-sm font-semibold">{{ t('最近 24 个月') }}</h2>
        <div class="flex h-28 items-end gap-[2px] border-b border-border/70" role="img" :aria-label="t('最近 24 个月')">
          <span v-for="row in months" :key="row.key" class="group relative flex h-full flex-1 items-end" :title="`${row.key}: ${row.count}`">
            <span class="w-full rounded-t-[4px] bg-primary transition-opacity group-hover:opacity-75" :style="{ height: (row.count / max(months)) * 100 + '%' }" />
          </span>
        </div>
        <div class="flex justify-between text-[11px] text-muted-foreground tabular-nums"><span>{{ months[0].key }}</span><span>{{ months[months.length - 1].key }}</span></div>
        <details class="text-xs">
          <summary class="cursor-pointer text-muted-foreground">{{ t('以表格查看') }}</summary>
          <table class="mt-2 w-full max-w-xs tabular-nums"><tbody>
            <tr v-for="row in months" :key="row.key" class="border-b last:border-0"><td class="py-1 pr-4">{{ row.key }}</td><td class="py-1 text-right">{{ row.count.toLocaleString() }}</td></tr>
          </tbody></table>
        </details>
      </section>

      <section v-if="data.summary.dxcc.length" data-chart="dxcc" class="grid gap-2 rounded-xl border bg-card p-4 shadow-xs">
        <h2 class="text-sm font-semibold">{{ t('通联最多的 DXCC 实体') }}</h2>
        <table class="w-full text-sm tabular-nums">
          <thead><tr class="border-b text-left text-xs text-muted-foreground"><th class="py-1.5 font-medium">{{ t('实体') }}</th><th class="py-1.5 text-right font-medium">{{ t('QSO') }}</th><th class="py-1.5 text-right font-medium">{{ t('已确认') }}</th></tr></thead>
          <tbody>
            <tr v-for="(row, index) in data.summary.dxcc" :key="index" class="border-b last:border-0">
              <td class="py-1.5">{{ row.name || '-' }}<span v-if="row.prefix" class="ml-1.5 text-muted-foreground">{{ row.prefix }}</span></td>
              <td class="py-1.5 text-right">{{ row.count.toLocaleString() }}</td>
              <td class="py-1.5 text-right">{{ row.confirmed ? '✓' : '—' }}</td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>
  </div>
</template>
