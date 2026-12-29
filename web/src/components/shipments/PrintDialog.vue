<script setup lang="ts">
// Print window: QR label / address label / envelope, live preview of each page, print settings remembered per
// browser, and the card-notice status of the printed cards. Pages are measured in a hidden host, validated, then
// placed in #labelPrintRoot (the only thing printed). Same rules as the old public/shipments.js print dialog.
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { BellOff, ChevronLeft, ChevronRight, Printer, RefreshCw, RotateCcw } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { language, t } from '@/lib/i18n'
import { ios, standalone } from '@/lib/home-screen'
import * as label from '@/lib/print/label'
import { isLocal } from '@/lib/print/qr'
import { createEnvelope } from '@/lib/print/envelope'
import { printLanguages, savedPrintLanguage, savePrintLanguage, type PrintLanguage } from '@/lib/print/text'
import {
  describe, hooks, load, mailAction, mailState, notifyPrint, prepare, refreshMailStatus, resetPolls, sendNotice, setSkip, skipAction, stopMailWatch, store,
  type ShipmentCard,
} from '@/lib/shipments'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import Input from '@/components/ui/Input.vue'
import EnvelopeControls from './EnvelopeControls.vue'

const media = ref<'label' | 'envelope'>('label')
const mode = ref<'qr' | 'address' | 'both'>('qr')   // both: an address label and a QR label of the same size
const includeReturnLabel = ref(false)
// address labels: with the card ID below the address, or without; remembered per browser
const addressCardId = ref(true)
try { addressCardId.value = localStorage.getItem('qsl_label_address_id') !== '0' } catch { /* private mode */ }
function setAddressCardId(value: boolean) { addressCardId.value = value; try { localStorage.setItem('qsl_label_address_id', value ? '1' : '0') } catch { /* private mode */ } build() }
// language of the words printed next to the QR code ("auto" = each recipient's own); remembered per browser
const printLanguage = ref<PrintLanguage>(savedPrintLanguage())
// Labels wider than tall (60 × 40): Chrome hands the printer a portrait page plus a "landscape" flag, which many
// thermal-label drivers ignore — the label comes out turned 90° over 1½ labels although the preview is right. With
// this on, the page size is left to the printer's own paper setting; orientation is fixed to portrait (the paper as the
// driver defines it, e.g. DP30P "F 60 x 40 mm" = 60 wide) because Edge otherwise offers and remembers landscape. Remembered.
const printerPaper = ref(false)
try { printerPaper.value = localStorage.getItem('qsl_label_printer_paper') === '1' } catch { /* private mode */ }
const wide = computed(() => Number(s.width) > Number(s.height))
function setPrinterPaper(value: boolean) { printerPaper.value = value; try { localStorage.setItem('qsl_label_printer_paper', value ? '1' : '0') } catch { /* private mode */ } build() }
const languageNames: Record<PrintLanguage, string> = { auto: '自动（按收件人）', zh: '中文', en: 'English', ja: '日本語', fr: 'Français', ru: 'Русский' }
const s = reactive({ preset: '50x30', width: '50', height: '30', dpi: '203', copies: '1', offsetX: '0', offsetY: '0' })
const index = ref(0), count = ref(0), ready = ref(false), shown = ref(false)
const error = ref(''), warning = ref(''), sheets = ref('')
const owner = reactive({ status: 'idle' as 'idle' | 'loading' | 'loaded' | 'failed', address: '', error: '' })
let ownerController: AbortController | undefined, labelGeneration = 0, envelopePages: HTMLElement[] = []
const previewEl = ref<HTMLElement>(), rootEl = ref<HTMLElement>(), measureEl = ref<HTMLElement>()
let pageStyle: HTMLStyleElement

const env = createEnvelope(() => { if (media.value === 'envelope') build() }, () => printLanguage.value)
const printsQr = () => (media.value === 'envelope' ? env.hasQr() : mode.value !== 'address')
hooks.printsQr = printsQr
const includeReturn = () => media.value === 'label' && mode.value !== 'qr' && includeReturnLabel.value
// QR labels: one per card, so an envelope with a card per QSO (request details) prints each of its cards; address
// labels and envelopes: one per envelope
const qrCards = (card: ShipmentCard) => (mode.value === 'address' ? [] : [card, ...(card.bundle?.labels || [])])
const needsOwnerAddress = () => (media.value === 'envelope' ? env.needsOwner(store.labels) : includeReturn() && store.labels.some(card => !String(card.return_address || '').trim()))

