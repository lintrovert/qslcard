<script setup lang="ts">
// Date entry that looks like one field: year / month / day segments typed with the keyboard (digits only,
// auto-advance, Backspace steps back, paste "2026-03-01"), a calendar button for the system date picker and a
// "today" shortcut. The model is "YYYY-MM-DD" only when the date is complete and real, otherwise "".
import { computed, ref, watch } from 'vue'
import { CalendarDays } from 'lucide-vue-next'
import { language, t } from '@/lib/i18n'
import { today } from '@/lib/records'

const model = defineModel<string>({ default: '' })
const incomplete = defineModel<boolean>('invalid', { default: false }) // something typed but not a full valid date
const props = defineProps<{ idPrefix: string; label: string; labels: [string, string, string]; required?: boolean; disabled?: boolean }>()
const limits = [4, 2, 2]
// 年 月 日 on Chinese pages, YYYY MM DD otherwise
const placeholders = computed(() => (language.value === 'zh' ? ['年', '月', '日'] : ['YYYY', 'MM', 'DD']))
const names = ['Year', 'Month', 'Day']
const parts = ref(['', '', ''])
const inputs = ref<HTMLInputElement[]>([])
const native = ref<HTMLInputElement>()
const invalid = ref(false)

function compose() {
  const [y, m, d] = parts.value.map(Number)
  const complete = parts.value.every((value, i) => value.length === limits[i])
  const date = new Date(0); date.setFullYear(y, m - 1, d); date.setHours(0, 0, 0, 0)
  const valid = complete && y >= 1000 && date.getFullYear() === y && date.getMonth() === m - 1 && date.getDate() === d
  invalid.value = parts.value.some(Boolean) && !valid
  if (incomplete.value !== invalid.value) incomplete.value = invalid.value
  inputs.value[2]?.setCustomValidity(invalid.value ? t('请填写完整、有效的四位年和两位月日。') : '')
  return valid ? parts.value.join('-') : ''
}
function sync() { model.value = compose() }
watch(model, value => {
  if (value === compose()) return
  parts.value = value ? value.slice(0, 10).split('-').concat('', '').slice(0, 3) : ['', '', '']
  queueMicrotask(compose)
}, { immediate: true })

function focus(index: number) { inputs.value[index]?.focus(); inputs.value[index]?.select() }
function onInput(index: number, event: Event) {
  const input = event.target as HTMLInputElement
  parts.value[index] = input.value = input.value.replace(/\D/g, '').slice(0, limits[index])
  sync()
  if ((event as InputEvent).inputType?.startsWith('insert') && input.value.length === limits[index] && index < 2) focus(index + 1)
}
function onBlur(index: number) { if (index > 0 && parts.value[index].length === 1) parts.value[index] = parts.value[index].padStart(2, '0'); sync() }
function onKey(index: number, event: KeyboardEvent) {
  const input = event.target as HTMLInputElement
  const atStart = input.selectionStart === 0 && input.selectionEnd === 0
  const atEnd = input.selectionStart === input.value.length && input.selectionEnd === input.value.length
  if (event.key === 'Backspace' && atStart && index > 0) { event.preventDefault(); focus(index - 1) }
  else if (event.key === 'ArrowLeft' && atStart && index > 0) { event.preventDefault(); focus(index - 1) }
  else if (event.key === 'ArrowRight' && atEnd && index < 2) { event.preventDefault(); focus(index + 1) }
  else if (['-', '/', '.'].includes(event.key) && index < 2) { event.preventDefault(); onBlur(index); focus(index + 1) }
  else if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
    // step the segment, like a native date field
    event.preventDefault()
    const max = [9999, 12, 31][index], min = [1000, 1, 1][index]
    let value = Number(parts.value[index]) || (index === 0 ? new Date().getFullYear() : 0)
    value += event.key === 'ArrowUp' ? 1 : -1
    if (value > max) value = min
    if (value < min) value = max
    parts.value[index] = String(value).padStart(limits[index], '0'); sync()
  }
}
function onBeforeInput(event: InputEvent) { if (event.data && /[^0-9]/.test(event.data)) event.preventDefault() }
function onPaste(index: number, event: ClipboardEvent) {
  event.preventDefault()
  const raw = event.clipboardData?.getData('text').trim() || ''
  const digits = /^\d{4}[-/.]\d{1,2}[-/.]\d{1,2}$/.test(raw) ? raw.split(/[-/.]/).map((v, i) => v.padStart(limits[i], '0')).join('') : raw
  if (!/^\d+$/.test(digits)) return
  let rest = digits, end = digits.length === 8 ? 0 : index
  for (let i = end; i < 3 && rest; i++) { parts.value[i] = rest.slice(0, limits[i]); rest = rest.slice(limits[i]); end = i }
  sync(); focus(end < 2 && parts.value[end].length === limits[end] ? end + 1 : end)
}
function openPicker() {
  const input = native.value
  if (!input) return
  input.value = model.value || today()
  try { input.showPicker() } catch { input.focus() }
}
function picked() { if (native.value?.value) model.value = native.value.value }
const setToday = () => { model.value = today() }
// clears half-typed segments too (setting the model to "" alone keeps them when the model is already "")
defineExpose({ clear() { parts.value = ['', '', '']; sync() } })
</script>

