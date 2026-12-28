<script setup lang="ts">
// Cuts and turns one picture: the four corners and the four sides of the cut can be dragged or moved with the arrow keys,
// so a card photographed at an angle comes out straight. Opened with show(); the result goes to the caller's apply().
import { computed, nextTick, ref, shallowRef } from 'vue'
import { Crop, Maximize, RotateCcw, RotateCw } from 'lucide-vue-next'
import { applyEdit, findCard, isWhole, untouched, WHOLE, type Edit } from '@/lib/card-crop'
import type { Point } from '@/lib/card-outline'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'

interface Options {
  edit?: Edit | null                                          // what was done to it before
  find?: boolean                                              // look for the card at once
  stored?: boolean                                            // the result replaces a stored picture
  apply: (blob: Blob, edit: Edit) => Promise<void> | void
}
const open = ref(false), busy = ref(false), error = ref(''), note = ref('')
const file = shallowRef<Blob | null>(null), options = shallowRef<Options | null>(null)
const corners = ref<Point[]>(WHOLE), turns = ref(0), before = ref('')
const canvas = ref<HTMLCanvasElement>(), stage = ref<HTMLElement>(), size = ref([3, 2])
let bitmap: ImageBitmap | null = null

const edit = computed<Edit>(() => ({ corners: corners.value, turns: turns.value }))
const same = computed(() => (options.value?.stored ? isWhole(edit.value) && !turns.value : JSON.stringify(edit.value) === before.value))
// the photo is shown turned; the corners are kept as in the photo as taken
const seen = ([x, y]: Point): Point => turns.value === 1 ? [1 - y, x] : turns.value === 2 ? [1 - x, 1 - y] : turns.value === 3 ? [y, 1 - x] : [x, y]
const taken = ([x, y]: Point): Point => turns.value === 1 ? [y, 1 - x] : turns.value === 2 ? [1 - x, 1 - y] : turns.value === 3 ? [1 - y, x] : [x, y]
const shown = computed(() => corners.value.map(seen))
const outline = computed(() => shown.value.map(([x, y]) => `${(x * 100).toFixed(3)},${(y * 100).toFixed(3)}`))
const shade = computed(() => `M0 0H100V100H0Z M${outline.value.join('L')}Z`)
// corner i of the photo is seen at place (i + turns) of 4, sides likewise
const cornerNames = ['左上角', '右上角', '右下角', '左下角'], sideNames = ['上边', '右边', '下边', '左边']
const handles = computed(() => [
  ...shown.value.map((at, i) => ({ key: `corner${i}`, at, moves: [i], name: cornerNames[(i + turns.value) % 4], side: -1 })),
  ...shown.value.map((p, i) => { const q = shown.value[(i + 1) % 4]; return { key: `side${i}`, at: [(p[0] + q[0]) / 2, (p[1] + q[1]) / 2] as Point, moves: [i, (i + 1) % 4], name: sideNames[(i + turns.value) % 4], side: (i + turns.value) % 4 } }),
])
type Handle = (typeof handles.value)[number]

async function show(source: Blob, how: Options) {
  close()
  file.value = source; options.value = how; error.value = ''; note.value = ''; open.value = true; busy.value = true
  const start = how.edit || untouched(); corners.value = start.corners; turns.value = start.turns; before.value = JSON.stringify(start)
  try { bitmap = await createImageBitmap(source); await nextTick(); draw(); if (how.find) await find(); else note.value = '拖动圆点调整裁切范围。' }
  catch { error.value = t('图片读取失败') }
  finally { busy.value = false }
}
function close() { bitmap?.close(); bitmap = null; file.value = null }
defineExpose({ show })

function draw() {
  if (!bitmap || !canvas.value) return
  const fit = Math.min(1, 1400 / Math.max(bitmap.width, bitmap.height)), w = Math.round(bitmap.width * fit), h = Math.round(bitmap.height * fit), side = turns.value % 2 === 1
  canvas.value.width = side ? h : w; canvas.value.height = side ? w : h
  size.value = [canvas.value.width, canvas.value.height]
  const ctx = canvas.value.getContext('2d')!
  ctx.translate(canvas.value.width / 2, canvas.value.height / 2); ctx.rotate(turns.value * Math.PI / 2); ctx.drawImage(bitmap, -w / 2, -h / 2, w, h)
}
function rotate(by: number) { turns.value = (turns.value + by + 4) % 4; draw() }
async function find() {
  const source = file.value; if (!source) return
  busy.value = true
  try {
    const found = await findCard(source).catch(() => null)
    if (file.value !== source) return
    if (found) corners.value = found === 'full' ? WHOLE : found
    note.value = found === 'full' ? '卡片已占满图片，无需裁切。' : found ? '已找到卡片边缘，可拖动圆点调整。' : '未找到需要裁切的边缘，图片保持原样。如需裁切，请拖动圆点。'
  } finally { busy.value = false }
}

