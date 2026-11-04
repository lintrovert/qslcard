<script setup lang="ts">
// Receipt for one QSO (opened from the QSO log or the received-cards page): QSL or eQSL card, received and when, the
// sender's grid for the map, up to six of this site's card photos, and the reply-card plan. Changes are written back
// to Wavelog (or queued while it is offline; Wavelog wins on conflict). Rules as the old public/qso-receipt.js.
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { ArrowLeft, Camera, CloudOff, ImagePlus, Inbox, Map as MapIcon, Radio, Send, X } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { frequencyLabel } from '@/lib/qso'
import { photo, prepareImage } from '@/lib/records'
import { showPhotos } from '@/lib/viewer'
import Button from '@/components/ui/Button.vue'
import DateParts from '@/components/DateParts.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import PhotoViewer from '@/components/PhotoViewer.vue'
import ReplyPlan, { type PlanData } from '@/components/receipt/ReplyPlan.vue'

interface Image { id: number | string; width?: number; height?: number }
interface Receipt {
  COL_CALL: string; COL_TIME_ON: string; COL_FREQ?: unknown; COL_FREQ_RX?: unknown; COL_BAND?: string; COL_MODE?: string; COL_SUBMODE?: string
  COL_QSL_RCVD?: string | null; COL_QSLRDATE?: string | null; COL_EQSL_QSL_RCVD?: string | null; COL_EQSL_QSLRDATE?: string | null
  source?: string; gallery_allowed?: boolean; reply_allowed?: boolean; reply_mail_allowed?: boolean; offline?: boolean
  queued?: { kind: string; received: boolean; received_date?: string }[]
  local_receipt?: { type: 'card' | 'qso'; id: number | null; incoming_grid?: string; images: Image[] } | null
  reply_plan?: PlanData | null
}
const route = useRoute()
const id = String(route.query.qso_id || ''), source = route.query.source ? String(route.query.source) : ''
const row = ref<Receipt | null>(null), busy = ref(true), status = ref<(() => string) | null>(null), loadFailed = ref(false)
const kind = ref<'paper' | 'eqsl'>('paper'), received = ref(false), date = ref(''), grid = ref('')
const pending = ref<{ blob: Blob; url: string }[]>([])
const thumbs = ref<Record<string, string>>({})
const reply = ref<InstanceType<typeof ReplyPlan>>()
const fileInput = ref<HTMLInputElement>()

const paper = computed(() => kind.value === 'paper')
const gallery = computed(() => paper.value && !!row.value?.gallery_allowed)
const images = computed(() => row.value?.local_receipt?.images || [])
const replyShown = computed(() => paper.value && received.value && !!row.value?.reply_allowed)
const saveLabel = computed(() => t(gallery.value && pending.value.length ? '保存并上传图片' : '保存收卡记录'))
const say = (text: string) => { status.value = () => text }

const offlineText = computed(() => {
  const r = row.value
  if (!r) return ''
  const kinds = (r.queued || []).map(q => t(q.kind === 'paper' ? 'QSL卡' : 'eQSL卡') + (q.received ? t('已收妥（{0}）', [q.received_date]) : t('未收妥'))).join(t('、'))
  if (r.offline) return t('Wavelog 暂时无法连接，当前显示本站保存的日志。保存后修改会先存在本站，恢复连接后自动写回 Wavelog；如果 Wavelog 那边在此期间也改过这条记录，以 Wavelog 为准，本站的修改会被放弃并记入业务操作记录。') + (kinds ? ' ' + t('等待写回：{0}。', [kinds]) : '')
  return kinds ? t('这条 QSO 有离线期间的修改等待写回 Wavelog：{0}。下次拉取时自动处理；现在重新保存会以本次修改为准。', [kinds]) : ''
})
function fill() {
  const r = row.value!
  received.value = ['Y', 'V'].includes(String(r[paper.value ? 'COL_QSL_RCVD' : 'COL_EQSL_QSL_RCVD'] || ''))
  const value = String(r[paper.value ? 'COL_QSLRDATE' : 'COL_EQSL_QSLRDATE'] || '').slice(0, 10)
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
  try { for (const file of files) { const blob = await prepareImage(file); pending.value.push({ blob, url: URL.createObjectURL(blob) }) } status.value = null }
  catch (error) { say((error as Error).message) }
  finally { busy.value = false }
}
function dropPending(index: number) { URL.revokeObjectURL(pending.value[index].url); pending.value.splice(index, 1) }
async function deleteImage(image: Image) {
  if (busy.value || !confirm(t('删除这张本站 QSL 图片？不会删除 Wavelog 中的图片。'))) return
  busy.value = true
  try { await api(`/card-images.php?id=${encodeURIComponent(image.id)}`, { method: 'DELETE' }); row.value!.local_receipt!.images = images.value.filter(i => i.id !== image.id) }
  catch (error) { say((error as Error).message) }
  finally { busy.value = false }
}

