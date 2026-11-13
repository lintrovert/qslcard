<script setup lang="ts">
// The message a recipient left when confirming receipt (QR confirmation page), shown as plain text.
import { ref } from 'vue'
import { t } from '@/lib/i18n'
import type { ShipmentCard } from '@/lib/shipments'
import Button from '@/components/ui/Button.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'

const open = ref(false), title = ref(''), message = ref(''), received = ref('')
function show(card: ShipmentCard) {
  title.value = `${card.call_sign} · ${card.record_no}`
  message.value = String(card.visitor_message || ''); received.value = String(card.received_date || '')
  open.value = true
}
defineExpose({ show })
</script>

<template>
  <NativeDialog id="shipmentMessageDialog" v-model:open="open" :title="t('访客留言')" :description="title" close-id="shipmentMessageClose">
    <div class="grid gap-4">
      <p v-if="received" class="text-xs text-muted-foreground">{{ t('签收日期：{0}', [received]) }}</p>
      <blockquote id="shipmentMessageText" class="rounded-lg border-l-4 border-primary/50 bg-muted/60 px-4 py-3 text-sm leading-relaxed whitespace-pre-wrap [overflow-wrap:anywhere]">{{ message }}</blockquote>
      <div class="flex justify-end"><Button variant="outline" @click="open = false">{{ t('关闭') }}</Button></div>
    </div>
  </NativeDialog>
</template>
