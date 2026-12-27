<script setup lang="ts">
// Mail templates for every e-mail the site sends, each in five languages: the card-shipping notice, the receipt /
// reply notice, request mails, alerts, the test mail and the sign-in / security codes. Variables to insert, an on/off
// switch per type (codes needed to sign up, verify or recover are always sent), "restore defaults" (a draft until
// saved), an unsaved-changes guard when switching type, the ending every mail gets, and a test mail.
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { BellRing, Braces, Inbox, KeyRound, Mail, MailCheck, RefreshCw, RotateCcw, Send, Settings2 } from 'lucide-vue-next'
import { api, apiBase, token } from '@/lib/api'
import { systemAdmin } from '@/lib/site'
import { useEdits } from '@/lib/edits'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import NearSave from '@/components/ui/NearSave.vue'
import Textarea from '@/components/ui/Textarea.vue'
import SiteFeatureNote from '@/components/settings/SiteFeatureNote.vue'

// every mail type, grouped; the first two keep their own variables here, the others get theirs from the server
const groups = [
  ['寄卡与回卡', Send, [['shipping', '寄卡通知模板'], ['card_mailed', '卡片已寄出（发给对方）'], ['receipt_reminder', '确认收卡提醒（发给对方）'], ['receipt', '妥收与回卡通知模板']]],
  ['来卡申请', Inbox, [['request_new', '新申请提醒（发给本站）'], ['request_received', '申请已收到（发给申请人）'], ['eyeball_received', 'Eyeball 申请已收到（发给申请人）']]],
  ['提醒与测试', BellRing, [['receipt_alert', '签收提醒（发给本站）'], ['mail_test', '发信测试邮件']]],
  ['账号与安全', KeyRound, [['email_verification', '邮箱验证码'], ['registration_code', '注册验证码'], ['password_reset', '密码重置'], ['password_changed', '密码已重置通知']]],
] as const
type Kind = (typeof groups)[number][2][number][0]
const kindNames: Record<string, string> = Object.fromEntries(groups.flatMap(([, , items]) => (items as readonly (readonly [string, string])[]).map(([value, name]) => [value, name])))
const kindList = Object.keys(kindNames) as Kind[]
const kindName = (value: Kind) => kindNames[value] || ''
const languages = [['zh', '中文模板'], ['en', 'English'], ['ja', '日本語'], ['fr', 'Français'], ['ru', 'Русский']] as const
const keys = languages.flatMap(([code]) => [`subject_${code}`, `body_${code}`])
const localVariables: Partial<Record<Kind, [string, string][]>> = {
  shipping: [['callsign', '对方呼号'], ['card_id', '卡片 ID'], ['station', '本站呼号'], ['site_name', '站点名称'], ['created_date', '通知日期'], ['dispatch_by', '预计寄出截止日期'], ['sent_date', '寄出日期（未寄出时为预计日期）'], ['tracking', '物流信息整句（无单号时为空）'], ['carrier', '承运商'], ['tracking_no', '运单号'], ['tracking_url', '物流查询链接'], ['owner_email', '台站所有者邮箱（接收访客回复）']],
  receipt: [['callsign', '对方呼号'], ['station', '本站呼号'], ['site_name', '站点名称'], ['schedule', '回卡排期说明'], ['planned_date', '计划寄出日期'], ['qso_date', '通联时间'], ['owner_email', '台站所有者邮箱（接收访客回复）']],
}
const serverVariables = ref<[string, string][]>([])
const variableList = computed(() => localVariables[kind.value] || serverVariables.value)
// mails to the other station: when they are sent (trigger point) and an optional delay in days, sent once
const visitorMail = ref<{ node: string; delay_days: number; default_delay: number } | null>(null)
const switchable = ref(true), signatures = ref<Record<string, string>>({}), signatureStation = ref('')
// the signature as a pattern: {station} is the account's call sign when the mail is sent
const signatureLine = (code: string) => { const line = signatures.value[code] || '', call = signatureStation.value; return (call && line.startsWith(call) ? '{station}' + line.slice(call.length) : line).replace(/NPCTeam$/, '') }