<template>
  <div class="grid content-start gap-2">
    <span :id="`${props.idPrefix}DateLabel`" class="text-[13px] leading-none font-medium text-foreground/85">{{ label }}</span>
    <div
      :id="`${props.idPrefix}DateParts`" role="group" :aria-labelledby="`${props.idPrefix}DateLabel`" :data-value="model"
      :class="[
        'relative flex h-10 items-center rounded-lg border bg-card pr-1 shadow-xs transition-[border-color,box-shadow] duration-150',
        'hover:border-primary/40 focus-within:border-primary focus-within:ring-4 focus-within:ring-primary/15',
        invalid ? 'border-destructive focus-within:ring-destructive/15' : 'border-input',
        disabled && 'pointer-events-none opacity-55',
      ]"
    >
      <button
        type="button" class="relative grid h-full w-10 shrink-0 place-items-center rounded-l-lg text-muted-foreground hover:text-primary focus-visible:text-primary focus-visible:outline-none"
        :disabled="disabled" :aria-label="t('选择日期')" :title="t('选择日期')" @click="openPicker"
      >
        <CalendarDays class="size-4" />
        <input ref="native" type="date" tabindex="-1" aria-hidden="true" class="pointer-events-none absolute inset-0 opacity-0" @change="picked">
      </button>
      <template v-for="(_, index) in parts" :key="index">
        <span v-if="index" class="px-0.5 text-muted-foreground/60 select-none" aria-hidden="true">/</span>
        <input
          :id="`${props.idPrefix}${names[index]}`"
          ref="inputs"
          :value="parts[index]"
          :aria-label="labels[index]"
          :placeholder="placeholders[index]"
          type="text" inputmode="numeric" autocomplete="off" enterkeyhint="next"
          :maxlength="limits[index]" :pattern="`[0-9]{${limits[index]}}`" :required="required" :disabled="disabled"
          :class="['h-7 rounded-md bg-transparent text-center text-sm tabular-nums outline-none placeholder:text-muted-foreground/50 focus:bg-accent focus:text-accent-foreground', index ? 'w-9' : 'w-14']"
          @focus="($event.target as HTMLInputElement).select()"
          @beforeinput="onBeforeInput($event as InputEvent)"
          @input="onInput(index, $event)"
          @blur="onBlur(index)"
          @keydown="onKey(index, $event)"
          @paste="onPaste(index, $event)"
        >
      </template>
      <span class="flex-1" />
      <button
        :id="`${props.idPrefix}Today`" type="button" :disabled="disabled"
        class="h-7 rounded-md px-2.5 text-xs font-medium text-primary hover:bg-primary/10 focus-visible:ring-2 focus-visible:ring-primary/30 focus-visible:outline-none"
        @click="setToday"
      >{{ t('今天') }}</button>
    </div>
  </div>
</template>
