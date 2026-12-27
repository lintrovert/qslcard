<script setup lang="ts">
// The mailbox part of 系统设置 → 发信服务器 (prefix "mail", target "site") and 用户设置 → 邮件 (prefix "mailbox",
// target "own"): provider presets with their own guides, how to sign in (password / authorization code, or OAuth with
// Google / Microsoft), then the server. A preset fills in and locks the server; "其他邮箱" leaves it free (the system
// administrator may also pick any port, no encryption or no sign-in). OAuth sign-in leaves the page and comes back.
import { computed } from 'vue'
import { ExternalLink, KeyRound, LogIn, Unlink } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { disconnectMailOAuth, mailPresets, mailProviderOrder, oauthNames, preferredAuth, startMailOAuth, type MailForm, type MailOAuthInfo, type MailProvider } from '@/lib/mail-providers'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import NearSave from '@/components/ui/NearSave.vue'

const props = defineProps<{
  prefix: string; target: 'site' | 'own'; form: MailForm; oauth: MailOAuthInfo | null
  passwordHint?: string; passwordPlaceholder?: string; passwordRequired?: boolean
  dirty: (item: keyof MailForm) => boolean; save: () => unknown   // the mailbox is saved as one: its server, account and password belong together
}>()
const emit = defineEmits<{ status: [text: string, error: boolean]; disconnected: [] }>()
const site = computed(() => props.target === 'site')
const id = (name: string) => props.prefix + name
const preset = computed(() => mailPresets[props.form.provider])
const custom = computed(() => props.form.provider === 'custom')
const oauthName = computed(() => preset.value.oauth ? oauthNames[preset.value.oauth] : '')
const appReady = computed(() => !!preset.value.oauth && !!props.oauth?.available.includes(preset.value.oauth))
const account = computed(() => props.oauth?.account && props.oauth.account.provider === preset.value.oauth ? props.oauth.account : null)
const signsIn = computed(() => !site.value || props.form.auth)

function pick(provider: MailProvider) {
  const p = mailPresets[provider], form = props.form
  form.provider = provider
  form.auth_type = preferredAuth(provider, props.oauth)
  if (provider !== 'custom') Object.assign(form, { host: p.host, port: p.port, encryption: p.encryption, auth: true })
}
async function start() {
  emit('status', t('正在前往 {0} 登录页', [oauthName.value]), false)
  try { await startMailOAuth(props.form.provider, props.target) }
  catch (error) { emit('status', (error as Error).message, true) }
}
async function disconnect() {
  const warning = site.value ? '解除授权后，全站邮件将停止发送，直到重新设置发信邮箱。确定解除？' : '解除授权后，邮件将改由全站邮箱发送。确定解除？'
  if (!confirm(t(warning))) return
  try { await disconnectMailOAuth(props.target); emit('status', t('已解除授权。'), false); emit('disconnected') }
  catch (error) { emit('status', (error as Error).message, true) }
}
</script>

