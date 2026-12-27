<script setup lang="ts">
// One widget in Settings → 控件: its switch and own options (slot), theme and size, then the link and embed code to
// copy and a live preview. The parent works out the frame size, link and code (presets live there); this card only
// edits the theme, the size choice and a custom width / height.
import { ref } from 'vue'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import NearSave from '@/components/ui/NearSave.vue'
import Switch from '@/components/ui/Switch.vue'
import Textarea from '@/components/ui/Textarea.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

export interface Embed { theme: 'dark' | 'light'; size: 's' | 'm' | 'l' | 'custom'; width: number; height: number; qso_count?: number }
const props = defineProps<{
  name: string; title: string; description: string; icon: object
  embed: Embed; width: number; height: number; suggested: number
  url: string; snippet: string; preview: number
  disabled: boolean; switchDisabled?: boolean; status: string; error: boolean
  dirty: (part: string) => boolean; saveItem: (part: string) => unknown
}>()
const enabled = defineModel<boolean>('enabled', { required: true })
const emit = defineEmits<{ save: [] }>()

const copied = ref('')
async function copy(text: string) {
  try { await navigator.clipboard.writeText(text); copied.value = t('已复制') }
  catch { copied.value = t('复制失败，请手动选中复制') }
  setTimeout(() => { copied.value = '' }, 3000)
}
const id = (part: string) => `widget${props.name}${part}`
const select = (event: FocusEvent) => (event.target as HTMLInputElement | HTMLTextAreaElement).select()
</script>

<template>
  <SettingsCard :id="id('Card')" :title="title" :description="description" :icon="icon">
    <form :id="id('Form')" class="grid gap-4" @submit.prevent="emit('save')">
      <fieldset :disabled="disabled" class="grid gap-4">
        <NearSave inline :label="t('启用此控件')" :dirty="dirty('enabled')" :save="() => saveItem('enabled')"><label class="flex items-center gap-3 text-sm font-medium"><Switch :id="id('Enabled')" v-model="enabled" :disabled="switchDisabled" />{{ t('启用此控件') }}</label></NearSave>
        <slot />
        <div class="grid gap-3 border-t pt-4">
          <p class="text-sm font-medium">{{ t('外观与大小') }}</p>
          <div class="grid gap-3 sm:grid-cols-2">
            <Field :label="t('外观')" :for="id('Theme')" :dirty="dirty('embed.theme')" :save="() => saveItem('embed.theme')">
              <NativeSelect :id="id('Theme')" v-model="embed.theme"><option value="dark">{{ t('深色') }}</option><option value="light">{{ t('浅色') }}</option></NativeSelect>
            </Field>
            <Field :label="t('大小')" :for="id('Size')" :dirty="dirty('embed.size')" :save="() => saveItem('embed.size')">
              <NativeSelect :id="id('Size')" v-model="embed.size">
                <option value="s">{{ t('小') }}</option><option value="m">{{ t('中') }}</option><option value="l">{{ t('大') }}</option><option value="custom">{{ t('自定义') }}</option>
              </NativeSelect>
            </Field>
          </div>
          <div v-if="embed.size === 'custom'" class="grid gap-3 sm:grid-cols-2">
            <Field :label="t('宽度（像素）')" :for="id('Width')" :hint="t('留空表示自适应（100%）。')" :dirty="dirty('embed.width')" :save="() => saveItem('embed.width')">
              <Input :id="id('Width')" type="number" min="200" max="1600" step="10" :placeholder="t('自适应')" :model-value="embed.width || ''" @update:model-value="value => { embed.width = Math.round(Number(value)) || 0 }" />
            </Field>
            <Field :label="t('高度（像素）')" :for="id('Height')" :hint="t('建议 {0} 像素。', [suggested])" :dirty="dirty('embed.height')" :save="() => saveItem('embed.height')">
              <Input :id="id('Height')" type="number" min="60" max="2000" step="10" required :model-value="embed.height" @update:model-value="value => { embed.height = Math.round(Number(value)) || 0 }" />
            </Field>
            <slot name="size" />
          </div>
        </div>
        <div class="flex flex-wrap items-center gap-3"><Button type="submit">{{ t('保存控件设置') }}</Button></div>
      </fieldset>
    </form>
    <StatusLine :id="id('Status')" :text="status" :error="error" />
    <div class="grid gap-3 border-t pt-4">
      <p class="text-sm font-medium">{{ t('链接与嵌入代码') }}</p>
      <template v-if="url">
        <Field :label="t('控件链接')" :for="id('Url')">
          <div class="flex gap-2">
            <Input :id="id('Url')" :model-value="url" readonly class="font-mono text-xs" @focus="select" />
            <Button :id="id('CopyUrl')" type="button" variant="outline" size="sm" class="h-9 shrink-0" @click="copy(url)">{{ t('复制链接') }}</Button>
          </div>
        </Field>
        <Field :label="t('嵌入代码')" :for="id('Code')" :hint="t('粘贴到 QRZ.com 个人简介（Biography）编辑器的“源代码”模式，或其他网页的 HTML 中；请以纯文本复制。')">
          <Textarea :id="id('Code')" :model-value="snippet" rows="3" readonly class="font-mono text-xs" @focus="select" />
        </Field>
        <div class="flex flex-wrap items-center gap-3">
          <Button :id="id('CopyCode')" type="button" variant="outline" size="sm" @click="copy(snippet)">{{ t('复制代码') }}</Button>
          <a :id="id('Open')" :href="url" target="_blank" rel="noopener" class="text-xs font-medium text-primary hover:underline">{{ t('在新标签页打开') }}</a>
          <span class="text-xs text-muted-foreground" role="status">{{ copied }}</span>
        </div>
        <div class="grid gap-2">
          <p class="text-xs leading-relaxed text-muted-foreground">{{ t('预览：外观和大小立即生效；开关和显示内容保存后生效。') }}</p>
          <div class="overflow-auto rounded-lg border bg-muted/40 p-2">
            <iframe
              :id="id('Preview')" :key="preview" :src="url" :title="t('{0}预览', [title])" loading="lazy"
              class="block max-w-none rounded-md border-0" :style="{ width: width ? width + 'px' : '100%', height: height + 'px' }"
            />
          </div>
        </div>
      </template>
      <p v-else :id="id('NoStation')" class="text-sm text-muted-foreground">{{ t('尚未设置台站呼号，暂无法生成控件链接。') }}</p>
    </div>
  </SettingsCard>
</template>
