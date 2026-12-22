<script setup lang="ts">
// 系统设置 → 诊断 (system administrator): what api/diagnostics.php found about the server, files, database and background
// work, section by section. Read-only apart from two safe
// actions: clearing the cached copies and starting the background process.
import { computed, onMounted, ref } from 'vue'
import { CircleAlert, CircleCheck, Info, Play, RefreshCw, Stethoscope, Trash2, TriangleAlert } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import StatusLine from './StatusLine.vue'

type State = 'ok' | 'info' | 'warn' | 'error'
interface Item { label: string; value: string; state: State; args?: (string | number)[]; time?: string; hint?: string; hint_args?: (string | number)[] }
interface Section { key: string; title: string; items: Item[] }
interface Report { checked_at: string; counts: { error: number; warn: number }; sections: Section[]; cleared?: number; started?: boolean }

const report = ref<Report | null>(null), busy = ref(false), status = ref(''), failed = ref(false)
const states: Record<State, { icon: object; tone: string; text: string }> = {
  ok: { icon: CircleCheck, tone: 'text-success', text: '正常' },
  info: { icon: Info, tone: 'text-muted-foreground', text: '信息' },
  warn: { icon: TriangleAlert, tone: 'text-warning', text: '需要注意' },
  error: { icon: CircleAlert, tone: 'text-destructive', text: '有问题' },
}
const stateOf = (item: Item) => states[item.state] || states.info
const when = (iso?: string) => (iso ? new Date(iso).toLocaleString() : '')
const value = (item: Item) => [item.value ? t(item.value, item.args) : '', when(item.time)].filter(Boolean).join(' · ')
const summary = computed(() => {
  const counts = report.value?.counts
  if (!counts) return ''
  return counts.error || counts.warn ? t('{0} 项有问题，{1} 项需要注意', [counts.error, counts.warn]) : t('没有发现问题')
})
const tone = computed(() => (!report.value ? 'text-muted-foreground' : report.value.counts.error ? 'text-destructive' : report.value.counts.warn ? 'text-warning' : 'text-success'))
// what needs attention comes first inside each section
const order: Record<State, number> = { error: 0, warn: 1, ok: 2, info: 2 }
const sorted = (items: Item[]) => items.map((item, index) => ({ item, index })).sort((a, b) => (order[a.item.state] ?? 2) - (order[b.item.state] ?? 2) || a.index - b.index).map(row => row.item)

async function run(note: string, body: Record<string, unknown> | null, done: (data: Report) => string) {
  if (busy.value) return
  busy.value = true; failed.value = false; status.value = t(note)
  try {
    const data = await api<Report>('/diagnostics.php', body ? { method: 'POST', body: JSON.stringify(body) } : { cache: 'no-store' })
    report.value = data; status.value = done(data)
  } catch (error) { failed.value = true; status.value = (error as Error).message }
  finally { busy.value = false }
}
const check = () => run('正在检查', null, () => '')
const clearCache = () => run('正在清除缓存', { action: 'clear_cache' }, data => t('已清除 {0} 个缓存文件，下次打开页面时会重新生成。', [data.cleared ?? 0]))
const startWorker = () => run('正在启动后台进程', { action: 'start_worker' }, data => {
  if (data.started) return t('后台进程正在运行。')
  failed.value = true
  return t('后台进程没有启动，请看“后台任务”里的说明。')
})
onMounted(check)
</script>

<template>
  <div id="diagnostics" class="grid gap-5" :aria-busy="busy || undefined">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-xl border bg-card px-5 py-4 shadow-xs">
      <Stethoscope class="size-4.5 shrink-0 text-muted-foreground" aria-hidden="true" />
      <div class="min-w-0 flex-1 basis-60">
        <h2 class="text-sm font-semibold">{{ t('诊断') }}</h2>
        <p class="mt-0.5 text-xs leading-relaxed text-muted-foreground">{{ t('检查服务器、文件、数据库和后台任务的状态，只读取，不改动数据。') }}</p>
        <p v-if="report" id="diagnosticsSummary" :class="['mt-1.5 text-sm font-medium', tone]">{{ summary }}<span class="ml-2 text-xs font-normal text-muted-foreground">{{ when(report.checked_at) }}</span></p>
      </div>
      <div class="flex flex-wrap gap-2">
        <Button id="diagnosticsRefresh" variant="outline" :disabled="busy" @click="check"><RefreshCw :class="busy && 'motion-safe:animate-spin'" />{{ t('重新检查') }}</Button>
        <Button id="diagnosticsClearCache" variant="outline" :disabled="busy || !report" @click="clearCache"><Trash2 />{{ t('清除缓存') }}</Button>
        <Button id="diagnosticsStartWorker" variant="outline" :disabled="busy || !report" @click="startWorker"><Play />{{ t('启动后台进程') }}</Button>
      </div>
    </div>
    <StatusLine id="diagnosticsStatus" :text="status" :error="failed" />

    <div class="grid items-start gap-5 md:grid-cols-2">
      <section v-for="section in report?.sections || []" :id="'diagnostics-' + section.key" :key="section.key + section.title" class="overflow-hidden rounded-xl border bg-card shadow-xs">
        <h3 class="border-b bg-muted/30 px-5 py-2.5 text-xs font-semibold text-muted-foreground">{{ t(section.title) }}</h3>
        <ul class="divide-y">
          <li v-for="(item, index) in sorted(section.items)" :key="index" :data-state="item.state" class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 px-5 py-2.5">
            <component :is="stateOf(item).icon" :class="['mt-0.5 size-4', stateOf(item).tone]" aria-hidden="true" />
            <div class="min-w-0">
              <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 text-sm">
                <span class="[overflow-wrap:anywhere]">{{ t(item.label) }}<span class="sr-only">（{{ t(stateOf(item).text) }}）</span></span>
                <span class="ml-auto text-right text-muted-foreground tabular-nums [overflow-wrap:anywhere]">{{ value(item) }}</span>
              </div>
              <p v-if="item.hint" class="mt-0.5 text-xs leading-relaxed text-muted-foreground">{{ t(item.hint, item.hint_args) }}</p>
            </div>
          </li>
        </ul>
      </section>
    </div>
  </div>
</template>
