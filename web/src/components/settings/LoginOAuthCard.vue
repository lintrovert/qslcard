<script setup lang="ts">
// 用户设置 → 账号与安全 → 第三方账号登录: bind a Google or Microsoft account to sign in with (lib/login-oauth.ts,
// backend/lib/login-oauth.php). Binding asks for the current password and then sends the browser to the provider; it
// comes back here with ?login_oauth=bound|taken|denied|expired|failed&provider=…, read once and cleaned from the
// address. Unbinding needs only this session. Providers the system administrator has not set up are not offered.
import { onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Link2 } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import type { OAuthProvider } from '@/lib/mail-providers'
import { bindResultText, loginOAuthNames, type BindResult, type LoginOAuthBinding, type LoginOAuthInfo } from '@/lib/login-oauth'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

const route = useRoute(), router = useRouter()
const info = ref<LoginOAuthInfo | null>(null)
const password = ref('')
const state = reactive({ busy: false, status: '', error: false, loading: true })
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
async function bind(provider: OAuthProvider) {
  if (state.busy) return
  if (!password.value) { report(t('请填写当前密码。'), true); return }
  state.busy = true; report(t('正在打开 {0}', [loginOAuthNames[provider]]), false)
  try {
    const data = await api<{ url: string }>('/account-security.php', { method: 'POST', body: JSON.stringify({ action: 'oauth_bind', provider, current_password: password.value }) }, true)
    password.value = ''
    window.location.assign(data.url)
  } catch (error) { report((error as Error).message, true); state.busy = false }
}
async function unbind(provider: OAuthProvider) {
  if (state.busy) return
  if (!confirm(provider === 'google' ? t('解除绑定后，就不能再用这个 Google 账号登录本站。确定解除？') : t('解除绑定后，就不能再用这个 Microsoft 账号登录本站。确定解除？'))) return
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
  <SettingsCard id="loginOAuthSection" :title="t('第三方账号登录')" :description="t('绑定 Google 或 Microsoft 账号后，可以在登录页直接用它登录，不必输入密码。各可绑定一个；通过邮件重置密码时，已绑定的账号会一并解除。')" :icon="Link2">
    <div class="grid gap-4">
      <p v-if="!state.loading && info && !shown().length" id="loginOAuthUnavailable" class="text-sm text-muted-foreground">{{ t('系统管理员尚未设置 Google 或 Microsoft 的 OAuth 应用，暂时不能绑定。系统管理员可在“系统设置 → 发信服务器 → OAuth 应用”中设置。') }}</p>
      <div v-for="provider in shown()" :id="'loginOAuth' + loginOAuthNames[provider]" :key="provider" class="flex flex-wrap items-center gap-3 rounded-lg bg-muted/40 px-3.5 py-3">
        <div class="grid min-w-0 flex-1 gap-0.5 text-xs text-muted-foreground [overflow-wrap:anywhere]">
          <div class="flex flex-wrap items-center gap-2">
            <strong class="text-sm text-foreground">{{ loginOAuthNames[provider] }}</strong>
            <Badge :tone="binding(provider) ? 'success' : 'neutral'">{{ binding(provider) ? t('已绑定') : t('未绑定') }}</Badge>
          </div>
          <div v-if="binding(provider) && !usable(provider)" class="text-warning">{{ t('OAuth 应用已移除，暂时不能用它登录') }}</div>
          <template v-if="binding(provider)">
            <div v-if="binding(provider)!.email">{{ binding(provider)!.email }}</div>
            <div>{{ t('绑定时间：{0}', [when(binding(provider)!.created_at) || t('未知')]) }}</div>
            <div>{{ t('最近使用：{0}', [when(binding(provider)!.last_used_at) || t('尚未使用')]) }}</div>
          </template>
        </div>
        <Button v-if="binding(provider)" type="button" variant="outline" size="sm" :data-unbind="provider" :disabled="state.busy" @click="unbind(provider)">{{ t('解除绑定') }}</Button>
        <Button v-else type="button" size="sm" :data-bind="provider" :disabled="state.busy" @click="bind(provider)">{{ provider === 'google' ? t('绑定 Google 账号') : t('绑定 Microsoft 账号') }}</Button>
      </div>
      <Field v-if="shown().some(provider => usable(provider) && !binding(provider))" :label="t('当前密码（绑定时需要）')" for="loginOAuthPassword" class="max-w-sm">
        <Input id="loginOAuthPassword" v-model="password" type="password" maxlength="72" autocomplete="current-password" />
      </Field>
      <StatusLine id="loginOAuthStatus" :text="state.status" :error="state.error" />
    </div>
  </SettingsCard>
</template>
