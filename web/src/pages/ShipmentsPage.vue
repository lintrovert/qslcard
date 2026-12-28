<script setup lang="ts">
// Card shipping: every shipping record and QSL request by stage (review → to send → in transit → delivered),
// filters, selection across pages, batch label / envelope printing, CSV export, deleting and the request actions. Also the
// former "shipping records" page: new record (or from a QSO in the log), CSV import, edit / delete in a side panel.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  ArrowLeft, ArrowRight, BellOff, Check, CheckCheck, Download, Ellipsis, Filter, Inbox, ListChecks, Mail, MessageSquareText, Plus, Printer, RefreshCw, RotateCcw, Search, Send, Trash2, Truck, Upload, X,
} from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { kindNames, kindOf } from '@/lib/kinds'
import {
  deleteMessage, deleteRecords, deletion, download, flow, flowName, hooks, load, mailAction, planAction, printable, refreshCardMail, sendNotice, setSkip, skipAction, store, describe,
  type ShipmentCard,
} from '@/lib/shipments'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import DateParts from '@/components/DateParts.vue'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import { control } from '@/components/ui/control'
import PrintDialog from '@/components/shipments/PrintDialog.vue'
import PlanDialog from '@/components/shipments/PlanDialog.vue'
import ShipDialog from '@/components/shipments/ShipDialog.vue'
import TrackingDialog from '@/components/shipments/TrackingDialog.vue'
import IncomingDialog from '@/components/shipments/IncomingDialog.vue'
import MessageDialog from '@/components/shipments/MessageDialog.vue'
import VisitorMailDialog from '@/components/shipments/VisitorMailDialog.vue'
import RequestDetailDialog from '@/components/shipments/RequestDetailDialog.vue'
import RecordSheet from '@/components/records/RecordSheet.vue'
import KindTag from '@/components/records/KindTag.vue'
import DeleteDialog from '@/components/DeleteDialog.vue'
import CsvImport from '@/components/records/CsvImport.vue'
import Modal from '@/components/ui/Modal.vue'
import { DropdownMenuContent, DropdownMenuItem, DropdownMenuPortal, DropdownMenuRoot, DropdownMenuTrigger } from 'reka-ui'

const route = useRoute(), router = useRouter()
const printer = ref<InstanceType<typeof PrintDialog>>()
const planner = ref<InstanceType<typeof PlanDialog>>()
const shipper = ref<InstanceType<typeof ShipDialog>>()
const tracker = ref<InstanceType<typeof TrackingDialog>>()
const receiver = ref<InstanceType<typeof IncomingDialog>>()
const messenger = ref<InstanceType<typeof MessageDialog>>()
const mailer = ref<InstanceType<typeof VisitorMailDialog>>()
const detailer = ref<InstanceType<typeof RequestDetailDialog>>()
// a row whose other station has an e-mail address: its mails can be sent by hand
const hasMail = (card: ShipmentCard) => !!(card.notification_email || card.plan?.email)
const records = ref<InstanceType<typeof RecordSheet>>()
const csvOpen = ref(false)
const deleter = ref<InstanceType<typeof DeleteDialog>>()
/** Asks again, then deletes the records (at most 100 at a time, all or none). */
function askDelete(cards: ShipmentCard[], done?: () => void) {
  if (!cards.length || cards.length > 100) return
  deleter.value?.ask({ ...deletion(cards), run: async () => { await deleteRecords(cards); store.selected.clear(); done?.(); if (await load()) store.message = () => t('已删除 {0} 条寄送记录。', [cards.length]) } })
}
const deleteSelected = () => askDelete(filtered.value.filter(card => store.selected.has(card.id)))
const askDeleteMessage = (card: ShipmentCard) => deleter.value?.ask({
  title: t('删除访客留言'), subject: [card.call_sign, card.record_no].join(' · '), goes: [t('访客确认收件时的留言')], stays: t('寄送记录和签收日期保留。'), run: async () => { await deleteMessage(Number(card.id)); await load() },
})
// a record made from a request is edited with its request
function editPlan(planId: number | string) {
  const card = store.cards.find(item => String(item.plan?.id) === String(planId))
  if (card) planner.value?.edit(card); else store.message = () => t('未找到对应申请，请刷新核对。')
}
const fromField = ref<InstanceType<typeof DateParts>>(), toField = ref<InstanceType<typeof DateParts>>()

// ?status=review etc. (links from the home page) opens on that stage
const status = ref(['review', 'pending', 'sent', 'received', 'declined'].includes(String(route.query.status)) ? String(route.query.status) : '')
const search = ref('')
const from = ref(''), to = ref(''), fromBad = ref(false), toBad = ref(false)
const incoming = ref('')
const messages = ref('')   // '1': only cards whose recipient left a message
const kindFilter = ref('')
const sort = ref('created_desc')
const pageSize = ref('25')
const page = ref(1)
const exportScope = ref<'filtered' | 'selected'>('filtered')
const exportNote = ref<(() => string) | null>(null)

