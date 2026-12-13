<script setup lang="ts">
// DXCC map: every current DXCC entity (340, from Wavelog's entity list) as a dot at its position: green when worked
// (or, with the switch, only when confirmed), red when not yet. Hovering a dot shows the entity, its region and the
// latest QSOs there; clicking or picking it in the search box above the map moves the map to it and opens its QSOs.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Globe2, RefreshCw, Search } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { language, t } from '@/lib/i18n'
import { loadMapLibraries, w, type Leaflet } from '@/lib/maps'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'

interface Qso { call: string; time: string; band: string; mode: string; qsl: boolean; lotw: boolean; eqsl: boolean }
interface Entity { adif: number; name: string; prefix: string; cont: string; cqz: number; ituz: number; lat: number; lon: number; worked: { count: number; confirmed: number; bands: string[]; qsos: Qso[] } | null }
interface Payload { configured: boolean; entities?: Entity[]; totals?: { entities: number; worked: number; confirmed: number }; from?: string; origin_grid?: string; map?: Record<string, unknown> & { map_type: string; tile_url: string; attribution?: string } }

const loading = ref(true), loadError = ref(''), configured = ref(true), mapError = ref('')
const entities = ref<Entity[]>([]), totals = ref({ entities: 0, worked: 0, confirmed: 0 })
const confirmedOnly = ref(false), query = ref(''), focusIndex = ref(0), searchOpen = ref(false)
const mapEl = ref<HTMLElement>()
let map: Leaflet = null, homeGrid = 'OM89XP'
const markers = new Map<number, Leaflet>()

