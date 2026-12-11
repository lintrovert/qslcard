<script setup lang="ts">
// LogBook export of the QSOs matching the log page's current filter: CSV (UTF-8 with BOM), Excel (.xlsx) or a PNG
// image of the newest QSOs (for sharing). ADIF export stays in the ADIF tool. Everything is built in the browser from
// the site's own copy of the log; nothing is sent elsewhere.
import { computed, ref } from 'vue'
import { Download, FileSpreadsheet, ImageDown } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { downloadText, loadRows, log, type ExportRow, type LogFilter } from '@/lib/qsolog'
import { csv, xlsx } from '@/lib/xlsx'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'

const props = defineProps<{ filter: LogFilter }>()
const station = ref(''), imageCount = ref('50'), working = ref(false), message = ref('')
const stations = computed(() => log.status?.stations || [])
const summary = computed(() => [props.filter.keyword ? t('呼号包含 {0}', [props.filter.keyword.toUpperCase()]) : '', props.filter.since ? t('自 {0}', [props.filter.since]) : '',
  props.filter.until ? t('至 {0}', [props.filter.until]) : ''].filter(Boolean).join(' · ') || t('全部 QSO'))
const stamp = () => new Date().toISOString().slice(0, 16).replace(/[-:T]/g, '')
const mhz = (hz: number | null) => (hz ? String(Math.round(hz) / 1e6) : '')
const yes = (v: string) => (['Y', 'V'].includes((v || '').toUpperCase()) ? 'Y' : '')

const columns: [string, number, (r: ExportRow) => string | number][] = [
  ['呼号', 12, r => r.call], ['通联时间（UTC）', 17, r => r.time_on], ['波段', 7, r => r.band], ['频率（MHz）', 11, r => mhz(r.freq_hz)], ['模式', 8, r => r.mode],
  ['发出信号报告', 8, r => r.rst_sent], ['收到信号报告', 8, r => r.rst_rcvd], ['对方网格', 9, r => r.gridsquare], ['对方姓名', 14, r => r.name], ['对方 QTH', 18, r => r.qth],
  ['国家 / 地区', 16, r => r.country], ['DXCC', 6, r => (r.dxcc ? Number(r.dxcc) || r.dxcc : '')], ['发射功率（W）', 8, r => (r.tx_pwr ? Number(r.tx_pwr) || r.tx_pwr : '')],
  ['台站', 6, r => r.station_id], ['本台呼号', 12, r => r.station_call], ['QSL卡已寄出', 8, r => yes(r.qsl_sent)], ['QSL卡已收到', 8, r => yes(r.qsl_rcvd)],
  ['收卡日期', 11, r => r.qsl_rcvd_date], ['eQSL卡已收到', 8, r => yes(r.eqsl_rcvd)], ['LoTW 已确认', 8, r => yes(r.lotw_rcvd)], ['备注', 24, r => r.comment],
  ['尚未写入 Wavelog', 8, r => (r.pending ? 'Y' : '')],
]

async function rows(max: number) {
  message.value = t('正在读取')
  const result = await loadRows({ ...props.filter, station: station.value }, max, (done, total) => { message.value = t('正在读取 {0} / {1}', [done, total]) })
  if (!result.rows.length) throw new Error(t('没有符合条件的 QSO。'))
  return result
}
async function table(kind: 'csv' | 'xlsx') {
  working.value = true
  try {
    const { rows: list, all } = await rows(50000)
    const header = columns.map(c => t(c[0])), body = list.map(r => columns.map(c => c[2](r)))
    const name = `logbook-${stamp()}.${kind}`
    if (kind === 'csv') downloadText(name, csv(header, body), 'text/csv;charset=utf-8')
    else save(name, xlsx('LogBook', header, body, columns.map(c => c[1])))
    message.value = t('已导出 {0} 条 QSO。', [list.length]) + (all > list.length ? ' ' + t('一次最多导出 {0} 条，请缩小时间范围分批导出。', [list.length]) : '')
  } catch (error) { message.value = (error as Error).message }
  finally { working.value = false }
}
function save(name: string, blob: Blob) {
  const url = URL.createObjectURL(blob), a = document.createElement('a')
  a.href = url; a.download = name; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 1000)
}