const route = useRoute(), router = useRouter()
const queryKind = () => (kindList.includes(route.query.kind as Kind) ? route.query.kind as Kind : 'shipping')
const kind = ref<Kind>(queryKind())
const values = reactive<Record<string, string>>(Object.fromEntries(keys.map(key => [key, ''])))
const options = reactive({ enabled: false, bilingual: false, delay: '0' })
const texts = useEdits(values, keys), choices = useEdits(options), dirty = computed(() => texts.dirty(...keys) || choices.dirty('enabled', 'bilingual', 'delay'))
const ready = ref(false), busy = ref(false), loadFailed = ref(false)
const status = ref(''), mailReady = ref(false), fromAddress = ref('')
const variable = ref('callsign')
const placeholder = computed(() => '{' + variable.value + '}')
let defaults: Record<string, unknown> = {}
let target: HTMLInputElement | HTMLTextAreaElement | null = null
const remember = (event: FocusEvent) => { target = event.target as HTMLInputElement | HTMLTextAreaElement }

const receipt = computed(() => kind.value === 'receipt')
const path = () => `/notification-settings.php?kind=${kind.value}`
const textsOf = (data: Record<string, unknown>) => Object.fromEntries(keys.map(key => [key, String(data?.[key] ?? '')]))
/** What is saved now; after saving some items only, the other changed ones stay as typed. */
function fill(data: Record<string, unknown>, items?: string[]) {
  texts.take(textsOf(data), items)
  choices.take({ enabled: !!data?.enabled, bilingual: data?.bilingual === true, delay: String(visitorMail.value?.delay_days ?? 0) }, items)
}
async function load() {
  ready.value = false; busy.value = true; loadFailed.value = false; status.value = t('正在读取')
  try {
    const data = await api<{ settings: Record<string, unknown>; defaults: Record<string, unknown>; mail_ready: boolean; from_address: string; switchable?: boolean; variables?: [string, string][]; signatures?: Record<string, string>; signature_station?: string; visitor_mail?: { node: string; delay_days: number; default_delay: number } | null }>(path(), { cache: 'no-store' })
    visitorMail.value = data.visitor_mail || null
    defaults = data.defaults || {}; fill(data.settings)
    mailReady.value = !!data.mail_ready; fromAddress.value = data.from_address || ''
    switchable.value = data.switchable !== false; serverVariables.value = data.variables || []; signatures.value = data.signatures || {}; signatureStation.value = data.signature_station || ''
    variable.value = variableList.value[0]?.[0] || ''
    ready.value = true; status.value = ''
  } catch (error) { status.value = (error as Error).message; loadFailed.value = true }
  finally {
    busy.value = false
    // tabs are disabled while loading, which drops keyboard focus: give it back to the chosen tab
    if (refocus) { const id = refocus + 'TemplateTab'; refocus = ''; void nextTick(() => document.getElementById(id)?.focus()) }
  }
}
let refocus = ''
function switchKind(next: Kind) {
  if (busy.value || next === kind.value) return
  if (dirty.value && !confirm(t('当前模板尚未保存，确认切换并放弃修改？'))) return
  kind.value = next
  void router.replace({ query: { ...route.query, kind: next }, hash: route.hash })   // keep the tab (the page is part of 用户设置 → 邮件)
  void load()
}
// on phones the types are one row to swipe: keep the chosen one in view
watch(kind, value => { void nextTick(() => {
  const chosen = document.getElementById(value + 'TemplateTab'), row = chosen?.closest('[role=tablist]')
  if (!chosen || !row || row.scrollWidth <= row.clientWidth) return   // only sideways: the page itself stays where it is
  const a = chosen.getBoundingClientRect(), b = row.getBoundingClientRect()
  row.scrollLeft += a.left < b.left ? a.left - b.left - 8 : a.right > b.right ? a.right - b.right + 8 : 0
}) }, { immediate: true })
function onTabKey(event: KeyboardEvent) {
  if (!['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) return
  event.preventDefault()
  const at = kindList.indexOf(kind.value), last = kindList.length - 1
  const index = event.key === 'Home' ? 0 : event.key === 'End' ? last : ['ArrowLeft', 'ArrowUp'].includes(event.key) ? (at === 0 ? last : at - 1) : (at === last ? 0 : at + 1)
  const next = kindList[index]
  document.getElementById(next + 'TemplateTab')?.focus(); refocus = next; switchKind(next)
}
function insert() {
  const el = target || (document.getElementById('body_zh') as HTMLTextAreaElement)
  el.setRangeText(`{${variable.value}}`, el.selectionStart ?? el.value.length, el.selectionEnd ?? el.value.length, 'end')
  values[el.id] = el.value; el.focus()
}
function restoreDefaults() {
  if (!confirm(t('恢复当前类型的默认模板草稿？保存后才会生效。'))) return
  Object.assign(values, textsOf(defaults)); options.bilingual = defaults.bilingual === true
  status.value = t('已恢复默认草稿，尚未保存')
}
/** The whole template as written, or only these items. */
async function put(items?: string[]) {
  if (!ready.value || busy.value) return false
  busy.value = true; status.value = items ? '' : t('正在保存')
  try {
    const choice = choices.values(items?.filter(item => item in options))
    const input = { bilingual: choice.bilingual, ...(switchable.value ? { enabled: choice.enabled } : {}), ...(visitorMail.value ? { delay_days: Number(choice.delay) } : {}), ...texts.values(items?.filter(item => item in values)) }
    const data = await api<{ settings: Record<string, unknown> }>(path(), { method: 'PUT', body: JSON.stringify(input) })
    if (visitorMail.value) visitorMail.value.delay_days = Number(choice.delay)
    fill(data.settings, items)
    return true
  } finally { busy.value = false }
}
async function save() {
  try { if (await put()) status.value = t('模板已保存') } catch (error) { status.value = (error as Error).message }
}

// test mail to the admin address (server rate-limits it)
const testBusy = ref(false), testStatus = ref('')
async function sendTest() {
  if (!confirm(t('向已配置的管理员邮箱发送一封测试邮件？'))) return
  testBusy.value = true; testStatus.value = t('正在发送')
  try {
    const response = await fetch(`${apiBase}/mail-test.php`, { method: 'POST', headers: { 'X-Admin-Token': token() } })
    const result = await response.json().catch(() => ({}))
    if (!response.ok) throw new Error(t(result.error || '测试失败'))
    testStatus.value = t(result.data.message)
  } catch (error) { testStatus.value = (error as Error).message }
  finally { testBusy.value = false }
}

onMounted(load)
const tab = 'inline-flex flex-1 items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-medium whitespace-nowrap max-sm:gap-1.5 max-sm:px-2 max-sm:text-[13px] text-muted-foreground transition-colors hover:text-foreground aria-selected:bg-primary aria-selected:text-primary-foreground aria-selected:shadow-sm disabled:opacity-60'
</script>

<template>
  <div class="mx-auto grid max-w-6xl gap-5">
    <!-- every mail type, in groups: one row to swipe on phones, a grid of groups from tablet width up -->
    <div class="mail-template-tabs flex min-w-0 max-w-full gap-1 overflow-x-auto rounded-xl border bg-card p-1.5 shadow-xs sm:grid sm:grid-cols-2 sm:gap-3 sm:overflow-visible sm:p-3 xl:grid-cols-4" role="tablist" :aria-label="t('邮件类型')" @keydown="onTabKey">
      <div v-for="[group, icon, items] in groups" :key="group" class="flex shrink-0 items-center gap-1 sm:grid sm:content-start">
        <p class="flex shrink-0 items-center gap-1.5 px-1 text-xs font-semibold text-muted-foreground max-sm:hidden"><component :is="icon" class="size-3.5" />{{ t(group) }}</p>
        <button
          v-for="[value, name] in items" :id="`${value}TemplateTab`" :key="value" type="button" role="tab" :data-mail-kind="value" aria-controls="notificationSettingsForm"
          :aria-selected="kind === value" :tabindex="kind === value ? 0 : -1" :disabled="busy" :class="[tab, 'flex-none sm:justify-start! sm:text-left sm:whitespace-normal!']" @click="switchKind(value)"
        >{{ t(name) }}</button>
      </div>
    </div>

    <div class="flex flex-wrap items-center gap-3">
      <h2 id="notificationTemplateTitle" class="text-lg font-semibold">{{ kind === 'shipping' ? t('寄卡通知邮件模板') : kind === 'receipt' ? t('QSL 妥收与回卡邮件模板') : t(kindName(kind)) }}</h2>
      <p id="notificationSettingsStatus" role="status" aria-live="polite" :class="['text-sm empty:hidden', loadFailed ? 'text-destructive' : 'text-muted-foreground']">{{ status }}</p>
      <Button id="notificationSettingsReload" :hidden="!loadFailed" variant="outline" size="sm" @click="load"><RefreshCw />{{ t('重新读取') }}</Button>
    </div>

    <form id="notificationSettingsForm" role="tabpanel" :aria-labelledby="`${kind}TemplateTab`" class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_19rem]" @submit.prevent="save">
      <fieldset id="notificationSettingsFields" :disabled="!ready || busy" class="grid min-w-0 gap-4">
        <section v-for="[code, name] in languages" :key="code" class="grid gap-3 rounded-xl border bg-card p-4 shadow-xs sm:p-5">
          <h3 class="flex items-center gap-2 text-sm font-semibold"><span class="rounded-md bg-primary/10 px-1.5 py-0.5 font-mono text-[11px] text-primary uppercase">{{ code }}</span>{{ code === 'zh' ? t(name) : name }}</h3>
          <Field :label="t('主题')" :for="`subject_${code}`" :dirty="texts.dirty(`subject_${code}`)" :save="() => put([`subject_${code}`])"><Input :id="`subject_${code}`" v-model="values[`subject_${code}`]" maxlength="200" required @focus="remember" /></Field>
          <Field :label="t('正文')" :for="`body_${code}`" :dirty="texts.dirty(`body_${code}`)" :save="() => put([`body_${code}`])"><Textarea :id="`body_${code}`" v-model="values[`body_${code}`]" rows="9" maxlength="6000" required class="font-mono text-[13px]" @focus="remember" /></Field>
          <!-- the same ending on every mail: the automatic-mail line above, then this signature -->
          <p v-if="signatures[code]" class="mail-signature text-xs text-muted-foreground [overflow-wrap:anywhere]">
            {{ t('每封邮件末尾自动附加：') }}
            <span class="font-mono">{{ signatureLine(code) }}</span><a href="https://www.npcteam.com" target="_blank" rel="noopener" class="font-mono font-medium text-primary hover:underline">NPCTeam</a>
            <span v-if="signatureStation" class="block">{{ t('{station} 为发信账号的台站呼号，本账号当前为 {0}。', [signatureStation]) }}</span>
          </p>
        </section>
      </fieldset>

      <aside class="grid gap-4 lg:sticky lg:top-20">
        <section class="grid gap-3 rounded-xl border bg-card p-4 shadow-xs">
          <h3 class="flex items-center gap-2 text-sm font-semibold"><Settings2 class="size-4 text-muted-foreground" />{{ t('发送选项') }}</h3>
          <SiteFeatureNote v-if="kind === 'shipping'" feature="notifications" />
          <SiteFeatureNote v-else-if="kind === 'receipt_alert'" feature="receipt_alerts" />
          <NearSave inline :hidden="!switchable" :label="t(kind === 'shipping' ? '启用寄卡通知' : '发送此类邮件')" :dirty="switchable && choices.dirty('enabled')" :save="() => put(['enabled'])"><label class="flex items-center gap-2.5 text-sm"><input id="notificationEnabled" v-model="options.enabled" type="checkbox" role="switch" class="size-4 accent-primary" :disabled="!ready || busy">{{ t(kind === 'shipping' ? '启用寄卡通知' : '发送此类邮件') }}</label></NearSave>
          <!-- mails to the other station: trigger point and delay (sent once, never repeated) -->
          <div v-if="visitorMail" id="notificationTiming" class="grid gap-2 rounded-lg bg-muted/50 p-3 text-sm">
            <p><span class="text-muted-foreground">{{ t('发送时机：') }}</span>{{ t(visitorMail.node) }}</p>
            <Field :label="t(kind === 'receipt_reminder' ? '寄出后第几天提醒' : '延迟发送（天）')" for="notificationDelay" :dirty="choices.dirty('delay')" :save="() => put(['delay'])">
              <Input id="notificationDelay" v-model="options.delay" type="number" :min="kind === 'receipt_reminder' ? 1 : 0" max="365" step="1" required class="w-28" :disabled="!ready || busy" />
            </Field>
            <p class="text-xs leading-relaxed text-muted-foreground">{{ t(kind === 'receipt_reminder' ? '自实际寄出日期起算；对方已扫码签收时不发送。每张卡片仅提醒一次。' : '0 表示到达发送时机后立即发送。每封邮件仅发送一次。') }}</p>
            <p class="text-xs leading-relaxed text-muted-foreground">{{ t('对方邮件默认关闭；关闭时仍可在卡片寄送页手动发送。') }}</p>
          </div>
          <p v-if="!switchable" id="notificationAlwaysSent" class="text-xs leading-relaxed text-muted-foreground">{{ t('用于登录与账号安全，始终发送，无法关闭。') }}</p>
          <NearSave inline :label="t('附上双语')" :dirty="choices.dirty('bilingual')" :save="() => put(['bilingual'])"><label class="flex items-center gap-2.5 text-sm"><input id="notificationBilingual" v-model="options.bilingual" type="checkbox" role="switch" class="size-4 accent-primary" :disabled="!ready || busy">{{ t('附上双语') }}</label></NearSave>
          <div class="grid gap-2 pt-1">
            <Button id="notificationSave" type="submit" :disabled="!ready || busy">{{ kind === 'shipping' ? t('保存寄卡通知模板') : receipt ? t('保存回卡邮件模板') : t('保存邮件模板') }}</Button>
            <Button id="notificationDefaults" variant="ghost" :disabled="!ready || busy" @click="restoreDefaults"><RotateCcw />{{ t('恢复默认草稿') }}</Button>
          </div>
        </section>

        <section class="notification-template-tools grid gap-3 rounded-xl border bg-card p-4 shadow-xs">
          <h3 class="flex items-center gap-2 text-sm font-semibold"><Braces class="size-4 text-muted-foreground" />{{ t('插入变量') }}</h3>
          <p class="text-xs leading-relaxed text-muted-foreground">{{ t('请先将光标置于主题或正文的插入位置，再选择变量。') }}</p>
          <NativeSelect id="notificationVariable" v-model="variable" :aria-label="t('插入变量')" :disabled="!ready || busy">
            <option v-for="[value, label] in variableList" :key="value" :value="value">{{ t(label) }}</option>
          </NativeSelect>
          <Button id="notificationInsert" variant="outline" :disabled="!ready || busy" @mousedown.prevent @click="insert">{{ t('插入') }} <code class="text-xs text-muted-foreground">{{ placeholder }}</code></Button>
        </section>

        <section class="grid gap-3 rounded-xl border bg-card p-4 shadow-xs">
          <h3 class="flex items-center gap-2 text-sm font-semibold"><MailCheck class="size-4 text-muted-foreground" />{{ t('发信测试') }}</h3>
          <p id="notificationMailStatus" role="status" :class="['text-xs [overflow-wrap:anywhere]', mailReady ? 'text-muted-foreground' : 'text-warning']">{{ ready ? (mailReady ? t('发件人：{0}', [fromAddress]) : t('邮件服务尚未启用')) : '' }}</p>
          <Button id="notificationMailTest" variant="outline" :disabled="!ready || !mailReady || testBusy" @click="sendTest"><Mail />{{ t('发送测试邮件') }}</Button>
          <p id="notificationMailTestStatus" role="status" aria-live="polite" class="text-xs text-muted-foreground empty:hidden">{{ testStatus }}</p>
          <RouterLink v-if="systemAdmin" id="notificationMailServer" to="/system#tab-mail" class="text-xs font-medium text-primary hover:underline">{{ t('发信服务器在“系统设置 → 发信服务器”') }}</RouterLink>
        </section>
      </aside>
    </form>
  </div>
</template>
