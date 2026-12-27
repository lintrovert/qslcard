<script setup lang="ts">
// 用户设置 → 第三方接口 → 拍照录卡: the service that reads photos of received cards (Qwen by default, or MiMo), how carefully it
// reads, this account's own API key (write-only) and a monthly limit. Not shown to accounts that cannot use it.
import { computed, reactive, ref, watch } from 'vue'
import { Camera, ExternalLink, PlugZap, Save } from 'lucide-vue-next'
import { ApiError } from '@/lib/api'
import { keyPages, loadScan, NOT_CONFIGURED, saveScan, testScan, type Provider, type ScanMode, type ScanState } from '@/lib/card-scan'
import { ensureThirdParty, NOT_AUTHORIZED } from '@/lib/agreement'
import { useEdits } from '@/lib/edits'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import NearSave from '@/components/ui/NearSave.vue'
import Switch from '@/components/ui/Switch.vue'
import SettingsCard from './SettingsCard.vue'
import SiteFeatureNote from './SiteFeatureNote.vue'
import StatusLine from './StatusLine.vue'

const props = defineProps<{ active: boolean }>()
const state = ref<ScanState | null>(null), refused = ref(false), busy = ref(''), status = ref(''), failed = ref(false)
const form = reactive({ enabled: false, provider: 'qwen' as Provider, mode: 'careful' as ScanMode, workspace: '', monthly_limit: '300', key: '' })
const edits = useEdits(form)
const saved = computed(() => state.value?.settings.providers[form.provider])
const modes: { value: ScanMode; label: string }[] = [{ value: 'fast', label: '快速' }, { value: 'careful', label: '准确（推荐）' }, { value: 'pro', label: '最强' }]
const sentTo: Record<Provider, string> = { qwen: '仅在点击“识别”后，照片才会发送到阿里云（北京）。', mimo: '仅在点击“识别”后，照片才会发送到小米 MiMo。' }
const usage = computed(() => state.value?.settings.usage)
const say = (text: string, error = false) => { status.value = text; failed.value = error }

function fill(next: ScanState, items?: string[]) {
  state.value = next; const s = next.settings
  edits.take({ enabled: s.enabled, provider: s.provider, mode: s.mode, workspace: s.workspace, monthly_limit: String(s.monthly_limit), key: '' }, items)
}
// the key is only sent when one was typed: an empty field keeps the saved one
const typed = (v = edits.values()) => ({ provider: v.provider, mode: v.mode, workspace: v.workspace.trim(), ...(v.key.trim() ? { key: v.key.trim() } : {}) })
// a key belongs to the service it was filled in for; switching on needs a key
const serviceItems = (...items: string[]) => (edits.dirty('provider') ? ['provider', 'key'] : items)
const enabledItems = () => ['enabled', ...(form.enabled && !state.value?.settings.providers[state.value.settings.provider]?.key ? ['provider', 'key'] : [])]

async function run(name: string, work: () => Promise<string>) {
  if (busy.value) return
  busy.value = name; say(t(name === 'test' ? '正在测试连接' : name === 'load' ? '正在读取' : '正在保存'))
  try { say(await work()) }
  catch (error) { if (name === 'load' && error instanceof ApiError && error.status === 403) refused.value = true; say((error as Error).message, true) }
  finally { busy.value = '' }
}
const load = () => run('load', async () => { fill(await loadScan()); return '' })
const authorized = async () => { if (!(await ensureThirdParty())) throw new Error(t(NOT_AUTHORIZED)) }
async function put(items?: string[]) {
  const v = edits.values(items)
  if (v.enabled) await authorized()
  fill(await saveScan({ enabled: v.enabled, monthly_limit: Number(v.monthly_limit), ...typed(v) }), items)
}
const save = () => run('save', async () => { await put(); return t('拍照录卡设置已保存') })
async function saveItems(items: string[]) {
  if (busy.value) return false
  busy.value = 'item'; say('')
  try { await put(items) } finally { busy.value = '' }
}
const test = () => run('test', async () => { await authorized(); return t('连接成功，密钥可用（{0} 毫秒）。', [(await testScan(typed())).ms]) })
function removeKey() {
  if (!confirm(t('删除已保存的 API 密钥？拍照录卡将同时关闭。'))) return
  void run('save', async () => { fill(await saveScan({ enabled: false, provider: form.provider, key: '' })); return t('密钥已删除，拍照录卡已关闭。') })
}
watch(() => props.active, active => { if (active && !state.value && !refused.value) void load() }, { immediate: true })
</script>

