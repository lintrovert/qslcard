<script setup lang="ts">
// The tab bar of 用户设置 and 系统设置. Every tab and its name is always visible, never cut off or scrolled away: Chinese
// names fit in one row (below their icons on tablets), or in four columns on phones; the longer names of the other languages stand below
// their icon and go on to a second row where one is too narrow. Arrow keys move between tabs.
import { computed } from 'vue'
import { language, t } from '@/lib/i18n'

export interface SettingsTab { id: string; label: string; icon: unknown; panel?: string }   // panel: the section it controls (default: its id)
const props = defineProps<{ tabs: readonly SettingsTab[]; active: string; label: string }>()
const emit = defineEmits<{ select: [string] }>()

const short = computed(() => language.value === 'zh')
function onKey(event: KeyboardEvent) {
  const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0
  if (!step) return
  event.preventDefault()
  const index = props.tabs.findIndex(tab => tab.id === props.active), next = props.tabs[(index + step + props.tabs.length) % props.tabs.length]!
  emit('select', next.id); document.getElementById(next.id + '-button')?.focus()
}
</script>

<template>
  <div class="@container mx-auto w-full max-w-4xl">
    <div role="tablist" :aria-label="label" :class="['gap-1 rounded-xl border bg-card p-1 shadow-xs', short ? 'grid grid-cols-4 @2xl:flex' : 'flex flex-wrap']" @keydown="onKey">
      <button
        v-for="tab in tabs" :id="tab.id + '-button'" :key="tab.id" type="button" role="tab" :aria-selected="active === tab.id" :aria-controls="tab.panel || tab.id" :tabindex="active === tab.id ? 0 : -1"
        :class="['flex flex-col items-center justify-center gap-1 rounded-lg px-1 py-2 text-center text-xs leading-tight font-medium text-muted-foreground transition-colors hover:text-foreground aria-selected:bg-primary aria-selected:text-primary-foreground aria-selected:shadow-sm', short ? '@2xl:flex-1 @4xl:flex-auto @4xl:flex-row @4xl:gap-2 @4xl:px-3 @4xl:text-sm @4xl:whitespace-nowrap' : 'flex-[1_1_5rem]']"
        @click="emit('select', tab.id)"
      >
        <component :is="tab.icon" class="size-4 shrink-0" aria-hidden="true" /><span>{{ t(tab.label) }}</span>
      </button>
    </div>
  </div>
</template>