// remembered label settings
try {
  const saved = JSON.parse(localStorage.getItem('qsl_label_settings') || 'null')
  if (saved) {
    const valid = label.settings(saved.width, saved.height, saved.dpi, saved.offsetX, saved.offsetY)
    Object.assign(s, { width: String(valid.width), height: String(valid.height), dpi: String(valid.dpi), offsetX: String(valid.offsetX), offsetY: String(valid.offsetY) })
    const value = `${valid.width}x${valid.height}`
    s.preset = ['40x30', '50x30', '60x40', '60x80'].includes(value) ? value : 'custom'
  }
} catch { /* ignore broken settings */ }

const title = computed(() => t(store.test ? '打印校准标签' : media.value === 'envelope' ? '信封打印' : mode.value === 'both' ? '地址和二维码标签' : mode.value === 'address' ? '地址标签' : '二维码标签'))
const mailPanel = computed(() => !store.test && printsQrRef.value && store.labels.length > 0)
const printsQrRef = computed(() => (media.value === 'envelope' ? env.state.content !== 'address' : mode.value !== 'address'))
const mailSummary = computed(() => {
  const counts: Record<string, number> = {}
  for (const card of store.labels) { const key = describe(card); counts[key] = (counts[key] || 0) + 1 }
  return Object.entries(counts).map(([text, n]) => t('{0} {1} 条', [t(text), n])).join(t('；'))
})
// while queuing: progress; afterwards: the batch result plus where each printed card's notice stands
const noticeText = computed(() => {
  const notice = store.notice?.() || ''
  if (store.notificationBusy || !store.mailPanelUsed) return notice
  return [notice, mailSummary.value].filter(Boolean).join(t('；'))
})

function invalidate() {
  ready.value = false; shown.value = false
  rootEl.value?.replaceChildren(); measureEl.value?.replaceChildren(); previewEl.value?.replaceChildren(); sheets.value = ''
}
function preview() {
  const target = previewEl.value!, root = rootEl.value!
  const copies = Number(s.copies)
  const source = media.value === 'envelope' ? envelopePages[index.value] : root.querySelectorAll<HTMLElement>('.qsl-print-label')[index.value * copies]
  target.replaceChildren(); shown.value = false
  if (!source) return
  const box = document.createElement('div'); box.className = 'label-preview-box'
  const clone = source.cloneNode(true) as HTMLElement; box.append(clone); target.append(box)
  const w = parseFloat(source.style.width) * 96 / 25.4, h = parseFloat(source.style.height) * 96 / 25.4
  const scale = Math.min(2, Math.max(0.1, (target.clientWidth - 32) / w), 380 / h)
  box.style.width = `${w * scale}px`; box.style.height = `${h * scale}px`; clone.style.transform = `scale(${scale})`
  if (media.value === 'envelope') { env.show(store.labels[index.value], owner.address); env.bindPreview(clone) }
  shown.value = true
}
function readOwnerAddress() {
  const generation = labelGeneration
  ownerController?.abort(); ownerController = new AbortController(); owner.status = 'loading'
  api<{ return_address?: unknown }>('/settings.php', { signal: ownerController.signal }).then(data => {
    if (generation !== labelGeneration) return
    if (typeof data?.return_address !== 'string') throw new Error(t('默认回邮地址响应无效。'))
    owner.address = data.return_address; owner.status = 'loaded'; owner.error = ''
  }).catch(err => {
    if (generation !== labelGeneration || err.name === 'AbortError') return
    owner.status = 'failed'; owner.error = t('无法读取默认回邮地址：{0}', [err.message])
  }).finally(() => { if (generation === labelGeneration && store.dialogOpen) build() })
}

