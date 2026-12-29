<script setup lang="ts">
// 拍照录卡 dialog (收到的 QSL): photos of one received card (front and back) → what the service read, to be corrected here
// → the QSOs of this log it may confirm, with what agrees and what does not; the clear ones come ticked. The photos are
// cut to the card and turned upright, and only the picture side is ticked to be kept; both can be changed per photo. Nothing is
// stored until 登记收卡: each ticked QSO is then marked received and gets the kept photos, like on its receipt page. A failed
// step can be repeated without doing the finished ones again, or that QSO unticked to go on with the others. Afterwards the dialog is ready for the next card.
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { Camera, Check, Crop, Plus, RefreshCw, ScanText, X } from 'lucide-vue-next'
import { ensureThirdParty, NOT_AUTHORIZED } from '@/lib/agreement'
import { api } from '@/lib/api'
import { applyEdit, findCard, untouched, WHOLE, type Edit } from '@/lib/card-crop'
import { checkNotes, loadScan, matchCard, NOT_CONFIGURED, readCard, SCAN_PHOTO_MB, SCAN_PHOTOS, type ScanMatch, type ScanPhoto, type ScanState } from '@/lib/card-scan'
import { t } from '@/lib/i18n'
import { frequencyLabel } from '@/lib/qso'
import { prepareImage, today } from '@/lib/records'
import { showPhotos } from '@/lib/viewer'
import { standalone } from '@/lib/home-screen'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'
import DateParts from '@/components/DateParts.vue'
import ImageEditor from '@/components/records/ImageEditor.vue'
import DateTimeParts from '@/components/DateTimeParts.vue'

interface Entry { key: number; when: string; invalid: boolean; band: string; mode: string; rst: string; date: string; swapped: string }
// cut: the card cut out of the photo and turned upright, 'full' when there is nothing to do, null when its edges are not clear
interface Photo { file: File; blob: Blob; url: string; side: ScanPhoto['side']; cut: { blob: Blob; url: string; edit: Edit } | 'full' | null; whole: boolean; keep: boolean }
interface Progress { target: { type: string; id: number } | null; images: number; done: boolean }
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ saved: [] }>()

const state = ref<ScanState | null>(null), step = ref<'photos' | 'result'>('photos'), busy = ref<'' | 'load' | 'pick' | 'read' | 'match' | 'save'>('')
const message = ref<(() => string) | null>(null), failed = ref(false), seconds = ref(0)
const photos = ref<Photo[]>([])
const card = reactive({ call: '', grid: '', entries: [] as Entry[] }), matched = ref('')   // matched: the fields the list below was made for
const matches = ref<ScanMatch[]>([]), picked = ref(new Set<number>()), progress = ref<Record<number, Progress>>({})
const received = ref(today()), usage = ref<{ scans: number; limit: number } | null>(null)
let nextKey = 0

const say = (text: (() => string) | null, error = false) => {
  message.value = text; failed.value = error
  if (text) void nextTick(() => document.getElementById('cardScanMessage')?.scrollIntoView({ block: 'nearest' }))   // it is below a long list
}
const fail = (error: unknown) => { const text = (error as Error).message; say(() => text, true) }
const shown = (p: Photo) => p.cut && p.cut !== 'full' && !p.whole ? p.cut : p   // as it will be stored
const kept = computed(() => photos.value.filter(p => p.keep))
const pictured = computed(() => photos.value.some(p => p.side === 'picture' || p.side === 'both'))
const locked = computed(() => !!busy.value && busy.value !== 'load')   // no closing in the middle of a step
const chosen = computed(() => matches.value.filter(m => picked.value.has(m.qso_id)))
const started = computed(() => Object.values(progress.value).some(p => p.target || p.done))   // part of the card is saved
const fields = () => JSON.stringify([card.call.trim().toUpperCase(), card.entries.map(e => [e.when, e.band.trim(), e.mode.trim()])])
const edited = computed(() => step.value === 'result' && fields() !== matched.value)

