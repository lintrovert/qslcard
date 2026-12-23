<script setup lang="ts">
// "Account & security": station grid, what the page puts after it (the stations and the return address), admin e-mail (+ verification code), password, other sign-ins and the
// security log. Credential changes always need the current password. Rules as the old public/account.js,
// account-verification.js and account-audit.js.
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { History, KeyRound, LogOut, Mail, MapPin, RefreshCw, ShieldCheck, UserRound } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { clearSession } from '@/lib/session'
import { t } from '@/lib/i18n'
import { passwordMessage, passwordValid } from '@/lib/password'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'
import LoginOAuthCard from './LoginOAuthCard.vue'

interface Verification { email?: string; verified: boolean; verified_at?: string | null; pending: boolean; can_send?: boolean; retry_after?: number; reason?: string }
interface Account { username: string; email?: string; station_grid: string; credentials_editable?: boolean; storage?: { limited?: boolean; used_bytes: number; limit_bytes: number }; email_verification?: Verification | null }
interface Session { id: string; current: boolean; expires_at?: string; created_at?: string; last_seen_at?: string; user_agent?: string }
type Status = { text: string; error: boolean }
// password boxes are cleared after every attempt; keep them neutral instead of showing the browser's "invalid" red
const calm = 'user-invalid:border-input user-invalid:focus-visible:ring-primary/15'
const status = () => reactive<Status>({ text: '', error: false })

const account = ref<Account | null>(null), loadError = ref(''), loaded = ref(false)
const grid = ref(''), gridBusy = ref(false), gridStatus = status()
const editable = ref(false), busy = ref(false)
const email = ref(''), emailPassword = ref(''), emailStatus = status()
const current = ref(''), next = ref(''), confirmNext = ref(''), passwordStatus = status()
const sessionsPassword = ref(''), sessionsStatus = status()

const credentialsLocked = computed(() => !loaded.value || !editable.value || busy.value)
const shownEmail = computed(() => account.value?.email || t('未设置'))
const storage = computed(() => {
  const s = account.value?.storage
  if (!s?.limited) return null
  const mb = (bytes: number) => (bytes / 1048576).toFixed(1)
  const share = s.limit_bytes ? Math.min(100, Math.round(s.used_bytes * 100 / s.limit_bytes)) : 0
  return { text: t('已用 {0} MB / {1} MB（{2}%）', [mb(s.used_bytes), mb(s.limit_bytes), share]), full: share >= 90 }
})

async function loadAccount() {
  loaded.value = false; loadError.value = ''
  try {
    const data = await api<Account>('/account.php', { cache: 'no-store' })
    account.value = data; grid.value = data.station_grid; email.value = data.email || ''
    editable.value = data.credentials_editable === true; loaded.value = true
    verification.supported = !!data.email_verification
    if (verification.supported && !verification.busy) render(data.email_verification!)
  } catch (error) { loadError.value = (error as Error).message }
}
async function saveGrid() {
  if (!loaded.value || gridBusy.value) return
  gridBusy.value = true; gridStatus.text = t('正在保存'); gridStatus.error = false
  try {
    const data = await api<Account>('/account.php', { method: 'PUT', body: JSON.stringify({ station_grid: grid.value.trim().toUpperCase() }) })
    account.value = { ...account.value!, ...data }; grid.value = data.station_grid; gridStatus.text = t('台站位置已保存')
  } catch (error) { gridStatus.text = (error as Error).message; gridStatus.error = true }
  finally { gridBusy.value = false }
}

