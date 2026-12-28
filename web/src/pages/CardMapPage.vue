<script setup lang="ts">
// Card map: where the received QSL cards came from — Maidenhead grid overlay, clustered markers that turn into card
// thumbnails when zoomed in, dashed routes from the station. "?card=<id>" (from the received cards page) opens that
// card's marker. Tiles follow the card map's own setting or the shared default.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { Globe2, Grid3x3, Image as ImageIcon, LocateFixed, MapPin, RefreshCw, Search } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { receivedPath, useEqslShown } from '@/lib/eqsl-shown'
import { language, t } from '@/lib/i18n'
import { createBaseMap, labelStation, loadMapLibraries, w, type Leaflet, type MapSettings } from '@/lib/maps'
import { photo } from '@/lib/records'
import { showPhotos } from '@/lib/viewer'
import Button from '@/components/ui/Button.vue'
import PhotoViewer from '@/components/PhotoViewer.vue'
import { control } from '@/components/ui/control'

interface Image { id: number | string; width?: number; height?: number; hidden?: boolean }
interface Received { id: number | string; kind?: string; eyeball?: boolean; call_sign: string; incoming_grid?: string | null; incoming_received_at?: string | null; images: Image[] }
interface Payload { cards: Received[]; origin_grid?: string; map: MapSettings }

const route = useRoute()
const cards = ref<Received[]>([])
const loading = ref(true), loadError = ref(''), mapError = ref('')
const search = ref(''), showGrid = ref(true), eqslShown = useEqslShown(), switching = ref(false)
const mapEl = ref<HTMLElement>()

