<script setup lang="ts">
// Settings → Site: this account's Public Log (/log?station=CALL) — on / off and what visitors see. The Public Log box
// for other sites (/widgets/log/CALL) has its own switch, size and code under 控件 and shows what is set here.
// It can only be switched on while public logs are allowed site-wide; the system administrator has that switch here
// too (the same one as in 系统设置 → 系统功能), so both are set in one place.
import { computed, onMounted, reactive } from 'vue'
import { RouterLink } from 'vue-router'
import { BookOpenText } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { site } from '@/lib/site'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import Switch from '@/components/ui/Switch.vue'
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
// site-wide switch (system administrator only; the server refuses anyone else)
const global = reactive({ busy: false })
async function allowAll(on: boolean) {
  if (global.busy) return
  global.busy = true
  try {
    await api('/platform.php', { method: 'POST', body: JSON.stringify({ action: 'public_log', enabled: on }) })
    await load()
    state.status = t(on ? '已允许开放公开日志' : '已关闭全站公开日志'); state.error = false
  } catch (error) { state.status = (error as Error).message; state.error = true; await load().catch(() => {}) }
  finally { global.busy = false }
}

const pageUrl = computed(() => `${location.origin}/log?${state.tenant && !state.station ? 'tenant=' + state.tenant : 'station=' + encodeURIComponent(state.station)}`)
</script>

<template>
  <SettingsCard id="publicLogSettings" :hidden="site.wavelog_available === false" :title="t('公开日志')" :description="t('让访客查看你的通联日志：统计、最近 QSO、呼号查询和网格地图。不会公开对方姓名、QTH、备注或完整网格。')" :icon="BookOpenText">
    <div v-if="state.ready && !site.tenant_id" id="publicLogGlobal" class="grid gap-1 rounded-lg border border-dashed px-3 py-2.5">
      <label class="flex items-center gap-3 text-sm font-medium"><Switch id="publicLogAllowAll" :model-value="state.allowed" :disabled="global.busy" @update:model-value="allowAll" />{{ t('允许开放公开日志') }}</label>
      <p class="text-xs leading-relaxed text-muted-foreground">{{ t('全站开关，本站和所有成员共用：关闭会立即关闭所有公开日志。') }}</p>
    </div>
    <p v-else-if="state.ready && !state.allowed" id="publicLogNotAllowed" class="rounded-lg border border-dashed px-3 py-2 text-sm text-muted-foreground">{{ t('系统管理员尚未允许公开日志，暂时不能开启。') }}</p>
    <p v-if="state.ready && !state.configured" class="text-sm text-muted-foreground">{{ t('尚未连接 Wavelog，公开日志暂无数据。') }}</p>
    <form id="publicLogForm" @submit.prevent="save">
      <fieldset :disabled="!state.ready || state.busy" class="grid gap-4">
        <label class="flex items-center gap-3 text-sm font-medium"><Switch id="publicLogEnabled" v-model="state.enabled" :disabled="!state.allowed && !state.enabled" />{{ t('开放公开日志') }}</label>
        <div class="grid gap-3 sm:grid-cols-2">
          <label class="flex items-center gap-3 text-sm"><Switch id="publicLogTime" v-model="state.showTime" />{{ t('显示通联时间（时:分）') }}</label>
          <label class="flex items-center gap-3 text-sm"><Switch id="publicLogSearch" v-model="state.search" />{{ t('允许访客查询呼号') }}</label>
          <label class="flex items-center gap-3 text-sm"><Switch id="publicLogMap" v-model="state.map" />{{ t('显示通联热力图') }}</label>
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
    <p class="border-t pt-4 text-sm text-muted-foreground">{{ t('在 QRZ.com 或其他网站嵌入日志控件：') }}<RouterLink id="publicLogWidgetLink" :to="{ hash: '#tab-widgets' }" class="font-medium text-primary hover:underline">{{ t('设置 → 控件') }}</RouterLink></p>
  </SettingsCard>
</template>
