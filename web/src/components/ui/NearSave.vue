<script setup lang="ts">
// 保存 right beside a changed item: appears once `dirty`, saves only that item (Enter in the field does the same) and
// goes again when it is saved. `save` throws when it failed and returns false when nothing was saved and the form says
// why itself. The control goes in the slot; `inline` puts the button next to a switch or tick with its text, `before`
// in front of it, for a switch at the end of a row that should not move. zh: for blocks kept in Chinese.
import { computed, nextTick, ref } from 'vue'
import { toast } from 'vue-sonner'
import { errorSource } from '@/lib/api'
import { valid } from '@/lib/edits'
import { t } from '@/lib/i18n'
import { cn } from '@/lib/utils'
import Button from './Button.vue'

const props = defineProps<{ dirty?: boolean; save: () => unknown; label?: string; inline?: boolean; before?: boolean; zh?: boolean; class?: string }>()
const root = ref<HTMLElement>(), busy = ref(false)
const say = (text: string, values: string[] = []) => (props.zh ? text.replace('{0}', values[0] ?? '') : t(text, values))
const name = computed(() => (props.label ? say('保存：{0}', [props.label]) : undefined))

async function go(event?: MouseEvent) {
  if (!props.dirty || busy.value || !valid(root.value)) return
  // a form is switched off while it saves: the field being typed in, or the one of a button pressed by key, gets the focus back
  const active = document.activeElement as HTMLElement | null
  const back = event ? (event.detail === 0 ? root.value?.querySelector<HTMLElement>('input, select, textarea, [role=switch]') : null) : active
  busy.value = true
  try { if ((await props.save()) !== false) toast.success(say('已保存')) }
  catch (error) { toast.error(props.zh ? errorSource(error) : (error as Error).message, { duration: 8000 }) }
  finally {
    busy.value = false
    await nextTick()
    if (back && (!document.activeElement || document.activeElement === document.body)) back.focus({ preventScroll: true })
  }
}
function onEnter(event: KeyboardEvent) {
  const field = event.target as HTMLInputElement
  if (!props.dirty || event.isComposing || field.tagName !== 'INPUT' || ['checkbox', 'radio', 'file'].includes(field.type)) return
  event.preventDefault(); void go()
}
</script>

<template>
  <div ref="root" :class="cn('flex min-w-0 gap-2', inline ? 'items-center gap-x-3' : 'flex-wrap items-end', props.class)" @keydown.enter="onEnter">
    <div :class="['min-w-0', !inline && 'flex-[1_1_7rem]']"><slot /></div>
    <Button v-if="dirty || busy" size="sm" :class="cn('near-save', !inline && 'h-10 rounded-lg', before && 'order-first')" :aria-label="name" :disabled="busy" @click="go">{{ say(busy ? '正在保存' : '保存') }}</Button>
  </div>
</template>
