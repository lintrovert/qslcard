<script setup lang="ts">
// 用户设置 → 邮件 → 发信邮箱: a member's mails go out from the site mailbox (系统设置 → 发信服务器) or from their own.
// Picking a provider fills in its SMTP server, port and encryption, names what goes in the password box (授权码 for QQ /
// 163, an app password for Gmail, the account password for Outlook …) and links to the provider's own guide. The
// password is never shown again; left blank it keeps the saved one. The system administrator only sees a pointer to
// 系统设置 → 发信服务器, which is their mailbox.
import { computed, onMounted, reactive } from 'vue'
import { RouterLink } from 'vue-router'
import { ExternalLink, MailCheck, PlugZap } from 'lucide-vue-next'
import { api, ApiError } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

type Provider = 'qq' | '163' | '126' | 'gmail' | 'outlook' | 'aliyun' | 'exmail' | 'custom'
interface Preset { name: string; host: string; port: number; encryption: 'ssl' | 'tls'; secret: string; how: string; link?: string; caution?: string }
// SMTP settings and credential notes from each provider's own help pages
const presets: Record<Provider, Preset> = {
  qq: { name: 'QQ 邮箱', host: 'smtp.qq.com', port: 465, encryption: 'ssl', secret: '授权码', link: 'https://help.mail.qq.com/detail/106/985',
    how: '在 QQ 邮箱网页版【设置】-【账号与安全】-【安全设置】中开启 POP3/IMAP/SMTP 服务，再点击“生成授权码”。授权码是 16 位，不是 QQ 密码；修改 QQ 密码后需要重新生成。' },
  163: { name: '网易 163 邮箱', host: 'smtp.163.com', port: 465, encryption: 'ssl', secret: '授权码', link: 'https://help.mail.163.com/',
    how: '在 163 邮箱网页版【设置】-【POP3/SMTP/IMAP】中开启 SMTP 服务，再“新增授权密码”。授权码只显示一次，不是邮箱登录密码。' },
  126: { name: '网易 126 邮箱', host: 'smtp.126.com', port: 465, encryption: 'ssl', secret: '授权码', link: 'https://help.mail.163.com/',
    how: '在 126 邮箱网页版【设置】-【POP3/SMTP/IMAP】中开启 SMTP 服务，再“新增授权密码”。授权码只显示一次，不是邮箱登录密码。' },
  gmail: { name: 'Gmail', host: 'smtp.gmail.com', port: 465, encryption: 'ssl', secret: '应用专用密码', link: 'https://support.google.com/accounts/answer/185833',
    how: 'Google 账号需先开启两步验证，然后在“应用专用密码”页面生成 16 位密码填在这里，不是 Google 账号密码。' },
  outlook: { name: 'Outlook / Hotmail', host: 'smtp-mail.outlook.com', port: 587, encryption: 'tls', secret: '密码', link: 'https://support.microsoft.com/office/d088b986-291d-42b8-9564-9c414e2aa040',
    how: '账号为完整的邮箱地址，密码为 Microsoft 账号密码；开启了两步验证的账号请使用应用密码。',
    caution: '微软正在要求第三方程序改用 OAuth 登录，部分账号无法再用密码发信。测试连接失败时，请改用其他邮箱。' },
  aliyun: { name: '阿里邮箱（企业）', host: 'smtp.qiye.aliyun.com', port: 465, encryption: 'ssl', secret: '密码', link: 'https://help.aliyun.com/document_detail/36576.htm',
    how: '账号为完整的邮箱地址，密码为邮箱登录密码；开启了“三方客户端安全密码”的邮箱，请填写生成的安全密码。' },
  exmail: { name: '腾讯企业邮箱', host: 'smtp.exmail.qq.com', port: 465, encryption: 'ssl', secret: '密码', link: 'https://open.work.weixin.qq.com/help2/pc/19886',
    how: '账号为完整的邮箱地址，密码为企业邮箱密码；开启了安全登录的邮箱，请在网页版【设置】-【邮箱绑定】中生成客户端专用密码。企业管理员需要先允许成员使用 SMTP。' },
  custom: { name: '其他邮箱', host: '', port: 465, encryption: 'ssl', secret: '密码或授权码',
    how: '填写邮箱服务商提供的 SMTP 服务器、端口和加密方式；很多邮箱需要先在网页版设置中开启 SMTP 服务，并使用授权码代替登录密码。' },
}
const order: Provider[] = ['qq', '163', '126', 'gmail', 'outlook', 'aliyun', 'exmail', 'custom']

