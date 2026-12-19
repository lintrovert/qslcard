<script setup lang="ts">
// A request's details (卡片寄送 → 详情): its QSO from the log, the recipient, the visitor's message, and the call sign's
// other QSOs, which can be ticked to go in the same envelope, either on one card listing them all or a card each.
// The review buttons sit at the bottom: approve / decline, and for a declined request restore to review, approve or
// delete (deleting also removes the request in Wavelog). Other QSOs in an envelope follow the request.
import { computed, ref } from 'vue'
import { Check, Inbox, Mail, MessageSquareText, Pencil, RadioTower, RotateCcw, Save, Trash2, X } from 'lucide-vue-next'
import { languages, t } from '@/lib/i18n'
import { detailAction, flowNames, requestDetails, type DetailAction, type DetailQso, type RelatedQso, type RequestDetails, type ShipmentCard } from '@/lib/shipments'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'

const emit = defineEmits<{ changed: []; edit: [card: ShipmentCard] }>()
const open = ref(false), loading = ref(false), busy = ref(''), error = ref(''), notice = ref('')
const details = ref<RequestDetails | null>(null)
const picked = ref(new Set<number>()), cards = ref<'one' | 'each'>('one')
let row: ShipmentCard | null = null, version = 0

async function show(card: ShipmentCard) {
  row = card; details.value = null; notice.value = ''; open.value = true
  await reload()
}
/** Reads the details again (after an edit elsewhere); unsaved ticks are dropped. */
async function reload() {
  if (!row?.plan) return
  const mine = ++version
  loading.value = true; error.value = ''
  try {
    const data = await requestDetails(row.plan.id)
    if (mine !== version) return
    details.value = data
    picked.value = new Set(data.related.filter(q => q.member).map(q => q.qso_id)); cards.value = data.bundle_cards
  } catch (err) { if (mine === version) { details.value = null; error.value = (err as Error).message } }
  finally { if (mine === version) loading.value = false }
}
const refresh = () => { if (open.value) void reload() }
defineExpose({ show, refresh })

const plan = computed(() => details.value?.plan)
const stage = computed(() => {
  const p = plan.value
  if (!p) return ''
  if (details.value?.card?.status === 'received') return 'received'
  return p.replied ? 'sent' : p.approval === 'pending' ? 'review' : p.approval === 'declined' ? 'declined' : 'pending'
})
const tone = computed(() => ({ review: 'warning', pending: 'neutral', sent: 'info', received: 'success', declined: 'danger' } as const)[stage.value as 'review'] || 'neutral')
const origins: Record<string, string> = { receipt: '收卡回卡', eqsl: 'eQSL 申请', eyeball: 'Eyeball 申请', request: 'QSL 申请', both: 'QSL 申请', extra: '一并发卡' }
const originName = (origin?: string) => t(origins[origin || ''] || 'QSL 申请')
const languageName = (code?: string) => languages.find(item => item.code === code)?.label || code || ''
const isRequest = computed(() => ['request', 'both', 'eyeball'].includes(plan.value?.origin || ''))

// ---- the envelope ----
const editable = computed(() => !!plan.value && !plan.value.replied && !busy.value)
const eyeball = computed(() => !details.value?.qso)
const members = computed(() => new Set((details.value?.related || []).filter(q => q.member).map(q => q.qso_id)))
const changed = computed(() => {
  if (!details.value) return false
  if (picked.value.size !== members.value.size || [...picked.value].some(id => !members.value.has(id))) return true
  return picked.value.size > 0 && cards.value !== details.value.bundle_cards
})
const sameStation = (q: DetailQso) => q.station_id === plan.value?.station_id
  || (!!q.station_callsign && q.station_callsign.toUpperCase() === (details.value?.station_callsign || '').toUpperCase())
