<script setup lang="ts">
// One QSO's receipt as a page of its own (收卡与图片, opened from the QSO log): ?qso_id=…&kind=eqsl.
import { useRoute } from 'vue-router'
import ReceiptForm from '@/components/receipt/ReceiptForm.vue'

const route = useRoute()
</script>

<template>
  <ReceiptForm :qso-id="String(route.query.qso_id || '')" :kind="route.query.kind === 'eqsl' ? 'eqsl' : 'paper'" />
</template>
