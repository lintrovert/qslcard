<script setup lang="ts">
// Edit a QSL request's reply details (recipient, e-mail, address, planned date) before it is printed.
import { ref } from 'vue'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import type { Plan, ShipmentCard } from '@/lib/shipments'
import Button from '@/components/ui/Button.vue'
import DateParts from '@/components/DateParts.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'
import Textarea from '@/components/ui/Textarea.vue'

const emit = defineEmits<{ saved: [] }>()
const open = ref(false), busy = ref(false), error = ref('')
const callSign = ref('')
let plan: Plan | null = null
const form = ref({ recipient_name: '', email: '', address: '', planned_date: '' })
const locked = ref(false)

function edit(card: ShipmentCard) {
  plan = card.plan!; callSign.value = card.call_sign
  form.value = { recipient_name: plan.recipient_name || '', email: plan.email || '', address: plan.address || '', planned_date: plan.planned_date || '' }
  locked.value = !!plan.replied; error.value = ''; open.value = true
}
defineExpose({ edit })

async function save() {
  if (locked.value || busy.value || !plan) return
  busy.value = true
  try {
    await api('/shipments.php', { method: 'POST', body: JSON.stringify({ action: 'edit', id: plan.id, revision: plan.revision, ...form.value }) })
    open.value = false; emit('saved')
  } catch (err) { error.value = (err as Error).message }
  finally { busy.value = false }
}
</script>

<template>
  <NativeDialog id="shipmentPlanDialog" v-model:open="open" :title="t('回卡资料')" :description="callSign">
    <form id="shipmentPlanForm" @submit.prevent="save">
      <fieldset id="shipmentPlanFields" :disabled="locked || busy" class="grid gap-4">
        <div class="grid gap-4 sm:grid-cols-2">
          <Field :label="t('收件人（选填）')" for="shipmentPlanName"><Input id="shipmentPlanName" v-model="form.recipient_name" maxlength="128" /></Field>
          <Field :label="t('邮箱（选填）')" for="shipmentPlanEmail"><Input id="shipmentPlanEmail" v-model="form.email" type="email" maxlength="254" /></Field>
        </div>
        <Field :label="t('地址（选填）')" for="shipmentPlanAddress"><Textarea id="shipmentPlanAddress" v-model="form.address" rows="4" maxlength="2000" /></Field>
        <DateParts v-model="form.planned_date" id-prefix="shipmentPlan" :label="t('计划寄出日期（选填）')" :labels="[t('计划年份'), t('计划月份'), t('计划日期')]" />
        <p v-if="locked" class="text-sm text-muted-foreground">{{ t('已寄出的申请不能再修改回卡资料。') }}</p>
        <p id="shipmentPlanError" role="status" class="text-sm text-destructive empty:hidden">{{ error }}</p>
        <div class="flex justify-end gap-2">
          <Button variant="outline" @click="open = false">{{ t('取消') }}</Button>
          <Button type="submit">{{ t('保存资料') }}</Button>
        </div>
      </fieldset>
    </form>
  </NativeDialog>
</template>
