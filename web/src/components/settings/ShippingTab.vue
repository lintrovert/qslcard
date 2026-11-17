<script setup lang="ts">
// "Shipping": the owner's default return address, the map source for the received-cards map, and optional
// automatic tracking lookup (API keys are write-only). Loaded the first time the tab is shown.
import { reactive, watch } from 'vue'
import { Map as MapIcon, MapPinHouse, RefreshCw, Truck } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import Textarea from '@/components/ui/Textarea.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

const props = defineProps<{ active: boolean }>()
const owner = reactive({ ready: false, busy: false, address: '', status: '', error: false })
const map = reactive({ ready: false, busy: false, map_type: 'tianditu_c', tile_url: '', attribution: '', labels: false, status: '', error: false })
const tracking = reactive({ ready: false, busy: false, provider: 'none', interval: '12', key17: '', customer: '', key: '', key51: '', set17: false, setK100: false, set51: false, publicTracking: false, mode: 'manual', status: '', error: false })

async function loadOwner() {
  if (owner.busy) return
  owner.ready = false; owner.busy = true; owner.status = t('正在读取'); owner.error = false
  try { owner.address = (await api<{ return_address: string }>('/settings.php', { cache: 'no-store' })).return_address ?? ''; owner.ready = true; owner.status = '' }
  catch (error) { owner.status = (error as Error).message; owner.error = true }
  finally { owner.busy = false }
}
async function saveOwner() {
  if (!owner.ready || owner.busy) return
  owner.busy = true
  try {
    owner.address = (await api<{ return_address: string }>('/settings.php', { method: 'PUT', body: JSON.stringify({ return_address: owner.address.trim() }) })).return_address ?? ''
    owner.status = t('默认地址已保存'); owner.error = false
  } catch (error) { owner.status = (error as Error).message; owner.error = true }
  finally { owner.busy = false }
}

async function loadMap() {
  map.ready = false; map.status = t('正在读取'); map.error = false
  try {
    const s = await api<{ map_type: string; tile_url: string; attribution: string; show_labels: number | string }>('/map-settings.php', { cache: 'no-store' })
    Object.assign(map, { map_type: s.map_type, tile_url: s.tile_url, attribution: s.attribution, labels: Number(s.show_labels) === 1, ready: true, status: '' })
  } catch (error) { map.status = (error as Error).message; map.error = true }
}
async function saveMap() {
  if (!map.ready || map.busy) return
  map.busy = true
  try {
    const s = await api<{ tile_url: string }>('/map-settings.php', { method: 'PUT', body: JSON.stringify({ map_type: map.map_type, tile_url: map.tile_url.trim(), attribution: map.attribution.trim(), show_labels: map.labels }) })
    map.tile_url = s.tile_url; map.status = t('地图设置已保存'); map.error = false
  } catch (error) { map.status = (error as Error).message; map.error = true }
  finally { map.busy = false }
}

async function loadTracking() {
  try {
    const s = await api<{ provider: string; interval_hours: number; key_17track: boolean; key_kuaidi100: boolean; key_51tracking?: boolean; public_tracking?: boolean; auto_query?: boolean }>('/tracking.php?settings=1', { cache: 'no-store' })
    Object.assign(tracking, { provider: s.provider, interval: String(s.interval_hours), key17: '', customer: '', key: '', key51: '', set17: !!s.key_17track, setK100: !!s.key_kuaidi100, set51: !!s.key_51tracking, publicTracking: !!s.public_tracking, mode: s.auto_query ? 'auto' : 'manual', ready: true, error: false })
    tracking.status = s.provider === 'none' ? 'none' : s.auto_query ? 'auto' : 'manual'
  } catch (error) { tracking.status = (error as Error).message; tracking.error = true }
}
const trackingText = () => (tracking.status === 'none' ? t('当前未启用查询服务，不会向任何查询服务发送单号。')
  : tracking.status === 'auto' ? t('自动查询已启用，每 {0} 小时查询一次未完成的运单。', [tracking.interval])
  : tracking.status === 'manual' ? t('手动查询：只在管理员点“立即查询”或允许的访客打开签收页时查询，不会定时查询。') : tracking.status)