// PNG: a light table of the newest QSOs (call sign, time, band, mode, reports, grid, confirmations), 2× for sharp text.
async function image() {
  working.value = true
  try {
    const { rows: list, all } = await rows(Number(imageCount.value))
    const own = mostCommon(list.map(r => r.station_call).filter(Boolean))
    const cols: [string, number, (r: ExportRow) => string][] = [
      [t('呼号'), 150, r => r.call], [t('通联时间（UTC）'), 170, r => r.time_on], [t('波段'), 70, r => r.band], [t('模式'), 80, r => r.mode],
      [t('信号'), 110, r => `${r.rst_sent || '-'} / ${r.rst_rcvd || '-'}`], [t('网格'), 90, r => r.gridsquare.slice(0, 6)],
      ['QSL', 50, r => (yes(r.qsl_rcvd) ? '✓' : '')], ['eQSL', 55, r => (yes(r.eqsl_rcvd) ? '✓' : '')], ['LoTW', 55, r => (yes(r.lotw_rcvd) ? '✓' : '')],
    ]
    const pad = 28, rowH = 30, headH = 92, width = pad * 2 + cols.reduce((n, c) => n + c[1], 0), height = headH + rowH * (list.length + 1) + pad + 24
    const canvas = document.createElement('canvas'), scale = 2
    canvas.width = width * scale; canvas.height = height * scale
    const g = canvas.getContext('2d')!
    g.scale(scale, scale)
    const font = (size: number, weight = 400, mono = false) => `${weight} ${size}px ${mono ? 'ui-monospace, Menlo, Consolas, monospace' : 'system-ui, -apple-system, "Segoe UI", "Microsoft YaHei", sans-serif'}`
    g.fillStyle = '#ffffff'; g.fillRect(0, 0, width, height)
    g.fillStyle = '#0f172a'; g.font = font(22, 700); g.textBaseline = 'middle'
    g.fillText(`${own ? own + ' ' : ''}LogBook`, pad, pad + 10)
    g.fillStyle = '#64748b'; g.font = font(13)
    g.fillText(`${summary.value} · ${t('最近 {0} 条，共 {1} 条', [list.length, all])}`, pad, pad + 38)
    let y = headH
    g.fillStyle = '#f1f5f9'; g.fillRect(pad, y, width - pad * 2, rowH)
    g.fillStyle = '#475569'; g.font = font(12, 600)
    let x = pad + 10
    for (const [label, w] of cols) { g.fillText(label, x, y + rowH / 2); x += w }
    list.forEach((r, i) => {
      y += rowH
      if (i % 2) { g.fillStyle = '#f8fafc'; g.fillRect(pad, y, width - pad * 2, rowH) }
      x = pad + 10
      cols.forEach(([, w, value], c) => {
        g.fillStyle = c === 0 ? '#0f172a' : '#334155'; g.font = c === 0 ? font(14, 700, true) : font(13, 400, c >= 1 && c <= 5)
        let text = value(r)
        while (text && g.measureText(text).width > w - 12) text = text.slice(0, -1)
        g.fillText(text, x, y + rowH / 2); x += w
      })
    })
    g.strokeStyle = '#e2e8f0'; g.lineWidth = 1; g.strokeRect(pad + 0.5, headH + 0.5, width - pad * 2 - 1, rowH * (list.length + 1) - 1)
    g.fillStyle = '#94a3b8'; g.font = font(11)
    g.fillText(t('生成于 {0} UTC', [new Date().toISOString().slice(0, 16).replace('T', ' ')]), pad, height - pad / 2 - 6)
    const blob = await new Promise<Blob | null>(resolve => canvas.toBlob(resolve, 'image/png'))
    if (!blob) throw new Error(t('图片生成失败。'))
    save(`logbook-${stamp()}.png`, blob)
    message.value = t('已生成图片（{0} 条 QSO）。', [list.length])
  } catch (error) { message.value = (error as Error).message }
  finally { working.value = false }
}
function mostCommon(list: string[]) {
  const counts = new Map<string, number>()
  for (const item of list) counts.set(item, (counts.get(item) || 0) + 1)
  return [...counts].sort((a, b) => b[1] - a[1])[0]?.[0] || ''
}
</script>

<template>
  <div id="logExport" class="grid gap-5">
    <p class="text-sm text-muted-foreground">{{ t('导出日志页当前筛选条件下的 QSO：{0}', [summary]) }}</p>
    <div class="grid gap-4 sm:grid-cols-2">
      <Field :label="t('台站')" for="exportStation">
        <NativeSelect id="exportStation" v-model="station">
          <option value="">{{ t('全部台站') }}</option>
          <option v-for="id in stations" :key="id" :value="String(id)">{{ t('台站 {0}', [id]) }}</option>
        </NativeSelect>
      </Field>
    </div>
    <section class="grid gap-3 rounded-lg border p-4">
      <h3 class="flex items-center gap-2 text-sm font-semibold"><FileSpreadsheet class="size-4 text-primary" />{{ t('表格') }}</h3>
      <p class="text-xs leading-relaxed text-muted-foreground">{{ t('包含呼号、时间、波段、频率、模式、信号报告、网格、姓名、QTH、DXCC、QSL / eQSL / LoTW 确认等列，最多 50000 条。') }}</p>
      <div class="flex flex-wrap gap-2">
        <Button id="exportXlsx" :disabled="working" @click="table('xlsx')"><Download />{{ t('导出 Excel（.xlsx）') }}</Button>
        <Button id="exportCsv" variant="outline" :disabled="working" @click="table('csv')"><Download />{{ t('导出 CSV') }}</Button>
      </div>
    </section>
    <section class="grid gap-3 rounded-lg border p-4">
      <h3 class="flex items-center gap-2 text-sm font-semibold"><ImageDown class="size-4 text-primary" />{{ t('图片') }}</h3>
      <p class="text-xs leading-relaxed text-muted-foreground">{{ t('生成最近若干条 QSO 的 PNG 图片，便于分享；不含对方姓名、QTH 等个人信息。') }}</p>
      <div class="flex flex-wrap items-end gap-2">
        <Field :label="t('条数')" for="exportImageCount">
          <NativeSelect id="exportImageCount" v-model="imageCount"><option v-for="n in ['25', '50', '100']" :key="n" :value="n">{{ n }}</option></NativeSelect>
        </Field>
        <Button id="exportPng" variant="outline" :disabled="working" @click="image"><ImageDown />{{ t('生成图片（PNG）') }}</Button>
      </div>
    </section>
    <p id="exportMessage" role="status" aria-live="polite" class="min-h-5 text-sm text-muted-foreground">{{ message }}</p>
  </div>
</template>