// ---- e-mail, password, sign-ins: all need the current password ----
async function update(action: 'email' | 'password' | 'revoke_others' | 'revoke_session', sessionId = '') {
  if (!editable.value || busy.value) return
  const sessions = action === 'revoke_others' || action === 'revoke_session'
  const out = sessions ? sessionsStatus : action === 'email' ? emailStatus : passwordStatus
  const input: Record<string, unknown> = { action, current_password: sessions ? sessionsPassword.value : action === 'email' ? emailPassword.value : current.value }
  if (action === 'revoke_session') input.session_id = sessionId
  out.text = ''; out.error = true
  if (action === 'email') input.email = email.value.trim()
  else if (action === 'password') {
    input.new_password = next.value; input.new_password_confirm = confirmNext.value
    if (!passwordValid(next.value)) { out.text = t(passwordMessage); return }
    if (next.value !== confirmNext.value) { out.text = t('两次新密码不一致。'); return }
    if (next.value === current.value) { out.text = t('新密码不可与当前密码相同。'); return }
  }
  busy.value = true; out.text = t('正在更新'); out.error = false
  if (sessions) { sessionList.generation++; sessionList.loading = false; sessionList.items = [] }
  try {
    const data = await api<{ reauthenticate?: boolean; email?: string; revoked_sessions?: number }>('/account-security.php', { method: 'POST', body: JSON.stringify(input) })
    if (data.reauthenticate) {
      editable.value = false; clearSession()
      sessionStorage.setItem('qsl_password_changed', '1'); sessionStorage.setItem('qsl_login_return', 'account')
      location.replace('/login'); return
    }
    if (sessions) out.text = t('已退出 {0} 个其他登录，本次登录已保留。', [data.revoked_sessions])
    else {
      account.value = { ...account.value!, email: data.email || '' }; email.value = data.email || ''
      out.text = t('管理员邮箱已更新'); emailChanged()
    }
  } catch (error) { out.text = (error as Error).message; out.error = true }
  finally {
    emailPassword.value = current.value = next.value = confirmNext.value = sessionsPassword.value = ''
    busy.value = false
    if (sessions && sessionList.open) await loadSessions()
  }
}
function onSessionsSubmit(event: SubmitEvent) {
  const id = (event.submitter as HTMLElement | null)?.dataset.sessionId || ''
  void update(id ? 'revoke_session' : 'revoke_others', id)
}

// ---- sign-ins ----
const sessionList = reactive({ open: false, loading: false, generation: 0, items: [] as Session[], message: '', hasMore: false })
async function loadSessions() {
  if (!editable.value || sessionList.loading) return
  sessionList.loading = true
  const mine = ++sessionList.generation
  sessionList.items = []; sessionList.message = t('正在读取')
  try {
    const data = await api<{ sessions: Session[]; has_more?: boolean }>('/account-sessions.php', { cache: 'no-store' })
    if (mine !== sessionList.generation) return
    if (!Array.isArray(data?.sessions)) throw new Error(t('会话列表响应无效。'))
    sessionList.items = data.sessions; sessionList.hasMore = !!data.has_more
    sessionList.message = ''
  } catch (error) { if (mine === sessionList.generation) { sessionList.items = []; sessionList.message = (error as Error).message } }
  finally { if (mine === sessionList.generation) sessionList.loading = false }
}
const when = (value?: string) => { const date = value ? new Date(value) : null; return date && !Number.isNaN(date.getTime()) ? date.toLocaleString() : '' }
const sessionNote = computed(() => sessionList.message || (sessionList.hasMore ? t('当前显示最近 100 个有效会话。') : sessionList.open && !sessionList.loading && !sessionList.items.length && sessionList.generation ? t('暂无有效会话。') : ''))
function onSessionsToggle(event: Event) { sessionList.open = (event.target as HTMLDetailsElement).open; if (sessionList.open) void loadSessions() }

