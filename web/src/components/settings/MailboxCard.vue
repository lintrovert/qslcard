<script setup lang="ts">
// 用户设置 → 邮件 → 发信邮箱: a member's mails go out from the site mailbox (系统设置 → 发信服务器) or from their own.
// Picking a provider fills in its SMTP server, port and encryption and shows its own guide (MailProviderFields): a
// password or authorization code (授权码 for QQ / 163, an app password for Gmail …), or Google / Microsoft sign-in
// (OAuth) for Gmail, Outlook.com and Microsoft 365. The password is never shown again; left blank it keeps the saved one.
// Back from a sign-in (?mail_oauth=…&mailbox=…) the card reopens that mailbox, ready to save. The system
// administrator only sees a pointer to 系统设置 → 发信服务器, which is their mailbox.
import { computed, onMounted, reactive } from 'vue'
import { RouterLink } from 'vue-router'
import { MailCheck, PlugZap } from 'lucide-vue-next'
import { api, ApiError } from '@/lib/api'
import { t } from '@/lib/i18n'
import { mailOAuthReturnText, mailPresets, preferredAuth, takeMailOAuthReturn, type MailAuth, type MailForm, type MailOAuthInfo, type MailOAuthReturn, type MailProvider } from '@/lib/mail-providers'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'
import MailProviderFields from './MailProviderFields.vue'

interface Saved { provider: MailProvider; auth_type: MailAuth; host: string; port: number; encryption: 'ssl' | 'tls'; username: string; from_name: string; password_set: boolean }
interface Answer { member: boolean; site_ready: boolean; mode?: 'site' | 'own'; settings?: Saved | null; oauth?: MailOAuthInfo }
const state = reactive({ shown: false, ready: false, busy: false, member: false, siteReady: false, mode: 'site' as 'site' | 'own', saved: null as Saved | null, oauth: null as MailOAuthInfo | null, status: '', error: false })
const form = reactive<MailForm>({ provider: 'qq', auth_type: 'password', host: mailPresets.qq.host, port: mailPresets.qq.port, encryption: mailPresets.qq.encryption, auth: true, username: '', password: '' })
const sender = reactive({ name: '' })
// the stored password is kept only while the server and account stay the same (the server checks the same rule)
const keepsPassword = computed(() => !!state.saved?.password_set && state.saved.auth_type === 'password' && state.saved.host === form.host.trim() && state.saved.username === form.username.trim())

function fill(data: Answer) {
  state.member = data.member; state.siteReady = data.site_ready; state.oauth = data.oauth || null
  state.mode = data.mode === 'own' ? 'own' : 'site'; state.saved = data.settings || null
  if (state.saved) {
    const s = state.saved, provider: MailProvider = s.provider in mailPresets ? s.provider : 'custom'
    // a way of signing in the provider no longer accepts (Outlook.com with a password) opens on the one it does
    const auth = mailPresets[provider].auth.includes(s.auth_type) ? s.auth_type : preferredAuth(provider, state.oauth)
    Object.assign(form, { provider, auth_type: auth, host: s.host, port: s.port, encryption: s.encryption, username: s.auth_type === 'oauth' ? '' : s.username })
    sender.name = s.from_name
  }
  form.password = ''
}
/** Back from Google / Microsoft: reopen that mailbox with OAuth and say how it went. */
function comeBack(back: MailOAuthReturn) {
  if (back.mailbox && mailPresets[back.mailbox].auth.includes('oauth')) {
    const p = mailPresets[back.mailbox]
    state.mode = 'own'; Object.assign(form, { provider: back.mailbox, auth_type: 'oauth', host: p.host, port: p.port, encryption: p.encryption })
  }
  const line = mailOAuthReturnText(back, state.oauth?.account?.email)
  state.status = line.text; state.error = line.error
}
onMounted(() => {
  const back = takeMailOAuthReturn()
  api<Answer>('/account-mail.php', { cache: 'no-store' }, true)
    .then(data => { fill(data); state.shown = state.ready = true; if (back) comeBack(back) })
    .catch(error => { if (![401, 403].includes((error as ApiError).status)) { state.shown = true; state.status = error.message; state.error = true } })
})
const reload = () => api<Answer>('/account-mail.php', { cache: 'no-store' }, true).then(fill).catch(() => {})
const body = () => ({ provider: form.provider, auth_type: form.auth_type, host: form.host.trim(), port: Number(form.port), encryption: form.encryption, username: form.username.trim(), password: form.password, from_name: sender.name.trim() })
async function save() {
  if (!state.ready || state.busy) return
  state.busy = true; state.status = t('正在保存'); state.error = false
  try {
    fill(await api<Answer>('/account-mail.php', { method: 'PUT', body: JSON.stringify(state.mode === 'own' ? { mode: 'own', ...body() } : { mode: 'site' }) }, true))
    state.status = t('发信邮箱已保存')
  } catch (error) { state.status = (error as Error).message; state.error = true }
  finally { state.busy = false }
}
async function test() {
  if (!state.ready || state.busy) return
  state.busy = true; state.status = t('正在测试连接'); state.error = false
  try { const data = await api<{ message: string }>('/account-mail.php', { method: 'POST', body: JSON.stringify({ action: 'test', settings: body() }) }, true); state.status = t(data.message) }
  catch (error) { state.status = (error as Error).message; state.error = true }
  finally { state.busy = false }
}
const report = (text: string, error: boolean) => { state.status = text; state.error = error }
</script>

