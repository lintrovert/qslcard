<script setup lang="ts">
// 用户设置 → 账号与安全 → 第三方账号登录: bind a Google or Microsoft account to sign in with (lib/login-oauth.ts,
// backend/lib/login-oauth.php). 绑定 opens a dialog asking for the current password (checked by the server, the dialog stays
// open with the reason when it is wrong), then sends the browser to the provider; it
// comes back here with ?login_oauth=bound|taken|denied|expired|failed&provider=…, read once and cleaned from the
// address. Unbinding needs only this session. Providers the system administrator has not set up are not offered.
import { nextTick, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Link2, LogIn } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import type { OAuthProvider } from '@/lib/mail-providers'
import { bindResultText, loginOAuthNames, type BindResult, type LoginOAuthBinding, type LoginOAuthInfo } from '@/lib/login-oauth'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

const route = useRoute(), router = useRouter()
const info = ref<LoginOAuthInfo | null>(null)
const state = reactive({ busy: false, status: '', error: false, loading: true })
// the password dialog of 绑定: which provider, the password typed, and its own status line
const ask = reactive({ open: false, provider: 'google' as OAuthProvider, password: '', busy: false, status: '', error: false })
const passwordBox = ref<HTMLElement | null>(null)
const focusPassword = () => nextTick(() => { const box = passwordBox.value?.querySelector('input'); box?.focus(); box?.select() })
const order: OAuthProvider[] = ['google', 'microsoft']
const binding = (provider: OAuthProvider): LoginOAuthBinding | undefined => info.value?.bindings?.find(item => item.provider === provider)
const usable = (provider: OAuthProvider) => !!info.value?.providers.includes(provider)
const shown = () => order.filter(provider => usable(provider) || binding(provider))
const when = (value?: string | null) => { const date = value ? new Date(value) : null; return date && !Number.isNaN(date.getTime()) ? date.toLocaleString() : '' }
const report = (text: string, error: boolean) => { state.status = text; state.error = error }

async function load() {
  try { info.value = await api<LoginOAuthInfo>('/login-oauth.php', { cache: 'no-store' }, true) }
  catch (error) { report((error as Error).message, true) }
  finally { state.loading = false }
}
function askBind(provider: OAuthProvider) {
  if (state.busy) return
  Object.assign(ask, { open: true, provider, password: '', busy: false, status: '', error: false })
  focusPassword()
}
async function bind() {
  if (ask.busy) return
  if (!ask.password) { Object.assign(ask, { status: t('请填写当前密码。'), error: true }); focusPassword(); return }
  Object.assign(ask, { busy: true, status: t('正在打开 {0}', [loginOAuthNames[ask.provider]]), error: false })
  try {
    const data = await api<{ url: string }>('/account-security.php', { method: 'POST', body: JSON.stringify({ action: 'oauth_bind', provider: ask.provider, current_password: ask.password }) }, true)
    ask.password = ''
    window.location.assign(data.url)
  } catch (error) { Object.assign(ask, { busy: false, status: (error as Error).message, error: true }); focusPassword() }
}
async function unbind(provider: OAuthProvider) {
  if (state.busy) return
  if (!confirm(provider === 'google' ? t('解除绑定后，将无法使用该 Google 账号登录本站。确定解除？') : t('解除绑定后，将无法使用该 Microsoft 账号登录本站。确定解除？'))) return
  state.busy = true; report(t('正在保存'), false)
  try {
    await api('/login-oauth.php', { method: 'POST', body: JSON.stringify({ action: 'unbind', provider }) }, true)
    await load()
    report(provider === 'google' ? t('已解除绑定 Google 账号。') : t('已解除绑定 Microsoft 账号。'), false)
  } catch (error) { report((error as Error).message, true) }
  finally { state.busy = false }
}

onMounted(() => {
  const result = route.query.login_oauth, provider = route.query.provider
  if (typeof result === 'string') {
    const { login_oauth: _result, provider: _provider, ...rest } = route.query
    void router.replace({ query: rest, hash: route.hash })
    if (['bound', 'taken', 'denied', 'expired', 'failed'].includes(result)) {
      const line = bindResultText(result as BindResult, provider === 'google' || provider === 'microsoft' ? provider : null)
      report(line.text, line.error)
    }
  }
  void load()
})
</script>

