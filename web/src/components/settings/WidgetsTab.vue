<script setup lang="ts">
// Settings → 控件: the boxes other sites can show in a frame (a QRZ.com biography or any other site) — the radio
// status (/widgets/on_air/CALL, like Wavelog's on-air widget), the QSL request box (/widgets/qcr/CALL) and the Public
// Log box (/widgets/log/CALL). Each is switched on or off on its own; theme and size give the link, the embed code and
// the live preview (public/api/widget-settings.php). Each card saves only its own widget.
import { reactive, ref, watch } from 'vue'
import { BookOpenText, Inbox, RadioTower } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { site, siteLoaded } from '@/lib/site'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import Switch from '@/components/ui/Switch.vue'
import StatusLine from './StatusLine.vue'
import WidgetCard, { type Embed } from './WidgetCard.vue'
import SiteFeatureNote from './SiteFeatureNote.vue'

type Name = 'radio' | 'qcr' | 'log'
type Preset = 's' | 'm' | 'l'
interface RadioOptions { timeout_min: number; show_name: boolean; only_latest: boolean; last_seen: boolean; show_power: boolean }
interface Widget { enabled: boolean; embed: Embed; options?: RadioOptions }
interface Radio { radio: string; frequency: number | null; frequency_rx: number | null; mode: string; mode_rx: string; power: number | null; prop_mode: string; sat_name: string; seen: number }
interface Loaded {
  widgets: Record<Name, Widget>; station: string; tenant: string | null; configured: boolean; wavelog: boolean; log_allowed: boolean
  public_log: { enabled: number; show_time: number; search_enabled: number; recent_count: number }
  radio: { ok: boolean; error: string; radios: Radio[]; now: number }
}

const props = defineProps<{ active: boolean }>()
const names: Name[] = ['radio', 'qcr', 'log']
const clone = <T,>(value: T): T => JSON.parse(JSON.stringify(value))
const info = ref<Loaded | null>(null)
let saved: Record<Name, Widget> | null = null
const form = reactive({}) as Record<Name, Widget>
const ui = reactive({ loading: false, status: '', error: false, busy: '' as '' | Name, preview: 0 })
const cards = reactive({ radio: { text: '', error: false }, qcr: { text: '', error: false }, log: { text: '', error: false } })
const dirty = (name: Name) => !!saved && JSON.stringify(form[name]) !== JSON.stringify(saved[name])

function apply(data: Loaded, which: Name[]) {
  info.value = data; saved = clone(data.widgets)
  for (const name of which) form[name] = clone(data.widgets[name])
  ui.preview++
}
// read on every visit to the tab (fresh radio state); a card with unsaved changes keeps them
async function load() {
  ui.loading = true; ui.status = info.value ? '' : t('正在读取'); ui.error = false
  try { const data = await api<Loaded>('/widget-settings.php', { cache: 'no-store' }); apply(data, names.filter(name => !form[name] || !dirty(name))); ui.status = '' }
  catch (error) { ui.status = (error as Error).message; ui.error = true }
  finally { ui.loading = false }
}
watch(() => props.active, active => { if (active && !ui.loading && !ui.busy) void load() }, { immediate: true })

// ---- sizes: small / medium / large set the frame (and the log box's QSO count, the radio status's text size) ----
const fontPx: Record<Preset, number> = { s: 13, m: 15, l: 18 }
const radioRows = () => (form.radio?.options?.only_latest === false ? 2 : 1)
const radioHeight = (text: Preset) => Math.round(fontPx[text] * (7.6 + 2.85 * radioRows()) + 8)
const logHeight = (count: number) => 250 + (info.value?.public_log.search_enabled ? 50 : 0) + count * 31
function preset(name: Name, size: Preset): Partial<Embed> {
  if (name === 'qcr') return ({ s: { width: 480, height: 210 }, m: { width: 0, height: 240 }, l: { width: 0, height: 280 } } as const)[size]
  if (name === 'log') { const count = ({ s: 5, m: 10, l: 20 } as const)[size]; return { width: 0, height: logHeight(count), qso_count: count } }
  return { width: size === 's' ? 320 : 0, text: size, height: radioHeight(size) }
}
function effective(name: Name): Embed {
  const embed = form[name].embed
  return embed.size === 'custom' ? { ...embed } : { ...embed, ...preset(name, embed.size) }
}
function suggested(name: Name): number {
  const embed = form[name].embed
  return name === 'log' ? logHeight(embed.qso_count ?? 10) : name === 'radio' ? radioHeight(embed.text ?? 'm') : 240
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
  if (name === 'radio' && embed.text && embed.text !== 'm') query.set('size', embed.text)
  const path = name === 'qcr' ? (call ? `/widgets/qcr/${encodeURIComponent(call)}` : '/widget') : call ? `/widgets/${name === 'log' ? 'log' : 'on_air'}/${encodeURIComponent(call)}` : ''
  if (!path) return ''
  const search = query.toString()
  return `${location.origin}${path}${search ? '?' + search : ''}`
}
function snippet(name: Name): string {
  const embed = effective(name), width = embed.width ? String(embed.width) : '100%'
  if (name === 'qcr') return `<iframe class="oqrs-iframe" name="iframe" scrolling="no" src="${url(name)}" width="${width}" height="${embed.height}" frameborder="0"></iframe>`
  return `<iframe src="${url(name)}" width="${width}" height="${embed.height}" frameborder="0" scrolling="${name === 'log' ? 'auto' : 'no'}"></iframe>`
}

