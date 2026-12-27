<script setup lang="ts">
// 用户设置 → 第三方接口 → 物流自动查询: the optional look-up service for tracking numbers (API keys are write-only).
import { onMounted, reactive } from 'vue'
import { Truck } from 'lucide-vue-next'
import { ensureThirdParty, NOT_AUTHORIZED } from '@/lib/agreement'
import { api } from '@/lib/api'
import { useEdits } from '@/lib/edits'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import NearSave from '@/components/ui/NearSave.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

const tracking = reactive({ ready: false, busy: false, provider: 'none', interval: '12', key17: '', customer: '', key: '', key51: '', set17: false, setK100: false, set51: false, publicTracking: false, mode: 'manual', status: '', error: false })
const edits = useEdits(tracking, ['provider', 'interval', 'key17', 'customer', 'key', 'key51', 'publicTracking', 'mode'])
// a service goes with the keys typed for it: it cannot be chosen without them
const serviceItems = () => ['provider', ...({ '17track': ['key17'], kuaidi100: ['customer', 'key'], '51tracking': ['key51'] }[tracking.provider] || [])]

async function loadTracking(items?: string[]) {
  try {
    const s = await api<{ provider: string; interval_hours: number; key_17track: boolean; key_kuaidi100: boolean; key_51tracking?: boolean; public_tracking?: boolean; auto_query?: boolean }>('/tracking.php?settings=1', { cache: 'no-store' })
    edits.take({ provider: s.provider, interval: String(s.interval_hours), key17: '', customer: '', key: '', key51: '', publicTracking: !!s.public_tracking, mode: s.auto_query ? 'auto' : 'manual' }, items)
    Object.assign(tracking, { set17: !!s.key_17track, setK100: !!s.key_kuaidi100, set51: !!s.key_51tracking, ready: true, error: false })
    tracking.status = s.provider === 'none' ? 'none' : s.auto_query ? 'auto' : 'manual'
  } catch (error) { tracking.status = (error as Error).message; tracking.error = true }
}
const trackingText = () => (tracking.status === 'none' ? t('当前未启用查询服务，不向外部发送单号。')
  : tracking.status === 'auto' ? t('自动查询已启用，每 {0} 小时查询一次未完成的运单。', [edits.saved.value?.interval])
  : tracking.status === 'manual' ? t('手动查询：仅在管理员点击“立即查询”或获准的访客打开签收页时查询，不定时查询。') : tracking.status)
/** Everything as filled in, or only these items. */
async function put(items?: string[]) {
  if (!tracking.ready || tracking.busy) return false
  const v = edits.values(items)
  const body: Record<string, unknown> = { provider: v.provider, interval_hours: Number(v.interval), public_tracking: v.publicTracking, auto_query: v.mode === 'auto' }
  // only typed keys are sent: keys of the other services (and an untouched one) stay as saved
  for (const [key, value] of [['17track_key', v.key17], ['kuaidi100_customer', v.customer], ['kuaidi100_key', v.key], ['51tracking_key', v.key51]] as const) if (value.trim()) body[key] = value.trim()
  if (v.provider !== 'none' && !(await ensureThirdParty())) throw new Error(t(NOT_AUTHORIZED))
  tracking.busy = true
  if (!items) { tracking.status = t('正在保存'); tracking.error = false }
  try { await api('/tracking.php?settings=1', { method: 'PUT', body: JSON.stringify(body) }); await loadTracking(items); return true }
  finally { tracking.busy = false }
}
async function saveTracking() {
  try { await put() } catch (error) { tracking.status = (error as Error).message; tracking.error = true }
}
const keyHint = (set: boolean) => t(set ? '已设置，留空不修改' : '未设置')
onMounted(() => loadTracking())
</script>

