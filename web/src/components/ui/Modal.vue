<script setup lang="ts">
// Centered dialog (shadcn "Dialog") built on reka-ui.
import { DialogClose, DialogContent, DialogDescription, DialogOverlay, DialogPortal, DialogRoot, DialogTitle } from 'reka-ui'
import { X } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
const open = defineModel<boolean>('open', { default: false })
defineProps<{ title: string; description?: string }>()
</script>

<template>
  <DialogRoot v-model:open="open">
    <DialogPortal>
      <DialogOverlay class="fixed inset-0 z-50 bg-black/40 backdrop-blur-[2px]" />
      <DialogContent class="fixed top-1/2 left-1/2 z-50 flex max-h-[min(90dvh,calc(100dvh-1.5rem-2*var(--safe-y)))] w-[calc(100%-2rem-2*var(--safe-x))] max-w-lg -translate-x-1/2 -translate-y-1/2 flex-col rounded-xl border bg-background shadow-2xl outline-none">
        <header class="flex items-start gap-3 px-5 pt-5 pb-3">
          <div class="flex-1">
            <DialogTitle class="text-base font-semibold">{{ title }}</DialogTitle>
            <DialogDescription v-if="description" class="mt-1 text-sm text-muted-foreground">{{ description }}</DialogDescription>
          </div>
          <DialogClose class="-mr-1 rounded-md p-1.5 text-muted-foreground hover:bg-accent hover:text-foreground" :aria-label="t('关闭')" :title="t('关闭')">
            <X class="size-5" />
          </DialogClose>
        </header>
        <div class="overflow-y-auto px-5 pb-5"><slot /></div>
      </DialogContent>
    </DialogPortal>
  </DialogRoot>
</template>
