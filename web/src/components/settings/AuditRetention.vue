<script setup lang="ts">
// Retention period and archives of an operation log (api/audit-archive.php), shown inside its log card:
// log="business" in 用户设置 → 数据 (this account's own log), log="platform" in 系统设置 → 操作记录. Records past the
// period move into compressed monthly archives in this site's database (backed up with it), never deleted outright.
// Archived records are read back by UTC date range with the card's own filters; the card renders each row (slot "row").
import { computed, reactive, ref, watch } from 'vue'
import { Archive, Download, Eye } from 'lucide-vue-next'
import { api, apiBase, token } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import NumInput from '@/components/ui/NumInput.vue'
import StatusLine from './StatusLine.vue'

export interface ArchivedItem { id: string; created_at: string; action: string; [key: string]: unknown }
interface Month { period: string; count: number; first_at: string; last_at: string; bytes: number }
interface State { retention_days: number; last_run_at: string | null; last_moved: number; archives: Month[]; moved: number }

const props = defineProps<{ log: 'business' | 'platform'; idPrefix: string; active: boolean; filters?: Record<string, string> }>()
const emit = defineEmits<{ changed: [] }>()
defineSlots<{ row(props: { item: ArchivedItem; actions: Record<string, string> }): unknown }>()

const presets = [0, 90, 180, 365, 730, 1095, 1825]
const presetLabel = (days: number) => (days === 0 ? t('永久保留') : days % 365 === 0 ? t('{0} 年', [days / 365]) : t('{0} 天', [days]))
const state = reactive({ loaded: false, busy: false, days: 0, lastRun: null as string | null, lastMoved: 0, archives: [] as Month[] })
const preset = ref('0'), custom = ref(365)
const status = reactive({ text: '', error: false })
const view = reactive({ from: '', to: '', busy: false, items: [] as ArchivedItem[], cursor: null as string | null, actions: {} as Record<string, string>, text: '', error: false, shown: false })
const id = (name: string) => props.idPrefix + name
const chosenDays = computed(() => (preset.value === 'custom' ? custom.value : Number(preset.value)))

function apply(data: State) {
  state.days = data.retention_days; state.lastRun = data.last_run_at; state.lastMoved = data.last_moved; state.archives = data.archives || []
  if (presets.includes(data.retention_days)) preset.value = String(data.retention_days)
  else { preset.value = 'custom'; custom.value = data.retention_days }
  state.loaded = true
}
async function load() {
  state.busy = true
  try { apply(await api<State>('/audit-archive.php?log=' + props.log, { cache: 'no-store' })); status.text = ''; status.error = false }
  catch (error) { status.text = (error as Error).message; status.error = true }
  finally { state.busy = false }
}
watch(() => props.active, on => { if (on && !state.loaded && !state.busy) void load() }, { immediate: true })

async function save() {
  const days = chosenDays.value
  if (!Number.isInteger(days) || (days !== 0 && (days < 30 || days > 3650))) { status.text = t('请输入 30–3650 之间的整数天数。'); status.error = true; return }
  state.busy = true; status.text = t('正在保存'); status.error = false
  try {
    const data = await api<State>('/audit-archive.php', { method: 'PUT', body: JSON.stringify({ log: props.log, retention_days: days }) })
    apply(data)
    status.text = days === 0 ? t('已保存：所有记录都保留在操作记录中。')
      : data.moved >= 20000 ? t('已保存，已将 {0} 条过期记录移入归档，其余的会每天自动继续。', [data.moved])
      : data.moved > 0 ? t('已保存，已将 {0} 条过期记录移入归档。', [data.moved]) : t('已保存，目前没有过期的记录。')
    emit('changed')
  } catch (error) { status.text = (error as Error).message; status.error = true }
  finally { state.busy = false }
}

