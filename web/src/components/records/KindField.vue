<script setup lang="ts">
// Chooses what a record mails: QSO card, Eyeball card or item.
import { t } from '@/lib/i18n'
import { kindNames, kindTags, type Kind } from '@/lib/kinds'
const kind = defineModel<Kind>({ required: true })
defineProps<{ idPrefix: string; disabled?: boolean; kinds?: Kind[] }>()
const hints: Record<Kind, string> = { qso: '', eyeball: 'Eyeball 卡不关联 QSO，标记为 EB。', item: '物品标记为 ITEM，不在“收到的 QSL”中显示，也不自动发送寄卡邮件。' }
</script>

<template>
  <fieldset class="grid gap-2" :disabled="disabled">
    <legend class="mb-2 text-[13px] leading-none font-medium text-foreground/85">{{ t('类型') }}</legend>
    <div class="flex flex-wrap gap-2">
      <label
        v-for="value in kinds || (['qso', 'eyeball', 'item'] as Kind[])" :key="value"
        class="flex cursor-pointer items-center gap-2 rounded-lg border bg-card px-3 py-2 text-sm has-checked:border-primary has-checked:bg-primary/6 has-disabled:cursor-default has-disabled:opacity-70"
      >
        <input :id="`${idPrefix}Kind_${value}`" v-model="kind" type="radio" :name="`${idPrefix}Kind`" :value="value" class="accent-primary">{{ t(kindNames[value]) }}
        <span v-if="kindTags[value]" class="text-[11px] font-semibold text-muted-foreground" aria-hidden="true">{{ kindTags[value] }}</span>
      </label>
    </div>
    <p v-if="hints[kind]" class="text-xs leading-relaxed text-muted-foreground">{{ t(hints[kind]) }}</p>
  </fieldset>
</template>
