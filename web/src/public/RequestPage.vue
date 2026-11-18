<script setup lang="ts">
// Card request (OQRS) for visitors: pick the station, enter the contact (UTC or UTC+8, frequency or band), choose how
// the card should travel. The server first looks for the contact in the log; the visitor confirms a time-zone
// conversion or a request without a match before anything is submitted. eQSL requests attach a proof image.
import { computed, onMounted, reactive, ref } from 'vue'
import { Languages, RefreshCw, Search, Send } from 'lucide-vue-next'
import { language, languages, setLanguage, t, type Language } from '@/lib/i18n'
import { parseQsoDateTime } from '@/lib/qso'
import { publicApi, PublicError, stationParam } from './publicApi'
import { loadSite } from '@/lib/site'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import Textarea from '@/components/ui/Textarea.vue'
import DateTimeParts from '@/components/DateTimeParts.vue'
import Button from '@/components/ui/Button.vue'

interface Options { stations: { station_id: number | string; station_callsign: string }[]; bands?: string[]; couriers?: { code: string; names: Partial<Record<string, string>> }[]; eyeball_requires_card?: boolean; eqsl_enabled?: boolean; eqsl_notice?: string; eqsl_notices?: Partial<Record<string, string>> }
interface Match { matched: boolean; timezone: string; utc: string }

const formEl = ref<HTMLFormElement>(), proofEl = ref<HTMLInputElement>()
const options = ref<Options | null>(null)
const ready = ref(false), busy = ref(false), loadFailed = ref(false)
const status = ref<{ text: string; args?: string[] } | null>({ text: '正在载入' })
const say = (text: string, args?: string[]) => { status.value = text ? { text, args } : null }

const blank = () => ({ callsign: '', datetime: '', date: '', time: '', timezone: 'auto', spectrum: 'frequency', frequency: '', band: '', mode: '', route: 'D', email: '', reply_route: 'B', address: '', message: '' })
const form = reactive({ station: '', ...blank() })

// Language, chosen inside the form (this page has no header menu). Until the visitor picks one the box reads
// "Language" and the page follows the browser's preferred language; the options are each language's own name.
// The chosen language translates the page and is sent with the request (emails to the visitor use it).
const savedLanguage = () => { try { const value = localStorage.getItem('qsl_language') || ''; return languages.some(l => l.code === value) ? value : '' } catch { return '' } }
const picked = ref(savedLanguage())
function pickLanguage(code: unknown) { if (typeof code !== 'string' || !languages.some(l => l.code === code)) return; picked.value = code; void setLanguage(code as Language) }

const electronic = computed(() => form.route === 'E')
// eQSL requests: the address rule follows how the paper card comes back.
const direct = computed(() => (electronic.value ? form.reply_route : form.route) === 'D')
const useBand = computed(() => form.spectrum === 'band')
const bandLabel = (band: string) => (band === 'SAT' || band === 'submm' ? band : band.replace(/(cm|mm|m)$/, ' $1'))
// the owner's notice in the visitor's language (five languages edited in Settings → Site), else the Chinese one
// (not on the Eyeball form: those cards go by direct mail only)
const notice = computed(() => (options.value && !options.value.eqsl_enabled && step.value !== 'eyeball'
  ? options.value.eqsl_notices?.[language.value] || options.value.eqsl_notice || t('本站暂不接受eQSL卡，请使用直邮或卡片局。') : ''))

// Contact time: year / month / day hour : minute parts (DateTimeParts checks them itself); "YYYY-MM-DD HH:mm" when valid.
function checkDate() {
  const result = parseQsoDateTime(form.datetime)
  form.date = result?.date || ''; form.time = result?.time || ''
  return result
}

