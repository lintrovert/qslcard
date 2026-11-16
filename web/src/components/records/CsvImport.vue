<script setup lang="ts">
// CSV import of shipping records: check first (nothing is written), then confirm.
import { ref } from 'vue'
import { Download, FileCheck2, Upload } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Input from '@/components/ui/Input.vue'

interface Report { parsed: number; new: number; duplicates: number; invalid: number; committed?: boolean; problems: { record: number; call?: string; reason: string }[] }
const emit = defineEmits<{ imported: [] }>()
const file = ref<File | null>(null)
const report = ref<Report | null>(null)
const message = ref('')
const busy = ref(false)

async function send(commit: boolean) {
  if (!file.value) throw new Error(t('请选择 CSV 文件。'))
  const body = new FormData()
  body.append('csv', file.value)
  body.append('data', JSON.stringify({ action: 'csv', commit }))
  return api<Report>('/cards-bulk.php', { method: 'POST', body })
}
async function run(commit: boolean) {
  if (commit && !confirm(t('导入这些寄送记录？'))) return
  busy.value = true; report.value = null; message.value = commit ? t('正在导入') : t('正在检查')
  try {
    report.value = await send(commit); message.value = ''
    if (report.value.committed) emit('imported')
  } catch (error) { message.value = (error as Error).message }
  finally { busy.value = false }
}
function choose(event: Event) { file.value = (event.target as HTMLInputElement).files?.[0] || null; report.value = null; message.value = '' }
function template() {
  const text = '﻿呼号,寄出日期,寄送地址,回邮地址,留言,QSO编号\r\nJA1ABC,2026-03-01,经卡片局（QSL Bureau）,,,\r\nBV2XYZ,2026-03-01,"No. 1 Example Rd, Taipei",,TNX QSO,\r\n'
  const url = URL.createObjectURL(new Blob([text], { type: 'text/csv' })), link = document.createElement('a')
  link.href = url; link.download = 'qsl-shipping-template.csv'; document.body.append(link); link.click(); link.remove()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}
</script>

<template>
  <form id="cardCsvForm" class="grid gap-4" @submit.prevent>
    <p class="text-sm text-muted-foreground">{{ t('必需的列：呼号、寄出日期、寄送地址；可选：回邮地址、留言、QSO编号（填写后关联 Wavelog 日志中的该条 QSO，呼号必须一致）。相同呼号、寄出日期和地址的记录，以及已关联寄送记录的 QSO 会跳过，不会重复建立。支持 UTF-8 或 Excel 默认的中文编码。') }}</p>
    <Input id="cardCsvFile" type="file" accept=".csv,text/csv,text/plain" :aria-label="t('CSV 文件')" class="h-auto py-1.5" @change="choose" />
    <div class="flex flex-wrap gap-2">
      <Button id="cardCsvTemplate" variant="ghost" @click="template"><Download />{{ t('下载模板') }}</Button>
      <span class="flex-1" />
      <Button id="cardCsvPreview" variant="outline" :disabled="busy || !file" @click="run(false)"><FileCheck2 />{{ t('预览') }}</Button>
      <Button id="cardCsvCommit" :disabled="busy || !report?.new || report.committed" @click="run(true)"><Upload />{{ t('确认导入') }}</Button>
    </div>
    <div id="cardCsvReport" role="status" aria-live="polite" class="text-sm">
      <p v-if="message">{{ message }}</p>
      <template v-if="report">
        <p class="rounded-md bg-muted px-3 py-2">{{ t('共 {0} 行：可导入 {1}，重复 {2}，无效 {3}', [report.parsed, report.new, report.duplicates, report.invalid]) }}{{ report.committed ? t('（已导入）') : '' }}</p>
        <ul v-if="report.problems.length" class="mt-2 list-disc space-y-1 pl-5 text-muted-foreground">
          <li v-for="(p, index) in report.problems" :key="index">{{ t('第 {0} 行 {1}：{2}', [p.record, p.call || '-', t(p.reason)]) }}</li>
        </ul>
      </template>
    </div>
  </form>
</template>
