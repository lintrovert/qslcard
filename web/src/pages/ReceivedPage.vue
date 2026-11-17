<script setup lang="ts">
// Received QSL cards: a map of where they came from (Maidenhead grid overlay, clustered markers that turn into
// card thumbnails when zoomed in, dashed routes from the station) and the card list with photos. The main-site
// administrator also controls the public gallery here. Behaviour follows the old public/received.js.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ExternalLink, Globe2, Grid3x3, LocateFixed, MapPin, Pencil, RefreshCw, Search } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { language, t } from '@/lib/i18n'
import { loadMapLibraries, w, type Leaflet } from '@/lib/maps'
import { photo } from '@/lib/records'
import { showPhotos } from '@/lib/viewer'
import Button from '@/components/ui/Button.vue'
import PhotoViewer from '@/components/PhotoViewer.vue'
import { control } from '@/components/ui/control'

interface Image { id: number | string; width?: number; height?: number; hidden?: boolean }
interface Received { id: number | string; kind?: string; qso_id?: number | string; source?: string; eyeball?: boolean; plan_id?: number | null; call_sign: string; incoming_grid?: string | null; incoming_received_at?: string | null; images: Image[] }
interface Payload { cards: Received[]; origin_grid?: string; map: Record<string, unknown> & { map_type: string; tile_url: string; attribution?: string }; public_gallery?: { enabled: boolean } | null }

const cards = ref<Received[]>([])
const loading = ref(true), loadError = ref(''), mapError = ref('')
const search = ref('')
const shown = ref(24)
const showGrid = ref(true)
const gallery = ref<{ enabled: boolean } | null>(null)
const galleryNote = ref<(() => string) | null>(null), gallerySaving = ref(false)
const hideBusy = ref(new Set<string>())
const thumbs = ref<Record<string, string>>({})
const mapEl = ref<HTMLElement>()

const center = (grid?: string | null) => (w.QslGrid ? w.QslGrid.center(grid) : null)
const filtered = computed(() => { const word = search.value.trim().toUpperCase(); return cards.value.filter(card => card.call_sign.toUpperCase().includes(word)) })
const visible = computed(() => filtered.value.slice(0, shown.value))
// Eyeball cards have no QSO and no grid to fill in
const noGrid = computed(() => filtered.value.filter(card => !card.eyeball && !center(card.incoming_grid)).length)
const statusLine = computed(() => loading.value ? t('正在读取') : loadError.value
  || (filtered.value.length ? (noGrid.value ? t('{0} 条记录未填写网格', [noGrid.value]) : '') : t('暂无符合条件的收卡记录')))
const editHref = (card: Received) => (card.kind === 'qso' ? `qso-receipt?qso_id=${encodeURIComponent(String(card.qso_id))}&source=${encodeURIComponent(card.source || '')}`
  : card.eyeball && card.plan_id ? `/shipments?incoming=${encodeURIComponent(card.plan_id)}` : `/shipments?record=${encodeURIComponent(card.id)}`)

function thumb(image: Image) {
  const key = String(image.id)
  if (!(key in thumbs.value)) { thumbs.value[key] = ''; photo(image.id, 'thumb').then(url => { thumbs.value[key] = url }).catch(() => { thumbs.value[key] = 'error' }) }
  return thumbs.value[key]
}

// ---- map (imperative Leaflet; globals mirrored on window for the map regression tests) ----
let map: Leaflet, cluster: Leaflet, origin: Leaflet, connections: Leaflet, gridLayer: Leaflet
let markers: { marker: Leaflet; card: Received }[] = []
let homeGrid = 'OM89XP'
const expose = () => Object.assign(window, { map, cluster, origin, connections, gridLayer, markers })

