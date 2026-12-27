<script setup lang="ts">
// Settings → 控件: the boxes other sites can show in a frame (a QRZ.com biography or any other site) — the QSL request
// box (/widgets/qcr/CALL) and the Public Log box (/widgets/log/CALL). Each is switched on or off on its own; theme and
// size give the link, the embed code and the live preview (public/api/widget-settings.php). Each card saves only its
// own widget, and the save beside a changed item only that item.
import { reactive, ref, watch } from 'vue'
import { BookOpenText, Inbox } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { useEdits } from '@/lib/edits'
import { t } from '@/lib/i18n'
import { site, siteLoaded } from '@/lib/site'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import NearSave from '@/components/ui/NearSave.vue'
import Switch from '@/components/ui/Switch.vue'
import StatusLine from './StatusLine.vue'
import WidgetCard, { type Embed } from './WidgetCard.vue'
import SiteFeatureNote from './SiteFeatureNote.vue'

type Name = 'qcr' | 'log'
type Preset = 's' | 'm' | 'l'
interface Widget { enabled: boolean; embed: Embed }
interface Loaded {
  widgets: Record<Name, Widget>; station: string; tenant: string | null; configured: boolean; log: boolean; log_allowed: boolean
  public_log: { enabled: number; show_time: number; search_enabled: number; recent_count: number }
}

const props = defineProps<{ active: boolean }>()
const names: Name[] = ['qcr', 'log']
const info = ref<Loaded | null>(null)
const form = reactive({}) as Record<Name, Widget>
const edits = useEdits(form, names)
const ui = reactive({ loading: false, status: '', error: false, busy: '' as '' | Name, preview: 0 })
const cards = reactive({ qcr: { text: '', error: false }, log: { text: '', error: false } })

/** `items`: what was just saved; everything else that was changed keeps its unsaved value. */
function apply(data: Loaded, items: string[]) {
  info.value = data; edits.take(data.widgets, items)
  ui.preview++
}
// read on every visit to the tab; unsaved changes stay
async function load() {
  ui.loading = true; ui.status = info.value ? '' : t('正在读取'); ui.error = false
  try { apply(await api<Loaded>('/widget-settings.php', { cache: 'no-store' }), []); ui.status = '' }
  catch (error) { ui.status = (error as Error).message; ui.error = true }
  finally { ui.loading = false }
}
watch(() => props.active, active => { if (active && !ui.loading && !ui.busy) void load() }, { immediate: true })

// ---- sizes: small / medium / large set the frame (and the log box's QSO count) ----
const logHeight = (count: number) => 250 + (info.value?.public_log.search_enabled ? 50 : 0) + count * 31
function preset(name: Name, size: Preset): Partial<Embed> {
  if (name === 'qcr') return ({ s: { width: 480, height: 210 }, m: { width: 0, height: 240 }, l: { width: 0, height: 280 } } as const)[size]
  const count = ({ s: 5, m: 10, l: 20 } as const)[size]
  return { width: 0, height: logHeight(count), qso_count: count }
}
function effective(name: Name): Embed {
  const embed = form[name].embed
  return embed.size === 'custom' ? { ...embed } : { ...embed, ...preset(name, embed.size) }
}
function suggested(name: Name): number {
  return name === 'log' ? logHeight(form[name].embed.qso_count ?? 10) : 240
}
// choosing 自定义 starts from the size that was showing
for (const name of names) watch(() => form[name]?.embed.size, (size, before) => {
  if (size === 'custom' && before && before !== 'custom') Object.assign(form[name].embed, preset(name, before as Preset))
})

function url(name: Name): string {
  const call = info.value?.station || ''
  const embed = effective(name)
  const query = new URLSearchParams()
  if (embed.theme === 'light') query.set('theme', 'light')
  if (name === 'log') query.set('qso_count', String(embed.qso_count ?? 10))
  const path = name === 'qcr' ? (call ? `/widgets/qcr/${encodeURIComponent(call)}` : '/widget') : call ? `/widgets/log/${encodeURIComponent(call)}` : ''
  if (!path) return ''
  const search = query.toString()
  return `${location.origin}${path}${search ? '?' + search : ''}`
}
function snippet(name: Name): string {
  const embed = effective(name), width = embed.width ? String(embed.width) : '100%'
  if (name === 'qcr') return `<iframe class="oqrs-iframe" name="iframe" scrolling="no" src="${url(name)}" width="${width}" height="${embed.height}" frameborder="0"></iframe>`
  return `<iframe src="${url(name)}" width="${width}" height="${embed.height}" frameborder="0" scrolling="auto"></iframe>`
}

