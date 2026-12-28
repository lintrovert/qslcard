<script setup lang="ts">
// Receipt for one QSO: QSL or eQSL card, received and when, the sender's grid for the map, up to six of this site's
// pictures of each, and the reply-card plan. Changes are saved in this site's log; uploading an eQSL's picture marks the
// eQSL received. Its own page when opened from the QSO log; a window on the received-cards page (embedded).
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ArrowLeft, Camera, Crop, ImagePlus, Inbox, Map as MapIcon, Radio, Send, X } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { isWhole, pickPhoto, type Picked } from '@/lib/card-crop'
import { t } from '@/lib/i18n'
import { frequencyLabel } from '@/lib/qso'
import { photo, photoFile, replacePhoto } from '@/lib/records'
import { showPhotos } from '@/lib/viewer'
import Button from '@/components/ui/Button.vue'
import DateParts from '@/components/DateParts.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import PhotoViewer from '@/components/PhotoViewer.vue'
import ImageEditor from '@/components/records/ImageEditor.vue'
import ReplyPlan, { type PlanData } from './ReplyPlan.vue'

interface Image { id: number | string; width?: number; height?: number }
interface Receipt {
  qso_id: number; call_sign: string; time_on: string; freq_hz?: number | null; freq_rx_hz?: number | null; band?: string; mode?: string; submode?: string
  qsl_rcvd?: string | null; qsl_rcvd_date?: string | null; eqsl_rcvd?: string | null; eqsl_rcvd_date?: string | null
  gallery_allowed?: boolean; reply_allowed?: boolean; reply_mail_allowed?: boolean
  local_receipt?: { type: 'card' | 'qso'; id: number | null; incoming_grid?: string; images: Image[] } | null
  eqsl_images?: Image[]
  reply_plan?: PlanData | null
}
const props = defineProps<{ qsoId: string; kind?: 'paper' | 'eqsl'; embedded?: boolean }>()
const emit = defineEmits<{ changed: []; busy: [busy: boolean] }>()
const id = props.qsoId
const row = ref<Receipt | null>(null), busy = ref(true), status = ref<(() => string) | null>(null), loadFailed = ref(false)
const kind = ref<'paper' | 'eqsl'>(props.kind || 'paper'), received = ref(false), date = ref(''), grid = ref('')
const waiting = ref<Record<'paper' | 'eqsl', Picked[]>>({ paper: [], eqsl: [] })   // chosen, not uploaded yet
const thumbs = ref<Record<string, string>>({})
const reply = ref<InstanceType<typeof ReplyPlan>>()
const fileInput = ref<HTMLInputElement>(), editor = ref<InstanceType<typeof ImageEditor>>()

watch(busy, value => emit('busy', value))
const paper = computed(() => kind.value === 'paper')
const pending = computed(() => waiting.value[kind.value])
const gallery = computed(() => !!row.value?.gallery_allowed)
const images = computed(() => (paper.value ? row.value?.local_receipt?.images : row.value?.eqsl_images) || [])
const logged = computed(() => ['Y', 'V'].includes(String((paper.value ? row.value?.qsl_rcvd : row.value?.eqsl_rcvd) || '')))
const marksReceived = computed(() => !paper.value && pending.value.length > 0)   // eQSL pictures mark the eQSL received
const photoAlt = computed(() => t(paper.value ? '{0} QSL卡' : '{0} eQSL卡', [row.value?.call_sign]))
const replyShown = computed(() => paper.value && received.value && !!row.value?.reply_allowed)
const saveLabel = computed(() => t(gallery.value && pending.value.length ? '保存并上传图片' : '保存收卡记录'))
const say = (text: string) => { status.value = () => text }