async function saveTracking() {
  if (!tracking.ready || tracking.busy) return
  const body: Record<string, unknown> = { provider: tracking.provider, interval_hours: Number(tracking.interval), public_tracking: tracking.publicTracking, auto_query: tracking.mode === 'auto' }
  // only typed keys are sent: keys of the other services (and an untouched one) stay as saved
  for (const [key, value] of [['17track_key', tracking.key17], ['kuaidi100_customer', tracking.customer], ['kuaidi100_key', tracking.key], ['51tracking_key', tracking.key51]] as const) if (value.trim()) body[key] = value.trim()
  tracking.busy = true; tracking.status = t('正在保存'); tracking.error = false
  try { await api('/tracking.php?settings=1', { method: 'PUT', body: JSON.stringify(body) }); await loadTracking() }
  catch (error) { tracking.status = (error as Error).message; tracking.error = true }
  finally { tracking.busy = false }
}

let loaded = false
watch(() => props.active, active => { if (active && !loaded) { loaded = true; void loadOwner(); void loadMap(); void loadTracking() } }, { immediate: true })
const keyHint = (set: boolean) => t(set ? '已设置，留空不修改' : '未设置')
</script>

<template>
  <div class="grid gap-5">
    <SettingsCard id="ownerSettings" collapsible open :title="t('户主回邮地址')" :description="t('寄送记录没有单独填写回邮地址时使用。')" :icon="MapPinHouse">
      <form id="ownerSettingsForm" class="grid gap-4" @submit.prevent="saveOwner">
        <Field :label="t('默认回邮地址')" for="defaultReturnAddress"><Textarea id="defaultReturnAddress" v-model="owner.address" rows="4" maxlength="2000" :disabled="!owner.ready || owner.busy" /></Field>
        <div class="flex flex-wrap gap-2">
          <Button id="saveOwnerSettings" type="submit" :disabled="!owner.ready || owner.busy">{{ t('保存默认地址') }}</Button>
          <Button id="reloadOwnerSettings" variant="ghost" :disabled="owner.busy" @click="loadOwner"><RefreshCw />{{ t('重新读取') }}</Button>
        </div>
        <StatusLine id="ownerSettingsStatus" :text="owner.status" :error="owner.error" />
      </form>
    </SettingsCard>

    <SettingsCard id="mapSettings" collapsible open :title="t('地图设置')" :description="t('“收到的 QSL”页面的地图底图。')" :icon="MapIcon">
      <form id="mapSettingsForm" class="grid gap-4" @submit.prevent="saveMap">
        <fieldset id="mapSettingsFields" :disabled="!map.ready || map.busy" class="grid gap-4 sm:grid-cols-2">
          <Field :label="t('地图源类型')" for="mapType">
            <NativeSelect id="mapType" v-model="map.map_type">
              <option value="tianditu_c">{{ t('天地图（经纬度 / c）') }}</option><option value="tianditu_w">{{ t('天地图（墨卡托 / w）') }}</option><option value="xyz">{{ t('自定义 XYZ（墨卡托）') }}</option>
            </NativeSelect>
          </Field>
          <Field :label="t('版权标注')" for="mapAttribution"><Input id="mapAttribution" v-model="map.attribution" maxlength="100" /></Field>
          <Field :label="t('地图服务地址')" for="mapTileUrl" class="sm:col-span-2"><Input id="mapTileUrl" v-model="map.tile_url" type="text" maxlength="2048" required spellcheck="false" class="font-mono text-xs" /></Field>
          <label class="flex items-center gap-2.5 text-sm sm:col-span-2"><input id="mapLabels" v-model="map.labels" type="checkbox" class="size-4 accent-primary">{{ t('显示天地图地名注记') }}</label>
          <div class="flex flex-wrap gap-2 sm:col-span-2">
            <Button type="submit">{{ t('保存地图设置') }}</Button>
            <Button id="mapSettingsReload" variant="ghost" :disabled="map.busy" @click="loadMap"><RefreshCw />{{ t('重新读取') }}</Button>
          </div>
        </fieldset>
        <StatusLine id="mapSettingsStatus" :text="map.status" :error="map.error" />
      </form>
    </SettingsCard>

    <SettingsCard id="trackingSettings" collapsible open :title="t('物流自动查询（可选）')" :icon="Truck">
      <p class="text-xs leading-relaxed text-muted-foreground">{{ t('默认不查询：填写承运商和单号，按需手动更新状态。如需在线查询，请自行注册 17TRACK（推荐）、快递100 或 51Tracking 并填写所选服务的 API 密钥；本站只把运单号发送给所选服务。各服务的密钥分别保存，切换服务不会清除。中国邮政平信无法在线查询。') }}</p>
      <form id="trackingSettingsForm" class="grid gap-4" @submit.prevent="saveTracking">
        <fieldset id="trackingSettingsFields" :disabled="!tracking.ready || tracking.busy" class="grid gap-4 sm:grid-cols-2">
          <Field :label="t('查询服务')" for="trackingProvider">
            <NativeSelect id="trackingProvider" v-model="tracking.provider"><option value="none">{{ t('不启用（手动）') }}</option><option value="17track">17TRACK</option><option value="kuaidi100">{{ t('快递100') }}</option><option value="51tracking">51Tracking</option></NativeSelect>
          </Field>
          <Field :label="t('查询方式')" for="trackingMode">
            <NativeSelect id="trackingMode" v-model="tracking.mode" :disabled="tracking.provider === 'none'">
              <option value="manual">{{ t('手动（仅管理员或允许的访客查询）') }}</option><option value="auto">{{ t('自动（定时查询未完成的运单）') }}</option>
            </NativeSelect>
          </Field>
          <Field :label="t('查询间隔（小时）')" for="trackingInterval"><Input id="trackingInterval" v-model="tracking.interval" type="number" min="1" max="168" required :disabled="tracking.provider === 'none' || tracking.mode !== 'auto'" /></Field>
          <!-- only the selected service's key fields; the others' saved keys are kept -->
          <Field v-if="tracking.provider === '17track'" :label="t('17TRACK API 密钥')" for="tracking17Key" class="sm:col-span-2"><Input id="tracking17Key" v-model="tracking.key17" type="password" autocomplete="new-password" maxlength="200" :placeholder="keyHint(tracking.set17)" /></Field>
          <template v-if="tracking.provider === 'kuaidi100'">
            <Field :label="t('快递100 customer')" for="trackingK100Customer"><Input id="trackingK100Customer" v-model="tracking.customer" type="password" autocomplete="new-password" maxlength="200" :placeholder="keyHint(tracking.setK100)" /></Field>
            <Field :label="t('快递100 key')" for="trackingK100Key"><Input id="trackingK100Key" v-model="tracking.key" type="password" autocomplete="new-password" maxlength="200" :placeholder="keyHint(tracking.setK100)" /></Field>
          </template>
          <Field v-if="tracking.provider === '51tracking'" :label="t('51Tracking API 密钥')" for="tracking51Key" class="sm:col-span-2"><Input id="tracking51Key" v-model="tracking.key51" type="password" autocomplete="new-password" maxlength="200" :placeholder="keyHint(tracking.set51)" /></Field>
          <label class="flex items-start gap-2.5 rounded-lg border bg-muted/40 px-3 py-2.5 text-sm leading-relaxed sm:col-span-2">
            <input id="trackingPublic" v-model="tracking.publicTracking" type="checkbox" class="mt-0.5 size-4 shrink-0 accent-primary">
            <span>{{ t('向访客开放物流查询') }}<span class="block text-xs text-muted-foreground">{{ t('开启：访客打开签收页时显示实时物流（每张卡每小时最多向查询服务查询一次）。关闭（默认）：只显示你在后台“立即查询”过的结果，并注明查询时间、不会实时更新；未查询过则不显示物流。你的物流备注不会显示给访客。') }}</span></span>
          </label>
          <div class="sm:col-span-2"><Button type="submit">{{ t('保存') }}</Button></div>
        </fieldset>
        <StatusLine id="trackingSettingsStatus" :text="trackingText()" :error="tracking.error" />
      </form>
    </SettingsCard>
  </div>
</template>
