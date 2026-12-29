<script setup lang="ts">
// Modal on the native <dialog> element (top layer, focus handling, Escape), styled like the other dialogs.
// Used where a page needs `dialog.open` semantics, e.g. the print window that must block Escape while printing.
import { onMounted, ref, watch } from 'vue'
import { X } from 'lucide-vue-next'
import { t } from '@/lib/i18n'

const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ id: string; title: string; description?: string; size?: 'md' | 'lg' | 'xl'; locked?: boolean; persistent?: boolean; closeId?: string; noClose?: boolean }>()
const emit = defineEmits<{ closed: [] }>()
const el = ref<HTMLDialogElement>()

function sync() {
  const dialog = el.value
  if (!dialog) return
  if (open.value && !dialog.open) dialog.showModal()
  else if (!open.value && dialog.open) dialog.close()
}
watch(open, sync)
onMounted(sync)
// the event comes a moment after close(): opened again meanwhile, it is about the time before
function onClose() { if (el.value?.open) return; if (open.value) open.value = false; emit('closed') }
function onCancel(event: Event) { if (props.locked) event.preventDefault() }
function onBackdrop(event: MouseEvent) { if (event.target === el.value && !props.locked && !props.persistent) open.value = false }
</script>

<template>
  <dialog
    :id="id" ref="el" :aria-labelledby="`${id}Title`"
    :class="[
      'm-auto max-h-[calc(100dvh-1.5rem-2*var(--safe-y))] w-[calc(100%-1.5rem-2*var(--safe-x))] overflow-hidden rounded-2xl border bg-background p-0 text-foreground shadow-2xl backdrop:bg-black/45 backdrop:backdrop-blur-[2px]',
      'open:flex open:flex-col',
      size === 'xl' ? 'max-w-5xl' : size === 'lg' ? 'max-w-3xl' : 'max-w-lg',
    ]"
    @close="onClose" @cancel="onCancel" @click="onBackdrop"
  >
    <header class="flex items-start gap-3 border-b px-5 py-4">
      <div class="min-w-0 flex-1">
        <h2 :id="`${id}Title`" class="truncate text-base font-semibold"><slot name="title">{{ title }}</slot></h2>
        <p v-if="description" class="mt-0.5 truncate text-sm text-muted-foreground">{{ description }}</p>
      </div>
      <slot name="actions" />
      <button
        v-if="!noClose" :id="closeId" type="button" :disabled="locked"
        class="-mr-1 rounded-md p-1.5 text-muted-foreground hover:bg-accent hover:text-foreground disabled:opacity-40"
        :aria-label="t('关闭')" :title="t('关闭')" @click="open = false"
      ><X class="size-5" /></button>
    </header>
    <div class="min-h-0 flex-1 overflow-y-auto px-5 py-5 outline-none"><slot /></div>
    <footer v-if="$slots.footer" class="flex flex-wrap items-center gap-2 border-t bg-card px-5 py-3"><slot name="footer" /></footer>
  </dialog>
</template>
