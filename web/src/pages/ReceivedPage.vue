<script setup lang="ts">
// Received QSL cards: the card list with photos; each card with a grid opens on the card map (/card-map). The
// main-site administrator also controls the public gallery here. Editing and deleting happen on this page: a QSO's card in
// its receipt form, an Eyeball card with its request, any other card in its shipping record.
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { Camera, ExternalLink, Map as MapIcon, MapPin, Pencil, RefreshCw, Search, Trash2 } from 'lucide-vue-next'
import { api } from '@/lib/api'
import type { Plan } from '@/lib/shipments'
import { t } from '@/lib/i18n'
import { receivedPath, useEqslShown } from '@/lib/eqsl-shown'
import { photo } from '@/lib/records'
import { site } from '@/lib/site'
import { siteFeatureOff } from '@/lib/site-features'
import { showPhotos } from '@/lib/viewer'
import Button from '@/components/ui/Button.vue'
import PhotoViewer from '@/components/PhotoViewer.vue'
import CardScan from '@/components/records/CardScan.vue'
import KindTag from '@/components/records/KindTag.vue'
import RecordSheet from '@/components/records/RecordSheet.vue'
import ReceiptForm from '@/components/receipt/ReceiptForm.vue'
import IncomingDialog from '@/components/shipments/IncomingDialog.vue'
import DeleteDialog from '@/components/DeleteDialog.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'
import { control } from '@/components/ui/control'

interface Image { id: number | string; width?: number; height?: number; hidden?: boolean }
interface Received { id: number | string; kind?: string; qso_id?: number | string | null; source?: string; eyeball?: boolean; eyeball_request?: boolean; plan_id?: number | null; revision?: number | null; call_sign: string; incoming_grid?: string | null; incoming_received_at?: string | null; images: Image[] }
interface Payload { cards: Received[]; public_gallery?: { enabled: boolean } | null }

const router = useRouter()
const cards = ref<Received[]>([])
const loading = ref(true), loadError = ref('')
const search = ref('')
const eqslShown = useEqslShown()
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
// ---- edit and delete, on this page ----
const receipt = ref({ open: false, busy: false, key: 0, qsoId: '', kind: 'paper' as 'paper' | 'eqsl', call: '', changed: false })
const incoming = ref<InstanceType<typeof IncomingDialog>>(), records = ref<InstanceType<typeof RecordSheet>>(), deleter = ref<InstanceType<typeof DeleteDialog>>()
function edit(card: Received) {
  if (card.qso_id) receipt.value = { open: true, busy: false, key: receipt.value.key + 1, qsoId: String(card.qso_id), kind: card.kind === 'eqsl' ? 'eqsl' : 'paper', call: card.call_sign, changed: false }
  else if (card.eyeball_request && card.plan_id) incoming.value?.edit({ id: card.id, record_no: '', call_sign: card.call_sign, kind: card.eyeball ? 'eyeball' : 'qso', incoming_card_received: 1, incoming_received_at: card.incoming_received_at, plan: { id: card.plan_id, revision: card.revision || 0 } as Plan })
  else void records.value?.openId(card.id)
}
function closed() { if (receipt.value.changed) void refresh() }
/** Reads the list again in place, pictures included. */
async function refresh() { thumbs.value = {}; await load() }
function remove(card: Received) {
  const eqsl = card.kind === 'eqsl', images = card.images.length
  deleter.value?.ask({
    title: t(eqsl ? '删除 eQSL 图片' : '删除收卡记录'), subject: [card.call_sign, card.incoming_received_at?.slice(0, 10)].filter(Boolean).join(' · '),
    goes: [...(eqsl ? [] : [t('收卡登记和收卡日期')]), ...(images ? [t('{0} 张图片', [images])] : [])],
    stays: t(eqsl ? '日志中的 eQSL 收妥状态保留。' : card.qso_id ? 'QSO 保留，日志中改为未收到 QSL 卡；寄送记录不受影响。' : '寄送记录保留，如需删除，请在“卡片寄送”中操作。'),
    run: async () => { await api(`/received.php?id=${encodeURIComponent(card.id)}`, { method: 'DELETE' }); await refresh() },
  })
}

function thumb(image: Image) {
  const key = String(image.id)
  if (!(key in thumbs.value)) { thumbs.value[key] = ''; photo(image.id, 'thumb').then(url => { thumbs.value[key] = url }).catch(() => { thumbs.value[key] = 'error' }) }
  return thumbs.value[key]
}

watch(search, () => { shown.value = 24 })

