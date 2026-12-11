<script setup lang="ts">
// Settings → Site: this account's Public Log (/log?station=CALL) — on / off and what visitors see — and the code for a
// QRZ.com biography: the Public Log box (/widgets/log/CALL, rendered by the server without scripts) in an iframe.
// It can only be switched on while the system administrator allows public logs.
import { computed, onMounted, reactive, ref } from 'vue'
import { BookOpenText } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { site } from '@/lib/site'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import Switch from '@/components/ui/Switch.vue'
import Textarea from '@/components/ui/Textarea.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

interface Stored { enabled: number; show_time: number; search_enabled: number; map_enabled: number; recent_count: number; allowed: boolean; station: string; tenant: string | null; configured: boolean }
const state = reactive({ ready: false, busy: false, status: '', error: false, enabled: false, showTime: false, search: true, map: true, count: 25, allowed: false, station: '', tenant: '' as string, configured: true })
function apply(s: Stored) {
  Object.assign(state, { enabled: !!s.enabled, showTime: !!s.show_time, search: !!s.search_enabled, map: !!s.map_enabled, count: s.recent_count,
    allowed: s.allowed, station: s.station || '', tenant: s.tenant || '', configured: s.configured, ready: true })
}
async function load() {
  state.ready = false; state.status = t('正在读取'); state.error = false
  try { apply(await api<Stored>('/public-log-settings.php', { cache: 'no-store' })); state.status = '' }
  catch (error) { state.status = (error as Error).message; state.error = true }
}
async function save() {
  if (!state.ready || state.busy) return
  state.busy = true
  try {
    apply(await api<Stored>('/public-log-settings.php', { method: 'PUT', body: JSON.stringify({ enabled: state.enabled, show_time: state.showTime, search_enabled: state.search, map_enabled: state.map, recent_count: Number(state.count) }) }))
    state.status = t('公开日志设置已保存'); state.error = false
  } catch (error) { state.status = (error as Error).message; state.error = true }
  finally { state.busy = false }
}
onMounted(load)

const pageUrl = computed(() => `${location.origin}/log?${state.tenant && !state.station ? 'tenant=' + state.tenant : 'station=' + encodeURIComponent(state.station)}`)
// QRZ box: dark (like the request box) or light, 5–25 QSOs per page; the height follows what the box shows
const embed = reactive({ theme: 'dark', rows: 10 })
const boxUrl = computed(() => {
  const query = new URLSearchParams()
  if (embed.theme === 'light') query.set('theme', 'light')
  if (Number(embed.rows) !== state.count) query.set('qso_count', String(embed.rows))
  const search = query.toString()
  return `${location.origin}/widgets/log/${encodeURIComponent(state.station)}${search ? '?' + search : ''}`
})
const height = computed(() => 250 + (state.search ? 50 : 0) + Number(embed.rows) * 31)
const snippet = computed(() => `<iframe src="${boxUrl.value}" width="100%" height="${height.value}" frameborder="0" scrolling="auto"></iframe>`)
const copied = ref('')
async function copy() {
  try { await navigator.clipboard.writeText(snippet.value); copied.value = t('已复制') }
  catch { copied.value = t('复制失败，请手动选中复制') }
  setTimeout(() => { copied.value = '' }, 3000)
}
</script>

