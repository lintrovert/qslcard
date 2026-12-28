<script setup lang="ts">
// A shipping record in a side panel: new record (optionally prefilled from a QSO in the log), edit, delete. Records made
// from a request are edited with the request instead (the caller's PlanDialog), so they are handed back via "plan".
import { ref } from 'vue'
import { toast } from 'vue-sonner'
import { Trash2 } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { loadTracking, type Card, type QsoPrefill } from '@/lib/records'
import { deletion } from '@/lib/shipments'
import Button from '@/components/ui/Button.vue'
import Sheet from '@/components/ui/Sheet.vue'
import DeleteDialog from '@/components/DeleteDialog.vue'
import RecordEditor from './RecordEditor.vue'

const emit = defineEmits<{ changed: []; plan: [planId: number | string] }>()
const editor = ref({ open: false, key: 0, card: null as Card | null, qso: null as QsoPrefill | null, busy: false })
const defaultReturnAddress = ref<string | null>(null)
let addressLoaded = false

function open(card: Card | null, qso: QsoPrefill | null = null) {
  if (card?.reply_plan_id) { emit('plan', card.reply_plan_id); return }
  if (!addressLoaded) {
    addressLoaded = true; loadTracking()
    api<{ return_address: string | null }>('/settings.php').then(data => { defaultReturnAddress.value = data.return_address ?? '' }).catch(() => { addressLoaded = false })
  }
  editor.value = { open: true, key: editor.value.key + 1, card, qso, busy: false }
}
async function openId(id: number | string) {
  try { open(await api<Card>(`/cards.php?id=${encodeURIComponent(id)}`)) }
  catch (error) { toast.error((error as Error).message) }
}
defineExpose({ open, openId })

// After a save the record is read again and shown with the server's values; if the panel was closed in the
// meantime it stays closed (it must not reopen over the page).
async function onSaved(saved: Card) {
  emit('changed')
  const key = editor.value.key
  try {
    const fresh = await api<Card>(`/cards.php?id=${encodeURIComponent(saved.id)}`)
    if (editor.value.open && editor.value.key === key) open(fresh)
  } catch (error) { toast.error((error as Error).message) }
}
function onUpdated(updated: Card) { editor.value.card = updated; emit('changed') }
const deleter = ref<InstanceType<typeof DeleteDialog>>()
function remove() {
  const card = editor.value.card
  if (!card) return
  deleter.value?.ask({
    ...deletion([{ ...card, plan: null }]),
    run: async () => { await api(`/cards.php?id=${encodeURIComponent(card.id)}`, { method: 'DELETE' }); toast.success(t('记录已删除。')); editor.value.open = false; emit('changed') },
  })
}
</script>

<template>
  <Sheet
    v-model:open="editor.open" wide
    :title="editor.card ? t('编辑记录') : t('新增记录')"
    :description="editor.card ? `${editor.card.record_no} · ${editor.card.call_sign}` : undefined"
  >
    <RecordEditor
      :key="editor.key"
      :card="editor.card" :qso="editor.qso" :default-return-address="defaultReturnAddress"
      @saved="onSaved" @updated="onUpdated" @busy="editor.busy = $event"
    />
    <template #footer>
      <Button v-if="editor.card" id="deleteBtn" variant="ghost" class="text-destructive hover:bg-destructive/10 hover:text-destructive" :disabled="editor.busy" @click="remove"><Trash2 />{{ t('删除') }}</Button>
      <span class="flex-1" />
      <Button id="resetBtn" variant="outline" :disabled="editor.busy" @click="open(null)">{{ t('清空') }}</Button>
      <Button type="submit" form="cardForm" :disabled="editor.busy">{{ t('保存') }}</Button>
    </template>
  </Sheet>
  <DeleteDialog id="recordDelete" ref="deleter" />
</template>