async function load() {
  loading.value = true; loadError.value = ''
  try {
    const data = await api<Payload>(receivedPath(), { cache: 'no-store' })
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
// eQSL pictures are private unless chosen here; the others are public unless hidden here
const dimmed = (card: Received, image: Image) => image.hidden && !!gallery.value && card.kind !== 'eqsl'
const visibilityLabel = (card: Received, image: Image) => t(card.kind === 'eqsl' ? (image.hidden ? '未公开 · 设为公开' : '公开中 · 取消公开') : (image.hidden ? '已隐藏 · 恢复公开' : '公开中 · 隐藏'))
async function toggleImage(card: Received, image: Image) {
  const key = String(image.id); hideBusy.value.add(key)
  try { const data = await gallerySettings<{ hidden: boolean }>({ action: image.hidden ? 'show' : 'hide', image: key }); image.hidden = data.hidden; if (card.kind === 'eqsl') galleryNote.value = !data.hidden && !gallery.value?.enabled ? () => t('公开图库未开放，开放后才会显示已选的 eQSL 图片。') : null }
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
      <p class="text-xs leading-relaxed text-muted-foreground">{{ t('开放后，收卡图片默认公开，仅显示呼号、收卡月份和 4 位网格；可在下方逐张隐藏。') + t('eQSL 图片默认不公开，勾选“显示 eQSL”后可逐张设为公开。') }}</p>
    </section>

    <!-- list -->
    <section class="grid gap-4">
      <div class="flex flex-wrap items-center gap-3">
        <h2 class="text-base font-semibold">{{ t('收卡记录') }}</h2>
        <span id="receivedCount" class="rounded-full bg-primary/10 px-2.5 py-0.5 text-xs font-medium text-primary tabular-nums">{{ loading ? '' : t('{0} 条记录', [filtered.length]) }}</span>
        <RouterLink id="receivedMapLink" to="/card-map" class="inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline"><MapIcon class="size-4" />{{ t('卡片地图') }}</RouterLink>
        <Button v-if="scanOffered" id="cardScanOpen" size="sm" class="ml-auto" @click="scanning = true"><Camera />{{ t('拍照录卡') }}</Button>
        <label :class="['flex cursor-pointer items-center gap-2 text-sm text-muted-foreground', !scanOffered && 'ml-auto']">
          <input id="receivedEqsl" v-model="eqslShown" type="checkbox" class="size-4 accent-primary" :disabled="loading" @change="load">{{ t('显示 eQSL') }}
        </label>
        <label class="relative w-full sm:w-64">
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
              <div v-for="(image, index) in card.images" :key="image.id" :class="['gallery-photo-wrap relative', dimmed(card, image) && 'is-public-hidden']">
                <button type="button" class="gallery-photo block aspect-[3/2] w-full overflow-hidden rounded-lg bg-muted" :title="t('查看 {0} 卡片', [card.call_sign])" @click="showPhotos(card.images, index)">
                  <img v-if="thumb(image) && thumb(image) !== 'error'" :src="thumb(image)" :alt="`${card.call_sign} QSL ${index + 1}`" loading="lazy" :class="['size-full object-cover transition group-hover:scale-[1.02]', dimmed(card, image) && 'opacity-40 grayscale']">
                  <span v-else class="grid size-full place-items-center text-xs text-muted-foreground">{{ thumb(image) === 'error' ? t('图片读取失败') : '' }}</span>
                </button>
                <button
                  v-if="gallery" type="button" :aria-pressed="card.kind === 'eqsl' ? !image.hidden : !!image.hidden" :disabled="hideBusy.has(String(image.id))"
                  :class="['gallery-visibility absolute right-1.5 bottom-1.5 rounded-full px-2 py-0.5 text-[11px] font-medium shadow-sm backdrop-blur', image.hidden ? 'bg-black/65 text-white' : 'bg-white/90 text-success']"
                  @click="toggleImage(card, image)"
                >{{ visibilityLabel(card, image) }}</button>
              </div>
            </template>
            <div v-else class="no-card-image grid aspect-[3/2] h-full w-full place-items-center rounded-lg text-sm text-muted-foreground">{{ t('尚未上传图片') }}</div>
          </div>
          <div class="received-info flex min-w-0 flex-col gap-2 p-4">
            <h3 class="flex flex-wrap items-center gap-2 font-mono text-xl font-semibold tracking-wide [overflow-wrap:anywhere]">{{ card.call_sign }}<KindTag :kind="card.eyeball ? 'eyeball' : 'qso'" /><span v-if="card.kind === 'eqsl'" class="eqsl-tag rounded bg-primary/12 px-1.5 font-sans text-[11px] font-semibold tracking-normal text-primary">eQSL</span></h3>
            <p class="text-sm text-muted-foreground">{{ card.incoming_received_at?.slice(0, 10) || t('收卡日期未填写') }}</p>
            <p v-if="!card.eyeball" :class="['w-fit rounded-md px-2 py-0.5 font-mono text-xs', card.incoming_grid ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground']">{{ card.incoming_grid || t('网格未填写') }}</p>
            <p v-else class="text-xs text-muted-foreground">{{ t('Eyeball 卡（无 QSO）') }}</p>
            <div class="mt-auto flex flex-wrap gap-2 pt-2">
              <RouterLink v-if="center(card.incoming_grid)" :to="{ path: '/card-map', query: { card: String(card.id) } }" class="received-locate inline-flex h-8 items-center gap-1.5 rounded-md border bg-background px-3 text-[13px] font-medium shadow-xs hover:bg-accent"><MapPin class="size-3.5" />{{ t('地图定位') }}</RouterLink>
              <button type="button" class="received-edit inline-flex h-8 items-center gap-1.5 rounded-md px-3 text-[13px] font-medium text-primary hover:bg-primary/10" @click="edit(card)"><Pencil class="size-3.5" />{{ t('编辑记录') }}</button>
              <button type="button" class="received-delete inline-flex h-8 items-center gap-1.5 rounded-md px-3 text-[13px] font-medium text-destructive hover:bg-destructive/10" :aria-label="t('删除 {0}', [card.call_sign])" @click="remove(card)"><Trash2 class="size-3.5" />{{ t('删除') }}</button>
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
    <NativeDialog id="receivedReceipt" v-model:open="receipt.open" :title="t('编辑收卡记录')" size="lg" :locked="receipt.busy" persistent close-id="receivedReceiptClose" @closed="closed">
      <ReceiptForm v-if="receipt.open" :key="receipt.key" embedded :qso-id="receipt.qsoId" :kind="receipt.kind" @changed="receipt.changed = true" @busy="receipt.busy = $event" />
    </NativeDialog>
    <IncomingDialog ref="incoming" @saved="refresh" />
    <RecordSheet ref="records" @changed="refresh" @plan="id => router.push({ path: '/shipments', query: { edit: String(id) } })" />
    <DeleteDialog ref="deleter" />
    <PhotoViewer />
  </div>
</template>
