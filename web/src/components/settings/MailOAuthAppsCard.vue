<script setup lang="ts">
// 系统设置 → 账户管理 → OAuth 应用: the system administrator's Google and Microsoft apps, shared by signing in to this
// site with a bound Google / Microsoft account (用户设置 → 账号与安全; backend/lib/login-oauth.php) and by Gmail,
// Outlook.com and Microsoft 365 sign-in for sending, for the site mailbox (系统设置 → 发信服务器) and every member's own.
// Signing in asks Google / Microsoft only who the person is (openid, email); only a mailbox sign-in asks to send mail.
// Each app lists the steps on the provider's side and the return address to register there; client secrets are
// write-only (blank keeps the saved one, a blank client ID removes the app). Read with the site mail settings
// (/api/mail-settings.php, system administrator only), saved through /api/mail-oauth.php {"action":"apps"}.
import { onMounted, reactive, ref } from 'vue'
import { Copy, ExternalLink, KeySquare } from 'lucide-vue-next'
import { api, type ApiError } from '@/lib/api'
import { useEdits } from '@/lib/edits'
import { t } from '@/lib/i18n'
import { savedOAuthApps, type MailOAuthInfo, type OAuthProvider } from '@/lib/mail-providers'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

const info = ref<MailOAuthInfo | null>(null)
interface Guide { key: OAuthProvider; title: string; steps: string[]; console: string; consoleLabel: string; doc: string; docLabel: string }
const guides: Guide[] = [
  { key: 'google', title: 'Google（Gmail 发信、账号登录）', console: 'https://console.cloud.google.com/apis/credentials', consoleLabel: '打开 Google Cloud 控制台',
    doc: 'https://developers.google.com/identity/protocols/oauth2/web-server', docLabel: 'Google 官方说明', steps: [
      '在 Google Cloud 控制台中新建或选择项目。如需使用 Gmail 发信，请在“API 和服务”中启用 Gmail API；仅用于登录时无需启用。',
      '在“OAuth 同意屏幕”中选择“外部”，添加范围 openid 和 email（登录）；如需使用 Gmail 发信，另添加 https://mail.google.com/。发布状态请设为“正式版”，测试状态下的授权 7 天后失效。',
      '在“凭据”中创建“OAuth 客户端 ID”，应用类型选择“Web 应用”，“已获授权的重定向 URI”填写上方地址。',
      '将客户端 ID 和客户端密钥填写到下方。仅用于登录时无需 Google 审核；用于 Gmail 发信的应用未经审核时，授权页会提示“Google 尚未验证此应用”，点击“高级”后可继续，此类应用最多供 100 个账号使用。',
    ] },
  { key: 'microsoft', title: 'Microsoft（Outlook、Microsoft 365 发信、账号登录）', console: 'https://entra.microsoft.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade', consoleLabel: '打开 Microsoft Entra 管理中心',
    doc: 'https://learn.microsoft.com/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth', docLabel: 'Microsoft 官方说明', steps: [
      '在 Microsoft Entra 管理中心的“应用注册”中注册新应用，“受支持的帐户类型”选择“任何组织目录中的帐户和个人 Microsoft 帐户”。',
      '“重定向 URI”的平台选择 Web，并填写上方地址。',
      '在“API 权限”中添加 Microsoft Graph 的委托权限 openid、email 和 profile（登录）；如需使用 Outlook 或 Microsoft 365 发信，另添加 SMTP.Send 和 offline_access。',
      '在“证书和密码”中新建客户端密码，将“应用程序(客户端) ID”和密码的“值”填写到下方。客户端密码最长有效期为 24 个月，请在到期前更换。',
    ] },
]
const names: Record<OAuthProvider, string> = { google: 'Google', microsoft: 'Microsoft' }
const form = reactive<Record<OAuthProvider, { client_id: string; client_secret: string }>>({ google: { client_id: '', client_secret: '' }, microsoft: { client_id: '', client_secret: '' } })
const edits = useEdits(form)
const state = reactive({ busy: false, status: '', error: false, failed: false })
const capital = (key: OAuthProvider) => key === 'google' ? 'Google' : 'Microsoft'
function fill(next: MailOAuthInfo, items?: string[]) {
  info.value = next
  const app = (key: OAuthProvider) => ({ client_id: next.apps?.[key]?.client_id || '', client_secret: '' })
  edits.take({ google: app('google'), microsoft: app('microsoft') }, items)
}
onMounted(async () => {
  try {
    const oauth = (await api<{ oauth?: MailOAuthInfo }>('/mail-settings.php', { cache: 'no-store' }, true))?.oauth
    if (oauth?.apps) fill(oauth)
  } catch (error) {
    // members (and signed-out pages) get 401 / 403 and see no card; anything else is said in the card
    if (![401, 403].includes((error as ApiError).status)) Object.assign(state, { failed: true, status: (error as Error).message, error: true })
  }
})
const keepsSecret = (key: OAuthProvider) => !!info.value?.apps?.[key]?.secret_set && form[key].client_id.trim() === info.value.apps[key].client_id
const ready = (key: OAuthProvider) => !!info.value?.available.includes(key)
/** Both apps as filled in, or only one: an app's ID and secret belong together. */
async function put(app?: OAuthProvider) {
  if (state.busy) return false
  state.busy = true; state.status = app ? '' : t('正在保存'); state.error = false
  try {
    const items = app && [app], v = edits.values(items)
    const body = { action: 'apps', google: { client_id: v.google.client_id.trim(), client_secret: v.google.client_secret }, microsoft: { client_id: v.microsoft.client_id.trim(), client_secret: v.microsoft.client_secret } }
    fill(await api<MailOAuthInfo>('/mail-oauth.php', { method: 'POST', body: JSON.stringify(body) }, true), items)
    savedOAuthApps.value = info.value
    return true
  } finally { state.busy = false }
}
async function save() {
  try { if (await put()) state.status = t('OAuth 应用已保存。') }
  catch (error) { state.status = (error as Error).message; state.error = true }
}
const copied = ref('')
async function copy() {
  try { await navigator.clipboard.writeText(info.value?.redirect_uri || ''); copied.value = t('已复制') } catch { copied.value = t('复制失败，请手动选择复制') }
  setTimeout(() => { copied.value = '' }, 2000)
}
</script>