const tabs = computed(() => [
  { key: '', label: '全部', id: 'countAll', dot: 'bg-slate-400' },
  { key: 'review', label: '待审核', id: 'countReview', dot: 'bg-violet-500' },
  { key: 'pending', label: '待寄出', id: 'countPending', dot: 'bg-amber-500' },
  { key: 'sent', label: '旅途中', id: 'countSent', dot: 'bg-sky-500' },
  { key: 'received', label: '送达', id: 'countReceived', dot: 'bg-emerald-500' },
  { key: 'declined', label: '未同意', id: '', dot: 'bg-rose-400' },
].map(tab => ({ ...tab, count: tab.key ? store.cards.filter(card => flow(card) === tab.key).length : store.cards.length })))

const filterError = computed(() => {
  if (fromBad.value || toBad.value) return t('请填写完整有效的寄出日期，或清除日期筛选。')
  if (from.value && to.value && from.value > to.value) return t('起始日期不能晚于截止日期。')
  return ''
})
const collator = new Intl.Collator('en', { numeric: true, sensitivity: 'base' })
const filtered = computed(() => {
  if (filterError.value) return []
  const query = search.value.trim().toUpperCase()
  const cards = store.cards.filter(card => (!status.value || flow(card) === status.value)
    && (!query || `${card.record_no} ${card.call_sign} ${card.address || ''}`.toUpperCase().includes(query))
    && (!from.value || (card.sent_date && card.sent_date >= from.value)) && (!to.value || (card.sent_date && card.sent_date <= to.value))
    && (!kindFilter.value || kindOf(card) === kindFilter.value)
    && (incoming.value === '' || Number(card.incoming_card_received) === Number(incoming.value))
    && (!messages.value || !!String(card.visitor_message || '').trim()))
  const key = sort.value === 'call_asc' ? 'call_sign' : sort.value.startsWith('sent_') ? 'sent_date' : 'created_at'
  return cards.sort((a, b) => {
    const left = String(a[key] || ''), right = String(b[key] || '')
    if (!left || !right) return left === right ? 0 : left ? -1 : 1
    return collator.compare(left, right) * (sort.value.endsWith('_desc') ? -1 : 1)
  })
})
const size = computed(() => Number(pageSize.value) || 25)
const pages = computed(() => Math.max(1, Math.ceil(filtered.value.length / size.value)))
watch(pages, value => { if (page.value > value) page.value = value })
const visible = computed(() => filtered.value.slice((page.value - 1) * size.value, page.value * size.value))
const activeFilters = computed(() => [from.value, to.value, kindFilter.value, incoming.value, messages.value].filter(Boolean).length + (sort.value !== 'created_desc' ? 1 : 0))

// selection (kept across pages; cleared when the filters change)
const selectedCount = computed(() => store.selected.size)
const pageBoxes = computed(() => (store.loading ? [] : visible.value.filter(printable)))
const allOnPage = computed(() => pageBoxes.value.length > 0 && pageBoxes.value.every(card => store.selected.has(card.id)))
const someOnPage = computed(() => !allOnPage.value && pageBoxes.value.some(card => store.selected.has(card.id)))
const visibleSelected = computed(() => visible.value.filter(card => store.selected.has(card.id)).length)
const overLimit = computed(() => store.selected.size > 100)
const printableMatching = computed(() => filtered.value.filter(printable))
function toggle(card: ShipmentCard, on: boolean) { if (on) store.selected.add(card.id); else store.selected.delete(card.id) }
function togglePage(on: boolean) { for (const card of visible.value.filter(printable)) toggle(card, on) }
function selectFiltered() { if (!store.loading) store.selected = new Set(printableMatching.value.map(card => card.id)) }
hooks.afterLoad = () => { const ok = new Set(printableMatching.value.map(card => card.id)); store.selected = new Set([...store.selected].filter(id => ok.has(id))) }

function filterChanged() { page.value = 1; store.selected.clear(); exportNote.value = null }
watch([search, from, to, kindFilter, incoming, messages, fromBad, toBad], filterChanged)
watch([sort, pageSize], () => { page.value = 1 })
function setStatus(key: string) { status.value = key; page.value = 1; store.selected.clear() }
function resetFilters() {
  fromField.value?.clear(); toField.value?.clear(); from.value = ''; to.value = ''
  search.value = ''; kindFilter.value = ''; incoming.value = ''; messages.value = ''; sort.value = 'created_desc'; status.value = ''; filterChanged()
}

const statusLine = computed(() => store.loading ? t('正在读取') : store.loadError || filterError.value
  || store.message?.() || (filtered.value.length ? '' : t(store.cards.length ? '暂无符合条件的卡片' : '暂无卡片寄送记录')))
const statusIsError = computed(() => !store.loading && (!!store.loadError || !!filterError.value))
watch(() => store.loading, loading => { if (loading) store.message = null })

