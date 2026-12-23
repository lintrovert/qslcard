<script setup lang="ts">
// 系统设置 → 发信服务器: the outgoing mail server shared by the whole site (system administrator only; the server
// answers 403 to anyone else and the card stays hidden). The mailbox part is MailProviderFields: provider presets with
// their guides, a password / authorization code (write-only) or Google / Microsoft sign-in (OAuth). A preset sends as
// the signed-in account, so the sender address follows it. The Google / Microsoft apps that OAuth sign-in uses are set in
// 系统设置 → 账户管理 → OAuth 应用 (MailOAuthAppsCard); apps saved there while this card is open are picked up here.
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { ArrowRight, Server } from 'lucide-vue-next'
import { api, ApiError } from '@/lib/api'
import { t } from '@/lib/i18n'
import { mailOAuthReturnText, mailPresets, savedOAuthApps, takeMailOAuthReturn, type MailAuth, type MailForm, type MailOAuthInfo, type MailOAuthReturn, type MailProvider } from '@/lib/mail-providers'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'
import MailProviderFields from './MailProviderFields.vue'

interface Mail {
  enabled: boolean; transport: string; provider: MailProvider; auth_type: MailAuth; host: string; port: number; encryption: string; auth: boolean; username: string
  from_address: string; from_name: string; reply_to: string; timeout: number; password_set?: boolean; oauth?: MailOAuthInfo
}
const saved = ref<Mail | null>(null)
const oauth = ref<MailOAuthInfo | null>(null)
const mail = reactive({ shown: false, ready: false, busy: false, enabled: false, transport: 'smtp', from_address: '', from_name: '', reply_to: '', timeout: '15', status: '', error: false })
const form = reactive<MailForm>({ provider: 'custom', auth_type: 'password', host: '', port: 587, encryption: 'tls', auth: true, username: '', password: '' })
function fillMail(data: Mail) {
  saved.value = data; oauth.value = data.oauth || null
  Object.assign(mail, { enabled: data.enabled, transport: data.transport, from_address: data.from_address, from_name: data.from_name, reply_to: data.reply_to, timeout: String(data.timeout) })
  Object.assign(form, { provider: data.provider in mailPresets ? data.provider : 'custom', auth_type: data.auth_type === 'oauth' ? 'oauth' : 'password', host: data.host, port: data.port, encryption: data.encryption, auth: data.auth, username: data.auth_type === 'oauth' ? '' : data.username, password: '' })
}
const custom = computed(() => form.provider === 'custom')
// a mail service sends only as the signed-in account: the authorized one, or the account typed in
const sender = computed(() => custom.value ? mail.from_address : form.auth_type === 'oauth' ? (oauth.value?.account?.email || '') : form.username)
const passwordState = computed(() => {
  const s = saved.value
  const changed = s && (form.host.trim() !== s.host || form.username.trim() !== s.username || !s.auth || s.transport !== 'smtp' || s.auth_type !== 'password')
  return !s?.password_set ? t('尚未设置密码。') : changed ? t('已修改主机或用户名，须重新填写密码。') : t('已设置（不显示）；留空则保留原密码。')
})
const collect = () => ({
  enabled: mail.enabled, transport: mail.transport, provider: form.provider, auth_type: form.auth_type, host: form.host.trim(), port: Number(form.port), encryption: form.encryption,
  auth: form.auth, username: form.username.trim(), password: form.password, from_address: sender.value.trim(), from_name: mail.from_name.trim(), reply_to: mail.reply_to.trim(), timeout: Number(mail.timeout),
})
async function runMail(label: string, action: () => Promise<string>) {
  if (mail.busy) return
  mail.busy = true; mail.status = t(label); mail.error = false
  try { mail.status = await action() } catch (error) { mail.status = (error as Error).message; mail.error = true }
  finally { mail.busy = false }
}
const saveMail = () => runMail('正在保存', async () => { fillMail(await api<Mail>('/mail-settings.php', { method: 'PUT', body: JSON.stringify(collect()) }, true)); return t('发信设置已保存并生效。') })
const testMail = () => runMail('正在连接', async () => t((await api<{ message: string }>('/mail-settings.php', { method: 'POST', body: JSON.stringify({ action: 'test', settings: collect() }) }, true)).message))
const load = () => api<Mail>('/mail-settings.php', { cache: 'no-store' }, true)
const reload = () => load().then(fillMail).catch(() => {})
// apps saved in 账户管理 while this card is open: only which providers can sign in changes, the unsaved form stays
watch(savedOAuthApps, apps => { if (apps && oauth.value) oauth.value = { ...oauth.value, available: apps.available, apps: apps.apps } })
const report = (text: string, error: boolean) => { mail.status = text; mail.error = error }