// the card's filters apply to what is shown; a CSV holds every archived record of the range
function query(extra: Record<string, string> = {}, filtered = true) {
  const q = new URLSearchParams({ log: props.log, from: view.from, to: view.to })
  if (filtered) for (const [key, value] of Object.entries(props.filters || {})) if (value) q.set(key, value)
  for (const [key, value] of Object.entries(extra)) q.set(key, value)
  return q
}
function checkRange() {
  if (!view.from || !view.to) { view.text = t('请选择开始和结束日期。'); view.error = true; return false }
  if (view.from > view.to) { view.text = t('开始日期不能晚于结束日期。'); view.error = true; return false }
  return true
}
async function read(reset: boolean) {
  if (view.busy || !checkRange()) return
  view.busy = true; view.text = t('正在读取'); view.error = false
  if (reset) { view.items = []; view.cursor = null }
  try {
    const data = await api<{ items: ArchivedItem[]; next_before: string | null; actions: Record<string, string> }>('/audit-archive.php?' + query(!reset && view.cursor ? { before: view.cursor } : {}), { cache: 'no-store' })
    view.actions = data.actions || view.actions; view.items = [...view.items, ...(data.items || [])]; view.cursor = data.next_before; view.shown = true
    view.text = view.items.length ? '' : t('这段时间没有归档记录。')
  } catch (error) { view.text = (error as Error).message; view.error = true }
  finally { view.busy = false }
}
async function download() {
  if (view.busy || !checkRange()) return
  view.busy = true; view.text = t('正在导出'); view.error = false
  try {
    const response = await fetch(`${apiBase}/audit-archive.php?` + query({ format: 'csv' }, false), { headers: { 'X-Admin-Token': token() }, cache: 'no-store' })
    if (!response.ok) { const body = await response.json().catch(() => ({})); throw new Error(t(body.error || '导出失败')) }
    const url = URL.createObjectURL(await response.blob()), a = document.createElement('a')
    a.href = url; a.download = (response.headers.get('Content-Disposition') || '').match(/filename="([^"]+)"/)?.[1] || `qsl-${props.log}-log.csv`
    document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 1000)
    view.text = t('已导出 CSV。')
  } catch (error) { view.text = (error as Error).message; view.error = true }
  finally { view.busy = false }
}
function month(entry: Month) {
  const [y, m] = entry.period.split('-').map(Number)
  view.from = entry.period + '-01'; view.to = entry.period + '-' + String(new Date(Date.UTC(y, m, 0)).getUTCDate()).padStart(2, '0')
}
function viewMonth(entry: Month) { month(entry); void read(true) }
function downloadMonth(entry: Month) { month(entry); void download() }
// the card's filters changed: an archive view on screen follows them
watch(() => JSON.stringify(props.filters || {}), () => { if (view.shown && view.from && view.to) void read(true) })

const size = (bytes: number) => (bytes < 1048576 ? t('{0} KB', [Math.max(0.1, bytes / 1024).toFixed(1)]) : t('{0} MB', [(bytes / 1048576).toFixed(1)]))
const when = (value: string | null) => { if (!value) return ''; const date = new Date(value); return Number.isNaN(date.getTime()) ? value : date.toLocaleString() }
defineExpose({ load })
</script>