watch(open, now => { if (now) void start(); else if (!locked.value) reset() })
async function start() {
  reset(); busy.value = 'load'
  try { state.value = await loadScan() } catch (error) { state.value = null; fail(error) }
  finally { busy.value = '' }
}
const release = (p: Photo) => { URL.revokeObjectURL(p.url); if (p.cut && p.cut !== 'full') URL.revokeObjectURL(p.cut.url) }
function dropPhotos() { photos.value.forEach(release); photos.value = [] }
function reset() {
  dropPhotos(); step.value = 'photos'; say(null)
  Object.assign(card, { call: '', grid: '', entries: [] }); matches.value = []; picked.value = new Set(); progress.value = {}; received.value = today()
}
onBeforeUnmount(dropPhotos)

async function pick(event: Event) {
  const input = event.target as HTMLInputElement, files = [...(input.files || [])]
  input.value = ''
  if (!files.length) return
  if (files.length + photos.value.length > SCAN_PHOTOS) { say(() => t('一次最多识别 2 张照片（正面和背面）。'), true); return }
  busy.value = 'pick'; say(null)
  try { for (const file of files) { const blob = await prepareImage(file, SCAN_PHOTO_MB); photos.value.push({ file, blob, url: URL.createObjectURL(blob), side: '', cut: null, whole: false, keep: false }) } }
  catch (error) { fail(error) }
  finally { busy.value = '' }
}
function dropPhoto(index: number) { release(photos.value[index]); photos.value.splice(index, 1) }
// kept by default: the picture side; a side with the picture and the contact on it only when there is no other
async function sortOut(told: ScanPhoto[]) {
  const main = told.some(p => p.side === 'picture') ? 'picture' : 'both'
  for (const [index, p] of photos.value.entries()) {
    p.side = told[index]?.side || ''; p.keep = p.side === main
    // a photo that cannot be cut is used whole
    const corners = await findCard(p.file, told[index]?.box || null).catch(() => null)
    const edit: Edit = { corners: Array.isArray(corners) ? corners : WHOLE, turns: told[index]?.turn || 0 }
    if (!Array.isArray(corners) && !edit.turns) { p.cut = corners; continue }
    p.cut = await applyEdit(p.file, edit).then(blob => ({ blob, url: URL.createObjectURL(blob), edit })).catch(() => null)
  }
}
const editor = ref<InstanceType<typeof ImageEditor>>()
// opened from the Home Screen there are no tabs: the page's own photo viewer instead
function zoom(event: Event, index: number) { if (standalone) { event.preventDefault(); showPhotos(photos.value.map(p => ({ id: shown(p).url })), index) } }
function editPhoto(p: Photo) {
  const now = p.cut && p.cut !== 'full' && !p.whole ? p.cut : null
  editor.value?.show(p.file, { edit: now?.edit || untouched(), apply: (blob, edit) => { if (p.cut && p.cut !== 'full') URL.revokeObjectURL(p.cut.url); p.cut = { blob, url: URL.createObjectURL(blob), edit }; p.whole = false } })
}

