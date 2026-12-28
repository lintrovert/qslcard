<script setup lang="ts">
// Receipt confirmation from the link printed on a card: shows the shipment (and its tracking), lets the recipient
// confirm with an optional message, then shows the owner's return address when the owner still waits for a card.
import { computed, onMounted, ref } from 'vue'
import { CheckCircle2, ExternalLink, MailOpen, Truck } from 'lucide-vue-next'
import { language, t } from '@/lib/i18n'
import { publicApi, PublicError } from './publicApi'
import Field from '@/components/ui/Field.vue'
import Textarea from '@/components/ui/Textarea.vue'
import Button from '@/components/ui/Button.vue'

interface Tracking {
  carrier: string; carrier_name?: string; carrier_name_en?: string; carrier_names?: Record<string, string>; tracking_no?: string; url?: string; status?: string
  // live: the owner lets visitors see current tracking; otherwise this is the owner's last manual lookup (a snapshot)
  live?: boolean; updated_at?: string | null; events?: { occurred_at: string; description: string; location?: string }[]
}
interface Card { call_sign: string; record_no: string; sent_date?: string; status: string; received_date?: string | null; incoming_card_received?: boolean; item?: boolean; return_address?: string; tracking?: Tracking | null }

const token = new URLSearchParams(location.search).get('token') || ''
const card = ref<Card | null>(null), loadError = ref(''), message = ref(''), busy = ref(false), result = ref(''), failed = ref(false)

// Recipients are often abroad: carrier names and labels follow the page language.
const statuses: Record<string, string> = { in_transit: '运输中', delivered: '已投递', returned: '已退回', exception: '异常' }
const tracking = computed(() => {
  const info = card.value?.tracking
  if (!info) return null
  const carrier = info.carrier_names?.[language.value] || (language.value === 'zh' ? info.carrier_name : info.carrier_name_en)
  const status = info.status ? (statuses[info.status] ? t(statuses[info.status]) : info.status) : ''
  const lines = ([[t('承运商：'), carrier], [t(info.carrier === 'cn_letter' ? '条码：' : '单号：'), info.tracking_no], [t('状态：'), status]] as const)
    .filter(([, value]) => value).map(([label, value]) => label + value)
  const updated = info.updated_at ? info.updated_at.slice(0, 16) + ' UTC' : ''
  const note = info.live ? (updated ? t('物流信息更新于 {0}。', [updated]) : '') : updated ? t('以下为 {0} 查询的物流信息，不会实时更新，最新状态请自行查询。', [updated]) : t('物流信息不会实时更新，最新状态请自行查询。')
  return { heading: t('物流信息'), link: t('查看物流'), url: info.url || '', lines, note, snapshot: !info.live, events: info.events || [] }
})
const confirmed = computed(() => card.value?.status === 'received' && !!card.value.received_date)
// an item asks for no card in return
const showAddress = computed(() => confirmed.value && !card.value?.incoming_card_received && !card.value?.item)

async function call(options: RequestInit = {}) {
  return publicApi<Card>('public.php', { ...options, query: { token }, tenant: true })
}
onMounted(async () => {
  try {
    if (!token) throw new PublicError('确认链接缺少 token。', 400, {}, new Headers())
    card.value = await call()
    if (card.value.received_date) result.value = '已确认收件，谢谢。'
  } catch (error) { loadError.value = error instanceof PublicError ? error.source : '请求失败' }
})
async function submit() {
  if (busy.value || !card.value) return
  busy.value = true; failed.value = false
  try {
    card.value = await call({ method: 'POST', body: JSON.stringify({ visitor_message: message.value.trim() }) })
    result.value = '已确认收件，谢谢。'
  } catch (error) { failed.value = true; result.value = error instanceof PublicError ? error.source : '请求失败' }
  finally { busy.value = false }
}
const row = 'flex flex-wrap justify-between gap-x-4 gap-y-0.5 py-2 text-sm'
</script>

