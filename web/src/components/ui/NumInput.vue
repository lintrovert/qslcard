<script setup lang="ts">
// Number field bound to a number model. Keeps what is being typed ("14." / "") instead of reformatting it, and
// reports an empty or unfinished value as NaN so the caller's validation catches it.
import { ref, watch } from 'vue'
import { cn } from '@/lib/utils'
import { control } from './control'
defineOptions({ inheritAttrs: false })
const props = defineProps<{ modelValue: number; class?: string }>()
const emit = defineEmits<{ 'update:modelValue': [number] }>()
const format = (value: number) => (Number.isFinite(value) ? String(value) : '')
const text = ref(format(props.modelValue))
const parse = (value: string) => (value.trim() === '' ? NaN : Number(value))
watch(() => props.modelValue, value => {
  const current = parse(text.value)
  if (current !== value && !(Number.isNaN(current) && Number.isNaN(value))) text.value = format(value)
})
function onInput(event: Event) { text.value = (event.target as HTMLInputElement).value; emit('update:modelValue', parse(text.value)) }
</script>

<template>
  <input v-bind="$attrs" :value="text" type="number" step=".1" inputmode="decimal" :class="cn(control, 'h-10 px-3', props.class)" @input="onInput">
</template>