const entry = (q: Partial<Entry> & { time?: string }): Entry => ({ key: nextKey++, invalid: false, when: q.date ? q.date + (q.time ? ' ' + q.time : '') : '', band: q.band || '', mode: q.mode || '', rst: q.rst || '', date: q.date || '', swapped: q.swapped || '' })
function show(list: ScanMatch[]) {
  matches.value = list; progress.value = {}
  picked.value = new Set(list.filter(m => m.suggested).map(m => m.qso_id)); matched.value = fields()
}
async function read() {
  if (busy.value || !photos.value.length) return
  if (!(await ensureThirdParty())) { say(() => t(NOT_AUTHORIZED), true); return }   // asked once per account, not per card
  busy.value = 'read'; seconds.value = 0; say(() => t('正在识别，已用 {0} 秒，请勿关闭窗口。', [seconds.value]))
  const clock = window.setInterval(() => { seconds.value++ }, 1000)
  try {
    const result = await readCard(photos.value.map(p => p.blob))
    Object.assign(card, { call: result.card.call, grid: result.card.grid, entries: result.card.qsos.map(entry) })
    await sortOut(result.photos)
    usage.value = result.usage; step.value = 'result'; show(result.matches)
    say(card.call ? null : () => t('未识别到呼号，请填写后点击“重新匹配”。'))
  } catch (error) { fail(error) }
  finally { window.clearInterval(clock); busy.value = '' }
}
async function match() {
  if (busy.value) return
  if (!card.call.trim()) { say(() => t('请填写正确的呼号。'), true); return }
  if (card.entries.some(e => e.invalid)) { say(() => t('请填写完整、有效的日期和时间。'), true); return }
  busy.value = 'match'; say(null)
  try {
    show((await matchCard(card.call.trim(), card.entries.map(e => {
      const [date = '', time = ''] = e.when.split(' ')
      // an unchanged date whose day and month may be exchanged stays that way
      return { date, time, band: e.band, mode: e.mode, date_text: e.swapped && date === e.date ? date.split('-').reverse().join('/') : null }
    }))).matches)
  } catch (error) { fail(error) }
  finally { busy.value = '' }
}
// a complaint about a field goes away once it is changed (not while a half-saved card waits)
watch([() => fields() + card.grid, received], () => { if (failed.value && !busy.value && !started.value) say(null) })
function toggle(id: number, on: boolean) { const next = new Set(picked.value); if (on) next.add(id); else next.delete(id); picked.value = next }

const gridOk = computed(() => /^([A-R]{2}[0-9]{2}([A-X]{2}([0-9]{2})?)?)?$/i.test(card.grid.trim()))
async function save() {
  if (busy.value || !chosen.value.length) return
  if (!gridOk.value) { say(() => t('对方网格格式不正确。'), true); return }
  if (!received.value) { say(() => t('请填写收卡日期。'), true); return }
  busy.value = 'save'; say(() => t('正在保存'))
  const grid = card.grid.trim().toUpperCase(), calls = [...new Set(chosen.value.map(m => m.call_sign))].join('、')
  let current = ''
  try {
    for (const m of chosen.value) {
      current = m.call_sign + ' ' + m.time_on.slice(0, 16)
      const p = progress.value[m.qso_id] ||= { target: null, images: 0, done: false }
      if (p.done) continue
      if (!p.target) {
        // an earlier receipt keeps its date, and its grid when the card shows none
        const row = await api<{ local_receipt?: { type: string; id: number | null } | null }>('/qso-receipt.php', { method: 'POST', body: JSON.stringify({
          qso_id: m.qso_id, kind: 'paper', received: true, received_date: (m.received && m.received_date) || received.value, confirm_callsign: m.call_sign, ...(grid ? { incoming_grid: grid } : {}),
        }) })
        if (!row.local_receipt?.id) throw new Error(t('收卡状态已保存，图片未能保存。'))
        p.target = { type: row.local_receipt.type, id: row.local_receipt.id }
      }
      while (p.images < kept.value.length) {
        const form = new FormData(); form.append('image', shown(kept.value[p.images]).blob, 'qsl.jpg')
        await api(`/card-images.php?${p.target.type === 'card' ? 'card_id' : 'receipt_id'}=${p.target.id}`, { method: 'POST', body: form })
        p.images++
      }
      p.done = true
    }
    const count = chosen.value.length
    emit('saved'); reset(); say(() => t('已登记 {0} 的 {1} 条 QSO，可继续识别下一张。', [calls, count]))
  } catch (error) {
    const text = (error as Error).message
    if (started.value) emit('saved')
    say(() => t('{0} 未完成：{1} 再次点击“登记收卡”可继续。', [current, text]), true)
  } finally { busy.value = '' }
}
const box = 'rounded-lg border bg-card'
</script>

