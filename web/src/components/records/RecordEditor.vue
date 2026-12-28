<script setup lang="ts">
// The record form inside the side panel. Mounted fresh for each record (the page keys it), so nothing from the
// previous record can leak in. Saves, uploads picked images, then reports the saved card to the page. A new record is a
// QSO card (its QSO may be picked from the log), an Eyeball card or an item, still to be mailed or mailed already.
import { computed, reactive, ref } from 'vue'
import { Inbox, Link2, Mail, Printer, QrCode, Radio, Send, Truck } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { kindOf, type Kind } from '@/lib/kinds'
import { site } from '@/lib/site'
import { confirmUrl, prepareImage, qrDataUrl, receivedIncoming, today, type Card, type NoticeDraft, type QsoPrefill, type TrackingDraft } from '@/lib/records'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import Switch from '@/components/ui/Switch.vue'
import Textarea from '@/components/ui/Textarea.vue'
import DateParts from '@/components/DateParts.vue'
import IncomingImages from './IncomingImages.vue'
import KindField from './KindField.vue'
import QsoPicker from './QsoPicker.vue'
import NotificationSection from './NotificationSection.vue'
import TrackingSection from './TrackingSection.vue'

const props = defineProps<{ card: Card | null; qso?: QsoPrefill | null; defaultReturnAddress: string | null | undefined }>()
const emit = defineEmits<{ saved: [card: Card, created: boolean]; busy: [busy: boolean]; updated: [card: Card] }>()

const card = props.card
const form = reactive({
  qso_id: String(card?.qso_id || props.qso?.id || ''),
  call_sign: card?.call_sign || props.qso?.call || '',
  sent_date: card?.sent_date || (props.qso ? '' : today()),
  address: card?.address || '',
  return_address: card?.return_address || '',
  incoming: receivedIncoming(card),
  incoming_received_at: card?.incoming_received_at?.slice(0, 10) || today(),
  incoming_grid: card?.incoming_grid || props.qso?.gridsquare || '',
  visitor_message: card?.visitor_message || '',
})
const kind = ref<Kind>(kindOf(card))
// not mailed yet: no date; an existing record gets its date from 确认寄出 on the list
const waiting = ref(card ? card.status === 'pending' : true)
const picked = ref<QsoPrefill | null>(null)   // chosen from the log in this form
const linkedQso = computed(() => form.qso_id || (kind.value === 'qso' && picked.value ? String(picked.value.id) : ''))
const trackingDraft = ref<TrackingDraft>({ carrier: 'cn_letter', tracking_no: '', custom_url: '', status: 'in_transit', note: '' })
const notice = ref<NoticeDraft>({ email: card?.notification_email || '', request_id: '0' })
const pendingImages = ref<File[]>([])
const saving = ref(false)
const noticeSection = ref<InstanceType<typeof NotificationSection>>()
const imagesSection = ref<InstanceType<typeof IncomingImages>>()
const formEl = ref<HTMLFormElement>()

const association = computed(() => {
  if (props.qso && !card) return t('关联 QSO #{0} · {1} · {2} UTC', [props.qso.id, props.qso.call, props.qso.qso_date])
  return form.qso_id ? t('关联 QSO #{0}', [form.qso_id]) : ''
})
const returnPreview = computed(() => {
  if (form.incoming) return t('已收到对方来卡，访客回邮地址已隐藏')
  const override = form.return_address.trim()
  const address = override || props.defaultReturnAddress
  return t(override ? '本条回邮地址' : '默认回邮地址') + t('：') + (address || (props.defaultReturnAddress === null ? t('尚未读取') : t('未设置')))
})
const qr = computed(() => {
  if (!card) return null
  try { const url = confirmUrl(card); return { url, image: qrDataUrl(url), error: '' } }
  catch (error) { return { url: '', image: '', error: (error as Error).message } }
})

