<script setup lang="ts">
// Tracking of one shipment from the card-shipping list: change the carrier / number / status (saved on its own) and
// look it up now with the configured service (17TRACK / Kuaidi100). A changed number is saved before the lookup.
import { ref } from 'vue'
import { Trash2 } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import type { TrackingDraft } from '@/lib/records'
import type { ShipmentCard } from '@/lib/shipments'
import Button from '@/components/ui/Button.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'
import TrackingSection from '@/components/records/TrackingSection.vue'

const emit = defineEmits<{ saved: [] }>()
const open = ref(false), busy = ref(false), status = ref(''), failed = ref(false)
const cardId = ref<number | null>(null), title = ref('')
const draft = ref<TrackingDraft>({ carrier: 'cn_letter', tracking_no: '', custom_url: '', status: 'in_transit', note: '' })
const section = ref<InstanceType<typeof TrackingSection>>()

function edit(card: ShipmentCard) {
  if (!(Number(card.id) > 0)) return
  cardId.value = Number(card.id); title.value = `${card.call_sign} · ${card.record_no}`
  status.value = ''; failed.value = false; open.value = true
}
defineExpose({ edit })

const clean = () => ({ ...draft.value, tracking_no: draft.value.tracking_no.replace(/\s+/g, '').toUpperCase(), custom_url: draft.value.custom_url.trim(), note: draft.value.note.trim() })
const changed = () => {
  const saved = section.value?.saved as { carrier?: string; tracking_no?: string; custom_url?: string; status?: string } | null | undefined
  const d = clean()
  return !saved || d.carrier !== saved.carrier || d.tracking_no !== (saved.tracking_no || '') || d.custom_url !== (saved.custom_url || '') || d.status !== saved.status || d.note !== ''
}
async function save(): Promise<boolean> {
  if (busy.value || !cardId.value) return false
  busy.value = true; status.value = t('正在保存'); failed.value = false
  try {
    const data = await api<{ tracking: unknown }>('/tracking.php', { method: 'POST', body: JSON.stringify({ action: 'save', card_id: cardId.value, ...clean() }) })
    section.value?.show(data.tracking as never)
    status.value = t('物流信息已保存'); emit('saved'); return true
  } catch (error) { status.value = (error as Error).message; failed.value = true; return false }
  finally { busy.value = false }
}
async function clear() {
  if (busy.value || !cardId.value || !confirm(t('清除此记录的运单号、物流状态和全部物流动态？清除后无法恢复。'))) return
  busy.value = true; failed.value = false
  try { await api('/tracking.php', { method: 'POST', body: JSON.stringify({ action: 'clear', card_id: cardId.value }) }); open.value = false; emit('saved') }
  catch (error) { status.value = (error as Error).message; failed.value = true }
  finally { busy.value = false }
}
// the lookup is for the number on screen: save it first when it was changed
const beforeRefresh = async () => (changed() ? save() : true)
</script>

<template>
  <NativeDialog id="shipmentTrackingDialog" v-model:open="open" :title="t('物流信息')" :description="title" close-id="shipmentTrackingClose">
    <form id="shipmentTrackingForm" class="grid gap-4" @submit.prevent="save">
      <TrackingSection v-if="open && cardId" :key="cardId" ref="section" v-model="draft" :card-id="cardId" :disabled="busy" :before-refresh="beforeRefresh" />
      <p id="shipmentTrackingStatus" role="status" :class="['text-sm empty:hidden', failed ? 'text-destructive' : 'text-muted-foreground']">{{ status }}</p>
      <div class="flex flex-wrap justify-end gap-2">
        <Button v-if="section?.saved" id="shipmentTrackingClear" variant="ghost" class="mr-auto text-destructive hover:bg-destructive/10 hover:text-destructive" :disabled="busy" @click="clear"><Trash2 />{{ t('清除物流信息') }}</Button>
        <Button variant="outline" @click="open = false">{{ t('关闭') }}</Button>
        <Button id="shipmentTrackingSave" type="submit" :disabled="busy">{{ t('保存物流信息') }}</Button>
      </div>
    </form>
  </NativeDialog>
</template>