<template>
  <SettingsCard v-if="!refused" id="cardScanSettings" collapsible open :title="t('拍照录卡')" :description="t('拍摄收到的 QSL 卡，自动识别卡面内容并匹配日志中的 QSO，经你确认后登记收卡。')" :icon="Camera">
    <SiteFeatureNote feature="card_scan" />
    <p v-if="state && !state.configured" id="cardScanUnconfigured" class="rounded-lg border border-dashed px-3 py-2.5 text-sm leading-relaxed text-muted-foreground">{{ t(NOT_CONFIGURED) }}</p>
    <form id="cardScanForm" class="grid gap-4" @submit.prevent="save">
      <fieldset id="cardScanFields" :disabled="!state || !!busy" class="grid gap-4 sm:grid-cols-2">
        <NearSave inline class="sm:col-span-2" :label="t('开启拍照录卡')" :dirty="edits.dirty('enabled')" :save="() => saveItems(enabledItems())"><label class="flex items-center gap-3 text-sm font-medium"><Switch id="cardScanEnabled" v-model="form.enabled" :disabled="!state || !!busy || (!state.configured && !form.enabled)" />{{ t('开启拍照录卡') }}</label></NearSave>
        <Field :label="t('识别服务')" for="cardScanProvider" :dirty="edits.dirty('provider')" :save="() => saveItems(serviceItems())">
          <NativeSelect id="cardScanProvider" v-model="form.provider" @change="form.key = ''">
            <option value="qwen">{{ t('千问（阿里云百炼，北京）') }}</option><option value="mimo">{{ t('小米 MiMo') }}</option>
          </NativeSelect>
        </Field>
        <Field :label="t('识别方式')" for="cardScanMode" :hint="t('越准确越慢，费用也越高')" :dirty="edits.dirty('mode')" :save="() => saveItems(['mode'])">
          <NativeSelect id="cardScanMode" v-model="form.mode">
            <option v-for="mode in modes" :key="mode.value" :value="mode.value">{{ t(mode.label) }}{{ saved ? ` · ${saved.models[mode.value]}` : '' }}</option>
          </NativeSelect>
        </Field>
        <div class="grid gap-1.5 sm:col-span-2">
          <Field :label="t('API 密钥')" for="cardScanKey" :dirty="edits.dirty('key')" :save="() => saveItems(serviceItems('key'))">
            <Input id="cardScanKey" v-model="form.key" type="password" autocomplete="new-password" maxlength="200" class="font-mono" :placeholder="t(saved?.key ? '已设置，留空不修改' : '未设置')" />
          </Field>
          <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
            <a id="cardScanKeyPage" :href="keyPages[form.provider]" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 font-medium text-primary hover:underline">{{ t('如何获取密钥') }}<ExternalLink class="size-3" /></a>
            <button v-if="saved?.key" id="cardScanRemoveKey" type="button" class="font-medium text-destructive hover:underline disabled:opacity-50" @click="removeKey">{{ t('删除已保存的密钥') }}</button>
          </div>
        </div>
        <Field v-if="form.provider === 'qwen'" :label="t('业务空间 ID（选填）')" for="cardScanWorkspace" :hint="t('填写后使用阿里云推荐的专用地址；留空使用通用地址')" :dirty="edits.dirty('workspace')" :save="() => saveItems(['workspace'])">
          <Input id="cardScanWorkspace" v-model="form.workspace" maxlength="63" autocomplete="off" spellcheck="false" class="font-mono" />
        </Field>
        <Field :label="t('每月识别上限（次）')" for="cardScanLimit" :hint="t('达到上限后，本月停止识别')" :dirty="edits.dirty('monthly_limit')" :save="() => saveItems(['monthly_limit'])">
          <Input id="cardScanLimit" v-model="form.monthly_limit" type="number" min="1" max="5000" required />
        </Field>
        <p v-if="usage" id="cardScanUsage" class="text-xs text-muted-foreground tabular-nums sm:col-span-2">{{ t('本月已识别 {0} 次，用量 {1} token。', [usage.scans, (usage.prompt_tokens + usage.completion_tokens).toLocaleString('en-US')]) }}</p>
        <p id="cardScanPrivacy" class="rounded-lg border bg-muted/40 px-3 py-2.5 text-xs leading-relaxed text-muted-foreground sm:col-span-2">
          {{ t(sentTo[form.provider]) }}{{ t('照片的拍摄地点等附加信息在发送前移除，卡面上的姓名和地址随照片发送。费用由服务商从你的账号中扣除。') }}
        </p>
        <div class="flex flex-wrap gap-2 sm:col-span-2">
          <Button id="cardScanSave" type="submit"><Save />{{ t('保存') }}</Button>
          <Button id="cardScanTest" variant="outline" :disabled="!form.key.trim() && !saved?.key" @click="test"><PlugZap />{{ t('测试连接') }}</Button>
        </div>
      </fieldset>
      <StatusLine id="cardScanStatus" :text="status" :error="failed" />
    </form>
  </SettingsCard>
</template>