/** Back from Google / Microsoft: reopen that mailbox with OAuth and say how it went. */
function comeBack(back: MailOAuthReturn) {
  if (back.mailbox && mailPresets[back.mailbox].auth.includes('oauth')) {
    const p = mailPresets[back.mailbox]
    mail.transport = 'smtp'; Object.assign(form, { provider: back.mailbox, auth_type: 'oauth', host: p.host, port: p.port, encryption: p.encryption, auth: true })
    if (back.result === 'connected') mail.enabled = true   // a mailbox was just signed in to send with
  }
  const line = mailOAuthReturnText(back, oauth.value?.account?.email)
  report(line.text, line.error)
}
onMounted(() => {
  const back = takeMailOAuthReturn()
  load()
    .then(data => { fillMail(data); mail.shown = mail.ready = true; if (back) comeBack(back) })
    .catch(error => { if (![401, 403].includes((error as ApiError).status)) { mail.shown = true; mail.status = error.message; mail.error = true } })
})
const check = 'size-4 accent-primary'
</script>

<template>
<div class="grid gap-5">
<SettingsCard id="mailServerSection" :hidden="!mail.shown" :title="t('发信服务器（SMTP）')" :icon="Server">
  <details id="mailServerDetails" open class="grid gap-4">
    <summary class="sr-only">{{ t('发信服务器（SMTP）') }}</summary>
    <p class="text-xs leading-relaxed text-muted-foreground">{{ t('全站共用，仅系统管理员可修改。选择邮箱服务商后自动填写服务器；Gmail、Outlook 和 Microsoft 365 可使用账号授权，无需填写密码。密码和授权码保存后不再显示。修改在保存后立即生效。') }}</p>
    <p id="mailOAuthAppsNote" class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground">{{ t('账号授权使用的 Google / Microsoft OAuth 应用在“账户管理”中设置，与账号登录共用。') }}<RouterLink id="mailOAuthAppsNoteLink" :to="{ path: '/system', hash: '#tab-users' }" class="inline-flex items-center gap-1 font-medium text-primary hover:underline">{{ t('前往设置') }}<ArrowRight class="size-3" /></RouterLink></p>
    <form id="mailServerForm" class="mt-4" @submit.prevent="saveMail">
      <fieldset id="mailServerFields" :disabled="!mail.ready || mail.busy" class="grid gap-4 sm:grid-cols-2">
        <label class="flex items-center gap-2.5 text-sm font-medium sm:col-span-2"><input id="mailEnabled" v-model="mail.enabled" type="checkbox" role="switch" :class="check">{{ t('启用邮件发送') }}</label>
        <Field :label="t('发信方式')" for="mailTransport"><NativeSelect id="mailTransport" v-model="mail.transport"><option value="smtp">SMTP</option><option value="mail">PHP mail()</option></NativeSelect></Field>
        <div id="mailSmtpFields" :hidden="mail.transport !== 'smtp'" class="rounded-xl border bg-muted/30 p-4 sm:col-span-2">
          <MailProviderFields prefix="mail" target="site" :form="form" :oauth="oauth" :password-hint="passwordState" @status="report" @disconnected="reload" />
        </div>
        <Field :label="t('发件人邮箱')" for="mailFromAddress" :hint="custom || mail.transport !== 'smtp' ? '' : t('邮箱服务商仅允许使用登录账号发信。')">
          <Input v-if="custom || mail.transport !== 'smtp'" id="mailFromAddress" v-model="mail.from_address" type="email" maxlength="254" autocomplete="off" />
          <Input v-else id="mailFromAddress" :model-value="sender" type="email" readonly />
        </Field>
        <Field :label="t('发件人名称')" for="mailFromName"><Input id="mailFromName" v-model="mail.from_name" maxlength="128" /></Field>
        <Field :label="t('回复邮箱（选填）')" for="mailReplyTo" :hint="t('发给访客的邮件（寄卡通知、回卡通知、申请确认）始终回复至台站所有者邮箱，新申请提醒回复至申请人邮箱。验证码、密码找回等系统邮件和发给台站所有者的提醒，留空时回复至发信邮箱，填写后回复至此地址。')"><Input id="mailReplyTo" v-model="mail.reply_to" type="email" maxlength="254" autocomplete="off" /></Field>
        <Field :label="t('超时（秒）')" for="mailTimeout"><Input id="mailTimeout" v-model="mail.timeout" type="number" min="3" max="60" inputmode="numeric" /></Field>
        <div class="flex flex-wrap gap-2 sm:col-span-2">
          <Button id="mailServerSave" type="submit">{{ t('保存发信设置') }}</Button>
          <Button id="mailServerTest" variant="outline" @click="testMail">{{ t('测试连接（不发信）') }}</Button>
        </div>
      </fieldset>
    </form>
    <StatusLine id="mailServerStatus" class="mt-3" :text="mail.status" :error="mail.error" />
  </details>
</SettingsCard>
</div>
</template>