<template>
  <SettingsCard id="mailboxSection" :hidden="!state.shown" :title="t('发信邮箱')" :description="t('寄卡通知、申请回复和签收提醒等邮件从这里发出。')" :icon="MailCheck">
    <p v-if="state.ready && !state.member" id="mailboxRootNote" class="text-sm text-muted-foreground">
      {{ t('本站的邮件使用全站发信服务器。') }} <RouterLink to="/system#tab-mail" class="font-medium text-primary hover:underline">{{ t('系统设置 → 发信服务器') }}</RouterLink>
    </p>
    <form v-else id="mailboxForm" @submit.prevent="save">
      <fieldset id="mailboxFields" :disabled="!state.ready || state.busy" class="grid gap-4">
        <div class="inline-flex w-fit rounded-lg border p-0.5" role="radiogroup" :aria-label="t('发信邮箱')">
          <label v-for="mode in (['site', 'own'] as const)" :key="mode" class="cursor-pointer rounded-md px-3 py-1 text-sm has-checked:bg-primary has-checked:text-primary-foreground">
            <input :id="mode === 'site' ? 'mailboxSite' : 'mailboxOwn'" v-model="state.mode" type="radio" name="mailbox-mode" :value="mode" class="sr-only">{{ t(mode === 'site' ? '使用全站邮箱' : '使用自己的邮箱') }}
          </label>
        </div>
        <p v-if="state.mode === 'site'" id="mailboxSiteNote" :class="['text-sm', state.siteReady ? 'text-muted-foreground' : 'text-warning']">
          {{ t(state.siteReady ? '邮件由本站的发信邮箱代发。' : '系统管理员尚未设置全站发信邮箱，暂时无法发信；可以改用自己的邮箱。') }}
        </p>
        <template v-else>
          <MailProviderFields prefix="mailbox" target="own" :form="form" :oauth="state.oauth" :password-required="!keepsPassword"
            :password-placeholder="keepsPassword ? t('已保存，留空不修改') : ''" @status="report" @disconnected="reload" />
          <Field :label="t('发件人名称（可选）')" for="mailboxFromName"><Input id="mailboxFromName" v-model="sender.name" maxlength="128" /></Field>
        </template>
        <div class="flex flex-wrap items-center gap-2">
          <Button id="mailboxSave" type="submit">{{ t('保存发信邮箱') }}</Button>
          <Button v-if="state.mode === 'own'" id="mailboxTest" type="button" variant="outline" @click="test"><PlugZap />{{ t('测试连接') }}</Button>
        </div>
      </fieldset>
    </form>
    <StatusLine id="mailboxStatus" :text="state.status" :error="state.error" />
  </SettingsCard>
</template>