function text(tag: string, value: string, className = '') { const node = document.createElement(tag); node.textContent = value; node.className = className; return node }
function photoButton(card: Received, index: number) {
  const button = document.createElement('button'); button.type = 'button'; button.className = 'gallery-photo'; button.title = t('查看 {0} 卡片', [card.call_sign])
  const img = document.createElement('img'); img.alt = `${card.call_sign} QSL ${index + 1}`; img.loading = 'lazy'; button.append(img)
  photo(card.images[index].id, 'thumb').then(url => { img.src = url }).catch(() => { img.alt = t('图片读取失败') })
  button.onclick = () => showPhotos(card.images, index)
  return button
}
function popup(card: Received) {
  const box = document.createElement('div'); box.className = 'qsl-map-popup'
  box.append(text('strong', card.call_sign), text('p', card.incoming_grid || ''))
  box.append(card.images.length ? photoButton(card, 0) : text('p', t('尚未上传图片')))
  box.append(text('p', card.incoming_received_at?.slice(0, 10) || t('收卡日期未填写')))
  return box
}
function setupMap(settings: Payload['map']) {
  const L = w.L
  if (map) map.remove()
  const source = w.QslMapSource.describe(settings)
  const crs = source.geographic ? L.extend({}, L.CRS.EPSG4326, { code: 'EPSG:4490' }) : L.CRS.EPSG3857
  map = L.map(mapEl.value, { crs, minZoom: 0, maxZoom: source.maxZoom, worldCopyJump: true, zoomAnimation: false, fadeAnimation: false }).setView(w.QslGrid.center(homeGrid), 4)
  let attribution = text('span', String(settings.attribution || '')).innerHTML
  if (settings.map_type.startsWith('tianditu')) attribution = '<a href="https://www.tianditu.gov.cn/" target="_blank" rel="noopener">天地图</a> ' + attribution
  else if (settings.tile_url.includes('tile.openstreetmap.org/')) attribution = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
  const layer = L.tileLayer(source.url, { zoomOffset: source.zoomOffset, maxZoom: source.maxZoom, attribution }).addTo(map)
  layer.on('tileerror', () => { mapError.value = '地图底图加载失败，请检查地图服务地址、密钥及域名授权。卡片列表仍可使用。' })
  if (source.labels) L.tileLayer(source.labels, { zoomOffset: source.zoomOffset, maxZoom: source.maxZoom }).addTo(map)
  gridLayer = new w.QslMaidenheadLayer()
  if (showGrid.value) gridLayer.addTo(map)
  cluster = L.markerClusterGroup({ maxClusterRadius: 55, showCoverageOnHover: false, spiderfyOnMaxZoom: true, animate: false })
  map.addLayer(cluster)
  const pane = map.createPane('connections'); pane.style.zIndex = '350'; pane.style.pointerEvents = 'none'
  connections = L.layerGroup().addTo(map)
  map.on('zoomend moveend', updateMapIcons)
  cluster.on('animationend spiderfied', updateMapIcons)
  const stationIcon = L.divIcon({ className: 'station-marker', html: '<img src="/vendor/lucide/radio-tower.svg" width="16" height="16" alt="">', iconSize: [26, 26], iconAnchor: [13, 13] })
  origin = L.marker(w.QslGrid.center(homeGrid), { icon: stationIcon, zIndexOffset: 1000 }).addTo(map)
  origin.bindTooltip(t('台站位置'), { direction: 'top', offset: [0, -13] })
  origin.on('click', () => origin.openTooltip())
  const station = origin.getElement(); station.setAttribute('aria-label', t('台站位置'))
  station.addEventListener('focus', () => origin.openTooltip()); station.addEventListener('blur', () => origin.closeTooltip())
  expose()
}
function updateMapIcons() {
  if (!map || !mapEl.value) return
  const detailed = map.getZoom() >= 5
  mapEl.value.classList.toggle('show-card-thumbnails', detailed)
  mapEl.value.classList.toggle('map-overview', !detailed)
  if (!detailed) { map.closePopup(); return }
  const bounds = map.getBounds().pad(0.4)
  for (const { marker, card } of markers) {
    const element = marker.getElement()
    if (!element || !bounds.contains(marker.getLatLng()) || !card.images.length) continue
    const img = element.querySelector('img')
    if (img && !img.src) photo(card.images[0].id, 'thumb').then(url => { img.src = url }).catch(() => {})
  }
}
function renderMap() {
  if (!cluster) return
  const L = w.L
  cluster.clearLayers(); markers = []; connections.clearLayers()
  const station = w.QslGrid.center(homeGrid)!, connected = new Set<string>()
  for (const card of filtered.value) {
    const point = center(card.incoming_grid)
    if (!point) continue
    const content = document.createElement('div'); content.className = 'qsl-marker-content'
    if (card.images.length) { const img = document.createElement('img'); img.alt = card.call_sign; content.append(img) }
    content.append(text('span', card.call_sign))
    const icon = L.divIcon({ className: 'qsl-marker' + (card.images.length ? ' has-photo' : ''), html: content, iconSize: [30, 30], iconAnchor: [15, 15] })
    const marker = L.marker(point, { icon, title: card.call_sign })
    marker.bindPopup(() => popup(card), { maxWidth: 300, autoPanPaddingTopLeft: [10, 40], autoPanPaddingBottomRight: [10, 20], keepInView: true })
    marker.on('add', updateMapIcons)
    marker.on('click', () => { if (map.getZoom() < 5) map.setView(point, 6, { animate: false }) })
    cluster.addLayer(marker); markers.push({ marker, card })
    const key = point.join(',')
    if (!connected.has(key) && (point[0] !== station[0] || point[1] !== station[1])) {
      connected.add(key)
      L.polyline([station, point], { pane: 'connections', interactive: false, color: '#f5d76e', weight: 2, opacity: 0.85, dashArray: '8 12', className: 'qsl-connection', smoothFactor: 1 }).addTo(connections)
    }
  }
  expose(); updateMapIcons()
}
function fitAll() {
  if (!map) return
  const points = [w.QslGrid.center(homeGrid), ...markers.map(item => item.marker.getLatLng())]
  map.fitBounds(w.L.latLngBounds(points), { padding: [24, 40], maxZoom: 4, animate: false })
}
const goHome = () => { if (map) map.setView(w.QslGrid.center(homeGrid), 8) }
watch(showGrid, on => { if (!map || !gridLayer) return; if (on) gridLayer.addTo(map); else map.removeLayer(gridLayer) })
function locate(card: Received) {
  const item = markers.find(entry => entry.card.id === card.id)
  if (!item) return
  mapEl.value?.scrollIntoView({ behavior: 'smooth' })
  map.setView(item.marker.getLatLng(), Math.max(map.getZoom(), 6), { animate: false })
  cluster.zoomToShowLayer(item.marker, () => item.marker.openPopup())
}
watch(search, () => { shown.value = 24; renderMap() })
watch(language, () => { origin?.setTooltipContent(t('台站位置')); origin?.getElement()?.setAttribute('aria-label', t('台站位置')) })

