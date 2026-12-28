<script setup lang="ts">
// Public gallery of received cards (when the main-site administrator has opened it): a grid map of where the cards
// came from and a searchable card wall. Only call sign, month and 4-character grid are public; no admin token is sent.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Globe2, Grid3x3, Search } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { apiBase } from '@/lib/api'
import { site } from '@/lib/site'
import { loadMapLibraries, w, type Leaflet } from '@/lib/maps'
import { showPhotos } from '@/lib/viewer'
import { publicApi, PublicError } from './publicApi'
import PhotoViewer from '@/components/PhotoViewer.vue'
import Button from '@/components/ui/Button.vue'

interface Item { call_sign: string; month?: string; grid?: string; eyeball?: boolean; eqsl?: boolean; images: { id: string | number }[] }
interface Payload { site_name?: string; items: Item[]; origin_grid?: string; map: { map_type: string; tile_url: string; attribution?: string } & Record<string, unknown> }

const imageUrl = (id: string | number, size: 'thumb' | 'full') => `${apiBase}/gallery.php?image=${encodeURIComponent(id)}${size === 'thumb' ? '&size=thumb' : ''}`
const items = ref<Item[]>([]), search = ref(''), shown = ref(30)
const loading = ref(true), loadError = ref(''), mapReady = ref(false), showGrid = ref(true)
const mapEl = ref<HTMLElement>()
const filtered = computed(() => { const key = search.value.trim().toUpperCase(); return items.value.filter(item => item.call_sign.includes(key)) })
const visible = computed(() => filtered.value.slice(0, shown.value))
const caption = (item: Item) => [item.grid, item.month].filter(Boolean).join(' · ')

let map: Leaflet = null, cluster: Leaflet = null, gridLayer: Leaflet = null, markers: Leaflet[] = [], homeGrid = ''
const el = (tag: string, text = '', className = '') => { const node = document.createElement(tag); node.textContent = text; if (className) node.className = className; return node }
function thumb(item: Item) {
  const button = document.createElement('button'); button.type = 'button'; button.className = 'gallery-photo'; button.title = t('查看 {0} 卡片', [item.call_sign])
  const img = document.createElement('img'); img.loading = 'lazy'; img.alt = `${item.call_sign} QSL`; img.src = imageUrl(item.images[0].id, 'thumb')
  button.append(img); button.onclick = () => showPhotos(item.images, 0)
  return button
}
function setupMap(settings: Payload['map']) {
  const L = w.L
  const source = w.QslMapSource.describe(settings)
  const crs = source.geographic ? L.extend({}, L.CRS.EPSG4326, { code: 'EPSG:4490' }) : L.CRS.EPSG3857
  map = L.map(mapEl.value, { crs, minZoom: 0, maxZoom: source.maxZoom, worldCopyJump: true, zoomAnimation: false, fadeAnimation: false }).setView(w.QslGrid.center(homeGrid), 3)
  let attribution = el('span', String(settings.attribution || '')).innerHTML
  if (settings.map_type.startsWith('tianditu')) attribution = '<a href="https://www.tianditu.gov.cn/" target="_blank" rel="noopener">天地图</a> ' + attribution
  else if (settings.tile_url.includes('tile.openstreetmap.org/')) attribution = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
  L.tileLayer(source.url, { zoomOffset: source.zoomOffset, maxZoom: source.maxZoom, attribution }).addTo(map)
  if (source.labels) L.tileLayer(source.labels, { zoomOffset: source.zoomOffset, maxZoom: source.maxZoom }).addTo(map)
  gridLayer = new w.QslMaidenheadLayer(); if (showGrid.value) gridLayer.addTo(map)
  cluster = L.markerClusterGroup({ maxClusterRadius: 55, showCoverageOnHover: false, spiderfyOnMaxZoom: true, animate: false }); map.addLayer(cluster)
  const stationIcon = L.divIcon({ className: 'station-marker', html: '<img src="/vendor/lucide/radio-tower.svg" width="16" height="16" alt="">', iconSize: [26, 26], iconAnchor: [13, 13] })
  L.marker(w.QslGrid.center(homeGrid), { icon: stationIcon, zIndexOffset: 1000, title: t('台站位置') }).addTo(map)
}
function renderMap() {
  if (!cluster) return
  const L = w.L
  cluster.clearLayers(); markers = []
  for (const item of filtered.value) {
    const point = w.QslGrid.center(item.grid); if (!point) continue
    const content = el('div', '', 'qsl-marker-content'); content.append(el('span', item.call_sign))
    const marker = L.marker(point, { icon: L.divIcon({ className: 'qsl-marker has-photo', html: content, iconSize: [30, 30], iconAnchor: [15, 15] }), title: item.call_sign })
    marker.bindPopup(() => { const box = el('div', '', 'qsl-map-popup'); box.append(el('strong', item.call_sign), el('p', caption(item)), thumb(item)); return box }, { maxWidth: 300 })
    cluster.addLayer(marker); markers.push(marker)
  }
}
function fitAll() {
  if (!map) return
  const points = [w.QslGrid.center(homeGrid), ...markers.map(marker => marker.getLatLng())]
  map.fitBounds(w.L.latLngBounds(points), { padding: [24, 40], maxZoom: 4, animate: false })
}
watch(showGrid, on => { if (!map || !gridLayer) return; if (on) gridLayer.addTo(map); else map.removeLayer(gridLayer) })
watch(search, () => { shown.value = 30; renderMap() })