async function save(name: Name) {
  if (!saved || ui.busy) return
  ui.busy = name; cards[name] = { text: '', error: false }
  const body = { ...clone(saved), [name]: { ...clone(form[name]), embed: effective(name) } }
  try {
    apply(await api<Loaded>('/widget-settings.php', { method: 'PUT', body: JSON.stringify(body) }), [name])
    cards[name] = { text: t('控件设置已保存'), error: false }
  } catch (error) { cards[name] = { text: (error as Error).message, error: true } }
  finally { ui.busy = '' }
}

// ---- radio state as read now (the same rows the widget shows) ----
const timeouts = [5, 10, 15, 30, 60, 120, 240, 720, 1440]
function mhz(hz: number): string {
  const [whole, fraction = ''] = (hz / 1e6).toFixed(6).replace(/0+$/, '').split('.')
  return `${whole}.${fraction.padEnd(3, '0')}`
}
function ago(seconds: number): string {
  if (seconds < 60) return t('刚刚')
  if (seconds < 3600) return t('{0} 分钟前', [Math.floor(seconds / 60)])
  if (seconds < 86400) return t('{0} 小时前', [Math.floor(seconds / 3600)])
  return t('{0} 天前', [Math.floor(seconds / 86400)])
}
function describe(radio: Radio): string {
  const tx = radio.frequency, rx = radio.frequency_rx
  const frequency = tx === null ? '' : rx !== null && rx !== tx ? `TX ${mhz(tx)} / RX ${mhz(rx)} MHz` : `${mhz(tx)} MHz`
  return [radio.radio, frequency, radio.mode, radio.sat_name && `SAT ${radio.sat_name}`].filter(Boolean).join(' · ')
}
const fresh = (radio: Radio) => !!info.value && !!form.radio?.options && info.value.radio.now - radio.seen <= form.radio.options.timeout_min * 60
</script>

