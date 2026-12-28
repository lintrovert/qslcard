<script setup lang="ts">
// Reply-card plan for a received paper QSL: already replied? if not, schedule a reply (recipient, e-mail, address,
// planned date, notes) and optionally send a "QSL received, reply scheduled" mail. Rules as public/reply-plan.js.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { CalendarClock } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import DateParts from '@/components/DateParts.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import Textarea from '@/components/ui/Textarea.vue'

export interface PlanData { revision?: number; replied?: boolean | null; scheduled?: boolean; planned_date?: string | null; dispatched_date?: string | null; recipient_name?: string; address?: string; email?: string; notes?: string; notice_status?: string; notice_error?: string; received?: boolean }
const props = defineProps<{ prefix: string; mailAllowed: boolean }>()
const statuses: Record<string, string> = { none: '未发送', pending: '待发送', sending: '发送中', sent: '已提交发信服务', failed: '发送失败', unknown: '发送结果待核查' }

const saved = ref<PlanData | null>(null)
const replied = ref(''), scheduledValue = ref('no')
const name = ref(''), email = ref(''), address = ref(''), notes = ref(''), planned = ref(''), mail = ref(false)
const pending = computed(() => replied.value === 'no')
const scheduled = computed(() => pending.value && scheduledValue.value === 'yes')
const mailShown = computed(() => props.mailAllowed && ['none', undefined].includes(saved.value?.notice_status))
const mailDisabled = computed(() => !scheduled.value || !props.mailAllowed || !email.value.trim() || !mailShown.value)
watch(mailDisabled, off => { if (off) mail.value = false })
const notice = computed(() => {
  const plan = saved.value
  return plan && plan.notice_status && plan.notice_status !== 'none' ? t('妥收邮件：{0}', [t(statuses[plan.notice_status] || plan.notice_status)]) + (plan.notice_error ? t('；') + t(plan.notice_error) : '') : ''
})

function fill(plan: PlanData | null) {
  saved.value = plan
  replied.value = plan?.replied === true ? 'yes' : plan?.replied === false ? 'no' : ''
  scheduledValue.value = plan?.scheduled ? 'yes' : 'no'
  name.value = plan?.recipient_name || ''; address.value = plan?.address || ''; email.value = plan?.email || ''; notes.value = plan?.notes || ''
  planned.value = plan?.planned_date || ''; mail.value = false; touched.value = false
}
function value() {
  if (replied.value === '' && !saved.value) return null
  return {
    revision: saved.value?.revision || 0, replied: replied.value === '' ? null : replied.value === 'yes', scheduled: scheduled.value,
    planned_date: planned.value, dispatched_date: replied.value === 'yes' ? saved.value?.dispatched_date || '' : '',
    recipient_name: name.value.trim(), address: address.value.trim(), email: email.value.trim(), notes: notes.value.trim(), send_notice: !mailDisabled.value && mail.value,
  }
}
defineExpose({ fill, value })
// leaving for the template settings asks only when something in the form was changed since it was read or saved
const root = ref<HTMLElement>(), touched = ref(false)
let form: HTMLFormElement | null = null
const touch = () => { touched.value = true }
onMounted(() => { form = root.value?.closest('form') || null; form?.addEventListener('input', touch) })
onBeforeUnmount(() => form?.removeEventListener('input', touch))
function openTemplate(event: Event) { if (touched.value && !confirm(t('打开回卡邮件模板设置？请先保存当前页面；尚未保存的收卡或回卡资料不会保留。'))) event.preventDefault() }
</script>

<template>
  <div ref="root" class="grid gap-4">
    <h3 class="flex items-center gap-2 text-sm font-semibold"><CalendarClock class="size-4 text-primary" />{{ t('回卡安排') }}</h3>
    <div class="grid gap-4 sm:grid-cols-2">
      <Field :label="t('是否已经回卡')" :for="`${prefix}Replied`">
        <NativeSelect :id="`${prefix}Replied`" v-model="replied"><option value="">{{ t('请选择') }}</option><option value="yes">{{ t('是，已经回卡') }}</option><option value="no">{{ t('否，尚未回卡') }}</option></NativeSelect>
      </Field>
      <Field v-show="pending" :id="`${prefix}ScheduleLabel`" :label="t('是否需要排期回卡')" :for="`${prefix}Scheduled`">
        <NativeSelect :id="`${prefix}Scheduled`" v-model="scheduledValue"><option value="no">{{ t('暂不安排') }}</option><option value="yes">{{ t('是，加入待寄出排期') }}</option></NativeSelect>
      </Field>
    </div>
    <fieldset v-show="scheduled" :id="`${prefix}Details`" :disabled="!scheduled" class="grid gap-4 rounded-xl border bg-muted/30 p-4">
      <div class="grid gap-4 sm:grid-cols-2">
        <Field :label="t('收件人（选填）')" :for="`${prefix}Name`"><Input :id="`${prefix}Name`" v-model="name" maxlength="128" autocomplete="off" /></Field>
        <Field :label="t('对方邮箱（选填）')" :for="`${prefix}Email`"><Input :id="`${prefix}Email`" v-model="email" type="email" maxlength="254" autocomplete="off" /></Field>
      </div>
      <Field :label="t('对方回卡地址（选填）')" :for="`${prefix}Address`"><Textarea :id="`${prefix}Address`" v-model="address" rows="3" maxlength="2000" autocomplete="off" /></Field>
      <div class="grid gap-4 sm:grid-cols-2">
        <DateParts v-model="planned" :id-prefix="`${prefix}Plan`" :label="t('计划寄出日期（选填）')" :labels="[t('计划寄出年份'), t('计划寄出月份'), t('计划寄出日')]" />
        <input :id="`${prefix}Date`" type="hidden" :value="planned">
        <Field :label="t('备注（选填）')" :for="`${prefix}Notes`"><Textarea :id="`${prefix}Notes`" v-model="notes" rows="2" maxlength="2000" class="min-h-10" /></Field>
      </div>
      <label v-show="mailShown" :id="`${prefix}MailLabel`" class="flex items-center gap-2.5 text-sm">
        <input :id="`${prefix}Mail`" v-model="mail" type="checkbox" class="size-4 accent-primary" :disabled="mailDisabled">{{ t('发送 QSL 妥收邮件，并告知将安排回卡') }}
      </label>
      <a v-show="mailAllowed" :id="`${prefix}MailTemplate`" href="/account?kind=receipt#tab-templates" class="text-xs font-medium text-primary hover:underline" @click="openTemplate">{{ t('回卡邮件模板设置') }}</a>
    </fieldset>
    <p :id="`${prefix}Notice`" role="status" class="text-sm text-muted-foreground empty:hidden">{{ notice }}</p>
  </div>
</template>
