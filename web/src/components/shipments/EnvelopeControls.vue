<script setup lang="ts">
// Envelope settings: content, size, offsets and copies, optional sender / postal code, and the selected block's
// text, position and type size. Every change rebuilds the preview through the envelope's `changed` callback.
import { computed } from 'vue'
import { RotateCcw } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { blockNames, presets, type BlockKey, type Envelope } from '@/lib/print/envelope'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import NumInput from '@/components/ui/NumInput.vue'
import Textarea from '@/components/ui/Textarea.vue'
import Button from '@/components/ui/Button.vue'

const props = defineProps<{ env: Envelope; changed: () => void }>()
const s = computed(() => props.env.state)
const size = computed(() => (s.value.custom ? 'custom' : `${s.value.layout.width}x${s.value.layout.height}`))
const block = computed(() => s.value.layout.blocks[s.value.selected])
const text = computed({
  get: () => (s.value.card ? props.env.textFor(s.value.card, s.value.selected) : ''),
  set: value => props.env.editText(value),
})
const set = (apply: () => void) => { apply(); props.changed() }
const check = 'size-4 rounded border-input accent-primary'
</script>

<template>
  <div id="envelopeControls" class="grid gap-4">
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
      <Field :label="t('信封内容')" for="envelopeContent" class="col-span-2">
        <NativeSelect id="envelopeContent" :model-value="s.content" @update:model-value="env.setContent($event as 'both')">
          <option value="both">{{ t('地址 + 二维码') }}</option><option value="address">{{ t('仅地址') }}</option><option value="qr">{{ t('仅二维码') }}</option>
        </NativeSelect>
      </Field>
      <Field :label="t('信封尺寸')" for="envelopePreset" class="col-span-2">
        <NativeSelect id="envelopePreset" :model-value="size" @update:model-value="env.setPreset(String($event))">
          <option v-for="(name, key) in presets" :key="key" :value="key">{{ t(name) }} · {{ String(key).replace('x', ' × ') }} mm</option>
          <option value="custom">{{ t('自定义') }}</option>
        </NativeSelect>
      </Field>
      <Field :label="t('宽（mm）')" for="envelopeWidth"><NumInput id="envelopeWidth" :model-value="s.layout.width" :disabled="!s.custom" @update:model-value="set(() => (s.layout.width = $event))" /></Field>
      <Field :label="t('高（mm）')" for="envelopeHeight"><NumInput id="envelopeHeight" :model-value="s.layout.height" :disabled="!s.custom" @update:model-value="set(() => (s.layout.height = $event))" /></Field>
      <Field :label="t('水平偏移（mm）')" for="envelopeOffsetX"><NumInput id="envelopeOffsetX" :model-value="s.layout.offsetX" @update:model-value="set(() => (s.layout.offsetX = $event))" /></Field>
      <Field :label="t('垂直偏移（mm）')" for="envelopeOffsetY"><NumInput id="envelopeOffsetY" :model-value="s.layout.offsetY" @update:model-value="set(() => (s.layout.offsetY = $event))" /></Field>
    </div>

    <div class="flex flex-wrap items-center gap-x-5 gap-y-2 rounded-lg border bg-muted/40 px-3 py-2.5 text-sm">
      <label class="flex items-center gap-2"><input id="envelopeSender" type="checkbox" :class="check" :checked="s.layout.sender" :disabled="s.content === 'qr'" @change="set(() => (s.layout.sender = ($event.target as HTMLInputElement).checked))">{{ t('打印寄件地址') }}</label>
      <label class="flex items-center gap-2"><input id="envelopePostal" type="checkbox" :class="check" :checked="s.layout.postal" :disabled="s.content === 'qr'" @change="set(() => (s.layout.postal = ($event.target as HTMLInputElement).checked))">{{ t('打印邮编') }}</label>
      <span class="flex-1" />
      <label class="flex items-center gap-2 text-[13px]">{{ t('每封份数') }}
        <input id="envelopeCopies" v-model="s.copies" type="number" min="1" max="20" step="1" class="h-8 w-16 rounded-md border border-input bg-card px-2 text-sm outline-none focus-visible:border-primary focus-visible:ring-4 focus-visible:ring-primary/15" @input="changed()">
      </label>
    </div>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
      <Field :label="t('邮编排版')" for="envelopePostalMode" class="col-span-2">
        <NativeSelect id="envelopePostalMode" :model-value="s.layout.postalMode" :disabled="s.content === 'qr'" @update:model-value="set(() => (s.layout.postalMode = $event as 'fixed'))">
          <option value="text">{{ t('连续文字') }}</option><option value="fixed">{{ t('固定间距') }}</option><option value="manual">{{ t('逐字手工排版') }}</option>
        </NativeSelect>
      </Field>
      <Field :label="t('邮编中心间距（mm）')" for="envelopePitch" class="col-span-2"><NumInput id="envelopePitch" :model-value="s.layout.pitch" :disabled="s.content === 'qr'" @update:model-value="set(() => (s.layout.pitch = $event))" /></Field>
    </div>

    <!-- the selected block -->
    <div class="grid gap-3 rounded-xl border p-3 sm:p-4">
      <div class="flex flex-wrap items-end gap-3">
        <Field :label="t('编辑项目')" for="envelopeElement" class="min-w-40 flex-1">
          <NativeSelect id="envelopeElement" :model-value="s.selected" @update:model-value="set(() => (s.selected = $event as BlockKey))">
            <option v-for="(name, key) in blockNames" :key="key" :value="key" :disabled="s.content === 'qr' ? key !== 'qr' : s.content === 'address' && key === 'qr'">{{ t(name) }}</option>
          </NativeSelect>
        </Field>
        <Button id="envelopeReset" variant="outline" :title="t('重置当前尺寸布局')" @click="env.reset()"><RotateCcw />{{ t('重置布局') }}</Button>
      </div>
      <Field v-show="s.selected !== 'qr'" :label="t('打印内容')" for="envelopeText">
        <Textarea id="envelopeText" v-model="text" rows="3" maxlength="10000" />
      </Field>
      <div class="grid grid-cols-2 items-end gap-3 sm:grid-cols-5">
        <Field :label="t('左距（mm）')" for="envelopeX"><NumInput id="envelopeX" :model-value="block.x" @update:model-value="set(() => (block.x = $event))" /></Field>
        <Field :label="t('上距（mm）')" for="envelopeY"><NumInput id="envelopeY" :model-value="block.y" @update:model-value="set(() => (block.y = $event))" /></Field>
        <Field :label="s.selected === 'qr' ? t('二维码边长（mm）') : t('文本宽（mm）')" for="envelopeBlockWidth"><NumInput id="envelopeBlockWidth" :model-value="block.width" @update:model-value="set(() => (block.width = $event))" /></Field>
        <Field :label="t('字号（pt）')" for="envelopeFont"><NumInput id="envelopeFont" min="6" max="48" :model-value="block.font" @update:model-value="set(() => (block.font = $event))" /></Field>
        <Field :label="t('行距倍数')" for="envelopeLine"><NumInput id="envelopeLine" min="1" max="3" :model-value="block.line" @update:model-value="set(() => (block.line = $event))" /></Field>
      </div>
      <p class="text-xs text-muted-foreground">{{ t('可在预览中拖动各项，或选中后用方向键微调（Shift 加大步长）。') }}</p>
    </div>
  </div>
</template>
