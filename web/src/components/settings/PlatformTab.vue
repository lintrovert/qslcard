<script setup lang="ts">
// The account platform, shown in parts (`section`): in 系统设置 (system administrator) 账户管理 = new accounts and
// every member with their permissions and quota, 注册与邀请 = how long invite codes last, invite codes and the sign-up
// address (the sign-up and invite switches are in 站点功能), 系统功能 = default image quota, 操作记录 = the platform
// log; in 用户设置 a member's own invite codes. All parts stay built (only shown or hidden), so drafts survive switching. Read each time it is shown or switches part (other tabs can change the
// same switches); every action reloads the data afterwards.
import { computed, reactive, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { Check, Copy, ExternalLink, HardDrive, KeyRound, Ticket, ToggleRight, UserPlus, Users } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { passwordMessage, passwordValid } from '@/lib/password'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import MemberCard, { type Member } from '@/components/platform/MemberCard.vue'
import PlatformAudit from '@/components/platform/PlatformAudit.vue'
import { useEdits } from '@/lib/edits'
import DateTimeParts from '@/components/DateTimeParts.vue'

interface Invite { token_hash: string; code?: string; issuer?: string; issuer_name?: string; issuer_callsign?: string; recipient_callsign?: string; used_by?: string | null; expires_at: string; revoked: number | string; banned: number | string; deleted: number | string }
interface Platform { is_admin: boolean; can_invite: boolean; registration_open: number | string; public_log_allowed?: number | string; invites_enabled: number | string; invite_days: number; default_quota_mb?: number; features?: Record<string, string>; users: Member[]; invites: Invite[] }

export type PlatformSection = 'users' | 'registration' | 'features' | 'audit' | 'invites'
const props = withDefaults(defineProps<{ active: boolean; section?: PlatformSection }>(), { section: 'invites' })
const data = ref<Platform | null>(null), busy = ref(false), status = ref(''), version = ref(0)
const policy = reactive({ days: '7', quota: '200' }), edits = useEdits(policy)
const quotas = reactive<Record<string, string>>({})   // quotas typed for members and not saved yet
const newUser = reactive({ callsign: '', username: '', password: '', email: '' })
const inviteCode = ref('')
const expiry = reactive<Record<string, string>>({})

/** `saved`: the settings just saved; other changed ones keep what was typed. */
async function load(saved: string[] = []) {
  const result = await api<Platform>('/platform.php', { cache: 'no-store' })
  data.value = result; version.value++ // redraw cards and switches from the server's answer
  edits.take({ days: String(result.invite_days), quota: String(result.default_quota_mb ?? 200) }, saved)
  for (const invite of result.invites || []) expiry[invite.token_hash] = invite.expires_at.replace(' ', 'T').slice(0, 16)
  status.value = ''
}
async function act(input: Record<string, unknown>, saved?: string[]) {
  if (busy.value) return
  busy.value = true; status.value = t('正在处理')
  try { const result = await api('/platform.php', { method: 'POST', body: JSON.stringify(input) }); await load(saved); return result }
  catch (error) { const message = (error as Error).message; try { await load() } catch { /* keep the last data */ } status.value = message }
  finally { busy.value = false }
}
const settings = { days: () => ({ action: 'invite_policy', days: Number(policy.days) }), quota: () => ({ action: 'quota_default', mb: Number(policy.quota) }) }
/** The save beside a setting: says itself how it went. */
async function saveItem(item: keyof typeof settings) {
  if (busy.value) return false
  busy.value = true; status.value = ''
  try { await api('/platform.php', { method: 'POST', body: JSON.stringify(settings[item]()) }); await load([item]) } finally { busy.value = false }
}
const note = (text: string) => { status.value = text }

async function createUser(event: Event) {
  if (!passwordValid(newUser.password)) { status.value = t(passwordMessage); return }
  const result = await act({ action: 'create', ...newUser })
  if (result) { Object.assign(newUser, { callsign: '', username: '', password: '', email: '' }); (event.target as HTMLFormElement).reset() }
}
async function createInvite() { const result = await act({ action: 'invite' }) as { code?: string } | undefined; if (result?.code) inviteCode.value = result.code }

const inviteState = (invite: Invite) => (Number(invite.deleted) ? '已删除' : Number(invite.banned) ? '已封禁' : Number(invite.revoked) ? '已废弃' : invite.used_by ? '已使用'
  : Date.parse(invite.expires_at.replace(' ', 'T') + 'Z') < Date.now() ? '已过期' : !Number(data.value?.invites_enabled) ? '全局暂停' : '可用')
const stateTone = (state: string) => (state === '可用' ? 'bg-success/15 text-success' : state === '已使用' ? 'bg-primary/12 text-primary' : 'bg-muted text-muted-foreground')
// a code somebody may still be about to use is asked about; one that no longer works is not
function inviteAction(label: string, invite: Invite, action: string) { if (inviteState(invite) !== '可用' || confirm(t('确认{0}？', [t(label)]))) void act({ action, token_hash: invite.token_hash }) }
// sign-up address to hand to new members
const registerUrl = new URL('/register', location.origin).href
const copied = ref(false)
async function copyRegister() {
  try { await navigator.clipboard.writeText(registerUrl); copied.value = true; setTimeout(() => { copied.value = false }, 2000) }
  catch { status.value = t('无法复制，请手动选择地址。') }
}
const showInvites = computed(() => !!data.value && (data.value.can_invite || (data.value.invites?.length ?? 0) > 0))
watch(() => [props.active, props.section] as const, ([active]) => { if (active && !busy.value) load().catch(error => { status.value = (error as Error).message }) }, { immediate: true })
const admin = computed(() => !!data.value?.is_admin)
const inviteSection = computed(() => props.section === 'registration' || props.section === 'invites')
const card = 'grid gap-4 rounded-xl border bg-card p-4 shadow-xs sm:p-5'
const heading = 'flex items-center gap-2 text-sm font-semibold'
</script>

<template>
  <div class="grid gap-5">
    <p id="platformStatus" role="status" class="text-sm text-muted-foreground empty:hidden">{{ status }}</p>

    <fieldset :disabled="busy" class="grid min-w-0 gap-5">
      <section v-show="section === 'registration'" id="platformRegistration" :hidden="!admin" class="grid gap-5">
        <form :class="card" @submit.prevent="act(settings.days(), ['days'])">
          <h2 :class="heading"><KeyRound class="size-4 text-muted-foreground" />{{ t('注册与邀请码') }}</h2>
          <p id="registrationSwitches" class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-muted-foreground">
            <ToggleRight class="size-4 shrink-0" aria-hidden="true" />
            <span>{{ t('开放注册：{0} · 邀请码注册：{1}', [t(Number(data?.registration_open) ? '已开启' : '已关闭'), t(Number(data?.invites_enabled) ? '已开启' : '已关闭')]) }}</span>
            <RouterLink id="registrationSwitchesLink" to="/system#tab-site-features" class="font-medium text-primary hover:underline">{{ t('在站点功能中修改') }}</RouterLink>
          </p>
          <Field :label="t('新邀请码有效天数')" for="inviteDays" :dirty="edits.dirty('days')" :save="() => saveItem('days')"><Input id="inviteDays" v-model="policy.days" type="number" min="1" max="3650" required /></Field>
          <div><Button type="submit">{{ t('保存策略') }}</Button></div>
        </form>
      </section>

      <section v-show="section === 'features'" id="platformFeatures" :hidden="!admin" class="grid gap-5">
        <div class="grid gap-5">
          <form :class="card" @submit.prevent="act(settings.quota(), ['quota'])">
            <h2 :class="heading"><HardDrive class="size-4 text-muted-foreground" />{{ t('图片存储配额') }}</h2>
            <Field :label="t('成员默认配额（MB，0 表示不限）')" for="defaultQuota" :dirty="edits.dirty('quota')" :save="() => saveItem('quota')"><Input id="defaultQuota" v-model="policy.quota" type="number" min="0" max="1048576" step="1" required /></Field>
            <p class="text-xs leading-relaxed text-muted-foreground">{{ t('统计范围为 QSL 卡图片、QSO 收卡图片、eQSL 图片和 eQSL 凭证，系统管理员自己的站点不限。达到上限后，成员无法上传图片，访客无法提交 eQSL 凭证。') }}</p>
            <div><Button type="submit">{{ t('保存默认配额') }}</Button></div>
          </form>
        </div>
      </section>

      <section v-show="section === 'users'" id="platformAdmin" :hidden="!admin" class="grid gap-5">
        <form id="createUser" :class="card" @submit.prevent="createUser">
          <h2 :class="heading"><UserPlus class="size-4 text-muted-foreground" />{{ t('创建账号') }}</h2>
          <div class="grid gap-4 sm:grid-cols-2">
            <Field :label="t('呼号')" for="createCallsign"><Input id="createCallsign" v-model="newUser.callsign" name="callsign" required maxlength="32" autocapitalize="characters" class="uppercase" /></Field>
            <Field :label="t('账号')" for="createUsername"><Input id="createUsername" v-model="newUser.username" name="username" required minlength="3" maxlength="64" autocomplete="off" /></Field>
            <Field :label="t('初始密码（至少 8 位，含任意两类字符）')" for="createPassword"><Input id="createPassword" v-model="newUser.password" name="password" type="password" required minlength="8" maxlength="72" autocomplete="new-password" /></Field>
            <Field :label="t('邮箱（选填）')" for="createEmail"><Input id="createEmail" v-model="newUser.email" name="email" type="email" maxlength="254" /></Field>
          </div>
          <div><Button type="submit"><UserPlus />{{ t('创建并开通账号') }}</Button></div>
        </form>

        <div class="grid gap-3">
          <h2 :class="[heading, 'px-1']"><Users class="size-4 text-muted-foreground" />{{ t('平台账号') }}<span v-if="data" class="font-normal text-muted-foreground">{{ data.users?.length ?? 0 }}</span></h2>
          <div id="platformUsers" class="grid gap-3">
            <MemberCard v-for="user in data?.users || []" :key="`${user.id}:${version}`" :user="user" :features="data?.features || {}" :default-quota="data?.default_quota_mb ?? 200" :drafts="quotas" :act="act" :note="note" />
          </div>
        </div>
      </section>

      <section v-show="inviteSection" id="platformInvites" :hidden="!showInvites" :class="card">
        <div class="flex flex-wrap items-center gap-3">
          <h2 :class="[heading, 'flex-1']"><Ticket class="size-4 text-muted-foreground" />{{ t('邀请码') }}</h2>
          <Button id="createInvite" :disabled="!data?.can_invite || !Number(data?.invites_enabled)" @click="createInvite"><Ticket />{{ t('生成邀请码') }}</Button>
        </div>
        <p class="text-xs text-muted-foreground">{{ t('邀请码仅可注册一次。废弃或删除后不可再使用；已注册账号不受影响。') }}</p>
        <output id="inviteCode" class="rounded-lg bg-primary/8 px-3.5 py-2.5 font-mono text-sm break-all text-primary empty:hidden">{{ inviteCode }}</output>
        <div id="inviteList" class="grid gap-2">
          <div v-for="invite in data?.invites || []" :key="invite.token_hash" class="grid gap-2 rounded-lg border px-3.5 py-3 text-sm">
            <div class="flex flex-wrap items-start gap-2">
              <code class="min-w-0 flex-1 font-mono text-xs break-all">{{ invite.code || t('历史码：仅存哈希 {0}', [invite.token_hash]) }}</code>
              <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', stateTone(inviteState(invite))]">{{ t(inviteState(invite)) }}</span>
            </div>
            <p class="text-xs text-muted-foreground [overflow-wrap:anywhere]">{{ t('{0} · 生成者：{1} {2} · 注册者呼号：{3} · 到期：{4} UTC', [t(inviteState(invite)), invite.issuer_name || invite.issuer, invite.issuer_callsign || '', invite.recipient_callsign || t('未使用'), invite.expires_at]) }}</p>
            <div v-if="!Number(invite.deleted)" class="flex flex-wrap items-end gap-2">
              <Button variant="outline" size="sm" @click="inviteAction('废弃', invite, 'revoke_invite')">{{ t('废弃') }}</Button>
              <Button variant="ghost" size="sm" class="text-destructive hover:bg-destructive/10 hover:text-destructive" @click="inviteAction('删除邀请码', invite, 'delete_invite')">{{ t('删除邀请码') }}</Button>
              <template v-if="data?.is_admin">
                <Button v-if="Number(invite.banned)" variant="outline" size="sm" @click="act({ action: 'unban_invite', token_hash: invite.token_hash })">{{ t('解除封禁') }}</Button>
                <Button v-else variant="outline" size="sm" @click="act({ action: 'ban_invite', token_hash: invite.token_hash })">{{ t('封禁邀请码') }}</Button>
                <form v-if="!invite.used_by" class="flex flex-wrap items-end gap-2" @submit.prevent="act({ action: 'invite_expiry', token_hash: invite.token_hash, expires_at: (expiry[invite.token_hash] || '').replace(' ', 'T') })">
                  <div class="grid gap-1 text-xs text-muted-foreground">{{ t('有效期截止（UTC）') }}<DateTimeParts :id-prefix="`inviteExpiry_${invite.token_hash.slice(0, 8)}`" v-model="expiry[invite.token_hash]" required /></div>
                  <Button type="submit" variant="outline" size="sm">{{ t('修改有效期') }}</Button>
                </form>
              </template>
            </div>
          </div>
        </div>
      </section>
    </fieldset>
    <p v-show="inviteSection" id="inviteUnavailable" :hidden="!data || data.can_invite" class="text-sm text-muted-foreground">{{ t('尚未获得邀请权限。') }}</p>

    <PlatformAudit v-if="admin" v-show="section === 'audit'" :users="data?.users || []" />
    <section v-show="inviteSection" id="registerEntry" :class="card">
      <div class="flex flex-wrap items-start gap-3">
        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary"><UserPlus class="size-5" /></span>
        <div class="min-w-0 flex-1">
          <h2 class="text-sm font-semibold">{{ t('注册入口') }}</h2>
          <p class="mt-0.5 text-xs leading-relaxed text-muted-foreground">{{ t('将注册地址发送给新成员。开放注册需管理员审核，使用邀请码注册免审核。') }}</p>
        </div>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <code class="min-w-0 flex-1 basis-56 truncate rounded-lg border bg-muted/50 px-3.5 py-2.5 font-mono text-xs">{{ registerUrl }}</code>
        <Button variant="outline" @click="copyRegister"><component :is="copied ? Check : Copy" />{{ t(copied ? '已复制' : '复制链接') }}</Button>
        <Button as="a" href="/register" target="_blank" rel="noopener"><ExternalLink />{{ t('打开注册页') }}</Button>
      </div>
    </section>
  </div>
</template>
