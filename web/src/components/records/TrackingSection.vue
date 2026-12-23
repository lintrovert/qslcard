<script setup lang="ts">
// Tracking: carrier (detected from the number), number, status, history and an on-demand lookup when enabled.
import { computed, onMounted, ref } from 'vue'
import { ExternalLink, RefreshCw } from 'lucide-vue-next'
import { ensureThirdParty, NOT_AUTHORIZED } from '@/lib/agreement'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { carrierName, detectCarrier, loadTracking, tracking, trackingStatuses, type TrackingDraft } from '@/lib/records'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'

interface TrackingData {
  carrier?: string; tracking_no?: string; custom_url?: string; status?: string; url?: string
  last_checked_at?: string; check_error?: string; events?: { occurred_at: string; description: string; location?: string }[]
}
const draft = defineModel<TrackingDraft>({ required: true })
// beforeRefresh: lets a caller save a changed number first, so the lookup is for what is shown (false = stop)
const props = defineProps<{ cardId: number | null; disabled?: boolean; beforeRefresh?: () => Promise<boolean> }>()
const saved = ref<TrackingData | null>(null)
const message = ref('')
const detected = ref('')
const checking = ref(false)

function show(data: TrackingData | null) {
  saved.value = data
  Object.assign(draft.value, { carrier: data?.carrier || tracking.defaultCarrier, tracking_no: data?.tracking_no || '', custom_url: data?.custom_url || '', status: data?.status || 'in_transit', note: '' })
  detected.value = ''
}
defineExpose({ show, saved })
onMounted(async () => {
  await loadTracking()
  show(null)
  if (!props.cardId) return
  try {
    const data = await api<{ auto?: boolean; tracking: TrackingData | null }>(`/tracking.php?card_id=${encodeURIComponent(props.cardId)}`)
    tracking.auto = !!data.auto
    show(data.tracking)
  } catch (error) { message.value = (error as Error).message }
})
function onNumber() {
  const code = detectCarrier(draft.value.tracking_no)
  if (code && code !== draft.value.carrier) { draft.value.carrier = code; detected.value = code }
}
const canRefresh = computed(() => tracking.auto && props.cardId && draft.value.tracking_no.trim() && draft.value.carrier !== 'cn_letter')
const lastChecked = computed(() => saved.value?.last_checked_at ? t('上次查询 {0}', [saved.value.last_checked_at + ' UTC']) + (saved.value.check_error ? ' · ' + t(saved.value.check_error) : '') : '')
async function refresh() {
  if (!(await ensureThirdParty())) { message.value = t(NOT_AUTHORIZED); return }
  checking.value = true; message.value = t('正在查询')
  try {
    if (props.beforeRefresh && !(await props.beforeRefresh())) { message.value = ''; return }
    show((await api<{ tracking: TrackingData }>('/tracking.php', { method: 'POST', body: JSON.stringify({ action: 'refresh', card_id: props.cardId }) })).tracking); message.value = ''
  } catch (error) { message.value = (error as Error).message }
  finally { checking.value = false }
}
</script>

<template>
  <fieldset id="trackingFields" class="grid gap-4" :disabled="disabled">
    <div class="grid gap-4 sm:grid-cols-3">
      <Field :label="t('承运商')" for="trackingCarrier">
        <NativeSelect id="trackingCarrier" v-model="draft.carrier" @change="detected = ''">
          <option v-for="c in tracking.carriers.length ? tracking.carriers : [{ code: 'cn_letter', name: '中国邮政平信' }]" :key="c.code" :value="c.code">{{ t(c.name) }}</option>
        </NativeSelect>
      </Field>
      <Field :label="draft.carrier === 'cn_letter' ? t('平信条码（选填）') : t('运单号')" for="trackingNo">
        <Input id="trackingNo" v-model="draft.tracking_no" maxlength="64" autocomplete="off" spellcheck="false" autocapitalize="characters" class="font-mono uppercase" @input="onNumber" />
      </Field>
      <Field :label="t('物流状态')" for="trackingStatus">
        <NativeSelect id="trackingStatus" v-model="draft.status">
          <option v-for="(label, code) in trackingStatuses" :key="code" :value="code">{{ t(label) }}</option>
        </NativeSelect>
      </Field>
    </div>
    <p v-if="detected" id="trackingDetected" class="-mt-2 text-xs text-primary" role="status">{{ t('已按单号识别为 {0}', [carrierName(detected)]) }}</p>
    <Field v-if="draft.carrier === 'other'" :label="t('查询链接（用 {no} 代表单号）')" for="trackingCustomUrl">
      <Input id="trackingCustomUrl" v-model="draft.custom_url" type="url" maxlength="500" placeholder="https://example.com/track?no={no}" />
    </Field>
    <Field :label="t('物流备注（选填，记入物流记录）')" for="trackingNote">
      <Input id="trackingNote" v-model="draft.note" maxlength="300" />
    </Field>
    <div v-if="saved?.url || canRefresh" class="flex flex-wrap gap-2">
      <Button v-if="saved?.url" id="trackingLink" as="a" variant="outline" size="sm" :href="saved.url" target="_blank" rel="noopener noreferrer"><ExternalLink />{{ t('打开物流查询') }}</Button>
      <Button v-if="canRefresh" id="trackingRefresh" variant="outline" size="sm" :disabled="checking" @click="refresh"><RefreshCw :class="checking && 'animate-spin'" />{{ t('立即查询') }}</Button>
    </div>
    <p v-if="message || lastChecked" id="trackingCheck" class="text-xs text-muted-foreground" role="status">{{ message || lastChecked }}</p>
    <ol v-if="saved?.events?.length" id="trackingEvents" class="relative ml-1.5 space-y-3 border-l pl-4">
      <li v-for="(event, index) in saved.events" :key="index" class="relative text-sm">
        <span class="absolute top-1.5 -left-[21px] size-2 rounded-full bg-primary ring-4 ring-background" />
        <time class="block text-xs text-muted-foreground tabular-nums">{{ event.occurred_at.slice(0, 16) }} UTC</time>
        <span>{{ event.description }}<template v-if="event.location"> · {{ event.location }}</template></span>
      </li>
    </ol>
  </fieldset>
</template>
