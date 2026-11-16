<script setup lang="ts">
// Mark many received cards at once from a CSV (preview the matches, then confirm).
import { ref } from 'vue'
import { Download } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { downloadText, upload, type ImportReport } from '@/lib/qsolog'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import ReportView from './ReportView.vue'

const file = ref<File | null>(null)
const report = ref<ImportReport | null>(null), message = ref(''), canCommit = ref(false), working = ref(false)
function pick(event: Event) { file.value = (event.target as HTMLInputElement).files?.[0] || null; canCommit.value = false; report.value = null; message.value = '' }
async function run(commit: boolean) {
  if (!file.value) { message.value = t('请选择 CSV 文件。'); return }
  if (commit && !confirm(t('登记这些收卡记录？'))) return
  canCommit.value = false; working.value = true; report.value = null; message.value = t(commit ? '正在登记' : '正在匹配')
  try {
    const result = await upload('csv', file.value, { action: 'receipts_csv', commit })
    report.value = result; message.value = ''; canCommit.value = !commit && result.new > 0
  } catch (error) { message.value = (error as Error).message }
  finally { working.value = false }
}
const template = () => downloadText('qsl-received-template.csv', '﻿呼号,通联日期,通联时间,波段,模式,类型,收卡日期,网格\r\nJA1ABC,2026-01-02,12:34,20m,FT8,QSL,2026-03-01,PM95\r\nBV2XYZ,2026-01-05,,40m,,eQSL,,\r\n')
const kind = (value: string) => (value === 'paper' ? t('QSL卡') : t('eQSL卡'))
const notes = (r: ImportReport) => (r.committed ? [r.offline ? t('Wavelog 暂时无法连接，已保存在本站，恢复连接后写回。') : r.replay_deferred ? t('已保存在本站，将在下次拉取时写回 Wavelog。') : t('已写回 Wavelog {0} 条，以 Wavelog 为准放弃 {1} 条。', [r.replay?.applied || 0, r.replay?.discarded || 0])] : [])
</script>

<template>
  <div class="grid gap-4">
    <p class="text-xs leading-relaxed text-muted-foreground">{{ t('按呼号和通联日期在本站日志中查找 QSO（填写通联时间时允许相差 50 分钟，可再用波段、模式缩小范围），找到唯一一条才会登记。Wavelog 可连接时立即写回，否则恢复连接后写回；如果 Wavelog 那边已改过同一条，以 Wavelog 为准。') }}</p>
    <Field :label="t('CSV 文件')" for="receiptCsvFile">
      <input id="receiptCsvFile" type="file" accept=".csv,text/csv,text/plain" class="block w-full text-sm file:mr-3 file:h-10 file:cursor-pointer file:rounded-lg file:border-0 file:bg-primary/10 file:px-4 file:font-medium file:text-primary hover:file:bg-primary/15" @change="pick">
    </Field>
    <div class="flex flex-wrap items-center gap-2">
      <Button id="receiptCsvTemplate" variant="ghost" @click="template"><Download />{{ t('下载模板') }}</Button>
      <span class="flex-1" />
      <Button id="receiptCsvPreview" variant="outline" :disabled="working" @click="run(false)">{{ t('预览') }}</Button>
      <Button id="receiptCsvCommit" :disabled="!canCommit || working" @click="run(true)">{{ t('确认登记') }}</Button>
    </div>
    <div id="receiptCsvReport" role="status" aria-live="polite">
      <p v-if="message" class="text-sm text-muted-foreground">{{ message }}</p>
      <ReportView
        v-else-if="report"
        :summary="t('共 {0} 行：可登记 {1}，重复或已收妥 {2}，无效 {3}', [report.parsed, report.new, report.duplicates, report.invalid]) + (report.committed ? t('（已登记）') : '')"
        :notes="notes(report)"
        :items="report.committed ? [] : (report.matches || []).map(m => t('第 {0} 行 {1} → {2} UTC 的 QSO（{3}）', [m.record, m.call, m.qso_time, kind(m.kind)]))"
        :problems="report.problems.map(p => t('第 {0} 行 {1}：{2}', [p.record, p.call || '-', t(p.reason)]))"
      />
    </div>
  </div>
</template>
