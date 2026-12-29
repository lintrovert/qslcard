<script setup lang="ts">
// Sign-in. After success the browser returns to the page that asked for it, but only to known admin addresses.
// A bound Google / Microsoft account can sign in too (lib/login-oauth.ts): the provider's return brings a one-time
// ticket that this tab exchanges for a session, after which the same "save sign-in?" question follows.
import { onMounted, ref } from 'vue'
import { KeyRound, LogIn, RadioTower } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { saveSession } from '@/lib/session'
import { apiBase } from '@/lib/api'
import { publicApi, PublicError } from './publicApi'
import type { OAuthProvider } from '@/lib/mail-providers'
import { loginOAuthNames, loginOAuthResultText, newBrowserSecret, takeBrowserSecret, takeLoginOAuthResult, takeLoginTicket } from '@/lib/login-oauth'
import AuthCard from './AuthCard.vue'
import AuthLink from './AuthLink.vue'
import HomeScreenDialog from '@/components/HomeScreenDialog.vue'
import { canAdd } from '@/lib/home-screen'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import Button from '@/components/ui/Button.vue'

const username = ref(''), password = ref(''), busy = ref(false), error = ref('')
let changed = false
try { changed = sessionStorage.getItem('qsl_password_changed') === '1'; sessionStorage.removeItem('qsl_password_changed') } catch { /* private mode */ }
const passwordChanged = ref(changed)
const homeScreen = ref(false)   // the steps to add the site to a phone's Home Screen
let idle = false
try { idle = sessionStorage.getItem('qsl_signed_out_idle') === '1'; sessionStorage.removeItem('qsl_signed_out_idle') } catch { /* private mode */ }
const signedOutIdle = ref(idle)
// after a successful sign-in: ask every time whether to save it (30 days) or end it after an hour without activity
const pending = ref(''), saving = ref(false)

// Addresses saved by the admin pages before they sent the browser here ("logbook", "qso-receipt?qso_id=3", ...).
const pages = ['', 'shipments', 'received', 'logbook', 'dxcc', 'qso-map', 'card-map', 'eqsl', 'account', 'system', 'notifications', 'platform', 'reply-plans']
const allowed = [
  /^request(?:\?tenant=[a-f0-9]{32})?$/,  /^qso-receipt\?qso_id=[1-9][0-9]*$/,
  /^notifications\?kind=(?:shipping|receipt)$/,
]
function destination(next: string | null) {
  if (typeof next !== 'string') return '/'
  return pages.includes(next) || allowed.some(pattern => pattern.test(next)) ? '/' + next : '/'
}

async function submit() {
  if (busy.value) return
  busy.value = true; error.value = ''
  try {
    const data = await publicApi<{ token: string }>('auth.php', { method: 'POST', body: JSON.stringify({ username: username.value.trim(), password: password.value }), fallback: '登录失败' })
    password.value = ''; pending.value = data.token
  } catch (err) { error.value = err instanceof PublicError ? err.source : '登录失败' }
  finally { busy.value = false }
}
// ---- Google / Microsoft ----
const providers = ref<OAuthProvider[]>([]), oauthMessage = ref(''), oauthStatus = ref('')
async function signInWith(provider: OAuthProvider) {
  if (busy.value) return
  busy.value = true; error.value = ''; oauthMessage.value = ''
  try {
    // the page to return to survives the trip to the provider in this tab
    const back = new URLSearchParams(location.search).get('return')
    if (back) sessionStorage.setItem('qsl_login_return', back)
    const data = await publicApi<{ url: string }>('login-oauth.php', { method: 'POST', body: JSON.stringify({ action: 'signin', provider, browser: newBrowserSecret() }), fallback: '第三方账号登录暂时无法使用，请稍后再试。' })
    window.location.assign(data.url)
  } catch (err) { error.value = err instanceof PublicError ? err.source : '第三方账号登录暂时无法使用，请稍后再试。'; busy.value = false }
}
async function exchange(ticket: string) {
  busy.value = true; oauthStatus.value = t('正在登录')
  try {
    const data = await publicApi<{ token: string }>('auth.php', { method: 'POST', query: { action: 'oauth' }, body: JSON.stringify({ ticket, browser: takeBrowserSecret() }), fallback: '登录失败' })
    pending.value = data.token
  } catch (err) { error.value = err instanceof PublicError ? err.source : '登录失败' }
  finally { busy.value = false; oauthStatus.value = '' }
}
onMounted(() => {
  const ticket = takeLoginTicket(), back = takeLoginOAuthResult()
  if (ticket) void exchange(ticket)
  else if (back) oauthMessage.value = loginOAuthResultText(back.result, back.provider)
  publicApi<{ providers: OAuthProvider[] }>('login-oauth.php').then(data => { providers.value = Array.isArray(data?.providers) ? data.providers : [] }).catch(() => {})
})