<template>
  <SettingsCard id="trackingSettings" collapsible open :title="t('物流自动查询（可选）')" :icon="Truck">
    <p class="text-xs leading-relaxed text-muted-foreground">{{ t('默认不查询，由你填写承运商和单号并手动更新状态。如需在线查询，请自行注册 17TRACK（推荐）、快递100 或 51Tracking，并填写所选服务的 API 密钥；本站仅向所选服务发送运单号。各服务的密钥分别保存，切换服务不会清除。中国邮政平信无法在线查询。') }}</p>
    <form id="trackingSettingsForm" class="grid gap-4" @submit.prevent="saveTracking">
      <fieldset id="trackingSettingsFields" :disabled="!tracking.ready || tracking.busy" class="grid gap-4 sm:grid-cols-2">
        <Field :label="t('查询服务')" for="trackingProvider" :dirty="edits.dirty('provider')" :save="() => put(serviceItems())">
          <NativeSelect id="trackingProvider" v-model="tracking.provider"><option value="none">{{ t('不启用（手动）') }}</option><option value="17track">17TRACK</option><option value="kuaidi100">{{ t('快递100') }}</option><option value="51tracking">51Tracking</option></NativeSelect>
        </Field>
        <Field :label="t('查询方式')" for="trackingMode" :dirty="edits.dirty('mode')" :save="() => put(['mode'])">
          <NativeSelect id="trackingMode" v-model="tracking.mode" :disabled="tracking.provider === 'none'">
            <option value="manual">{{ t('手动（仅管理员或允许的访客查询）') }}</option><option value="auto">{{ t('自动（定时查询未完成的运单）') }}</option>
          </NativeSelect>
        </Field>
        <Field :label="t('查询间隔（小时）')" for="trackingInterval" :dirty="edits.dirty('interval')" :save="() => put(['interval'])"><Input id="trackingInterval" v-model="tracking.interval" type="number" min="1" max="168" required :disabled="tracking.provider === 'none' || tracking.mode !== 'auto'" /></Field>
        <!-- only the selected service's key fields; the others' saved keys are kept -->
        <Field v-if="tracking.provider === '17track'" :label="t('17TRACK API 密钥')" for="tracking17Key" class="sm:col-span-2" :dirty="edits.dirty('key17')" :save="() => put(['key17'])"><Input id="tracking17Key" v-model="tracking.key17" type="password" autocomplete="new-password" maxlength="200" :placeholder="keyHint(tracking.set17)" /></Field>
        <template v-if="tracking.provider === 'kuaidi100'">
          <Field :label="t('快递100 customer')" for="trackingK100Customer" :dirty="edits.dirty('customer')" :save="() => put(['customer'])"><Input id="trackingK100Customer" v-model="tracking.customer" type="password" autocomplete="new-password" maxlength="200" :placeholder="keyHint(tracking.setK100)" /></Field>
          <Field :label="t('快递100 key')" for="trackingK100Key" :dirty="edits.dirty('key')" :save="() => put(['key'])"><Input id="trackingK100Key" v-model="tracking.key" type="password" autocomplete="new-password" maxlength="200" :placeholder="keyHint(tracking.setK100)" /></Field>
        </template>
        <Field v-if="tracking.provider === '51tracking'" :label="t('51Tracking API 密钥')" for="tracking51Key" class="sm:col-span-2" :dirty="edits.dirty('key51')" :save="() => put(['key51'])"><Input id="tracking51Key" v-model="tracking.key51" type="password" autocomplete="new-password" maxlength="200" :placeholder="keyHint(tracking.set51)" /></Field>
        <NearSave class="items-center sm:col-span-2" :label="t('向访客开放物流查询')" :dirty="edits.dirty('publicTracking')" :save="() => put(['publicTracking'])"><label class="flex items-start gap-2.5 rounded-lg border bg-muted/40 px-3 py-2.5 text-sm leading-relaxed">
          <input id="trackingPublic" v-model="tracking.publicTracking" type="checkbox" class="mt-0.5 size-4 shrink-0 accent-primary">
          <span>{{ t('向访客开放物流查询') }}<span class="block text-xs text-muted-foreground">{{ t('开启后，访客打开签收页时显示实时物流，每张卡片每小时最多查询一次。关闭时（默认）仅显示后台“立即查询”的结果及查询时间，不实时更新；未查询过则不显示物流。物流备注不向访客显示。') }}</span></span>
        </label></NearSave>
        <div class="sm:col-span-2"><Button type="submit">{{ t('保存') }}</Button></div>
      </fieldset>
      <StatusLine id="trackingSettingsStatus" :text="trackingText()" :error="tracking.error" />
    </form>
  </SettingsCard>
</template>