async function load() {
  loading.value = true; loadError.value = ''
  try {
    const [data] = await Promise.all([api<Payload>('/received.php', { cache: 'no-store' }), loadMapLibraries()])
    cards.value = Array.isArray(data?.cards) ? data.cards : []
    gallery.value = data.public_gallery || null
    homeGrid = w.QslGrid.center(data.origin_grid) ? data.origin_grid! : 'OM89XP'
    loading.value = false
    await nextTick()
    setupMap(data.map); renderMap(); fitAll()
  } catch (error) { loadError.value = (error as Error).message }
  finally { loading.value = false }
}
onMounted(load)
onBeforeUnmount(() => { map?.remove(); map = null })

// ---- public gallery (main-site administrator only) ----
async function gallerySettings<T>(body: unknown) { return api<T>('/gallery-settings.php', { method: 'POST', body: JSON.stringify(body) }) }
async function toggleGallery(event: Event) {
  const input = event.target as HTMLInputElement, wanted = input.checked
  gallerySaving.value = true; galleryNote.value = () => t('正在保存')
  try {
    const data = await gallerySettings<{ enabled: boolean }>({ action: 'switch', enabled: wanted })
    gallery.value = { enabled: data.enabled }
    galleryNote.value = () => t(data.enabled ? '公开图库已开放。' : '公开图库已关闭。')
  } catch (error) { input.checked = !wanted; const message = (error as Error).message; galleryNote.value = () => message }
  finally { gallerySaving.value = false }
}
async function toggleImage(image: Image) {
  const key = String(image.id); hideBusy.value.add(key)
  try { const data = await gallerySettings<{ hidden: boolean }>({ action: image.hidden ? 'show' : 'hide', image: key }); image.hidden = data.hidden }
  catch (error) { const message = (error as Error).message; galleryNote.value = () => message }
  finally { hideBusy.value.delete(key) }
}
</script>

