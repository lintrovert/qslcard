<script setup lang="ts">
// LogBook: this site's log — QSO / received-confirmation rows with filters (call sign, UTC date-time range) and paging,
// receipt marks with explanations, shortcuts to the receipt page and to shipping records, bulk shipping records for
// selected QSOs, adding / editing / deleting QSOs, statistics, and ADIF / CSV / Excel / image tools.
// Other pages can reuse it with their own four mark columns: `marks` (key, label) and `loadMarks` (QSO ids → one cell
// per key). Such a page shows the QSO view only, without the tools; the `top` slot goes under the filters.
// `embedded` (the QSO map): the QSO log only, filtered by the host page's own form (`filter`: call sign, station, band,
// mode, UTC range) — no filter form, tools or row selection; `changed` tells the host a QSO was edited.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { DropdownMenuContent, DropdownMenuItem, DropdownMenuPortal, DropdownMenuRoot, DropdownMenuTrigger } from 'reka-ui'
import { ArrowLeft, ArrowRight, BarChart3, Download, Ellipsis, FileSpreadsheet, FileUp, Pencil, Plus, RefreshCw, Search, Trash2, TriangleAlert } from 'lucide-vue-next'
import { api, ApiError } from '@/lib/api'
import { t as translate, untranslated } from '@/lib/i18n'
import { frequencyLabel, parseQsoDateTime } from '@/lib/qso'
import { deleteQso, loadLog, log, type EditResult } from '@/lib/qsolog'
import * as tooltip from '@/lib/receiptTooltip'
import type { LoadMarks, MarkCell } from '@/lib/logMarks'
import { site, siteLoaded } from '@/lib/site'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import DateTimeParts from '@/components/DateTimeParts.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import Sheet from '@/components/ui/Sheet.vue'
import { control } from '@/components/ui/control'
import AdifTool from '@/components/logbook/AdifTool.vue'
import BulkBar from '@/components/logbook/BulkBar.vue'
import ReceiptCsvTool from '@/components/logbook/ReceiptCsvTool.vue'
import LogExport from '@/components/logbook/LogExport.vue'
import LogStats from '@/components/logbook/LogStats.vue'
import QsoEditor from '@/components/logbook/QsoEditor.vue'

interface Row {
  id?: number; call?: string; callsign?: string; qso_date?: string; band?: string; mode?: string; submode?: string
  frequency_hz?: number | string; frequency_rx_hz?: number | string; rst_sent?: string; rst_rcvd?: string; gridsquare?: string
  confirmation_date?: string; type?: string; card_id?: number; qso_id?: number; plan_id?: number | null
  receipt_indicators?: Record<string, unknown> & { errors?: Record<string, tooltip.ReceiptProblem> }
}
interface Meta { total?: number; total_pages?: number; has_more?: boolean }
// cacheFirst: the page's own marks show from what is stored first, then refresh without a reload.
// actionsLabel + the `actions` slot (row) replace the shipping-record column; such a page has no row selection.
// chinese: the reusing page is not translated, so this page's own text stays in Chinese there too
interface HostFilter { keyword?: string; station?: string; band?: string; mode?: string; since?: string; until?: string }
const props = defineProps<{ marks?: { key: string; label: string }[]; loadMarks?: LoadMarks; cacheFirst?: boolean; actionsLabel?: string; chinese?: boolean; embedded?: boolean; filter?: HostFilter }>()
const emit = defineEmits<{ changed: [] }>()
const t = (source: string, values: (string | number | null | undefined)[] = []) => (props.chinese ? untranslated(source, values) : translate(source, values))
const custom = computed(() => !!props.marks?.length)

const router = useRouter()
const available = computed(() => !(siteLoaded.value && site.log_available === false))
const resource = ref<'qso' | 'confirmation'>('qso'), shownResource = ref<'qso' | 'confirmation'>('qso')
const call = ref(''), since = ref(''), until = ref('')
const form = ref<HTMLFormElement>()
const rows = ref<Row[]>([]), meta = ref<Meta>({})
const page = ref(1), loading = ref(true), error = ref('')
const selected = ref(new Map<string, string>())
const tool = ref<'' | 'adif' | 'csv' | 'stats' | 'export'>('')