const exportDisabled = computed(() => store.loading || !!filterError.value || (exportScope.value === 'selected' ? !store.selected.size : !filtered.value.length))
function exportCsv() {
  if (exportDisabled.value) return
  const cards = filtered.value.filter(card => exportScope.value !== 'selected' || store.selected.has(card.id))
  try { download(cards); exportNote.value = () => t('已生成 {0} 条记录的 CSV', [cards.length]) }
  catch (error) { const message = (error as Error).message; exportNote.value = () => message }
}

function testLabel() {
  const now = new Date(), pad = (n: number) => String(n).padStart(2, '0')
  const created = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())} ${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`
  printer.value?.openLabels([{ id: 'test', call_sign: t('打印测试'), record_no: 'TEST-PRINT-0001', created_at: created }], true)
}
function printSelected() { if (!store.loading && store.selected.size && !overLimit.value) printer.value?.openLabels(filtered.value.filter(card => store.selected.has(card.id))) }

async function onPlan(card: ShipmentCard, action: 'approve' | 'decline' | 'sync') {
  try { await planAction(card, action); await load() } catch (error) { const message = (error as Error).message; store.message = () => message }
}
const showSend = (card: ShipmentCard) => (Number(card.id) > 0 || (card.plan?.approval === 'approved' && card.plan?.scheduled)) && mailAction(card, store.mailEnabled)
const showMailRefresh = (card: ShipmentCard) => Number(card.id) > 0 && card.notification_email && (['pending', 'sending', 'failed', 'unknown'].includes(card.notification_status || '') || card.notification_unavailable)
const refreshing = ref(new Set<number | string>())
async function refreshMail(card: ShipmentCard) { refreshing.value.add(card.id); try { await refreshCardMail(card) } finally { refreshing.value.delete(card.id) } }
const origin = (card: ShipmentCard) => t(card.plan?.origin === 'receipt' ? '收卡回卡' : card.plan?.origin === 'eqsl' ? 'eQSL 申请' : card.plan?.origin === 'eyeball' ? 'Eyeball 申请' : 'QSL 申请')
// EYEBALL requests: whether the visitor says their card is already on its way (first line of the request notes)
// (how the visitor mailed their card: method, courier, tracking number — recorded by the server in Chinese)
const eyeballMailed = (card: ShipmentCard) => card.plan?.origin !== 'eyeball' ? '' : String(card.plan?.notes || '').split('\n')[0].replace(/^Eyeball：/, '')
// a request mailed with other QSOs of the call sign (request details): how many, on one card or a card each
const bundleTag = (card: ShipmentCard) => (!card.bundle ? '' : card.bundle.cards === 'one' ? t('一卡 {0} 个 QSO', [card.bundle.qsos.length + 1]) : t('同封 {0} 张卡', [card.bundle.qsos.length + 1]))
const syncFailed = (card: ShipmentCard) => card.plan?.sync_status === 'failed' || !!card.bundle?.qsos.some(q => q.sync_status === 'failed')
const tone = (card: ShipmentCard) => ({ review: 'warning', pending: 'neutral', sent: 'info', received: 'success', declined: 'danger' } as const)[flow(card) as 'review'] || 'neutral'

onMounted(async () => {
  store.selected.clear(); store.message = null
  // coming from the QSO log with a QSO picked: a new record for it
  const picked = sessionStorage.getItem('qsl_selected_qso')
  if (picked) {
    sessionStorage.removeItem('qsl_selected_qso')
    try { records.value?.open(null, JSON.parse(picked)) } catch { store.message = () => t('关联信息无效，请重新选择 QSO。') }
  }
  if (!(await load())) return
  // ?new=1 (home page shortcut): the new-record panel
  if (route.query.new === '1') { void router.replace({ query: { ...route.query, new: undefined } }); records.value?.open(null); return }
  // old "shipping records" links (/?card=…) arrive as ?record=…
  const recordId = String(route.query.record || '')
  if (recordId) { void records.value?.openId(recordId); return }
  // from received cards: an Eyeball card's receipt and photos
  const incomingPlan = String(route.query.incoming || '')
  if (incomingPlan) {
    const card = store.cards.find(item => String(item.plan?.id) === incomingPlan && item.plan?.origin === 'eyeball')
    if (card) receiver.value?.edit(card, eyeballMailed(card) || ''); else store.message = () => t('未找到对应申请，请刷新核对。')
    return
  }
  const planId = String(route.query.edit || '')
  if (planId) {
    const card = store.cards.find(item => String(item.plan?.id) === planId)
    if (card) planner.value?.edit(card); else store.message = () => t('未找到对应申请，请刷新核对。')
    return
  }
  const id = String(route.query.card || '') || sessionStorage.getItem('qsl_print_card') || ''
  sessionStorage.removeItem('qsl_print_card')
  if (!id) return
  const card = store.cards.find(item => String(item.id) === id)
  if (card) printer.value?.openLabels([card]); else store.message = () => t('该卡片不存在或无法读取。')
})
const cellCaption = 'mr-1.5 text-muted-foreground/80 md:hidden'
</script>

<template>
  <div class="mx-auto grid max-w-7xl gap-5">
    <!-- stage tabs -->
    <div role="group" :aria-label="t('寄送状态')" class="flex flex-wrap gap-2">
      <button
        v-for="tab in tabs" :key="tab.key" type="button" :data-status="tab.key" :aria-pressed="status === tab.key"
        class="inline-flex h-9 items-center gap-2 rounded-full border bg-card px-3.5 text-sm text-muted-foreground shadow-xs transition hover:border-primary/40 hover:text-foreground aria-pressed:border-primary aria-pressed:bg-primary aria-pressed:text-primary-foreground aria-pressed:shadow-sm"
        @click="setStatus(tab.key)"
      >
        <span :class="['size-2 rounded-full', tab.dot]" aria-hidden="true" />
        {{ t(tab.label) }}
        <span v-if="tab.id" :id="tab.id" class="tabular-nums font-semibold">{{ tab.count }}</span>
      </button>
    </div>

    <!-- search, filters -->
    <section class="grid gap-3 rounded-xl border bg-card p-3 shadow-xs sm:p-4">
      <div class="flex flex-wrap items-center gap-2">
        <label class="relative min-w-0 flex-1 basis-56">
          <span class="sr-only">{{ t('呼号 / 卡片 ID') }}</span>
          <Search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground" />
          <input id="shipmentSearch" v-model="search" type="search" maxlength="80" :placeholder="t('呼号 / 卡片 ID / 地址')" :class="[control, 'h-10 pr-3.5 pl-10']">
        </label>
        <Button id="shipmentRefresh" variant="outline" size="icon" :disabled="store.loading" :title="t('刷新')" :aria-label="t('刷新')" @click="load()">
          <RefreshCw :class="store.loading && 'animate-spin'" />
        </Button>
        <Button id="shipmentTestLabel" variant="outline" size="icon" :disabled="store.loading || !!store.loadError" :title="t('打印校准标签')" :aria-label="t('打印校准标签')" @click="testLabel">
          <Printer />
        </Button>
        <DropdownMenuRoot>
          <DropdownMenuTrigger as-child>
            <Button id="toolsMenu" variant="outline" size="icon" :title="t('更多工具')" :aria-label="t('更多工具')"><Ellipsis /></Button>
          </DropdownMenuTrigger>
          <DropdownMenuPortal>
            <DropdownMenuContent align="end" :side-offset="6" class="z-50 min-w-56 rounded-lg border bg-popover p-1 text-popover-foreground shadow-lg">
              <DropdownMenuItem class="flex cursor-default items-center gap-2 rounded-md px-2 py-1.5 text-sm outline-none select-none data-highlighted:bg-accent" @select="csvOpen = true">
                <Upload class="size-4" />{{ t('CSV 批量导入寄送记录') }}
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenuPortal>
        </DropdownMenuRoot>
        <Button id="newBtn" @click="records?.open(null)"><Plus />{{ t('新增记录') }}</Button>
      </div>
      <details id="shipmentFilterPanel" class="group">
        <summary class="flex w-fit cursor-pointer list-none items-center gap-2 rounded-lg px-2 py-1 text-sm font-medium text-muted-foreground select-none hover:bg-accent hover:text-accent-foreground [&::-webkit-details-marker]:hidden">
          <Filter class="size-4" />{{ t('筛选与排序') }}
          <span id="shipmentFilterCount" class="text-primary">{{ activeFilters ? `(${activeFilters})` : '' }}</span>
        </summary>
        <div id="shipmentFilters" class="mt-3 grid gap-4 border-t pt-4 sm:grid-cols-2 xl:grid-cols-3">
          <DateParts ref="fromField" v-model="from" v-model:invalid="fromBad" id-prefix="shipmentFrom" :label="t('寄出日期起')" :labels="[t('起始年份'), t('起始月份'), t('起始日')]" />
          <DateParts ref="toField" v-model="to" v-model:invalid="toBad" id-prefix="shipmentTo" :label="t('寄出日期止')" :labels="[t('截止年份'), t('截止月份'), t('截止日')]" />
          <input id="shipmentFromDate" type="hidden" :value="from"><input id="shipmentToDate" type="hidden" :value="to">
          <Field :label="t('类型')" for="shipmentKind">
            <NativeSelect id="shipmentKind" v-model="kindFilter"><option value="">{{ t('全部') }}</option><option v-for="(name, key) in kindNames" :key="key" :value="key">{{ t(name) }}</option></NativeSelect>
          </Field>
          <Field :label="t('对方来卡')" for="shipmentIncoming">
            <NativeSelect id="shipmentIncoming" v-model="incoming"><option value="">{{ t('全部') }}</option><option value="1">{{ t('已收到') }}</option><option value="0">{{ t('未收到') }}</option></NativeSelect>
          </Field>
          <Field :label="t('访客留言')" for="shipmentMessages">
            <NativeSelect id="shipmentMessages" v-model="messages"><option value="">{{ t('全部') }}</option><option value="1">{{ t('有留言') }}</option></NativeSelect>
          </Field>
          <Field :label="t('排序')" for="shipmentSort">
            <NativeSelect id="shipmentSort" v-model="sort">
              <option value="created_desc">{{ t('生成时间：新到旧') }}</option><option value="sent_desc">{{ t('寄出日期：新到旧') }}</option>
              <option value="sent_asc">{{ t('寄出日期：旧到新') }}</option><option value="call_asc">{{ t('呼号：A–Z') }}</option>
            </NativeSelect>
          </Field>
          <div class="flex items-end">
            <Button id="shipmentReset" variant="ghost" :title="t('清除筛选')" @click="resetFilters"><RotateCcw />{{ t('清除筛选') }}</Button>
          </div>
        </div>
      </details>
    </section>

    <!-- results -->
    <section class="overflow-hidden rounded-xl border bg-card shadow-xs">
      <div class="shipment-batch-bar flex flex-wrap items-center gap-x-3 gap-y-2 border-b bg-muted/30 px-4 py-2.5">
        <label class="flex items-center gap-2 text-sm">
          <input id="selectAll" type="checkbox" class="size-4 accent-primary" :aria-label="t('选择当前页全部卡片')" :disabled="store.loading || !pageBoxes.length" :checked="allOnPage" :indeterminate="someOnPage" @change="togglePage(($event.target as HTMLInputElement).checked)">
          <span class="max-sm:sr-only">{{ t('本页全选') }}</span>
        </label>
        <Button id="selectFiltered" variant="ghost" size="icon" class="size-8" :disabled="store.loading || !printableMatching.length || printableMatching.every(card => store.selected.has(card.id))" :title="t('选择全部筛选结果（{0} 张）', [filtered.length])" :aria-label="t('选择全部筛选结果（{0} 张）', [filtered.length])" @click="selectFiltered"><ListChecks /></Button>
        <span id="shipmentSelection" role="status" aria-live="polite" class="text-sm text-muted-foreground">{{ t('已选 {0} 张', [selectedCount]) + (selectedCount > visibleSelected ? t('（其他页 {0} 张）', [selectedCount - visibleSelected]) : '') }}</span>
        <Button id="clearSelected" variant="ghost" size="icon" class="size-8" :disabled="store.loading || !selectedCount" :title="t('清空所有选择')" :aria-label="t('清空所有选择')" @click="store.selected.clear()"><X /></Button>
        <span class="flex-1" />
        <div class="flex items-center gap-2 max-sm:w-full">
          <label class="sr-only" for="shipmentExportScope">{{ t('导出范围') }}</label>
          <NativeSelect id="shipmentExportScope" v-model="exportScope" class="min-w-46 max-sm:flex-1" :aria-label="t('导出范围')" @change="exportNote = null">
            <option value="filtered">{{ t('导出：当前筛选结果') }}</option><option value="selected">{{ t('导出：勾选的卡片') }}</option>
          </NativeSelect>
          <Button id="shipmentExport" variant="outline" size="icon" :disabled="exportDisabled" :title="t('导出 CSV')" :aria-label="t('导出 CSV')" @click="exportCsv"><Download /></Button>
        </div>
        <Button id="deleteSelected" variant="outline" class="text-destructive hover:bg-destructive/10 hover:text-destructive max-sm:w-full" :disabled="store.loading || !selectedCount || overLimit" @click="deleteSelected"><Trash2 />{{ t('删除所选') }}</Button>
        <Button id="printSelected" class="max-sm:w-full" :disabled="store.loading || !selectedCount || overLimit" aria-describedby="shipmentBatchLimit" @click="printSelected">
          <Printer />{{ t('打印所选') }} <span id="selectedCount" class="rounded-full bg-white/20 px-1.5 text-xs tabular-nums">{{ selectedCount }}</span>
        </Button>
      </div>
      <p v-show="overLimit" id="shipmentBatchLimit" role="status" class="border-b bg-warning/10 px-4 py-2 text-sm text-warning">{{ overLimit ? t('已选 {0} 张，每批最多打印 100 张。请减少选择后打印；仍可导出全部所选记录。', [selectedCount]) : '' }}</p>
      <p id="shipmentExportStatus" role="status" aria-live="polite" class="px-4 pt-2 text-sm text-muted-foreground empty:hidden">{{ exportNote?.() || '' }}</p>
      <p id="shipmentSyncStatus" role="status" class="px-4 pt-2 text-sm text-warning empty:hidden">{{ store.syncNote ? t(store.syncNote) : '' }}</p>
      <p id="shipmentStatus" role="status" aria-live="polite" :data-error="String(statusIsError)" :class="['px-4 text-sm empty:hidden', statusIsError ? 'text-destructive' : 'text-muted-foreground', statusLine && 'py-3']">{{ statusLine }}</p>

      <div class="shipment-results overflow-x-auto">
        <table class="shipment-table w-full text-sm max-md:block" :aria-busy="store.loading">
          <thead class="max-md:hidden">
            <tr class="border-b text-left text-xs font-medium text-muted-foreground [&>th]:px-2 xl:[&>th]:px-3 [&>th]:py-2.5 [&>th]:font-medium">
              <th class="w-10 pl-4!" :aria-label="t('选择')" /><th>{{ t('呼号 / 卡片 ID') }}</th><th>{{ t('状态') }}</th><th>{{ t('寄出日期') }}</th><th>{{ t('签收日期') }}</th><th>{{ t('对方来卡') }}</th><th>{{ t('生成时间') }}</th><th class="pr-4! text-right">{{ t('操作') }}</th>
            </tr>
          </thead>
          <tbody id="shipmentRows" class="divide-y max-md:block">
            <tr
              v-for="card in visible" :key="card.id" :data-card-id="card.id"
              :class="['transition-colors hover:bg-muted/40 max-md:flex max-md:flex-wrap max-md:items-start max-md:gap-x-3 max-md:gap-y-1.5 max-md:px-4 max-md:py-3 md:[&>td]:px-2 xl:[&>td]:px-3 md:[&>td]:py-3 md:[&>td]:align-top', store.selected.has(card.id) && 'is-selected bg-primary/6 hover:bg-primary/8']"
            >
              <td class="md:pl-4! max-md:pt-0.5">
                <input type="checkbox" class="size-4 accent-primary" :aria-label="t('选择 {0}', [card.record_no])" :checked="store.selected.has(card.id)" :disabled="store.loading || !printable(card)" @change="toggle(card, ($event.target as HTMLInputElement).checked)">
              </td>
              <td class="min-w-0 max-md:flex-1 max-md:basis-[calc(100%-8rem)]">
                <strong class="font-mono text-[15px] font-semibold tracking-wide [overflow-wrap:anywhere]">{{ card.call_sign }}</strong>
                <!-- Eyeball cards and items sit with the QSO cards, tagged EB / ITEM -->
                <KindTag :kind="kindOf(card)" class="ml-1.5" />
                <small class="block text-xs text-muted-foreground tabular-nums">{{ card.record_no || t('申请 #{0}', [card.plan?.id]) }}</small>
                <small v-if="card.plan" class="block text-xs text-muted-foreground">{{ origin(card) }}</small>
                <span v-if="card.bundle" class="bundle-tag mt-1 inline-flex w-fit items-center rounded-full bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary" :title="card.bundle.qsos.map(q => q.qso_time + ' ' + q.band).join('\n')">{{ bundleTag(card) }}</span>
                <small v-if="eyeballMailed(card)" class="eyeball-mailed block text-xs text-muted-foreground">{{ eyeballMailed(card) }}</small>
                <!-- the message the recipient left when confirming receipt -->
                <button v-if="String(card.visitor_message || '').trim()" type="button" class="visitor-message mt-1 flex w-fit max-w-full items-center gap-1 rounded-full bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary hover:bg-primary/20" :title="t('查看访客留言')" @click="messenger?.show(card)"><MessageSquareText class="size-3.5 shrink-0" aria-hidden="true" /><span class="truncate">{{ t('留言：{0}', [String(card.visitor_message).trim().slice(0, 24)]) }}</span></button>
                <template v-if="card.notification_email">
                  <!-- set to "don't send": a clear badge on the row (printing will not mail this card) -->
                  <span v-if="card.notification_status === 'skipped'" class="notice-skipped mt-1 inline-flex w-fit items-center gap-1 rounded-full bg-warning/15 px-2 py-0.5 text-xs font-medium text-warning" :title="card.notification_email"><BellOff class="size-3.5" aria-hidden="true" />{{ t('不发送寄卡邮件') }}</span>
                  <small v-else class="block text-xs text-muted-foreground" :title="card.notification_email">{{ t('寄卡邮件：{0}', [t(describe(card))]) }}</small>
                  <small v-if="card.notification_error" class="block text-xs whitespace-pre-wrap text-destructive">{{ card.notification_error }}</small>
                  <small v-if="card.notification_sent_at" class="block text-xs text-muted-foreground">{{ card.notification_sent_at }} UTC</small>
                </template>
              </td>
              <td class="max-md:shrink-0">
                <Badge :tone="tone(card)" :class="flow(card) === 'received' ? 'badge received' : 'badge'">{{ flowName(card) }}</Badge>
                <small v-if="card.plan?.sync_status === 'failed'" class="mt-1 block max-w-48 text-xs text-destructive">{{ card.plan.sync_error }}</small>
                <small v-else-if="syncFailed(card)" class="mt-1 block max-w-48 text-xs text-destructive">{{ t('一并发卡的 QSO 日志标记失败，请在详情中查看') }}</small>
              </td>
              <td class="tabular-nums whitespace-nowrap max-md:basis-[calc(50%-1.5rem)] max-md:pl-7 max-md:text-xs"><span :class="cellCaption">{{ t('寄出') }}</span>{{ card.sent_date || '-' }}</td>
              <td class="tabular-nums whitespace-nowrap max-md:basis-[calc(50%-1.5rem)] max-md:text-xs"><span :class="cellCaption">{{ t('签收') }}</span>{{ card.received_date || '-' }}</td>
              <td class="max-md:basis-[calc(50%-1.5rem)] max-md:pl-7 max-md:text-xs">
                <span :class="cellCaption">{{ t('对方来卡') }}</span>
                <span :class="Number(card.incoming_card_received) === 1 ? 'font-medium text-success' : 'text-muted-foreground'">{{ Number(card.incoming_card_received) === 1 ? t('已收到') : t('未收到') }}</span>
                <small v-if="Number(card.incoming_card_received) === 1 && card.incoming_received_at" class="block text-xs whitespace-nowrap text-muted-foreground max-md:inline max-md:ml-1">{{ String(card.incoming_received_at).slice(0, 10) }}</small>
              </td>
              <td class="text-xs text-muted-foreground tabular-nums max-md:basis-[calc(50%-1.5rem)]"><span :class="cellCaption">{{ t('生成') }}</span><template v-for="(part, i) in String(card.created_at || '-').split(' ')" :key="i">{{ i ? ' ' : '' }}<span class="min-[900px]:whitespace-nowrap">{{ part }}</span></template></td>
              <td class="md:pr-4! max-md:basis-full max-md:pl-7">
                <!-- wide enough for one line in most languages; a longer word makes its button higher, never leaves it -->
                <div class="flex flex-wrap items-center gap-1.5 min-[900px]:min-w-34 md:justify-end [&>button]:h-auto [&>button]:min-h-8 [&>button]:py-1 [&>button]:leading-tight">
                  <button v-if="card.plan" type="button" class="request-detail h-8 rounded-md border bg-card px-2.5 text-[13px] font-medium hover:bg-accent" @click="detailer?.show(card)">{{ t('详情') }}</button>
                  <button v-if="card.plan" type="button" class="h-8 rounded-md border bg-card px-2.5 text-[13px] font-medium hover:bg-accent" @click="planner?.edit(card)">{{ t('编辑') }}</button>
                  <button v-else type="button" class="record-edit inline-flex h-8 items-center rounded-md border bg-card px-2.5 text-[13px] font-medium hover:bg-accent" @click="records?.openId(card.id)">{{ t('编辑') }}</button>
                  <button
                    type="button" class="grid size-8 place-items-center rounded-md border bg-card text-primary hover:bg-primary/10 disabled:opacity-50"
                    :title="t('打印标签或信封')" :aria-label="t('打印 {0}', [card.record_no])" :disabled="store.loading || !printable(card)" @click="printer?.openLabels([card])"
                  ><Printer class="size-4" /></button>
                  <button
                    v-if="hasMail(card)" type="button" class="visitor-mail grid size-8 place-items-center rounded-md border bg-card hover:bg-accent"
                    :title="t('对方邮件：发送或补发')" :aria-label="t('{0} 的对方邮件', [card.call_sign])" @click="mailer?.edit(card)"
                  ><Mail class="size-4" /></button>
                  <button
                    v-if="Number(card.id) > 0" type="button" class="tracking-edit grid size-8 place-items-center rounded-md border bg-card hover:bg-accent"
                    :title="t('物流信息：修改单号、查询物流')" :aria-label="t('{0} 的物流信息', [card.record_no])" @click="tracker?.edit(card)"
                  ><Truck class="size-4" /></button>
                  <!-- Eyeball: no QSO receipt page, the other station's card is confirmed here (same style as the other actions) -->
                  <button
                    v-if="card.plan?.origin === 'eyeball' && kindOf(card) === 'eyeball' && flow(card) !== 'declined'" type="button"
                    :class="['eyeball-incoming inline-flex h-8 items-center gap-1 rounded-md px-2.5 text-[13px] font-medium', Number(card.incoming_card_received) === 1 ? 'border bg-card hover:bg-accent' : 'bg-success/12 text-success hover:bg-success/20']"
                    @click="receiver?.edit(card, eyeballMailed(card) || '')"
                  ><Inbox class="size-3.5" />{{ t(Number(card.incoming_card_received) === 1 ? '修改来卡' : '确认来卡') }}</button>
                  <template v-if="card.plan">
                    <button v-if="flow(card) === 'review' || flow(card) === 'declined'" type="button" :disabled="!store.requestsAllowed" class="inline-flex h-8 items-center gap-1 rounded-md bg-success/12 px-2.5 text-[13px] font-medium text-success hover:bg-success/20 disabled:opacity-50" @click="onPlan(card, 'approve')"><Check class="size-3.5" />{{ t('同意') }}</button>
                    <button v-if="flow(card) === 'review'" type="button" :disabled="!store.requestsAllowed" class="h-8 rounded-md px-2.5 text-[13px] font-medium text-destructive hover:bg-destructive/10 disabled:opacity-50" @click="onPlan(card, 'decline')">{{ t('不同意') }}</button>
                    <button v-if="flow(card) === 'pending'" type="button" class="inline-flex h-8 items-center gap-1 rounded-md bg-primary px-2.5 text-[13px] font-medium text-primary-foreground hover:bg-primary/90" @click="shipper?.ship(card)"><Send class="size-3.5" />{{ t('确认寄出') }}</button>
                    <button v-if="syncFailed(card)" type="button" class="h-8 rounded-md border bg-card px-2.5 text-[13px] font-medium hover:bg-accent" @click="onPlan(card, 'sync')">{{ t('重新标记') }}</button>
                  </template>
                  <!-- a record added without a request, still to be mailed -->
                  <button v-else-if="flow(card) === 'pending'" type="button" class="record-ship inline-flex h-8 items-center gap-1 rounded-md bg-primary px-2.5 text-[13px] font-medium text-primary-foreground hover:bg-primary/90" @click="shipper?.ship(card)"><Send class="size-3.5" />{{ t('确认寄出') }}</button>
                  <button v-if="showSend(card)" type="button" :disabled="store.mailBusy.size > 0 || store.notificationBusy" class="inline-flex h-8 items-center gap-1 rounded-md border bg-card px-2.5 text-[13px] font-medium hover:bg-accent disabled:opacity-50" @click="sendNotice(card)"><CheckCheck class="size-3.5" />{{ t(mailAction(card, store.mailEnabled)!.label) }}</button>
                  <button v-if="skipAction(card)" type="button" :disabled="store.mailBusy.size > 0 || store.notificationBusy" :data-skip="skipAction(card)!.action" class="notice-skip inline-flex h-8 items-center rounded-md border bg-card px-2.5 text-[13px] font-medium text-muted-foreground hover:bg-accent disabled:opacity-50" @click="setSkip(card)">{{ t(skipAction(card)!.label) }}</button>
                  <button v-if="showMailRefresh(card)" type="button" :disabled="refreshing.has(card.id)" class="grid size-8 place-items-center rounded-md border bg-card hover:bg-accent disabled:opacity-50" :title="t('刷新邮件状态')" :aria-label="t('刷新邮件状态')" @click="refreshMail(card)"><RefreshCw class="size-4" /></button>
                  <button v-if="!card.plan || card.plan.origin === 'receipt' || store.requestsAllowed" type="button" class="record-delete grid size-8 place-items-center rounded-md border bg-card text-destructive hover:bg-destructive/10" :title="t('删除')" :aria-label="t('删除 {0}', [card.record_no || card.call_sign])" @click="askDelete([card])"><Trash2 class="size-4" /></button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
        <div v-if="store.loading && !store.cards.length" class="grid gap-3 p-4">
          <div v-for="n in 4" :key="n" class="h-12 animate-pulse rounded-md bg-muted" />
        </div>
      </div>

      <footer class="flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3 text-sm">
        <label class="flex items-center gap-2 text-muted-foreground">{{ t('每页') }}
          <NativeSelect id="shipmentPageSize" v-model="pageSize" class="w-24" :aria-label="t('每页记录数')"><option value="25">25</option><option value="50">50</option><option value="100">100</option></NativeSelect>
        </label>
        <div class="flex items-center gap-2">
          <Button id="shipmentPrev" variant="outline" size="icon" class="size-9" :disabled="store.loading || page <= 1" :title="t('上一页')" :aria-label="t('上一页')" @click="page--"><ArrowLeft /></Button>
          <span id="shipmentPage" class="min-w-28 text-center text-muted-foreground tabular-nums">{{ t('{0} / {1} · {2} 张', [page, pages, filtered.length]) }}</span>
          <Button id="shipmentNext" variant="outline" size="icon" class="size-9" :disabled="store.loading || page >= pages" :title="t('下一页')" :aria-label="t('下一页')" @click="page++"><ArrowRight /></Button>
        </div>
      </footer>
    </section>

    <PrintDialog ref="printer" />
    <PlanDialog ref="planner" @saved="load(); detailer?.refresh()" />
    <RequestDetailDialog ref="detailer" @changed="load()" @edit="planner?.edit($event)" @remove="askDelete([$event], () => detailer?.close())" />
    <ShipDialog ref="shipper" @shipped="load()" />
    <TrackingDialog ref="tracker" @saved="load()" />
    <IncomingDialog ref="receiver" @saved="load()" />
    <MessageDialog ref="messenger" @remove="askDeleteMessage" />
    <VisitorMailDialog ref="mailer" @sent="load()" />
    <RecordSheet ref="records" @changed="load()" @plan="editPlan" />
    <DeleteDialog ref="deleter" />
    <Modal v-model:open="csvOpen" :title="t('CSV 批量导入寄送记录')">
      <CsvImport @imported="load()" />
    </Modal>
  </div>
</template>
