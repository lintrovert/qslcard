<script setup lang="ts">
// Password reset by e-mail link: ask for a reset link (account or verified address); the link opens this page with
// ?token=…, which sets the new password directly. The token is taken out of the address bar at once and kept only in
// memory; nothing is stored in the browser, and passwords are cleared after every attempt.
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { KeyRound } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { passwordMessage, passwordValid } from '@/lib/password'
import { publicApi, PublicError } from './publicApi'
import AuthCard from './AuthCard.vue'
import AuthLink from './AuthLink.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import Button from '@/components/ui/Button.vue'

// the link's token, read once and removed from the address (and history) so it is not kept or shared by accident
const params = new URLSearchParams(location.search), hadToken = params.has('token')
let token = /^[a-f0-9]{64}$/.test(params.get('token') || '') ? params.get('token') as string : ''
if (hadToken) { params.delete('token'); history.replaceState(history.state, '', location.pathname + (params.toString() ? '?' + params : '')) }

const identifier = ref(''), password = ref(''), confirmation = ref('')
const mode = ref<'request' | 'set'>(token ? 'set' : 'request'), busy = ref(false), done = ref(false), sent = ref(false)
const status = ref<{ text: string; extra?: string } | null>(hadToken && !token ? { text: '重置链接无效，请重新申请。' } : null)
const say = (text: string, extra?: string) => { status.value = { text, extra } }
let requestUntil = 0, blockedUntil = 0
const now = ref(Date.now())
let tick = 0
const clearSecrets = () => { password.value = confirmation.value = '' }
onMounted(() => {
  tick = window.setInterval(() => { now.value = Date.now() }, 1000); window.addEventListener('pagehide', clearSecrets)
  if (mode.value === 'set') nextTick(() => document.getElementById('recoveryPassword')?.focus())
})
onBeforeUnmount(() => { clearInterval(tick); window.removeEventListener('pagehide', clearSecrets); clearSecrets(); token = '' })

const waitSeconds = () => Math.max(0, Math.ceil((Math.max(blockedUntil, mode.value === 'request' ? requestUntil : 0) - now.value) / 1000))

// the link no longer works (used, expired): back to asking for a new one
function requestNew() { token = ''; mode.value = 'request'; clearSecrets(); status.value = null; nextTick(() => document.getElementById('recoveryIdentifier')?.focus()) }

async function submit() {
  if (busy.value || done.value || waitSeconds() > 0) return
  const action = mode.value
  let input: Record<string, string>
  if (action === 'set') {
    if (!passwordValid(password.value)) { say(passwordMessage); clearSecrets(); return }
    if (password.value !== confirmation.value) { say('两次新密码不一致。'); clearSecrets(); return }
    input = { action: 'confirm', token, new_password: password.value, new_password_confirm: confirmation.value }
  } else input = { action: 'request', identifier: identifier.value.trim() }
  busy.value = true; say('正在提交')
  try {
    const data = await publicApi<{ message?: string; reauthenticate?: boolean; delivery_warning?: string }>('password-reset.php', { method: 'POST', body: JSON.stringify(input), fallback: '密码找回失败，请稍后重试。' })
    if (action === 'request') {
      requestUntil = Date.now() + 60000; sent.value = true
      say(data?.message || '如所填账号或邮箱符合找回条件，重置链接将发送至已验证邮箱，请稍后查收。')
    } else {
      if (data?.reauthenticate !== true) throw new PublicError('密码重置响应无效，请重新登录确认。', 200, {}, new Headers())
      done.value = true; token = ''
      say('密码已重置，所有旧会话已退出，请使用新密码登录。', typeof data.delivery_warning === 'string' ? data.delivery_warning : undefined)
      nextTick(() => document.getElementById('recoveryLogin')?.focus())
    }
  } catch (error) {
    if (error instanceof PublicError && error.status === 429) blockedUntil = Date.now() + Math.min(900, Math.max(1, Number(error.headers.get('Retry-After')) || 60)) * 1000
    say(error instanceof PublicError ? error.source : '密码找回失败，请稍后重试。')
  } finally { clearSecrets(); busy.value = false; now.value = Date.now() }
}
</script>

<template>
  <AuthCard :title="t(mode === 'set' ? '设置新密码' : '忘记密码')" :icon="KeyRound">
    <form id="recoveryForm" :hidden="done" :aria-busy="busy ? 'true' : 'false'" @submit.prevent="submit">
      <fieldset id="recoveryFields" :disabled="busy || done" class="grid min-w-0 gap-4">
        <template v-if="mode === 'request'">
          <p class="text-sm leading-relaxed text-muted-foreground">{{ t('填写账号或已验证邮箱，我们会把重置密码的链接发到已验证邮箱。') }}</p>
          <Field :label="t('账号或已验证邮箱')" for="recoveryIdentifier">
            <Input id="recoveryIdentifier" v-model="identifier" autocomplete="username" autocapitalize="none" spellcheck="false" required maxlength="254" />
          </Field>
        </template>
        <template v-else>
          <Field :label="t('新密码（至少 8 位，含任意两类字符）')" for="recoveryPassword">
            <Input id="recoveryPassword" v-model="password" type="password" autocomplete="new-password" required maxlength="72" />
          </Field>
          <Field :label="t('确认新密码')" for="recoveryPasswordConfirm">
            <Input id="recoveryPasswordConfirm" v-model="confirmation" type="password" autocomplete="new-password" required maxlength="72" />
          </Field>
        </template>
        <Button id="recoverySubmit" type="submit" size="lg" class="login-submit h-auto min-h-11 w-full whitespace-normal" :disabled="busy || done || waitSeconds() > 0">
          {{ waitSeconds() > 0 ? t('请等待 {0} 秒', [waitSeconds()]) : t(mode === 'request' ? (sent ? '重新发送重置链接' : '发送重置链接') : '重置密码') }}
        </Button>
        <Button v-if="mode === 'set'" id="recoveryMode" variant="ghost" class="h-auto min-h-10 w-full whitespace-normal" @click="requestNew">{{ t('链接失效？重新申请') }}</Button>
      </fieldset>
    </form>
    <p id="recoveryStatus" role="status" aria-live="polite" class="mt-4 text-sm text-muted-foreground empty:hidden">{{ status ? t(status.text) + (status.extra ? ' ' + t(status.extra) : '') : '' }}</p>
    <template #links>
      <AuthLink id="recoveryLogin" to="/login">{{ t('返回登录') }}</AuthLink>
    </template>
  </AuthCard>
</template>