async function load() {
  ready.value = false; loadFailed.value = false; say('正在载入')
  try {
    const data = await publicApi<Options>('oqrs.php', { tenant: true, fallback: '申请失败，请稍后重试。' })
    options.value = data
    if (!data.bands?.includes(form.band)) form.band = ''
    if (!data.bands?.length) form.spectrum = 'frequency'
    if (!data.eqsl_enabled && form.route === 'E') form.route = 'D'
    if (!data.stations?.length) throw new PublicError('暂无开放申请的电台。', 200, {}, new Headers())
    // the manual form's station follows the chosen station call sign when this site runs it
    const match = data.stations.find(s => s.station_callsign.toUpperCase() === stationPick.value)
    if (match) form.station = String(match.station_id)
    else if (!data.stations.some(s => String(s.station_id) === form.station)) form.station = String(data.stations[0].station_id)
    ready.value = true; say('')
  } catch (error) {
    say(error instanceof PublicError ? error.source : '申请失败，请稍后重试。'); loadFailed.value = true
  }
}
// ---- Station (multi-user sites): ?station=BA1TEST opens that station's requests; the picker lists every station that
// accepts requests here (this site's own, then members'). Choosing one switches the page to it.
const directory = ref<string[]>([]), stationPick = ref(stationParam())
// (asked for at the same time as the station data, not after it)
const directoryRequest = () => publicApi<{ stations: { callsign: string }[] }>('oqrs.php', { query: { action: 'directory' } }).then(d => (d?.stations || []).map(s => s.callsign)).catch(() => [] as string[])
async function loadDirectory(pending = directoryRequest()) {
  directory.value = await pending
  if (!stationPick.value) stationPick.value = options.value?.stations?.[0]?.station_callsign?.toUpperCase() || ''
  if (stationPick.value && !directory.value.includes(stationPick.value)) directory.value = [stationPick.value, ...directory.value]
}
async function pickStation(value: unknown) {
  const call = typeof value === 'string' ? value : ''
  if (!call || call === stationPick.value) return
  stationPick.value = call
  const url = new URL(location.href); url.searchParams.delete('tenant'); url.searchParams.set('station', call)
  history.replaceState(history.state, '', url)
  found.value = null; chosen.value = []; step.value = 'lookup'
  await load(); loadSite().catch(() => {})
  if (ready.value && lookupCall.value.trim()) void lookup()
}
// QSOs of the chosen station first (a site may run several stations); all of them when none belongs to it
const shownFound = computed(() => {
  const all = found.value || [], own = all.filter(q => q.station_callsign.toUpperCase() === stationPick.value)
  return own.length ? own : all
})

onMounted(async () => {
  const pending = directoryRequest()
  await load()
  void loadDirectory(pending)
  // from the QRZ widget (or a shared link): ?callsign=… looks the call sign up at once; ?type=eyeball opens the
  // EYEBALL card form (a physical card without a QSO) with the call sign filled in
  const params = new URLSearchParams(location.search), call = (params.get('callsign') || '').toUpperCase().slice(0, 32)
  if (params.get('type') === 'eyeball' && ready.value) { lookupCall.value = call; eyeball(); return }
  if (call && ready.value) { lookupCall.value = call; void lookup() }
})

