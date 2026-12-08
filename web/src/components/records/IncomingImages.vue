<script setup lang="ts">
// Photos of the card received from the other station: saved thumbnails (open full size, delete) and files picked
// for upload with the next save.
import { onMounted, ref } from 'vue'
import { ChevronLeft, ChevronRight, ImagePlus, Trash2 } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { photo } from '@/lib/records'
import Button from '@/components/ui/Button.vue'
import Modal from '@/components/ui/Modal.vue'

const pending = defineModel<File[]>({ required: true })
// idPrefix keeps element ids unique when two of these are on one page (the record editor and a dialog)
const props = withDefaults(defineProps<{ cardId: number | null; disabled?: boolean; idPrefix?: string }>(), { idPrefix: 'incoming' })
const images = ref<{ id: number; url?: string }[]>([])
const message = ref('')
const viewer = ref({ open: false, index: 0, url: '', error: '' })
const picker = ref<HTMLInputElement>()

async function load() {
  images.value = []
  if (!props.cardId) return
  try {
    images.value = (await api<{ id: number }[]>(`/card-images.php?card_id=${props.cardId}`)).map(item => ({ id: item.id }))
    for (const item of images.value) photo(item.id, 'thumb').then(url => { item.url = url }).catch(error => { message.value = error.message })
  } catch (error) { message.value = (error as Error).message }
}
onMounted(load)

function pick(event: Event) {
  const input = event.target as HTMLInputElement
  const files = [...(input.files || [])]
  if (files.length > 6) { input.value = ''; pending.value = []; toast.error(t('每条记录最多 6 张图片。')); return }
  pending.value = files
}
async function remove(id: number) {
  if (props.disabled || !confirm(t('删除这张卡片图片？'))) return
  try { await api(`/card-images.php?id=${id}`, { method: 'DELETE' }); await load() }
  catch (error) { message.value = (error as Error).message }
}
let turn = 0
async function view(index: number) {
  const mine = ++turn
  viewer.value = { open: true, index, url: '', error: '' }
  try { const url = await photo(images.value[index].id, 'full'); if (mine === turn) viewer.value.url = url }
  catch (error) { if (mine === turn) viewer.value.error = (error as Error).message }
}
defineExpose({ reset: () => { pending.value = []; if (picker.value) picker.value.value = '' } })
</script>

<template>
  <div class="grid gap-2">
    <span class="text-sm font-medium">{{ t('卡片图片（最多 6 张，单张 ≤8MB）') }}</span>
    <div :id="`${props.idPrefix}ImageList`" class="flex flex-wrap gap-2">
      <div v-for="(item, index) in images" :key="item.id" class="group relative">
        <button type="button" class="block size-20 overflow-hidden rounded-md border bg-muted" :title="t('查看卡片')" @click="view(index)">
          <img v-if="item.url" :src="item.url" :alt="t('卡片 {0}', [index + 1])" class="size-full object-cover">
        </button>
        <button type="button" class="absolute -top-1.5 -right-1.5 grid size-6 place-items-center rounded-full border bg-background text-destructive shadow-sm" :disabled="disabled" :aria-label="t('删除图片')" :title="t('删除图片')" @click="remove(item.id)">
          <Trash2 class="size-3.5" />
        </button>
      </div>
      <label class="grid size-20 cursor-pointer place-items-center rounded-md border border-dashed text-muted-foreground hover:border-primary hover:text-primary has-[:disabled]:cursor-not-allowed" :title="t('选择图片')">
        <ImagePlus class="size-5" />
        <input :id="`${props.idPrefix}Images`" ref="picker" type="file" accept="image/jpeg,image/png,image/webp" multiple class="sr-only" :disabled="disabled" :aria-label="t('卡片图片（最多 6 张，单张 ≤8MB）')" @change="pick">
      </label>
    </div>
    <p :id="`${props.idPrefix}ImageStatus`" class="text-xs text-muted-foreground" role="status">
      {{ pending.length ? t('待保存：{0}', [pending.map(file => file.name).join('、')]) : message }}
    </p>
    <Modal v-model:open="viewer.open" :title="t('收到的 QSL 卡片')" :description="`${viewer.index + 1} / ${images.length}`">
      <div class="grid gap-3">
        <div class="grid min-h-48 place-items-center rounded-md bg-muted">
          <img v-if="viewer.url" :src="viewer.url" :alt="t('收到的 QSL 卡片')" class="max-h-[65dvh] w-full object-contain">
          <p v-else-if="viewer.error" class="text-sm text-destructive">{{ viewer.error }}</p>
        </div>
        <div class="flex justify-between">
          <Button variant="outline" size="sm" :disabled="viewer.index === 0" :aria-label="t('上一张')" @click="view(viewer.index - 1)"><ChevronLeft />{{ t('上一张') }}</Button>
          <Button variant="outline" size="sm" :disabled="viewer.index >= images.length - 1" :aria-label="t('下一张')" @click="view(viewer.index + 1)">{{ t('下一张') }}<ChevronRight /></Button>
        </div>
      </div>
    </Modal>
  </div>
</template>