/** Why a ticked QSO cannot be listed on the request's one card ('' = it can). */
const oneCardProblem = (q: RelatedQso) => (cards.value !== 'one' ? '' : q.card ? t('已有卡片记录，只能每个 QSO 一张卡') : !sameStation(q) ? t('其他电台呼号，只能每个 QSO 一张卡') : '')
const blocks: Record<string, string> = { sent: '已寄出', bundled: '已并入另一申请', lead: '已带有一并发卡的 QSO', forbidden: '没有申请审核权限', call: '呼号不同' }
const blocked = (q: RelatedQso) => (!q.member && q.block ? t(blocks[q.block] || q.block) : '')
const canTick = (q: RelatedQso) => editable.value && !blocked(q) && (picked.value.has(q.qso_id) || !oneCardProblem(q))
function tick(q: RelatedQso, on: boolean) {
  const next = new Set(picked.value)
  if (on) next.add(q.qso_id); else next.delete(q.qso_id)
  picked.value = next
}
const related = computed(() => [...(details.value?.related || [])].sort((a, b) => (a.time < b.time ? 1 : a.time > b.time ? -1 : 0)))
const selectable = computed(() => related.value.some(q => !blocked(q)))
const problems = computed(() => related.value.filter(q => picked.value.has(q.qso_id) && oneCardProblem(q)).length)
const bundle = () => ({ cards: eyeball.value ? 'each' as const : cards.value, qsos: [...picked.value] })

/** Short state of a QSO of the call sign: in this envelope, its own request, mailed, received. */
function qsoState(q: RelatedQso): string[] {
  const parts: string[] = []
  if (q.member) parts.push(t('在本信封中'))
  else if (q.plan) {
    const kind = q.plan.origin === 'receipt' ? '收卡待回卡' : q.plan.origin === 'eqsl' ? 'eQSL 回卡' : q.plan.origin === 'extra' ? '已并入另一申请' : '另有申请'
    const review = q.plan.approval === 'pending' ? '待审核' : q.plan.approval === 'declined' ? '未同意' : ''
    parts.push(t(kind) + (review && q.plan.origin !== 'extra' ? t('（{0}）', [t(review)]) : ''))
  }
  if (q.qsl_sent === 'Y') parts.push(q.qsl_sent_date ? t('已寄卡 {0}', [q.qsl_sent_date]) : t('已寄卡'))
  else if (q.qsl_sent === 'R' || q.qsl_sent === 'Q') parts.push(t('Wavelog 已排队'))
  if (q.qsl_rcvd === 'Y' || q.qsl_rcvd === 'V') parts.push(t('已收到对方卡'))
  if (q.card) parts.push(t('卡片 {0}', [q.card.record_no]))
  if (q.member && q.plan?.sync_status === 'failed') parts.push(t('同步失败：{0}', [q.plan.sync_error]))
  return parts
}
const freq = (q: DetailQso) => (q.freq ? (q.freq_rx ? `${q.freq} / ${q.freq_rx}` : q.freq) : '')
const mode = (q: DetailQso) => [q.mode, q.submode && q.submode !== q.mode ? q.submode : ''].filter(Boolean).join(' · ')
const sentState = (q: DetailQso) => (q.qsl_sent === 'Y' ? (q.qsl_sent_date ? t('已寄卡 {0}', [q.qsl_sent_date]) : t('已寄卡')) : q.qsl_sent === 'R' || q.qsl_sent === 'Q' ? t('Wavelog 已排队') : t('未寄卡'))
const rcvdState = (q: DetailQso) => (q.qsl_rcvd === 'Y' || q.qsl_rcvd === 'V' ? (q.qsl_rcvd_date ? t('已收到 {0}', [q.qsl_rcvd_date]) : t('已收到')) : t('未收到'))

// ---- actions ----
const confirms: Record<DetailAction, string> = {
  approve: '同意申请并加入待寄出？', decline: '不同意此申请？', restore: '恢复为待审核？', bundle: '', delete: '',
}
const done: Record<DetailAction, string> = { approve: '已同意', decline: '已设为未同意', restore: '已恢复待审核', bundle: '一并发卡已保存', delete: '' }
async function act(action: DetailAction) {
  const current = details.value
  if (!current || busy.value) return
  if (action === 'delete') {
    if (!confirm(t('删除 {0} 的这条申请？Wavelog 中的申请也会一并删除，无法恢复。', [current.plan.call_sign]))) return
  } else if (confirms[action] && !confirm(t(confirms[action]))) return
  // ticks travel with 同意 and 保存; any other button leaves them unsaved
  const withBundle = action === 'bundle' || (action === 'approve' && changed.value)
  if (!withBundle && changed.value && action !== 'delete' && !confirm(t('一并发卡的勾选尚未保存，继续将放弃这些更改。'))) return
  busy.value = action; error.value = ''; notice.value = ''
  try {
    await detailAction(current.plan, action, withBundle ? bundle() : undefined)
    emit('changed')
    if (action === 'delete') { open.value = false; return }
    await reload()
    notice.value = t(done[action])
  } catch (err) { error.value = (err as Error).message }
  finally { busy.value = '' }
}
// the recipient is edited in the usual window, with the plan as just read (its current revision)
const editAddress = () => { if (row && details.value) emit('edit', { ...row, plan: details.value.plan }) }
const cell = 'grid gap-0.5'
const label = 'text-xs text-muted-foreground'
</script>