const continents: Record<string, string> = { AF: '非洲', AN: '南极洲', AS: '亚洲', EU: '欧洲', NA: '北美洲', OC: '大洋洲', SA: '南美洲' }
// Wavelog names are upper case ("ASIATIC RUSSIA"): shown in title case, short words kept small
const titleCase = (name: string) => name.toLowerCase().replace(/(^|[\s\-(/.])([a-z])/g, (_, a, b) => a + b.toUpperCase()).replace(/\b(Of|And|The|De|Da|Du|Del|El|La|Le|Y|I|Is)\b/g, (m, _w, at) => (at === 0 ? m : m.toLowerCase()))
const region = (e: Entity) => [t(continents[e.cont] || ''), e.cqz ? 'CQ ' + e.cqz : '', e.ituz ? 'ITU ' + e.ituz : ''].filter(Boolean).join(' · ')
const done = (e: Entity) => !!e.worked && (confirmedOnly.value ? e.worked.confirmed > 0 : true)
const doneCount = computed(() => entities.value.filter(done).length)

// the search box: by entity name (Chinese is not in Wavelog's list) or prefix, best matches first
const matches = computed(() => {
  const q = query.value.trim().toLowerCase()
  if (!q) return []
  const score = (e: Entity) => {
    const name = e.name.toLowerCase(), prefix = e.prefix.toLowerCase()
    return prefix === q ? 0 : name === q ? 1 : name.startsWith(q) ? 2 : prefix.startsWith(q) ? 3 : name.includes(q) ? 4 : -1
  }
  return entities.value.map(e => [score(e), e] as const).filter(([s]) => s >= 0).sort((a, b) => a[0] - b[0] || a[1].name.localeCompare(b[1].name)).slice(0, 8).map(([, e]) => e)
})
watch(query, () => { focusIndex.value = 0 })

function el(tag: string, text = '', className = '') { const node = document.createElement(tag); if (text) node.textContent = text; if (className) node.className = className; return node }
/** The entity card (hover: the latest 5 QSOs; opened: up to 30). Text only, nothing from the data is read as HTML. */
function card(e: Entity, full: boolean) {
  const box = el('div', '', 'dxcc-card')
  const head = el('div', '', 'dxcc-card-head'); head.append(el('strong', titleCase(e.name)), el('span', e.prefix, 'dxcc-prefix')); box.append(head)
  box.append(el('p', region(e), 'dxcc-region'))
  if (!e.worked) { box.append(el('p', t('尚未通联'), 'dxcc-state dxcc-state-red')); return box }
  box.append(el('p', t('已通联 {0} 次，已确认 {1} 次', [e.worked.count, e.worked.confirmed]), 'dxcc-state ' + (done(e) ? 'dxcc-state-green' : 'dxcc-state-red')))
  if (e.worked.bands.length) box.append(el('p', t('波段') + '：' + e.worked.bands.join(' '), 'dxcc-bands'))
  const list = el('ul', '', 'dxcc-qsos')
  for (const q of e.worked.qsos.slice(0, full ? 30 : 5)) {
    const row = el('li'); row.append(el('span', q.time, 'dxcc-time'), el('b', q.call), el('span', [q.band, q.mode].filter(Boolean).join(' ')))
    const conf = [q.qsl && t('纸卡'), q.lotw && 'LoTW', q.eqsl && 'eQSL'].filter(Boolean) as string[]
    row.append(el('span', conf.length ? conf.join(' / ') : t('未确认'), conf.length ? 'dxcc-ok' : 'dxcc-no'))
    list.append(row)
  }
  box.append(list)
  const more = e.worked.count - Math.min(e.worked.qsos.length, full ? 30 : 5)
  if (more > 0) box.append(el('p', t('另有 {0} 条通联记录', [more]), 'dxcc-more'))
  return box
}

const style = (e: Entity) => ({ radius: e.worked ? 7 : 5.5, weight: 1.5, color: '#ffffff', fillColor: done(e) ? '#16a34a' : '#dc2626', fillOpacity: 0.92 })
function setupMap(settings: NonNullable<Payload['map']>) {
  const L = w.L
  if (map) map.remove()
  markers.clear()
  const source = w.QslMapSource.describe(settings)
  const crs = source.geographic ? L.extend({}, L.CRS.EPSG4326, { code: 'EPSG:4490' }) : L.CRS.EPSG3857
  map = L.map(mapEl.value, { crs, minZoom: 1, maxZoom: source.maxZoom, worldCopyJump: true, zoomAnimation: true }).setView(w.QslGrid.center(homeGrid) || [20, 0], 2)
  const attr = document.createElement('span'); attr.textContent = String(settings.attribution || ''); let attribution = attr.innerHTML
  if (settings.map_type.startsWith('tianditu')) attribution = '<a href="https://www.tianditu.gov.cn/" target="_blank" rel="noopener">天地图</a> ' + attribution
  else if (settings.tile_url.includes('tile.openstreetmap.org/')) attribution = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
  const layer = L.tileLayer(source.url, { zoomOffset: source.zoomOffset, maxZoom: source.maxZoom, attribution }).addTo(map)
  layer.on('tileerror', () => { mapError.value = '地图底图加载失败，请检查地图服务地址、密钥及域名授权。' })
  if (source.labels) L.tileLayer(source.labels, { zoomOffset: source.zoomOffset, maxZoom: source.maxZoom }).addTo(map)
  // worked entities drawn last, so they stay on top where entities lie close together
  for (const e of [...entities.value].sort((a, b) => Number(!!a.worked) - Number(!!b.worked))) {
    const marker = L.circleMarker([e.lat, e.lon], style(e))
    marker.bindTooltip(() => card(e, false), { direction: 'top', offset: [0, -6], className: 'dxcc-tooltip', sticky: false })
    marker.bindPopup(() => card(e, true), { maxWidth: 340, minWidth: 260, autoPanPaddingTopLeft: [10, 50], className: 'dxcc-popup' })
    marker.on('popupopen', () => marker.closeTooltip())
    marker.addTo(map); markers.set(e.adif, marker)
  }
}
watch(confirmedOnly, () => { for (const e of entities.value) markers.get(e.adif)?.setStyle(style(e)) })
watch(language, () => { map?.closePopup() })

/** Search pick: the map moves to the entity and opens its QSOs. */
function pick(e: Entity | undefined) {
  if (!e || !map) return
  query.value = titleCase(e.name); searchOpen.value = false   // the list closes once a choice is made
  const marker = markers.get(e.adif)
  map.setView([e.lat, e.lon], Math.max(map.getZoom(), 5))
  marker?.openPopup()
  mapEl.value?.scrollIntoView({ block: 'nearest', behavior: 'smooth' })
}
function onSearchKey(event: KeyboardEvent) {
  if (event.key === 'ArrowDown') { event.preventDefault(); focusIndex.value = Math.min(focusIndex.value + 1, matches.value.length - 1) }
  else if (event.key === 'ArrowUp') { event.preventDefault(); focusIndex.value = Math.max(focusIndex.value - 1, 0) }
  else if (event.key === 'Enter') { event.preventDefault(); pick(matches.value[focusIndex.value]) }
  else if (event.key === 'Escape') query.value = ''
}
async function load() {
  loading.value = true; loadError.value = ''
  try {
    const [data] = await Promise.all([api<Payload>('/dxcc.php', { cache: 'no-store' }), loadMapLibraries()])
    configured.value = data.configured !== false
    if (!configured.value) return
    entities.value = data.entities || []
    totals.value = data.totals || { entities: entities.value.length, worked: 0, confirmed: 0 }
    homeGrid = w.QslGrid.center(data.origin_grid) ? data.origin_grid! : 'OM89XP'
    loading.value = false
    await nextTick()
    if (data.map) setupMap(data.map)
  } catch (error) { loadError.value = (error as Error).message }
  finally { loading.value = false }
}
onMounted(load)
onBeforeUnmount(() => { map?.remove(); map = null })
</script>

<template>
  <div class="mx-auto grid max-w-7xl gap-4">
    <div v-if="!configured" id="dxccNotConfigured" class="rounded-xl border bg-card p-6 text-sm text-muted-foreground">
      {{ t('尚未配置 Wavelog，无法读取 DXCC 实体和通联记录。') }} <a href="/account#tab-wavelog" class="font-medium text-primary hover:underline">{{ t('前往 Wavelog 配置') }}</a>
    </div>
    <template v-else>
      <!-- search above the map, totals and legend -->
      <section class="grid gap-3 rounded-xl border bg-card p-3 shadow-xs sm:p-4">
        <div class="flex flex-wrap items-center gap-3">
          <div class="relative min-w-0 flex-1 basis-64">
            <label for="dxccSearch" class="sr-only">{{ t('搜索 DXCC 实体') }}</label>
            <Search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground" />
            <input
              id="dxccSearch" v-model="query" type="search" maxlength="60" autocomplete="off" spellcheck="false" :placeholder="t('搜索 DXCC 实体名称或前缀，如 Japan、JA')"
              role="combobox" aria-autocomplete="list" aria-controls="dxccResults" :aria-expanded="searchOpen && matches.length > 0"
              class="h-11 w-full rounded-lg border bg-background pr-3.5 pl-10 text-sm shadow-xs outline-none focus-visible:ring-2 focus-visible:ring-ring"
              :disabled="loading || !!loadError" @focus="searchOpen = true" @input="searchOpen = true" @blur="searchOpen = false" @keydown="onSearchKey"
            >
            <ul v-show="searchOpen && matches.length" id="dxccResults" role="listbox" class="absolute top-full right-0 left-0 z-[1100] mt-1 max-h-80 overflow-auto rounded-lg border bg-popover p-1 shadow-lg">
              <li v-for="(e, i) in matches" :key="e.adif" role="option" :aria-selected="i === focusIndex" :data-adif="e.adif"
                class="flex cursor-pointer items-center gap-2 rounded-md px-2.5 py-1.5 text-sm aria-selected:bg-accent" @mousedown.prevent="pick(e)" @mouseenter="focusIndex = i">
                <span :class="['size-2.5 shrink-0 rounded-full', done(e) ? 'bg-green-600' : 'bg-red-600']" aria-hidden="true" />
                <span class="min-w-0 flex-1 truncate">{{ titleCase(e.name) }}</span>
                <span class="font-mono text-xs text-muted-foreground">{{ e.prefix }}</span>
              </li>
            </ul>
          </div>
          <Button id="dxccReload" variant="outline" size="icon" :disabled="loading" :title="t('刷新')" :aria-label="t('刷新')" @click="load"><RefreshCw :class="loading && 'animate-spin'" /></Button>
        </div>
        <div class="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm">
          <p id="dxccTotals" class="flex items-center gap-2 font-medium"><Globe2 class="size-4 text-muted-foreground" />{{ t('已完成 {0} / {1} 个实体', [doneCount, totals.entities]) }}
            <span class="font-normal text-muted-foreground">{{ t('（已通联 {0}，已确认 {1}）', [totals.worked, totals.confirmed]) }}</span></p>
          <span class="flex items-center gap-1.5 text-muted-foreground"><span class="size-2.5 rounded-full bg-green-600" aria-hidden="true" />{{ t(confirmedOnly ? '已确认' : '已通联') }}</span>
          <span class="flex items-center gap-1.5 text-muted-foreground"><span class="size-2.5 rounded-full bg-red-600" aria-hidden="true" />{{ t(confirmedOnly ? '未确认或未通联' : '未通联') }}</span>
          <label class="ml-auto flex items-center gap-2 text-muted-foreground max-sm:ml-0"><Switch id="dxccConfirmedOnly" v-model="confirmedOnly" />{{ t('只把已确认算作完成') }}</label>
        </div>
      </section>

      <section class="isolate overflow-hidden rounded-xl border bg-card shadow-xs" :aria-label="t('DXCC 地图')">
        <p v-if="loadError" id="dxccError" role="alert" class="p-6 text-sm text-destructive">{{ t(loadError) }}</p>
        <p v-else-if="loading" class="p-6 text-sm text-muted-foreground">{{ t('正在读取') }}</p>
        <div v-show="!loading && !loadError" id="dxccMap" ref="mapEl" class="h-[68vh] max-h-[760px] min-h-[360px] bg-[#e1e9eb]" />
        <p id="dxccMapStatus" role="status" class="border-t px-4 py-2 text-sm text-warning empty:hidden">{{ mapError ? t(mapError) : '' }}</p>
      </section>
      <p class="text-xs text-muted-foreground">{{ t('实体列表与位置来自 Wavelog（与 ARRL 现行 DXCC 列表一致）；通联记录来自本站 LogBook。') }}</p>
    </template>
  </div>
</template>