<template>
  <SettingsCard id="publicLogSettings" :hidden="site.wavelog_available === false" :title="t('公开日志')" :description="t('让访客查看你的通联日志：统计、最近 QSO、呼号查询和网格地图。不会公开对方姓名、QTH、备注或完整网格。')" :icon="BookOpenText">
    <p v-if="state.ready && !state.allowed" id="publicLogNotAllowed" class="rounded-lg border border-dashed px-3 py-2 text-sm text-muted-foreground">
      {{ t('系统管理员尚未允许公开日志，暂时不能开启。') }}<a v-if="!site.tenant_id" href="/platform" class="ml-1 font-medium text-primary hover:underline">{{ t('前往账号平台开启') }}</a>
    </p>
    <p v-if="state.ready && !state.configured" class="text-sm text-muted-foreground">{{ t('尚未连接 Wavelog，公开日志暂无数据。') }}</p>
    <form id="publicLogForm" @submit.prevent="save">
      <fieldset :disabled="!state.ready || state.busy" class="grid gap-4">
        <label class="flex items-center gap-3 text-sm font-medium"><Switch id="publicLogEnabled" v-model="state.enabled" :disabled="!state.allowed && !state.enabled" />{{ t('开放公开日志') }}</label>
        <div class="grid gap-3 sm:grid-cols-2">
          <label class="flex items-center gap-3 text-sm"><Switch id="publicLogTime" v-model="state.showTime" />{{ t('显示通联时间（时:分）') }}</label>
          <label class="flex items-center gap-3 text-sm"><Switch id="publicLogSearch" v-model="state.search" />{{ t('允许访客查询呼号') }}</label>
          <label class="flex items-center gap-3 text-sm"><Switch id="publicLogMap" v-model="state.map" />{{ t('显示通联网格地图') }}</label>
          <Field :label="t('每页 QSO 数')" for="publicLogCount">
            <NativeSelect id="publicLogCount" v-model.number="state.count"><option v-for="n in [10, 25, 50]" :key="n" :value="n">{{ n }}</option></NativeSelect>
          </Field>
        </div>
        <div class="flex flex-wrap items-center gap-3">
          <Button type="submit">{{ t('保存公开日志设置') }}</Button>
          <a v-if="state.enabled && state.allowed" id="publicLogLink" :href="pageUrl" target="_blank" rel="noopener" class="text-sm font-medium text-primary hover:underline">{{ t('打开公开日志') }}</a>
        </div>
      </fieldset>
    </form>
    <StatusLine id="publicLogStatus" :text="state.status" :error="state.error" />
    <div v-if="state.enabled && state.allowed && state.station" class="grid gap-3 border-t pt-4">
      <p class="text-sm font-medium">{{ t('在 QRZ 页面上嵌入公开日志') }}</p>
      <p class="text-xs leading-relaxed text-muted-foreground">{{ t('把下面的代码粘贴到 QRZ.com 个人简介（Biography）的 HTML 中。控件不运行脚本，翻页和呼号查询都在框内完成。') }}</p>
      <div class="grid gap-3 sm:grid-cols-2">
        <Field :label="t('外观')" for="publicLogTheme"><NativeSelect id="publicLogTheme" v-model="embed.theme"><option value="dark">{{ t('深色') }}</option><option value="light">{{ t('浅色') }}</option></NativeSelect></Field>
        <Field :label="t('控件每页 QSO 数')" for="publicLogRows"><NativeSelect id="publicLogRows" v-model.number="embed.rows"><option v-for="n in [5, 10, 15, 20, 25]" :key="n" :value="n">{{ n }}</option></NativeSelect></Field>
      </div>
      <Textarea id="publicLogSnippet" :model-value="snippet" rows="3" readonly class="font-mono text-xs" @focus="($event.target as HTMLTextAreaElement).select()" />
      <p class="text-xs leading-relaxed text-muted-foreground">{{ t('建议高度 {0} 像素；内容超出时框内可滚动。', [height]) }}</p>
      <div class="flex flex-wrap items-center gap-3">
        <Button id="publicLogCopy" type="button" variant="outline" size="sm" @click="copy">{{ t('复制代码') }}</Button>
        <a id="publicLogPreview" :href="boxUrl" target="_blank" rel="noopener" class="text-xs font-medium text-primary hover:underline">{{ t('在新标签页预览控件') }}</a>
        <span class="text-xs text-muted-foreground" role="status">{{ copied }}</span>
      </div>
    </div>
  </SettingsCard>
</template>