function fill() {
  const r = row.value!
  received.value = logged.value || marksReceived.value
  const value = String((paper.value ? r.qsl_rcvd_date : r.eqsl_rcvd_date) || '').slice(0, 10)
  date.value = /^\d{4}-\d{2}-\d{2}$/.test(value) ? value : today()
}
const today = () => { const d = new Date(); return [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-') }
function thumb(image: Image) {
  const key = String(image.id)
  if (!(key in thumbs.value)) { thumbs.value[key] = ''; photo(image.id, 'thumb').then(url => { thumbs.value[key] = url }).catch(() => { thumbs.value[key] = 'error' }) }
  return thumbs.value[key]
}

async function pick(event: Event) {
  const input = event.target as HTMLInputElement, files = [...(input.files || [])]
  input.value = ''
  if (files.length + pending.value.length + images.value.length > 6) { say(t('每条记录最多保存 6 张图片。')); return }
  busy.value = true
  // a photographed card is cut out and straightened; an eQSL is a finished picture and stays as it is
  const list = pending.value, auto = paper.value
  try { for (const file of files) list.push(await pickPhoto(file, auto)); status.value = null }
  catch (error) { say((error as Error).message) }
  finally { busy.value = false }
  if (marksReceived.value) received.value = true
}
function dropPending(index: number) {
  URL.revokeObjectURL(pending.value[index].url); pending.value.splice(index, 1)
  if (!paper.value && !pending.value.length) received.value = logged.value
}
function editPending(item: Picked) {
  editor.value?.show(item.file, { edit: item.edit, apply: (blob, edit) => { URL.revokeObjectURL(item.url); Object.assign(item, { blob, edit, url: URL.createObjectURL(blob) }) } })
}
async function editImage(image: Image) {
  if (busy.value) return
  busy.value = true
  try {
    const file = await photoFile(image.id)
    editor.value?.show(file, { stored: true, find: paper.value, apply: async blob => { Object.assign(image, await replacePhoto(image.id, blob)); delete thumbs.value[String(image.id)]; say(t('图片已更新。')); emit('changed') } })
  } catch (error) { say((error as Error).message) }
  finally { busy.value = false }
}
async function deleteImage(image: Image) {
  if (busy.value || !confirm(t(paper.value ? '删除此 QSL 图片？' : '删除此 eQSL 图片？'))) return
  busy.value = true
  try { await api(`/card-images.php?id=${encodeURIComponent(image.id)}`, { method: 'DELETE' }); const rest = images.value.filter(i => i.id !== image.id); if (paper.value) row.value!.local_receipt!.images = rest; else row.value!.eqsl_images = rest; emit('changed') }
  catch (error) { say((error as Error).message) }
  finally { busy.value = false }
}

async function save() {
  const r = row.value
  if (busy.value || !r) return
  if (paper.value && pending.value.length && !received.value) { say(t('上传图片前请勾选已收妥。')); return }
  busy.value = true
  let saved = false
  try {
    const plan = replyShown.value ? reply.value?.value() : null
    const next = await api<Receipt>('/qso-receipt.php', { method: 'POST', body: JSON.stringify({
      qso_id: Number(id), kind: kind.value, received: received.value, received_date: date.value,
      incoming_grid: grid.value.trim().toUpperCase(), confirm_callsign: r.call_sign, ...(plan ? { reply_plan: plan } : {}),
    }) })
    row.value = next; saved = true
    reply.value?.fill(next.reply_plan || null)
    const uploading = pending.value.length > 0
    if (next.gallery_allowed && (!paper.value || next.local_receipt)) {
      const target = row.value!.local_receipt! // the reactive copy, so each uploaded photo shows at once
      const list = paper.value ? target.images : (row.value!.eqsl_images ??= [])
      while (pending.value.length) {
        const item = pending.value[0], form = new FormData()
        form.append('image', item.blob, 'qsl.jpg')
        const owner = paper.value ? `${target.type === 'card' ? 'card_id' : 'receipt_id'}=${target.id}` : `eqsl_qso_id=${encodeURIComponent(id)}`
        const image = await api<Image>(`/card-images.php?${owner}`, { method: 'POST', body: form })
        list.push(image); pending.value.shift(); URL.revokeObjectURL(item.url)
      }
      if (paper.value) grid.value = target.incoming_grid || ''
    }
    fill(); emit('changed')
    const scheduled = next.reply_plan?.received && next.reply_plan.scheduled && !next.reply_plan.replied
    const inGallery = paper.value && next.gallery_allowed, receivedNow = received.value, hasGrid = !!next.local_receipt?.incoming_grid
    status.value = () => t(inGallery ? (receivedNow ? (hasGrid ? '收卡已保存，并显示在 QSL 地图。' : '收卡和图片已保存；未填写有效网格，暂不在地图标点。') : '已取消收妥并从 QSL 地图隐藏，图片仍保留。') : uploading ? '收卡状态和 eQSL 图片已保存。' : '收卡状态已更新。')
      + (scheduled ? ' ' + t('已加入待寄出排期。') : '')
  } catch (error) {
    const message = (error as Error).message
    status.value = () => (saved ? t('收卡状态已保存，图片上传未完成：{0} 待上传图片已保留，可重试。', [message]) : message)
  } finally { busy.value = false }
}

onMounted(async () => {
  try {
    const data = await api<Receipt>(`/qso-receipt.php?qso_id=${encodeURIComponent(id)}`, { cache: 'no-store' })
    row.value = data; grid.value = data.local_receipt?.incoming_grid || ''
    fill(); busy.value = false
    await nextTick(); reply.value?.fill(data.reply_plan || null)
  } catch (error) { loadFailed.value = true; say((error as Error).message) }
})
onBeforeUnmount(() => [...waiting.value.paper, ...waiting.value.eqsl].forEach(item => URL.revokeObjectURL(item.url)))
const summary = computed(() => row.value ? `${row.value.time_on} UTC · ${frequencyLabel(row.value.freq_hz, row.value.band, row.value.freq_rx_hz)} · ${row.value.submode || row.value.mode || ''}` : '')
const editButton = 'grid size-7 place-items-center rounded-md text-muted-foreground hover:bg-accent hover:text-foreground'
const card = 'grid gap-4 rounded-xl border bg-card p-4 shadow-xs sm:p-5'
</script>

<template>
  <div :class="['grid gap-5', !embedded && 'mx-auto max-w-4xl']">
    <header class="flex flex-wrap items-center gap-3">
      <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-violet-500/12 text-violet-600 dark:text-violet-400"><Radio class="size-5" /></span>
      <div class="min-w-0 flex-1">
        <h2 id="receiptCall" class="font-mono text-xl font-semibold tracking-wide [overflow-wrap:anywhere]">{{ row?.call_sign || (loadFailed ? t('收卡记录') : t('正在读取')) }}</h2>
        <p id="receiptQso" class="text-sm text-muted-foreground tabular-nums">{{ summary }}</p>
      </div>
      <a v-if="!embedded" href="/logbook" class="inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline"><ArrowLeft class="size-4" />{{ t('返回日志') }}</a>
    </header>

    <p id="receiptStatus" role="status" :class="['text-sm leading-relaxed empty:hidden', loadFailed ? 'text-destructive' : 'text-muted-foreground']">{{ status?.() || '' }}</p>

    <form id="receiptForm" :aria-busy="busy" @submit.prevent="save">
      <fieldset id="receiptFields" :disabled="busy || !row" class="grid min-w-0 gap-5">
        <section :class="card">
          <h3 class="flex items-center gap-2 text-sm font-semibold"><Inbox class="size-4 text-primary" />{{ t('收卡状态') }}</h3>
          <div class="grid items-end gap-4 sm:grid-cols-2">
            <Field :label="t('类型')" for="receiptKind">
              <NativeSelect id="receiptKind" v-model="kind" @change="fill"><option value="paper">{{ t('QSL卡') }}</option><option value="eqsl">{{ t('eQSL卡') }}</option></NativeSelect>
            </Field>
            <label class="flex h-10 items-center gap-2.5 rounded-lg border bg-card px-3.5 text-sm font-medium has-checked:border-success/50 has-checked:bg-success/10 has-checked:text-success">
              <input id="receiptReceived" v-model="received" type="checkbox" :disabled="marksReceived" class="size-4 accent-[var(--success)]">{{ t('已收妥') }}
            </label>
            <div class="grid gap-2">
              <DateParts v-model="date" id-prefix="receipt" required :label="t('收卡日期')" :labels="[t('收卡年份'), t('收卡月份'), t('收卡日')]" />
              <input id="receiptDate" type="hidden" :value="date">
            </div>
            <Field v-show="gallery && paper" id="receiptGridLabel" :label="t('对方网格')" for="receiptGrid">
              <Input id="receiptGrid" v-model="grid" maxlength="8" pattern="[A-Ra-r]{2}[0-9]{2}([A-Xa-x]{2}([0-9]{2})?)?" autocomplete="off" :disabled="!gallery || !paper" class="font-mono uppercase" />
            </Field>
          </div>
        </section>

        <section v-show="gallery" id="receiptGallery" :class="['receipt-gallery', card]">
          <div class="flex flex-wrap items-center gap-3">
            <h3 class="flex flex-1 items-center gap-2 text-sm font-semibold"><Camera class="size-4 text-primary" />{{ t(paper ? 'QSL 图片（本站）' : 'eQSL 图片（本站）') }}</h3>
            <span id="receiptImageCount" class="rounded-full bg-muted px-2 py-0.5 text-xs tabular-nums text-muted-foreground">{{ `${images.length + pending.length} / 6` }}</span>
          </div>
          <div id="receiptPhotos" class="receipt-photos grid grid-cols-2 gap-3 sm:grid-cols-3">
            <div v-for="(image, index) in images" :key="image.id" class="receipt-photo grid gap-1.5">
              <button type="button" class="image-preview aspect-[3/2] overflow-hidden rounded-lg border bg-muted" :title="t('查看图片')" @click="showPhotos(images, index)">
                <img v-if="thumb(image) && thumb(image) !== 'error'" :src="thumb(image)" :alt="photoAlt" class="size-full object-contain">
                <span v-else class="grid size-full place-items-center text-xs text-muted-foreground">{{ thumb(image) === 'error' ? t('图片读取失败') : '' }}</span>
              </button>
              <footer class="flex items-center gap-1"><span class="flex-1 text-xs text-muted-foreground">{{ t('已保存') }}</span><button type="button" :class="editButton" :title="t('编辑图片')" :aria-label="t('编辑图片')" @click="editImage(image)"><Crop class="size-4" /></button><button type="button" class="grid size-7 place-items-center rounded-md text-muted-foreground hover:bg-destructive/10 hover:text-destructive" :title="t('删除图片')" :aria-label="t('删除图片')" @click="deleteImage(image)"><X class="size-4" /></button></footer>
            </div>
            <div v-for="(item, index) in pending" :key="item.url" class="receipt-photo grid gap-1.5">
              <button type="button" disabled class="image-preview aspect-[3/2] overflow-hidden rounded-lg border border-dashed border-primary/50 bg-muted"><img :src="item.url" :alt="photoAlt" class="size-full object-contain"></button>
              <footer class="flex items-center gap-1"><span class="flex-1 text-xs font-medium text-primary">{{ t(isWhole(item.edit) ? '待上传' : '待上传 · 已裁切') }}</span><button type="button" :class="editButton" :title="t('编辑图片')" :aria-label="t('编辑图片')" @click="editPending(item)"><Crop class="size-4" /></button><button type="button" class="grid size-7 place-items-center rounded-md text-muted-foreground hover:bg-destructive/10 hover:text-destructive" :title="t('移除待上传图片')" :aria-label="t('移除待上传图片')" @click="dropPending(index)"><X class="size-4" /></button></footer>
            </div>
            <label v-if="images.length + pending.length < 6" :class="['grid aspect-[3/2] cursor-pointer place-items-center content-center gap-1 rounded-lg border border-dashed text-center text-xs text-muted-foreground transition-colors hover:border-primary/50 hover:text-primary', ((paper && !received) || busy) && 'pointer-events-none opacity-50']">
              <ImagePlus class="size-6" />{{ t('上传图片（最多 6 张，单张 ≤8MB）') }}
              <input id="receiptImages" ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp" multiple class="sr-only" :disabled="!gallery || (paper && !received)" @change="pick">
            </label>
          </div>
          <p v-if="!paper" id="receiptEqslHint" class="text-xs leading-relaxed text-muted-foreground">{{ t('上传后自动标记 eQSL 收妥；已收妥的保持不变。图片默认不显示、不公开，在“收到的 QSL”页勾选“显示 eQSL”后可以查看。') }}</p>
          <p v-else id="receiptPhotoHint" class="text-xs leading-relaxed text-muted-foreground">{{ t(received ? '卡片照片自动裁切并校正倾斜。需要旋转或调整时，请点击图片下方的裁切按钮。' : '上传图片前请勾选已收妥。') }}</p>
        </section>

        <section v-show="replyShown" id="receiptReply" :class="card">
          <fieldset :disabled="!replyShown" class="contents"><ReplyPlan ref="reply" prefix="receiptReply" :mail-allowed="!!row?.reply_mail_allowed && received" /></fieldset>
        </section>

        <div class="flex flex-wrap items-center gap-3">
          <Button id="receiptSave" type="submit">{{ saveLabel }}</Button>
          <a v-if="!embedded" v-show="row?.gallery_allowed" id="receiptMap" href="/received" class="inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline"><MapIcon class="size-4" />{{ t('QSL 地图') }}</a>
          <a v-if="!embedded" v-show="row?.reply_allowed" id="receiptReplyQueue" href="/shipments" class="inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline"><Send class="size-4" />{{ t('卡片寄送与回卡') }}</a>
        </div>
      </fieldset>
    </form>
    <PhotoViewer v-if="!embedded" />
    <ImageEditor ref="editor" />
  </div>
</template>