<template>
  <NativeDialog id="cardScanDialog" v-model:open="open" :title="t('拍照录卡')" :description="t('每次识别一张卡片，正面和背面各一张照片')" size="lg" :locked="locked" persistent close-id="cardScanClose">
    <div class="grid gap-5" :aria-busy="!!busy">
      <!-- not set up yet -->
      <div v-if="state && !state.ready" id="cardScanSetup" class="grid justify-items-start gap-3 rounded-lg border border-dashed px-4 py-5 text-sm leading-relaxed">
        <p>{{ t(!state.site_enabled ? '系统管理员已在站点功能中关闭拍照录卡。' : state.configured ? '拍照录卡尚未开启。请先在用户设置 → 第三方接口中填写识别服务的 API 密钥并开启。' : NOT_CONFIGURED) }}</p>
        <RouterLink v-if="state.site_enabled && state.configured" to="/account#tab-services" class="font-medium text-primary hover:underline">{{ t('前往设置') }}</RouterLink>
      </div>

      <template v-else-if="state">
        <!-- photos -->
        <section class="grid gap-3" aria-labelledby="cardScanPhotosTitle">
          <h3 id="cardScanPhotosTitle" class="text-sm font-semibold">{{ t('卡片照片') }}</h3>
          <div id="cardScanPhotos" class="grid grid-cols-2 gap-3">
            <div v-for="(item, index) in photos" :key="item.url" class="relative">
              <a :href="shown(item).url" target="_blank" rel="noopener" class="cardScanZoom block cursor-zoom-in rounded-lg outline-none focus-visible:ring-[3px] focus-visible:ring-ring" :title="t('在新标签页查看大图')" @click="zoom($event, index)">
                <img :src="shown(item).url" :alt="t('卡片照片 {0}', [index + 1])" class="aspect-[3/2] w-full rounded-lg border bg-muted object-contain">
              </a>
              <button v-if="step === 'photos'" type="button" class="cardScanDrop absolute top-1.5 right-1.5 grid size-8 place-items-center rounded-full border bg-background/95 text-destructive shadow-sm" :disabled="!!busy" :aria-label="t('移除照片 {0}', [index + 1])" @click="dropPhoto(index)"><X class="size-4" /></button>
              <div v-if="step === 'result'" class="cardScanKeep mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                <label class="flex cursor-pointer items-center gap-2 has-disabled:cursor-not-allowed has-disabled:opacity-60"><input v-model="item.keep" type="checkbox" class="size-4 accent-primary" :disabled="!!busy || started">{{ t(item.side === 'data' ? '保存信息面' : item.side ? '保存图案面' : '保存照片') }}</label>
                <button type="button" class="cardScanEdit inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline disabled:opacity-60" :disabled="!!busy || started" @click="editPhoto(item)"><Crop class="size-3.5" />{{ t('编辑图片') }}</button>
                <button v-if="item.cut && item.cut !== 'full'" type="button" class="cardScanWhole text-xs font-medium text-primary hover:underline disabled:opacity-60" :disabled="!!busy || started" @click="item.whole = !item.whole">{{ t(item.whole ? '使用裁切图' : '使用原图') }}</button>
                <span v-else-if="!item.cut" class="text-xs text-muted-foreground">{{ t('未能确定卡片边缘，保留原图') }}</span>
              </div>
            </div>
            <label v-if="step === 'photos' && photos.length < SCAN_PHOTOS" class="grid aspect-[3/2] cursor-pointer content-center justify-items-center gap-2 rounded-lg border border-dashed px-2 text-center text-sm text-muted-foreground hover:border-primary hover:text-primary has-focus-visible:ring-[3px] has-focus-visible:ring-ring has-disabled:cursor-not-allowed has-disabled:opacity-60">
              <Camera class="size-6" aria-hidden="true" /><span>{{ t(photos.length ? '添加另一面' : '拍照或选择图片') }}</span>
              <input id="cardScanFiles" type="file" accept="image/jpeg,image/png,image/webp" multiple class="sr-only" :disabled="!!busy" @change="pick">
            </label>
          </div>
          <p v-if="step === 'photos'" class="text-xs leading-relaxed text-muted-foreground">{{ t('请务必拍摄写有通联日期和时间的一面。照片清晰、端正、无反光时识别更准确。') }}</p>
          <p v-else id="cardScanKept" class="text-xs leading-relaxed text-muted-foreground">{{ t(kept.length ? '仅保存勾选的照片，默认只保存图案面。' : pictured ? '未勾选照片，登记时不保存图片。' : '未识别到图案面，登记时不保存图片。如需保存，请勾选照片。') }}</p>
        </section>

        <!-- what was read -->
        <template v-if="step === 'result'">
          <section class="grid gap-3" aria-labelledby="cardScanReadTitle">
            <div class="flex flex-wrap items-baseline gap-x-3"><h3 id="cardScanReadTitle" class="text-sm font-semibold">{{ t('识别结果') }}</h3><p class="text-xs text-muted-foreground">{{ t('结果可能有误，请对照照片核对。') }}</p></div>
            <div class="grid gap-3 sm:grid-cols-2">
              <Field :label="t('对方呼号')" for="cardScanCall"><Input id="cardScanCall" v-model="card.call" maxlength="32" autocomplete="off" spellcheck="false" class="font-mono uppercase" :disabled="!!busy || started" /></Field>
              <Field :label="t('对方网格')" for="cardScanGrid"><Input id="cardScanGrid" v-model="card.grid" maxlength="8" autocomplete="off" spellcheck="false" class="font-mono uppercase" :aria-invalid="!gridOk" :disabled="!!busy || started" /></Field>
            </div>
            <ul id="cardScanEntries" class="grid gap-3">
              <li v-for="(item, index) in card.entries" :key="item.key" :class="[box, 'grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] items-end gap-3 p-3 sm:grid-cols-[minmax(0,1fr)_6rem_7rem_auto]']">
                <Field class="col-span-3 sm:col-span-1" :label="t('通联时间（UTC）')" :for="`cardScanTime${index}Year`"><DateTimeParts :id-prefix="`cardScanTime${index}`" v-model="item.when" v-model:invalid="item.invalid" time-optional :disabled="!!busy || started" /></Field>
                <Field :label="t('波段')" :for="`cardScanBand${index}`"><Input :id="`cardScanBand${index}`" v-model="item.band" maxlength="12" autocomplete="off" :disabled="!!busy || started" /></Field>
                <Field :label="t('模式')" :for="`cardScanMode${index}`"><Input :id="`cardScanMode${index}`" v-model="item.mode" maxlength="20" autocomplete="off" class="uppercase" :disabled="!!busy || started" /></Field>
                <Button variant="ghost" size="icon" class="cardScanDropEntry" :disabled="!!busy || started" :aria-label="t('移除第 {0} 条通联', [index + 1])" @click="card.entries.splice(index, 1)"><X /></Button>
                <p v-if="item.rst || (item.swapped && item.when.startsWith(item.date))" class="col-span-3 text-xs text-muted-foreground sm:col-span-4">
                  <span v-if="item.rst" class="mr-3">{{ t('信号报告 {0}', [item.rst]) }}</span><span v-if="item.swapped && item.when.startsWith(item.date)">{{ t('卡上日月顺序不明，也可能是 {0}。', [item.swapped]) }}</span>
                </p>
              </li>
            </ul>
            <div class="flex flex-wrap gap-2">
              <Button id="cardScanAddEntry" variant="outline" size="sm" :disabled="!!busy || started || card.entries.length >= 8" @click="card.entries.push(entry({}))"><Plus />{{ t('添加一条通联') }}</Button>
              <Button id="cardScanMatch" :variant="edited ? 'default' : 'outline'" size="sm" :disabled="!!busy || started" @click="match"><RefreshCw :class="busy === 'match' && 'animate-spin'" />{{ t('重新匹配') }}</Button>
            </div>
          </section>

          <section class="grid gap-3" aria-labelledby="cardScanMatchTitle">
            <h3 id="cardScanMatchTitle" class="text-sm font-semibold">{{ t('日志中的 QSO') }}</h3>
            <p v-if="edited" id="cardScanEdited" class="text-xs text-warning">{{ t('识别结果已修改，请点击“重新匹配”更新列表。') }}</p>
            <ul v-if="matches.length" id="cardScanMatches" class="grid gap-2">
              <li v-for="m in matches" :key="m.qso_id">
                <label :class="[box, 'flex cursor-pointer items-start gap-3 px-3 py-2.5 text-sm has-checked:border-primary/60 has-checked:bg-primary/6 has-disabled:cursor-not-allowed']">
                  <input type="checkbox" class="mt-1 size-4 shrink-0 accent-primary" :value="m.qso_id" :checked="picked.has(m.qso_id)" :disabled="!!busy || progress[m.qso_id]?.done" @change="toggle(m.qso_id, ($event.target as HTMLInputElement).checked)">
                  <span class="grid min-w-0 flex-1 gap-1">
                    <span class="flex flex-wrap items-baseline gap-x-3 gap-y-0.5"><strong class="font-mono text-[15px] font-semibold tracking-wide">{{ m.call_sign }}</strong><span class="text-muted-foreground tabular-nums">{{ m.time_on }} UTC</span></span>
                    <span class="text-xs text-muted-foreground">{{ frequencyLabel(m.freq_hz, m.band, m.freq_rx_hz) }} · {{ m.mode }}<template v-if="m.gridsquare"> · {{ m.gridsquare }}</template><template v-if="m.station_callsign"> · {{ t('本台') }} {{ m.station_callsign }}</template></span>
                    <span class="cardScanChecks flex flex-wrap gap-1.5">
                      <Badge v-for="note in checkNotes(m)" :key="note.field" :tone="note.tone">{{ t(note.text) }}</Badge>
                      <Badge v-if="m.received" tone="info">{{ m.received_date ? t('已收卡 {0}，日期不变', [m.received_date]) : t('已收卡') }}</Badge>
                      <Badge v-if="m.has_image">{{ t('已有图片') }}</Badge>
                      <Badge v-if="progress[m.qso_id]?.done" tone="success"><Check class="size-3" />{{ t('已登记') }}</Badge>
                    </span>
                  </span>
                </label>
              </li>
            </ul>
            <p v-else id="cardScanNone" class="rounded-lg border border-dashed px-4 py-5 text-sm leading-relaxed text-muted-foreground">{{ t('日志中未找到对应的 QSO。请核对呼号和日期后重新匹配；如日志中确无记录，请先在 LogBook 中新增。') }}</p>
            <div v-if="matches.length" class="grid gap-1.5 sm:max-w-xs">
              <DateParts v-model="received" id-prefix="cardScanReceived" required :label="t('收卡日期')" :labels="[t('收卡年份'), t('收卡月份'), t('收卡日')]" :disabled="!!busy || started" />
            </div>
            <p v-if="chosen.length > 1 && kept.length" id="cardScanMany" class="text-xs text-muted-foreground">{{ t('勾选的照片将保存到所选的每条 QSO。') }}</p>
          </section>
        </template>
      </template>
      <p v-else-if="busy === 'load'" class="text-sm text-muted-foreground">{{ t('正在读取') }}</p>

      <p id="cardScanMessage" role="status" :data-error="String(failed)" :class="['text-sm leading-relaxed empty:hidden', failed ? 'text-destructive' : 'text-muted-foreground']">{{ message?.() || '' }}</p>
    </div>
    <template v-if="state?.ready" #footer>
      <span v-if="usage" id="cardScanCount" class="text-xs text-muted-foreground tabular-nums">{{ t('本月已识别 {0} / {1} 次', [usage.scans, usage.limit]) }}</span>
      <span class="flex-1" />
      <Button v-if="step === 'photos'" id="cardScanRead" :disabled="!!busy || !photos.length" @click="read"><ScanText :class="busy === 'read' && 'animate-pulse'" />{{ t(busy === 'read' ? '正在识别' : '识别') }}</Button>
      <template v-else>
        <Button id="cardScanAgain" variant="outline" :disabled="!!busy" @click="reset">{{ t('更换卡片') }}</Button>
        <Button id="cardScanSaveReceipts" :disabled="!!busy || !chosen.length" @click="save"><Check />{{ t('登记收卡（{0} 条 QSO）', [chosen.length]) }}</Button>
      </template>
    </template>
  </NativeDialog>
  <ImageEditor ref="editor" />
</template>
