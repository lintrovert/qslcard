<script setup lang="ts">
// Mails to the other station for one card / request, sent by hand: what each did so far (sent, queued, not sent) and
// "send" / "send again". Sending again something already sent asks first. Works even when the automatic mail is off.
import { ref } from 'vue'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import type { ShipmentCard } from '@/lib/shipments'
import Button from '@/components/ui/Button.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'

interface Mail { kind: string; name: string; node: string; enabled: boolean; sent_at: string | null; last_status: string | null; queued_at: string | null }
interface Overview { email: string; mail_ready?: boolean; mails: Mail[] }
const emit = defineEmits<{ sent: [] }>()
const open = ref(false), busy = ref(''), loading = ref(false), error = ref(''), notice = ref('')
const title = ref(''), data = ref<Overview | null>(null)
let ids: { card_id?: number; plan_id?: number } = {}

async function load() {
  loading.value = true; error.value = ''
  try {
    const query = new URLSearchParams(Object.entries(ids).map(([k, v]) => [k, String(v)])).toString()
    data.value = await api<Overview>('/visitor-mails.php?' + query, { cache: 'no-store' })
  } catch (err) { error.value = (err as Error).message; data.value = null }
  finally { loading.value = false }
}
function edit(card: ShipmentCard) {
  ids = {}
  if (Number(card.id) > 0) ids.card_id = Number(card.id)
  if (card.plan?.id) ids.plan_id = card.plan.id
  title.value = card.call_sign + (card.record_no ? ' · ' + card.record_no : '')
  notice.value = ''; open.value = true; void load()
}
defineExpose({ edit })

const sentText = (value: string) => (value === 'yes' ? t('已发送') : t('已发送：{0} UTC', [value.slice(0, 16)]))
async function send(mail: Mail) {
  if (busy.value) return
  const again = !!mail.sent_at
  if (again && !confirm(t('“{0}”已发送过（{1}），确认再次发送给 {2}？', [t(mail.name), mail.sent_at === 'yes' ? t('时间未记录') : mail.sent_at!.slice(0, 16) + ' UTC', data.value?.email || '']))) return
  busy.value = mail.kind; error.value = ''; notice.value = ''
  try {
    data.value = await api<Overview>('/visitor-mails.php', { method: 'POST', body: JSON.stringify({ ...ids, kind: mail.kind, confirm_resend: again }) })
    notice.value = t('“{0}”已提交发信服务。', [t(mail.name)]); emit('sent')
  } catch (err) { error.value = (err as Error).message }
  finally { busy.value = '' }
}
async function cancel(mail: Mail) {
  if (busy.value) return
  busy.value = mail.kind; error.value = ''; notice.value = ''
  try { data.value = await api<Overview>('/visitor-mails.php', { method: 'POST', body: JSON.stringify({ ...ids, kind: mail.kind, action: 'cancel' }) }); notice.value = t('已取消排定。'); emit('sent') }
  catch (err) { error.value = (err as Error).message }
  finally { busy.value = '' }
}
</script>

<template>
  <NativeDialog id="visitorMailDialog" v-model:open="open" :title="t('对方邮件')" :description="title" close-id="visitorMailClose">
    <div class="grid gap-3">
      <p v-if="data" class="text-sm text-muted-foreground">{{ data.email ? t('收件人：{0}', [data.email]) : t('无可用的收件邮箱。') }}</p>
      <p v-if="data && data.mail_ready === false" class="text-sm text-warning">{{ t('邮件服务尚未启用，无法发送。') }}</p>
      <div v-if="loading && !data" class="h-24 animate-pulse rounded-lg bg-muted" />
      <ul v-if="data" id="visitorMailList" class="divide-y rounded-lg border">
        <li v-for="mail in data.mails" :key="mail.kind" :data-kind="mail.kind" class="flex flex-wrap items-center gap-3 px-3 py-2.5">
          <div class="grid min-w-0 flex-1 gap-0.5 text-sm">
            <strong class="font-medium">{{ t(mail.name) }}</strong>
            <span class="text-xs text-muted-foreground">{{ t(mail.node) }} · {{ mail.enabled ? t('自动发送已开启') : t('自动发送已关闭') }}</span>
            <span :class="['text-xs', mail.sent_at ? 'text-success' : mail.last_status === 'failed' ? 'text-destructive' : 'text-muted-foreground']">
              {{ mail.sent_at ? sentText(mail.sent_at) : mail.queued_at ? t('已排定：{0} UTC', [mail.queued_at.slice(0, 16)]) : mail.last_status === 'failed' ? t('上次发送失败') : t('未发送') }}
            </span>
          </div>
          <Button v-if="mail.queued_at && !mail.sent_at" variant="ghost" size="sm" class="visitor-mail-cancel text-destructive hover:bg-destructive/10 hover:text-destructive" :disabled="!!busy" @click="cancel(mail)">{{ t('取消排定') }}</Button>
          <Button
            variant="outline" size="sm" class="visitor-mail-send" :disabled="!!busy || !data.email || data.mail_ready === false"
            @click="send(mail)"
          >{{ busy === mail.kind ? t('正在发送') : t(mail.sent_at ? '补发' : '发送') }}</Button>
        </li>
        <li v-if="!data.mails.length" class="px-3 py-4 text-center text-sm text-muted-foreground">{{ t('该记录暂无可发送的对方邮件。') }}</li>
      </ul>
      <p id="visitorMailError" role="alert" class="text-sm text-destructive empty:hidden">{{ error }}</p>
      <p id="visitorMailNotice" role="status" class="text-sm text-success empty:hidden">{{ notice }}</p>
      <div class="flex justify-end"><Button variant="outline" @click="open = false">{{ t('关闭') }}</Button></div>
    </div>
  </NativeDialog>
</template>