async function save() {
  if (saving.value) return
  saving.value = true; emit('busy', true)
  await imagesSection.value?.ready()
  const incoming = form.incoming && kind.value !== 'item'
  const files = incoming ? [...pendingImages.value] : []
  const payload = {
    qso_id: linkedQso.value || null,
    call_sign: form.call_sign.trim(),
    kind: kind.value,
    ...(waiting.value ? (card ? {} : { status: 'pending' }) : { sent_date: form.sent_date }),
    address: form.address.trim(),
    return_address: form.return_address.trim(),
    incoming_card_received: incoming,
    incoming_received_at: incoming ? form.incoming_received_at || null : card?.incoming_received_at || null,
    incoming_grid: form.incoming_grid.trim().toUpperCase(),
    visitor_message: form.visitor_message.trim(),
    notification: noticeSection.value?.payload() ?? null,
    tracking: { ...trackingDraft.value, tracking_no: trackingDraft.value.tracking_no.replace(/\s+/g, '').toUpperCase(), custom_url: trackingDraft.value.custom_url.trim(), note: trackingDraft.value.note.trim() },
  }
  try {
    const saved = await api<Card>(card ? `/cards.php?id=${encodeURIComponent(card.id)}` : '/cards.php', { method: card ? 'PUT' : 'POST', body: JSON.stringify(payload) })
    let uploadError = ''
    for (const file of files) {
      try {
        const body = new FormData(); body.append('image', await prepareImage(file), 'qsl.jpg')
        await api(`/card-images.php?card_id=${saved.id}`, { method: 'POST', body })
      } catch (error) { uploadError = t('记录已保存，{0} 未上传：{1}', [file.name, (error as Error).message]); break }
    }
    imagesSection.value?.reset()
    if (uploadError) toast.warning(uploadError)
    else toast.success(card ? t('记录已更新。') : t('记录已创建。'))
    emit('saved', saved, !card)
  } catch (error) { toast.error((error as Error).message) }
  finally { saving.value = false; emit('busy', false) }
}
defineExpose({ submit: () => formEl.value?.requestSubmit() })
const section = 'grid gap-5 rounded-xl border bg-card p-4 shadow-xs sm:p-5'
const heading = 'flex items-center gap-2.5 text-[15px] font-semibold text-foreground'
const badge = 'grid size-7 shrink-0 place-items-center rounded-md [&_svg]:size-4'
</script>