const receiptMarks = [['paper_image', 'QSL卡图片'], ['eqsl_image', 'eQSL卡图片'], ['paper_received', 'QSL卡收妥'], ['eqsl_received', 'eQSL卡收妥']] as const
const marks = computed<(readonly [string, string])[]>(() => (custom.value ? props.marks!.map(m => [m.key, m.label] as const) : [...receiptMarks]))
const headers = computed(() => ['呼号', '通联时间（UTC）', '频率 / 波段', '信号 / 收卡日期', ...marks.value.map(m => m[1]), props.actionsLabel || '寄送记录'])
// custom mark columns: loaded after each page of rows ('cache' = this site's stored marks only, 'live' = read now;
// with cacheFirst the stored ones are shown first and replaced when the live ones arrive)
const cells = ref<Record<string, Record<string, MarkCell>>>({}), cellsError = ref('')
async function loadCells(list: Row[], mine: number, phase: 'cache' | 'live', keep = false) {
  if (!props.loadMarks) return
  const ids = list.map(row => Number(row.qso_id ?? row.id)).filter(id => id > 0)
  if (!keep) cells.value = {}
  cellsError.value = ''
  if (!ids.length) return
  if (phase === 'live' && props.cacheFirst) {
    try { const stored = await props.loadMarks(ids, true); if (mine === generation) cells.value = { ...stored, ...pick(cells.value, ids) } } catch { /* the live read below reports */ }
  }
  try { const data = await props.loadMarks(ids, phase === 'cache'); if (mine === generation) cells.value = { ...cells.value, ...(data || {}) } }
  catch (err) { if (mine === generation) cellsError.value = (err as Error).message }
}
const pick = (from: Record<string, Record<string, MarkCell>>, ids: number[]) => Object.fromEntries(ids.filter(id => from[String(id)]).map(id => [String(id), from[String(id)]]))
const cellOf = (row: Row, key: string) => cells.value[String(row.qso_id ?? row.id)]?.[key]

// UTC date-time filters: year / month / day hour : minute parts (DateTimeParts); a date alone also counts.
const check = (value: string) => (value ? parseQsoDateTime(value, true) : null)

let generation = 0, controller: AbortController | undefined
// One request for a page of rows. quiet: the page is already on screen, so the table stays usable while it reloads.
async function load(quiet = false): Promise<boolean> {
  const from = check(since.value), to = check(until.value)
  if (form.value && !form.value.reportValidity()) return false
  const mine = ++generation
  controller?.abort(); controller = new AbortController()
  const requested = page.value, kind = resource.value
  if (quiet) syncing.value = true; else loading.value = true
  error.value = ''; tooltip.hide()
  const query = new URLSearchParams({ resource: kind, page: String(requested) })
  if (props.embedded) {
    const f = props.filter || {}
    for (const [key, value] of [['keyword', f.keyword], ['station_id', f.station], ['band', f.band], ['mode', f.mode], ['qso_since', f.since], ['qso_until', f.until]] as const) if (value?.trim()) query.set(key, value.trim())
  } else {
    if (call.value.trim()) query.set('keyword', call.value.trim())
    if (from) query.set('qso_since', from.value)
    if (to) query.set('qso_until', to.value)
  }
  try {
    const data = await api<{ rows: Row[] | null; meta: Meta }>(`/logbook.php?${query}`, { signal: controller.signal, cache: 'no-store' })
    if (mine !== generation) return false
    rows.value = Array.isArray(data?.rows) ? data.rows : []; meta.value = data?.meta || {}
    shownResource.value = kind; page.value = requested; displayed = requested
    void loadCells(rows.value, mine, 'live', quiet)
    return true
  } catch (err) {
    if ((err as Error).name === 'AbortError' || mine !== generation) return false
    if (quiet) return false   // keep the page on screen
    if ([401, 403, 404].includes((err as ApiError).status)) rows.value = []
    page.value = displayed; error.value = (err as Error).message
    return false
  } finally { if (mine === generation) { loading.value = false; syncing.value = false } }
}
const syncing = ref(false)
async function fetchPage(quiet = false) { await load(quiet) }
let displayed = 1
function search() { page.value = 1; void fetchPage() }
function go(by: number) { page.value += by; void fetchPage() }