<template>
  <SettingsCard v-if="info?.apps || state.failed" id="mailOAuthAppsSection" :title="t('OAuth 应用')" :description="t('Google 和 Microsoft 账号授权均通过此处的应用完成，包括 Gmail、Outlook 和 Microsoft 365 发信，以及使用已绑定的账号登录。系统管理员和成员均可使用；客户端密钥保存后不再显示。')" :icon="KeySquare">
    <form v-if="info?.apps" id="mailOAuthAppsForm" class="grid gap-5" @submit.prevent="save">
      <Field :label="t('重定向 URI（两个应用均填写此地址）')" for="mailOAuthRedirect">
        <div class="flex gap-2">
          <Input id="mailOAuthRedirect" :model-value="info?.redirect_uri || ''" readonly spellcheck="false" class="min-w-0 flex-1 font-mono text-xs" />
          <Button id="mailOAuthCopy" type="button" variant="outline" @click="copy"><Copy />{{ copied || t('复制') }}</Button>
        </div>
      </Field>
      <fieldset id="mailOAuthAppsFields" :disabled="state.busy" class="grid gap-5 lg:grid-cols-2">
        <section v-for="guide in guides" :id="'mailOAuth' + capital(guide.key) + 'App'" :key="guide.key" class="grid content-start gap-3 rounded-xl border p-4">
          <div class="flex flex-wrap items-center gap-2">
            <h3 class="text-sm font-semibold">{{ t(guide.title) }}</h3>
            <Badge :tone="ready(guide.key) ? 'success' : 'neutral'">{{ ready(guide.key) ? t('已设置') : t('未设置') }}</Badge>
          </div>
          <ol :id="'mailOAuth' + capital(guide.key) + 'Guide'" class="grid list-decimal gap-1.5 ps-5 text-xs leading-relaxed text-muted-foreground">
            <li v-for="step in guide.steps" :key="step" class="break-words">{{ t(step) }}</li>
          </ol>
          <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs">
            <a :href="guide.console" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 font-medium text-primary hover:underline">{{ t(guide.consoleLabel) }}<ExternalLink class="size-3" /></a>
            <a :href="guide.doc" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 font-medium text-primary hover:underline">{{ t(guide.docLabel) }}<ExternalLink class="size-3" /></a>
          </div>
          <Field :label="t('客户端 ID')" :for="'mailOAuth' + capital(guide.key) + 'Id'" :dirty="edits.dirty(guide.key + '.client_id')" :save="() => put(guide.key)">
            <Input :id="'mailOAuth' + capital(guide.key) + 'Id'" v-model="form[guide.key].client_id" maxlength="200" spellcheck="false" autocomplete="off" class="font-mono text-xs" />
          </Field>
          <Field :label="t('客户端密钥')" :for="'mailOAuth' + capital(guide.key) + 'Secret'" :hint="t('清空客户端 ID 并保存即可移除 {0} 应用。', [names[guide.key]])" :dirty="edits.dirty(guide.key + '.client_secret')" :save="() => put(guide.key)">
            <Input :id="'mailOAuth' + capital(guide.key) + 'Secret'" v-model="form[guide.key].client_secret" type="password" maxlength="512" autocomplete="new-password" :placeholder="keepsSecret(guide.key) ? t('已保存，留空不修改') : ''" />
          </Field>
        </section>
      </fieldset>
      <div><Button id="mailOAuthAppsSave" type="submit" :disabled="state.busy">{{ t('保存 OAuth 应用') }}</Button></div>
    </form>
    <StatusLine id="mailOAuthAppsStatus" :text="state.status" :error="state.error" />
  </SettingsCard>
</template>