// ---- e-mail verification ----
const verification = reactive({ supported: false, state: null as Verification | null, busy: false, generation: 0, retryUntil: 0, label: '邮箱未验证', status: '', code: '' })
const now = ref(Date.now())
let ticker: ReturnType<typeof setInterval> | undefined
const seconds = computed(() => Math.max(0, Math.ceil((verification.retryUntil - now.value) / 1000)))
const reasonText = computed(() => {
  const s = verification.state
  if (!verification.supported) return loaded.value ? t('当前账号暂不支持邮箱验证。') : ''
  if (!s) return ''
  const date = s.verified_at ? new Date(s.verified_at) : null
  return s.verified && date && !Number.isNaN(date.getTime()) ? t('验证时间：{0}', [date.toLocaleString()]) : t(s.reason || '')
})
function render(data: Verification) {
  if (typeof data?.verified !== 'boolean' || typeof data?.pending !== 'boolean') throw new Error(t('邮箱验证状态响应无效。'))
  verification.state = data
  verification.retryUntil = Date.now() + Math.min(3600, Math.max(0, Number(data.retry_after) || 0)) * 1000; now.value = Date.now()
  verification.label = data.verified ? '邮箱已验证' : '邮箱未验证'
  if (data.verified || !data.pending) verification.code = ''
}
async function loadVerification() {
  if (verification.busy || !verification.supported) return
  const mine = ++verification.generation
  verification.busy = true; verification.state = null; verification.label = '正在读取'
  try { const data = await api<Verification>('/email-verification.php', { cache: 'no-store' }); if (mine === verification.generation) render(data) }
  catch (error) { if (mine === verification.generation) { verification.state = null; verification.label = '验证状态无法读取'; verification.status = (error as Error).message } }
  finally { if (mine === verification.generation) verification.busy = false }
}
async function verify(action: 'send' | 'confirm') {
  if (verification.busy || busy.value || !editable.value || !verification.state) return
  if ((action === 'send' && sendDisabled.value) || (action === 'confirm' && codeDisabled.value)) return
  const input: Record<string, string> = { action }
  if (action === 'confirm') input.code = verification.code
  verification.busy = true; busy.value = true
  verification.status = t(action === 'send' ? '正在发送验证码' : '正在验证')
  try {
    render(await api<Verification>('/email-verification.php', { method: 'POST', body: JSON.stringify(input) }))
    verification.status = t(action === 'send' ? (verification.state!.verified ? '邮箱已验证，无需重新发送。' : '验证邮件已提交，请检查已保存的邮箱；验证码 10 分钟内有效。') : '邮箱验证成功。')
  } catch (error) {
    // the rejected code goes with the message that rejects it, not after the status re-read below
    verification.code = ''
    verification.status = (error as Error).message
    try { render(await api<Verification>('/email-verification.php', { cache: 'no-store' })) }
    catch { verification.state = null; verification.label = '验证状态无法读取' }
  } finally { verification.code = ''; verification.busy = false; busy.value = false }
}
function emailChanged() { verification.generation++; verification.busy = false; verification.state = null; verification.code = ''; verification.status = ''; void loadVerification() }
const sendDisabled = computed(() => verification.busy || !verification.state?.can_send || seconds.value > 0)
const codeDisabled = computed(() => verification.busy || !verification.state?.pending || verification.state?.verified)

// ---- security log (loaded when opened) ----
const eventNames: Record<string, string> = {
  login_success: '登录成功', login_failed: '登录验证失败', login_limited: '触发登录限流', password_check_failed: '当前密码验证失败', password_check_limited: '触发密码验证限流',
  password_changed: '登录密码已修改', email_changed: '管理员邮箱已修改', session_revoked: '单条登录会话已退出', sessions_revoked: '其他登录会话已退出',
  email_verification_requested: '已申请邮箱验证码', email_verified: '邮箱验证成功', password_reset_requested: '已申请密码找回', password_reset_completed: '登录密码已通过邮箱重置',
  login_oauth_success: '使用第三方账号登录成功', login_oauth_bound: '已绑定第三方登录账号', login_oauth_unbound: '已解除第三方登录账号',
}
const events = reactive({ open: false, busy: false, cursor: null as string | null, items: [] as { id: string; event: string; affected_count?: number; created_at: string }[], message: '' })
async function loadEvents(reset: boolean) {
  if (events.busy) return
  events.busy = true; events.message = t('正在读取')
  if (reset) { events.cursor = null; events.items = [] }
  try {
    const data = await api<{ events: typeof events.items; next_cursor: string | null }>('/security-events.php' + (!reset && events.cursor ? '?before=' + encodeURIComponent(events.cursor) : ''), { cache: 'no-store' })
    if (!Array.isArray(data?.events)) throw new Error(t('安全记录响应无效。'))
    events.items = [...events.items, ...data.events]; events.cursor = data.next_cursor
    events.message = events.items.length ? '' : t('暂无安全记录。')
  } catch (error) { events.message = (error as Error).message }
  finally { events.busy = false }
}
const eventLabel = (item: (typeof events.items)[number]) => t(eventNames[item.event] || '未知安全事件') + (['session_revoked', 'sessions_revoked'].includes(item.event) ? t('（{0} 个）', [item.affected_count]) : '')

