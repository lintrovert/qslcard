<script setup lang="ts">
// ADIF import (preview, then confirm), the explicit push to Wavelog, and ADIF export.
import { computed, ref } from 'vue'
import { Download, FileUp, Send } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { exportAdif, log, pendingCount, push, upload, type ImportReport } from '@/lib/qsolog'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import ReportView from './ReportView.vue'

const stations = computed(() => log.status?.stations || [])
const station = ref(String(stations.value[0] ?? ''))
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
const pushText = computed(() => log.pushNote?.() || (pendingCount() ? t('本站有 {0} 条 QSO 尚未写入 Wavelog，只有点「推送至 Wavelog」才会写入。', [pendingCount()]) : t('本站没有待推送的 QSO。')))
</script>

<template>
  <div class="grid gap-6">
    <section class="grid gap-4">
      <h3 class="flex items-center gap-2 text-sm font-semibold"><FileUp class="size-4 text-primary" />{{ t('导入') }}</h3>
      <p class="text-xs leading-relaxed text-muted-foreground">{{ t('导入的 QSO 先保存在本站，不会自动写入 Wavelog，需要在下方点「推送至 Wavelog」。与已有记录在同一台站、同呼号、同波段、同模式且时间相差 50 分钟以内的视为重复，不会重复导入。') }}</p>
      <div class="grid gap-4 sm:grid-cols-2">
        <Field :label="t('导入到台站')" for="adifStation">
          <NativeSelect id="adifStation" v-model="station" @change="reset">
            <option v-for="id in stations" :key="id" :value="String(id)">{{ t('台站 {0}', [id]) }}</option>
          </NativeSelect>
        </Field>
        <Field :label="t('ADIF 文件（.adi）')" for="adifFile">
          <input id="adifFile" type="file" accept=".adi,.adif,text/plain" class="block w-full text-sm file:mr-3 file:h-10 file:cursor-pointer file:rounded-lg file:border-0 file:bg-primary/10 file:px-4 file:font-medium file:text-primary hover:file:bg-primary/15" @change="pick">
        </Field>
      </div>
      <div class="flex flex-wrap justify-end gap-2">
        <Button id="adifPreview" variant="outline" :disabled="working" @click="run(false)">{{ t('预览') }}</Button>
        <Button id="adifCommit" :disabled="!canCommit || working" @click="run(true)">{{ t('确认导入') }}</Button>
      </div>
      <div id="adifReport" role="status" aria-live="polite">
        <p v-if="message" class="text-sm text-muted-foreground">{{ message }}</p>
        <ReportView
          v-else-if="report" :summary="t('共解析 {0} 条：可导入 {1}，重复 {2}，无效 {3}', [report.parsed, report.new, report.duplicates, report.invalid]) + (report.committed ? t('（已导入）') : '')"
          :problems="report.problems.map(p => t('第 {0} 条 {1}：{2}', [p.record, p.call || '-', t(p.reason)]))"
        />
      </div>
    </section>

    <section class="grid gap-3 rounded-xl border bg-muted/30 p-4">
      <h3 class="flex items-center gap-2 text-sm font-semibold"><Send class="size-4 text-primary" />{{ t('推送至 Wavelog') }}</h3>
      <p id="adifPushState" role="status" aria-live="polite" class="text-sm text-muted-foreground">{{ pushText }}</p>
      <div class="flex justify-end"><Button id="adifPush" :disabled="log.busy || !pendingCount()" @click="push">{{ t('推送至 Wavelog') }}</Button></div>
    </section>

    <section class="grid gap-4">
      <h3 class="flex items-center gap-2 text-sm font-semibold"><Download class="size-4 text-primary" />{{ t('导出 ADIF') }}</h3>
      <div class="grid gap-4 sm:grid-cols-3">
        <Field :label="t('导出台站')" for="adifExportStation">
          <NativeSelect id="adifExportStation" v-model="exportStation">
            <option value="">{{ t('全部授权台站') }}</option>
            <option v-for="id in stations" :key="id" :value="String(id)">{{ t('台站 {0}', [id]) }}</option>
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
