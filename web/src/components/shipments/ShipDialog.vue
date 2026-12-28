<script setup lang="ts">
// Confirm that a request's card was actually mailed: date (today by default) and, when the card already has a
// shipping record, the carrier and optional tracking number (carrier detected from the number).
import { computed, ref } from 'vue'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { carrierName, detectCarrier, loadTracking, today, tracking } from '@/lib/records'
import { shipRecord, type Plan, type ShipmentCard } from '@/lib/shipments'
import Button from '@/components/ui/Button.vue'
import DateParts from '@/components/DateParts.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'

const emit = defineEmits<{ shipped: [] }>()
const open = ref(false), busy = ref(false), error = ref('')
const callSign = ref(''), date = ref(''), carrier = ref('cn_letter'), number = ref(''), detected = ref('')
const cardId = ref<number | null>(null)
const envelope = ref(0)   // other QSOs mailed in this request's envelope (request details)
let plan: Plan | null = null

const carriers = computed(() => {
  const list = tracking.carriers.filter(c => c.code !== 'other')
  return list.length ? list : [{ code: 'cn_letter', name: '中国邮政平信' }]
})
const numberLabel = computed(() => t(carrier.value === 'cn_letter' ? '平信条码或运单号（选填）' : '运单号（选填）'))

function ship(card: ShipmentCard) {
  plan = card.plan || null; callSign.value = card.call_sign; envelope.value = card.bundle?.qsos.length || 0
  // A plan only gets a shipping record when its label is printed; tracking needs that record.
  cardId.value = Number(card.id) > 0 ? Number(card.id) : null
  date.value = today(); carrier.value = 'cn_letter'; number.value = ''; detected.value = ''; error.value = ''
  open.value = true
  loadTracking()
}
defineExpose({ ship })

function onNumber() {
  const code = detectCarrier(number.value)
  if (code && code !== carrier.value) { carrier.value = code; detected.value = code }
}

async function submit() {
  if (busy.value || (!plan && !cardId.value)) return
  busy.value = true
  let shipped = false
  try {
    // a record the owner added without a request has no plan
    if (!plan) await shipRecord(cardId.value!, date.value)
    else await api('/reply-plans.php', { method: 'POST', body: JSON.stringify({ action: 'ship', id: plan.id, revision: plan.revision, sent_date: date.value }) })
    shipped = true
    if (cardId.value && tracking.available) {
      await api('/tracking.php', { method: 'POST', body: JSON.stringify({ action: 'save', card_id: cardId.value, carrier: carrier.value, tracking_no: number.value.replace(/\s+/g, '').toUpperCase(), status: 'in_transit' }) })
    }
    open.value = false; emit('shipped')
  } catch (err) {
    const message = (err as Error).message
    error.value = shipped ? t('已确认寄出，但物流信息未保存：{0} 可在寄送记录中补填。', [message]) : message
    if (shipped) emit('shipped')
  } finally { busy.value = false }
}
</script>

<template>
  <NativeDialog id="shipmentShipDialog" v-model:open="open" :title="t('确认寄出')" :description="callSign">
    <form id="shipmentShipForm" @submit.prevent="submit">
      <fieldset id="shipmentShipFields" :disabled="busy" class="grid gap-4">
        <DateParts v-model="date" id-prefix="shipmentShip" required :label="t('实际寄出日期')" :labels="[t('寄出年份'), t('寄出月份'), t('寄出日期')]" />
        <template v-if="cardId">
          <Field :label="t('承运商')" for="shipmentShipCarrier">
            <NativeSelect id="shipmentShipCarrier" v-model="carrier" @change="detected = ''">
              <option v-for="item in carriers" :key="item.code" :value="item.code">{{ t(item.name) }}</option>
            </NativeSelect>
          </Field>
          <Field :label="numberLabel" for="shipmentShipNo">
            <Input id="shipmentShipNo" v-model="number" maxlength="64" autocomplete="off" spellcheck="false" autocapitalize="characters" @input="onNumber" />
            <template v-if="detected" #hint><span id="shipmentShipDetected" role="status">{{ t('已按单号识别为 {0}', [carrierName(detected)]) }}</span></template>
          </Field>
        </template>
        <p v-else id="shipmentShipDetected" role="status" class="rounded-lg bg-muted px-3 py-2.5 text-sm text-muted-foreground">
          {{ t('该记录尚未打印标签，暂无寄送记录可填写物流；打印后可在寄送记录中补填。') }}
        </p>
        <p v-if="envelope" id="shipmentShipEnvelope" class="text-sm text-muted-foreground">{{ t('同一信封中的另外 {0} 个 QSO 将一并确认寄出，并在日志中标记已寄卡。', [envelope]) }}</p>
        <p id="shipmentShipError" role="status" class="text-sm text-destructive empty:hidden">{{ error }}</p>
        <div class="flex justify-end gap-2">
          <Button variant="outline" @click="open = false">{{ t('取消') }}</Button>
          <Button type="submit" :disabled="!date">{{ t('确认已实际寄出') }}</Button>
        </div>
      </fieldset>
    </form>
  </NativeDialog>
</template>
