<script setup lang="ts">
// Received QSL cards: the card list with photos; each card with a grid opens on the card map (/card-map). The
// main-site administrator also controls the public gallery here. Behaviour follows the old public/received.js.
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { Camera, ExternalLink, Map as MapIcon, MapPin, Pencil, RefreshCw, Search } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { photo } from '@/lib/records'
import { site } from '@/lib/site'
import { siteFeatureOff } from '@/lib/site-features'
import { showPhotos } from '@/lib/viewer'
import Button from '@/components/ui/Button.vue'
import PhotoViewer from '@/components/PhotoViewer.vue'
import CardScan from '@/components/records/CardScan.vue'
import { control } from '@/components/ui/control'

interface Image { id: number | string; width?: number; height?: number; hidden?: boolean }
interface Received { id: number | string; kind?: string; qso_id?: number | string; source?: string; eyeball?: boolean; plan_id?: number | null; call_sign: string; incoming_grid?: string | null; incoming_received_at?: string | null; images: Image[] }
interface Payload { cards: Received[]; public_gallery?: { enabled: boolean } | null }

const cards = ref<Received[]>([])
const loading = ref(true), loadError = ref('')
const search = ref('')
const shown = ref(24)
const gallery = ref<{ enabled: boolean } | null>(null)
const galleryNote = ref<(() => string) | null>(null), gallerySaving = ref(false)
const hideBusy = ref(new Set<string>())
const scanning = ref(false)   // 拍照录卡: finds the QSO in the log, so only accounts with a log see it
const scanOffered = computed(() => site.log_available === true && !siteFeatureOff('card_scan'))
const thumbs = ref<Record<string, string>>({})

const center = (grid?: string | null) => !!grid && /^[A-R]{2}[0-9]{2}/i.test(grid)   // a grid the card map can place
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

watch(search, () => { shown.value = 24 })

async function load() {
  loading.value = true; loadError.value = ''
  try {
    const data = await api<Payload>('/received.php', { cache: 'no-store' })
    cards.value = Array.isArray(data?.cards) ? data.cards : []
    gallery.value = data.public_gallery || null
  } catch (error) { loadError.value = (error as Error).message }
  finally { loading.value = false }
}
onMounted(load)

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
        <RouterLink id="receivedMapLink" to="/card-map" class="inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline"><MapIcon class="size-4" />{{ t('卡片地图') }}</RouterLink>
        <Button v-if="scanOffered" id="cardScanOpen" size="sm" class="ml-auto" @click="scanning = true"><Camera />{{ t('拍照录卡') }}</Button>
        <label :class="['relative w-full sm:w-64', !scanOffered && 'ml-auto']">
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
              <RouterLink v-if="center(card.incoming_grid)" :to="{ path: '/card-map', query: { card: String(card.id) } }" class="received-locate inline-flex h-8 items-center gap-1.5 rounded-md border bg-background px-3 text-[13px] font-medium shadow-xs hover:bg-accent"><MapPin class="size-3.5" />{{ t('地图定位') }}</RouterLink>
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
    <CardScan v-if="scanOffered" v-model:open="scanning" @saved="load" />
    <PhotoViewer />
  </div>
</template>