<template>
  <section :id="id('Retention')" class="grid gap-4 rounded-lg border bg-muted/30 p-4" :aria-busy="state.busy || view.busy || undefined">
    <div class="flex items-start gap-2.5">
      <Archive class="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
      <div class="grid gap-1">
        <h3 class="text-sm font-semibold">{{ t('保留期与归档') }}</h3>
        <p class="text-xs leading-relaxed text-muted-foreground">{{ t('超过保留期的记录每天自动移入归档：按月压缩保存在本站数据库，随加密备份一起备份，不会直接删除。归档可以按日期查看和导出 CSV。') }}</p>
      </div>
    </div>

    <form class="flex flex-wrap items-end gap-2" novalidate @submit.prevent="save">
      <Field :label="t('保留期')" :for="id('RetentionPreset')" class="min-w-40">
        <NativeSelect :id="id('RetentionPreset')" v-model="preset" :disabled="state.busy">
          <option v-for="days in presets" :key="days" :value="String(days)">{{ presetLabel(days) }}</option>
          <option value="custom">{{ t('自定义天数') }}</option>
        </NativeSelect>
      </Field>
      <Field v-if="preset === 'custom'" :label="t('天数（30–3650）')" :for="id('RetentionDays')" class="w-36">
        <NumInput :id="id('RetentionDays')" v-model="custom" min="30" max="3650" step="1" inputmode="numeric" :disabled="state.busy" />
      </Field>
      <Button :id="id('RetentionSave')" type="submit" :disabled="state.busy || !state.loaded">{{ t('保存') }}</Button>
    </form>
    <StatusLine :id="id('RetentionStatus')" :text="status.text" :error="status.error" />
    <p v-if="state.loaded" :id="id('RetentionLast')" class="text-xs text-muted-foreground">
      {{ state.lastRun ? t('上次整理：{0}，移入 {1} 条。', [when(state.lastRun), state.lastMoved]) : state.days ? t('尚未整理过；保存后或每天自动整理。') : t('当前为永久保留，不会移动任何记录。') }}
    </p>

    <div v-if="state.loaded" class="grid gap-2">
      <h4 class="text-[13px] font-medium text-foreground/85">{{ t('归档月份（UTC）') }}</h4>
      <p v-if="!state.archives.length" :id="id('ArchiveEmpty')" class="text-sm text-muted-foreground">{{ t('暂无归档。') }}</p>
      <ul v-else :id="id('ArchiveMonths')" class="grid divide-y rounded-lg border bg-card">
        <li v-for="entry in state.archives" :key="entry.period" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 text-sm">
          <strong class="font-medium tabular-nums">{{ entry.period }}</strong>
          <span class="text-muted-foreground">{{ t('{0} 条', [entry.count]) + ' · ' + size(entry.bytes) }}</span>
          <span class="ml-auto flex flex-wrap gap-1">
            <Button variant="ghost" size="sm" :disabled="view.busy" :aria-label="t('查看 {0} 的归档', [entry.period])" @click="viewMonth(entry)"><Eye />{{ t('查看') }}</Button>
            <Button variant="ghost" size="sm" :disabled="view.busy" :aria-label="t('下载 {0} 的归档 CSV', [entry.period])" @click="downloadMonth(entry)"><Download />{{ t('下载 CSV') }}</Button>
          </span>
        </li>
      </ul>
    </div>

    <form v-if="state.loaded" class="grid gap-2" @submit.prevent="read(true)">
      <div class="flex flex-wrap items-end gap-2">
        <Field :label="t('开始日期（UTC）')" :for="id('ArchiveFrom')" class="min-w-40 flex-1 sm:flex-none"><Input :id="id('ArchiveFrom')" v-model="view.from" type="date" /></Field>
        <Field :label="t('结束日期（UTC）')" :for="id('ArchiveTo')" class="min-w-40 flex-1 sm:flex-none"><Input :id="id('ArchiveTo')" v-model="view.to" type="date" /></Field>
        <Button :id="id('ArchiveRead')" type="submit" variant="outline" :disabled="view.busy"><Eye />{{ t('查看归档') }}</Button>
        <Button :id="id('ArchiveDownload')" variant="outline" :disabled="view.busy" @click="download"><Download />{{ t('下载 CSV') }}</Button>
      </div>
      <p class="text-xs text-muted-foreground">{{ t('查看时使用上方的筛选条件；下载 CSV 包含这段时间的全部归档记录。') }}</p>
    </form>
    <StatusLine :id="id('ArchiveStatus')" :text="view.text" :error="view.error" />
    <div :id="id('ArchiveList')" class="grid divide-y rounded-lg border bg-card empty:hidden">
      <template v-for="item in view.items" :key="item.id"><slot name="row" :item="item" :actions="view.actions" /></template>
    </div>
    <div><Button :id="id('ArchiveMore')" :hidden="!view.cursor" variant="outline" size="sm" :disabled="view.busy" @click="read(false)">{{ t('加载更早记录') }}</Button></div>
  </section>
</template>
