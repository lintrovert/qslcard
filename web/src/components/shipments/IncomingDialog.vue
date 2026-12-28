<script setup lang="ts">
// Eyeball requests have no QSO, so the other station's card cannot be registered on the QSO receipt page: it is
// confirmed here, with the date it arrived (today by default), or set back to "not received". Photos of the card are
// optional (no grid is asked for); once confirmed, the card shows in received cards and the gallery tagged EB. What was
// received may also turn out to be an item: then it leaves both.
import { ref } from 'vue'
import { toast } from 'vue-sonner'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { prepareImage, today } from '@/lib/records'
import { kindOf, type Kind } from '@/lib/kinds'
import { setKind, type ShipmentCard } from '@/lib/shipments'
import Button from '@/components/ui/Button.vue'
import DateParts from '@/components/DateParts.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'
import IncomingImages from '@/components/records/IncomingImages.vue'
import KindField from '@/components/records/KindField.vue'

const emit = defineEmits<{ saved: [] }>()
const open = ref(false), busy = ref(false), error = ref('')
const callSign = ref(''), date = ref(''), received = ref(false), mailed = ref('')
const cardId = ref<number | null>(null), files = ref<File[]>([]), key = ref(0)
const images = ref<InstanceType<typeof IncomingImages>>()
let plan: { id: number; revision: number } | null = null, row: ShipmentCard | null = null
const kind = ref<Kind>('eyeball')

function edit(card: ShipmentCard, howMailed = '') {
  plan = card.plan!; row = card; kind.value = kindOf(card)
  callSign.value = card.call_sign; mailed.value = howMailed
  received.value = Number(card.incoming_card_received) === 1
  cardId.value = Number(card.id) > 0 ? Number(card.id) : null
  date.value = String(card.incoming_received_at || '').slice(0, 10) || today()
  files.value = []; key.value++
  error.value = ''; open.value = true
}
defineExpose({ edit })

async function save(value: boolean) {
  if (busy.value || !plan || !row) return
  busy.value = true; error.value = ''
  try {
    if (kind.value !== kindOf(row)) { await setKind(row, kind.value); row.kind = kind.value }
    if (kind.value !== 'eyeball') { images.value?.reset(); open.value = false; emit('saved'); return }
    const saved = await api<{ card_id?: number | null }>('/reply-plans.php', { method: 'POST', body: JSON.stringify({ id: plan.id, revision: plan.revision, action: 'incoming', received: value, ...(value ? { received_date: date.value } : {}) }) })
    // photos need the card record, which confirming creates when it is missing
    let uploadError = ''
    await images.value?.ready()
    if (value && saved.card_id) for (const file of files.value) {
      try {
        const body = new FormData(); body.append('image', await prepareImage(file), 'qsl.jpg')
        await api(`/card-images.php?card_id=${saved.card_id}`, { method: 'POST', body })
      } catch (err) { uploadError = t('已确认收到，{0} 未上传：{1}', [file.name, (err as Error).message]); break }
    }
    images.value?.reset()
    if (uploadError) toast.warning(uploadError)
    open.value = false; emit('saved')
  } catch (err) { error.value = (err as Error).message }
  finally { busy.value = false }
}
</script>

<template>
  <NativeDialog id="shipmentIncomingDialog" v-model:open="open" :title="t('对方的 Eyeball 卡')" :description="callSign" close-id="shipmentIncomingClose">
    <form id="shipmentIncomingForm" @submit.prevent="save(true)">
      <fieldset :disabled="busy" class="grid gap-4">
        <p v-if="mailed" id="shipmentIncomingMailed" class="rounded-lg bg-muted px-3 py-2.5 text-sm text-muted-foreground">{{ mailed }}</p>
        <KindField v-if="received" v-model="kind" id-prefix="shipmentIncoming" :kinds="['eyeball', 'item']" />
        <DateParts v-if="kind === 'eyeball'" v-model="date" id-prefix="shipmentIncoming" required :label="t('收到日期')" :labels="[t('收到年份'), t('收到月份'), t('收到日')]" />
        <div v-if="kind === 'eyeball'" class="grid gap-1">
          <IncomingImages :key="key" ref="images" v-model="files" :card-id="received ? cardId : null" :disabled="busy" id-prefix="eyeballIncoming" />
          <p class="text-xs text-muted-foreground">{{ t('可不上传；Eyeball 卡不需要填写网格，收卡记录和图库中标记为 EB。') }}</p>
        </div>
        <p id="shipmentIncomingError" role="status" class="text-sm text-destructive empty:hidden">{{ error }}</p>
        <div class="flex flex-wrap justify-end gap-2">
          <Button v-if="received" id="shipmentIncomingUndo" variant="ghost" class="mr-auto text-destructive" @click="save(false)">{{ t('改为未收到') }}</Button>
          <Button variant="outline" @click="open = false">{{ t('取消') }}</Button>
          <Button id="shipmentIncomingSave" type="submit" :disabled="!date">{{ t(received ? '保存' : '确认已收到') }}</Button>
        </div>
      </fieldset>
    </form>
  </NativeDialog>
</template>