function build() {
  invalidate(); error.value = ''; warning.value = ''; envelopePages = []
  if (!store.labels.length || !measureEl.value) return
  const measure = measureEl.value
  try {
    if (media.value === 'envelope') { buildEnvelopes(); return }
    if ([s.width, s.height, s.dpi, s.copies, s.offsetX, s.offsetY].some(v => !String(v).trim())) throw new Error(t('请填写完整的打印设置。'))
    const options = label.settings(s.width, s.height, s.dpi, s.offsetX, s.offsetY)
    const copies = Number(s.copies)
    const addressed = mode.value === 'qr' ? 0 : includeReturn() ? 2 : 1   // address labels for each envelope
    const wanted = store.labels.reduce((sum, card) => sum + addressed + qrCards(card).length, 0)
    if (!Number.isInteger(copies) || copies < 1 || copies > 20 || copies * wanted > 200) throw new Error(t('每张份数须为 1–20，本次最多打印 200 张标签。'))
    if (needsOwnerAddress()) {
      if (owner.status === 'idle') readOwnerAddress()
      if (owner.status === 'loading') { warning.value = t('正在读取默认回邮地址'); return }
      if (owner.status === 'failed') throw new Error(owner.error)
    }
    const pages: HTMLElement[] = []
    for (const card of store.labels) {
      const made: HTMLElement[] = []
      if (addressed) made.push(label.createAddress(card, { ...options, cardId: addressCardId.value, language: printLanguage.value }, measure))
      if (includeReturn()) made.push(label.createAddress(card, { ...options, cardId: addressCardId.value, kind: 'return', returnAddress: String(card.return_address || '').trim() || owner.address }, measure))
      for (const item of qrCards(card)) made.push(label.create(item, { ...options, test: store.test, language: printLanguage.value }, measure))
      for (const page of made) for (let i = 0; i < copies; i++) pages.push(page.cloneNode(true) as HTMLElement)
    }
    count.value = pages.length / copies; index.value = Math.max(0, Math.min(index.value, count.value - 1))
    rootEl.value!.replaceChildren(...pages); measure.replaceChildren()
    pageStyle.textContent = printerPaper.value ? '@page { size: portrait; margin: 0; }' : `@page { size: ${options.width}mm ${options.height}mm; margin: 0; }`
    const warnings: string[] = []
    if (pages.some(page => Number(page.dataset.fontPt) < 8)) warnings.push(t('部分地址行数较多，文字已缩小；改用更大的标签可放大文字。'))
    if (!store.test && store.labels.flatMap(qrCards).some(isLocal)) warnings.push(t('当前签收地址为本机地址，外部收件人无法访问。'))
    warning.value = warnings.join('\n')
    sheets.value = t('{0} × {1} mm · {2} 张', [options.width, options.height, pages.length])
    ready.value = true; preview()
    try { localStorage.setItem('qsl_label_settings', JSON.stringify({ ...options, preset: s.preset })) } catch { /* private mode */ }
  } catch (err) { invalidate(); error.value = (err as Error).message }
}
function buildEnvelopes() {
  const measure = measureEl.value!
  env.show(store.labels[index.value], owner.address)
  const options = env.settings()
  if (options.copies * store.labels.length > 200) throw Error(t('本次最多打印 200 封。'))
  const errors: string[] = [], pages: Node[] = []
  if (needsOwnerAddress()) {
    if (owner.status === 'idle') readOwnerAddress()
    if (owner.status === 'loading') warning.value = t('正在读取默认回邮地址')
    if (owner.status === 'failed') errors.push(owner.error)
  }
  for (const card of store.labels) {
    const result = env.create(card, measure); envelopePages.push(result.page.cloneNode(true) as HTMLElement)
    if (result.error) errors.push(result.error)
    for (let i = 0; i < options.copies; i++) pages.push(result.page.cloneNode(true))
  }
  count.value = store.labels.length; index.value = Math.max(0, Math.min(index.value, count.value - 1))
  measure.replaceChildren()
  pageStyle.textContent = `@page { size: ${options.width}mm ${options.height}mm; margin: 0; }`
  sheets.value = t('{0} × {1} mm · {2} 封', [options.width, options.height, pages.length])
  const waiting = needsOwnerAddress() && owner.status === 'loading'
  if (!errors.length && !waiting) { rootEl.value!.replaceChildren(...pages); ready.value = true }
  else if (!waiting) error.value = errors.slice(0, 3).join('\n')
  preview()
  if (env.hasQr() && !errors.length && store.labels.some(isLocal)) warning.value = t('当前签收地址为本机地址，外部收件人无法访问。')
  try { env.save() } catch { /* private mode */ }
}

