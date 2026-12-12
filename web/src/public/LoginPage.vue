<script setup lang="ts">
// Sign-in. After success the browser returns to the page that asked for it, but only to known admin addresses.
import { ref } from 'vue'
import { LogIn, RadioTower } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { saveSession } from '@/lib/session'
import { apiBase } from '@/lib/api'
import { publicApi, PublicError } from './publicApi'
import AuthCard from './AuthCard.vue'
import AuthLink from './AuthLink.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import Button from '@/components/ui/Button.vue'

const username = ref(''), password = ref(''), busy = ref(false), error = ref('')
let changed = false
try { changed = sessionStorage.getItem('qsl_password_changed') === '1'; sessionStorage.removeItem('qsl_password_changed') } catch { /* private mode */ }
const passwordChanged = ref(changed)
let idle = false
try { idle = sessionStorage.getItem('qsl_signed_out_idle') === '1'; sessionStorage.removeItem('qsl_signed_out_idle') } catch { /* private mode */ }
const signedOutIdle = ref(idle)
// after a successful sign-in: ask every time whether to save it (30 days) or end it after an hour without activity
const pending = ref(''), saving = ref(false)

// Addresses saved by the admin pages before they sent the browser here ("wavelog", "qso-receipt?qso_id=3", ...).
const pages = ['', 'shipments', 'received', 'logbook', 'wavelog', 'dxcc', 'qso-map', 'card-map', 'eqsl', 'account', 'system', 'notifications', 'platform', 'integration', 'reply-plans']
const allowed = [
  /^request(?:\?tenant=[a-f0-9]{32})?$/,  /^qso-receipt\?qso_id=[1-9][0-9]*(?:&source=[a-f0-9]{64})?$/,
  /^notifications\?kind=(?:shipping|receipt)$/,
  /^integration\?owner=[a-f0-9]{32}$/,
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
  <AuthCard :title="t('管理员登录')" :icon="RadioTower">
    <p v-if="passwordChanged" class="login-notice mb-5 rounded-lg bg-success/10 px-3.5 py-2.5 text-sm text-success" role="status">{{ t('密码已更新，旧会话已退出，请使用新密码登录。') }}</p>
    <p v-if="signedOutIdle && !pending" id="idleNotice" class="login-notice mb-5 rounded-lg bg-warning/12 px-3.5 py-2.5 text-sm text-warning" role="status">{{ t('一小时内没有操作，已自动退出，请重新登录。') }}</p>
    <div v-if="pending" id="rememberPrompt" class="grid gap-4" role="group" aria-labelledby="rememberTitle">
      <p id="rememberTitle" class="text-base font-semibold">{{ t('保存登录信息？') }}</p>
      <p class="text-sm leading-relaxed text-muted-foreground">{{ t('保存后，这台设备上的浏览器在 30 天内保持登录（每次使用都会顺延），直到你手动退出。不保存则一小时内没有操作就自动退出。公共或他人的设备请选择不保存。') }}</p>
      <Button id="rememberYes" size="lg" class="w-full" :disabled="saving" @click="choose(true)">{{ t('保存，30 天内保持登录') }}</Button>
      <Button id="rememberNo" size="lg" variant="outline" class="w-full" :disabled="saving" @click="choose(false)">{{ t('不保存，一小时无操作自动退出') }}</Button>
      <p id="rememberError" role="alert" aria-live="polite" class="text-sm text-destructive empty:hidden">{{ error ? t(error) : '' }}</p>
    </div>
    <form v-else id="loginForm" class="grid gap-4" :aria-busy="busy ? 'true' : 'false'" @submit.prevent="submit">
      <Field :label="t('管理员账号')" for="username">
        <Input id="username" v-model="username" autocomplete="username" autocapitalize="none" spellcheck="false" required maxlength="64" />
      </Field>
      <Field :label="t('密码')" for="password">
        <Input id="password" v-model="password" type="password" autocomplete="current-password" required />
      </Field>
      <Button type="submit" size="lg" class="login-submit mt-1 w-full" :disabled="busy"><LogIn />{{ t('登录') }}</Button>
      <p id="loginError" role="alert" aria-live="polite" class="text-sm text-destructive empty:hidden">{{ error ? t(error) : '' }}</p>
    </form>
    <template #links>
      <AuthLink to="/password-reset">{{ t('忘记密码') }}</AuthLink>
      <AuthLink to="/register">{{ t('注册账号') }}</AuthLink>
    </template>
  </AuthCard>
</template>