const statusText = computed(() => {
  if (loading.value) return t('正在读取日志')
  if (error.value) return error.value
  return rows.value.length ? t('共 {0} 条记录', [meta.value.total ?? rows.value.length]) : t('没有符合条件的记录')
})
const pages = computed(() => Math.max(1, meta.value.total_pages || 1))

function newRecord(row: Row) {
  sessionStorage.setItem('qsl_selected_qso', JSON.stringify({ id: row.qso_id ?? row.id, call: row.call, qso_date: row.qso_date, gridsquare: row.gridsquare || '', frequency_hz: row.frequency_hz, frequency_rx_hz: row.frequency_rx_hz, band: row.band }))
  void router.push('/shipments')   // the new-record panel opens there
}
function toggle(row: Row, on: boolean) {
  const next = new Map(selected.value)
  if (on) next.set(String(row.id), row.call || ''); else next.delete(String(row.id))
  selected.value = next
}
// already received (received-card view, or a QSL / eQSL card marked received): the receipt page is for viewing
const isReceived = (row: Row) => shownResource.value === 'confirmation' || row.receipt_indicators?.paper_received === true || row.receipt_indicators?.eqsl_received === true
const markClass = (value: unknown) => (value === true ? 'receipt-yes' : value === false ? 'receipt-no' : value === 'note' ? 'receipt-note' : 'receipt-unknown')
const markText = (value: unknown) => (value === true ? '✓' : value === false ? '×' : value === 'note' ? '!' : '—')
// value and explanation of one mark: the receipt marks from the row itself, or a custom column's cell
function markValue(row: Row, key: string): unknown {
  return custom.value ? (cellOf(row, key)?.value ?? null) : row.receipt_indicators?.[key]
}
function showTip(event: Event, key: string, label: string, row: Row) {
  const text = custom.value
    ? t(label) + t('：') + (cellOf(row, key)?.title || (cellsError.value ? t(cellsError.value) : t('正在读取')))
    : tooltip.describe(key, label, row.receipt_indicators?.[key], row.receipt_indicators?.errors?.[key])
  tooltip.show(event.currentTarget as HTMLElement, text)
}

// adding / editing / deleting QSOs: null = editor closed, 0 = new QSO, otherwise that QSO's number
const editing = ref<number | null>(null), editNote = ref('')
const editable = computed(() => log.visible && !custom.value)
function saved(result: EditResult, callSign: string, created: boolean) {
  editing.value = null
  editNote.value = result.state === 'unchanged' ? t('没有修改。') : t(created ? '已新增 {0}。' : '已保存 {0} 的修改。', [callSign])
  void fetchPage(true); emit('changed')
}
async function remove(row: Row) {
  if (!row.id) return
  if (!confirm(t('删除 {0}（{1} UTC）？删除后无法恢复。', [row.call, row.qso_date]))) return
  editNote.value = t('正在删除')
  try {
    await deleteQso(row.id)
    editNote.value = t('已删除 {0}。', [row.call])
    void fetchPage(true); emit('changed')
  } catch (err) { editNote.value = (err as Error).message }
}
// statistics and exports use the filter as typed (call sign, UTC range)
const currentFilter = computed(() => ({ keyword: call.value.trim(), since: check(since.value)?.value || '', until: check(until.value)?.value || '' }))
onMounted(() => { tooltip.mount(); void fetchPage(); if (!custom.value) void loadLog() })
function refreshNow() { void fetchPage(); if (!custom.value) void loadLog() }
// a page reusing this one can reload the rows (and their marks) after its own changes
defineExpose({ reload: () => fetchPage() })
// embedded: the host page's query (applied filters) changed — back to page 1
watch(() => JSON.stringify(props.embedded ? props.filter || {} : null), (now, before) => { if (props.embedded && now !== before) search() })
onBeforeUnmount(() => { tooltip.unmount(); controller?.abort() })
const cell = 'md:px-3 md:py-3 md:align-top'
const caption = 'mr-1.5 text-muted-foreground/80 md:hidden'
const action = 'flex min-h-9 w-full items-center justify-center rounded-md border bg-card px-2.5 py-1.5 text-center text-[13px] leading-5 font-medium whitespace-normal no-underline [overflow-wrap:anywhere] transition-colors hover:bg-accent hover:text-accent-foreground'
</script>