// ---- open / close ----
async function openLabels(cards: ShipmentCard[], test = false) {
  if (!cards.length) return
  if (cards.length > 100) { store.message = () => t('每次最多选择 100 张卡片。'); return }
  if (!test && cards.some(card => card.plan)) {
    try { cards = await prepare(cards) } catch (err) { const message = (err as Error).message; store.message = () => message; return }
  }
  stopMailWatch(); store.mailPanelUsed = false; store.notice = null; store.mailError = null
  store.labels = cards; index.value = 0; store.test = test
  media.value = 'label'; env.clear(); envelopePages = []
  labelGeneration++; ownerController?.abort(); Object.assign(owner, { status: 'idle', address: '', error: '' })
  mode.value = 'qr'; includeReturnLabel.value = false
  if (test) s.copies = '1'
  store.dialogOpen = true
  await nextTick()
  invalidate(); error.value = t('正在准备标签')
  await document.fonts.ready
  if (store.dialogOpen) build()
}
function onClosed() {
  stopMailWatch()
  const reload = store.labels.some(card => card.plan)
  labelGeneration++; ownerController?.abort(); invalidate(); env.clear(); envelopePages = []
  store.labels = []; store.test = false; Object.assign(owner, { status: 'idle', address: '' })
  error.value = ''; warning.value = ''
  if (reload) void load()
}
defineExpose({ openLabels })

function setPrintLanguage(value: PrintLanguage) { printLanguage.value = value; savePrintLanguage(value); build() }
function setMedia(value: 'label' | 'envelope') { media.value = value; index.value = 0; build() }
function setPreset(value: string) {
  s.preset = value
  if (value !== 'custom') [s.width, s.height] = value.split('x')
  build()
}
function resetOffset() { s.offsetX = '0'; s.offsetY = '0'; build() }
function retryOwner() { Object.assign(owner, { status: 'idle', address: '', error: '' }); build() }
function step(by: number) { index.value += by; preview() }
function refreshMail() { store.mailPanelUsed = true; resetPolls(); void refreshMailStatus() }

async function print() {
  if (store.printing || store.mailBusy.size) return
  if (store.notificationBusy && printsQr()) { store.notice = () => t('上一批寄卡通知仍在处理，请稍后再打印。'); return }
  build(); if (!ready.value) return
  store.printing = true
  try {
    if (!store.test && store.labels.some(card => card.plan)) {
      store.labels = await prepare(store.labels, 'print', printsQr())
      build(); if (!ready.value) return
    }
    const notices = store.test || !printsQr() ? [] : store.labels.filter(card => !card.plan?.replied && card.notification_email && ['draft', 'pending'].includes(card.notification_status || ''))
    if (!store.test && printsQr()) { store.mailPanelUsed = true; resetPolls(); if (notices.length) void notifyPrint(notices); else void refreshMailStatus() }
    window.print()
  } catch (err) { error.value = (err as Error).message }
  finally { store.printing = false; if (!store.test) void load() }
}

// Print media hides the measuring host; keep only an already validated layout.
const beforePrint = () => { if (!store.dialogOpen || !ready.value) invalidate() }
let observer: ResizeObserver | undefined
onMounted(() => {
  pageStyle = document.getElementById('labelPageStyle') as HTMLStyleElement || Object.assign(document.createElement('style'), { id: 'labelPageStyle' })
  if (!pageStyle.isConnected) document.head.append(pageStyle)
  window.addEventListener('beforeprint', beforePrint)
  observer = new ResizeObserver(() => { if (store.dialogOpen && (ready.value || envelopePages.length)) preview() })
  if (previewEl.value) observer.observe(previewEl.value)
})
onBeforeUnmount(() => { window.removeEventListener('beforeprint', beforePrint); observer?.disconnect(); stopMailWatch(); store.dialogOpen = false; pageStyle?.remove() })
watch(language, () => { if (store.dialogOpen && store.labels.length) build() })