onMounted(() => { void loadAccount(); ticker = setInterval(() => { now.value = Date.now() }, 1000) })
onBeforeUnmount(() => clearInterval(ticker))
</script>

<template>
  <div class="grid gap-5">
    <SettingsCard :title="t('账号')" :icon="UserRound">
      <dl class="grid grid-cols-[7rem_minmax(0,1fr)] gap-x-4 gap-y-2.5 text-sm">
        <dt class="text-muted-foreground">{{ t('账号') }}</dt><dd id="accountUsername" class="font-medium [overflow-wrap:anywhere]">{{ account?.username || '—' }}</dd>
        <dt class="text-muted-foreground">{{ t('管理员邮箱') }}</dt><dd id="accountEmail" class="[overflow-wrap:anywhere]">{{ account ? shownEmail : '—' }}</dd>
        <dt id="accountStorageLabel" :hidden="!storage" class="text-muted-foreground">{{ t('图片存储') }}</dt>
        <dd id="accountStorage" :hidden="!storage" :class="storage?.full && 'font-medium text-destructive'">{{ storage?.text || '—' }}</dd>
      </dl>
      <form id="accountForm" class="grid gap-3 border-t pt-4" @submit.prevent="saveGrid">
        <fieldset id="accountFields" :disabled="!loaded || gridBusy" class="flex flex-wrap items-end gap-3">
          <Field :label="t('台站网格坐标')" for="stationGrid" class="min-w-48 flex-1">
            <div class="relative">
              <MapPin class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground" />
              <Input id="stationGrid" v-model="grid" maxlength="8" required autocapitalize="characters" spellcheck="false" pattern="[A-Ra-r]{2}[0-9]{2}([A-Xa-x]{2}([0-9]{2})?)?" class="pl-10 font-mono uppercase" />
            </div>
          </Field>
          <Button type="submit">{{ t('保存') }}</Button>
        </fieldset>
      </form>
      <StatusLine id="accountStatus" :text="loadError || (!loaded ? t('正在读取') : gridStatus.text)" :error="!!loadError || gridStatus.error" />
      <div><Button id="accountReload" :hidden="!loadError" variant="outline" size="sm" @click="loadAccount"><RefreshCw />{{ t('重新读取') }}</Button></div>
      <p id="credentialAvailability" role="status" class="text-sm text-warning empty:hidden">{{ loaded && !editable ? t('当前为 Token 或本地开发模式，尚未安装可修改的管理员账号。') : '' }}</p>
    </SettingsCard>

    <slot />

    <SettingsCard :title="t('管理员邮箱')" :icon="Mail">
      <form id="accountEmailForm" @submit.prevent="update('email')">
        <fieldset id="accountEmailFields" :disabled="credentialsLocked" class="grid gap-4 sm:grid-cols-2">
          <Field :label="t('邮箱（选填）')" for="adminEmailInput"><Input id="adminEmailInput" v-model="email" type="email" maxlength="254" autocomplete="email" /></Field>
          <Field :label="t('当前密码')" for="emailCurrentPassword"><Input id="emailCurrentPassword" v-model="emailPassword" type="password" required :class="calm" maxlength="72" autocomplete="current-password" /></Field>
          <div class="sm:col-span-2"><Button type="submit">{{ t('更新邮箱') }}</Button></div>
        </fieldset>
      </form>
      <StatusLine id="accountEmailStatus" :text="emailStatus.text" :error="emailStatus.error" />

      <div class="email-verification grid gap-3 rounded-xl border bg-muted/30 p-4">
        <div class="flex flex-wrap items-center gap-3">
          <ShieldCheck :class="['size-5', verification.state?.verified ? 'text-success' : 'text-muted-foreground']" />
          <strong id="emailVerificationState" :class="['flex-1 text-sm', verification.state?.verified && 'text-success']">{{ t(verification.label) }}</strong>
          <Button id="emailVerificationRefresh" variant="ghost" size="sm" :disabled="verification.busy || !verification.supported" @click="verification.status = ''; loadVerification()"><RefreshCw />{{ t('刷新验证状态') }}</Button>
        </div>
        <p id="emailVerificationReason" role="status" class="text-xs text-muted-foreground empty:hidden">{{ reasonText }}</p>
        <form id="emailVerificationForm" :hidden="verification.state?.verified === true" @submit.prevent="verify('confirm')">
          <fieldset id="emailVerificationFields" :disabled="verification.busy || !verification.state" class="flex flex-wrap items-end gap-2">
            <Field :label="t('邮箱验证码')" for="emailVerificationCode" class="min-w-52 flex-1">
              <Input id="emailVerificationCode" v-model="verification.code" maxlength="12" inputmode="numeric" autocomplete="one-time-code" spellcheck="false" placeholder="000000" required :disabled="codeDisabled" class="font-mono tracking-[0.3em]" />
            </Field>
            <Button id="emailVerificationConfirm" type="submit" :disabled="codeDisabled">{{ t('确认验证') }}</Button>
            <Button id="emailVerificationSend" variant="outline" :disabled="sendDisabled" @click="verify('send')">{{ seconds > 0 ? t('重新发送（{0} 秒）', [seconds]) : t('发送验证码') }}</Button>
          </fieldset>
        </form>
        <p id="emailVerificationStatus" role="status" aria-live="polite" class="text-sm text-muted-foreground empty:hidden">{{ verification.status }}</p>
      </div>
    </SettingsCard>

    <SettingsCard :title="t('修改密码')" :icon="KeyRound">
      <form id="accountPasswordForm" @submit.prevent="update('password')">
        <fieldset id="accountPasswordFields" :disabled="credentialsLocked" class="grid gap-4 sm:grid-cols-2">
          <Field :label="t('当前密码')" for="passwordCurrentPassword" class="sm:col-span-2"><Input id="passwordCurrentPassword" v-model="current" type="password" required :class="calm" maxlength="72" autocomplete="current-password" /></Field>
          <Field :label="t('新密码（至少 8 位，含任意两类字符）')" for="newPassword"><Input id="newPassword" v-model="next" type="password" required :class="calm" maxlength="72" autocomplete="new-password" /></Field>
          <Field :label="t('确认新密码')" for="newPasswordConfirm"><Input id="newPasswordConfirm" v-model="confirmNext" type="password" required :class="calm" maxlength="72" autocomplete="new-password" /></Field>
          <div class="sm:col-span-2"><Button type="submit">{{ t('修改密码并退出登录') }}</Button></div>
        </fieldset>
      </form>
      <StatusLine id="accountPasswordStatus" :text="passwordStatus.text" :error="passwordStatus.error" />
    </SettingsCard>

    <SettingsCard :title="t('登录安全')" :icon="LogOut">
      <form id="accountSessionsForm" @submit.prevent="onSessionsSubmit($event as SubmitEvent)">
        <fieldset id="accountSessionsFields" :disabled="credentialsLocked" class="grid gap-4">
          <details id="sessionDetails" class="group rounded-lg border" @toggle="onSessionsToggle">
            <summary class="flex cursor-pointer list-none items-center gap-2 px-3.5 py-2.5 text-sm font-medium select-none hover:bg-muted/40 [&::-webkit-details-marker]:hidden">{{ t('有效登录会话') }}<span class="ml-auto text-xs text-muted-foreground group-open:hidden">{{ t('展开') }}</span></summary>
            <div class="grid gap-2 border-t p-3.5">
              <div><Button id="sessionsRefresh" variant="ghost" size="sm" :disabled="sessionList.loading" @click="loadSessions"><RefreshCw />{{ t('刷新列表') }}</Button></div>
              <p id="sessionListStatus" role="status" aria-live="polite" class="text-sm text-muted-foreground empty:hidden">{{ sessionNote }}</p>
              <div id="sessionList" class="grid gap-2">
                <div v-for="session in sessionList.items" :key="session.id" class="account-session-row flex flex-wrap items-start gap-3 rounded-lg bg-muted/40 px-3.5 py-3 text-xs">
                  <div class="grid min-w-0 flex-1 gap-0.5 text-muted-foreground [overflow-wrap:anywhere]">
                    <strong class="text-sm text-foreground">{{ t(session.current ? '本次登录' : '其他登录') }}</strong>
                    <div>{{ t('登录时间') + t('：') + (when(session.created_at) || t('未记录')) }}</div>
                    <div>{{ t('最近访问') + t('：') + (when(session.last_seen_at) || t('未记录')) }}</div>
                    <div>{{ t('到期时间：{0}', [when(session.expires_at) || t('未知')]) }}</div>
                    <div>{{ t('浏览器标识：{0}', [session.user_agent || t('未记录')]) }}</div>
                  </div>
                  <Button v-if="!session.current" type="submit" variant="outline" size="sm" :data-session-id="session.id">{{ t('退出此登录') }}</Button>
                </div>
              </div>
            </div>
          </details>
          <div class="flex flex-wrap items-end gap-3">
            <Field :label="t('当前密码')" for="sessionsCurrentPassword" class="min-w-52 flex-1"><Input id="sessionsCurrentPassword" v-model="sessionsPassword" type="password" required :class="calm" maxlength="72" autocomplete="current-password" /></Field>
            <Button type="submit" class="primary-button">{{ t('退出其他登录') }}</Button>
          </div>
        </fieldset>
      </form>
      <StatusLine id="accountSessionsStatus" :text="sessionsStatus.text" :error="sessionsStatus.error" />
    </SettingsCard>

    <LoginOAuthCard />

    <SettingsCard id="securityEventsDetails" collapsible :title="t('账号安全记录')" :icon="History" @toggle="open => { events.open = open; if (open) loadEvents(true) }">
      <div><Button id="securityEventsRefresh" variant="ghost" size="sm" :disabled="events.busy" @click="loadEvents(true)"><RefreshCw />{{ t('刷新记录') }}</Button></div>
      <p id="securityEventsStatus" role="status" aria-live="polite" class="text-sm text-muted-foreground empty:hidden">{{ events.message }}</p>
      <div id="securityEventsList" class="grid divide-y rounded-lg border empty:hidden">
        <div v-for="item in events.items" :key="item.id" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-3.5 py-2.5 text-sm">
          <span class="[overflow-wrap:anywhere]">{{ eventLabel(item) }}</span>
          <time class="text-xs text-muted-foreground tabular-nums">{{ when(item.created_at) || t('时间未知') }}</time>
        </div>
      </div>
      <div><Button id="securityEventsMore" :hidden="!events.cursor" variant="outline" size="sm" :disabled="events.busy" @click="loadEvents(false)">{{ t('加载更早记录') }}</Button></div>
    </SettingsCard>
  </div>
</template>
