<script setup lang="ts">
// Mail notice for the recipient: pick a matching visitor request (fills its e-mail) or type an address; once a
// notice has been triggered the fields lock and only send / retry remain.
import { computed, ref, watch } from 'vue'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { site } from '@/lib/site'
import type { Card, NoticeDraft } from '@/lib/records'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'

interface Request { id: number; date: string; time: string; band: string; mode: string; station_id: string | number; email?: string }
const draft = defineModel<NoticeDraft>({ required: true })
const props = defineProps<{ card: Card | null; callSign: string; saving?: boolean }>()
const emit = defineEmits<{ updated: [card: Card] }>()

const names: Record<string, string> = {
  draft: '尚未触发通知', pending: '等待发送', sending: '正在发送，结果待刷新', sent: '已提交邮件服务',
  failed: '连接或认证失败，邮件未提交', unknown: '发送结果不确定，重试前须核查',
}
const requests = ref<Request[]>([])
const message = ref('')
const looking = ref(false)
const sending = ref(false)
let generation = 0

const notice = computed(() => props.card?.notification_status || '')
const locked = computed(() => (!!notice.value && notice.value !== 'draft') || !!props.saving)
const statusText = computed(() => props.card ? t(names[notice.value] || '此记录未安排寄卡通知') + (props.card.notification_error ? `：${props.card.notification_error}` : '') : '')
const canRetry = computed(() => !!props.card && ['draft', 'pending', 'failed', 'unknown', 'sending'].includes(notice.value))
const retryLabel = computed(() => (notice.value === 'draft' ? t('发送通知') : notice.value === 'pending' ? t('继续发送') : t('重试通知')))
const selected = computed(() => requests.value.find(item => String(item.id) === draft.value.request_id))

// Typing another call sign drops choices that belonged to the previous one.
watch(() => props.callSign, () => {
  if (locked.value) return
  generation++; requests.value = []; draft.value.request_id = '0'; draft.value.email = ''; message.value = ''
})
watch(() => draft.value.request_id, () => {
  draft.value.email = selected.value?.email || ''
  if (selected.value) message.value = selected.value.email ? '' : t('该申请未填写通知邮箱')
})

async function lookup() {
  const call = props.callSign.trim().toUpperCase(), revision = ++generation
  looking.value = true; message.value = t('正在读取申请')
  try {
    const result = await api<Request[]>(`/notifications.php?callsign=${encodeURIComponent(call)}`)
    if (revision !== generation || locked.value) return
    requests.value = result; draft.value.request_id = '0'; draft.value.email = ''
    message.value = result.length ? t('找到 {0} 条申请', [result.length]) : t('没有匹配的开放电台申请')
  } catch (error) { if (revision === generation) message.value = (error as Error).message }
  finally { looking.value = false }
}

async function retry() {
  const card = props.card
  if (!card) return
  if (notice.value === 'draft' && (draft.value.email !== (card.notification_email || '') || draft.value.request_id !== '0' || props.callSign.trim().toUpperCase() !== card.call_sign)) {
    message.value = t('通知资料已修改，请先保存记录再发送。'); return
  }
  const uncertain = ['unknown', 'sending'].includes(notice.value)
  if (uncertain && !confirm(t('请先检查收件箱或邮件服务日志。已确认此前未收到邮件，并接受重试可能产生重复邮件？'))) return
  sending.value = true; message.value = ''
  try {
    const action = notice.value === 'draft' ? 'send' : notice.value === 'pending' ? 'dispatch' : 'retry'
    const result = await api<{ status: string; last_error: string | null; sent_at: string | null }>('/notifications.php', { method: 'POST', body: JSON.stringify({ action, card_id: card.id, confirm_unknown: uncertain }) })
    emit('updated', { ...card, notification_status: result.status, notification_error: result.last_error, notification_sent_at: result.sent_at })
  } catch (error) { message.value = (error as Error).message }
  finally { sending.value = false }
}
defineExpose({ payload: () => (notice.value && notice.value !== 'draft' ? null : { email: draft.value.email.trim(), request_id: Number(draft.value.request_id) }) })
</script>

<template>
  <div id="notificationSection" class="grid gap-4">
    <fieldset id="notificationDraft" class="grid gap-4" :disabled="locked">
      <div v-if="site.requests_available !== false" class="flex flex-wrap items-end gap-3">
        <Field :label="t('关联申请')" for="notificationRequest" class="min-w-0 flex-1">
          <NativeSelect id="notificationRequest" v-model="draft.request_id">
            <option value="0">{{ t('不关联 / 手动填写邮箱') }}</option>
            <option v-for="item in requests" :key="item.id" :value="String(item.id)">{{ t('#{0} · {1} {2} UTC · {3} {4} · 台站 {5}', [item.id, item.date, item.time, item.band, item.mode, item.station_id]) }}</option>
          </NativeSelect>
        </Field>
        <Button id="notificationLookup" variant="outline" :disabled="looking || !callSign.trim()" @click="lookup">{{ t('读取来卡申请') }}</Button>
      </div>
      <Field :label="t('通知邮箱（选填）')" for="notificationEmail">
        <Input id="notificationEmail" v-model="draft.email" type="email" maxlength="254" autocomplete="off" :readonly="!!selected" />
        <template #hint><a href="/account#tab-templates" class="text-primary hover:underline">{{ t('邮件模板') }}</a></template>
      </Field>
    </fieldset>
    <div v-if="statusText || message || canRetry" class="flex flex-wrap items-center gap-3 rounded-md bg-muted px-3 py-2">
      <p id="notificationStatus" class="flex-1 text-sm" role="status" aria-live="polite">{{ message || statusText }}</p>
      <Button v-if="canRetry" id="notificationRetry" size="sm" variant="outline" :disabled="sending || saving" @click="retry">{{ retryLabel }}</Button>
    </div>
  </div>
</template>
