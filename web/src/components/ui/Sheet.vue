<script setup lang="ts">
// Side panel (shadcn "Sheet") built on reka-ui Dialog: focus trap, Escape and outside click close it.
import { DialogClose, DialogContent, DialogDescription, DialogOverlay, DialogPortal, DialogRoot, DialogTitle } from 'reka-ui'
import { X } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
const open = defineModel<boolean>('open', { default: false })
defineProps<{ title: string; description?: string; wide?: boolean }>()
</script>

<template>
  <DialogRoot v-model:open="open">
    <DialogPortal>
      <DialogOverlay class="fixed inset-0 z-50 bg-black/40 backdrop-blur-[2px]" />
      <DialogContent
        :class="['fixed inset-y-0 right-0 z-50 flex h-dvh w-full flex-col border-l bg-background pr-(--safe-right) shadow-2xl outline-none', wide ? 'sm:max-w-2xl' : 'sm:max-w-xl']"
      >
        <header class="flex items-start gap-3 border-b px-5 pt-[calc(1rem+var(--safe-top))] pb-4">
          <div class="min-w-0 flex-1">
            <DialogTitle class="text-base font-semibold">{{ title }}</DialogTitle>
            <DialogDescription v-if="description" class="mt-0.5 truncate text-sm text-muted-foreground">{{ description }}</DialogDescription>
          </div>
          <slot name="actions" />
          <DialogClose class="-mr-1 rounded-md p-1.5 text-muted-foreground hover:bg-accent hover:text-foreground" :aria-label="t('关闭')" :title="t('关闭')">
            <X class="size-5" />
          </DialogClose>
        </header>
        <div :class="['flex-1 overflow-y-auto px-5 pt-5', $slots.footer ? 'pb-5' : 'pb-[calc(1.25rem+var(--safe-bottom))]']"><slot /></div>
        <footer v-if="$slots.footer" class="flex items-center gap-2 border-t bg-card px-5 pt-3 pb-[calc(0.75rem+var(--safe-bottom))]"><slot name="footer" /></footer>
      </DialogContent>
    </DialogPortal>
  </DialogRoot>
</template>