<template>
  <div v-if="!available && !embedded" id="featureUnavailable" class="mx-auto mt-10 grid max-w-md justify-items-center gap-3 rounded-xl border bg-card p-8 text-center shadow-xs">
    <span class="grid size-12 place-items-center rounded-full bg-warning/15 text-warning"><TriangleAlert class="size-6" /></span>
    <p class="font-medium">{{ t('当前账号没有通联日志权限。') }}</p>
  </div>
  <div v-else-if="available" :id="embedded ? 'qsoMapLog' : undefined" class="mx-auto grid w-full max-w-7xl gap-5">
    <!-- filters -->
    <form v-if="!embedded" id="wlFilter" ref="form" :class="['grid gap-3 rounded-xl border bg-card p-4 shadow-xs sm:grid-cols-2', custom ? '2xl:grid-cols-[minmax(0,1fr)_17.5rem_17.5rem_auto]' : '2xl:grid-cols-[10rem_minmax(0,1fr)_17.5rem_17.5rem_auto]']" novalidate @submit.prevent="search">
      <Field v-if="!custom" :label="t('记录类型')" for="wlResource">
        <NativeSelect id="wlResource" v-model="resource" @change="search"><option value="qso">{{ t('QSO 日志') }}</option><option value="confirmation">{{ t('已收到QSL卡') }}</option></NativeSelect>
      </Field>
      <Field :label="t('呼号')" for="wlCall">
        <div class="relative">
          <Search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground" />
          <input id="wlCall" v-model="call" maxlength="32" autocomplete="off" :class="[control, 'h-10 pr-3.5 pl-10 uppercase placeholder:normal-case']" :placeholder="t('呼号')">
        </div>
      </Field>
      <Field :label="t('起始通联时间（UTC）')" for="wlSinceYear">
        <DateTimeParts id-prefix="wlSince" v-model="since" time-optional :chinese="props.chinese" />
      </Field>
      <Field :label="t('结束通联时间（UTC）')" for="wlUntilYear">
        <DateTimeParts id-prefix="wlUntil" v-model="until" time-optional :chinese="props.chinese" />
      </Field>
      <div class="flex items-end gap-2 sm:col-span-2 2xl:col-span-1">
        <Button type="submit" class="flex-1 2xl:flex-none"><Search />{{ t('查询') }}</Button>
        <Button id="wlRefresh" variant="outline" size="icon" :disabled="loading || syncing" :title="t('刷新最新日志')" :aria-label="t('刷新最新日志')" @click="refreshNow"><RefreshCw :class="(loading || syncing) && 'animate-spin'" /></Button>
        <DropdownMenuRoot v-if="log.visible && !custom">
          <DropdownMenuTrigger as-child>
            <Button id="toolsMenu" variant="outline" size="icon" :title="t('更多工具')" :aria-label="t('更多工具')"><Ellipsis /></Button>
          </DropdownMenuTrigger>
          <DropdownMenuPortal>
            <DropdownMenuContent align="end" :side-offset="6" class="z-50 min-w-56 rounded-lg border bg-popover p-1 text-popover-foreground shadow-lg">
              <DropdownMenuItem class="flex cursor-default items-center gap-2 rounded-md px-2 py-1.5 text-sm outline-none select-none data-highlighted:bg-accent" @select="tool = 'adif'"><FileUp class="size-4" />{{ t('ADIF 导入 / 导出') }}</DropdownMenuItem>
              <DropdownMenuItem class="flex cursor-default items-center gap-2 rounded-md px-2 py-1.5 text-sm outline-none select-none data-highlighted:bg-accent" @select="tool = 'csv'"><FileSpreadsheet class="size-4" />{{ t('CSV 批量登记收卡') }}</DropdownMenuItem>
              <DropdownMenuItem class="flex cursor-default items-center gap-2 rounded-md px-2 py-1.5 text-sm outline-none select-none data-highlighted:bg-accent" @select="tool = 'stats'"><BarChart3 class="size-4" />{{ t('统计') }}</DropdownMenuItem>
              <DropdownMenuItem class="flex cursor-default items-center gap-2 rounded-md px-2 py-1.5 text-sm outline-none select-none data-highlighted:bg-accent" @select="tool = 'export'"><Download class="size-4" />{{ t('导出表格 / 图片') }}</DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenuPortal>
        </DropdownMenuRoot>
      </div>
    </form>

    <slot name="top" />

    <BulkBar v-if="!custom && !embedded" v-model="selected" @created="fetchPage()" />

    <!-- log -->
    <section class="overflow-hidden rounded-xl border bg-card shadow-xs">
      <div class="flex flex-wrap items-center gap-2 border-b px-4 py-3">
        <h2 v-if="embedded" class="text-sm font-medium">{{ t('QSO 日志') }}</h2>
        <p id="wlStatus" role="status" :class="['text-sm', error ? 'text-destructive' : 'text-muted-foreground']">
          {{ statusText }}
          <template v-if="cellsError"> · <span class="text-destructive">{{ t(cellsError) }}</span></template>
          <template v-if="editNote"> · <span id="logEditNote" class="text-foreground">{{ editNote }}</span></template>
        </p>
        <Button v-if="editable" id="logAdd" variant="outline" size="sm" class="ml-auto" @click="editing = 0"><Plus />{{ t('新增 QSO') }}</Button>
      </div>
      <div class="overflow-x-auto">
        <table class="wl-table w-full text-sm max-md:block" :aria-busy="loading">
          <thead class="max-md:hidden">
            <tr class="border-b text-left text-xs text-muted-foreground [&>th]:px-3 [&>th]:py-2.5 [&>th]:font-medium [&>th]:whitespace-nowrap">
              <th v-for="(label, index) in headers" :key="label" :hidden="index >= 4 && index <= 7 && shownResource !== 'qso'" :class="[index >= 4 && index <= 7 && 'text-center', index === 8 && 'text-center', index === 0 && 'pl-4!']">{{ t(label) }}</th>
            </tr>
          </thead>
          <tbody id="wlRows" :inert="loading" :class="['divide-y max-md:block', loading && 'opacity-60']">
            <tr v-for="(row, index) in rows" :key="row.id || index" class="transition-colors hover:bg-muted/40 max-md:flex max-md:flex-wrap max-md:items-center max-md:gap-x-3 max-md:gap-y-1.5 max-md:px-4 max-md:py-3">
              <td :class="[cell, 'font-mono text-[15px] font-semibold tracking-wide whitespace-nowrap md:pl-4 max-md:order-1']">
                <label v-if="!custom && !embedded && shownResource === 'qso' && row.id && !row.card_id && !row.plan_id" class="wl-select mr-2 inline-flex align-[-2px]" :title="t('选择')">
                  <input type="checkbox" class="size-4 accent-primary" :value="String(row.id)" :checked="selected.has(String(row.id))" :aria-label="t('选择 {0}', [row.call])" @change="toggle(row, ($event.target as HTMLInputElement).checked)">
                </label>{{ row.call || row.callsign }}</td>
              <td :class="[cell, 'text-xs whitespace-nowrap text-muted-foreground tabular-nums max-md:order-2']">{{ row.qso_date }}</td>
              <td :class="[cell, 'max-md:order-3 max-md:basis-full max-md:text-xs']">{{ frequencyLabel(row.frequency_hz, row.band, row.frequency_rx_hz) }}<div class="text-xs text-muted-foreground">{{ row.submode || row.mode || '-' }}</div></td>
              <td :class="[cell, 'text-xs tabular-nums max-md:order-4 max-md:basis-full']"><span :class="caption">{{ t(shownResource === 'qso' ? '信号' : '收卡日期') }}</span>{{ shownResource === 'qso' ? `${row.rst_sent || '-'} / ${row.rst_rcvd || '-'}` : row.confirmation_date || '-' }}</td>
              <template v-if="shownResource === 'qso'">
                <td v-for="[key, label] in marks" :key="key" :class="[cell, 'text-center max-md:order-5']">
                  <span :class="[caption, 'text-[11px]']">{{ t(label) }}</span>
                  <span
                    :class="['receipt-mark', markClass(markValue(row, key))]" tabindex="0" role="img" :data-mark="key"
                    :aria-label="t(label) + t('：') + (custom && cellOf(row, key)?.title ? cellOf(row, key)!.title : t(markValue(row, key) === true ? '是' : markValue(row, key) === false ? '否' : '未知'))"
                    @mouseenter="showTip($event, key, label, row)" @focus="showTip($event, key, label, row)" @click="showTip($event, key, label, row)"
                    @mouseleave="tooltip.delayHide" @blur="tooltip.delayHide"
                  >{{ markText(markValue(row, key)) }}</span>
                </td>
              </template>
              <td :class="[cell, 'max-md:order-6 max-md:basis-full']">
                <!-- both views: the QSO's receipt page (card photos, receipt status) and its shipping record -->
                <div class="flex justify-center max-md:justify-start">
                  <slot v-if="$slots.actions" name="actions" :row="row" />
                  <div v-else class="wl-row-actions grid w-36 max-w-full auto-rows-fr gap-1.5 max-md:w-44">
                    <template v-if="row.id || row.qso_id">
                      <a :href="`/qso-receipt?qso_id=${encodeURIComponent(String(row.qso_id ?? row.id))}`" :class="[action, isReceived(row) && 'border-success/40 text-success']">{{ t(isReceived(row) ? '查看收卡信息' : '收卡与图片') }}</a>
                      <a v-if="row.card_id" :href="`/shipments?record=${encodeURIComponent(row.card_id)}`" :class="[action, 'text-primary']">{{ t('修改寄送记录 #{0}', [row.card_id]) }}</a>
                      <a v-else-if="row.plan_id" :href="`/shipments?edit=${encodeURIComponent(row.plan_id)}`" :class="[action, 'text-primary']">{{ t('修改回卡安排') }}</a>
                      <button v-else type="button" :class="[action, 'border-primary/40 text-primary']" @click="newRecord(row)">{{ t('建立寄送记录') }}</button>
                    </template>
                    <div v-if="editable && shownResource === 'qso' && row.id" class="grid grid-cols-2 gap-1.5">
                      <button type="button" :class="[action, 'wl-edit gap-1']" :aria-label="t('编辑 {0}', [row.call])" @click="editing = row.id!"><Pencil class="size-3.5 shrink-0" />{{ t('编辑') }}</button>
                      <button type="button" :class="[action, 'wl-delete gap-1 text-destructive hover:text-destructive']" :aria-label="t('删除 {0}', [row.call])" @click="remove(row)"><Trash2 class="size-3.5 shrink-0" />{{ t('删除') }}</button>
                    </div>
                  </div>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
        <div v-if="loading && !rows.length" class="grid gap-3 p-4"><div v-for="n in 5" :key="n" class="h-12 animate-pulse rounded-md bg-muted" /></div>
      </div>
      <footer class="flex items-center justify-center gap-3 border-t px-4 py-3 text-sm">
        <Button id="wlPrev" variant="outline" size="sm" :disabled="loading || page <= 1" @click="go(-1)"><ArrowLeft />{{ t('上一页') }}</Button>
        <span id="wlPage" class="min-w-24 text-center text-muted-foreground tabular-nums">{{ t('第 {0} / {1} 页', [page, pages]) }}</span>
        <Button id="wlNext" variant="outline" size="sm" :disabled="loading || !meta.has_more" @click="go(1)">{{ t('下一页') }}<ArrowRight /></Button>
      </footer>
    </section>

    <Sheet :open="tool === 'adif'" wide :title="t('ADIF 导入 / 导出')" @update:open="open => { if (!open) tool = '' }"><AdifTool /></Sheet>
    <Sheet :open="tool === 'csv'" :title="t('CSV 批量登记收卡')" @update:open="open => { if (!open) tool = '' }"><ReceiptCsvTool /></Sheet>
    <Sheet :open="tool === 'stats'" wide :title="t('统计')" @update:open="open => { if (!open) tool = '' }"><LogStats v-if="tool === 'stats'" :filter="currentFilter" /></Sheet>
    <Sheet :open="tool === 'export'" :title="t('导出表格 / 图片')" @update:open="open => { if (!open) tool = '' }"><LogExport :filter="currentFilter" /></Sheet>
    <Sheet :open="editing !== null" wide :title="t(editing ? '编辑 QSO' : '新增 QSO')" @update:open="open => { if (!open) editing = null }"><QsoEditor v-if="editing !== null" :key="editing" :qso-id="editing" @saved="saved" /></Sheet>
  </div>
</template>