async function choose(remember: boolean) {
  if (!pending.value || saving.value) return
  saving.value = true; error.value = ''
  if (remember) {
    // the server keeps this session for 30 days (renewed on use) instead of ending it after an idle hour
    const response = await fetch(`${apiBase}/auth.php?action=remember`, { method: 'POST', headers: { 'X-Admin-Token': pending.value, 'Content-Type': 'application/json' }, body: '{}', credentials: 'omit' }).catch(() => null)
    if (!response?.ok) { error.value = '未能保存登录信息，请重试或选择不保存。'; saving.value = false; return }
  }
  saveSession(pending.value, remember)
  const next = new URLSearchParams(location.search).get('return') || sessionStorage.getItem('qsl_login_return')
  sessionStorage.removeItem('qsl_login_return')
  location.replace(destination(next))
}
</script>

<template>
  <AuthCard :title="t('用户登录')" :icon="RadioTower">
    <p v-if="passwordChanged" class="login-notice mb-5 rounded-lg bg-success/10 px-3.5 py-2.5 text-sm text-success" role="status">{{ t('密码已更新，旧会话已退出，请使用新密码登录。') }}</p>
    <p v-if="signedOutIdle && !pending" id="idleNotice" class="login-notice mb-5 rounded-lg bg-warning/12 px-3.5 py-2.5 text-sm text-warning" role="status">{{ t('因一小时内无操作，已自动退出，请重新登录。') }}</p>
    <div v-if="pending" id="rememberPrompt" class="grid gap-4" role="group" aria-labelledby="rememberTitle">
      <p id="rememberTitle" class="text-base font-semibold">{{ t('保存登录信息？') }}</p>
      <p class="text-sm leading-relaxed text-muted-foreground">{{ t('保存后，此设备的浏览器保持登录 30 天（每次使用后重新计算），直至手动退出；不保存时，一小时无操作即自动退出。公共设备或他人设备请选择不保存。') }}</p>
      <Button id="rememberYes" size="lg" class="w-full" :disabled="saving" @click="choose(true)">{{ t('保存，30 天内保持登录') }}</Button>
      <Button id="rememberNo" size="lg" variant="outline" class="w-full" :disabled="saving" @click="choose(false)">{{ t('不保存，一小时无操作自动退出') }}</Button>
      <p id="rememberError" role="alert" aria-live="polite" class="text-sm text-destructive empty:hidden">{{ error ? t(error) : '' }}</p>
    </div>
    <form v-else id="loginForm" class="grid gap-4" :aria-busy="busy ? 'true' : 'false'" @submit.prevent="submit">
      <Field :label="t('账号')" for="username">
        <Input id="username" v-model="username" autocomplete="username" autocapitalize="none" spellcheck="false" required maxlength="64" />
      </Field>
      <Field :label="t('密码')" for="password">
        <Input id="password" v-model="password" type="password" autocomplete="current-password" required />
      </Field>
      <Button type="submit" size="lg" class="login-submit mt-1 w-full" :disabled="busy"><LogIn />{{ t('登录') }}</Button>
      <div v-if="providers.length" id="loginOAuth" class="grid gap-2.5">
        <p class="flex items-center gap-3 text-xs text-muted-foreground before:h-px before:flex-1 before:bg-border after:h-px after:flex-1 after:bg-border">{{ t('或') }}</p>
        <Button v-for="provider in providers" :id="'loginWith' + loginOAuthNames[provider]" :key="provider" type="button" size="lg" variant="outline" class="w-full" :disabled="busy" @click="signInWith(provider)">
          <KeyRound />{{ provider === 'google' ? t('使用 Google 账号登录') : t('使用 Microsoft 账号登录') }}
        </Button>
      </div>
      <p id="loginOAuthStatus" role="status" aria-live="polite" class="text-sm text-muted-foreground empty:hidden">{{ oauthStatus }}</p>
      <p id="loginError" role="alert" aria-live="polite" class="text-sm text-destructive empty:hidden">{{ error ? t(error) : oauthMessage }}</p>
    </form>
    <template #links>
      <AuthLink to="/password-reset">{{ t('忘记密码') }}</AuthLink>
      <AuthLink to="/register">{{ t('注册账号') }}</AuthLink>
      <AuthLink v-if="canAdd" id="homeScreenLink" @click="homeScreen = true">{{ t('添加到主屏幕') }}</AuthLink>
    </template>
  </AuthCard>
  <HomeScreenDialog v-if="canAdd" v-model:open="homeScreen" />
</template>