async function save() {
  const r = row.value
  if (busy.value || !r) return
  if (paper.value && pending.value.length && !received.value) { say(t('上传图片前请勾选已收妥。')); return }
  if (!confirm(t('确认修改 {0} 的收卡状态？', [r.COL_CALL]))) return
  busy.value = true
  let saved = false
  try {
    const plan = replyShown.value ? reply.value?.value() : null
    const next = await api<Receipt>('/qso-receipt.php', { method: 'POST', body: JSON.stringify({
      qso_id: Number(id), source: r.source, kind: kind.value, received: received.value, received_date: date.value,
      incoming_grid: grid.value.trim().toUpperCase(), confirm_callsign: r.COL_CALL, ...(plan ? { reply_plan: plan } : {}),
    }) })
    row.value = next; saved = true
    reply.value?.fill(next.reply_plan || null)
    if (paper.value && next.gallery_allowed && next.local_receipt) {
      const target = row.value!.local_receipt! // the reactive copy, so each uploaded photo shows at once
      while (pending.value.length) {
        const item = pending.value[0], form = new FormData()
        form.append('image', item.blob, 'qsl.jpg')
        const image = await api<Image>(`/card-images.php?${target.type === 'card' ? 'card_id' : 'receipt_id'}=${target.id}`, { method: 'POST', body: form })
        target.images.push(image); pending.value.shift(); URL.revokeObjectURL(item.url)
      }
      grid.value = target.incoming_grid || ''
    }
    fill()
    const scheduled = next.reply_plan?.received && next.reply_plan.scheduled && !next.reply_plan.replied
    const inGallery = paper.value && next.gallery_allowed, receivedNow = received.value, hasGrid = !!next.local_receipt?.incoming_grid
    status.value = () => (next.offline
      ? t('已保存在本站，等待恢复连接后写回 Wavelog。') + (inGallery ? ' ' + t('图片仅保存在本站。') : '')
      : t(inGallery ? (receivedNow ? (hasGrid ? '已保存至 Wavelog 和本站 QSL 地图。图片仅保存在本站。' : '收卡和图片已保存；未填写有效网格，暂不在地图标点。') : '已取消收妥并从 QSL 地图隐藏，本站图片仍保留。') : 'Wavelog 收卡状态已更新。'))
      + (scheduled ? ' ' + t('已加入待寄出排期。') : '')
  } catch (error) {
    const message = (error as Error).message
    status.value = () => (saved ? t('收卡状态已保存，图片上传未完成：{0} 待上传图片已保留，可重试。', [message]) : message)
  } finally { busy.value = false }
}

onMounted(async () => {
  try {
    const data = await api<Receipt>(`/qso-receipt.php?qso_id=${encodeURIComponent(id)}${source ? '&source=' + encodeURIComponent(source) : ''}`, { cache: 'no-store' })
    row.value = data; grid.value = data.local_receipt?.incoming_grid || ''
    fill(); busy.value = false
    await nextTick(); reply.value?.fill(data.reply_plan || null)
  } catch (error) { loadFailed.value = true; say((error as Error).message) }
})
onBeforeUnmount(() => pending.value.forEach(item => URL.revokeObjectURL(item.url)))
const summary = computed(() => row.value ? `${row.value.COL_TIME_ON} UTC · ${frequencyLabel(row.value.COL_FREQ, row.value.COL_BAND, row.value.COL_FREQ_RX)} · ${row.value.COL_SUBMODE || row.value.COL_MODE || ''}` : '')
const card = 'grid gap-4 rounded-xl border bg-card p-4 shadow-xs sm:p-5'
</script>