interface Saved { provider: Provider; host: string; port: number; encryption: 'ssl' | 'tls'; username: string; from_name: string; password_set: boolean }
interface Answer { member: boolean; site_ready: boolean; mode?: 'site' | 'own'; settings?: Saved | null }
const state = reactive({ shown: false, ready: false, busy: false, member: false, siteReady: false, mode: 'site' as 'site' | 'own', saved: null as Saved | null, status: '', error: false })
const form = reactive({ provider: 'qq' as Provider, host: presets.qq.host, port: presets.qq.port, encryption: presets.qq.encryption as 'ssl' | 'tls', username: '', password: '', from_name: '' })
const preset = computed(() => presets[form.provider])
// the stored password is kept only while the server and account stay the same (the server checks the same rule)
const keepsPassword = computed(() => !!state.saved?.password_set && state.saved.host === form.host.trim() && state.saved.username === form.username.trim())

function fill(data: Answer) {
  state.member = data.member; state.siteReady = data.site_ready
  state.mode = data.mode === 'own' ? 'own' : 'site'; state.saved = data.settings || null
  if (state.saved) Object.assign(form, { provider: state.saved.provider, host: state.saved.host, port: state.saved.port, encryption: state.saved.encryption, username: state.saved.username, from_name: state.saved.from_name })
  form.password = ''
}
function pick(provider: Provider) {
  const p = presets[provider]
  form.provider = provider
  if (provider !== 'custom') Object.assign(form, { host: p.host, port: p.port, encryption: p.encryption })
}
onMounted(() => {
  api<Answer>('/account-mail.php', { cache: 'no-store' }, true)
    .then(data => { fill(data); state.shown = state.ready = true })
    .catch(error => { if (![401, 403].includes((error as ApiError).status)) { state.shown = true; state.status = error.message; state.error = true } })
})
const body = () => ({ provider: form.provider, host: form.host.trim(), port: Number(form.port), encryption: form.encryption, username: form.username.trim(), password: form.password, from_name: form.from_name.trim() })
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
          <Field :label="t('邮箱服务商')" for="mailboxProvider">
            <NativeSelect id="mailboxProvider" :model-value="form.provider" @update:model-value="pick($event as Provider)">
              <option v-for="key in order" :key="key" :value="key">{{ t(presets[key].name) }}</option>
            </NativeSelect>
          </Field>
          <div id="mailboxGuide" class="grid gap-1.5 rounded-lg border border-dashed px-3 py-2.5 text-xs leading-relaxed text-muted-foreground">
            <p><span class="font-medium text-foreground">{{ t('密码框填写：{0}', [t(preset.secret)]) }}</span></p>
            <p>{{ t(preset.how) }}</p>
            <p v-if="preset.caution" class="text-warning">{{ t(preset.caution) }}</p>
            <a v-if="preset.link" id="mailboxGuideLink" :href="preset.link" target="_blank" rel="noopener noreferrer" class="inline-flex w-fit items-center gap-1 font-medium text-primary hover:underline">{{ t('查看 {0} 官方说明', [t(preset.name)]) }}<ExternalLink class="size-3" /></a>
          </div>
          <div class="grid gap-4 sm:grid-cols-2">
            <Field :label="t('邮箱地址（账号）')" for="mailboxUsername"><Input id="mailboxUsername" v-model="form.username" type="email" autocomplete="username" maxlength="254" required /></Field>
            <Field :label="t(preset.secret)" for="mailboxPassword">
              <Input id="mailboxPassword" v-model="form.password" type="password" autocomplete="new-password" maxlength="1024" :required="!keepsPassword" :placeholder="keepsPassword ? t('已保存，留空不修改') : ''" />
            </Field>
            <Field :label="t('SMTP 服务器')" for="mailboxHost"><Input id="mailboxHost" v-model="form.host" maxlength="253" required spellcheck="false" :readonly="form.provider !== 'custom'" class="font-mono text-xs" /></Field>
            <div class="grid grid-cols-2 gap-3">
              <Field :label="t('端口')" for="mailboxPort">
                <NativeSelect id="mailboxPort" v-model.number="form.port" :disabled="form.provider !== 'custom'"><option v-for="port in [465, 587, 25, 2525]" :key="port" :value="port">{{ port }}</option></NativeSelect>
              </Field>
              <Field :label="t('加密方式')" for="mailboxEncryption">
                <NativeSelect id="mailboxEncryption" v-model="form.encryption" :disabled="form.provider !== 'custom'"><option value="ssl">SSL/TLS</option><option value="tls">STARTTLS</option></NativeSelect>
              </Field>
            </div>
            <Field :label="t('发件人名称（可选）')" for="mailboxFromName" class="sm:col-span-2"><Input id="mailboxFromName" v-model="form.from_name" maxlength="128" /></Field>
          </div>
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