<template>
  <SettingsCard id="loginOAuthSection" :title="t('第三方账号登录')" :description="t('绑定 Google 或 Microsoft 账号后，可在登录页直接使用该账号登录，无需输入密码。两种账号各可绑定一个；通过邮件重置密码时，已绑定的账号将一并解除。')" :icon="Link2">
    <div class="grid gap-4">
      <p v-if="!state.loading && info && !shown().length" id="loginOAuthUnavailable" class="text-sm text-muted-foreground">{{ t('系统管理员尚未设置 Google 或 Microsoft 的 OAuth 应用，暂无法绑定。系统管理员可在“系统设置 → 账户管理 → OAuth 应用”中设置。') }}</p>
      <div v-for="provider in shown()" :id="'loginOAuth' + loginOAuthNames[provider]" :key="provider" class="flex flex-wrap items-center gap-3 rounded-lg bg-muted/40 px-3.5 py-3">
        <div class="grid min-w-0 flex-1 gap-0.5 text-xs text-muted-foreground [overflow-wrap:anywhere]">
          <div class="flex flex-wrap items-center gap-2">
            <strong class="text-sm text-foreground">{{ loginOAuthNames[provider] }}</strong>
            <Badge :tone="binding(provider) ? 'success' : 'neutral'">{{ binding(provider) ? t('已绑定') : t('未绑定') }}</Badge>
          </div>
          <div v-if="binding(provider) && !usable(provider)" class="text-warning">{{ t('OAuth 应用已移除，暂无法使用该账号登录') }}</div>
          <template v-if="binding(provider)">
            <div v-if="binding(provider)!.email">{{ binding(provider)!.email }}</div>
            <div>{{ t('绑定时间：{0}', [when(binding(provider)!.created_at) || t('未知')]) }}</div>
            <div>{{ t('最近使用：{0}', [when(binding(provider)!.last_used_at) || t('尚未使用')]) }}</div>
          </template>
        </div>
        <Button v-if="binding(provider)" type="button" variant="outline" size="sm" :data-unbind="provider" :disabled="state.busy" @click="unbind(provider)">{{ t('解除绑定') }}</Button>
        <Button v-else type="button" size="sm" :data-bind="provider" :disabled="state.busy" @click="askBind(provider)">{{ provider === 'google' ? t('绑定 Google 账号') : t('绑定 Microsoft 账号') }}</Button>
      </div>
      <StatusLine id="loginOAuthStatus" :text="state.status" :error="state.error" />
      <NativeDialog
        v-if="shown().some(provider => usable(provider) && !binding(provider))" id="loginOAuthBindDialog" v-model:open="ask.open" close-id="loginOAuthBindClose"
        :title="ask.provider === 'google' ? t('绑定 Google 账号') : t('绑定 Microsoft 账号')" :locked="ask.busy"
      >
        <form id="loginOAuthBindForm" class="grid gap-4" @submit.prevent="bind">
          <p class="text-sm text-muted-foreground">{{ t('请输入当前密码以确认身份，随后将跳转到 {0} 登录页完成绑定。', [loginOAuthNames[ask.provider]]) }}</p>
          <div ref="passwordBox">
            <Field :label="t('当前密码')" for="loginOAuthPassword">
              <Input id="loginOAuthPassword" v-model="ask.password" type="password" maxlength="72" autocomplete="current-password" :disabled="ask.busy" />
            </Field>
          </div>
          <StatusLine id="loginOAuthBindStatus" :text="ask.status" :error="ask.error" />
          <div class="flex flex-wrap justify-end gap-2">
            <Button id="loginOAuthBindCancel" type="button" variant="outline" :disabled="ask.busy" @click="ask.open = false">{{ t('取消') }}</Button>
            <Button id="loginOAuthBindConfirm" type="submit" :disabled="ask.busy"><LogIn />{{ t('继续') }}</Button>
          </div>
        </form>
      </NativeDialog>
    </div>
  </SettingsCard>
</template>
