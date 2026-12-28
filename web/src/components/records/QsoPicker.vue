<script setup lang="ts">
// A new record for a QSO card: the call sign's QSOs in the log, to link one of them (optional). A QSO that already has a
// shipping record or a request is listed but cannot be taken again.
import { computed, ref, watch } from 'vue'
import { ListChecks } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import type { QsoPrefill } from '@/lib/records'
import Button from '@/components/ui/Button.vue'

interface Row extends QsoPrefill { band?: string; mode?: string; submode?: string; card_id?: number | null; plan_id?: number | null }
const chosen = defineModel<QsoPrefill | null>({ required: true })
const props = defineProps<{ call: string; disabled?: boolean }>()
const rows = ref<Row[] | null>(null), busy = ref(false), error = ref('')
const call = computed(() => props.call.trim().toUpperCase())
watch(call, () => { rows.value = null; error.value = ''; chosen.value = null })
async function load() {
  const wanted = call.value
  busy.value = true; error.value = ''
  try {
    const data = await api<{ rows: Row[] }>('/logbook.php?resource=qso&callsign=' + encodeURIComponent(wanted), { cache: 'no-store' })
    if (wanted === call.value) rows.value = data.rows.filter(row => row.call.toUpperCase() === wanted)
  } catch (failure) { error.value = (failure as Error).message }
  finally { busy.value = false }
}
const taken = (row: Row) => !!(row.card_id || row.plan_id)
</script>

<template>
  <div id="recordQsoPicker" class="grid gap-2">
    <div class="flex flex-wrap items-center gap-3">
      <Button id="recordQsoLoad" type="button" variant="outline" size="sm" :disabled="disabled || busy || call.length < 3" @click="load"><ListChecks />{{ t('从日志选择 QSO') }}</Button>
      <span class="text-xs text-muted-foreground">{{ t('选填。关联后，确认寄出时在日志中标记已寄卡。') }}</span>
    </div>
    <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
    <p v-else-if="rows && !rows.length" class="text-sm text-muted-foreground">{{ t('日志中没有该呼号的 QSO。') }}</p>
    <ul v-else-if="rows" class="max-h-56 divide-y overflow-y-auto rounded-lg border">
      <li><label class="flex cursor-pointer items-center gap-2.5 px-3 py-2 text-sm has-checked:bg-primary/6"><input v-model="chosen" type="radio" name="recordQso" :value="null" class="accent-primary" :disabled="disabled">{{ t('不关联') }}</label></li>
      <li v-for="row in rows" :key="row.id">
        <label class="flex cursor-pointer items-center gap-2.5 px-3 py-2 text-sm has-checked:bg-primary/6 has-disabled:cursor-default has-disabled:opacity-60">
          <input v-model="chosen" type="radio" name="recordQso" :value="row" class="accent-primary" :disabled="disabled || taken(row)">
          <span class="tabular-nums">{{ row.qso_date }}</span><span>{{ row.band }} · {{ row.submode || row.mode }}</span>
          <span v-if="taken(row)" class="ml-auto text-xs text-muted-foreground">{{ t('已有寄送记录') }}</span>
        </label>
      </li>
    </ul>
  </div>
</template>
