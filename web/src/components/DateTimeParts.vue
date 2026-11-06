<script setup lang="ts">
// Date and time entry that looks like one field: year / month / day  hour : minute segments. Digits only; each part
// moves on when full, so "202605010844" can be typed straight through (a shortcut, not a requirement); pasting
// "202605010844", "2026-05-01 08:44" or "2026-05-01T08:44" fills every part; Backspace / arrows step between parts;
// a calendar button picks the date. The model is "YYYY-MM-DD HH:mm" only when complete and real — or "YYYY-MM-DD"
// when `timeOptional` and no time is given — otherwise "".
import { ref, watch } from 'vue'
import { CalendarDays } from 'lucide-vue-next'
import { computed } from 'vue'
import { language, t as translate, untranslated } from '@/lib/i18n'

const model = defineModel<string>({ default: '' })
const incomplete = defineModel<boolean>('invalid', { default: false })   // something typed but not a valid value
const props = defineProps<{ idPrefix: string; required?: boolean; disabled?: boolean; timeOptional?: boolean; large?: boolean; chinese?: boolean }>()
const t = (source: string) => (props.chinese ? untranslated(source) : translate(source))
const limits = [4, 2, 2, 2, 2]
// placeholders: 年 月 日 时 分 on Chinese pages, YYYY MM DD HH mm otherwise
const placeholders = computed(() => (props.chinese || language.value === 'zh' ? ['年', '月', '日', '时', '分'] : ['YYYY', 'MM', 'DD', 'HH', 'mm']))
const names = ['Year', 'Month', 'Day', 'Hour', 'Minute']
const labels = ['年', '月', '日', '时', '分']
const parts = ref(['', '', '', '', ''])
const inputs = ref<HTMLInputElement[]>([])
const native = ref<HTMLInputElement>()
const invalid = ref(false)

function compose() {
  const [y, mo, d, h, mi] = parts.value.map(Number)
  const dateDone = parts.value.slice(0, 3).every((v, i) => v.length === limits[i])
  const timeDone = parts.value.slice(3).every(v => v.length === 2), timeEmpty = parts.value.slice(3).every(v => v === '')
  const day = new Date(0); day.setUTCFullYear(y, mo - 1, d)
  const dateOk = dateDone && y >= 1000 && day.getUTCFullYear() === y && day.getUTCMonth() === mo - 1 && day.getUTCDate() === d
  const timeOk = timeDone && h <= 23 && mi <= 59
  const date = parts.value.slice(0, 3).join('-')
  const value = dateOk && timeOk ? `${date} ${parts.value[3]}:${parts.value[4]}` : dateOk && timeEmpty && props.timeOptional ? date : ''
  invalid.value = parts.value.some(Boolean) && !value
  if (incomplete.value !== invalid.value) incomplete.value = invalid.value
  const last = inputs.value[4]
  last?.setCustomValidity(invalid.value ? t('请填写有效的通联日期和时间。') : '')
  return value
}
function sync() { model.value = compose() }
watch(model, value => {
  if (value === compose()) return
  const m = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?$/)
  parts.value = m ? [m[1], m[2], m[3], m[4] || '', m[5] || ''] : ['', '', '', '', '']
  queueMicrotask(compose)
}, { immediate: true })

