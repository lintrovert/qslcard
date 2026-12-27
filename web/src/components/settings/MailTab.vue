<script setup lang="ts">
// 用户设置 → 邮件: which mailbox this account sends from (MailboxCard: the site mailbox or a member's own) and receipt
// alerts (an e-mail to the owner when a visitor confirms a card). The site-wide SMTP server is in 系统设置 → 发信服务器
// (MailServerCard); the templates follow below in the same tab (NotificationsPage).
import { computed, onMounted, reactive } from 'vue'
import { BellRing } from 'lucide-vue-next'
import { api, ApiError } from '@/lib/api'
import { useEdits } from '@/lib/edits'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import NearSave from '@/components/ui/NearSave.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'
import MailboxCard from './MailboxCard.vue'
import SiteFeatureNote from './SiteFeatureNote.vue'

// ---- receipt alerts ----
interface Alerts { enabled: boolean; include_message: boolean; recipient?: { ready?: boolean; email?: string; reason?: string } }
const alerts = reactive({ shown: false, ready: false, busy: false, enabled: false, message: true, recipient: null as Alerts['recipient'] | null, status: '', error: false })
const edits = useEdits(alerts, ['enabled', 'message'])
function fillAlerts(data: Alerts, items?: string[]) { edits.take({ enabled: !!data.enabled, message: !!data.include_message }, items); alerts.recipient = data.recipient || {} }
const recipientText = computed(() => { const r = alerts.recipient; if (!r) return ''; return r.ready ? t('提醒将发送到：') + r.email : t('暂时无法发送提醒：') + t(r.reason || '收件邮箱未就绪。') })
/** Both as set, or only these items. */
async function put(items?: string[]) {
  if (!alerts.ready || alerts.busy) return false
  alerts.busy = true; alerts.status = items ? '' : t('正在保存'); alerts.error = false
  try {
    const v = edits.values(items)
    fillAlerts(await api<Alerts>('/receipt-alerts.php', { method: 'PUT', body: JSON.stringify({ enabled: v.enabled, include_message: v.message }) }, true), items)
    return true
  } finally { alerts.busy = false }
}
async function saveAlerts() {
  try { if (await put()) alerts.status = t('签收提醒设置已保存。') }
  catch (error) { alerts.status = (error as Error).message; alerts.error = true }
}

// answers 401/403 for accounts that may not use it: the card then stays hidden
const hiddenFor = (error: unknown) => [401, 403].includes((error as ApiError).status)
onMounted(() => {
  api<Alerts>('/receipt-alerts.php', { cache: 'no-store' }, true)
    .then(data => { fillAlerts(data); alerts.shown = alerts.ready = true })
    .catch(error => { if (!hiddenFor(error)) { alerts.shown = true; alerts.status = error.message; alerts.error = true } })
})
const check = 'size-4 accent-primary'
</script>

<template>
  <div class="grid gap-5">
    <MailboxCard />
    <SettingsCard id="receiptAlertSection" :hidden="!alerts.shown" :title="t('签收提醒')" :description="t('对方扫码签收后，向已验证的管理员邮箱发送提醒。每张卡片仅在首次签收时提醒一次。')" :icon="BellRing">
      <SiteFeatureNote feature="receipt_alerts" />
      <form id="receiptAlertForm" @submit.prevent="saveAlerts">
        <fieldset id="receiptAlertFields" :disabled="!alerts.ready || alerts.busy" class="grid gap-3">
          <NearSave inline :label="t('对方签收时发送邮件提醒')" :dirty="edits.dirty('enabled')" :save="() => put(['enabled'])"><label class="flex items-center gap-2.5 text-sm"><input id="receiptAlertEnabled" v-model="alerts.enabled" type="checkbox" role="switch" :class="check">{{ t('对方签收时发送邮件提醒') }}</label></NearSave>
          <NearSave inline :label="t('邮件中附上对方留言')" :dirty="edits.dirty('message')" :save="() => put(['message'])"><label class="flex items-center gap-2.5 text-sm"><input id="receiptAlertMessage" v-model="alerts.message" type="checkbox" role="switch" :class="check" :disabled="!alerts.enabled">{{ t('邮件中附上对方留言') }}</label></NearSave>
          <p id="receiptAlertRecipient" :class="['text-xs', alerts.recipient?.ready ? 'text-muted-foreground' : 'text-warning']">{{ recipientText }}</p>
          <div><Button id="receiptAlertSave" type="submit">{{ t('保存签收提醒') }}</Button></div>
        </fieldset>
      </form>
      <StatusLine id="receiptAlertStatus" :text="alerts.status" :error="alerts.error" />
    </SettingsCard>
  </div>
</template>