<template>
  <div class="mx-auto grid max-w-4xl gap-5">
    <header class="flex flex-wrap items-center gap-3">
      <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-violet-500/12 text-violet-600 dark:text-violet-400"><Radio class="size-5" /></span>
      <div class="min-w-0 flex-1">
        <h2 id="receiptCall" class="font-mono text-xl font-semibold tracking-wide [overflow-wrap:anywhere]">{{ row?.COL_CALL || (loadFailed ? t('收卡记录') : t('正在读取')) }}</h2>
        <p id="receiptQso" class="text-sm text-muted-foreground tabular-nums">{{ summary }}</p>
      </div>
      <a href="/wavelog" class="inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline"><ArrowLeft class="size-4" />{{ t('返回日志') }}</a>
    </header>

    <p id="receiptOffline" role="note" :hidden="!offlineText" class="receipt-offline flex gap-2.5 rounded-xl border border-warning/40 bg-warning/10 px-4 py-3 text-sm leading-relaxed"><CloudOff class="mt-0.5 size-4 shrink-0 text-warning" /><span>{{ offlineText }}</span></p>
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
              <input id="receiptReceived" v-model="received" type="checkbox" class="size-4 accent-[var(--success)]">{{ t('已收妥') }}
            </label>
            <div class="grid gap-2">
              <DateParts v-model="date" id-prefix="receipt" required :label="t('收卡日期')" :labels="[t('收卡年份'), t('收卡月份'), t('收卡日')]" />
              <input id="receiptDate" type="hidden" :value="date">
            </div>
            <Field v-show="gallery" id="receiptGridLabel" :label="t('对方网格')" for="receiptGrid">
              <Input id="receiptGrid" v-model="grid" maxlength="8" pattern="[A-Ra-r]{2}[0-9]{2}([A-Xa-x]{2}([0-9]{2})?)?" autocomplete="off" :disabled="!gallery" class="font-mono uppercase" />
            </Field>
          </div>
        </section>

        <section v-show="gallery" id="receiptGallery" :class="['receipt-gallery', card]">
          <div class="flex flex-wrap items-center gap-3">
            <h3 class="flex flex-1 items-center gap-2 text-sm font-semibold"><Camera class="size-4 text-primary" />{{ t('QSL 图片（本站）') }}</h3>
            <span id="receiptImageCount" class="rounded-full bg-muted px-2 py-0.5 text-xs tabular-nums text-muted-foreground">{{ `${images.length + pending.length} / 6` }}</span>
          </div>
          <div id="receiptPhotos" class="receipt-photos grid grid-cols-2 gap-3 sm:grid-cols-3">
            <div v-for="(image, index) in images" :key="image.id" class="receipt-photo grid gap-1.5">
              <button type="button" class="image-preview aspect-[3/2] overflow-hidden rounded-lg border bg-muted" :title="t('查看图片')" @click="showPhotos(images, index)">
                <img v-if="thumb(image) && thumb(image) !== 'error'" :src="thumb(image)" :alt="t('{0} QSL卡', [row?.COL_CALL])" class="size-full object-contain">
                <span v-else class="grid size-full place-items-center text-xs text-muted-foreground">{{ thumb(image) === 'error' ? t('图片读取失败') : '' }}</span>
              </button>
              <footer class="flex items-center justify-between gap-2"><span class="text-xs text-muted-foreground">{{ t('已保存') }}</span><button type="button" class="grid size-7 place-items-center rounded-md text-muted-foreground hover:bg-destructive/10 hover:text-destructive" :title="t('删除图片')" :aria-label="t('删除图片')" @click="deleteImage(image)"><X class="size-4" /></button></footer>
            </div>
            <div v-for="(item, index) in pending" :key="item.url" class="receipt-photo grid gap-1.5">
              <button type="button" disabled class="image-preview aspect-[3/2] overflow-hidden rounded-lg border border-dashed border-primary/50 bg-muted"><img :src="item.url" :alt="t('{0} QSL卡', [row?.COL_CALL])" class="size-full object-contain"></button>
              <footer class="flex items-center justify-between gap-2"><span class="text-xs font-medium text-primary">{{ t('待上传') }}</span><button type="button" class="grid size-7 place-items-center rounded-md text-muted-foreground hover:bg-destructive/10 hover:text-destructive" :title="t('移除待上传图片')" :aria-label="t('移除待上传图片')" @click="dropPending(index)"><X class="size-4" /></button></footer>
            </div>
            <label v-if="images.length + pending.length < 6" :class="['grid aspect-[3/2] cursor-pointer place-items-center content-center gap-1 rounded-lg border border-dashed text-center text-xs text-muted-foreground transition-colors hover:border-primary/50 hover:text-primary', (!received || busy) && 'pointer-events-none opacity-50']">
              <ImagePlus class="size-6" />{{ t('上传图片（最多 6 张，单张 ≤8MB）') }}
              <input id="receiptImages" ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp" multiple class="sr-only" :disabled="!gallery || !received" @change="pick">
            </label>
          </div>
          <p v-if="!received" class="text-xs text-muted-foreground">{{ t('上传图片前请勾选已收妥。') }}</p>
        </section>

        <section v-show="replyShown" id="receiptReply" :class="card">
          <fieldset :disabled="!replyShown" class="contents"><ReplyPlan ref="reply" prefix="receiptReply" :mail-allowed="!!row?.reply_mail_allowed && received" /></fieldset>
        </section>

        <div class="flex flex-wrap items-center gap-3">
          <Button id="receiptSave" type="submit">{{ saveLabel }}</Button>
          <a v-show="row?.gallery_allowed" id="receiptMap" href="/received" class="inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline"><MapIcon class="size-4" />{{ t('QSL 地图') }}</a>
          <a v-show="row?.reply_allowed" id="receiptReplyQueue" href="/shipments" class="inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline"><Send class="size-4" />{{ t('卡片寄送与回卡') }}</a>
        </div>
      </fieldset>
    </form>
    <PhotoViewer />
  </div>
</template>