// ---- Step 1: call sign -> the visitor's QSOs (station, band, mode; the log never shows dates or times)
// Step 2: pick one or more, then fill only the date of each. Step 3 (manual): the full form, for QSOs not in the log.
interface LoggedQso { id: number; station_id: number; station_callsign: string; band: string; mode: string }
const step = ref<'lookup' | 'picked' | 'manual' | 'eyeball'>('lookup')
const lookupCall = ref(''), found = ref<LoggedQso[] | null>(null), chosen = ref<number[]>([]), looking = ref(false)
const picked_ = ref<(LoggedQso & { datetime: string; ok: boolean | null })[]>([])
// each picked QSO: date and time to the minute, entered in year / month / day hour : minute parts ("YYYY-MM-DD HH:mm")
const parsedTime = (value: string) => parseQsoDateTime(value)
const pickedItems = () => picked_.value.map(q => { const r = parsedTime(q.datetime); return { qso_id: q.id, date: r?.date || '', time: r?.time || '' } })
async function lookup() {
  const call = lookupCall.value.trim().toUpperCase()
  if (!call || looking.value) return
  looking.value = true; say(''); found.value = null; chosen.value = []
  try {
    const data = await publicApi<{ callsign: string; qsos: LoggedQso[] }>('oqrs.php', { tenant: true, query: { action: 'lookup', callsign: call }, fallback: '查询失败，请稍后重试。' })
    lookupCall.value = data.callsign; found.value = data.qsos
  } catch (error) { say(error instanceof PublicError ? error.source : '查询失败，请稍后重试。') }
  finally { looking.value = false }
}
function toggleQso(id: number, on: boolean) { chosen.value = on ? [...new Set([...chosen.value, id])] : chosen.value.filter(x => x !== id) }
function confirmPicked() {
  const rows = (found.value || []).filter(q => chosen.value.includes(q.id))
  if (!rows.length) return
  picked_.value = rows.map(q => ({ ...q, datetime: '', ok: null }))
  form.callsign = lookupCall.value
  if (rows.length > 1 && form.route === 'E') form.route = 'D'
  step.value = 'picked'; say('')
}
function manual() { form.callsign = lookupCall.value.trim().toUpperCase(); step.value = 'manual'; say('') }
function backToLookup() { step.value = 'lookup'; say('') }
// EYEBALL card: a physical card exchanged without any QSO, direct mail only. The visitor must already have mailed
// their own card: ordinary letter (no number), registered letter (tracking number) or courier (number and company).
// Reviewed on the station's shipments page, never sent to the log.
const sent = reactive({ method: '', tracking: '', courier: '', courierName: '' })
// the station's choice (Settings): mail its card only after the visitor's arrives (then the method is required and the
// page says so), or mail first (method optional, no notice)
const requiresCard = computed(() => options.value?.eyeball_requires_card !== false)
const couriers = computed(() => (options.value?.couriers || []).map(c => ({ code: c.code, name: c.names[language.value] || c.names.en || c.code })))
function eyeball() { form.callsign = lookupCall.value.trim().toUpperCase(); form.route = 'D'; Object.assign(sent, { method: '', tracking: '', courier: '', courierName: '' }); step.value = 'eyeball'; say('') }
async function submitEyeball() {
  const body = JSON.stringify({ kind: 'eyeball', language: language.value, callsign: form.callsign.trim(), station_id: form.station,
    mail_method: sent.method, tracking_no: sent.method === 'letter' ? '' : sent.tracking.trim(), courier: sent.method === 'express' ? sent.courier : '',
    courier_name: sent.method === 'express' && sent.courier === 'other' ? sent.courierName.trim() : '',
    address: form.address.trim(), email: form.email.trim(), message: form.message.trim() })
  busy.value = true; say('正在提交')
  try {
    await publicApi('oqrs.php', { method: 'POST', body, tenant: true, fallback: '申请失败，请稍后重试。' })
    say(requiresCard.value ? 'Eyeball 卡申请已提交，本站收到你的卡片后安排寄出。' : '申请已提交，等待电台审核。')
    const call = form.callsign
    Object.assign(form, blank()); Object.assign(sent, { method: '', tracking: '', courier: '', courierName: '' }); lookupCall.value = call; step.value = 'lookup'
  } catch (error) { say(error instanceof PublicError ? error.source : '申请失败，请稍后重试。') }
  finally { busy.value = false }
}
// The first time per visit the visitor reaches the address, the dates are checked once; later edits are checked on submit.
const PRECHECK = 'qsl_oqrs_prechecked'
async function precheck() {
  const items = pickedItems()
  if (step.value !== 'picked' || items.some(q => !q.date)) return
  try { if (sessionStorage.getItem(PRECHECK) === '1') return; sessionStorage.setItem(PRECHECK, '1') } catch { /* private mode: check anyway */ }
  try {
    const data = await publicApi<{ results: { ok: boolean }[] }>('oqrs.php', { method: 'POST', tenant: true, query: { action: 'verify' }, body: JSON.stringify({ callsign: form.callsign, qsos: items }), fallback: '查询失败，请稍后重试。' })
    data.results.forEach((r, i) => { if (picked_.value[i]) picked_.value[i].ok = r.ok })
    if (data.results.some(r => !r.ok)) say('有 QSO 的通联时间与日志不符，请核对标红的时间。')
  } catch { /* checked again on submit */ }
}
async function submitPicked() {
  if (!formEl.value?.reportValidity()) return
  const data: Record<string, unknown> = { language: language.value, callsign: form.callsign, qsos: pickedItems(),
    qslroute: form.route, email: form.email.trim(), address: form.address.trim(), message: form.message.trim() }
  if (electronic.value) data.reply_route = form.reply_route
  let body: string | FormData = JSON.stringify(data)
  if (electronic.value) {
    const proof = proofEl.value?.files?.[0]
    if (!proof || proof.size > 8 * 1024 * 1024) return say('请上传不超过 8MB 的发卡凭证。')
    body = new FormData(); body.append('data', JSON.stringify(data)); body.append('proof', proof)
  }
  busy.value = true; say('正在提交')
  try {
    await publicApi('oqrs.php', { method: 'POST', body, tenant: true, fallback: '申请失败，请稍后重试。' })
    say(picked_.value.length > 1 ? '已提交 {0} 条申请，等待电台审核。' : '申请已提交，等待电台审核。', [String(picked_.value.length)])
    const call = form.callsign
    Object.assign(form, blank()); if (proofEl.value) proofEl.value.value = ''
    picked_.value = []; chosen.value = []; found.value = null; lookupCall.value = call; step.value = 'lookup'
  } catch (error) {
    if (error instanceof PublicError) {
      const failed = (error.payload as { failed?: string[] })?.failed || []
      picked_.value.forEach((q, i) => { q.ok = failed.length ? !failed.includes('#' + (i + 1)) : q.ok })
      say(error.source)
    } else say('申请失败，请稍后重试。')
  } finally { busy.value = false }
}

