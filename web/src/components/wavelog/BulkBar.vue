<script setup lang="ts">
// Create shipping records for every selected QSO at once (selection is kept across pages). Preview first; any
// edit invalidates the preview.
import { computed, nextTick, ref, watch } from 'vue'
import { PackagePlus, X } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { today } from '@/lib/records'
import Button from '@/components/ui/Button.vue'
import DateParts from '@/components/DateParts.vue'
import Field from '@/components/ui/Field.vue'
import Textarea from '@/components/ui/Textarea.vue'
import ReportView from './ReportView.vue'

interface BulkReport { parsed: number; new: number; duplicates: number; invalid: number; committed: boolean; problems: { record: number; call?: string; reason: string }[]; created?: { id: number; record_no: string; call_sign: string }[] }
const selected = defineModel<Map<string, string>>({ required: true }) // qso id -> call sign
const emit = defineEmits<{ created: [] }>()
const sentDate = ref(today()), address = ref(''), returnAddress = ref('')
const report = ref<BulkReport | null>(null), message = ref(''), previewed = ref(false), working = ref(false)
const shown = computed(() => selected.value.size > 0 || !!report.value || !!message.value)

function invalidate() { previewed.value = false; report.value = null; message.value = '' }
watch([sentDate, address, returnAddress], invalidate)
watch(() => selected.value.size, invalidate)
const body = (commit: boolean) => ({ action: 'qsos', qso_ids: [...selected.value.keys()].map(Number), sent_date: sentDate.value, address: address.value.trim(), return_address: returnAddress.value.trim(), commit })
async function preview() {
  if (!sentDate.value || !address.value.trim()) { message.value = t('请填写寄出日期和寄送地址。'); return }
  working.value = true; report.value = null; message.value = t('正在检查')
  try { const r = await api<BulkReport>('/cards-bulk.php', { method: 'POST', body: JSON.stringify(body(false)) }); report.value = r; message.value = ''; previewed.value = r.new > 0 }
  catch (error) { message.value = (error as Error).message }
  finally { working.value = false }
}
async function commit() {
  if (!previewed.value || !confirm(t('为选中的 QSO 建立寄送记录？'))) return
  working.value = true; previewed.value = false; message.value = t('正在建立')
  try {
    const r = await api<BulkReport>('/cards-bulk.php', { method: 'POST', body: JSON.stringify(body(true)) })
    if (r.committed) { selected.value = new Map(); emit('created') } // clearing the selection resets the preview, so the report is set afterwards
    await nextTick(); report.value = r; message.value = ''
  } catch (error) { message.value = (error as Error).message }
  finally { working.value = false }
}
function clear() { selected.value = new Map(); invalidate() }
</script>

<template>
  <section v-show="shown" id="bulkBar" class="grid gap-4 rounded-xl border border-primary/30 bg-primary/5 p-4 shadow-sm md:sticky md:top-20 md:z-10 md:bg-card/95 md:backdrop-blur">
    <form id="bulkForm" class="grid gap-4" @submit.prevent="preview">
      <div class="flex items-center gap-3">
        <span class="grid size-8 place-items-center rounded-lg bg-primary/12 text-primary"><PackagePlus class="size-4" /></span>
        <strong id="bulkCount" class="flex-1 text-sm">{{ selected.size ? t('已选 {0} 条 QSO', [selected.size]) : t('批量建立结果') }}</strong>
        <Button id="bulkClear" variant="ghost" size="sm" @click="clear"><X />{{ t('取消选择') }}</Button>
      </div>
      <div class="grid gap-4 md:grid-cols-[minmax(0,15rem)_1fr_1fr]">
        <DateParts v-model="sentDate" id-prefix="bulkSent" required :label="t('寄出日期')" :labels="[t('寄出年份'), t('寄出月份'), t('寄出日期')]" />
        <Field :label="t('寄送地址（所有选中记录相同）')" for="bulkAddress"><Textarea id="bulkAddress" v-model="address" rows="2" maxlength="2000" required :placeholder="t('例：经卡片局（QSL Bureau）')" /></Field>
        <Field :label="t('户主回邮地址（选填）')" for="bulkReturnAddress"><Textarea id="bulkReturnAddress" v-model="returnAddress" rows="2" maxlength="2000" :placeholder="t('留空使用默认地址')" /></Field>
      </div>
      <div class="flex flex-wrap justify-end gap-2">
        <Button id="bulkPreview" type="submit" variant="outline" :disabled="working || !selected.size">{{ t('预览') }}</Button>
        <Button id="bulkCommit" :disabled="!previewed || working" @click="commit">{{ t('批量建立寄送记录') }}</Button>
      </div>
      <div id="bulkReport" role="status" aria-live="polite">
        <p v-if="message" class="text-sm text-muted-foreground">{{ message }}</p>
        <ReportView
          v-else-if="report"
          :summary="t('共 {0} 条：可建立 {1}，已有记录 {2}，无效 {3}', [report.parsed, report.new, report.duplicates, report.invalid]) + (report.committed ? t('（已建立）') : '')"
          :items="(report.created || []).map(c => `${c.call_sign} · ${c.record_no}`)"
          :problems="report.problems.map(p => t('第 {0} 条 {1}：{2}', [p.record, p.call || '-', t(p.reason)]))"
        />
      </div>
    </form>
  </section>
</template>
