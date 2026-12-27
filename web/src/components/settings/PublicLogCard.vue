<script setup lang="ts">
// Settings → Site: this account's Public Log (/log?station=CALL) — on / off and what visitors see. The Public Log box
// for other sites (/widgets/log/CALL) has its own switch, size and code under 控件 and shows what is set here.
// It can only be switched on while public logs are allowed site-wide (系统设置 → 系统功能, system administrator only).
import { computed, onMounted, reactive } from 'vue'
import { RouterLink } from 'vue-router'
import { BookOpenText } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { useEdits } from '@/lib/edits'
import { t } from '@/lib/i18n'
import { site } from '@/lib/site'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import NearSave from '@/components/ui/NearSave.vue'
import Switch from '@/components/ui/Switch.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

interface Stored { enabled: number; show_time: number; search_enabled: number; map_enabled: number; recent_count: number; allowed: boolean; station: string; tenant: string | null; configured: boolean }
const state = reactive({ ready: false, busy: false, status: '', error: false, enabled: false, showTime: false, search: true, map: true, count: 25, allowed: false, station: '', tenant: '' as string, configured: true })
const edits = useEdits(state, ['enabled', 'showTime', 'search', 'map', 'count'])
function apply(s: Stored, items?: string[]) {
  edits.take({ enabled: !!s.enabled, showTime: !!s.show_time, search: !!s.search_enabled, map: !!s.map_enabled, count: s.recent_count }, items)
  Object.assign(state, { allowed: s.allowed, station: s.station || '', tenant: s.tenant || '', configured: s.configured, ready: true })
}
async function load() {
  state.ready = false; state.status = t('正在读取'); state.error = false
  try { apply(await api<Stored>('/public-log-settings.php', { cache: 'no-store' })); state.status = '' }
  catch (error) { state.status = (error as Error).message; state.error = true }
}
/** Everything as set, or only these items. */
async function put(items?: string[]) {
  if (!state.ready || state.busy) return false
  state.busy = true; state.status = ''; state.error = false
  try {
    const v = edits.values(items)
    apply(await api<Stored>('/public-log-settings.php', { method: 'PUT', body: JSON.stringify({ enabled: v.enabled, show_time: v.showTime, search_enabled: v.search, map_enabled: v.map, recent_count: Number(v.count) }) }), items)
    return true
  } finally { state.busy = false }
}
async function save() {
  try { if (await put()) state.status = t('公开日志设置已保存') }
  catch (error) { state.status = (error as Error).message; state.error = true }
}
onMounted(load)

const pageUrl = computed(() => `${location.origin}/log?${state.tenant && !state.station ? 'tenant=' + state.tenant : 'station=' + encodeURIComponent(state.station)}`)
</script>

<template>
  <SettingsCard id="publicLogSettings" :hidden="site.log_available === false" :title="t('公开日志')" :description="t('向访客开放通联日志，包括统计、最近 QSO、呼号查询和网格地图；不公开对方姓名、QTH、备注和完整网格。')" :icon="BookOpenText">
    <p v-if="state.ready && !state.allowed" id="publicLogNotAllowed" class="rounded-lg border border-dashed px-3 py-2 text-sm text-muted-foreground">
      <template v-if="!site.tenant_id">{{ t('全站尚未允许公开日志，请先在系统设置 → 站点功能中打开。') }} <RouterLink id="publicLogSystemLink" to="/system#tab-site-features" class="font-medium text-primary hover:underline">{{ t('前往系统设置') }}</RouterLink></template>
      <template v-else>{{ t('系统管理员尚未允许公开日志，暂无法开启。') }}</template>
    </p>
    <p v-if="state.ready && !state.configured" class="text-sm text-muted-foreground">{{ t('尚未设置台站呼号，请先在「台站」中添加。') }}</p>
    <form id="publicLogForm" @submit.prevent="save">
      <fieldset :disabled="!state.ready || state.busy" class="grid gap-4">
        <NearSave inline :label="t('开放公开日志')" :dirty="edits.dirty('enabled')" :save="() => put(['enabled'])"><label class="flex items-center gap-3 text-sm font-medium"><Switch id="publicLogEnabled" v-model="state.enabled" :disabled="!state.allowed && !state.enabled" />{{ t('开放公开日志') }}</label></NearSave>
        <div class="grid gap-3 sm:grid-cols-2">
          <NearSave inline :label="t('显示通联时间（时:分）')" :dirty="edits.dirty('showTime')" :save="() => put(['showTime'])"><label class="flex items-center gap-3 text-sm"><Switch id="publicLogTime" v-model="state.showTime" />{{ t('显示通联时间（时:分）') }}</label></NearSave>
          <NearSave inline :label="t('允许访客查询呼号')" :dirty="edits.dirty('search')" :save="() => put(['search'])"><label class="flex items-center gap-3 text-sm"><Switch id="publicLogSearch" v-model="state.search" />{{ t('允许访客查询呼号') }}</label></NearSave>
          <NearSave inline :label="t('显示通联热力图')" :dirty="edits.dirty('map')" :save="() => put(['map'])"><label class="flex items-center gap-3 text-sm"><Switch id="publicLogMap" v-model="state.map" />{{ t('显示通联热力图') }}</label></NearSave>
          <Field :label="t('每页 QSO 数')" for="publicLogCount" :dirty="edits.dirty('count')" :save="() => put(['count'])">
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
    <p class="border-t pt-4 text-sm text-muted-foreground">{{ t('在 QRZ.com 或其他网站嵌入日志控件：') }}<RouterLink id="publicLogWidgetLink" :to="{ hash: '#tab-widgets' }" class="font-medium text-primary hover:underline">{{ t('设置 → 控件') }}</RouterLink></p>
  </SettingsCard>
</template>
