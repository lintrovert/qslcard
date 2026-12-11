<script setup lang="ts">
// LogBook statistics for the log page's current filter (call sign, UTC time range): headline numbers, QSL completion,
// and single-series bar lists (band, mode, continent, year, top DXCC) plus column charts by month and UTC hour.
// One colour (the theme's primary), values in text colour, a tooltip on every bar, and each chart has a table view.
import { computed, onMounted, ref, watch } from 'vue'
import { t } from '@/lib/i18n'
import { loadStats, type Count, type LogFilter, type LogStats } from '@/lib/qsolog'

const props = defineProps<{ filter: LogFilter }>()
const stats = ref<LogStats | null>(null), error = ref(''), loading = ref(true)
async function load() {
  loading.value = true; error.value = ''
  try { stats.value = await loadStats(props.filter) } catch (err) { error.value = (err as Error).message }
  finally { loading.value = false }
}
onMounted(load)
watch(() => JSON.stringify(props.filter), load)

const continentNames: Record<string, string> = { AF: '非洲', AN: '南极洲', AS: '亚洲', EU: '欧洲', NA: '北美洲', OC: '大洋洲', SA: '南美洲' }
const percent = (part: number, whole: number) => (whole ? Math.round((part / whole) * 1000) / 10 : 0)
const tiles = computed(() => {
  const s = stats.value?.totals
  if (!s) return []
  return [
    { id: 'qsos', label: t('QSO'), value: s.qsos.toLocaleString() },
    { id: 'calls', label: t('不同呼号'), value: s.calls.toLocaleString() },
    { id: 'dxcc', label: t('DXCC 实体（已确认）'), value: `${s.dxcc_worked} (${s.dxcc_confirmed})` },
    { id: 'confirmed', label: t('已确认 QSO'), value: `${s.confirmed.toLocaleString()} · ${percent(s.confirmed, s.qsos)}%` },
  ]
})
const qsl = computed(() => {
  const s = stats.value?.totals
  if (!s) return []
  return [[t('QSL卡已寄出'), s.paper_sent], [t('QSL卡已收到'), s.paper_rcvd], [t('eQSL卡已收到'), s.eqsl_rcvd], [t('LoTW 已确认'), s.lotw_rcvd]].map(([label, n]) => ({ label: String(label), count: Number(n), pct: percent(Number(n), s.qsos) }))
})
interface Chart { id: string; title: string; rows: Count[]; label?: (key: string) => string }
const lists = computed<Chart[]>(() => {
  const s = stats.value
  if (!s) return []
  return [
    { id: 'band', title: t('按波段'), rows: s.bands },
    { id: 'mode', title: t('按模式'), rows: s.modes },
    { id: 'continent', title: t('按大洲'), rows: s.continents, label: (key: string) => t(continentNames[key] || key) },
    { id: 'year', title: t('按年份'), rows: s.years },
  ]
})
const columns = computed<Chart[]>(() => {
  const s = stats.value
  if (!s) return []
  const hours = Array.from({ length: 24 }, (_, h) => ({ key: String(h), count: s.hours.find(row => Number(row.key) === h)?.count || 0 }))
  // always 24 month slots ending with the newest month that has QSOs, so a short log keeps thin columns
  const last = s.months.at(-1)?.key || '', [year, month] = last.split('-').map(Number)
  const months = !last ? [] : Array.from({ length: 24 }, (_, i) => {
    const d = new Date(Date.UTC(year, month - 1 - (23 - i), 1)), key = d.toISOString().slice(0, 7)
    return { key, count: s.months.find(row => row.key === key)?.count || 0 }
  })
  return [
    { id: 'month', title: t('最近 24 个月'), rows: months },
    { id: 'hour', title: t('按 UTC 小时'), rows: hours, label: (key: string) => key.padStart(2, '0') },
  ]
})
const max = (rows: Count[]) => Math.max(1, ...rows.map(row => row.count))
const name = (chart: Chart, key: string) => (chart.label ? chart.label(key) : key || '-')
</script>