<template>
  <section class="mx-auto grid w-full max-w-lg gap-5">
    <div class="flex items-center gap-3">
      <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary"><MailOpen class="size-5.5" aria-hidden="true" /></span>
      <h1 class="text-2xl font-semibold tracking-tight">{{ t('确认收件') }}</h1>
    </div>

    <div id="publicSummary" class="rounded-2xl border bg-card p-5 shadow-sm">
      <p v-if="loadError" class="text-sm text-destructive">{{ t(loadError) }}</p>
      <template v-else-if="card">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
          <strong class="font-mono text-xl tracking-wide [overflow-wrap:anywhere]">{{ card.call_sign }}</strong>
          <span :class="['rounded-full px-2.5 py-0.5 text-xs font-medium', card.status === 'received' ? 'bg-success/12 text-success' : 'bg-primary/10 text-primary']">{{ t('当前状态：') }}{{ card.status === 'received' ? t('已收到') : t('等待确认') }}</span>
        </div>
        <div class="divide-y">
          <div :class="row"><span class="text-muted-foreground">{{ t('编号：') }}</span><span class="font-mono [overflow-wrap:anywhere]">{{ card.record_no }}</span></div>
          <div :class="row"><span class="text-muted-foreground">{{ t('寄出日期：') }}</span><span class="tabular-nums">{{ card.sent_date || '-' }}</span></div>
        </div>
      </template>
      <div v-else class="grid gap-2"><div class="h-5 w-1/2 animate-pulse rounded bg-muted" /><div class="h-4 w-3/4 animate-pulse rounded bg-muted" /></div>
    </div>

    <section id="trackingSection" :hidden="!tracking" class="rounded-2xl border bg-card p-5 shadow-sm">
      <h2 id="trackingHeading" class="mb-2 flex items-center gap-2 text-sm font-semibold"><Truck class="size-4 text-primary" aria-hidden="true" />{{ tracking?.heading }}</h2>
      <p id="trackingInfo" class="grid gap-1 text-sm [overflow-wrap:anywhere]"><span v-for="line in tracking?.lines || []" :key="line">{{ line }}</span></p>
      <p id="trackingNote" :hidden="!tracking?.note" :class="['mt-2 text-xs leading-relaxed', tracking?.snapshot ? 'text-warning' : 'text-muted-foreground']">{{ tracking?.note }}</p>
      <ol v-if="tracking?.events.length" id="trackingEvents" class="relative mt-3 ml-1.5 space-y-2.5 border-l pl-4">
        <li v-for="(event, index) in tracking.events" :key="index" class="relative text-sm [overflow-wrap:anywhere]">
          <span class="absolute top-1.5 -left-[21px] size-2 rounded-full bg-primary ring-4 ring-card" />
          <time class="block text-xs text-muted-foreground tabular-nums">{{ event.occurred_at.slice(0, 16) }} UTC</time>
          <span>{{ event.description }}<template v-if="event.location"> · {{ event.location }}</template></span>
        </li>
      </ol>
      <a id="trackingPublicLink" :hidden="!tracking?.url" :href="tracking?.url || undefined" target="_blank" rel="noopener noreferrer" class="mt-3 inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline">{{ tracking?.link }}<ExternalLink class="size-3.5" aria-hidden="true" /></a>
    </section>

    <form id="confirmForm" :hidden="!!loadError" class="grid gap-4 rounded-2xl border bg-card p-5 shadow-sm" @submit.prevent="submit">
      <Field :label="t('留言（可选）')" for="visitorMessage">
        <Textarea id="visitorMessage" v-model="message" rows="4" maxlength="2000" :placeholder="t('留下留言')" />
      </Field>
      <Button id="confirmButton" type="submit" size="lg" class="w-full" :disabled="!card || busy"><CheckCircle2 />{{ t(card?.received_date ? '更新留言' : '确认收件') }}</Button>
    </form>

    <p id="visitorResult" aria-live="polite" :class="['text-center text-sm font-medium empty:hidden', failed ? 'text-destructive' : 'text-success']">{{ result ? t(result) : '' }}</p>
    <section id="returnAddressSection" :hidden="!showAddress" aria-live="polite" class="rounded-2xl border border-primary/25 bg-primary/5 p-5">
      <h2 class="mb-2 text-sm font-semibold">{{ t('户主回邮地址') }}</h2>
      <p id="ownerReturnAddress" class="text-sm whitespace-pre-line [overflow-wrap:anywhere]">{{ showAddress ? card?.return_address || t('户主尚未设置回邮地址。') : '' }}</p>
    </section>
  </section>
</template>