<template>
  <NativeDialog id="requestDetailDialog" v-model:open="open" size="lg" :title="t('申请详情')" close-id="requestDetailX">
    <template #title>
      <span class="flex min-w-0 items-center gap-2">
        <span class="truncate font-mono tracking-wide">{{ plan?.call_sign || row?.call_sign }}</span>
        <Badge v-if="stage" id="requestDetailStage" :tone="tone">{{ t(flowNames[stage] || stage) }}</Badge>
      </span>
    </template>
    <div class="grid gap-5 text-sm" :aria-busy="loading">
      <p v-if="loading && !details" class="text-muted-foreground">{{ t('正在读取') }}</p>
      <template v-if="details && plan">
        <!-- what the request is -->
        <p id="requestDetailMeta" class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-muted-foreground">
          <span>{{ originName(plan.origin) }} · {{ t('申请 #{0}', [plan.id]) }}</span>
          <span v-if="plan.created_at">{{ t('生成 {0}', [plan.created_at]) }}</span>
          <span v-for="request in details.requests" :key="request.id">{{ t('Wavelog 申请 #{0}', [request.id]) }}</span>
          <span v-if="details.card">{{ t('卡片 {0}', [details.card.record_no]) }}</span>
          <span v-if="plan.dispatched_date">{{ t('寄出 {0}', [plan.dispatched_date]) }}</span>
        </p>
        <p v-if="plan.sync_status === 'failed'" class="rounded-lg bg-destructive/8 px-3 py-2 text-destructive">{{ t('同步失败：{0}', [plan.sync_error || '']) }}</p>

        <!-- the requested QSO -->
        <section class="grid gap-2" aria-labelledby="requestDetailQsoTitle">
          <h3 id="requestDetailQsoTitle" class="flex items-center gap-1.5 font-semibold"><RadioTower class="size-4 text-muted-foreground" />{{ t('申请的 QSO') }}</h3>
          <dl v-if="details.qso" id="requestDetailQso" class="grid grid-cols-2 gap-x-4 gap-y-3 rounded-xl border bg-card p-3 sm:grid-cols-4">
            <div :class="cell"><dt :class="label">{{ t('时间（UTC）') }}</dt><dd class="tabular-nums">{{ details.qso.time }}</dd></div>
            <div :class="cell"><dt :class="label">{{ t('波段 / 模式') }}</dt><dd>{{ details.qso.band }} · {{ mode(details.qso) }}</dd></div>
            <div :class="cell"><dt :class="label">{{ t('频率（MHz）') }}</dt><dd class="tabular-nums">{{ freq(details.qso) || '-' }}</dd></div>
            <div :class="cell"><dt :class="label">{{ t('本台') }}</dt><dd class="font-mono">{{ details.qso.station_callsign || details.station_callsign || '-' }}</dd></div>
            <div :class="cell"><dt :class="label">{{ t('信号报告（发 / 收）') }}</dt><dd class="tabular-nums">{{ details.qso.rst_sent || '-' }} / {{ details.qso.rst_rcvd || '-' }}</dd></div>
            <div :class="cell"><dt :class="label">{{ t('对方网格') }}</dt><dd class="font-mono">{{ details.qso.grid || '-' }}</dd></div>
            <div :class="cell"><dt :class="label">{{ t('本台寄卡') }}</dt><dd>{{ details.qso.from_log ? sentState(details.qso) : '-' }}</dd></div>
            <div :class="cell"><dt :class="label">{{ t('对方来卡') }}</dt><dd>{{ details.qso.from_log ? rcvdState(details.qso) : '-' }}</dd></div>
          </dl>
          <p v-else class="rounded-xl border bg-card p-3 text-muted-foreground">{{ t('Eyeball 申请没有 QSO。') }}</p>
          <p v-if="details.mailed" class="flex items-start gap-1.5 text-muted-foreground"><Inbox class="mt-0.5 size-4 shrink-0" />{{ details.mailed }}</p>
        </section>

        <!-- recipient and message -->
        <div class="grid gap-5 sm:grid-cols-2">
          <section class="grid content-start gap-2" aria-labelledby="requestDetailAddressTitle">
            <h3 id="requestDetailAddressTitle" class="flex items-center gap-1.5 font-semibold">
              <Mail class="size-4 text-muted-foreground" />{{ t('收件信息') }}
              <button v-if="!plan.replied" id="requestDetailEdit" type="button" class="ml-auto inline-flex h-7 items-center gap-1 rounded-md px-2 text-xs font-medium text-primary hover:bg-primary/10" @click="editAddress"><Pencil class="size-3.5" />{{ t('编辑') }}</button>
            </h3>
            <div class="grid gap-2 rounded-xl border bg-card p-3">
              <p v-if="plan.recipient_name"><span :class="label">{{ t('收件人') }}</span><br>{{ plan.recipient_name }}</p>
              <p><span :class="label">{{ t('地址') }}</span><br><span id="requestDetailAddress" class="whitespace-pre-wrap [overflow-wrap:anywhere]">{{ plan.address || t('未填写') }}</span></p>
              <p><span :class="label">{{ t('邮箱') }}</span><br><span class="[overflow-wrap:anywhere]">{{ plan.email || t('未填写') }}</span></p>
              <p v-if="plan.notice_language"><span :class="label">{{ t('通知语言') }}</span><br>{{ languageName(plan.notice_language) }}</p>
            </div>
          </section>
          <section class="grid content-start gap-2" aria-labelledby="requestDetailMessageTitle">
            <h3 id="requestDetailMessageTitle" class="flex items-center gap-1.5 font-semibold"><MessageSquareText class="size-4 text-muted-foreground" />{{ t(isRequest ? '申请留言' : '备注') }}</h3>
            <p id="requestDetailMessage" class="rounded-xl border bg-card p-3 whitespace-pre-wrap [overflow-wrap:anywhere]" :class="!details.message && 'text-muted-foreground'">{{ details.message || t('无留言') }}</p>
            <template v-if="details.card?.visitor_message">
              <p :class="label">{{ t('签收留言') }}</p>
              <p class="rounded-xl border bg-card p-3 whitespace-pre-wrap [overflow-wrap:anywhere]">{{ details.card.visitor_message }}</p>
            </template>
          </section>
        </div>

        <!-- the call sign's other QSOs: what goes in this envelope -->
        <section class="grid gap-2" aria-labelledby="requestDetailRelatedTitle">
          <h3 id="requestDetailRelatedTitle" class="font-semibold">{{ t('同呼号关联 QSO（{0}）', [related.length]) }}</h3>
          <p v-if="details.wavelog_error" id="requestDetailLogError" role="status" class="rounded-lg bg-warning/12 px-3 py-2 text-warning">{{ t('无法读取 Wavelog 日志：{0}', [t(details.wavelog_error)]) }}</p>
          <template v-if="related.length">
            <p class="text-muted-foreground">{{ t('勾选的 QSO 与本申请装入同一个信封；确认寄出后一并在 Wavelog 标记已寄卡。') }}</p>
            <div v-if="!eyeball && (selectable || picked.size)" role="radiogroup" :aria-label="t('卡片张数')" class="flex flex-wrap gap-2">
              <label v-for="option in (['one', 'each'] as const)" :key="option" :class="['inline-flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2', cards === option ? 'border-primary bg-primary/6' : 'bg-card', !editable && 'cursor-default opacity-70']">
                <input v-model="cards" type="radio" name="requestDetailCards" :value="option" :disabled="!editable" class="accent-primary">
                <span>{{ t(option === 'one' ? '一张卡列出全部 QSO' : '每个 QSO 一张卡') }}</span>
              </label>
            </div>
            <ul id="requestDetailRelated" class="divide-y overflow-hidden rounded-xl border bg-card">
              <li v-for="q in related" :key="q.qso_id" :data-qso-id="q.qso_id" :class="['flex items-start gap-3 px-3 py-2.5', picked.has(q.qso_id) && 'bg-primary/5']">
                <input
                  type="checkbox" class="mt-1 size-4 shrink-0 accent-primary" :checked="picked.has(q.qso_id)" :disabled="!canTick(q)"
                  :aria-label="t('一并发卡：{0} {1}', [q.time, q.band])" @change="tick(q, ($event.target as HTMLInputElement).checked)"
                >
                <div class="grid min-w-0 flex-1 gap-0.5">
                  <p class="flex flex-wrap gap-x-3 gap-y-0.5">
                    <span class="tabular-nums">{{ q.time }}</span>
                    <span>{{ q.band }} · {{ mode(q) }}</span>
                    <span v-if="freq(q)" class="tabular-nums text-muted-foreground">{{ freq(q) }} MHz</span>
                    <span v-if="q.station_callsign && !sameStation(q)" class="font-mono text-muted-foreground">{{ q.station_callsign }}</span>
                  </p>
                  <!-- why an unticked QSO cannot join a one-card envelope; once ticked the reason shows in red below -->
                  <p class="text-xs text-muted-foreground">{{ [blocked(q), editable && !blocked(q) && !picked.has(q.qso_id) ? oneCardProblem(q) : '', ...qsoState(q)].filter(Boolean).join(' · ') || (canTick(q) ? t('可一并发卡') : '') }}</p>
                  <p v-if="picked.has(q.qso_id) && oneCardProblem(q)" class="text-xs text-destructive">{{ oneCardProblem(q) }}</p>
                </div>
              </li>
            </ul>
            <p v-if="picked.size" id="requestDetailEnvelope" class="text-muted-foreground">
              {{ t('本信封共 {0} 个 QSO', [picked.size + (details.qso ? 1 : 0)]) }} · {{ t(eyeball || cards === 'each' ? '每个 QSO 一张卡' : '一张卡列出全部 QSO') }}
            </p>
          </template>
          <p v-else-if="!details.wavelog_error" class="text-muted-foreground">{{ t('该呼号没有其他 QSO。') }}</p>
        </section>
      </template>
      <p id="requestDetailStatus" role="status" aria-live="polite" :class="['empty:hidden', error ? 'text-destructive' : 'text-success']">{{ error || notice }}</p>
    </div>
    <template #footer>
      <template v-if="details && plan">
        <Button v-if="details.can_delete" id="requestDetailDelete" variant="ghost" size="sm" class="text-destructive hover:bg-destructive/10 hover:text-destructive" :disabled="!!busy" @click="act('delete')"><Trash2 />{{ t('删除') }}</Button>
        <span class="flex-1" />
        <Button v-if="changed && editable" id="requestDetailSave" variant="outline" size="sm" :disabled="!!busy || problems > 0" @click="act('bundle')"><Save />{{ t('保存一并发卡') }}</Button>
        <template v-if="details.can_review">
          <Button v-if="plan.approval === 'declined'" id="requestDetailRestore" variant="outline" size="sm" :disabled="!!busy" @click="act('restore')"><RotateCcw />{{ t('恢复待审核') }}</Button>
          <Button v-if="plan.approval === 'pending'" id="requestDetailDecline" variant="outline" size="sm" class="text-destructive hover:text-destructive" :disabled="!!busy" @click="act('decline')"><X />{{ t('拒绝') }}</Button>
          <Button v-if="plan.approval !== 'approved'" id="requestDetailApprove" size="sm" :disabled="!!busy || (changed && problems > 0)" @click="act('approve')"><Check />{{ t(plan.approval === 'declined' ? '改为同意' : '同意') }}</Button>
        </template>
      </template>
      <span v-else class="flex-1" />
      <Button id="requestDetailClose" variant="outline" size="sm" class="ml-auto" @click="open = false">{{ t('关闭') }}</Button>
    </template>
  </NativeDialog>
</template>