<template>
  <div class="grid gap-4 sm:grid-cols-2">
    <Field :label="t('邮箱服务商')" :for="id('Provider')" :dirty="dirty('provider')" :save="save">
      <NativeSelect :id="id('Provider')" :model-value="form.provider" @update:model-value="pick($event as MailProvider)">
        <option v-for="key in mailProviderOrder" :key="key" :value="key">{{ t(mailPresets[key].name) }}</option>
      </NativeSelect>
    </Field>
    <Field v-if="preset.auth.length > 1" :label="t('登录方式')" :dirty="dirty('auth_type')" :save="save">
      <div class="inline-flex w-fit rounded-lg border p-0.5" role="radiogroup" :aria-label="t('登录方式')">
        <label v-for="way in preset.auth" :key="way" class="cursor-pointer rounded-md px-3 py-1 text-sm has-checked:bg-primary has-checked:text-primary-foreground">
          <input :id="id(way === 'oauth' ? 'AuthOauth' : 'AuthPassword')" v-model="form.auth_type" type="radio" :name="id('-auth-type')" :value="way" class="sr-only">{{ way === 'oauth' ? t('{0} 账号授权', [oauthName]) : t(preset.secret) }}
        </label>
      </div>
    </Field>

    <div :id="id('Guide')" class="grid gap-1.5 rounded-lg border border-dashed px-3 py-2.5 text-xs leading-relaxed text-muted-foreground sm:col-span-2">
      <template v-if="form.auth_type === 'oauth'"><p>{{ t(preset.oauthHow || '') }}</p></template>
      <template v-else>
        <p><span class="font-medium text-foreground">{{ t('密码框填写：{0}', [t(preset.secret)]) }}</span></p>
        <p>{{ t(preset.how) }}</p>
        <p v-if="preset.caution" class="text-warning">{{ t(preset.caution) }}</p>
      </template>
      <a v-if="preset.link" :id="id('GuideLink')" :href="preset.link" target="_blank" rel="noopener noreferrer" class="inline-flex w-fit items-center gap-1 font-medium text-primary hover:underline">{{ t('查看 {0} 官方说明', [t(preset.name)]) }}<ExternalLink class="size-3" /></a>
    </div>

    <div v-if="form.auth_type === 'oauth'" :id="id('OAuth')" class="grid gap-3 rounded-lg border bg-muted/30 p-3 sm:col-span-2">
      <p v-if="!appReady" :id="id('OAuthMissing')" class="text-sm text-warning">
        {{ site ? t('请先在“系统设置 → 账户管理 → OAuth 应用”中填写 {0} 的客户端 ID 和客户端密钥。', [oauthName]) : t('系统管理员尚未开放 {0} 账号授权，请改用其他邮箱或登录方式。', [oauthName]) }}
        <RouterLink v-if="site" :id="id('OAuthAppsLink')" :to="{ path: '/system', hash: '#tab-users' }" class="font-medium text-primary hover:underline">{{ t('前往设置') }}</RouterLink>
      </p>
      <template v-else>
        <p :id="id('OAuthAccount')" :class="['flex flex-wrap items-center gap-1.5 text-sm', account?.status === 'expired' ? 'text-warning' : '']">
          <KeyRound class="size-4 shrink-0" />
          <template v-if="!account">{{ t('尚未授权。') }}</template>
          <template v-else-if="account.status === 'expired'">{{ t('{0} 的授权已失效，请重新授权。', [account.email]) }}</template>
          <template v-else>{{ t('已授权：') }}<span class="font-medium break-all">{{ account.email }}</span></template>
        </p>
        <div class="flex flex-wrap gap-2">
          <Button :id="id('OAuthStart')" type="button" @click="start"><LogIn />{{ account ? t('重新授权') : t('使用 {0} 账号授权', [oauthName]) }}</Button>
          <Button v-if="account" :id="id('OAuthDisconnect')" type="button" variant="outline" @click="disconnect"><Unlink />{{ t('解除授权') }}</Button>
        </div>
        <p class="text-xs text-muted-foreground">{{ t('授权时将跳转到 {0} 登录页，完成后返回本页；未保存的修改不会保留。', [oauthName]) }}</p>
      </template>
    </div>

    <NearSave v-if="site && custom" inline class="sm:col-span-2" :label="t('需要身份验证')" :dirty="dirty('auth')" :save="save"><label class="flex items-center gap-2.5 text-sm"><input :id="id('Auth')" v-model="form.auth" type="checkbox" role="switch" class="size-4 accent-primary">{{ t('需要身份验证') }}</label></NearSave>
    <div v-if="form.auth_type !== 'oauth'" :id="id('AuthFields')" :hidden="!signsIn" class="grid gap-4 sm:col-span-2 sm:grid-cols-2">
      <Field :label="site && custom ? t('用户名') : t('邮箱地址（账号）')" :for="id('Username')" :dirty="dirty('username')" :save="save">
        <Input :id="id('Username')" v-model="form.username" :type="site && custom ? 'text' : 'email'" autocomplete="username" maxlength="254" spellcheck="false" :required="signsIn" />
      </Field>
      <Field :label="t(preset.secret)" :for="id('Password')" :dirty="dirty('password')" :save="save">
        <Input :id="id('Password')" v-model="form.password" type="password" autocomplete="new-password" maxlength="1024" :required="signsIn && !!passwordRequired" :placeholder="passwordPlaceholder" />
        <template v-if="passwordHint" #hint><span :id="id('PasswordState')">{{ passwordHint }}</span></template>
      </Field>
    </div>

    <Field :label="t('SMTP 服务器')" :for="id('Host')" :dirty="custom && dirty('host')" :save="save"><Input :id="id('Host')" v-model="form.host" maxlength="253" required spellcheck="false" autocomplete="off" :readonly="!custom" class="font-mono text-xs" /></Field>
    <div class="grid grid-cols-2 gap-3">
      <Field :label="t('端口')" :for="id('Port')" :dirty="custom && dirty('port')" :save="save">
        <Input v-if="site && custom" :id="id('Port')" v-model.number="form.port" type="number" min="1" max="65535" inputmode="numeric" />
        <NativeSelect v-else :id="id('Port')" v-model.number="form.port" :disabled="!custom"><option v-for="port in [465, 587, 25, 2525]" :key="port" :value="port">{{ port }}</option></NativeSelect>
      </Field>
      <Field :label="t('加密方式')" :for="id('Encryption')" :dirty="custom && dirty('encryption')" :save="save">
        <NativeSelect :id="id('Encryption')" v-model="form.encryption" :disabled="!custom">
          <option value="ssl">SSL/TLS</option><option value="tls">STARTTLS</option><option v-if="site" value="none">{{ t('不加密') }}</option>
        </NativeSelect>
      </Field>
    </div>
  </div>
</template>