async function submit() {
  if (!ready.value || busy.value) return
  if (step.value === 'picked') { if (formEl.value?.reportValidity()) await submitPicked(); return }
  if (step.value === 'eyeball') { if (formEl.value?.reportValidity()) await submitEyeball(); return }
  checkDate()
  if (!formEl.value?.reportValidity()) return
  const data: Record<string, string> = { language: language.value }
  for (const key of ['station', 'callsign', 'date', 'time', 'timezone', 'mode', 'route', 'email', 'address', 'message'] as const) {
    data[key === 'station' ? 'station_id' : key === 'route' ? 'qslroute' : key] = String(form[key]).trim()
  }
  if (electronic.value) data.reply_route = form.reply_route
  if (useBand.value) data.band = form.band
  else data.frequency = form.frequency.trim()
  busy.value = true; say('正在提交')
  try {
    const match = await publicApi<Match>('oqrs.php', { method: 'POST', body: JSON.stringify(data), tenant: true, query: { action: 'match' }, fallback: '申请失败，请稍后重试。' })
    if (match.timezone === 'UTC+8') {
      const description = t(match.matched ? '已找到匹配的通联记录。' : '未找到匹配记录，将提交人工核查。')
      if (!window.confirm(description + '\n' + t('你填写的是 UTC+8 时间，将换算为 {0} UTC 保存。确认继续？', [match.utc]))) return say('已取消，尚未提交申请。')
      data.confirmed_utc = match.utc
    } else if (!match.matched && !window.confirm(t('前后 50 分钟内未找到匹配记录，是否提交人工核查？'))) return say('已取消，尚未提交申请。')
    data.timezone = match.timezone
    let body: string | FormData = JSON.stringify(data)
    if (electronic.value) {
      const proof = proofEl.value?.files?.[0]
      if (!proof || proof.size > 8 * 1024 * 1024) return say('请上传不超过 8MB 的发卡凭证。')
      body = new FormData(); body.append('data', JSON.stringify(data)); body.append('proof', proof)
    }
    await publicApi('oqrs.php', { method: 'POST', body, tenant: true, fallback: '申请失败，请稍后重试。' })
    say('申请已提交，等待电台审核。')
    Object.assign(form, blank())
    if (proofEl.value) proofEl.value.value = ''
  } catch (error) { say(error instanceof PublicError ? error.source : '申请失败，请稍后重试。') }
  finally { busy.value = false }
}

const radio = 'flex cursor-pointer items-center gap-2 rounded-md px-2.5 py-1 text-sm text-muted-foreground has-checked:bg-card has-checked:font-medium has-checked:text-foreground has-checked:shadow-xs has-disabled:cursor-not-allowed has-disabled:opacity-50'
</script>