const busyLock = computed(() => store.printing)
const segment = 'h-8 rounded-md px-3 text-sm font-medium transition-colors aria-pressed:bg-card aria-pressed:text-foreground aria-pressed:shadow-sm text-muted-foreground hover:text-foreground disabled:opacity-50'
</script>

<template>
  <NativeDialog id="labelDialog" v-model:open="store.dialogOpen" :title="title" size="xl" persistent :locked="busyLock" close-id="labelClose" @closed="onClosed">
    <template #title><span id="labelTitle">{{ title }}</span></template>
    <fieldset :disabled="busyLock" class="grid min-w-0 gap-5">
      <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)]">
        <!-- settings -->
        <div class="grid min-w-0 content-start gap-4">
          <div id="printMedia" role="group" :aria-label="t('打印介质')" class="inline-flex w-fit rounded-lg bg-muted p-1">
            <button v-for="item in (['label', 'envelope'] as const)" :key="item" type="button" :data-print-media="item" :aria-pressed="media === item" :disabled="store.test" :class="segment" @click="setMedia(item)">
              {{ t(item === 'label' ? '标签' : '信封') }}
            </button>
          </div>

          <Field v-show="printsQrRef || media !== 'envelope'" :label="t('标签语言')" for="labelLanguage" :hint="t('二维码旁的文字和收件地址的抬头。选择“自动”时使用申请人所选语言；未选择语言时，中国呼号使用中文，其他呼号使用英文。')">
            <NativeSelect id="labelLanguage" :model-value="printLanguage" class="sm:max-w-xs" @update:model-value="setPrintLanguage($event as PrintLanguage)">
              <option v-for="code in printLanguages" :key="code" :value="code">{{ code === 'auto' ? t(languageNames.auto) : languageNames[code] }}</option>
            </NativeSelect>
          </Field>

          <div v-show="media === 'label'" id="labelControls" class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            <Field :label="t('标签类型')" for="labelType">
              <NativeSelect id="labelType" v-model="mode" :disabled="store.test" @change="index = 0; build()">
                <option value="qr">{{ t('二维码') }}</option><option value="address">{{ t('地址') }}</option><option value="both">{{ t('地址 + 二维码') }}</option>
              </NativeSelect>
            </Field>
            <Field :label="t('尺寸（mm）')" for="labelPreset">
              <NativeSelect id="labelPreset" :model-value="s.preset" @update:model-value="setPreset(String($event))">
                <option value="40x30">40 × 30</option><option value="50x30">50 × 30</option><option value="60x40">60 × 40</option><option value="60x80">60 × 80</option>
                <option value="custom">{{ t('自定义') }}</option>
              </NativeSelect>
            </Field>
            <Field :label="t('打印分辨率')" for="labelDpi">
              <NativeSelect id="labelDpi" v-model="s.dpi" @change="build()"><option value="203">203 dpi</option><option value="300">300 dpi</option></NativeSelect>
            </Field>
            <Field :label="t('宽（mm）')" for="labelWidth"><Input id="labelWidth" v-model="s.width" type="number" min="20" max="150" step="0.1" required :disabled="s.preset !== 'custom'" @input="build()" /></Field>
            <Field :label="t('高（mm）')" for="labelHeight"><Input id="labelHeight" v-model="s.height" type="number" min="20" max="200" step="0.1" required :disabled="s.preset !== 'custom'" @input="build()" /></Field>
            <Field :label="t('每张份数')" for="labelCopies"><Input id="labelCopies" v-model="s.copies" type="number" min="1" max="20" step="1" required @input="build()" /></Field>
            <Field :label="t('水平偏移（mm）')" for="labelOffsetX"><Input id="labelOffsetX" v-model="s.offsetX" type="number" min="-20" max="20" step="0.1" required @input="build()" /></Field>
            <Field :label="t('垂直偏移（mm）')" for="labelOffsetY"><Input id="labelOffsetY" v-model="s.offsetY" type="number" min="-20" max="20" step="0.1" required @input="build()" /></Field>
            <label class="col-span-full flex items-start gap-2 rounded-lg border bg-muted/40 px-3 py-2.5 text-sm leading-relaxed">
              <input id="labelPrinterPaper" :checked="printerPaper" type="checkbox" class="mt-0.5 size-4 shrink-0 accent-primary" @change="setPrinterPaper(($event.target as HTMLInputElement).checked)">
              <span>{{ t('纸张尺寸由打印机设置决定') }}<span class="block text-xs text-muted-foreground">{{ t(wide ? '横向标签（宽大于高）打印后旋转 90° 或跨多张时请勾选，并在打印机首选项中将纸张设为 {0} × {1} mm、边距设为“无”。' : '打印方向或分页不正确时请勾选，并在打印机首选项中将纸张设为 {0} × {1} mm、边距设为“无”。', [s.width, s.height]) }}</span></span>
            </label>
            <div class="flex items-end">
              <Button id="labelResetOffset" variant="outline" class="w-full" :title="t('偏移归零')" @click="resetOffset"><RotateCcw />{{ t('偏移归零') }}</Button>
            </div>
          </div>

          <div v-show="media === 'envelope' ? needsOwnerAddress() : mode !== 'qr'" id="labelAddressOptions" class="flex flex-wrap items-center gap-3 rounded-lg border bg-muted/40 px-3 py-2.5 text-sm">
            <label v-show="media !== 'envelope'" class="flex items-center gap-2">
              <input id="labelAddressId" :checked="addressCardId" type="checkbox" class="size-4 accent-primary" @change="setAddressCardId(($event.target as HTMLInputElement).checked)">{{ t('打印卡片 ID') }}
            </label>
            <label v-show="media !== 'envelope'" class="flex items-center gap-2">
              <input id="labelIncludeReturn" v-model="includeReturnLabel" type="checkbox" class="size-4 accent-primary" @change="build()">{{ t('同时打印独立回邮地址标签') }}
            </label>
            <Button v-show="needsOwnerAddress()" id="labelReturnRetry" variant="ghost" size="sm" :disabled="owner.status === 'loading'" :title="t('重新读取默认回邮地址')" @click="retryOwner">
              <RefreshCw />{{ t('重新读取默认回邮地址') }}
            </Button>
          </div>

          <EnvelopeControls v-show="media === 'envelope'" :env="env" :changed="build" />
        </div>

        <!-- preview -->
        <div class="grid min-w-0 content-start gap-3 lg:sticky lg:top-0">
          <div ref="previewEl" id="labelPreview" class="label-preview" />
          <div class="flex items-center justify-center gap-3">
            <Button id="labelPrev" variant="outline" size="icon" :disabled="!shown || index === 0" :title="t('上一张')" :aria-label="t('上一张')" @click="step(-1)"><ChevronLeft /></Button>
            <span id="labelCounter" class="min-w-16 text-center text-sm tabular-nums text-muted-foreground">{{ shown ? `${index + 1} / ${count}` : '' }}</span>
            <Button id="labelNext" variant="outline" size="icon" :disabled="!shown || index >= count - 1" :title="t('下一张')" :aria-label="t('下一张')" @click="step(1)"><ChevronRight /></Button>
          </div>
          <p v-if="ios && standalone" id="labelAppNote" class="text-sm leading-relaxed text-muted-foreground">{{ t('从主屏幕打开时，部分 iOS 版本不显示打印窗口。如未显示，请在 Safari 中打开本站打印。') }}</p>
          <p id="labelWarning" role="status" class="text-sm leading-relaxed whitespace-pre-line text-warning empty:hidden">{{ warning }}</p>
          <p id="labelError" role="alert" class="text-sm leading-relaxed whitespace-pre-line text-destructive empty:hidden">{{ error }}</p>
        </div>
      </div>

      <!-- notices for the printed cards -->
      <p v-show="printsQrRef" id="labelNotificationStatus" role="status" aria-live="polite" class="text-sm font-medium text-primary empty:hidden">{{ noticeText }}</p>
      <section v-show="mailPanel" id="labelMailPanel" aria-labelledby="labelMailTitle" class="rounded-xl border">
        <div class="flex items-center justify-between gap-3 border-b px-4 py-2.5">
          <h3 id="labelMailTitle" class="text-sm font-semibold">{{ t('寄卡通知') }}</h3>
          <Button id="labelMailRefresh" variant="ghost" size="icon" class="size-8" :disabled="store.printing || store.mailPolling || !store.labels.some(card => Number(card.id) > 0)" :title="t('刷新邮件状态')" :aria-label="t('刷新邮件状态')" @click="refreshMail">
            <RefreshCw :class="store.mailPolling && 'animate-spin'" />
          </Button>
        </div>
        <p id="labelMailError" role="status" class="px-4 pt-2 text-sm whitespace-pre-wrap text-destructive empty:hidden">{{ store.mailError?.() || '' }}</p>
        <div id="labelMailRows" class="divide-y">
          <div v-for="card in mailPanel ? store.labels : []" :key="card.id" :data-card-id="card.id" :data-state="mailState(card)" class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
            <div class="min-w-0 text-sm leading-relaxed break-words">
              <strong class="font-medium">{{ card.call_sign }} · {{ card.record_no }}</strong>
              <span v-if="mailState(card) === 'skipped'" class="notice-skipped mt-0.5 inline-flex w-fit items-center gap-1 rounded-full bg-warning/15 px-2 py-0.5 text-xs font-medium text-warning"><BellOff class="size-3.5" aria-hidden="true" />{{ t('不发送寄卡邮件') }}</span>
              <div v-else :class="['font-medium', mailState(card) === 'sent' ? 'text-primary' : ['failed', 'unknown'].includes(mailState(card)) ? 'text-destructive' : 'text-muted-foreground']">{{ t(describe(card)) }}</div>
              <small v-if="card.notification_email" class="block text-muted-foreground">{{ card.notification_email }}</small>
              <div v-if="card.notification_error" class="text-destructive whitespace-pre-wrap">{{ card.notification_error }}</div>
              <small v-if="card.notification_sent_at" class="block text-muted-foreground">{{ t('提交时间：{0} UTC', [card.notification_sent_at]) }}</small>
              <small v-else-if="card.notification_attempted_at" class="block text-muted-foreground">{{ t('最近尝试：{0} UTC', [card.notification_attempted_at]) }}</small>
              <small v-if="card.notification_attempts" class="block text-muted-foreground">{{ t('已尝试 {0} 次', [card.notification_attempts]) }}</small>
            </div>
            <!-- per card: "不发送" (printing will not mail it) / back, and sending by hand -->
            <div v-if="skipAction(card) || mailAction(card, store.mailEnabled)" class="ml-auto flex flex-wrap items-center gap-1.5">
              <Button
                v-if="skipAction(card)" variant="ghost" size="sm" class="notice-skip" :data-skip="skipAction(card)!.action"
                :disabled="store.printing || store.notificationBusy || store.mailBusy.size > 0" @click="setSkip(card)"
              >{{ t(skipAction(card)!.label) }}</Button>
              <Button
                v-if="mailAction(card, store.mailEnabled)" variant="outline" size="sm"
                :disabled="store.printing || store.notificationBusy || store.mailBusy.size > 0" @click="sendNotice(card, false)"
              >{{ t(mailAction(card, store.mailEnabled)!.label) }}</Button>
            </div>
          </div>
        </div>
      </section>
    </fieldset>

    <template #footer>
      <span id="labelSheets" class="text-sm text-muted-foreground tabular-nums">{{ sheets }}</span>
      <span class="flex-1" />
      <Button id="labelPrint" :disabled="!ready || store.printing || store.mailBusy.size > 0" @click="print"><Printer />{{ t(media === 'envelope' ? '打印信封' : '打印标签') }}</Button>
    </template>
  </NativeDialog>
  <Teleport to="body">
    <div id="labelMeasure" ref="measureEl" aria-hidden="true" />
    <div id="labelPrintRoot" ref="rootEl" />
  </Teleport>
</template>