/** One widget as set, or only one part of it. The size is one choice: with it go the width, height, rows and text size it stands for. */
const sizes = ['size', 'width', 'height', 'qso_count', 'text'] as const
async function put(name: Name, part?: string) {
  if (!edits.saved.value || ui.busy) return false
  const size = sizes.some(key => part === 'embed.' + key)
  const items = !part ? [name] : size ? sizes.filter(key => key in form[name].embed).map(key => `${name}.embed.${key}`) : [`${name}.${part}`]
  const body = edits.values(items)
  if (!part || size) body[name].embed = { ...effective(name), theme: body[name].embed.theme }
  ui.busy = name; cards[name] = { text: '', error: false }
  try { apply(await api<Loaded>('/widget-settings.php', { method: 'PUT', body: JSON.stringify(body) }), items); return true }
  finally { ui.busy = '' }
}
async function save(name: Name) {
  try { if (await put(name)) cards[name] = { text: t('控件设置已保存'), error: false } }
  catch (error) { cards[name] = { text: (error as Error).message, error: true } }
}
/** The two things a card needs to offer the save beside each of its items. */
const near = (name: Name) => ({ dirty: (part: string) => edits.dirty(`${name}.${part}`), saveItem: (part: string) => put(name, part) })
</script>

<template>
  <div class="grid gap-5">
    <p class="text-sm leading-relaxed text-muted-foreground">{{ t('控件可嵌入 QRZ.com 个人简介或其他网站：复制嵌入代码并粘贴到网页 HTML 中。控件不运行脚本，可在 QRZ 中正常显示。') }}</p>
    <SiteFeatureNote feature="widgets" />
    <StatusLine id="widgetsStatus" :text="ui.status" :error="ui.error" />
    <template v-if="info && form.qcr && form.log">
      <WidgetCard
        v-if="!(siteLoaded && site.requests_available === false)" v-model:enabled="form.qcr.enabled" name="Qcr" :title="t('QSL 卡片申请')" :icon="Inbox"
        :description="t('访客输入呼号后，在新标签页打开本站的来卡申请，并自动列出双方的 QSO；可选择 QSO 卡或 Eyeball 卡。')"
        :embed="form.qcr.embed" :width="effective('qcr').width" :height="effective('qcr').height" :suggested="suggested('qcr')"
        :url="url('qcr')" :snippet="snippet('qcr')" :preview="ui.preview" :disabled="ui.busy !== ''"
        :status="cards.qcr.text" :error="cards.qcr.error" v-bind="near('qcr')" @save="save('qcr')"
      />

      <WidgetCard
        v-if="site.log_available !== false" v-model:enabled="form.log.enabled" name="Log" :title="t('QSO 日志')" :icon="BookOpenText"
        :description="t('显示统计、最近 QSO 和呼号查询，翻页和查询均在框内完成；不显示对方姓名、QTH、备注等个人信息。')"
        :embed="form.log.embed" :width="effective('log').width" :height="effective('log').height" :suggested="suggested('log')"
        :url="url('log')" :snippet="snippet('log')" :preview="ui.preview" :disabled="ui.busy !== ''" :switch-disabled="!info.log_allowed && !form.log.enabled"
        :status="cards.log.text" :error="cards.log.error" v-bind="near('log')" @save="save('log')"
      >
        <p v-if="!info.log_allowed" id="widgetLogNotAllowed" class="rounded-lg border border-dashed px-3 py-2 text-sm text-muted-foreground">{{ t('系统管理员尚未允许公开日志，暂无法开启。') }}</p>
        <p class="text-xs leading-relaxed text-muted-foreground">
          {{ t('显示内容（通联时间、呼号查询）沿用“个性化 → 公开日志”的设置；公开日志页面的开关与此控件相互独立。') }}
          <span id="widgetLogPage">{{ info.public_log.enabled ? t('公开日志页面：已开放') : t('公开日志页面：未开放') }}</span>
        </p>
        <template #size>
          <Field v-if="form.log.embed.size === 'custom'" :label="t('控件每页 QSO 数')" for="widgetLogRows" :dirty="edits.dirty('log.embed.qso_count')" :save="() => put('log', 'embed.qso_count')">
            <NativeSelect id="widgetLogRows" v-model.number="form.log.embed.qso_count"><option v-for="n in [5, 10, 15, 20, 25, 50]" :key="n" :value="n">{{ n }}</option></NativeSelect>
          </Field>
        </template>
      </WidgetCard>
    </template>
  </div>
</template>