<template>
  <form id="cardForm" ref="formEl" class="grid gap-5" @submit.prevent="save">
    <!-- confirmation QR for saved records -->
    <section v-if="qr" id="qrBox" :class="[section, 'sm:grid-cols-[1fr_auto] sm:items-center']">
      <div class="grid min-w-0 gap-2">
        <h3 :class="[heading, 'flex items-center gap-2']"><QrCode class="size-4 text-primary" />{{ t('扫码确认送达') }}</h3>
        <p id="qrRecordNo" class="text-sm text-muted-foreground">{{ card!.record_no }} · {{ card!.call_sign }}</p>
        <p v-if="qr.error" class="text-sm text-destructive">{{ qr.error }}</p>
        <a v-if="qr.url" id="publicLink" :href="qr.url" target="_blank" rel="noreferrer" class="flex items-center gap-1.5 truncate text-xs text-primary hover:underline"><Link2 class="size-3.5 shrink-0" /><span class="truncate">{{ qr.url }}</span></a>
        <a id="recordPrintLink" :href="`/shipments?card=${encodeURIComponent(card!.id)}`" class="flex w-fit items-center gap-1.5 text-xs text-primary hover:underline"><Printer class="size-3.5" />{{ t('打印二维码标签') }}</a>
      </div>
      <img v-if="qr.image" id="qrImage" :src="qr.image" :alt="t('确认送达二维码')" class="size-32 justify-self-center rounded-md border bg-white p-1">
    </section>

    <fieldset :class="section" :disabled="saving">
      <h3 :class="heading"><span :class="[badge, 'bg-primary/12 text-primary']"><Send /></span>{{ t('寄送信息') }}</h3>
      <KindField v-if="!form.qso_id" v-model="kind" id-prefix="record" />
      <p v-if="association" id="qsoAssociation" class="flex items-center gap-2 rounded-lg bg-accent px-3 py-2 text-sm text-accent-foreground"><Radio class="size-4 shrink-0" />{{ association }}</p>
      <div class="grid gap-5 sm:grid-cols-[minmax(0,1fr)_minmax(0,1.25fr)]">
        <Field :label="t('呼号')" for="callSign">
          <Input id="callSign" v-model="form.call_sign" :placeholder="t('例：VR2ABC')" required :readonly="!!form.qso_id" class="font-mono tracking-wide uppercase" autocomplete="off" />
        </Field>
        <div class="grid content-start gap-3">
          <div v-if="!card" id="recordState" role="radiogroup" :aria-label="t('寄送状态')" class="flex flex-wrap gap-x-5 gap-y-2 text-sm">
            <label class="flex cursor-pointer items-center gap-2"><input v-model="waiting" type="radio" name="recordState" :value="true" class="accent-primary">{{ t('待寄出') }}</label>
            <label class="flex cursor-pointer items-center gap-2"><input v-model="waiting" type="radio" name="recordState" :value="false" class="accent-primary">{{ t('已寄出') }}</label>
          </div>
          <DateParts v-if="!waiting" v-model="form.sent_date" id-prefix="sent" :label="t('寄出日期')" :labels="[t('寄出年份'), t('寄出月份'), t('寄出日')]" required />
          <p v-else id="recordWaiting" class="text-xs leading-relaxed text-muted-foreground">{{ t('保存后列入“待寄出”，可打印标签；寄出后在列表中点击“确认寄出”。') }}</p>
        </div>
      </div>
      <QsoPicker v-if="!card && !form.qso_id && kind === 'qso' && site.log_available" v-model="picked" :call="form.call_sign" :disabled="saving" />
      <Field :label="t('寄送地址')" for="address">
        <Textarea id="address" v-model="form.address" rows="4" required :placeholder="t('收件地址')" />
      </Field>
      <Field :label="t('户主回邮地址（本条覆盖）')" for="returnAddress">
        <Textarea id="returnAddress" v-model="form.return_address" rows="2" maxlength="2000" :placeholder="t('留空使用默认地址')" />
        <template #hint>
          <span id="returnAddressPreview" class="block whitespace-pre-line">{{ returnPreview }}</span>
          <a href="/account#tab-address" class="text-primary hover:underline">{{ t('在设置中修改默认回邮地址') }}</a>
        </template>
      </Field>
      <Field :label="t('留言')" for="visitorMessage">
        <Textarea id="visitorMessage" v-model="form.visitor_message" rows="2" :placeholder="t('访客留言或备注')" />
      </Field>
    </fieldset>

    <fieldset v-if="kind !== 'item'" :class="section" :disabled="saving">
      <label class="flex cursor-pointer items-center justify-between gap-3">
        <span :class="heading"><span :class="[badge, 'bg-warning/15 text-warning']"><Inbox /></span>{{ t('已收到对方来卡') }}</span>
        <Switch id="incomingCardReceived" v-model="form.incoming" />
      </label>
      <fieldset v-if="form.incoming" id="incomingDetails" class="grid gap-5 border-t pt-5">
        <div class="grid gap-5 sm:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]">
          <DateParts v-model="form.incoming_received_at" id-prefix="incoming" :label="t('收卡日期')" :labels="[t('收卡年份'), t('收卡月份'), t('收卡日')]" required />
          <Field v-if="kind === 'qso'" :label="t('对方网格坐标')" for="incomingGrid">
            <Input id="incomingGrid" v-model="form.incoming_grid" maxlength="8" autocapitalize="characters" placeholder="PM95" pattern="[A-Ra-r]{2}[0-9]{2}([A-Xa-x]{2}([0-9]{2})?)?" class="font-mono tracking-wide uppercase" />
          </Field>
        </div>
        <IncomingImages ref="imagesSection" v-model="pendingImages" :card-id="card?.id ?? null" :disabled="saving" />
      </fieldset>
    </fieldset>

    <section :class="section">
      <h3 :class="heading"><span :class="[badge, 'bg-sky-500/12 text-sky-600 dark:text-sky-400']"><Truck /></span>{{ t('物流') }}</h3>
      <TrackingSection v-model="trackingDraft" :card-id="card?.id ?? null" :disabled="saving" />
    </section>

    <section :class="section">
      <h3 :class="heading"><span :class="[badge, 'bg-violet-500/12 text-violet-600 dark:text-violet-400']"><Mail /></span>{{ t('寄卡通知') }}</h3>
      <NotificationSection ref="noticeSection" v-model="notice" :card="props.card" :call-sign="form.call_sign" :saving="saving" @updated="emit('updated', $event)" />
    </section>
  </form>
</template>
