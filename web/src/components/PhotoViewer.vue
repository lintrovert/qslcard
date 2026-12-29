<script setup lang="ts">
// Full-size card photo viewer (native dialog): previous / next, counter, Escape or backdrop click closes.
// Opened from anywhere through `viewer.show(images, index)` — also from map popups, which are not Vue.
import { ref, watch } from 'vue'
import { ChevronLeft, ChevronRight, X } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { photo } from '@/lib/records'
import { viewer } from '@/lib/viewer'

// Where a full-size image comes from: the signed-in photo store by default (or the page itself: a blob: address), a public
// URL on the visitor gallery.
const props = withDefaults(defineProps<{ load?: (id: number | string) => Promise<string> | string }>(), { load: (id: number | string) => (String(id).startsWith('blob:') ? String(id) : photo(id, 'full')) })
const el = ref<HTMLDialogElement>()
const src = ref(''), error = ref('')
let turn = 0
watch(() => [viewer.open, viewer.index, viewer.images] as const, async ([open, index, images]) => {
  const dialog = el.value
  if (!dialog) return
  if (!open) { if (dialog.open) dialog.close(); return }
  if (!dialog.open) dialog.showModal()
  const mine = ++turn
  src.value = ''; error.value = ''
  try { const url = await props.load(images[index].id); if (mine === turn) src.value = url }
  catch (err) { if (mine === turn) error.value = (err as Error).message }
})
const step = (by: number) => { viewer.index = Math.min(viewer.images.length - 1, Math.max(0, viewer.index + by)) }
function onKey(event: KeyboardEvent) {
  if (event.key === 'ArrowLeft') step(-1)
  else if (event.key === 'ArrowRight') step(1)
}
const button = 'grid size-10 place-items-center rounded-full bg-white/12 text-white transition hover:bg-white/25 disabled:opacity-30'
</script>

<template>
  <dialog
    ref="el"
    class="photo-dialog m-auto h-dvh max-h-none w-dvw max-w-none bg-transparent p-0 backdrop:bg-black/85 open:flex open:flex-col"
    :aria-label="t('收到的 QSL 卡片')"
    @close="viewer.open = false" @click.self="viewer.open = false" @keydown="onKey"
  >
    <div class="flex items-center gap-3 bg-black/70 px-[calc(1rem+var(--safe-x))] pt-[calc(0.75rem+var(--safe-top))] pb-3 text-white backdrop-blur">
      <span role="status" class="flex-1 text-sm tabular-nums">{{ error || `${viewer.index + 1} / ${viewer.images.length}` }}</span>
      <button type="button" :class="button" :disabled="viewer.index === 0" :title="t('上一张')" :aria-label="t('上一张')" @click="step(-1)"><ChevronLeft class="size-5" /></button>
      <button type="button" :class="button" :disabled="viewer.index >= viewer.images.length - 1" :title="t('下一张')" :aria-label="t('下一张')" @click="step(1)"><ChevronRight class="size-5" /></button>
      <button type="button" :class="button" :title="t('关闭')" :aria-label="t('关闭')" @click="viewer.open = false"><X class="size-5" /></button>
    </div>
    <div class="grid min-h-0 flex-1 place-items-center px-[calc(1rem+var(--safe-x))] pb-[calc(1.5rem+var(--safe-bottom))]" @click.self="viewer.open = false">
      <img v-if="src" :src="src" class="photo-full max-h-full max-w-full rounded-lg object-contain shadow-2xl" :alt="t('收到的 QSL 卡片')">
      <div v-else-if="!error" class="size-10 animate-spin rounded-full border-4 border-white/20 border-t-white" />
    </div>
  </dialog>
</template>