<template>
  <div class="mx-auto grid max-w-7xl gap-6">
    <!-- map -->
    <section class="received-map-section isolate overflow-hidden rounded-xl border bg-card shadow-xs" :aria-label="t('QSL 网格地图')">
      <div class="flex flex-wrap items-center gap-2 border-b px-4 py-2.5">
        <h2 class="mr-auto flex items-center gap-2 text-sm font-semibold"><MapPin class="size-4 text-primary" />{{ t('QSL 网格地图') }}</h2>
        <label class="map-grid-toggle flex cursor-pointer items-center gap-2 rounded-md px-2 py-1 text-sm text-muted-foreground hover:bg-accent">
          <input id="mapGrid" v-model="showGrid" type="checkbox" class="size-4 accent-primary"><Grid3x3 class="size-4" />{{ t('网格') }}
        </label>
        <Button id="mapHome" variant="ghost" size="icon" class="size-8" :title="t('台站位置')" :aria-label="t('台站位置')" @click="goHome"><LocateFixed /></Button>
        <Button id="mapAll" variant="outline" size="sm" @click="fitAll"><Globe2 />{{ t('全局概览') }}</Button>
      </div>
      <div id="qslMap" ref="mapEl" class="h-[56vh] max-h-[600px] min-h-[340px] bg-[#e1e9eb]" />
      <p id="mapStatus" role="status" class="border-t px-4 py-2 text-sm text-warning empty:hidden">{{ mapError ? t(mapError) : '' }}</p>
    </section>

    <!-- public gallery (administrator) -->
    <section id="publicGalleryBar" :hidden="!gallery" class="grid gap-2 rounded-xl border bg-card p-4 shadow-xs">
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <label class="flex cursor-pointer items-center gap-3 text-sm font-medium">
          <input
            id="publicGalleryEnabled" type="checkbox" role="switch" :checked="!!gallery?.enabled" :disabled="gallerySaving"
            class="relative h-5 w-9 cursor-pointer appearance-none rounded-full bg-input transition-colors before:absolute before:top-0.5 before:left-0.5 before:size-4 before:rounded-full before:bg-white before:shadow-sm before:transition-transform checked:bg-primary checked:before:translate-x-4 focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50"
            @change="toggleGallery"
          >{{ t('开放公开图库') }}
        </label>
        <a id="publicGalleryLink" :hidden="!gallery?.enabled" href="/gallery" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline">{{ t('查看公开页面') }}<ExternalLink class="size-3.5" /></a>
        <span id="publicGalleryStatus" role="status" aria-live="polite" class="text-sm text-muted-foreground">{{ galleryNote?.() || '' }}</span>
      </div>
      <p class="text-xs leading-relaxed text-muted-foreground">{{ t('开放后，所有收卡图片默认公开（只显示呼号、收卡月份和 4 位网格），可在下方逐张隐藏。') }}</p>
    </section>

    <!-- list -->
    <section class="grid gap-4">
      <div class="flex flex-wrap items-center gap-3">
        <h2 class="text-base font-semibold">{{ t('收卡记录') }}</h2>
        <span id="receivedCount" class="rounded-full bg-primary/10 px-2.5 py-0.5 text-xs font-medium text-primary tabular-nums">{{ loading ? '' : t('{0} 条记录', [filtered.length]) }}</span>
        <label class="relative ml-auto w-full sm:w-64">
          <span class="sr-only">{{ t('呼号') }}</span>
          <Search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground" />
          <input id="receivedSearch" v-model="search" type="search" maxlength="32" :placeholder="t('呼号')" :class="[control, 'h-10 pr-3.5 pl-10']">
        </label>
      </div>
      <p id="receivedStatus" role="status" :class="['text-sm empty:hidden', loadError ? 'text-destructive' : 'text-muted-foreground']">{{ statusLine }}</p>

      <div id="receivedList" class="received-list grid gap-4 lg:grid-cols-2">
        <article v-for="card in visible" :key="card.id" class="received-row group grid overflow-hidden rounded-xl border bg-card shadow-xs transition hover:shadow-md sm:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)]">
          <div :class="['received-photos grid content-center gap-1 bg-muted/50 p-1', card.images.length > 1 ? 'grid-cols-2' : 'grid-cols-1']">
            <template v-if="card.images.length">
              <div v-for="(image, index) in card.images" :key="image.id" :class="['gallery-photo-wrap relative', image.hidden && gallery && 'is-public-hidden']">
                <button type="button" class="gallery-photo block aspect-[3/2] w-full overflow-hidden rounded-lg bg-muted" :title="t('查看 {0} 卡片', [card.call_sign])" @click="showPhotos(card.images, index)">
                  <img v-if="thumb(image) && thumb(image) !== 'error'" :src="thumb(image)" :alt="`${card.call_sign} QSL ${index + 1}`" loading="lazy" :class="['size-full object-cover transition group-hover:scale-[1.02]', image.hidden && gallery && 'opacity-40 grayscale']">
                  <span v-else class="grid size-full place-items-center text-xs text-muted-foreground">{{ thumb(image) === 'error' ? t('图片读取失败') : '' }}</span>
                </button>
                <button
                  v-if="gallery" type="button" :aria-pressed="!!image.hidden" :disabled="hideBusy.has(String(image.id))"
                  :class="['gallery-visibility absolute right-1.5 bottom-1.5 rounded-full px-2 py-0.5 text-[11px] font-medium shadow-sm backdrop-blur', image.hidden ? 'bg-black/65 text-white' : 'bg-white/90 text-success']"
                  @click="toggleImage(image)"
                >{{ t(image.hidden ? '已隐藏 · 恢复公开' : '公开中 · 隐藏') }}</button>
              </div>
            </template>
            <div v-else class="no-card-image grid aspect-[3/2] h-full w-full place-items-center rounded-lg text-sm text-muted-foreground">{{ t('尚未上传图片') }}</div>
          </div>
          <div class="received-info flex min-w-0 flex-col gap-2 p-4">
            <h3 class="flex flex-wrap items-center gap-2 font-mono text-xl font-semibold tracking-wide [overflow-wrap:anywhere]">{{ card.call_sign }}<span v-if="card.eyeball" class="eyeball-tag rounded bg-primary/12 px-1.5 font-sans text-[11px] font-semibold tracking-normal text-primary" title="Eyeball">EB</span></h3>
            <p class="text-sm text-muted-foreground">{{ card.incoming_received_at?.slice(0, 10) || t('收卡日期未填写') }}</p>
            <p v-if="!card.eyeball" :class="['w-fit rounded-md px-2 py-0.5 font-mono text-xs', card.incoming_grid ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground']">{{ card.incoming_grid || t('网格未填写') }}</p>
            <p v-else class="text-xs text-muted-foreground">{{ t('Eyeball 卡（无 QSO）') }}</p>
            <div class="mt-auto flex flex-wrap gap-2 pt-2">
              <Button v-if="center(card.incoming_grid)" variant="outline" size="sm" @click="locate(card)"><MapPin />{{ t('地图定位') }}</Button>
              <a :href="editHref(card)" class="inline-flex h-8 items-center gap-1.5 rounded-md px-3 text-[13px] font-medium text-primary hover:bg-primary/10"><Pencil class="size-3.5" />{{ t('编辑记录') }}</a>
            </div>
          </div>
        </article>
        <template v-if="loading">
          <div v-for="n in 4" :key="n" class="h-48 animate-pulse rounded-xl bg-muted" />
        </template>
      </div>
      <div class="flex justify-center gap-2">
        <Button id="receivedMore" variant="outline" :hidden="loading || shown >= filtered.length" @click="shown += 24">{{ t('加载更多') }}</Button>
        <Button id="receivedRetry" variant="outline" :hidden="!loadError" @click="load"><RefreshCw />{{ t('重新读取') }}</Button>
      </div>
    </section>
    <PhotoViewer />
  </div>
</template>