<template>
  <section class="mx-auto grid w-full max-w-3xl gap-6">
    <h1 class="text-2xl font-semibold tracking-tight">{{ t('来卡申请') }}</h1>
    <p id="eqslNotice" :hidden="!notice" role="note" class="rounded-lg border border-warning/30 bg-warning/10 px-4 py-3 text-sm text-warning [overflow-wrap:anywhere]">{{ notice }}</p>

    <!-- step 1: your call sign -> your QSOs in this log -->
    <section v-if="step === 'lookup'" id="oqrsLookupCard" class="oqrs-big grid gap-5 rounded-2xl border bg-card p-5 shadow-sm sm:p-7">
      <form id="oqrsLookupForm" class="grid gap-3" @submit.prevent="lookup">
        <!-- which station (multi-user sites), on one line with the language box -->
        <div class="flex flex-wrap items-center justify-between gap-3">
          <label class="flex min-w-0 flex-wrap items-center gap-3" for="oqrsStationPick">
            <span class="text-lg font-semibold sm:text-xl">{{ t('台站呼号') }}</span>
            <NativeSelect id="oqrsStationPick" :model-value="stationPick" class="w-44 font-mono" :disabled="directory.length < 2" @update:model-value="pickStation">
              <option v-for="call in directory" :key="call" :value="call">{{ call }}</option>
            </NativeSelect>
          </label>
          <label class="inline-flex items-center gap-2 text-sm text-muted-foreground" for="oqrsLanguage">
            <Languages class="size-4" aria-hidden="true" />
            <NativeSelect id="oqrsLanguage" :model-value="picked" aria-label="Language" class="w-40" @update:model-value="pickLanguage">
              <option value="" disabled hidden>Language</option>
              <option v-for="l in languages" :key="l.code" :value="l.code" :lang="l.code">{{ l.label }}</option>
            </NativeSelect>
          </label>
        </div>
        <label for="oqrsLookupCall" class="text-lg font-semibold sm:text-xl">{{ t('你的呼号') }}</label>
        <div class="flex flex-wrap gap-3">
          <Input id="oqrsLookupCall" v-model="lookupCall" maxlength="32" autocomplete="off" autocapitalize="characters" spellcheck="false" required class="h-12 min-w-0 flex-1 font-mono text-lg! tracking-wide uppercase" :disabled="!ready" />
          <Button id="oqrsLookup" type="submit" size="lg" class="h-12 max-sm:w-full" :disabled="!ready || looking"><Search />{{ t(looking ? '正在查询' : '查询我的 QSO') }}</Button>
        </div>
      </form>
      <template v-if="found">
        <p v-if="!shownFound.length" id="oqrsNoQso" class="text-sm text-muted-foreground">{{ t('日志中没有找到 {0} 的 QSO。', [lookupCall]) }}</p>
        <div v-else class="grid gap-2">
          <p class="text-sm text-muted-foreground">{{ t('找到 {0} 条 QSO，请勾选要申请 QSL卡的一条或多条：', [shownFound.length]) }}</p>
          <ul id="oqrsQsoList" class="grid gap-2 sm:grid-cols-2">
            <li v-for="(q, index) in shownFound" :key="q.id">
              <label class="flex cursor-pointer items-center gap-3 rounded-lg border px-3.5 py-2.5 text-sm transition-colors hover:bg-accent has-checked:border-primary has-checked:bg-primary/5">
                <input type="checkbox" class="size-4 accent-primary" :value="q.id" :checked="chosen.includes(q.id)" :data-qso="q.id" @change="toggleQso(q.id, ($event.target as HTMLInputElement).checked)">
                <span class="w-6 text-xs text-muted-foreground tabular-nums">#{{ index + 1 }}</span>
                <span class="text-base font-semibold">{{ bandLabel(q.band) }}</span><span class="text-base">{{ q.mode }}</span>
                <span class="ml-auto font-mono text-xs text-muted-foreground">{{ q.station_callsign }}</span>
              </label>
            </li>
          </ul>
        </div>
      </template>
      <div class="flex flex-wrap items-center gap-3">
        <Button v-if="found?.length" id="oqrsPickConfirm" :disabled="!chosen.length" @click="confirmPicked">{{ t('确定，填写申请（已选 {0} 条）', [chosen.length]) }}</Button>
        <button id="oqrsManual" type="button" class="text-sm font-medium text-primary hover:underline disabled:opacity-50" :disabled="!ready" @click="manual">{{ t('日志里找不到？手动填写') }}</button>
        <button id="oqrsEyeball" type="button" class="text-sm font-medium text-primary hover:underline disabled:opacity-50" :disabled="!ready" @click="eyeball">{{ t('申请 Eyeball 卡') }}</button>
      </div>
    </section>

    <form v-else id="oqrsForm" ref="formEl" class="oqrs-big rounded-2xl border bg-card p-5 shadow-sm sm:p-7" @submit.prevent="submit">
      <fieldset id="oqrsFields" :disabled="!ready || busy" class="grid min-w-0 gap-5">
        <button id="oqrsBack" type="button" class="w-fit text-sm font-medium text-primary hover:underline" @click="backToLookup">{{ t('← 重新查询') }}</button>
        <!-- picked from the log: the call sign, large, on one line with the language box -->
        <div class="flex flex-wrap items-center justify-between gap-3">
          <p v-if="step === 'picked'" class="text-lg font-semibold sm:text-xl"><span class="text-muted-foreground">{{ t('你的呼号') }}</span> <span id="oqrsPickedCall" class="ml-1 font-mono tracking-wide">{{ form.callsign }}</span>
            <span v-if="stationPick" class="ml-3 text-sm font-normal text-muted-foreground">{{ t('台站呼号') }} <span class="font-mono">{{ stationPick }}</span></span></p>
          <h2 v-else-if="step === 'eyeball'" class="text-lg font-semibold sm:text-xl">{{ t('Eyeball 卡申请') }}</h2>
          <span v-else />
          <label class="inline-flex items-center gap-2 text-sm text-muted-foreground" for="oqrsLanguage">
            <Languages class="size-4" aria-hidden="true" />
            <NativeSelect id="oqrsLanguage" :model-value="picked" aria-label="Language" class="w-40" @update:model-value="pickLanguage">
              <option value="" disabled hidden>Language</option>
              <option v-for="l in languages" :key="l.code" :value="l.code" :lang="l.code">{{ l.label }}</option>
            </NativeSelect>
          </label>
        </div>
        <!-- picked from the log: only the date of each QSO -->
        <div v-if="step === 'picked'" id="oqrsPicked" class="grid gap-3">
          <p class="text-xs leading-relaxed text-muted-foreground">{{ t('请填写每条 QSO 的通联时间（UTC），精确到分钟。') }}</p>
          <div v-for="(q, index) in picked_" :key="q.id" class="grid items-center gap-2 rounded-lg border px-3 py-3 sm:grid-cols-[1fr_17.5rem] sm:px-3.5" :data-picked="q.id">
            <p class="text-base"><span class="mr-2 text-xs text-muted-foreground tabular-nums">#{{ index + 1 }}</span><strong>{{ bandLabel(q.band) }}</strong> {{ q.mode }}<span class="ml-2 font-mono text-xs text-muted-foreground">{{ q.station_callsign }}</span></p>
            <label class="grid gap-1 text-xs">
              <span class="sr-only">{{ t('通联时间') }} #{{ index + 1 }}</span>
              <DateTimeParts
                :id-prefix="`oqrsQsoDate_${index}`" v-model="q.datetime" required large :aria-invalid="q.ok === false ? 'true' : undefined"
                :class="q.ok === false && 'border-destructive!'" @update:model-value="q.ok = null"
              />
              <span v-if="q.ok === false" class="text-destructive">{{ t('与日志不符') }}</span>
              <span v-else-if="q.ok === true" class="text-success">{{ t('时间已核对') }}</span>
            </label>
          </div>
        </div>
        <!-- EYEBALL: a physical card exchanged without a QSO; the visitor mails theirs first; direct mail only -->
        <div v-if="step === 'eyeball'" id="oqrsEyeballFields" class="grid gap-5">
          <p v-if="requiresCard" id="oqrsEyeballNotice" class="rounded-lg border border-primary/20 bg-primary/5 px-4 py-3 text-sm leading-relaxed">{{ t('本站互换 Eyeball 卡片：请先向本台寄出你的卡片，本站收到后才会安排寄出。') }}</p>
          <div class="grid gap-5 sm:grid-cols-2">
            <Field :label="t('台站呼号')" for="oqrsEyeballStation">
              <NativeSelect id="oqrsEyeballStation" v-model="form.station" required>
                <option v-for="s in options?.stations || []" :key="s.station_id" :value="String(s.station_id)">{{ s.station_callsign }}</option>
              </NativeSelect>
            </Field>
            <Field :label="t('你的呼号')" for="oqrsEyeballCall">
              <Input id="oqrsEyeballCall" v-model="form.callsign" maxlength="32" autocomplete="off" autocapitalize="characters" spellcheck="false" required class="h-12 font-mono text-lg! tracking-wide uppercase" />
            </Field>
          </div>
          <fieldset class="grid gap-3">
            <legend class="mb-2 text-[13px] font-medium text-foreground/85">{{ t(requiresCard ? '你寄出卡片的方式' : '你寄出卡片的方式（选填）') }}</legend>
            <div class="flex flex-wrap gap-2">
              <label v-for="[value, label] in [...(requiresCard ? [] : [['', '尚未寄出']]), ['letter', '平信'], ['registered', '挂号信'], ['express', '快递']]" :key="value" class="flex cursor-pointer items-center gap-2 rounded-lg border px-3.5 py-2 text-sm has-checked:border-primary has-checked:bg-primary/5">
                <input :id="`oqrsSent_${value || 'none'}`" v-model="sent.method" type="radio" name="sent_method" :value="value" :required="requiresCard" class="accent-primary">{{ t(label) }}
              </label>
            </div>
            <p v-if="sent.method === 'letter'" class="text-xs text-muted-foreground">{{ t('平信无需填写单号。') }}</p>
            <div v-if="sent.method === 'registered' || sent.method === 'express'" class="grid gap-4 sm:grid-cols-2">
              <Field v-if="sent.method === 'express'" :label="t('快递公司')" for="oqrsCourier">
                <NativeSelect id="oqrsCourier" v-model="sent.courier" required>
                  <option value="" disabled>{{ t('请选择快递公司') }}</option>
                  <option v-for="c in couriers" :key="c.code" :value="c.code">{{ c.name }}</option>
                </NativeSelect>
              </Field>
              <Field v-if="sent.method === 'express' && sent.courier === 'other'" :label="t('快递公司名称')" for="oqrsCourierName">
                <Input id="oqrsCourierName" v-model="sent.courierName" maxlength="40" required />
              </Field>
              <Field :label="t('单号')" for="oqrsTracking">
                <Input id="oqrsTracking" v-model="sent.tracking" maxlength="40" pattern="[A-Za-z0-9\s\-]{4,48}" autocomplete="off" spellcheck="false" required class="font-mono uppercase" />
              </Field>
            </div>
          </fieldset>
        </div>
        <div v-if="step === 'manual'" class="grid gap-5 sm:grid-cols-2">
          <Field :label="t('对方电台')" for="oqrsStation">
            <NativeSelect id="oqrsStation" v-model="form.station" required>
              <option v-for="s in options?.stations || []" :key="s.station_id" :value="String(s.station_id)">{{ s.station_callsign }} (#{{ s.station_id }})</option>
            </NativeSelect>
          </Field>
          <Field :label="t('你的呼号')" for="oqrsCallsign">
            <Input id="oqrsCallsign" v-model="form.callsign" maxlength="32" autocomplete="off" autocapitalize="characters" spellcheck="false" required />
          </Field>
          <Field :label="t('通联时间')" for="oqrsDateTimeYear">
            <DateTimeParts id-prefix="oqrsDateTime" v-model="form.datetime" required large @update:model-value="checkDate" />
            <input id="oqrsDate" type="hidden" :value="form.date"><input id="oqrsTime" type="hidden" :value="form.time">
          </Field>
          <Field :label="t('时区')" for="oqrsTimezone">
            <NativeSelect id="oqrsTimezone" v-model="form.timezone">
              <option value="auto">{{ t('自动匹配 UTC / UTC+8') }}</option><option value="UTC">UTC</option><option value="UTC+8">{{ t('UTC+8（北京时间）') }}</option>
            </NativeSelect>
          </Field>
          <div class="grid content-start gap-2">
            <div class="inline-flex w-fit gap-1 rounded-lg bg-muted p-1" role="group" :aria-label="t('频率或波段')">
              <label :class="radio"><input id="oqrsUseFrequency" v-model="form.spectrum" name="spectrum" type="radio" value="frequency" class="accent-primary">{{ t('频率（MHz）') }}</label>
              <label :class="radio"><input id="oqrsUseBand" v-model="form.spectrum" name="spectrum" type="radio" value="band" class="accent-primary" :disabled="!options?.bands?.length">{{ t('波段') }}</label>
            </div>
            <div v-show="!useBand">
              <Input id="oqrsFrequency" v-model="form.frequency" type="text" inputmode="decimal" maxlength="15" pattern="[0-9]+(\.[0-9]{1,6})?" :aria-label="t('频率（MHz）')" :disabled="useBand" :required="!useBand" />
            </div>
            <div v-show="useBand">
              <NativeSelect id="oqrsBand" v-model="form.band" :aria-label="t('波段')" :disabled="!useBand" :required="useBand">
                <option value="">{{ t('请选择波段') }}</option>
                <option v-for="band in options?.bands || []" :key="band" :value="band">{{ bandLabel(band) }}</option>
              </NativeSelect>
            </div>
          </div>
          <Field :label="t('模式')" for="oqrsMode">
            <Input id="oqrsMode" v-model="form.mode" list="oqrsModes" maxlength="12" required placeholder="SSB" autocapitalize="characters" />
            <datalist id="oqrsModes"><option v-for="m in ['SSB', 'CW', 'FT8', 'FT4', 'FM', 'AM', 'RTTY']" :key="m" :value="m" /></datalist>
          </Field>
        </div>
        <div class="grid gap-5 sm:grid-cols-2">
          <Field v-if="step !== 'eyeball'" :label="t('寄送方式')" for="oqrsRoute">
            <NativeSelect id="oqrsRoute" v-model="form.route">
              <option value="D">{{ t('直邮') }}</option><option value="B">{{ t('卡片局') }}</option>
              <option v-if="options?.eqsl_enabled && !(step === 'picked' && picked_.length > 1)" value="E">{{ t('eQSL卡') }}</option>
            </NativeSelect>
          </Field>
          <Field :label="t('寄卡通知邮箱（选填）')" for="oqrsEmail">
            <Input id="oqrsEmail" v-model="form.email" type="email" maxlength="254" autocomplete="email" :required="electronic" />
          </Field>
        </div>

        <div id="eqslProofSection" :hidden="!electronic" class="grid gap-4 rounded-xl border border-primary/20 bg-primary/5 p-4">
          <p class="text-sm leading-relaxed">{{ t('请上传已发送的eQSL卡，或电子邮箱 / eQSL 平台的发卡成功截图。应包含双方呼号及通联日期、时间、频率或波段；请遮挡无关个人信息。') }}</p>
          <div class="grid gap-4 sm:grid-cols-2">
            <Field :label="t('发卡凭证（JPEG / PNG / WebP，最多 8MB）')" for="oqrsProof">
              <input id="oqrsProof" ref="proofEl" type="file" accept="image/jpeg,image/png,image/webp" :required="electronic" class="w-full min-w-0 text-sm file:mr-3 file:h-9 file:rounded-md file:border-0 file:bg-primary/10 file:px-3 file:font-medium file:text-primary">
            </Field>
            <Field :label="t('纸卡回寄方式')" for="oqrsReplyRoute" :hint="t('核对eQSL后，本站会按所选方式回寄纸卡；选择直邮需填写收件地址。')">
              <NativeSelect id="oqrsReplyRoute" v-model="form.reply_route"><option value="B">{{ t('卡片局') }}</option><option value="D">{{ t('直邮') }}</option></NativeSelect>
            </Field>
          </div>
        </div>

        <div class="grid gap-2">
          <label id="oqrsAddressLabel" for="oqrsAddress" class="text-[13px] leading-none font-medium text-foreground/85">{{ t(direct ? '收件地址' : '收件地址（可选）') }}</label>
          <Textarea id="oqrsAddress" v-model="form.address" rows="3" maxlength="500" autocomplete="street-address" :required="direct" @focus="precheck" />
        </div>
        <Field :label="t('留言（可选）')" for="oqrsMessage">
          <Textarea id="oqrsMessage" v-model="form.message" rows="3" maxlength="500" />
        </Field>
        <div class="flex justify-end">
          <Button id="oqrsSubmit" type="submit" size="lg" class="max-sm:w-full"><Send />{{ t('提交申请') }}</Button>
        </div>
      </fieldset>
    </form>
    <div class="flex flex-wrap items-center gap-3">
      <p id="oqrsStatus" role="status" aria-live="polite" class="text-sm text-muted-foreground [overflow-wrap:anywhere] empty:hidden">{{ status ? t(status.text, status.args) : '' }}</p>
      <Button id="oqrsRetry" :hidden="!loadFailed" variant="outline" size="sm" @click="load"><RefreshCw />{{ t('重新载入') }}</Button>
    </div>
  </section>
</template>
