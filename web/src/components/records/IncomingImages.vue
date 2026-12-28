<script setup lang="ts">
// Photos of the card received from the other station: saved thumbnails (open full size, edit, delete) and photos picked
// for upload with the next save. A card found in a photo is cut out and straightened at once; both kinds can be edited.
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ChevronLeft, ChevronRight, Crop, ImagePlus, Trash2 } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { pickPhoto, type Picked } from '@/lib/card-crop'
import { photo, photoFile, readyImages, replacePhoto } from '@/lib/records'
import Button from '@/components/ui/Button.vue'
import Modal from '@/components/ui/Modal.vue'
import ImageEditor from './ImageEditor.vue'

const pending = defineModel<File[]>({ required: true })
// idPrefix keeps element ids unique when two of these are on one page (the record editor and a dialog)
const props = withDefaults(defineProps<{ cardId: number | null; disabled?: boolean; idPrefix?: string }>(), { idPrefix: 'incoming' })
const images = ref<{ id: number; url?: string }[]>([])
const message = ref('')
const viewer = ref({ open: false, index: 0, url: '', error: '' })
const picker = ref<HTMLInputElement>(), editor = ref<InstanceType<typeof ImageEditor>>()
const picked = ref<Picked[]>([]), reading = ref(false)   // the photos behind `pending`, which holds the results to upload
const release = () => { picked.value.forEach(p => URL.revokeObjectURL(p.url)); picked.value = [] }
const result = (p: Picked) => { const file = new File([p.blob], p.file.name, { type: p.blob.type }); readyImages.add(file); return file }
watch(pending, files => { if (!files.length) release() })
onBeforeUnmount(release)

async function load() {
  images.value = []
  if (!props.cardId) return
  try {
    images.value = (await api<{ id: number }[]>(`/card-images.php?card_id=${props.cardId}`)).map(item => ({ id: item.id }))
    for (const item of images.value) photo(item.id, 'thumb').then(url => { item.url = url }).catch(error => { message.value = error.message })
  } catch (error) { message.value = (error as Error).message }
}
onMounted(load)

let work: Promise<void> = Promise.resolve()
function pick(event: Event) {
  const input = event.target as HTMLInputElement
  const files = [...(input.files || [])]
  if (files.length > 6) { input.value = ''; pending.value = []; toast.error(t('每条记录最多 6 张图片。')); return }
  release(); pending.value = files; if (files.length) work = prepare(files, input)
}
async function prepare(files: File[], input: HTMLInputElement) {
  reading.value = true
  try { for (const file of files) picked.value.push(await pickPhoto(file, true)); pending.value = picked.value.map(result) }
  catch (error) { input.value = ''; release(); pending.value = []; toast.error((error as Error).message) }
  finally { reading.value = false }
}
function editPicked(index: number) {
  const item = picked.value[index]
  editor.value?.show(item.file, { edit: item.edit, apply: (blob, edit) => { URL.revokeObjectURL(item.url); Object.assign(item, { blob, edit, url: URL.createObjectURL(blob) }); pending.value = picked.value.map(result) } })
}
async function edit(item: { id: number; url?: string }) {
  if (props.disabled) return
  try {
    const file = await photoFile(item.id)
    editor.value?.show(file, { stored: true, find: true, apply: async blob => { await replacePhoto(item.id, blob); item.url = await photo(item.id, 'thumb') } })
  } catch (error) { message.value = (error as Error).message }
}
async function remove(id: number) {
  if (props.disabled || !confirm(t('删除此卡片图片？'))) return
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
const editButton = 'absolute -right-1.5 -bottom-1.5 grid size-6 place-items-center rounded-full border bg-background text-foreground shadow-sm'
// a form saved right after choosing a photo waits until the photo is prepared
defineExpose({ ready: () => work, reset: () => { pending.value = []; if (picker.value) picker.value.value = '' } })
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
        <button type="button" :class="editButton" :disabled="disabled" :aria-label="t('编辑图片')" :title="t('编辑图片')" @click="edit(item)"><Crop class="size-3.5" /></button>
      </div>
      <div v-for="(item, index) in picked" :key="item.url" class="relative">
        <img :src="item.url" :alt="item.file.name" class="size-20 rounded-md border border-dashed border-primary/50 bg-muted object-cover">
        <button type="button" :class="editButton" :disabled="disabled" :aria-label="t('编辑图片')" :title="t('编辑图片')" @click="editPicked(index)"><Crop class="size-3.5" /></button>
      </div>
      <label class="grid size-20 cursor-pointer place-items-center rounded-md border border-dashed text-muted-foreground hover:border-primary hover:text-primary has-[:disabled]:cursor-not-allowed" :title="t('选择图片')">
        <ImagePlus class="size-5" />
        <input :id="`${props.idPrefix}Images`" ref="picker" type="file" accept="image/jpeg,image/png,image/webp" multiple class="sr-only" :disabled="disabled || reading" :aria-label="t('卡片图片（最多 6 张，单张 ≤8MB）')" @change="pick">
      </label>
    </div>
    <p :id="`${props.idPrefix}ImageStatus`" class="text-xs text-muted-foreground" role="status">
      {{ pending.length ? t('待保存：{0}', [pending.map(file => file.name).join('、')]) : message }}
    </p>
    <ImageEditor ref="editor" />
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
