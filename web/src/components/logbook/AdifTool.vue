<script setup lang="ts">
// ADIF import into one station (preview, then confirm) and ADIF export.
import { computed, ref } from 'vue'
import { Download, FileUp } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { exportAdif, log, upload, type ImportReport } from '@/lib/qsolog'
import { stationLabel } from '@/lib/stations'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import ReportView from './ReportView.vue'

const stations = computed(() => log.status?.stations || [])
const active = computed(() => stations.value.filter(s => s.active))
const station = ref(String(active.value.find(s => s.is_default)?.id ?? active.value[0]?.id ?? ''))
const file = ref<File | null>(null)
const report = ref<ImportReport | null>(null), message = ref(''), canCommit = ref(false), working = ref(false)
const exportStation = ref(''), since = ref(''), until = ref(''), exportError = ref('')

function reset() { canCommit.value = false; report.value = null; message.value = '' }
function pick(event: Event) { file.value = (event.target as HTMLInputElement).files?.[0] || null; reset() }
async function run(commit: boolean) {
  if (!file.value) { message.value = t('请选择 ADIF（.adi）文件。'); return }
  canCommit.value = false; working.value = true; report.value = null; message.value = t(commit ? '正在导入' : '正在解析')
  try {
    const result = await upload('adif', file.value, { action: 'import', station_id: Number(station.value), commit })
    report.value = result; message.value = ''; canCommit.value = !commit && result.new > 0
  } catch (error) { message.value = (error as Error).message }
  finally { working.value = false }
}
async function runExport() {
  exportError.value = ''
  const query = new URLSearchParams({ export: '1' })
  if (exportStation.value) query.set('station_id', exportStation.value)
  if (since.value) query.set('since', since.value)
  if (until.value) query.set('until', until.value)
  try { await exportAdif(query) } catch (error) { exportError.value = (error as Error).message }
}
</script>

<template>
  <div class="grid gap-6">
    <section class="grid gap-4">
      <h3 class="flex items-center gap-2 text-sm font-semibold"><FileUp class="size-4 text-primary" />{{ t('导入') }}</h3>
      <p class="text-xs leading-relaxed text-muted-foreground">{{ t('与已有记录在同一台站、同呼号、同波段、同模式且时间相差 50 分钟以内的视为重复，不会重复导入。文件里没有 DXCC 时按呼号判断。') }}</p>
      <div class="grid gap-4 sm:grid-cols-2">
        <Field :label="t('导入到台站')" for="adifStation">
          <NativeSelect id="adifStation" v-model="station" @change="reset">
            <option v-for="s in active" :key="s.id" :value="String(s.id)">{{ stationLabel(s) }}</option>
          </NativeSelect>
        </Field>
        <Field :label="t('ADIF 文件（.adi）')" for="adifFile">
          <input id="adifFile" type="file" accept=".adi,.adif,text/plain" class="block w-full text-sm file:mr-3 file:h-10 file:cursor-pointer file:rounded-lg file:border-0 file:bg-primary/10 file:px-4 file:font-medium file:text-primary hover:file:bg-primary/15" @change="pick">
        </Field>
      </div>
      <div class="flex flex-wrap justify-end gap-2">
        <Button id="adifPreview" variant="outline" :disabled="working" @click="run(false)">{{ t('预览') }}</Button>
        <Button id="adifCommit" :disabled="!canCommit || working || !station" @click="run(true)">{{ t('确认导入') }}</Button>
      </div>
      <div id="adifReport" role="status" aria-live="polite">
        <p v-if="message" class="text-sm text-muted-foreground">{{ message }}</p>
        <ReportView
          v-else-if="report" :summary="t('共解析 {0} 条：可导入 {1}，重复 {2}，无效 {3}', [report.parsed, report.new, report.duplicates, report.invalid]) + (report.committed ? t('（已导入）') : '')"
          :problems="report.problems.map(p => t('第 {0} 条 {1}：{2}', [p.record, p.call || '-', t(p.reason)]))"
        />
      </div>
    </section>

    <section class="grid gap-4">
      <h3 class="flex items-center gap-2 text-sm font-semibold"><Download class="size-4 text-primary" />{{ t('导出 ADIF') }}</h3>
      <div class="grid gap-4 sm:grid-cols-3">
        <Field :label="t('导出台站')" for="adifExportStation">
          <NativeSelect id="adifExportStation" v-model="exportStation">
            <option value="">{{ t('全部台站') }}</option>
            <option v-for="s in stations" :key="s.id" :value="String(s.id)">{{ stationLabel(s) }}</option>
          </NativeSelect>
        </Field>
        <Field :label="t('起始日期')" for="adifExportSince"><Input id="adifExportSince" v-model="since" type="date" /></Field>
        <Field :label="t('结束日期')" for="adifExportUntil"><Input id="adifExportUntil" v-model="until" type="date" /></Field>
      </div>
      <p v-if="exportError" class="text-sm text-destructive">{{ exportError }}</p>
      <div class="flex justify-end"><Button id="adifExport" variant="outline" @click="runExport"><Download />{{ t('导出 ADIF') }}</Button></div>
    </section>
  </div>
</template>