<template>
  <div class="grid gap-5">
    <p class="text-sm leading-relaxed text-muted-foreground">{{ t('这些控件可以嵌入 QRZ.com 个人简介或任何网站：复制嵌入代码，粘贴到网页的 HTML 中即可。控件不运行脚本，在 QRZ 中也能正常显示。') }}</p>
    <SiteFeatureNote feature="widgets" />
    <StatusLine id="widgetsStatus" :text="ui.status" :error="ui.error" />
    <template v-if="info && form.radio && form.qcr && form.log">
      <WidgetCard
        v-if="site.wavelog_available !== false" v-model:enabled="form.radio.enabled" name="Radio" :title="t('电台状态')" :icon="RadioTower"
        :description="t('像 Wavelog 的 On-Air 控件一样显示你是否在线，以及电台的频率、模式和波段。数据来自 Wavelog 的电台（CAT）记录，由 WaveLogGate、FLRig 等软件报告。')"
        :embed="form.radio.embed" :width="effective('radio').width" :height="effective('radio').height" :suggested="suggested('radio')"
        :url="url('radio')" :snippet="snippet('radio')" :preview="ui.preview" :disabled="ui.busy !== ''" :switch-disabled="!info.wavelog && !form.radio.enabled"
        :status="cards.radio.text" :error="cards.radio.error" @save="save('radio')"
      >
        <p v-if="!info.wavelog" class="rounded-lg border border-dashed px-3 py-2 text-sm text-muted-foreground">{{ t('这个账号没有 Wavelog 权限，不能使用电台状态控件。') }}</p>
        <div v-if="form.radio.options" class="grid gap-3 sm:grid-cols-2">
          <Field :label="t('在线判定')" for="widgetRadioTimeout" :hint="t('电台在这段时间内报告过，就显示为在线。')">
            <NativeSelect id="widgetRadioTimeout" v-model.number="form.radio.options.timeout_min">
              <option v-for="n in timeouts" :key="n" :value="n">{{ n >= 60 ? t('{0} 小时内', [n / 60]) : t('{0} 分钟内', [n]) }}</option>
            </NativeSelect>
          </Field>
          <div class="grid content-start gap-3">
            <label class="flex items-center gap-3 text-sm"><Switch id="widgetRadioLatest" v-model="form.radio.options.only_latest" />{{ t('只显示最近使用的电台') }}</label>
            <label class="flex items-center gap-3 text-sm"><Switch id="widgetRadioName" v-model="form.radio.options.show_name" />{{ t('显示电台名称') }}</label>
            <label class="flex items-center gap-3 text-sm"><Switch id="widgetRadioPower" v-model="form.radio.options.show_power" />{{ t('显示发射功率') }}</label>
            <label class="flex items-center gap-3 text-sm"><Switch id="widgetRadioLastSeen" v-model="form.radio.options.last_seen" />{{ t('离线时显示上次在线时间') }}</label>
          </div>
        </div>
        <div id="widgetRadioCurrent" class="grid gap-1.5 rounded-lg border bg-muted/30 px-3 py-2.5 text-sm">
          <p class="text-xs font-medium text-muted-foreground">{{ t('当前读取到的电台') }}</p>
          <p v-if="!info.configured && !info.radio.radios.length" class="text-muted-foreground">{{ t('尚未连接 Wavelog，电台状态暂无数据。') }}</p>
          <p v-else-if="info.radio.error" class="text-destructive">{{ t(info.radio.error) }}</p>
          <p v-else-if="!info.radio.radios.length" class="text-muted-foreground">{{ t('Wavelog 中还没有电台记录；WaveLogGate、FLRig 等软件向 Wavelog 报告电台后会显示在这里。') }}</p>
          <ul v-else class="grid gap-1">
            <li v-for="radio in info.radio.radios" :key="radio.radio" class="flex flex-wrap items-baseline gap-x-2">
              <span :class="['inline-block size-2 shrink-0 rounded-full', fresh(radio) ? 'bg-green-600 dark:bg-green-400' : 'bg-muted-foreground/50']" aria-hidden="true" />
              <span class="font-medium">{{ describe(radio) }}</span>
              <span class="text-xs text-muted-foreground">{{ fresh(radio) ? t('在线') : t('离线') }} · {{ ago(info.radio.now - radio.seen) }}</span>
            </li>
          </ul>
        </div>
        <template #size>
          <Field v-if="form.radio.embed.size === 'custom'" :label="t('文字大小')" for="widgetRadioText">
            <NativeSelect id="widgetRadioText" v-model="form.radio.embed.text"><option value="s">{{ t('小') }}</option><option value="m">{{ t('中') }}</option><option value="l">{{ t('大') }}</option></NativeSelect>
          </Field>
        </template>
      </WidgetCard>

      <WidgetCard
        v-if="!(siteLoaded && site.requests_available === false)" v-model:enabled="form.qcr.enabled" name="Qcr" :title="t('QSL 卡片申请')" :icon="Inbox"
        :description="t('访客输入呼号后会在新标签页打开本站的来卡申请，并自动列出与你的 QSO；可选 QSO 卡或 Eyeball 卡。')"
        :embed="form.qcr.embed" :width="effective('qcr').width" :height="effective('qcr').height" :suggested="suggested('qcr')"
        :url="url('qcr')" :snippet="snippet('qcr')" :preview="ui.preview" :disabled="ui.busy !== ''"
        :status="cards.qcr.text" :error="cards.qcr.error" @save="save('qcr')"
      />

      <WidgetCard
        v-if="site.wavelog_available !== false" v-model:enabled="form.log.enabled" name="Log" :title="t('QSO 日志')" :icon="BookOpenText"
        :description="t('统计、最近 QSO 和呼号查询，翻页和查询都在框内完成；不会显示对方姓名、QTH、备注等个人信息。')"
        :embed="form.log.embed" :width="effective('log').width" :height="effective('log').height" :suggested="suggested('log')"
        :url="url('log')" :snippet="snippet('log')" :preview="ui.preview" :disabled="ui.busy !== ''" :switch-disabled="!info.log_allowed && !form.log.enabled"
        :status="cards.log.text" :error="cards.log.error" @save="save('log')"
      >
        <p v-if="!info.log_allowed" id="widgetLogNotAllowed" class="rounded-lg border border-dashed px-3 py-2 text-sm text-muted-foreground">{{ t('系统管理员尚未允许公开日志，暂时不能开启。') }}</p>
        <p class="text-xs leading-relaxed text-muted-foreground">
          {{ t('显示内容（通联时间、呼号查询）沿用“站点 → 公开日志”的设置；公开日志页面有自己的开关，与这个控件互不影响。') }}
          <span id="widgetLogPage">{{ info.public_log.enabled ? t('公开日志页面：已开放') : t('公开日志页面：未开放') }}</span>
        </p>
        <template #size>
          <Field v-if="form.log.embed.size === 'custom'" :label="t('控件每页 QSO 数')" for="widgetLogRows">
            <NativeSelect id="widgetLogRows" v-model.number="form.log.embed.qso_count"><option v-for="n in [5, 10, 15, 20, 25, 50]" :key="n" :value="n">{{ n }}</option></NativeSelect>
          </Field>
        </template>
      </WidgetCard>
    </template>
  </div>
</template>