// four corners that still go round the same way, not too close together
function sound(c: Point[]): boolean {
  return c.every((p, i) => { const q = c[(i + 1) % 4], r = c[(i + 2) % 4]; return (q[0] - p[0]) * (r[1] - q[1]) - (q[1] - p[1]) * (r[0] - q[0]) > 0.004 })
}
const inside = (v: number) => Math.min(1, Math.max(0, v))
/** Moves a corner, or both ends of a side, by a part of the picture as seen. */
function move(handle: Handle, from: Point[], dx: number, dy: number) {
  if (handle.side === 0 || handle.side === 2) dx = 0; else if (handle.side > 0) dy = 0
  const next = [...corners.value]
  for (const i of handle.moves) { const [x, y] = seen(from[i]); next[i] = taken([inside(x + dx), inside(y + dy)]) }
  if (sound(next)) corners.value = next
}
let drag: { handle: Handle; from: Point[]; x: number; y: number } | null = null
function grab(event: PointerEvent, handle: Handle) {
  if (busy.value) return
  (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId)
  drag = { handle, from: corners.value, x: event.clientX, y: event.clientY }
}
function pull(event: PointerEvent) {
  if (!drag || !stage.value) return
  const box = stage.value.getBoundingClientRect()
  move(drag.handle, drag.from, (event.clientX - drag.x) / box.width, (event.clientY - drag.y) / box.height)
}
function key(event: KeyboardEvent, handle: Handle) {
  const step = event.shiftKey ? 0.02 : 0.003, by = ({ ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] } as Record<string, [number, number]>)[event.key]
  if (!by || busy.value) return
  event.preventDefault(); move(handle, corners.value, ...by)
}

async function save() {
  if (!file.value || !options.value || busy.value) return
  busy.value = true; error.value = ''
  try { await options.value.apply(await applyEdit(file.value, edit.value), edit.value); open.value = false }
  catch (failure) { error.value = (failure as Error).message }
  finally { busy.value = false }
}
</script>

<template>
  <NativeDialog id="imageEditor" v-model:open="open" :title="t('编辑图片')" size="lg" :locked="busy" persistent close-id="imageEditorClose" @closed="close">
    <div class="grid gap-4" :aria-busy="busy">
      <div class="flex flex-wrap gap-2">
        <Button id="imageEditorFind" type="button" variant="outline" size="sm" :disabled="busy" @click="find"><Crop />{{ t('自动裁切') }}</Button>
        <Button id="imageEditorWhole" type="button" variant="outline" size="sm" :disabled="busy" @click="corners = WHOLE; note = '拖动圆点调整裁切范围。'"><Maximize />{{ t('整张图片') }}</Button>
        <Button id="imageEditorLeft" type="button" variant="outline" size="sm" :disabled="busy" @click="rotate(-1)"><RotateCcw />{{ t('向左旋转') }}</Button>
        <Button id="imageEditorRight" type="button" variant="outline" size="sm" :disabled="busy" @click="rotate(1)"><RotateCw />{{ t('向右旋转') }}</Button>
      </div>
      <div class="grid place-items-center rounded-lg bg-muted p-4">
        <div id="imageEditorStage" ref="stage" class="relative touch-none select-none" :style="{ aspectRatio: `${size[0]} / ${size[1]}`, width: `min(100%, ${size[0]}px, calc(56dvh * ${size[0] / size[1]}))` }">
          <canvas ref="canvas" class="block size-full" />
          <svg viewBox="0 0 100 100" preserveAspectRatio="none" class="pointer-events-none absolute inset-0 size-full overflow-visible" aria-hidden="true">
            <path :d="shade" fill="#000" fill-opacity=".5" fill-rule="evenodd" />
            <polygon :points="outline.join(' ')" fill="none" stroke="#fff" stroke-width="2" vector-effect="non-scaling-stroke" />
            <polygon :points="outline.join(' ')" fill="none" stroke="var(--primary)" stroke-width="2" stroke-dasharray="6 6" vector-effect="non-scaling-stroke" />
          </svg>
          <button
            v-for="handle in handles" :key="handle.key" type="button" :data-handle="handle.key" :aria-label="t(handle.name)" :disabled="busy"
            class="absolute grid size-10 -translate-1/2 cursor-move touch-none place-items-center rounded-full outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
            :style="{ left: `${handle.at[0] * 100}%`, top: `${handle.at[1] * 100}%` }"
            @pointerdown="grab($event, handle)" @pointermove="pull" @pointerup="drag = null" @pointercancel="drag = null" @keydown="key($event, handle)"
          ><span :class="['block rounded-full border-2 border-primary bg-white shadow', handle.side < 0 ? 'size-4' : handle.side % 2 ? 'h-5 w-2' : 'h-2 w-5']" /></button>
        </div>
      </div>
      <p id="imageEditorNote" role="status" class="text-sm leading-relaxed text-muted-foreground empty:hidden">{{ note && t(note) }}</p>
      <p id="imageEditorError" role="alert" class="text-sm leading-relaxed text-destructive empty:hidden">{{ error }}</p>
    </div>
    <template #footer>
      <span v-if="options?.stored" class="min-w-0 text-xs text-muted-foreground">{{ t('保存后替换原图片，不可恢复。') }}</span>
      <span class="flex-1" />
      <Button type="button" variant="outline" :disabled="busy" @click="open = false">{{ t('取消') }}</Button>
      <Button id="imageEditorSave" type="button" :disabled="busy || same || !file" @click="save">{{ t(options?.stored ? '保存' : '应用') }}</Button>
    </template>
  </NativeDialog>
</template>
