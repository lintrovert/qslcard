<script setup lang="ts">
// Wavelog connection (own account, or another member's with ?owner= for the main administrator): current state,
// replace the configuration (needs explicit confirmation), read-only connection tests of the saved or the typed
// settings. Rules as the old public/integration.js.
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { Link2, PlugZap, RefreshCw, Save } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import WavelogFields from '@/components/WavelogFields.vue'
import SiteFeatureNote from '@/components/settings/SiteFeatureNote.vue'

interface State { mode: string; configured?: boolean; is_admin?: boolean }
interface Check { id: string; label: string; status: string; code: string; message: string }
const route = useRoute()
const owner = route.query.owner ? String(route.query.owner) : ''
const state = ref<State | null>(null), busy = ref(true), status = ref(''), confirmReplace = ref(false)
const checks = ref<Check[] | null>(null), heading = ref('')
const form = ref<InstanceType<typeof WavelogFields>>()

const modes: Record<string, string> = { none: '未配置', requested: '等待主管理员授权', own: '已配置独立 Wavelog', shared: '使用主管理员授权的 Wavelog', legacy: '使用已有服务器配置' }
const stateText = computed(() => state.value ? (owner ? t('账号 {0}：', [owner]) : '') + t(modes[state.value.mode] || state.value.mode) + t('。原凭据不回显。') : '')
const configured = computed(() => state.value?.configured === true)
const request = <T>(data?: Record<string, unknown>) => api<T>('/integration.php' + (!data && owner ? '?owner=' + encodeURIComponent(owner) : ''),
  data ? { method: 'POST', body: JSON.stringify({ ...data, ...(owner ? { owner } : {}) }) } : { cache: 'no-store' })

async function save() {
  if (busy.value) return
  busy.value = true; checks.value = null
  try {
    const next = await request<State>({ action: 'save', confirm_replace: confirmReplace.value, ...form.value!.read() })
    state.value = { ...state.value, ...next }; form.value!.reset(); confirmReplace.value = false; status.value = t('配置已保存')
  } catch (error) { status.value = (error as Error).message }
  finally { busy.value = false }
}
async function test(source: 'saved' | 'draft') {
  if (busy.value) return
  const draft = source === 'draft' ? form.value!.read() : null
  if (draft) {
    if (draft.mode !== 'own') { status.value = t('请先选择并填写自己的 Wavelog 配置。'); return }
    if (!form.value!.valid()) return
  }
  busy.value = true; checks.value = null; status.value = t('正在测试连接')
  try {
    const result = await request<{ ok: boolean; checks: Check[] }>({ action: 'test', source, ...(draft || {}) })
    checks.value = result.checks; heading.value = source === 'saved' ? '已保存配置的测试结果' : '当前填写的测试结果'
    status.value = t(result.ok ? (result.checks.some(c => c.status === 'warn') ? '连接检查通过，有注意事项。' : '连接检查通过。') : '连接检查未通过，请查看具体原因。')
  } catch (error) { status.value = (error as Error).message }
  finally { busy.value = false }
}
function edited() { checks.value = null; status.value = '' }
onMounted(async () => {
  try { state.value = await request<State>(); busy.value = false } catch (error) { status.value = (error as Error).message }
})
const names: Record<string, string> = { pass: '通过', fail: '失败', warn: '注意', skip: '未验证' }
const tones: Record<string, string> = { pass: 'bg-success/15 text-success', fail: 'bg-destructive/12 text-destructive', warn: 'bg-warning/18 text-warning', skip: 'bg-muted text-muted-foreground' }
const card = 'grid gap-4 rounded-xl border bg-card p-4 shadow-xs sm:p-5'
</script>

<template>
  <div class="mx-auto grid max-w-3xl grid-cols-[minmax(0,1fr)] gap-5">
    <SiteFeatureNote feature="wavelog_sync" />
    <section :class="card">
      <div class="flex flex-wrap items-center gap-3">
        <span :class="['grid size-10 shrink-0 place-items-center rounded-xl', configured ? 'bg-success/15 text-success' : 'bg-muted text-muted-foreground']"><Link2 class="size-5" /></span>
        <p id="integrationState" role="status" class="min-w-0 flex-1 text-sm font-medium [overflow-wrap:anywhere]">{{ stateText }}</p>
        <Button id="integrationTestSaved" variant="outline" class="h-auto min-h-10 whitespace-normal max-sm:w-full" :disabled="busy || !configured" @click="test('saved')"><RefreshCw /><span class="min-w-0">{{ t('测试已保存配置') }}</span></Button>
      </div>
    </section>

    <form id="integrationForm" :class="card" @submit.prevent="save">
      <h2 class="flex items-center gap-2 text-sm font-semibold"><PlugZap class="size-4 text-primary" />{{ t('更换 Wavelog 配置') }}</h2>
      <fieldset id="integrationFields" :disabled="busy" class="grid min-w-0 gap-4">
        <div id="integrationInputs"><WavelogFields ref="form" @edit="edited" /></div>
        <label class="flex items-center gap-2.5 rounded-lg border border-warning/40 bg-warning/8 px-3.5 py-2.5 text-sm">
          <input id="integrationConfirm" v-model="confirmReplace" type="checkbox" required class="size-4 accent-primary">{{ t('确认覆盖原配置') }}
        </label>
        <div class="flex flex-wrap gap-2">
          <Button type="submit"><Save />{{ t('保存配置') }}</Button>
          <Button id="integrationTestDraft" variant="outline" class="h-auto min-h-10 whitespace-normal" @click="test('draft')"><RefreshCw /><span class="min-w-0">{{ t('测试当前填写') }}</span></Button>
        </div>
      </fieldset>
    </form>

    <p id="integrationStatus" role="status" aria-live="polite" class="text-sm text-muted-foreground empty:hidden">{{ status }}</p>

    <section id="integrationTestResults" :hidden="!checks" :aria-busy="busy" :class="['connection-test-results', card]">
      <h2 id="integrationTestHeading" class="text-sm font-semibold">{{ t(heading || '连接测试') }}</h2>
      <ul id="integrationTestChecks" class="grid divide-y rounded-lg border">
        <li v-for="check in checks || []" :key="check.id" class="grid gap-1 px-3.5 py-3 text-sm">
          <div class="connection-check-heading flex flex-wrap items-center gap-2">
            <span :class="['connection-check-state rounded-full px-2 py-0.5 text-xs font-medium', names[check.status] ? check.status : 'skip', tones[check.status] || tones.skip]">{{ t(names[check.status] || '未知') }}</span>
            <strong class="font-medium">{{ t(check.label) }}</strong>
          </div>
          <p class="text-muted-foreground [overflow-wrap:anywhere]">{{ t(check.message) }}</p>
          <code class="text-xs text-muted-foreground">{{ check.code }}</code>
        </li>
      </ul>
    </section>

  </div>
</template>