function focus(index: number) { inputs.value[index]?.focus(); inputs.value[index]?.select() }
function onInput(index: number, event: Event) {
  const input = event.target as HTMLInputElement
  const digits = input.value.replace(/\D/g, '')
  if (digits.length > limits[index]) { fill(index, digits); return }   // typed on past the end: carry into the next parts
  parts.value[index] = input.value = digits
  sync()
  if ((event as InputEvent).inputType?.startsWith('insert') && digits.length === limits[index] && index < 4) focus(index + 1)
}
function onBlur(index: number) { if (index > 0 && parts.value[index].length === 1) parts.value[index] = parts.value[index].padStart(2, '0'); sync() }
function onKey(index: number, event: KeyboardEvent) {
  const input = event.target as HTMLInputElement
  const atStart = input.selectionStart === 0 && input.selectionEnd === 0
  const atEnd = input.selectionStart === input.value.length && input.selectionEnd === input.value.length
  if ((event.key === 'Backspace' || event.key === 'ArrowLeft') && atStart && index > 0) { event.preventDefault(); focus(index - 1) }
  else if (event.key === 'ArrowRight' && atEnd && index < 4) { event.preventDefault(); focus(index + 1) }
  else if (['-', '/', '.', ':', ' '].includes(event.key)) {
    // a separator ends the part; in an empty part (just moved here after a full one) it does nothing
    event.preventDefault()
    if (index < 4 && parts.value[index] !== '') { onBlur(index); focus(index + 1) }
  }
  else if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
    event.preventDefault()
    const max = [9999, 12, 31, 23, 59][index], min = [1000, 1, 1, 0, 0][index]
    let value = parts.value[index] === '' ? (index === 0 ? new Date().getUTCFullYear() : min) : Number(parts.value[index]) + (event.key === 'ArrowUp' ? 1 : -1)
    if (value > max) value = min
    if (value < min) value = max
    parts.value[index] = String(value).padStart(limits[index], '0'); sync()
  }
}
// digits from `start` on, spread over the parts
function fill(start: number, digits: string) {
  let rest = digits, end = start
  for (let i = start; i < 5 && rest; i++) { parts.value[i] = rest.slice(0, limits[i]); rest = rest.slice(limits[i]); end = i }
  for (const [i, el] of inputs.value.entries()) if (el) el.value = parts.value[i]
  sync(); focus(end < 4 && parts.value[end].length === limits[end] ? end + 1 : end)
}
function onPaste(index: number, event: ClipboardEvent) {
  event.preventDefault()
  const raw = event.clipboardData?.getData('text').trim() || ''
  const m = raw.match(/^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})(?:[ T](\d{1,2}):(\d{2}))?/)
  const digits = m ? m[1] + m[2].padStart(2, '0') + m[3].padStart(2, '0') + (m[4] ? m[4].padStart(2, '0') + m[5] : '') : raw.replace(/\s/g, '')
  if (!/^\d+$/.test(digits)) return
  fill(digits.length >= 8 ? 0 : index, digits)
}
function openPicker() {
  const input = native.value
  if (!input) return
  input.value = model.value.slice(0, 10) || ''
  try { input.showPicker() } catch { input.focus() }
}
function picked() {
  const value = native.value?.value
  if (!value) return
  const [y, m, d] = value.split('-'); parts.value.splice(0, 3, y, m, d); sync()
  focus(parts.value[3] ? 4 : 3)
}
defineExpose({ clear() { parts.value = ['', '', '', '', '']; sync() } })
const separator = ['', '/', '/', '', ':']
</script>

<template>
  <div
    :id="props.idPrefix" role="group" :data-value="model"
    :class="[
      // parts keep their size (never clipped); the box is as wide as its parts and no wider than its place
      'relative flex w-full max-w-full items-center overflow-hidden rounded-lg border bg-card pr-1.5 shadow-xs transition-[border-color,box-shadow] duration-150',
      large ? 'h-11' : 'h-10',
      'hover:border-primary/40 focus-within:border-primary focus-within:ring-4 focus-within:ring-primary/15',
      invalid ? 'border-destructive focus-within:ring-destructive/15' : 'border-input',
      disabled && 'pointer-events-none opacity-55',
    ]"
  >
    <button
      type="button" class="relative grid h-full w-8 shrink-0 place-items-center sm:w-10 rounded-l-lg text-muted-foreground hover:text-primary focus-visible:text-primary focus-visible:outline-none"
      :disabled="disabled" :aria-label="t('选择日期')" :title="t('选择日期')" @click="openPicker"
    >
      <CalendarDays class="size-4" />
      <input ref="native" type="date" tabindex="-1" aria-hidden="true" class="pointer-events-none absolute inset-0 opacity-0" @change="picked">
    </button>
    <template v-for="(_, index) in parts" :key="index">
      <span v-if="index === 3" class="w-1.5 shrink-0 sm:w-2.5" aria-hidden="true" />
      <span v-else-if="separator[index]" class="shrink-0 text-muted-foreground/60 select-none sm:px-0.5" aria-hidden="true">{{ separator[index] }}</span>
      <input
        :id="`${props.idPrefix}${names[index]}`"
        ref="inputs"
        :value="parts[index]"
        :aria-label="t(labels[index])"
        :placeholder="placeholders[index]"
        type="text" inputmode="numeric" autocomplete="off" enterkeyhint="next"
        :pattern="`[0-9]{${limits[index]}}`" :required="required && (index < 3 || !timeOptional)" :disabled="disabled"
        :class="['h-7 shrink-0 rounded-md bg-transparent px-0 text-center tabular-nums outline-none placeholder:text-muted-foreground/50 focus:bg-accent focus:text-accent-foreground', large ? 'text-base' : 'text-sm', index ? 'w-7 sm:w-8' : 'w-10 sm:w-12']"
        @focus="($event.target as HTMLInputElement).select()"
        @input="onInput(index, $event)"
        @blur="onBlur(index)"
        @keydown="onKey(index, $event)"
        @paste="onPaste(index, $event)"
      >
    </template>
    <span class="flex-1" />
  </div>
</template>