<template>
  <div id="logStats" class="grid gap-6">
    <p v-if="loading && !stats" class="text-sm text-muted-foreground">{{ t('正在读取') }}</p>
    <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
    <template v-if="stats">
      <p class="text-xs text-muted-foreground">
        {{ t('统计本站 LogBook 中符合当前筛选条件的 QSO。') }}
        <template v-if="stats.totals.first">{{ t('时间范围 {0} — {1}（UTC）', [stats.totals.first.slice(0, 10), (stats.totals.last || '').slice(0, 10)]) }}</template>
        <template v-if="stats.totals.local_only"> · {{ t('其中 {0} 条尚未写入 Wavelog', [stats.totals.local_only]) }}</template>
      </p>
      <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div v-for="tile in tiles" :key="tile.id" :data-stat="tile.id" class="grid gap-1 rounded-lg border bg-card px-3 py-2.5">
          <span class="text-xs text-muted-foreground">{{ tile.label }}</span>
          <strong class="text-lg font-semibold tabular-nums">{{ tile.value }}</strong>
        </div>
      </div>

      <section class="grid gap-2">
        <h3 class="text-sm font-semibold">{{ t('QSL 确认') }}</h3>
        <div v-for="row in qsl" :key="row.label" class="grid grid-cols-[8rem_minmax(0,1fr)_6.5rem] items-center gap-3 text-xs">
          <span class="text-muted-foreground">{{ row.label }}</span>
          <span class="h-2 rounded-full bg-muted" role="img" :aria-label="`${row.label} ${row.count} (${row.pct}%)`" :title="`${row.label} ${row.count} (${row.pct}%)`">
            <span class="block h-2 rounded-full bg-primary" :style="{ width: row.pct + '%' }" />
          </span>
          <span class="text-right tabular-nums">{{ row.count.toLocaleString() }} · {{ row.pct }}%</span>
        </div>
      </section>

      <div class="grid gap-6 md:grid-cols-2">
        <section v-for="chart in lists" :key="chart.id" :data-chart="chart.id" class="grid content-start gap-1.5">
          <h3 class="text-sm font-semibold">{{ chart.title }}</h3>
          <p v-if="!chart.rows.length" class="text-xs text-muted-foreground">{{ t('没有数据') }}</p>
          <div v-for="row in chart.rows.slice(0, 12)" :key="row.key" class="grid grid-cols-[5.5rem_minmax(0,1fr)_3.5rem] items-center gap-2 text-xs" :title="`${name(chart, row.key)}: ${row.count}`">
            <span class="truncate">{{ name(chart, row.key) }}</span>
            <span class="flex h-3 items-center"><span class="h-3 rounded-r-[4px] bg-primary" :style="{ width: Math.max(1, (row.count / max(chart.rows)) * 100) + '%' }" /></span>
            <span class="text-right tabular-nums text-muted-foreground">{{ row.count.toLocaleString() }}</span>
          </div>
          <p v-if="chart.rows.length > 12" class="text-xs text-muted-foreground">{{ t('另有 {0} 项', [chart.rows.length - 12]) }}</p>
        </section>
      </div>

      <section v-for="chart in columns" :key="chart.id" :data-chart="chart.id" class="grid gap-2">
        <h3 class="text-sm font-semibold">{{ chart.title }}</h3>
        <p v-if="!chart.rows.length" class="text-xs text-muted-foreground">{{ t('没有数据') }}</p>
        <div v-else class="flex h-28 items-end gap-[2px] border-b border-border/70" role="img" :aria-label="chart.title">
          <span v-for="row in chart.rows" :key="row.key" class="group relative flex h-full flex-1 items-end" :title="`${name(chart, row.key)}: ${row.count}`">
            <span class="w-full rounded-t-[4px] bg-primary transition-opacity group-hover:opacity-75" :style="{ height: (row.count / max(chart.rows)) * 100 + '%' }" />
          </span>
        </div>
        <div v-if="chart.rows.length" class="flex justify-between text-[11px] text-muted-foreground tabular-nums">
          <span>{{ name(chart, chart.rows[0].key) }}</span><span>{{ name(chart, chart.rows[chart.rows.length - 1].key) }}</span>
        </div>
        <details class="text-xs">
          <summary class="cursor-pointer text-muted-foreground">{{ t('以表格查看') }}</summary>
          <table class="mt-2 w-full max-w-sm tabular-nums"><tbody>
            <tr v-for="row in chart.rows" :key="row.key" class="border-b last:border-0"><td class="py-1 pr-4">{{ name(chart, row.key) }}</td><td class="py-1 text-right">{{ row.count.toLocaleString() }}</td></tr>
          </tbody></table>
        </details>
      </section>

      <section data-chart="dxcc" class="grid gap-2">
        <h3 class="text-sm font-semibold">{{ t('通联最多的 DXCC 实体') }}</h3>
        <p v-if="!stats.dxcc.length" class="text-xs text-muted-foreground">{{ t('没有数据') }}</p>
        <table v-else class="w-full text-xs tabular-nums">
          <thead><tr class="border-b text-left text-muted-foreground"><th class="py-1.5 font-medium">{{ t('实体') }}</th><th class="py-1.5 text-right font-medium">{{ t('QSO') }}</th><th class="py-1.5 text-right font-medium">{{ t('已确认') }}</th></tr></thead>
          <tbody>
            <tr v-for="row in stats.dxcc" :key="row.adif" class="border-b last:border-0">
              <td class="py-1.5">{{ row.name || t('DXCC {0}', [row.adif]) }}<span v-if="row.prefix" class="ml-1.5 text-muted-foreground">{{ row.prefix }}</span></td>
              <td class="py-1.5 text-right">{{ row.count.toLocaleString() }}</td>
              <td class="py-1.5 text-right">{{ row.confirmed.toLocaleString() }}</td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>
  </div>
</template>