const center = (grid?: string | null) => (w.QslGrid ? w.QslGrid.center(grid) : null)
const filtered = computed(() => { const word = search.value.trim().toUpperCase(); return cards.value.filter(card => card.call_sign.toUpperCase().includes(word)) })
const located = computed(() => filtered.value.filter(card => center(card.incoming_grid)).length)
const statusLine = computed(() => (loading.value ? t('正在读取') : loadError.value ? t(loadError.value)
  : !filtered.value.length ? t('暂无符合条件的收卡记录') : t('地图上 {0} 张卡片', [located.value]) + (filtered.value.length > located.value ? ' · ' + t('{0} 条记录未填写网格', [filtered.value.filter(card => !card.eyeball && !center(card.incoming_grid)).length]) : '')))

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
  box.append(text('strong', card.call_sign + (card.kind === 'eqsl' ? ' · eQSL' : '')), text('p', card.incoming_grid || ''))
  box.append(card.images.length ? photoButton(card, 0) : text('p', t('尚未上传图片')))
  box.append(text('p', card.incoming_received_at?.slice(0, 10) || t('收卡日期未填写')))
  return box
}
function setupMap(settings: MapSettings) {
  if (map) map.remove()
  ;({ map, gridLayer, origin } = createBaseMap(mapEl.value!, settings, homeGrid, { grid: showGrid.value, stationLabel: t('台站位置'), onTileError: () => { mapError.value = '地图底图加载失败，请检查地图服务地址、密钥及域名授权。' } }))
  cluster = w.L.markerClusterGroup({ maxClusterRadius: 55, showCoverageOnHover: false, spiderfyOnMaxZoom: true, animate: false })
  map.addLayer(cluster)
  const pane = map.createPane('connections'); pane.style.zIndex = '350'; pane.style.pointerEvents = 'none'
  connections = w.L.layerGroup().addTo(map)
  map.on('zoomend moveend', updateMapIcons)
  cluster.on('animationend spiderfied', updateMapIcons)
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
function focusCard(id: string) {
  const item = markers.find(entry => String(entry.card.id) === id)
  if (!item) return false
  map.setView(item.marker.getLatLng(), Math.max(map.getZoom(), 6), { animate: false })
  cluster.zoomToShowLayer(item.marker, () => item.marker.openPopup())
  return true
}
watch(showGrid, on => { if (!map || !gridLayer) return; if (on) gridLayer.addTo(map); else map.removeLayer(gridLayer) })
watch(search, () => renderMap())
watch(language, () => labelStation(origin, t('台站位置')))

async function load() {
  loading.value = true; loadError.value = ''
  try {
    const [data] = await Promise.all([api<Payload>(receivedPath(), { cache: 'no-store' }), loadMapLibraries()])
    cards.value = Array.isArray(data?.cards) ? data.cards : []
    homeGrid = w.QslGrid.center(data.origin_grid) ? data.origin_grid! : 'OM89XP'
    loading.value = false
    await nextTick()
    setupMap(data.map); renderMap()
    const wanted = typeof route.query.card === 'string' ? route.query.card : ''
    if (!wanted || !focusCard(wanted)) fitAll()
  } catch (error) { loadError.value = (error as Error).message }
  finally { loading.value = false }
}
// 显示 eQSL: other markers on the same map, where the user is looking
async function switchEqsl() {
  if (!map) return load()
  switching.value = true; loadError.value = ''
  try { const data = await api<Payload>(receivedPath(), { cache: 'no-store' }); cards.value = Array.isArray(data?.cards) ? data.cards : []; map.closePopup(); renderMap() }
  catch (error) { eqslShown.value = !eqslShown.value; loadError.value = (error as Error).message }
  finally { switching.value = false }
}
onMounted(load)
onBeforeUnmount(() => { map?.remove(); map = null })
</script>

<template>
  <div class="mx-auto grid max-w-7xl gap-4">
    <section class="received-map-section isolate overflow-hidden rounded-xl border bg-card shadow-xs" :aria-label="t('卡片地图')">
      <div class="flex flex-wrap items-center gap-2 border-b px-4 py-2.5">
        <h2 class="mr-auto flex items-center gap-2 text-sm font-semibold"><MapPin class="size-4 text-primary" />{{ t('QSL 网格地图') }}</h2>
        <label class="relative w-full sm:w-52">
          <span class="sr-only">{{ t('呼号') }}</span>
          <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
          <input id="cardMapSearch" v-model="search" type="search" maxlength="32" :placeholder="t('呼号')" :class="[control, 'h-8 pr-3 pl-9 text-sm']">
        </label>
        <label class="map-grid-toggle flex cursor-pointer items-center gap-2 rounded-md px-2 py-1 text-sm text-muted-foreground hover:bg-accent">
          <input id="mapGrid" v-model="showGrid" type="checkbox" class="size-4 accent-primary"><Grid3x3 class="size-4" />{{ t('网格') }}
        </label>
        <label class="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1 text-sm text-muted-foreground hover:bg-accent">
          <input id="mapEqsl" v-model="eqslShown" type="checkbox" class="size-4 accent-primary" :disabled="loading || switching" @change="switchEqsl">{{ t('显示 eQSL') }}
        </label>
        <Button id="mapHome" variant="ghost" size="icon" class="size-8" :title="t('台站位置')" :aria-label="t('台站位置')" @click="goHome"><LocateFixed /></Button>
        <Button id="mapAll" variant="outline" size="sm" @click="fitAll"><Globe2 />{{ t('全局概览') }}</Button>
      </div>
      <div id="qslMap" ref="mapEl" class="h-[70vh] max-h-[760px] min-h-[360px] bg-[#e1e9eb]" />
      <p id="mapStatus" role="status" class="border-t px-4 py-2 text-sm text-warning empty:hidden">{{ mapError ? t(mapError) : '' }}</p>
    </section>
    <div class="flex flex-wrap items-center gap-3 text-sm">
      <p id="cardMapStatus" role="status" :class="['mr-auto', loadError ? 'text-destructive' : 'text-muted-foreground']">{{ statusLine }}</p>
      <Button v-if="loadError" variant="outline" size="sm" @click="load"><RefreshCw />{{ t('重新读取') }}</Button>
      <RouterLink to="/received" class="inline-flex items-center gap-1.5 font-medium text-primary hover:underline"><ImageIcon class="size-4" />{{ t('收到的 QSL') }}</RouterLink>
    </div>
    <PhotoViewer />
  </div>
</template>