onMounted(async () => {
  const libraries = loadMapLibraries().then(() => true, () => false)
  try {
    const data = await publicApi<Payload>('gallery.php', { fallback: '公开图库暂时不可用。' })
    items.value = Array.isArray(data.items) ? data.items : []
    if (data.site_name) site.site_name = data.site_name
    homeGrid = data.origin_grid || ''
    loading.value = false
    if (await libraries && w.QslGrid?.center(homeGrid)) {
      mapReady.value = true; await nextTick()
      setupMap(data.map); renderMap(); fitAll()
    }
  } catch (error) { loadError.value = error instanceof PublicError ? error.source : '公开图库暂时不可用。' }
  finally { loading.value = false }
})
onBeforeUnmount(() => { map?.remove(); map = null })
const status = computed(() => {
  if (loadError.value) return t(loadError.value)
  if (loading.value) return t('正在读取')
  return filtered.value.length ? '' : t(items.value.length ? '暂无符合条件的卡片。' : '暂无公开的卡片。')
})
</script>

<template>
  <div class="mx-auto grid w-full max-w-6xl gap-6">
    <h1 class="text-2xl font-semibold tracking-tight">{{ t('收到的 QSL 卡片') }}</h1>

    <section :hidden="!mapReady" class="received-map-section isolate overflow-hidden rounded-xl border bg-card shadow-xs" :aria-label="t('QSL 网格地图')">
      <div class="flex flex-wrap items-center justify-end gap-2 border-b px-4 py-2.5">
        <label class="map-grid-toggle flex cursor-pointer items-center gap-2 rounded-md px-2 py-1 text-sm text-muted-foreground hover:bg-accent">
          <input id="mapGrid" v-model="showGrid" type="checkbox" class="size-4 accent-primary"><Grid3x3 class="size-4" aria-hidden="true" />{{ t('网格') }}
        </label>
        <Button id="mapAll" variant="outline" size="sm" @click="fitAll"><Globe2 />{{ t('全局概览') }}</Button>
      </div>
      <div id="qslMap" ref="mapEl" class="h-[50vh] max-h-[520px] min-h-[300px] bg-[#e1e9eb]" />
    </section>

    <section class="grid gap-4">
      <div v-show="!loadError" class="flex flex-wrap items-center gap-3">
        <h2 class="text-base font-semibold">{{ t('卡片墙') }}</h2>
        <span id="galleryCount" class="rounded-full bg-primary/10 px-2.5 py-0.5 text-xs font-medium text-primary tabular-nums">{{ loading ? '' : t('{0} 张卡片', [filtered.length]) }}</span>
        <label class="relative ml-auto w-full sm:w-64">
          <span class="sr-only">{{ t('呼号') }}</span>
          <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
          <input
            id="gallerySearch" v-model="search" type="search" maxlength="32" :placeholder="t('呼号')"
            class="h-10 w-full rounded-lg border border-input bg-card pr-3 pl-9 text-sm shadow-xs outline-none placeholder:text-muted-foreground/70 focus-visible:border-primary focus-visible:ring-4 focus-visible:ring-primary/15"
          >
        </label>
      </div>
      <p id="galleryStatus" role="status" aria-live="polite" class="text-sm text-muted-foreground empty:hidden">{{ status }}</p>
      <div id="galleryWall" class="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-4 lg:grid-cols-4">
        <figure v-for="item in visible" :key="item.call_sign + item.images[0]?.id" class="public-card group overflow-hidden rounded-xl border bg-card shadow-xs">
          <button type="button" class="block aspect-[16/10] w-full overflow-hidden bg-muted" :title="t('查看 {0} 卡片', [item.call_sign])" @click="showPhotos(item.images, 0)">
            <img loading="lazy" :alt="`${item.call_sign} QSL`" :src="imageUrl(item.images[0].id, 'thumb')" class="size-full object-cover transition-transform duration-300 group-hover:scale-[1.03]">
          </button>
          <figcaption class="flex flex-wrap items-center gap-x-2 gap-y-0.5 px-3 py-2.5 text-sm">
            <strong class="font-mono tracking-wide [overflow-wrap:anywhere]">{{ item.call_sign }}</strong>
            <span v-if="item.eyeball" class="eyeball-tag rounded bg-primary/12 px-1.5 text-[11px] font-semibold text-primary" title="Eyeball">EB</span>
            <span v-if="item.eqsl" class="eqsl-tag rounded bg-primary/12 px-1.5 text-[11px] font-semibold text-primary">eQSL</span>
            <span class="text-xs text-muted-foreground tabular-nums">{{ caption(item) }}</span>
            <span v-if="item.images.length > 1" class="public-card-count ml-auto rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground">{{ t('{0} 张', [item.images.length]) }}</span>
          </figcaption>
        </figure>
      </div>
      <div class="flex justify-center">
        <Button id="galleryMore" :hidden="shown >= filtered.length" variant="outline" @click="shown += 30">{{ t('加载更多') }}</Button>
      </div>
    </section>
    <PhotoViewer :load="id => imageUrl(id, 'full')" />
  </div>
</template>
